<?php

namespace App\Services;

use App\Http\Middleware\LockWarehouseDuringOpname;
use App\Models\ChartOfAccount;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\UnitBreakdown;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pecah Satuan / ecer (Ko Handy 10 Des 2026).
 *
 * Satu langkah, langsung berlaku: barang asal keluar (manufacture_out, nilai = qty asal x HPP asal) dan barang hasil masuk
 * (manufacture_in, nilai = nilai asal + biaya produksi) di gudang tujuan (satu cabang dengan gudang asal, boleh sama). HPP rata-rata barang hasil dihitung ulang dari
 * nilai itu, sehingga Σ qty x HPP tetap sama dengan saldo persediaan.
 * Jurnal: Dr persediaan hasil / Cr persediaan asal (hanya bila akunnya berbeda), dan Dr persediaan hasil / Cr Kas-Bank
 * untuk biaya produksi (kemasan, ongkos; per unit hasil atau total).
 */
class UnitBreakdownService
{
    public function create(array $data, int $userId): UnitBreakdown
    {
        return DB::transaction(function () use ($data, $userId) {
            $from = Product::withoutGlobalScopes()->lockForUpdate()->findOrFail($data['from_product_id']);
            $to = Product::withoutGlobalScopes()->lockForUpdate()->findOrFail($data['to_product_id']);
            $warehouse = Warehouse::findOrFail($data['warehouse_id']);
            $toWarehouse = Warehouse::findOrFail($data['to_warehouse_id'] ?? $data['warehouse_id']);
            if ((int) $toWarehouse->cabang_id !== (int) $warehouse->cabang_id) {
                throw ValidationException::withMessages(['to_warehouse_id' => "Gudang tujuan {$toWarehouse->name} beda cabang dengan gudang asal {$warehouse->name}. Pecah di gudang asal dulu, lalu kirim lewat Mutasi Antar Gudang supaya ada bukti kirim & terima."]);
            }
            $opname = LockWarehouseDuringOpname::activeOpnameFor([$warehouse->id, $toWarehouse->id]);
            if ($opname) {
                $locked = (int) $opname->warehouse_id === (int) $warehouse->id ? $warehouse->name : $toWarehouse->name;
                throw ValidationException::withMessages(['warehouse_id' => "Gudang {$locked} sedang stock opname ({$opname->opname_number}). Pecah satuan di gudang ini dikunci sampai opname disetujui atau dibatalkan."]);
            }
            $fromQty = round((float) $data['from_qty'], 2);
            $toQty = round((float) $data['to_qty'], 2);

            if ($from->id === $to->id) {
                throw ValidationException::withMessages(['to_product_id' => 'Barang hasil harus berbeda dari barang asal. Untuk satu kode barang dengan dua satuan, stok tidak perlu dipecah.']);
            }
            $hpp = (float) $from->cost_price;
            if ($hpp <= 0) {
                throw ValidationException::withMessages(['from_product_id' => "HPP {$from->name} masih 0, sehingga nilai barang hasil tidak bisa dihitung. Isi HPP di Master Produk dulu."]);
            }
            $free = InventoryStock::freeQtyFor($from->id, $warehouse->id, $data['from_rak_id'] ?? null, lock: true);
            if ($free + 0.0001 < $fromQty) {
                throw ValidationException::withMessages(['from_qty' => sprintf('Stok %s di %s tidak cukup: tersedia %s, dipecah %s.', $from->name, $warehouse->name, formatNumber($free), formatNumber($fromQty))]);
            }

            $value = round($fromQty * $hpp, 2);

            $costMode = $data['cost_mode'] ?? null;
            $costInput = round(max(0, (float) ($data['cost_input'] ?? 0)), 2);
            $productionCost = match (true) {
                $costInput <= 0 => 0.0,
                $costMode === 'per_unit' => round($costInput * $toQty, 2),
                $costMode === 'total' => $costInput,
                default => throw ValidationException::withMessages(['cost_mode' => 'Pilih cara hitung biaya produksi: per unit hasil atau total.']),
            };
            $costCoa = null;
            if ($productionCost > 0) {
                $costCoa = ChartOfAccount::query()->cashBank()->whereKey($data['cost_coa_id'] ?? 0)->first();
                if (! $costCoa) {
                    throw ValidationException::withMessages(['cost_coa_id' => 'Pilih akun Kas/Bank yang membayar biaya produksi.']);
                }
            }
            $toValue = round($value + $productionCost, 2);

            // HPP rata-rata barang hasil dihitung dari stok SEBELUM barang hasil masuk.
            $qtyBefore = max(0.0, (float) InventoryStock::query()->where('product_id', $to->id)->sum('qty_available'));
            $costBefore = (float) $to->cost_price;
            $newCost = ($qtyBefore > 0 && $costBefore > 0) ? (($qtyBefore * $costBefore) + $toValue) / ($qtyBefore + $toQty) : $toValue / $toQty;

            $breakdown = UnitBreakdown::create([
                'breakdown_number' => $this->nextNumber($data['date']),
                'date' => $data['date'],
                'warehouse_id' => $warehouse->id,
                'to_warehouse_id' => $toWarehouse->id,
                'from_product_id' => $from->id,
                'from_rak_id' => $data['from_rak_id'] ?? null,
                'from_qty' => $fromQty,
                'to_product_id' => $to->id,
                'to_rak_id' => $data['to_rak_id'] ?? null,
                'to_qty' => $toQty,
                'value' => $value,
                'cost_mode' => $productionCost > 0 ? $costMode : null,
                'cost_input' => $productionCost > 0 ? $costInput : 0,
                'production_cost' => $productionCost,
                'cost_coa_id' => $costCoa?->id,
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            $note = "Pecah satuan {$breakdown->breakdown_number}: {$from->name} " . formatNumber($fromQty) . ' -> ' . $to->name . ' ' . formatNumber($toQty);
            foreach ([['manufacture_out', $from->id, $warehouse->id, $breakdown->from_rak_id, $fromQty, $value], ['manufacture_in', $to->id, $toWarehouse->id, $breakdown->to_rak_id, $toQty, $toValue]] as [$type, $productId, $warehouseId, $rakId, $qty, $movementValue]) {
                StockMovement::create([
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'rak_id' => $rakId,
                    'quantity' => $qty,
                    'value' => $movementValue,
                    'type' => $type,
                    'reference_id' => $breakdown->breakdown_number,
                    'date' => $breakdown->date,
                    'notes' => $note,
                    'from_model_type' => UnitBreakdown::class,
                    'from_model_id' => $breakdown->id,
                    'meta' => ['unit_breakdown' => true],
                ]);
            }

            $to->forceFill(['cost_price' => round($newCost, 4)])->saveQuietly();

            $fromCoa = $from->resolveInventoryCoaOrDefault();
            $toCoa = $to->resolveInventoryCoaOrDefault();
            if (! $fromCoa || ! $toCoa) {
                throw ValidationException::withMessages(['from_product_id' => 'Akun persediaan barang asal atau hasil belum diatur di Master Produk.']);
            }
            $lines = [];
            if ($fromCoa->id !== $toCoa->id) {
                $lines[] = [$toCoa->id, $value, 0];
                $lines[] = [$fromCoa->id, 0, $value];
            }
            if ($productionCost > 0) {
                $lines[] = [$toCoa->id, $productionCost, 0];
                $lines[] = [$costCoa->id, 0, $productionCost];
            }
            foreach ($lines as [$coaId, $debit, $credit]) {
                JournalEntry::create([
                    'coa_id' => $coaId,
                    'date' => $breakdown->date,
                    'reference' => $breakdown->breakdown_number,
                    'description' => $note,
                    'debit' => $debit,
                    'credit' => $credit,
                    'journal_type' => 'inventory',
                    'cabang_id' => $warehouse->cabang_id,
                    'source_type' => UnitBreakdown::class,
                    'source_id' => $breakdown->id,
                ]);
            }

            return $breakdown;
        });
    }

    private function nextNumber(string $date): string
    {
        $prefix = 'PS-' . date('Ymd', strtotime($date)) . '-';
        $last = UnitBreakdown::where('breakdown_number', 'like', $prefix . '%')->lockForUpdate()->orderByDesc('breakdown_number')->value('breakdown_number');

        return $prefix . str_pad((string) ((int) substr((string) $last, -4) + 1), 4, '0', STR_PAD_LEFT);
    }
}
