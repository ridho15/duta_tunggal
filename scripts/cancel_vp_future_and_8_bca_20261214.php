<?php

declare(strict_types=1);

use App\Enums\PaymentStatus;
use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\AccountingPeriod;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\VendorPayment;
use App\Observers\VendorPaymentObserver;
use App\Services\CustomerReceiptCancellation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$args = array_slice($argv, 1);
$execute = in_array('--execute', $args, true);
$dryRun = ! $execute;

if ($dryRun && ! in_array('--dry-run', $args, true)) {
    fwrite(STDERR, "Usage: php scripts/cancel_vp_future_and_8_bca_20261214.php [--dry-run|--execute]\n");
    exit(1);
}

$actor = User::findOrFail(1);
Auth::login($actor);

$vpIds = [24973, 25040, 25041, 25042];
$rcIds = [267435, 267436, 267437, 267438, 267439, 267440, 267441, 267442];
$vpReason = 'Pembayaran bertanggal > 14 Des 2026 dibatalkan sementara (Opsi A) menunggu konfirmasi tanggal bayar sebenarnya dari Finance.';
$rcReason = 'Pelunasan Transfer BCA V1 (08-12 Des) dibatalkan sementara menunggu konfirmasi uang masuk rekening dari Finance.';

$fmt = fn ($n) => number_format((float) $n, 2, ',', '.');
$today = now()->toDateString();

echo "====================================================================\n";
echo 'PEMBATALAN 4 VP (>14 DES, OPSI A) & 8 RC TRANSFER BCA | MODE: ' . ($execute ? 'EXECUTE' : 'DRY-RUN') . "\n";
echo 'Waktu: ' . now()->format('Y-m-d H:i:s') . " | Actor: [{$actor->id}] {$actor->name}\n";
echo "====================================================================\n\n";

$stats = ['ready' => 0, 'done' => 0, 'skip' => 0, 'blocked' => 0];

echo "--- BAGIAN 1: 4 VENDOR PAYMENT (> 2026-12-14, OPSI A JURNAL PEMBALIK) ---\n";
$vpObserver = new VendorPaymentObserver();

foreach ($vpIds as $vpId) {
    /** @var VendorPayment|null $vp */
    $vp = VendorPayment::withoutGlobalScopes()->with('vendorPaymentDetail')->find($vpId);
    if (! $vp) {
        $stats['blocked']++;
        echo "  [BLOCKED] VP#{$vpId} tidak ditemukan.\n";
        continue;
    }

    if (strtolower((string) $vp->status) === 'cancelled') {
        $stats['skip']++;
        echo "  [SKIP] VP#{$vp->id} ({$vp->payment_number}) tgl={$vp->payment_date} sudah berstatus Cancelled.\n";
        continue;
    }

    $glRows = JournalEntry::withoutGlobalScopes()
        ->whereNull('deleted_at')
        ->where('source_type', VendorPayment::class)
        ->where('source_id', $vp->id)
        ->where('is_reversal', false)
        ->whereNull('reversal_of_transaction_id')
        ->get();

    foreach ($glRows->pluck('cabang_id')->unique() as $cabangId) {
        AccountingPeriod::ensureDateIsOpen($today, $cabangId);
    }

    $invIds = $vp->vendorPaymentDetail->pluck('invoice_id')->filter()->values()->all();
    $aps = AccountPayable::withoutGlobalScopes()->whereIn('invoice_id', $invIds)->get();
    $apDesc = $aps->map(fn ($ap) => "AP#{$ap->id}(tot=" . $fmt($ap->total) . ",rem=" . $fmt($ap->remaining) . ")")->implode(', ');

    if ($dryRun) {
        $stats['ready']++;
        echo "  [READY] VP#{$vp->id} ({$vp->payment_number}) | tgl={$vp->payment_date} | IDR " . $fmt($vp->total_payment_idr) . " | {$apDesc} | GL aktif={$glRows->count()} baris -> cancel + reversal tgl {$today}\n";
        continue;
    }

    DB::transaction(function () use ($vpId, $vpObserver, $vpReason, $today, &$stats) {
        /** @var VendorPayment $locked */
        $locked = VendorPayment::withoutGlobalScopes()->lockForUpdate()->findOrFail($vpId);
        if (strtolower((string) $locked->status) === 'cancelled') {
            $stats['skip']++;
            return;
        }

        $details = $locked->vendorPaymentDetail()->withTrashed()->get();
        $invIdsLocked = $details->pluck('invoice_id')->filter()->values()->all();

        $vpObserver->reverseAccountPayableAndInvoiceStatus($locked);
        $vpObserver->reverseJournalEntries($locked, $today);

        // Guard pembulatan FX (mis. VP#24973 EUR): jika tidak ada VP aktif tersisa, pulihkan persis total & total_original AP
        foreach ($invIdsLocked as $invId) {
            $ap = AccountPayable::withoutGlobalScopes()->where('invoice_id', $invId)->lockForUpdate()->first();
            if ($ap && abs((float) $ap->paid) < 0.01 && abs((float) $ap->remaining - (float) $ap->total) > 0.001) {
                $ap->remaining = $ap->total;
                $ap->remaining_original = $ap->total_original;
                $ap->status = PaymentStatus::UNPAID->value;
                $ap->save();
            }
        }

        $locked->status = VendorPayment::STATUS_CANCELLED;
        $locked->notes = trim(($locked->notes ? $locked->notes . "\n" : '') . '[DIBATALKAN] Alasan: ' . $vpReason);
        $locked->saveQuietly();
        $stats['done']++;
    });

    $vpAfter = VendorPayment::withoutGlobalScopes()->find($vpId);
    echo "  [DONE]  VP#{$vpAfter->id} ({$vpAfter->payment_number}) -> status={$vpAfter->status}\n";
}

echo "\n--- BAGIAN 2: 8 CUSTOMER RECEIPT TRANSFER BCA (#267435..267442) ---\n";
/** @var CustomerReceiptCancellation $rcCancellation */
$rcCancellation = app(CustomerReceiptCancellation::class);

foreach ($rcIds as $rcId) {
    /** @var CustomerReceipt|null $rc */
    $rc = CustomerReceipt::withoutGlobalScopes()->with('customerReceiptItem')->find($rcId);
    if (! $rc) {
        $stats['blocked']++;
        echo "  [BLOCKED] RC#{$rcId} tidak ditemukan.\n";
        continue;
    }

    if (strtolower((string) $rc->status) === 'cancelled') {
        $stats['skip']++;
        echo "  [SKIP] RC#{$rc->id} tgl={$rc->payment_date} sudah berstatus Cancelled.\n";
        continue;
    }

    if ($blocker = $rcCancellation->blocker($rc, $actor)) {
        $stats['blocked']++;
        echo "  [BLOCKED] RC#{$rc->id}: {$blocker}\n";
        continue;
    }

    $targets = $rcCancellation->restoreTargets($rc);
    $revJournals = $rcCancellation->reversibleJournals($rc);
    $invSummary = [];
    foreach ($targets as $t) {
        $inv = Invoice::withoutGlobalScopes()->find($t['invoice_id']);
        $invSummary[] = ($inv?->invoice_number ?? "inv#{$t['invoice_id']}") . '(Rp ' . $fmt($t['amount']) . ')';
    }

    if ($dryRun) {
        $stats['ready']++;
        echo "  [READY] RC#{$rc->id} | tgl={$rc->payment_date} | IDR " . $fmt($rc->total_payment_idr) . ' | ' . implode(', ', $invSummary) . " | GL aktif={$revJournals->count()} baris -> cancel + reversal tgl {$today}\n";
        continue;
    }

    $rcCancellation->cancel($rc, $rcReason, $actor, true);

    // Pastikan status invoice kembali ke 'sent' (Menunggu Pembayaran) bila paid=0 (bukan 'unpaid')
    foreach ($targets as $t) {
        $ar = AccountReceivable::withoutGlobalScopes()->where('invoice_id', $t['invoice_id'])->first();
        $inv = Invoice::withoutGlobalScopes()->find($t['invoice_id']);
        if ($ar && $inv && (float) $ar->paid <= 0.01 && (float) $ar->remaining > 0.01 && $inv->getRawOriginal('status') === 'unpaid') {
            $inv->update(['status' => Invoice::STATUS_SENT]);
        }
    }

    $stats['done']++;
    $rcAfter = CustomerReceipt::withoutGlobalScopes()->find($rcId);
    echo "  [DONE]  RC#{$rcAfter->id} -> status={$rcAfter->status}\n";
}

echo "\n--- RINGKASAN & KONDISI DATABASE ---\n";
$gl = DB::selectOne("SELECT COUNT(*) AS cnt, SUM(debit) AS d, SUM(credit) AS c FROM journal_entries WHERE deleted_at IS NULL");
$arOpen = DB::selectOne("SELECT COUNT(*) AS cnt, SUM(remaining) AS rem FROM account_receivables WHERE deleted_at IS NULL AND cabang_id=2 AND remaining > 0");
$apOpen = DB::selectOne("SELECT COUNT(*) AS cnt, SUM(remaining) AS rem FROM account_payables WHERE deleted_at IS NULL AND cabang_id=2 AND remaining > 0");
echo "Status Eksekusi: ready={$stats['ready']}, done={$stats['done']}, skip={$stats['skip']}, blocked={$stats['blocked']}\n";
echo "GL Global      : {$gl->cnt} baris | D=" . $fmt($gl->d) . " | C=" . $fmt($gl->c) . " | Selisih=" . $fmt((float) $gl->d - (float) $gl->c) . "\n";
echo "AR Open (Cab 2): {$arOpen->cnt} dok | Rp " . $fmt($arOpen->rem) . "\n";
echo "AP Open (Cab 2): {$apOpen->cnt} dok | Rp " . $fmt($apOpen->rem) . "\n";

exit($stats['blocked'] > 0 ? 2 : 0);
