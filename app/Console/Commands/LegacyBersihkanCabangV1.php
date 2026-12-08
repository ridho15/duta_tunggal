<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pembersih data migrasi V1 lama untuk SATU cabang saja (Pilihan B), mis. cabang DUTA dari sumber inventory_cab,
 * sebelum cabang tersebut diisi ulang dari sumber baru (duabelas). Cabang lain, users, dan transaksi non-legacy tidak disentuh.
 */
class LegacyBersihkanCabangV1 extends Command
{
    protected $signature = 'legacy:bersihkan-cabang-v1
        {cabang : Kode cabang target yang data V1 lamanya akan diganti (mis. DUTA)}
        {--source=inventory_cab : Nama legacy_source_name lama yang dibersihkan (bawaan: inventory_cab)}
        {--pertahankan-v2 : Jangan gagalkan jika sudah ada transaksi non-legacy V2 hari ini; biarkan data V2, reservasi, dan mutasi stok non-opening tetap utuh}
        {--execute : Eksekusi penghapusan dalam transaksi DB. Tanpa ini hanya dry-run}';

    protected $description = 'Hapus data transaksi/stok V1 lama milik satu cabang saja (Pilihan B) dengan guard non-legacy & lintas-cabang';

    public function handle(): int
    {
        $cabangKode = trim((string) $this->argument('cabang'));
        $source = trim((string) $this->option('source'));
        $preserveV2 = (bool) $this->option('pertahankan-v2');
        $execute = (bool) $this->option('execute');

        $cabang = DB::table('cabangs')->where('kode', $cabangKode)->whereNull('deleted_at')->first();
        if (! $cabang) {
            $this->error("Cabang dengan kode '{$cabangKode}' tidak ditemukan.");

            return self::FAILURE;
        }

        $cabangId = (int) $cabang->id;
        $warehouseIds = DB::table('warehouses')->where('cabang_id', $cabangId)->pluck('id')->map(fn ($id) => (int) $id)->all();

        [$guards, $preserved] = $this->safetyChecks($cabangId, $warehouseIds, $source, $preserveV2);
        if ($guards !== []) {
            $this->error('DIBATALKAN oleh pengaman data V2 — ditemukan data yang bukan legacy atau menyentuh cabang lain:');
            foreach ($guards as $g) {
                $this->line(' - ' . $g);
            }

            return self::FAILURE;
        }

        if ($preserved !== []) {
            $this->warn('Mode --pertahankan-v2 aktif: data V2 berikut TIDAK disentuh dan tetap dipertahankan:');
            foreach ($preserved as $p) {
                $this->line(' * ' . $p);
            }
        }

        $scope = $this->collectScope($cabangId, $warehouseIds, $source, $preserveV2);

        $this->info(($execute ? 'EKSEKUSI' : 'DRY-RUN') . " pembersihan data V1 sumber '{$source}' pada cabang {$cabang->nama} [{$cabang->kode}] (id {$cabangId}), " . count($warehouseIds) . ' gudang.');
        $rows = [];
        foreach ($scope['counts'] as $label => $count) {
            $rows[] = [$label, number_format($count, 0, ',', '.')];
        }
        $this->table(['Entitas Terdampak', 'Jumlah Baris'], $rows);

        if (! $execute) {
            $this->warn('Dry-run selesai. Tidak ada data yang diubah. Tambahkan --execute untuk menjalankan.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($scope, $warehouseIds, $source, $preserveV2): void {
            $this->deleteInOrder($scope, $warehouseIds, $source, $preserveV2);
        });

        $this->info('Pembersihan cabang selesai tanpa menyentuh cabang lain, users, maupun arsip inventory_cab.');

        return self::SUCCESS;
    }

    /** @return array{0: list<string>, 1: list<string>} [errors, preserved] */
    private function safetyChecks(int $cabangId, array $warehouseIds, string $source, bool $preserveV2): array
    {
        $errors = [];
        $preserved = [];

        $nonLegacy = [
            'sale_orders' => DB::table('sale_orders')->where('cabang_id', $cabangId)->whereNull('legacy_source_name')->count(),
            'purchase_orders' => DB::table('purchase_orders')->where('cabang_id', $cabangId)->whereNull('legacy_source_name')->count(),
            'quotations' => DB::table('quotations')->where('cabang_id', $cabangId)->whereNull('legacy_source_name')->count(),
            'invoices' => DB::table('invoices')->where('cabang_id', $cabangId)->where('invoice_number', 'not like', 'LEGACY-%')->count(),
            'delivery_orders' => Schema::hasTable('delivery_orders') ? DB::table('delivery_orders')->where('cabang_id', $cabangId)->count() : 0,
        ];

        if ($warehouseIds !== []) {
            $nonLegacy['stock_transfers'] = DB::table('stock_transfers')
                ->where(fn ($q) => $q->whereIn('from_warehouse_id', $warehouseIds)->orWhereIn('to_warehouse_id', $warehouseIds))
                ->where('transfer_number', 'not like', 'LEGACY-MT-%')
                ->count();
            $nonLegacy['stock_adjustments'] = DB::table('stock_adjustments')
                ->whereIn('warehouse_id', $warehouseIds)
                ->where('adjustment_number', 'not like', 'LEGACY-SA-%')
                ->count();
            $nonLegacy['stock_movements (non legacy_opening)'] = DB::table('stock_movements')
                ->whereIn('warehouse_id', $warehouseIds)
                ->whereNull('meta->legacy_opening')
                ->count();
            $nonLegacy['stock_reservations'] = Schema::hasTable('stock_reservations')
                ? DB::table('stock_reservations')->whereIn('warehouse_id', $warehouseIds)->count()
                : 0;

            $crossTransfers = DB::table('stock_transfers')
                ->where('transfer_number', 'like', "LEGACY-MT-{$source}-%")
                ->where(function ($q) use ($warehouseIds) {
                    $q->where(fn ($a) => $a->whereIn('from_warehouse_id', $warehouseIds)->whereNotIn('to_warehouse_id', $warehouseIds))
                        ->orWhere(fn ($b) => $b->whereNotIn('from_warehouse_id', $warehouseIds)->whereIn('to_warehouse_id', $warehouseIds));
                })
                ->count();
            if ($crossTransfers > 0) {
                $errors[] = "{$crossTransfers} stock_transfers {$source} melintasi gudang cabang ini dan cabang lain.";
            }
        }

        foreach ($nonLegacy as $tbl => $cnt) {
            if ($cnt > 0) {
                if ($preserveV2) {
                    $preserved[] = "{$cnt} baris di {$tbl}";
                } else {
                    $errors[] = "{$cnt} baris non-legacy di {$tbl} pada cabang/gudang target.";
                }
            }
        }

        return [$errors, $preserved];
    }

    private function collectScope(int $cabangId, array $warehouseIds, string $source, bool $preserveV2): array
    {
        $soIds = DB::table('sale_orders')->where('cabang_id', $cabangId)->where('legacy_source_name', $source)->pluck('id')->all();
        $poIds = DB::table('purchase_orders')->where('cabang_id', $cabangId)->where('legacy_source_name', $source)->pluck('id')->all();
        $qoIds = DB::table('quotations')->where('cabang_id', $cabangId)->where('legacy_source_name', $source)->pluck('id')->all();

        $soInvIds = DB::table('invoices')->where('cabang_id', $cabangId)->where('invoice_number', 'like', "LEGACY-INV-SO-{$source}-%")->pluck('id')->all();
        $poInvIds = DB::table('invoices')->where('cabang_id', $cabangId)->where('invoice_number', 'like', "LEGACY-INV-PO-{$source}-%")->pluck('id')->all();
        $invIds = array_values(array_unique(array_merge($soInvIds, $poInvIds)));

        $prIds = $poIds === [] ? [] : DB::table('purchase_receipts')->whereIn('purchase_order_id', $poIds)->pluck('id')->all();
        $cretIds = $invIds === [] ? [] : DB::table('customer_returns')->whereIn('invoice_id', $invIds)->pluck('id')->all();
        $cnIds = $invIds === [] ? [] : DB::table('credit_notes')->whereIn('invoice_id', $invIds)->pluck('id')->all();

        $crIds = $soInvIds === [] ? [] : DB::table('customer_receipt_items')->whereIn('invoice_id', $soInvIds)->distinct()->pluck('customer_receipt_id')->all();
        $vpIds = $poInvIds === [] ? [] : DB::table('vendor_payment_details')->whereIn('invoice_id', $poInvIds)->distinct()->pluck('vendor_payment_id')->all();

        $stIds = $warehouseIds === [] ? [] : DB::table('stock_transfers')
            ->where('transfer_number', 'like', "LEGACY-MT-{$source}-%")
            ->whereIn('from_warehouse_id', $warehouseIds)
            ->whereIn('to_warehouse_id', $warehouseIds)
            ->pluck('id')->all();
        $saIds = $warehouseIds === [] ? [] : DB::table('stock_adjustments')
            ->where('adjustment_number', 'like', "LEGACY-SA-{$source}-%")
            ->whereIn('warehouse_id', $warehouseIds)
            ->pluck('id')->all();

        $counts = [
            'sale_orders' => count($soIds),
            'sale_order_items' => $soIds === [] ? 0 : DB::table('sale_order_items')->whereIn('sale_order_id', $soIds)->count(),
            'purchase_orders' => count($poIds),
            'purchase_order_items' => $poIds === [] ? 0 : DB::table('purchase_order_items')->whereIn('purchase_order_id', $poIds)->count(),
            'purchase_receipts' => count($prIds),
            'quotations' => count($qoIds),
            'invoices (SO+PO)' => count($invIds),
            'account_receivables' => $soInvIds === [] ? 0 : DB::table('account_receivables')->whereIn('invoice_id', $soInvIds)->count(),
            'customer_receipts' => count($crIds),
            'customer_returns' => count($cretIds),
            'credit_notes' => count($cnIds),
            'account_payables' => $poInvIds === [] ? 0 : DB::table('account_payables')->whereIn('invoice_id', $poInvIds)->count(),
            'vendor_payments' => count($vpIds),
            'purchase_costs' => $poInvIds === [] ? 0 : DB::table('purchase_costs')->whereIn('invoice_id', $poInvIds)->count(),
            'stock_transfers' => count($stIds),
            'stock_adjustments' => count($saIds),
            'stock_movements (legacy_opening)' => $warehouseIds === [] ? 0 : DB::table('stock_movements')->whereIn('warehouse_id', $warehouseIds)->where('meta->legacy_opening', $source)->count(),
            'inventory_stocks (gudang cabang)' => $warehouseIds === [] ? 0 : DB::table('inventory_stocks')
                ->whereIn('warehouse_id', $warehouseIds)
                ->when($preserveV2, fn ($q) => $q
                    ->whereNotExists(fn ($r) => $r->from('stock_reservations')->whereColumn('stock_reservations.warehouse_id', 'inventory_stocks.warehouse_id')->whereColumn('stock_reservations.product_id', 'inventory_stocks.product_id'))
                    ->whereNotExists(fn ($m) => $m->from('stock_movements')->whereColumn('stock_movements.warehouse_id', 'inventory_stocks.warehouse_id')->whereColumn('stock_movements.product_id', 'inventory_stocks.product_id')->whereNull('stock_movements.deleted_at')->whereNull('stock_movements.meta->legacy_opening')))
                ->count(),
        ];

        return compact('soIds', 'poIds', 'qoIds', 'soInvIds', 'poInvIds', 'invIds', 'prIds', 'cretIds', 'cnIds', 'crIds', 'vpIds', 'stIds', 'saIds', 'counts');
    }

    private function deleteInOrder(array $s, array $warehouseIds, string $source, bool $preserveV2): void
    {
        $chunkDel = function (string $table, string $col, array $ids): void {
            if ($ids === [] || ! Schema::hasTable($table)) {
                return;
            }
            foreach (array_chunk($ids, 1000) as $chunk) {
                DB::table($table)->whereIn($col, $chunk)->delete();
            }
        };

        // 1. AR / Receipts / Credit notes / Returns (children -> parents)
        $chunkDel('credit_note_items', 'credit_note_id', $s['cnIds']);
        $chunkDel('credit_notes', 'id', $s['cnIds']);
        $chunkDel('customer_return_items', 'customer_return_id', $s['cretIds']);
        $chunkDel('customer_returns', 'id', $s['cretIds']);
        $chunkDel('customer_receipt_items', 'invoice_id', $s['soInvIds']);
        if ($s['crIds'] !== []) {
            foreach (array_chunk($s['crIds'], 1000) as $chunk) {
                DB::table('customer_receipts')
                    ->whereIn('id', $chunk)
                    ->whereNotExists(fn ($q) => $q->from('customer_receipt_items')->whereColumn('customer_receipt_id', 'customer_receipts.id'))
                    ->delete();
            }
        }
        $chunkDel('account_receivables', 'invoice_id', $s['soInvIds']);

        // 2. AP / Vendor payments / Purchase costs
        $chunkDel('vendor_payment_details', 'invoice_id', $s['poInvIds']);
        if ($s['vpIds'] !== []) {
            foreach (array_chunk($s['vpIds'], 1000) as $chunk) {
                DB::table('vendor_payments')
                    ->whereIn('id', $chunk)
                    ->whereNotExists(fn ($q) => $q->from('vendor_payment_details')->whereColumn('vendor_payment_id', 'vendor_payments.id'))
                    ->delete();
            }
        }
        $chunkDel('purchase_costs', 'invoice_id', $s['poInvIds']);
        $chunkDel('account_payables', 'invoice_id', $s['poInvIds']);

        // 3. Invoices
        $chunkDel('invoice_items', 'invoice_id', $s['invIds']);
        $chunkDel('invoices', 'id', $s['invIds']);

        // 4. Orders & Receipts & Quotations
        $chunkDel('sale_order_items', 'sale_order_id', $s['soIds']);
        $chunkDel('sale_orders', 'id', $s['soIds']);
        $chunkDel('purchase_receipt_items', 'purchase_receipt_id', $s['prIds']);
        $chunkDel('purchase_receipts', 'id', $s['prIds']);
        $chunkDel('purchase_order_currencies', 'purchase_order_id', $s['poIds']);
        $chunkDel('purchase_order_items', 'purchase_order_id', $s['poIds']);
        $chunkDel('purchase_orders', 'id', $s['poIds']);
        $chunkDel('quotation_items', 'quotation_id', $s['qoIds']);
        $chunkDel('quotations', 'id', $s['qoIds']);

        // 5. Transfers, Adjustments, Opening Stock
        $chunkDel('stock_transfer_items', 'stock_transfer_id', $s['stIds']);
        $chunkDel('stock_transfers', 'id', $s['stIds']);
        $chunkDel('stock_adjustment_items', 'stock_adjustment_id', $s['saIds']);
        $chunkDel('stock_adjustments', 'id', $s['saIds']);

        if ($warehouseIds !== []) {
            DB::table('stock_movements')->whereIn('warehouse_id', $warehouseIds)->where('meta->legacy_opening', $source)->delete();
            DB::table('inventory_stocks')
                ->whereIn('warehouse_id', $warehouseIds)
                ->when($preserveV2, fn ($q) => $q
                    ->whereNotExists(fn ($r) => $r->from('stock_reservations')->whereColumn('stock_reservations.warehouse_id', 'inventory_stocks.warehouse_id')->whereColumn('stock_reservations.product_id', 'inventory_stocks.product_id'))
                    ->whereNotExists(fn ($m) => $m->from('stock_movements')->whereColumn('stock_movements.warehouse_id', 'inventory_stocks.warehouse_id')->whereColumn('stock_movements.product_id', 'inventory_stocks.product_id')->whereNull('stock_movements.deleted_at')->whereNull('stock_movements.meta->legacy_opening')))
                ->delete();
        }
    }
}
