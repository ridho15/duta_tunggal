<?php

declare(strict_types=1);

/**
 * Pertahankan 10 SO V2 9 Des (SO-00130, SO-00157..00164, SO-00166) beserta DO/SJ/Invoice/GL operasional,
 * soft-delete 10 pasangan LEGACY-SO-DUA-000562xx / LEGACY-INV-SO-duabelas-562xx + AR/Ageing-nya,
 * catat jejak V1 pada SO/Invoice V2, dan koreksi saldo awal stok (+428 unit) agar tidak terpotong 2x.
 *
 * Prasyarat --execute: ke-10 SO/DO/SJ/Invoice V2 harus dalam kondisi aktif (jika 8 SO masih canceled,
 * restore backup_v2_operasional_20261214_000108.sql.gz terlebih dulu sebelum --execute).
 *
 * Mode default: --dry-run (READ-ONLY).
 */

$basePath = is_file(__DIR__ . '/../vendor/autoload.php') ? dirname(__DIR__) : getcwd();
require $basePath . '/vendor/autoload.php';
$app = require $basePath . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AccountReceivable;
use App\Models\AgeingSchedule;
use App\Models\CreditNote;
use App\Models\CustomerReceiptItem;
use App\Models\DeliveryOrder;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SaleOrder;
use App\Models\SaleOrderItem;
use App\Models\StockMovement;
use App\Services\DeliveryShipments;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$args = array_slice($argv ?? [], 1);
$execute = in_array('--execute', $args, true);
$actorId = 2; // Super Admin

foreach ($args as $arg) {
    if (str_starts_with($arg, '--actor=')) {
        $actorId = (int) substr($arg, strlen('--actor='));
    }
}

$cabangId = 2;
$pairs = [
    ['so' => 'SO-00130', 'inv' => 'INV-20261213-0051', 'leg_id' => 56253, 'v1_ref' => 'SL20261207-BYN7'],
    ['so' => 'SO-00157', 'inv' => 'INV-20261213-0048', 'leg_id' => 56237, 'v1_ref' => 'SL20261207-W0MD'],
    ['so' => 'SO-00158', 'inv' => 'INV-20261213-0047', 'leg_id' => 56263, 'v1_ref' => 'SL20261207-6R33'],
    ['so' => 'SO-00159', 'inv' => 'INV-20261213-0046', 'leg_id' => 56262, 'v1_ref' => 'SL20261207-DBEV'],
    ['so' => 'SO-00160', 'inv' => 'INV-20261213-0045', 'leg_id' => 56258, 'v1_ref' => 'SL20261207-OPCE'],
    ['so' => 'SO-00161', 'inv' => 'INV-20261213-0044', 'leg_id' => 56256, 'v1_ref' => 'SL20261207-7ZPG'],
    ['so' => 'SO-00162', 'inv' => 'INV-20261213-0042', 'leg_id' => 56251, 'v1_ref' => 'SL20261207-UN8M'],
    ['so' => 'SO-00163', 'inv' => 'INV-20261213-0041', 'leg_id' => 56249, 'v1_ref' => 'SL20261207-FANY'],
    ['so' => 'SO-00164', 'inv' => 'INV-20261213-0040', 'leg_id' => 56244, 'v1_ref' => 'SL20261207-EKEA'],
    ['so' => 'SO-00166', 'inv' => 'INV-20261213-0039', 'leg_id' => 56223, 'v1_ref' => 'SL20261207-V02K'],
];

$rp = fn (float|int|string|null $n): string => number_format((float) ($n ?? 0), 2, ',', '.');

echo str_repeat('=', 88) . "\n";
echo 'PERTAHANKAN 10 SO V2 9 DES & SOFT-DELETE 10 LEGACY + KOREKSI STOK | MODE: ' . ($execute ? 'EXECUTE (WRITE)' : 'DRY-RUN (READ-ONLY)') . "\n";
echo 'Waktu: ' . date('Y-m-d H:i:s') . ' | DB: ' . DB::connection()->getDatabaseName() . "\n";
echo str_repeat('=', 88) . "\n";

$shipments = app(DeliveryShipments::class);

$readyPairs = [];
$needsRestorePairs = [];
$skippedPairs = [];
$blockedPairs = [];

$stockCorrectionLines = []; // baris adjustment_in yang belum diposting

foreach ($pairs as $p) {
    $legId = $p['leg_id'];
    $legSoNum = 'LEGACY-SO-DUA-' . str_pad((string) $legId, 8, '0', STR_PAD_LEFT);
    $legInvNum = 'LEGACY-INV-SO-duabelas-' . $legId;
    $koreksiRef = 'KOREKSI-MIG-' . $legId;

    $v2So = SaleOrder::withoutGlobalScopes()->where('so_number', $p['so'])->first();
    $v2Inv = Invoice::withoutGlobalScopes()->where('invoice_number', $p['inv'])->first();
    $legSo = SaleOrder::withoutGlobalScopes()->withTrashed()->where('so_number', $legSoNum)->first();
    $legInv = Invoice::withoutGlobalScopes()->withTrashed()->where('invoice_number', $legInvNum)->first();

    if (! $v2So || ! $v2Inv || ! $legSo || ! $legInv) {
        $blockedPairs[] = ['target' => $p['so'], 'reason' => "SO/Invoice V2 atau LEGACY ({$legInvNum}) tidak ditemukan"];
        continue;
    }

    if ((int) $v2Inv->sale_order_id !== (int) $v2So->id) {
        $blockedPairs[] = ['target' => $p['so'], 'reason' => "{$p['inv']} bukan milik {$p['so']}"];
        continue;
    }

    // Ambil DO & DOI untuk perhitungan qty koreksi saldo awal stok (1x per barang keluar)
    $dos = $v2So->deliveryOrder()->get();
    $doiSources = [];
    foreach ($dos as $do) {
        foreach ($shipments->sources($do) as $src) {
            $doiSources[] = [
                'do_number' => $do->do_number,
                'product_id' => (int) $src['item']->product_id,
                'sku' => (string) ($src['item']->product?->sku ?? ''),
                'warehouse_id' => (int) $src['warehouse_id'],
                'rak_id' => $src['rak_id'],
                'quantity' => (float) $src['quantity'],
                'unit_cost' => (float) ($src['item']->unit_cost ?: $src['item']->product?->cost_price ?: 0),
            ];
        }
    }

    $koreksiExistCnt = StockMovement::whereNull('deleted_at')->where('reference_id', $koreksiRef)->count();
    $legDeleted = $legSo->trashed() && $legInv->trashed();
    $v2Active = $v2So->status !== 'canceled' && ! in_array(strtolower((string) $v2Inv->status), ['cancelled', 'canceled'], true);

    if ($legDeleted && $koreksiExistCnt > 0 && $v2Active) {
        $skippedPairs[] = ['target' => $p['so'], 'reason' => "{$legInvNum} sudah soft-delete & koreksi stok {$koreksiRef} sudah ada"];
        continue;
    }

    // Pastikan LEGACY belum dibayar / belum punya CN / belum punya jurnal GL / belum punya DO
    if (! $legInv->trashed()) {
        $hasCri = CustomerReceiptItem::where('invoice_id', $legInv->id)
            ->whereNull('deleted_at')
            ->whereHas('customerReceipt', fn ($q) => $q->whereNull('deleted_at')->whereNotIn('status', ['Cancelled', 'cancelled']))
            ->exists();
        $hasCn = CreditNote::where('invoice_id', $legInv->id)->whereNull('deleted_at')->where('status', '!=', 'void')->exists();
        $hasJe = JournalEntry::whereNull('deleted_at')->where('source_type', Invoice::class)->where('source_id', $legInv->id)->exists();
        $legArPaid = (float) AccountReceivable::where('invoice_id', $legInv->id)->whereNull('deleted_at')->sum('paid');
        if ($hasCri || $hasCn || $hasJe || $legArPaid > 0.01) {
            $blockedPairs[] = ['target' => $p['so'], 'reason' => "{$legInvNum} sudah punya CR/CN/Jurnal/Paid"];
            continue;
        }
    }
    $legHasDo = DB::table('delivery_sales_orders')->whereNull('deleted_at')->where('sales_order_id', $legSo->id)->exists();
    if ($legHasDo) {
        $blockedPairs[] = ['target' => $p['so'], 'reason' => "{$legSoNum} ternyata memiliki DO di V2"];
        continue;
    }

    if (! $v2Active) {
        $needsRestorePairs[] = [
            'so' => $v2So,
            'inv' => $v2Inv,
            'leg_so' => $legSo,
            'leg_inv' => $legInv,
            'leg_id' => $legId,
            'v1_ref' => $p['v1_ref'],
            'koreksi_ref' => $koreksiRef,
            'doi_sources' => $doiSources,
            'koreksi_exist' => $koreksiExistCnt > 0,
        ];
        continue;
    }

    $readyPairs[] = [
        'so' => $v2So,
        'inv' => $v2Inv,
        'leg_so' => $legSo,
        'leg_inv' => $legInv,
        'leg_id' => $legId,
        'v1_ref' => $p['v1_ref'],
        'koreksi_ref' => $koreksiRef,
        'doi_sources' => $doiSources,
        'koreksi_exist' => $koreksiExistCnt > 0,
    ];
}

// Agregasi stok koreksi yang akan ditambahkan (baik untuk READY maupun gabungan simulasi total 10 pasang)
$allPlanned = array_merge($readyPairs, $needsRestorePairs);
$aggStockAll = [];
$totLegacyRp = 0.0;
$totV2Rp = 0.0;
$totQtyAll = 0.0;
foreach ($allPlanned as $item) {
    $totLegacyRp += (float) $item['leg_inv']->total;
    $totV2Rp += (float) $item['inv']->total;
    if (! $item['koreksi_exist']) {
        foreach ($item['doi_sources'] as $src) {
            $key = $src['product_id'] . '|' . $src['warehouse_id'];
            $aggStockAll[$key] = ($aggStockAll[$key] ?? 0.0) + $src['quantity'];
            $totQtyAll += $src['quantity'];
        }
    }
}

echo "--- RINGKASAN VALIDASI (10 PASANG) ---\n";
echo sprintf("  READY LANGSUNG         : %d pasang\n", count($readyPairs));
echo sprintf("  PERLU RESTORE 00:01:08 : %d pasang (saat ini masih canceled dari batch sebelumnya)\n", count($needsRestorePairs));
echo sprintf("  SKIPPED                : %d pasang\n", count($skippedPairs));
echo sprintf("  BLOCKED                : %d pasang\n", count($blockedPairs));
echo sprintf(
    "  TOTAL PAKET 10 PASANG  : Pertahankan V2 Rp %s | Soft-delete LEGACY Rp %s | Koreksi Saldo Awal Stok: +%s unit (%d SKU x gudang)\n\n",
    $rp($totV2Rp),
    $rp($totLegacyRp),
    number_format($totQtyAll, 0, ',', '.'),
    count($aggStockAll)
);

if ($readyPairs) {
    echo "--- PASANGAN READY LANGSUNG (" . count($readyPairs) . ") ---\n";
    foreach ($readyPairs as $it) {
        $q = array_sum(array_column($it['doi_sources'], 'quantity'));
        echo sprintf("  [READY] keep %s (%s, Rp %13s) | del %s (Rp %13s) | +%s unit | v1=%s\n",
            $it['so']->so_number, $it['inv']->invoice_number, $rp($it['inv']->total),
            $it['leg_inv']->invoice_number, $rp($it['leg_inv']->total), number_format($q, 0, ',', '.'), $it['v1_ref']);
    }
    echo "\n";
}

if ($needsRestorePairs) {
    echo "--- PASANGAN MENUNGGU RESTORE 20261214_000108 (" . count($needsRestorePairs) . ") ---\n";
    foreach ($needsRestorePairs as $it) {
        $q = array_sum(array_column($it['doi_sources'], 'quantity'));
        echo sprintf("  [WAIT-RESTORE] keep %s (%s=%s, Rp %13s) | del %s (Rp %13s) | +%s unit | v1=%s\n",
            $it['so']->so_number, $it['inv']->invoice_number, $it['inv']->status, $rp($it['inv']->total),
            $it['leg_inv']->invoice_number, $rp($it['leg_inv']->total), number_format($q, 0, ',', '.'), $it['v1_ref']);
    }
    echo "\n";
}

if ($aggStockAll) {
    echo "--- RENCANA KOREKSI SALDO AWAL STOK (SIMULASI SETELAH RESTORE 00:01:08, " . count($aggStockAll) . " BARIS) ---\n";
    foreach ($aggStockAll as $key => $qty) {
        [$pid, $wid] = array_map('intval', explode('|', $key));
        $info = DB::selectOne("SELECT p.sku, w.kode AS gudang, COALESCE(ist.qty_available,0) AS avail FROM products p CROSS JOIN warehouses w LEFT JOIN inventory_stocks ist ON ist.product_id=p.id AND ist.warehouse_id=w.id AND ist.deleted_at IS NULL WHERE p.id=? AND w.id=?", [$pid, $wid]);
        echo sprintf("  %-12s | %-10s | qty_saat_ini=%5s | koreksi=+%s\n", $info->sku, $info->gudang, $info->avail, $qty);
    }
    echo "\n";
}

if ($skippedPairs) {
    echo "--- DAFTAR SKIPPED ---\n";
    foreach ($skippedPairs as $s) echo "  [SKIP] {$s['target']}: {$s['reason']}\n";
    echo "\n";
}
if ($blockedPairs) {
    echo "--- DAFTAR BLOCKED ---\n";
    foreach ($blockedPairs as $b) echo "  [BLOCKED] {$b['target']}: {$b['reason']}\n";
    echo "\n";
}

if (count($blockedPairs) > 0) {
    echo "PERINGATAN: Ada item BLOCKED.\n";
    exit($execute ? 2 : 0);
}

if (! $execute) {
    echo "[DRY-RUN SELESAI] Tidak ada data yang diubah.\n";
    if (count($needsRestorePairs) > 0) {
        echo "Catatan: " . count($needsRestorePairs) . " SO saat ini masih berstatus canceled. Pada tahap eksekusi, restore backup_v2_operasional_20261214_000108.sql.gz dulu agar seluruh 10 SO kembali READY sebelum --execute.\n";
    }
    exit(0);
}

if (count($needsRestorePairs) > 0) {
    fwrite(STDERR, "GAGAL EXECUTE: Masih ada " . count($needsRestorePairs) . " SO V2 berstatus canceled/cancelled. Restore backup_v2_operasional_20261214_000108.sql.gz lebih dulu.\n");
    exit(2);
}

if (count($readyPairs) === 0) {
    echo "[EXECUTE] Tidak ada item READY yang perlu diproses.\n";
    exit(0);
}

// Snapshot stok sebelum transaksi untuk asersi
$stockBefore = [];
foreach ($aggStockAll as $key => $qty) {
    [$pid, $wid] = array_map('intval', explode('|', $key));
    $row = DB::selectOne('SELECT COALESCE(SUM(qty_available),0) AS avail FROM inventory_stocks WHERE deleted_at IS NULL AND product_id=? AND warehouse_id=?', [$pid, $wid]);
    $stockBefore[$key] = (float) $row->avail;
}

echo "--- MENJALANKAN EKSEKUSI DALAM TRANSAKSI DATABASE ---\n";
Auth::loginUsingId($actorId);

$deletedLegSoIds = [];
$deletedLegInvIds = [];
$koreksiRefs = [];

DB::transaction(function () use (
    $readyPairs, $cabangId, $aggStockAll, $stockBefore,
    &$deletedLegSoIds, &$deletedLegInvIds, &$koreksiRefs
) {
    foreach ($readyPairs as $it) {
        /** @var SaleOrder $v2So */
        $v2So = $it['so'];
        /** @var Invoice $v2Inv */
        $v2Inv = $it['inv'];
        /** @var SaleOrder $legSo */
        $legSo = $it['leg_so'];
        /** @var Invoice $legInv */
        $legInv = $it['leg_inv'];
        $legId = $it['leg_id'];
        $v1Ref = $it['v1_ref'];
        $koreksiRef = $it['koreksi_ref'];

        // 1. Catat jejak V1 pada SO & Invoice V2 agar terlacak Finance
        if (empty($v2So->legacy_reference_number)) {
            $v2So->legacy_reference_number = $v1Ref;
        }
        $tagSo = "[Ref V1: {$v1Ref} / Ex {$legInv->invoice_number}]";
        if (! str_contains((string) $v2So->notes, $v1Ref)) {
            $v2So->notes = trim(($v2So->notes ? $v2So->notes . "\n" : '') . $tagSo);
        }
        $v2So->saveQuietly();

        // 2. Soft-delete Ageing, AR, Invoice LEGACY, SO Items & SO LEGACY
        $arIds = AccountReceivable::where('invoice_id', $legInv->id)->whereNull('deleted_at')->pluck('id')->all();
        if ($arIds) {
            AgeingSchedule::where('from_model_type', AccountReceivable::class)
                ->whereIn('from_model_id', $arIds)
                ->get()
                ->each->delete();

            AccountReceivable::whereIn('id', $arIds)->get()->each(function (AccountReceivable $ar) {
                $ar->forceFill(['remaining' => 0, 'remaining_original' => 0])->saveQuietly();
                $ar->delete();
            });
        }

        if (! $legInv->trashed()) {
            $legInv->forceFill([
                'status' => Invoice::STATUS_CANCELLED,
                'cancel_reason' => "Duplikat 7 Des digantikan oleh {$v2Inv->invoice_number} ({$v2So->so_number})",
                'cancelled_at' => now(),
                'cancelled_by' => Auth::id(),
            ])->saveQuietly();
            $legInv->delete();
        }

        SaleOrderItem::where('sale_order_id', $legSo->id)->whereNull('deleted_at')->get()->each->delete();
        if (! $legSo->trashed()) {
            $legSo->delete();
        }

        // 3. Tambahkan adjustment_in koreksi saldo awal migrasi (tanpa mengganggu GL HPP 5100.10 dari penjualan V2)
        if (! $it['koreksi_exist']) {
            foreach ($it['doi_sources'] as $src) {
                if ($src['quantity'] <= 0) {
                    continue;
                }
                StockMovement::create([
                    'product_id' => $src['product_id'],
                    'warehouse_id' => $src['warehouse_id'],
                    'rak_id' => $src['rak_id'],
                    'quantity' => $src['quantity'],
                    'value' => round($src['unit_cost'] * $src['quantity'], 2),
                    'type' => 'adjustment_in',
                    'date' => '2026-12-07 23:09:00',
                    'reference_id' => $koreksiRef,
                    'notes' => "Koreksi saldo awal migrasi V1 ({$v1Ref} sudah potong V1 7 Des, diproses ulang di V2 {$v2So->so_number} / {$src['do_number']})",
                ]);
            }
        }

        $deletedLegSoIds[] = $legSo->id;
        $deletedLegInvIds[] = $legInv->id;
        $koreksiRefs[] = $koreksiRef;
    }

    // Validasi ketat di dalam transaksi
    $invPh = implode(',', array_fill(0, count($deletedLegInvIds), '?'));
    $soPh = implode(',', array_fill(0, count($deletedLegSoIds), '?'));

    $leftLegInv = (int) DB::selectOne("SELECT COUNT(*) AS c FROM invoices WHERE deleted_at IS NULL AND id IN ({$invPh})", $deletedLegInvIds)->c;
    $leftLegAr = (int) DB::selectOne("SELECT COUNT(*) AS c FROM account_receivables WHERE deleted_at IS NULL AND invoice_id IN ({$invPh})", $deletedLegInvIds)->c;
    $leftLegSo = (int) DB::selectOne("SELECT COUNT(*) AS c FROM sale_orders WHERE deleted_at IS NULL AND id IN ({$soPh})", $deletedLegSoIds)->c;
    if ($leftLegInv !== 0 || $leftLegAr !== 0 || $leftLegSo !== 0) {
        throw new \RuntimeException("Validasi soft-delete LEGACY gagal: inv={$leftLegInv}, ar={$leftLegAr}, so={$leftLegSo}");
    }

    foreach ($aggStockAll as $key => $expectedAdd) {
        [$pid, $wid] = array_map('intval', explode('|', $key));
        $after = (float) DB::selectOne('SELECT COALESCE(SUM(qty_available),0) AS avail FROM inventory_stocks WHERE deleted_at IS NULL AND product_id=? AND warehouse_id=?', [$pid, $wid])->avail;
        $expAvail = $stockBefore[$key] + $expectedAdd;
        if (abs($after - $expAvail) > 0.001) {
            throw new \RuntimeException("Validasi stok koreksi gagal untuk {$key}: after={$after} vs exp={$expAvail}");
        }
    }

    $glBal = DB::selectOne('SELECT COALESCE(SUM(debit)-SUM(credit),0) AS diff FROM journal_entries WHERE deleted_at IS NULL AND cabang_id = ?', [$cabangId]);
    if (abs((float) $glBal->diff) > 0.01) {
        throw new \RuntimeException("Validasi GL tidak seimbang: diff={$glBal->diff}");
    }
});

echo sprintf("[OK] Selesai: %d SO/Invoice V2 dipertahankan aktif, %d LEGACY di-soft-delete, +%s unit saldo awal stok dikembalikan.\n",
    count($readyPairs), count($deletedLegInvIds), number_format($totQtyAll, 0, ',', '.'));
