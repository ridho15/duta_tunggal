<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\AccountReceivable;
use App\Models\CreditNote;
use App\Models\CustomerReceiptItem;
use App\Models\CustomerReturn;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Batalkan Faktur Penjualan (Ko Handy 12 Des 2026), mis. salah tanggal: jurnal penjualan/PPN/piutang dibalik (entri VOID,
 * jurnal asli tetap ada), piutang ditutup, faktur berstatus Dibatalkan dengan alasan/pelaku/waktu. Surat Jalan tidak diubah,
 * sehingga SJ yang sama bisa langsung difakturkan ulang.
 *
 * Ditolak bila faktur sudah punya pembayaran (termasuk dari titip dana), nota kredit, atau retur, atau tanggalnya di
 * periode akuntansi yang sudah ditutup.
 */
class SalesInvoiceCancellation
{
    public const ACCESS_KEY = 'penjualan.invoices.cancel';

    public const DENIED = 'Anda belum punya akses "Invoice Penjualan: Batalkan Faktur" (bawaan Finance Manager, Owner, Super Admin). '
        . 'Solusi: minta Owner mencentang akses tersebut untuk peran Anda di Peran & Hak Akses.';

    public function __construct(private readonly JournalReversalService $reversal) {}

    /**
     * Aturan tunggal untuk route, tombol, dan service: centang checklist "Batalkan Faktur". User tanpa peran
     * (tidak diatur checklist) tidak boleh, karena pembatalan membalik jurnal.
     */
    public static function mayCancel(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return \App\Support\Access::isSuper($user)
            || (! \App\Support\Access::unmanaged($user) && \App\Support\Access::allows(self::ACCESS_KEY, $user));
    }

    /** Alasan faktur ini tidak boleh dibatalkan; null = boleh. */
    public function blocker(Invoice $invoice): ?string
    {
        if (strtolower((string) $invoice->status) === Invoice::STATUS_CANCELLED) {
            return 'Faktur ini sudah dibatalkan.';
        }

        // Pembayaran apa pun, termasuk yang memakai titip dana (metode deposit tercatat sebagai rincian penerimaan)
        $hasReceipt = CustomerReceiptItem::query()
            ->join('customer_receipts as r', 'r.id', '=', 'customer_receipt_items.customer_receipt_id')
            ->where('customer_receipt_items.invoice_id', $invoice->id)
            ->whereNull('r.deleted_at')
            ->whereRaw("LOWER(COALESCE(r.status, '')) NOT IN ('cancelled', 'canceled')")
            ->exists();
        $paid = (float) AccountReceivable::query()->where('invoice_id', $invoice->id)->sum('paid');
        if ($paid > 0.004 || $hasReceipt || in_array(strtolower((string) $invoice->status), [Invoice::STATUS_PAID, Invoice::STATUS_PARTIALLY_PAID], true)) {
            return 'Faktur ini sudah ada pembayaran (termasuk pembayaran dari titip dana). '
                . 'Solusi: batalkan penerimaannya dulu di Penerimaan Customer, lalu batalkan faktur ini.';
        }

        $credit = CreditNote::query()->where('invoice_id', $invoice->id)->where('status', '!=', CreditNote::STATUS_VOID)->pluck('credit_note_number');
        if ($credit->isNotEmpty()) {
            return 'Faktur ini sudah punya nota kredit (' . $credit->implode(', ') . '). Solusi: batalkan (void) nota kreditnya dulu.';
        }

        if (CustomerReturn::query()->where('invoice_id', $invoice->id)->where('status', '!=', 'rejected')->exists()) {
            return 'Faktur ini sudah punya retur penjualan. Solusi: selesaikan atau tolak returnya dulu; faktur dengan retur tidak bisa dibatalkan.';
        }

        $closed = AccountingPeriod::closedPeriodCovering($invoice->invoice_date, $invoice->cabang_id);
        if ($closed) {
            return 'Tanggal faktur ' . $invoice->invoice_date->format('d/m/Y') . ' ada di periode akuntansi yang sudah ditutup. '
                . 'Solusi: minta Owner membuka kembali periodenya, atau koreksi lewat nota kredit.';
        }

        return null;
    }

    public function cancel(Invoice $invoice, string $reason, User $user): Invoice
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => 'Alasan pembatalan minimal 10 karakter, mis. "Salah tanggal, seharusnya 12 Des".']);
        }
        if (! self::mayCancel($user)) {
            throw ValidationException::withMessages(['reason' => self::DENIED]);
        }

        return DB::transaction(function () use ($invoice, $reason, $user): Invoice {
            $locked = Invoice::withoutGlobalScopes()->lockForUpdate()->findOrFail($invoice->id);
            if ($blocked = $this->blocker($locked)) {
                throw ValidationException::withMessages(['reason' => $blocked]);
            }

            // Pembalik bertanggal sama dengan faktur (periodenya terbuka, sudah dicek di blocker)
            $this->reversal->reverseSource($locked, 'Faktur dibatalkan: ' . $reason, $locked->invoice_date->toDateString());

            AccountReceivable::query()->where('invoice_id', $locked->id)->get()->each(function (AccountReceivable $ar) {
                $ar->forceFill(['remaining' => 0, 'remaining_original' => 0])->saveQuietly();
                $ar->delete();
            });

            $locked->forceFill([
                'status' => Invoice::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancel_reason' => $reason,
            ])->saveQuietly();

            return $locked->fresh();
        });
    }
}
