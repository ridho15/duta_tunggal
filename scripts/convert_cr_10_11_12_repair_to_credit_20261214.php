<?php

/**
 * Konversi keputusan CR-2026-0010, CR-2026-0011, CR-2026-0012 dari `repair` -> `credit`
 * lalu memproses pengembalian stok (CustomerReturnService::processCompletion)
 * dan menerbitkan Nota Kredit resmi (CreditNoteService::draftFromReturn + issue).
 *
 * Mode default: --dry-run (READ-ONLY). Gunakan --execute untuk menerapkan ke DB.
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AccountReceivable;
use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnItem;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\CreditNoteService;
use App\Services\CustomerReturnService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$execute = in_array('--execute', $argv ?? [], true);
$dryRun = !$execute;

echo "====================================================================\n";
echo "KONVERSI CR-2026-0010..0012 (REPAIR -> CREDIT) | MODE: " . ($dryRun ? 'DRY-RUN' : 'EXECUTE') . "\n";
echo "====================================================================\n";

$superAdmin = User::find(1);
$makerUser = User::find(2) ?? $superAdmin;
if (!$superAdmin) {
    fwrite(STDERR, "FATAL: User ID 1 tidak ditemukan.\n");
    exit(1);
}
if (!$dryRun) {
    Auth::login($superAdmin);
}

$crService = app(CustomerReturnService::class);
$cnService = app(CreditNoteService::class);

$targets = [
    ['id' => 3914, 'number' => 'CR-2026-0010', 'note' => 'Konfirmasi toko 14 Des 2026: barang kembali ke DTR-001 bisa dijual lagi -> deposit customer'],
    ['id' => 3915, 'number' => 'CR-2026-0011', 'note' => 'Konfirmasi toko 14 Des 2026: barang kembali ke DUTA-K01.2 bisa dijual lagi -> potong piutang'],
    ['id' => 3916, 'number' => 'CR-2026-0012', 'note' => 'Konfirmasi toko 14 Des 2026: barang kembali ke DUTA-K01.2 bisa dijual lagi -> deposit customer'],
];

foreach ($targets as $t) {
    /** @var CustomerReturn|null $cr */
    $cr = CustomerReturn::with(['customerReturnItems.product', 'invoice', 'warehouse', 'customer'])
        ->find($t['id']);

    if (!$cr || $cr->return_number !== $t['number']) {
        echo "[BLOCKED] {$t['number']} (id={$t['id']}) tidak ditemukan atau nomor tidak cocok.\n";
        continue;
    }

    $items = $cr->customerReturnItems;
    $allCredit = $items->isNotEmpty() && $items->every(fn ($i) => $i->decision === CustomerReturnItem::DECISION_CREDIT);
    $smCount = StockMovement::where('from_model_type', CustomerReturn::class)
        ->where('from_model_id', $cr->id)
        ->whereNull('deleted_at')
        ->count();
    $existingCn = CreditNote::where('customer_return_id', $cr->id)
        ->where('status', '!=', CreditNote::STATUS_VOID)
        ->whereNull('deleted_at')
        ->first();

    if ($allCredit && $smCount >= $items->count() && $existingCn && $existingCn->isIssued()) {
        echo "[SKIP] {$cr->return_number} sudah berstatus credit + stok masuk ({$smCount} mutasi) + CN {$existingCn->credit_note_number} issued (total={$existingCn->total}, ar={$existingCn->applied_to_ar}, dep={$existingCn->applied_to_deposit}).\n";
        continue;
    }

    $ar = AccountReceivable::where('invoice_id', $cr->invoice_id)->whereNull('deleted_at')->first();
    $itemSummary = $items->map(fn ($i) => ($i->product?->sku ?? $i->product_id) . " x{$i->quantity} [{$i->decision}]")->implode(', ');

    if ($dryRun) {
        echo "[READY] {$cr->return_number} | {$cr->customer?->name} | INV {$cr->invoice?->invoice_number} ({$cr->invoice?->status}, AR rem=" . ($ar?->remaining ?? '0') . ") | Gudang={$cr->warehouse?->kode} | Items: {$itemSummary} | sm={$smCount}, cn=" . ($existingCn?->credit_note_number ?? 'NONE') . "\n";
        continue;
    }

    $result = DB::transaction(function () use ($cr, $t, $crService, $cnService, $makerUser, $superAdmin) {
        $lockedCr = CustomerReturn::lockForUpdate()->findOrFail($cr->id);

        // 1. Pastikan semua item diset decision = credit
        CustomerReturnItem::where('customer_return_id', $lockedCr->id)
            ->update(['decision' => CustomerReturnItem::DECISION_CREDIT]);

        // 2. Pulihkan stok & jurnal Persediaan/HPP jika belum pernah masuk stok
        $hasSm = StockMovement::where('from_model_type', CustomerReturn::class)
            ->where('from_model_id', $lockedCr->id)
            ->whereNull('deleted_at')
            ->exists();

        $stockSummary = null;
        if (!$hasSm) {
            $lockedCr->forceFill([
                'status'            => CustomerReturn::STATUS_APPROVED,
                'stock_restored_at' => null,
                'completed_at'      => null,
            ])->saveQuietly();

            $stockSummary = $crService->processCompletion($lockedCr->fresh(['customerReturnItems.invoiceItem', 'customerReturnItems.product', 'invoice']));
        }

        // 3. Buat draf & terbitkan Nota Kredit resmi (deposit jika melebihi sisa AR)
        $cn = CreditNote::where('customer_return_id', $lockedCr->id)
            ->where('status', '!=', CreditNote::STATUS_VOID)
            ->whereNull('deleted_at')
            ->first();

        if (!$cn) {
            $cn = $cnService->draftFromReturn($lockedCr->fresh(), $makerUser, now()->toDateString());
        }
        if (!$cn->isIssued()) {
            $cn = $cnService->issue($cn, $superAdmin, [
                'excess_settlement' => CreditNote::SETTLEMENT_DEPOSIT,
                'override_reason'   => $t['note'],
            ]);
        }

        return ['stock' => $stockSummary, 'cn' => $cn];
    });

    /** @var CreditNote $cn */
    $cn = $result['cn'];
    $restored = $result['stock']['restored_qty'] ?? 0;
    echo "[DONE] {$cr->return_number} -> restored_qty={$restored} ({$cr->warehouse?->kode}) | CN {$cn->credit_note_number} issued | total={$cn->total}, to_ar={$cn->applied_to_ar}, to_deposit={$cn->applied_to_deposit}\n";
}

// Ringkasan pemeriksaan cepat GL global (read-only)
$gl = JournalEntry::whereNull('deleted_at')->selectRaw('COUNT(*) AS rows_cnt, COALESCE(SUM(debit),0) AS tot_d, COALESCE(SUM(credit),0) AS tot_c')->first();
echo "\nGL Check: {$gl->rows_cnt} baris | Debit=" . number_format((float)$gl->tot_d, 2, '.', ',') . " | Kredit=" . number_format((float)$gl->tot_c, 2, '.', ',') . " | Selisih=" . number_format((float)$gl->tot_d - (float)$gl->tot_c, 2, '.', ',') . "\n";
