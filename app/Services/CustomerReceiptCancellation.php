<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\AccountReceivable;
use App\Models\CustomerReceipt;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Batalkan Penerimaan customer (T3.3, D29): koreksi resmi untuk penerimaan yang sudah berjurnal.
 * Jurnal dibalik (entri cermin, dokumen asli tetap ada), piutang & status invoice dikembalikan, status penerimaan `Cancelled`
 * dengan alasan/pelaku/waktu. Atomik; tidak dapat dibatalkan dua kali.
 *
 * Batasan (sengaja, ditolak dengan pesan jelas): penerimaan yang memakai/menghasilkan DEPOSIT dan penerimaan tanpa rincian item
 * — pembalikannya melibatkan saldo deposit/alokasi yang tidak dapat ditebak; koreksi lewat akuntansi (T5).
 */
class CustomerReceiptCancellation
{
    public function __construct(private readonly LedgerPostingService $ledger) {}

    /** Alasan mengapa penerimaan ini tidak boleh dibatalkan otomatis; null = boleh. */
    public function blocker(CustomerReceipt $receipt, ?User $actor = null): ?string
    {
        $status = strtolower((string) $receipt->status);
        if ($status === 'cancelled') {
            return 'Penerimaan ini sudah dibatalkan.';
        }
        if (! in_array($status, ['partial', 'paid'], true)) {
            return 'Hanya penerimaan yang sudah berjurnal (Sebagian/Lunas) yang dapat dibatalkan; penerimaan Draft cukup dihapus.';
        }

        $items = $receipt->customerReceiptItem()->get();
        if ($items->isEmpty()) {
            return 'Penerimaan tanpa rincian item tidak dapat dibatalkan otomatis; hubungi akuntansi.';
        }

        // Faktur yang sudah dibatalkan / punya Nota Kredit terbit: membatalkan penerimaan akan menghidupkan lagi
        // piutang faktur itu (audit 24 Des 2026). Batalkan Nota Kreditnya dulu.
        $invoiceIds = $items->pluck('invoice_id')->filter()->unique();
        if ($invoiceIds->isNotEmpty()) {
            $locked = \App\Models\Invoice::query()->whereIn('id', $invoiceIds)
                ->where(fn ($q) => $q->where('status', 'cancelled')
                    ->orWhereHas('creditNotes', fn ($c) => $c->where('status', \App\Models\CreditNote::STATUS_ISSUED)))
                ->pluck('invoice_number');
            if ($locked->isNotEmpty()) {
                return 'Faktur '.$locked->implode(', ').' sudah dibatalkan atau punya Nota Kredit terbit, jadi penerimaan ini tidak bisa dibatalkan otomatis. Solusi: batalkan Nota Kreditnya dulu, atau koreksi lewat akuntansi.';
            }
        }

        $hasDeposit = $items->contains(fn ($item) => strtolower((string) $item->method) === 'deposit')
            || strtolower((string) $receipt->payment_method) === 'deposit'
            || (float) $receipt->overpayment_amount > 0
            || $receipt->deposit_id;

        if ($hasDeposit) {
            $isSuperAdmin = $actor && (
                (method_exists($actor, 'canManageAllCabang') && $actor->canManageAllCabang())
                || (method_exists($actor, 'hasRole') && $actor->hasRole(['Super Admin', 'Finance Manager', 'Director']))
            );

            if (! $isSuperAdmin) {
                return 'Penerimaan yang memakai atau menghasilkan deposit tidak dapat dibatalkan otomatis; koreksi memerlukan otorisasi Super Admin / Finance Manager.';
            }

            // Super Admin safety check: jika menghasilkan deposit, pastikan belum dibelanjakan pada transaksi lain
            $deposit = $receipt->deposit_id ? \App\Models\Deposit::find($receipt->deposit_id) : null;
            if (! $deposit && (float) $receipt->overpayment_amount > 0) {
                $deposit = \App\Models\Deposit::where('from_model_type', \App\Models\Customer::class)
                    ->where('from_model_id', $receipt->customer_id)
                    ->where('note', 'like', "%#{$receipt->id}%")
                    ->first();
            }

            if ($deposit && (float) $deposit->used_amount > 0.01) {
                return "Deposit kelebihan bayar hasil kwitansi ini (Rp " . number_format($deposit->amount, 0, ',', '.') . ") sudah terpakai sebagian (Rp " . number_format($deposit->used_amount, 0, ',', '.') . ") oleh transaksi lain; batalkan transaksi pemakaian deposit terlebih dahulu.";
            }
        }

        return null;
    }

    public function isSuperAdminCancellable(CustomerReceipt $receipt): bool
    {
        $status = strtolower((string) $receipt->status);
        if ($status === 'cancelled' || ! in_array($status, ['partial', 'paid'], true)) {
            return false;
        }

        $items = $receipt->customerReceiptItem()->get();
        if ($items->isEmpty()) {
            return false;
        }

        $deposit = $receipt->deposit_id ? \App\Models\Deposit::find($receipt->deposit_id) : null;
        if (! $deposit && (float) $receipt->overpayment_amount > 0) {
            $deposit = \App\Models\Deposit::where('from_model_type', \App\Models\Customer::class)
                ->where('from_model_id', $receipt->customer_id)
                ->where('note', 'like', "%#{$receipt->id}%")
                ->first();
        }

        if ($deposit && (float) $deposit->used_amount > 0.01) {
            return false;
        }

        return true;
    }

    /**
     * @throws ValidationException
     */
    public function cancel(CustomerReceipt $receipt, string $reason, ?User $actor = null, bool $force = false): CustomerReceipt
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => 'Alasan pembatalan wajib diisi (minimal 10 karakter).']);
        }

        return DB::transaction(function () use ($receipt, $reason, $actor, $force) {
            $locked = CustomerReceipt::withoutGlobalScopes()->lockForUpdate()->findOrFail($receipt->getKey());

            $effectiveActor = $force ? ($actor ?? Auth::user()) : $actor;
            if ($message = $this->blocker($locked, $effectiveActor)) {
                throw ValidationException::withMessages(['receipt' => $message]);
            }

            // 0. Balikkan efek deposit jika kwitansi memakai / menghasilkan deposit
            $this->reverseDeposits($locked);

            // 1. Jurnal dibalik (entri cermin; asli ditandai)
            $this->reverseJournals($locked);

            // 2. Piutang & status invoice dikembalikan (cermin dari CustomerReceiptObserver::updateAccountReceivables)
            $this->restoreAccountReceivables($locked);

            // 3. Penerimaan ditandai dibatalkan (status Cancelled tidak memicu posting ulang oleh observer)
            $actorId = ($actor ?? Auth::user())?->getKey();
            $locked->forceFill([
                'status' => 'Cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actorId, 'cancel_reason' => $reason,
            ])->save();

            return $locked->refresh();
        });
    }

    /**
     * Membalikkan mutasi saldo deposit pelanggan saat kwitansi dibatalkan.
     */
    private function reverseDeposits(CustomerReceipt $receipt): void
    {
        // 1. Tarik kembali overpayment deposit jika dihasilkan dari kwitansi ini
        $deposit = $receipt->deposit_id ? \App\Models\Deposit::find($receipt->deposit_id) : null;
        if (! $deposit && (float) $receipt->overpayment_amount > 0) {
            $deposit = \App\Models\Deposit::where('from_model_type', \App\Models\Customer::class)
                ->where('from_model_id', $receipt->customer_id)
                ->where('note', 'like', "%#{$receipt->id}%")
                ->first();
        }

        if ($deposit) {
            // Jurnal deposit tidak dihapus (jejak audit & kunci periode): dibalik dengan entri cermin, lalu deposit diarsipkan.
            app(\App\Services\JournalReversalService::class)->reverseSource($deposit, "Pembatalan penerimaan pelanggan #{$receipt->id}");
            $deposit->delete();
        }

        // 2. Kembalikan saldo deposit yang digunakan jika metode bayar adalah deposit
        $hasDepositMethod = strtolower((string) $receipt->payment_method) === 'deposit'
            || $receipt->customerReceiptItem()->where('method', 'Deposit')->exists();

        if ($hasDepositMethod) {
            $itemIds = $receipt->customerReceiptItem()->pluck('id');
            // Log pemakaian ditulis CustomerReceiptItemObserver lewat $item->depositLog() (morph reference_type/reference_id)
            $logs = \App\Models\DepositLog::where('type', 'use')
                ->where('reference_type', (new \App\Models\CustomerReceiptItem)->getMorphClass())
                ->whereIn('reference_id', $itemIds)
                ->get();

            if ($logs->isNotEmpty()) {
                foreach ($logs as $log) {
                    $dep = $log->deposit;
                    if ($dep) {
                        $dep->remaining_amount += (float) $log->amount;
                        $dep->used_amount = max(0.0, (float) $dep->used_amount - (float) $log->amount);
                        if ($dep->status === 'closed') {
                            $dep->status = 'active';
                        }
                        $dep->saveQuietly();
                    }
                    $log->delete();
                }
            } else {
                $totalUsed = (float) $receipt->customerReceiptItem()->where('method', 'Deposit')->sum('amount');
                if ($totalUsed <= 0 && strtolower((string) $receipt->payment_method) === 'deposit') {
                    $totalUsed = (float) $receipt->total_payment;
                }
                if ($totalUsed > 0) {
                    $dep = \App\Models\Deposit::where('from_model_type', \App\Models\Customer::class)
                        ->where('from_model_id', $receipt->customer_id)
                        ->first();
                    if ($dep) {
                        $dep->remaining_amount += $totalUsed;
                        $dep->used_amount = max(0.0, (float) $dep->used_amount - $totalUsed);
                        if ($dep->status === 'closed') {
                            $dep->status = 'active';
                        }
                        $dep->saveQuietly();
                    }
                }
            }
        }
    }

    /** Jurnal penerimaan yang akan dibalik (dipakai eksekusi DAN pratinjau dampak). */
    public function reversibleJournals(CustomerReceipt $receipt): \Illuminate\Support\Collection
    {
        return JournalEntry::withoutGlobalScopes()
            ->where('source_type', CustomerReceipt::class)
            ->where('source_id', $receipt->id)
            ->where('is_reversal', false)
            ->whereNull('reversal_of_transaction_id')
            ->get();
    }

    /**
     * Piutang yang dikembalikan saat pembatalan: [invoice_id, jumlah IDR] per rincian penerimaan (dipakai eksekusi DAN pratinjau dampak).
     *
     * @return array<int, array{invoice_id: int, amount: float}>
     */
    public function restoreTargets(CustomerReceipt $receipt): array
    {
        $targets = [];
        foreach ($receipt->customerReceiptItem()->get() as $item) {
            $selected = $item->selected_invoices;
            $invoiceIds = ! empty($selected)
                ? array_values(array_unique(array_filter(array_map('intval', is_array($selected) ? $selected : (json_decode($selected, true) ?? [])))))
                : array_filter([(int) ($item->invoice_id ?? $receipt->invoice_id)]);

            foreach ($invoiceIds as $invoiceId) {
                $key = (int) $invoiceId;
                $targets[$key] ??= ['invoice_id' => $key, 'amount' => 0.0, 'exchange_rate' => (float) ($item->exchange_rate ?? 1)];
                $targets[$key]['amount'] = round($targets[$key]['amount'] + (float) ($item->amount_idr ?: $item->amount), 2);
            }
        }

        // Digabung per invoice: rincian Pembulatan lebih bayar bernilai minus dan harus mengurangi rincian kas invoice yang sama.
        return array_values(array_filter($targets, fn ($t) => abs($t['amount']) > 0.004));
    }

    /** Entri cermin (debit↔kredit) untuk semua jurnal penerimaan yang belum dibalik; yang asli ditandai sudah dibalik. */
    private function reverseJournals(CustomerReceipt $receipt): void
    {
        $originals = $this->reversibleJournals($receipt);

        if ($originals->isEmpty()) {
            return;
        }

        $reversalTransactionId = 'REV-RECEIPT-'.$receipt->id.'-'.now()->format('YmdHis');
        $date = now()->toDateString();

        foreach ($originals as $entry) {
            JournalEntry::create([
                'coa_id' => $entry->coa_id,
                'date' => $date,
                'reference' => 'REVERSAL: '.($entry->reference ?? 'REC-'.$receipt->id),
                'description' => 'Pembalikan Penerimaan Customer: '.($entry->description ?? ''),
                'debit' => $entry->credit,
                'credit' => $entry->debit,
                'currency_id' => $entry->currency_id,
                'exchange_rate' => $entry->exchange_rate,
                'amount_original_currency' => $entry->amount_original_currency,
                'journal_type' => $entry->journal_type,
                'cabang_id' => $entry->cabang_id,
                'department_id' => $entry->department_id,
                'project_id' => $entry->project_id,
                'source_type' => $entry->source_type,
                'source_id' => $entry->source_id,
                'transaction_id' => $reversalTransactionId,
                'is_reversal' => true,
                'reversal_of_transaction_id' => (string) $receipt->id,
            ]);
        }

        JournalEntry::withoutGlobalScopes()
            ->where('source_type', CustomerReceipt::class)
            ->where('source_id', $receipt->id)
            ->where('is_reversal', false)
            ->whereNull('reversal_of_transaction_id')
            ->update(['reversal_of_transaction_id' => $reversalTransactionId]);
    }

    private function restoreAccountReceivables(CustomerReceipt $receipt): void
    {
        foreach ($this->restoreTargets($receipt) as $target) {
            $ar = AccountReceivable::where('invoice_id', $target['invoice_id'])->lockForUpdate()->first();
            if (! $ar) {
                continue;
            }

            $amountIdr = $target['amount'];
            $rate = (float) ($ar->exchange_rate ?? $target['exchange_rate'] ?? 1);
            $rate = $rate > 0 ? $rate : 1.0;

            $ar->paid = max(0.0, (float) $ar->paid - $amountIdr);
            $ar->remaining = (float) $ar->remaining + $amountIdr;
            $ar->paid_original = round((float) $ar->paid / $rate, 4);
            $ar->remaining_original = round(max(0, (float) $ar->remaining) / $rate, 4);
            $ar->status = $ar->remaining > 0 ? PaymentStatus::UNPAID->value : PaymentStatus::PAID->value;
            $ar->save();

            $invoice = $ar->invoice;
            if ($invoice && $invoice->status !== 'cancelled') {
                $invoice->update(['status' => $ar->paid > 0 ? 'partially_paid' : 'unpaid']);

                if ($ar->remaining > 0 && ! $ar->ageingSchedule()->exists()) {
                    $days = ($invoice->invoice_date && $invoice->due_date)
                        ? Carbon::parse($invoice->invoice_date)->diffInDays(Carbon::parse($invoice->due_date))
                        : 0;
                    $ar->ageingSchedule()->create([
                        'invoice_date' => $invoice->invoice_date, 'due_date' => $invoice->due_date, 'days_outstanding' => $days, 'bucket' => 'Current',
                    ]);
                }
            }
        }
    }
}
