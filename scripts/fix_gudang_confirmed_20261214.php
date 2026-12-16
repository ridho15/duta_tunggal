<?php

/**
 * Eksekusi penyesuaian stok berdasarkan konfirmasi gudang 14 Des 2026:
 * 1. PTBB013081 @ DUTA-K12: Verifikasi posisi live (JANGAN batalkan ADJ-20261212-009 bila sudah 123 akibat ST-20261214-0013!).
 * 2. DTNL001002 @ SO-00467 (DO #588): Pindah gudang keluar dari DUTA (wh=2) -> DUTA-K01.4 (wh=19) (+12 di DUTA, -12 di DUTA-K01.4).
 * 3. CR-2026-0002: Buat & selesaikan StockTransfer resmi (ETBG000016 x26 & STBG000016 x10) dari DUTA-K11.02 (wh=40) -> DUTA-K01.2 (wh=17).
 *
 * Mode default: --dry-run (READ-ONLY). Gunakan --execute untuk menerapkan ke DB.
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\DeliveryOrder;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\SaleOrderItem;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Services\StockTransferService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$execute = in_array('--execute', $argv ?? [], true);
$dryRun = !$execute;

echo "====================================================================\n";
echo "KOREKSI STOK KONFIRMASI GUDANG (2026-12-14) | MODE: " . ($dryRun ? 'DRY-RUN' : 'EXECUTE') . "\n";
echo "====================================================================\n";

$superAdmin = User::find(1);
if (!$superAdmin) {
    fwrite(STDERR, "FATAL: User ID 1 tidak ditemukan.\n");
    exit(1);
}
if (!$dryRun) {
    Auth::login($superAdmin);
}

// -----------------------------------------------------------------------------
// 1. PTBB013081 @ DUTA-K12 (CEK GUARDRAIL KONFLIK ST-20261214-0013)
// -----------------------------------------------------------------------------
echo "\n--- 1. PTBB013081 @ DUTA-K12 ---\n";
$ptbbId = DB::table('products')->whereRaw('LOWER(sku) = ?', ['ptbb013081'])->value('id');
$adj009 = StockAdjustment::where('adjustment_number', 'ADJ-20261212-009')->first();
$k12Stock = $ptbbId ? (float) InventoryStock::where('product_id', $ptbbId)->where('warehouse_id', 21)->whereNull('deleted_at')->sum('qty_available') : 0;
$st13Exists = StockMovement::where('reference_id', 'ST-20261214-0013')->where('product_id', $ptbbId)->where('warehouse_id', 21)->whereNull('deleted_at')->exists();

if (abs($k12Stock - 123.0) < 0.01 && $st13Exists) {
    echo "[HOLD] Stok PTBB013081 di DUTA-K12 SAAT INI SUDAH {$k12Stock} (== V1 123 == fisik 123) karena transfer retur CR-2026-0013 via ST-20261214-0013 (+8 pd 13:17 WIB). ADJ-20261212-009 (id={$adj009?->id}) TIDAK dibatalkan agar stok tidak melonjak jadi 131.\n";
} elseif ($adj009 && $adj009->status === 'approved' && abs($k12Stock - 115.0) < 0.01) {
    echo "[READY] Stok saat ini {$k12Stock}; perlu konfirmasi apakah membatalkan ADJ-20261212-009.\n";
} else {
    echo "[INFO] Posisi PTBB013081 DUTA-K12 = {$k12Stock}, status ADJ-20261212-009 = {$adj009?->status}.\n";
}

// -----------------------------------------------------------------------------
// 2. DTNL001002: PINDAH GUDANG KELUAR SO-00467 (DO #588) DUTA (2) -> DUTA-K01.4 (19)
// -----------------------------------------------------------------------------
echo "\n--- 2. DTNL001002 SO-00467 (DO #588) DUTA -> DUTA-K01.4 ---\n";
$do588 = DeliveryOrder::withoutGlobalScopes()->find(588);
$soi446 = SaleOrderItem::find(639446);
$sm11191 = StockMovement::find(11191);
$dtnlId = 17325;

if (!$do588 || !$soi446 || !$sm11191) {
    echo "[BLOCKED] Data SO-00467 / DO#588 / SM#11191 tidak lengkap.\n";
} elseif ((int)$do588->warehouse_id === 19 && (int)$sm11191->warehouse_id === 19 && (int)$soi446->warehouse_id === 19) {
    $availK014 = (float) InventoryStock::where('product_id', $dtnlId)->where('warehouse_id', 19)->sum('qty_available');
    $availDuta = (float) InventoryStock::where('product_id', $dtnlId)->where('warehouse_id', 2)->sum('qty_available');
    echo "[SKIP] DO#588 & SM#11191 sudah tercatat di DUTA-K01.4 (19). Stok DTNL001002: DUTA-K01.4={$availK014}, DUTA={$availDuta}.\n";
} elseif ($dryRun) {
    $availK014 = (float) InventoryStock::where('product_id', $dtnlId)->where('warehouse_id', 19)->sum('qty_available');
    $availDuta = (float) InventoryStock::where('product_id', $dtnlId)->where('warehouse_id', 2)->sum('qty_available');
    echo "[READY] Pindah DO#588 ({$do588->do_number}) & SM#11191 (qty=12) dari DUTA (avail={$availDuta}) -> DUTA-K01.4 (avail={$availK014}). Perkiraan hasil: DUTA-K01.4=" . ($availK014 - 12) . ", DUTA=" . ($availDuta + 12) . ".\n";
} else {
    $res2 = DB::transaction(function () use ($do588, $soi446, $sm11191, $dtnlId) {
        $lockedDo = DeliveryOrder::withoutGlobalScopes()->lockForUpdate()->findOrFail(588);
        $lockedSoi = SaleOrderItem::lockForUpdate()->findOrFail(639446);
        $lockedSm = StockMovement::lockForUpdate()->findOrFail(11191);
        $stockDuta = InventoryStock::where('product_id', $dtnlId)->where('warehouse_id', 2)->whereNull('rak_id')->lockForUpdate()->firstOrFail();
        $stockK014 = InventoryStock::where('product_id', $dtnlId)->where('warehouse_id', 19)->whereNull('rak_id')->lockForUpdate()->firstOrFail();

        $qty = (float) $lockedSm->quantity; // 12
        $lockedDo->forceFill(['warehouse_id' => 19])->saveQuietly();
        $lockedSoi->forceFill(['warehouse_id' => 19])->saveQuietly();
        $lockedSm->forceFill([
            'warehouse_id' => 19,
            'notes' => trim((string)$lockedSm->notes) . ' [Koreksi gudang keluar DUTA -> DUTA-K01.4 sesuai konfirmasi 14 Des 2026]',
        ])->saveQuietly();

        $stockDuta->increment('qty_available', $qty);
        $stockK014->decrement('qty_available', $qty);

        return [
            'duta' => (float) $stockDuta->fresh()->qty_available,
            'k014' => (float) $stockK014->fresh()->qty_available,
        ];
    });
    echo "[DONE] DO#588 ({$do588->do_number}) dipindah ke DUTA-K01.4. Stok DTNL001002 kini: DUTA-K01.4={$res2['k014']}, DUTA={$res2['duta']}.\n";
}

// -----------------------------------------------------------------------------
// 3. CR-2026-0002: PINDAH ETBG000016 x26 & STBG000016 x10 (DUTA-K11.02 [40] -> DUTA-K01.2 [17])
// -----------------------------------------------------------------------------
echo "\n--- 3. CR-2026-0002 TRANSFER DUTA-K11.02 (40) -> DUTA-K01.2 (17) ---\n";
$existingStCr2 = StockTransfer::withoutGlobalScopes()
    ->where('from_warehouse_id', 40)
    ->where('to_warehouse_id', 17)
    ->where('status', 'Completed')
    ->where('notes', 'like', '%CR-2026-0002%')
    ->first();

$etbgK11 = (float) InventoryStock::where('product_id', 1109)->where('warehouse_id', 40)->whereNull('deleted_at')->sum('qty_available');
$stbgK11 = (float) InventoryStock::where('product_id', 4936)->where('warehouse_id', 40)->whereNull('deleted_at')->sum('qty_available');
$etbgK012 = (float) InventoryStock::where('product_id', 1109)->where('warehouse_id', 17)->whereNull('deleted_at')->sum('qty_available');
$stbgK012 = (float) InventoryStock::where('product_id', 4936)->where('warehouse_id', 17)->whereNull('deleted_at')->sum('qty_available');

if ($existingStCr2) {
    echo "[SKIP] Transfer CR-2026-0002 sudah selesai: {$existingStCr2->transfer_number} (id={$existingStCr2->id}). Stok saat ini DUTA-K11.02 (ETBG={$etbgK11}, STBG={$stbgK11}) | DUTA-K01.2 (ETBG={$etbgK012}, STBG={$stbgK012}).\n";
} elseif ($etbgK11 < 26 || $stbgK11 < 10) {
    echo "[BLOCKED] Stok di DUTA-K11.02 tidak mencukupi (ETBG={$etbgK11}, STBG={$stbgK11}).\n";
} elseif ($dryRun) {
    echo "[READY] Buat & selesaikan StockTransfer DUTA-K11.02 -> DUTA-K01.2: ETBG000016 x26 (K11.02 {$etbgK11}->0, K01.2 {$etbgK012}->" . ($etbgK012 + 26) . ") & STBG000016 x10 (K11.02 {$stbgK11}->0, K01.2 {$stbgK012}->" . ($stbgK012 + 10) . ").\n";
} else {
    /** @var StockTransferService $stService */
    $stService = app(StockTransferService::class);
    $stDone = DB::transaction(function () use ($stService, $superAdmin) {
        $st = StockTransfer::create([
            'transfer_number' => $stService->generateTransferNumber(),
            'cabang_id' => 2,
            'from_warehouse_id' => 40,
            'to_warehouse_id' => 17,
            'transfer_date' => now()->toDateString(),
            'status' => 'Request',
            'notes' => 'Pemindahan fisik barang retur CR-2026-0002 dari DUTA-K11.02 ke DUTA-K01.2 (konfirmasi gudang 14 Des 2026)',
            'created_by' => $superAdmin->id,
        ]);
        $item1 = StockTransferItem::create([
            'stock_transfer_id' => $st->id,
            'product_id' => 1109, // ETBG000016
            'quantity' => 26,
            'from_warehouse_id' => 40,
            'to_warehouse_id' => 17,
        ]);
        $item2 = StockTransferItem::create([
            'stock_transfer_id' => $st->id,
            'product_id' => 4936, // STBG000016
            'quantity' => 10,
            'from_warehouse_id' => 40,
            'to_warehouse_id' => 17,
        ]);

        $st = $stService->approveStockTransfer($st);
        $shipment = $stService->shipTransfer($st, [$item1->id => 26, $item2->id => 10], 'Pemindahan fisik retur CR-2026-0002', $superAdmin->id);
        $stService->receiveShipment($shipment, $superAdmin->id);

        return $st->fresh();
    });
    echo "[DONE] Terbit & Completed StockTransfer {$stDone->transfer_number} (id={$stDone->id}).\n";
}

$gl = JournalEntry::whereNull('deleted_at')->selectRaw('COUNT(*) AS rows_cnt, COALESCE(SUM(debit),0) AS tot_d, COALESCE(SUM(credit),0) AS tot_c')->first();
echo "\nGL Check: {$gl->rows_cnt} baris | Debit=" . number_format((float)$gl->tot_d, 2, '.', ',') . " | Kredit=" . number_format((float)$gl->tot_c, 2, '.', ',') . " | Selisih=" . number_format((float)$gl->tot_d - (float)$gl->tot_c, 2, '.', ',') . "\n";
