<?php

namespace App\Services;

use App\Models\AccountReceivable;
use App\Models\ChartOfAccount;
use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\Deposit;
use App\Models\DepositLog;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\CurrencyConversionResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Nota Kredit (T5, D10/D35–D40): koreksi resmi invoice terbit tanpa menghapusnya.
 *
 * Jurnal saat terbit = cermin bagian yang dikreditkan: Dr Retur Penjualan (akun produk) + Dr PPN Keluaran (+ Dr Biaya Pengiriman),
 * Cr Piutang (bagian yang masih terutang) dan Cr Deposit Customer (bagian yang sudah dibayar customer). Piutang tidak pernah negatif.
 * Stok/HPP TIDAK disentuh di sini (retur fisik sudah dijurnal CustomerReturnService) — KECUALI Nota Kredit PEMBATALAN: barang tetap
 * di customer dan Surat Jalannya kembali dapat difaktur, sehingga HPP invoice dibalik ke Barang Terkirim (Dr 1140.20 / Cr HPP) dan
 * diakui lagi oleh invoice pengganti. HPP per DO/SJ hanya diakui sekali.
 */
class CreditNoteService
{
    /** Status invoice yang sudah terbit (boleh dikreditkan). */
    public const POSTED_STATUSES = ['sent', 'unpaid', 'partially_paid', 'paid', 'overdue'];

    private const EPS = 0.05;

    public static function enabled(): bool
    {
        return (bool) config('sales.controls.credit_notes', false);
    }

    /**
     * Sisa kuantitas yang masih dapat dikreditkan per baris invoice.
     *
     * @param  bool  $includeDrafts  ikut menghitung Nota Kredit draf (saat membuat draf baru, mencegah dua draf melebihi qty)
     * @return array<int, float> [invoice_item_id => sisa qty]
     */
    public function creditableQuantities(Invoice $invoice, bool $includeDrafts = true, ?int $ignoreCreditNoteId = null): array
    {
        $credited = CreditNoteItem::query()
            ->join('credit_notes', 'credit_notes.id', '=', 'credit_note_items.credit_note_id')
            ->whereNull('credit_notes.deleted_at')
            ->where('credit_notes.invoice_id', $invoice->id)
            ->whereIn('credit_notes.status', $includeDrafts ? [CreditNote::STATUS_DRAFT, CreditNote::STATUS_ISSUED] : [CreditNote::STATUS_ISSUED])
            ->when($ignoreCreditNoteId, fn ($q) => $q->where('credit_notes.id', '!=', $ignoreCreditNoteId))
            ->whereNotNull('credit_note_items.invoice_item_id')
            ->selectRaw('credit_note_items.invoice_item_id as item_id, SUM(credit_note_items.quantity) as qty')
            ->groupBy('credit_note_items.invoice_item_id')
            ->pluck('qty', 'item_id');

        $remaining = [];
        foreach ($invoice->invoiceItem()->get() as $item) {
            $remaining[$item->id] = max(0.0, round((float) $item->quantity - (float) ($credited[$item->id] ?? 0), 2));
        }

        return $remaining;
    }

    /**
     * Buat Nota Kredit DRAF.
     *
     * @param  array<int, float|int|string>  $quantities  [invoice_item_id => qty] (diabaikan untuk tipe pembatalan: semua sisa)
     * @param  array{credit_date?: string|null, include_shipping?: bool, customer_return_id?: int|null, replacement_invoice_id?: int|null}  $options
     *
     * @throws ValidationException
     */
    public function draft(Invoice $invoice, string $type, array $quantities, string $reason, array $options = [], ?User $actor = null): CreditNote
    {
        $this->assertEnabled();

        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => 'Alasan Nota Kredit wajib diisi (minimal 10 karakter).']);
        }
        if (! array_key_exists($type, CreditNote::TYPE_LABELS)) {
            throw ValidationException::withMessages(['type' => "Jenis Nota Kredit \"{$type}\" tidak dikenal."]);
        }
        $this->assertInvoiceCreditable($invoice);

        return DB::transaction(function () use ($invoice, $type, $quantities, $reason, $options, $actor) {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $remaining = $this->creditableQuantities($invoice, includeDrafts: true);

            $items = $invoice->invoiceItem()->get()->keyBy('id');
            $lines = [];
            $wantsShipping = $type === CreditNote::TYPE_CANCELLATION ? true : (bool) ($options['include_shipping'] ?? false);

            foreach ($items as $id => $item) {
                $qty = $type === CreditNote::TYPE_CANCELLATION ? $remaining[$id] : round((float) ($quantities[$id] ?? 0), 2);
                if ($qty <= 0) {
                    continue;
                }
                if ($qty > $remaining[$id] + 0.0001) {
                    throw ValidationException::withMessages(['quantities' => sprintf('Kuantitas untuk "%s" (%s) melebihi sisa yang dapat dikreditkan (%s).', $item->product?->name ?? "Item #{$id}", $this->fmt($qty), $this->fmt($remaining[$id]))]);
                }
                $lines[] = $this->lineFor($item, $qty, $remaining[$id], includeDrafts: true);
            }

            $fee = $wantsShipping ? $this->creditableShipping($invoice) : 0.0;
            if ($lines === [] && $fee <= self::EPS) {
                throw ValidationException::withMessages(['quantities' => 'Tidak ada kuantitas atau biaya yang dapat dikreditkan pada invoice ini.']);
            }

            $subtotal = round(array_sum(array_column($lines, 'subtotal')), 2);
            $tax = round(array_sum(array_column($lines, 'tax_amount')), 2);
            $total = round($subtotal + $tax + $fee, 2);

            $cabangId = $invoice->cabang_id ?: null;
            $creditNote = CreditNote::create([
                'credit_note_number' => $this->nextNumber($cabangId),
                'type' => $type, 'status' => CreditNote::STATUS_DRAFT, 'invoice_id' => $invoice->id,
                'customer_id' => $this->customerIdOf($invoice), 'cabang_id' => $cabangId,
                'customer_return_id' => $options['customer_return_id'] ?? null, 'replacement_invoice_id' => $options['replacement_invoice_id'] ?? null,
                'credit_date' => $options['credit_date'] ?? now()->toDateString(), 'reason' => $reason,
                'subtotal' => $subtotal, 'other_fee_amount' => $fee, 'tax_amount' => $tax, 'total' => $total,
                'currency_id' => $invoice->currency_id, 'exchange_rate' => (float) ($invoice->exchange_rate ?: 1),
                'created_by' => ($actor ?? Auth::user())?->getKey(),
            ]);

            foreach ($lines as $line) {
                $creditNote->items()->create($line);
            }
            if ($fee > self::EPS) {
                $creditNote->items()->create(['invoice_item_id' => null, 'description' => 'Biaya pengiriman', 'quantity' => 1, 'unit_price' => $fee, 'subtotal' => $fee, 'tax_amount' => 0, 'total' => $fee]);
            }

            return $creditNote->load('items');
        });
    }

    /**
     * Nota Kredit tipe retur dari item retur berkeputusan "Refund / Nota Kredit" (D38). Stok dan HPP sudah dijurnal
     * CustomerReturnService (seperti Penggantian) — di sini hanya sisi uang; kuantitas ≤ sisa yang dapat dikreditkan.
     *
     * @throws ValidationException
     */
    public function draftFromReturn(\App\Models\CustomerReturn $customerReturn, ?User $actor = null, ?string $creditDate = null): CreditNote
    {
        $this->assertEnabled();

        if (! in_array($customerReturn->status, [\App\Models\CustomerReturn::STATUS_APPROVED, \App\Models\CustomerReturn::STATUS_COMPLETED], true)) {
            throw ValidationException::withMessages(['customer_return' => "Retur {$customerReturn->return_number} belum disetujui/selesai; Nota Kredit dibuat setelah barang diterima dan diputuskan."]);
        }
        if (CreditNote::query()->where('customer_return_id', $customerReturn->id)->exists()) {
            throw ValidationException::withMessages(['customer_return' => "Retur {$customerReturn->return_number} sudah memiliki Nota Kredit."]);
        }

        $quantities = [];
        foreach ($customerReturn->customerReturnItems()->where('decision', \App\Models\CustomerReturnItem::DECISION_CREDIT)->whereNotNull('invoice_item_id')->get() as $line) {
            $quantities[$line->invoice_item_id] = ($quantities[$line->invoice_item_id] ?? 0) + (float) $line->quantity;
        }
        if ($quantities === []) {
            throw ValidationException::withMessages(['customer_return' => "Retur {$customerReturn->return_number} tidak memiliki item berkeputusan \"Refund / Nota Kredit\" yang terhubung ke baris invoice."]);
        }

        return $this->draft(
            $customerReturn->invoice,
            CreditNote::TYPE_RETURN,
            $quantities,
            "Retur {$customerReturn->return_number}: ".trim((string) $customerReturn->reason),
            ['customer_return_id' => $customerReturn->id, 'credit_date' => $creditDate ?? ($customerReturn->completed_at ?? now())->toDateString()],
            $actor
        );
    }

    /**
     * Isi/ubah nomor Nota Retur Pajak (D37, format bebas) — hanya metadata; jurnal dan piutang tidak berubah.
     *
     * @throws ValidationException
     */
    public function setTaxDocumentNumber(CreditNote $creditNote, ?string $number, ?User $actor = null): CreditNote
    {
        $actor ??= Auth::user();
        if (! $actor || ! app(\App\Policies\CreditNotePolicy::class)->mayIssue($actor)) {
            throw ValidationException::withMessages(['approval' => 'Anda tidak memiliki hak akses mengisi nomor Nota Retur Pajak.']);
        }
        if (! $creditNote->isIssued()) {
            throw ValidationException::withMessages(['credit_note' => 'Nomor Nota Retur Pajak diisi saat menerbitkan (draf) atau setelah terbit.']);
        }

        $creditNote->forceFill(['tax_document_number' => filled($number) ? mb_substr(trim((string) $number), 0, 100) : null])->save();

        return $creditNote->refresh();
    }

    /** Hapus draf (yang sudah terbit FINAL — D36). */
    public function deleteDraft(CreditNote $creditNote): void
    {
        if (! $creditNote->isDraft()) {
            throw ValidationException::withMessages(['credit_note' => 'Nota Kredit yang sudah terbit bersifat final dan tidak dapat dihapus; gunakan fitur Void jika diperlukan pembatalan.']);
        }

        $creditNote->items()->delete();
        $creditNote->delete();
    }

    /**
     * Anulir / Void Nota Kredit terbit (Super Admin / Finance Manager override).
     * Memulihkan sisa piutang, status invoice, membalik/menghapus jurnal, serta menarik kembali deposit jika dialokasikan.
     *
     * @throws ValidationException
     */
    public function void(CreditNote $creditNote, string $reason, ?User $actor = null): CreditNote
    {
        $this->assertEnabled();
        $actor ??= Auth::user();

        $reason = trim($reason);
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => 'Alasan pembatalan/void Nota Kredit wajib diisi (minimal 10 karakter).']);
        }

        return DB::transaction(function () use ($creditNote, $reason, $actor) {
            $locked = CreditNote::query()->lockForUpdate()->findOrFail($creditNote->id);
            if ($locked->isVoid()) {
                return $locked;
            }
            if (! $locked->isIssued()) {
                throw ValidationException::withMessages(['credit_note' => 'Hanya Nota Kredit yang sudah terbit yang dapat dibatalkan (void).']);
            }

            $invoice = Invoice::query()->lockForUpdate()->find($locked->invoice_id);
            $ar = AccountReceivable::query()->where('invoice_id', $locked->invoice_id)->lockForUpdate()->first();

            $appliedToAr = (float) $locked->applied_to_ar;
            $appliedToDeposit = (float) $locked->applied_to_deposit;
            $appliedToRefund = (float) $locked->applied_to_refund;
            $total = (float) $locked->total;

            // 1. Tarik kembali Deposit customer jika sebelumnya dialokasikan ke deposit
            if ($appliedToDeposit > 0.01) {
                $depositLog = DepositLog::where('reference_type', CreditNote::class)
                    ->where('reference_id', $locked->id)
                    ->first();

                if ($depositLog) {
                    $deposit = $depositLog->deposit;
                    if ($deposit && (float) $deposit->remaining_amount < (float) $depositLog->amount - 0.01) {
                        throw ValidationException::withMessages([
                            'credit_note' => 'Deposit pelanggan hasil Nota Kredit ini sudah terpakai sebagian/seluruhnya oleh transaksi lain. Batalkan transaksi pemakaian deposit terlebih dahulu.',
                        ]);
                    }

                    if ($deposit) {
                        $deposit->remaining_amount = max(0.0, round((float) $deposit->remaining_amount - (float) $depositLog->amount, 2));
                        $deposit->amount = max(0.0, round((float) $deposit->amount - (float) $depositLog->amount, 2));
                        if ($deposit->amount <= 0.01) {
                            $deposit->status = 'closed';
                        }
                        $deposit->saveQuietly();
                    }

                    DepositLog::create([
                        'deposit_id' => $deposit?->id ?? 1,
                        'type' => 'use',
                        'reference_type' => CreditNote::class,
                        'reference_id' => $locked->id,
                        'amount' => $appliedToDeposit,
                        'note' => "Pembatalan Nota Kredit {$locked->credit_note_number}",
                        'created_by' => $actor?->getKey(),
                    ]);
                }
            }

            // 2. Pulihkan saldo piutang jika ada
            if ($ar) {
                $rate = (float) ($ar->exchange_rate ?? 1);
                $rate = $rate > 0 ? $rate : 1.0;

                $ar->total = max(0.0, round((float) $ar->total + $total, 2));
                $ar->paid = max(0.0, round((float) $ar->paid + $appliedToDeposit + $appliedToRefund, 2));
                $ar->remaining = max(0.0, round((float) $ar->remaining + $appliedToAr, 2));
                $ar->total_original = round((float) $ar->total / $rate, 4);
                $ar->paid_original = round((float) $ar->paid / $rate, 4);
                $ar->remaining_original = round((float) $ar->remaining / $rate, 4);
                $ar->status = $ar->remaining > self::EPS ? 'Belum Lunas' : 'Lunas';
                $ar->save();
            }

            // 3. Pulihkan status invoice rujukan
            if ($invoice) {
                $invStatus = ($ar && (float) $ar->remaining <= self::EPS) ? Invoice::STATUS_PAID : (($ar && (float) $ar->paid > 0) ? Invoice::STATUS_PARTIALLY_PAID : Invoice::STATUS_SENT);
                $invoice->update(['status' => $invStatus]);
            }

            // 4. Hapus / bersihkan entri jurnal akuntansi GL Credit Note (termasuk Cr kas/bank pengembalian uang: uang dianggap kembali)
            JournalEntry::withoutGlobalScopes()
                ->where('source_type', CreditNote::class)
                ->where('source_id', $locked->id)
                ->delete();

            // 5. Tandai status Credit Note menjadi Void
            $locked->forceFill([
                'status' => CreditNote::STATUS_VOID,
                'void_reason' => $reason,
                'voided_by' => $actor?->getKey(),
                'voided_at' => now(),
            ])->save();

            return $locked->refresh();
        });
    }

    /**
     * Terbitkan: persetujuan, jurnal, piutang/Deposit, status invoice — atomik dan idempoten (dua panggilan = satu efek).
     *
     * Kelebihan di atas sisa piutang diselesaikan menurut `excess_settlement`: `deposit` (saldo customer) atau `refund`
     * (uang dikembalikan dari akun kas/bank `refund_coa_id`). Tanpa pilihan = deposit, kecuali `settlement_required` (form): wajib dipilih.
     *
     * @param  array{override_reason?: string|null, tax_document_number?: string|null, excess_settlement?: string|null, refund_coa_id?: int|string|null, refund_note?: string|null, settlement_required?: bool}  $options
     *
     * @throws ValidationException
     */
    public function issue(CreditNote $creditNote, ?User $actor = null, array $options = []): CreditNote
    {
        $this->assertEnabled();
        $actor ??= Auth::user();

        if (! $actor || ! app(\App\Policies\CreditNotePolicy::class)->mayIssue($actor)) {
            throw ValidationException::withMessages(['approval' => 'Anda tidak memiliki hak akses menerbitkan Nota Kredit.']);
        }

        return DB::transaction(function () use ($creditNote, $actor, $options) {
            $locked = CreditNote::query()->lockForUpdate()->findOrFail($creditNote->id);
            if ($locked->isIssued()) {
                return $locked->refresh();   // sudah terbit (klik ganda / proses lain): tanpa efek kedua
            }

            // Persetujuan bertingkat (flag approval_rules): peran × nominal × pemisahan tugas pembuat≠penerbit; override beralasan
            app(ApprovalControlService::class)->enforce($actor, $locked, $options);

            $invoice = Invoice::query()->lockForUpdate()->findOrFail($locked->invoice_id);
            $this->assertInvoiceCreditable($invoice);
            $ar = AccountReceivable::query()->where('invoice_id', $invoice->id)->lockForUpdate()->first();
            if (! $ar) {
                throw ValidationException::withMessages(['invoice' => "Invoice {$invoice->invoice_number} tidak memiliki data piutang; Nota Kredit tidak dapat diterbitkan otomatis."]);
            }

            // Validasi ulang terhadap Nota Kredit yang SUDAH TERBIT (draf lain tidak dihitung)
            $remaining = $this->creditableQuantities($invoice, includeDrafts: false, ignoreCreditNoteId: $locked->id);
            foreach ($locked->items()->whereNotNull('invoice_item_id')->get() as $line) {
                if ((float) $line->quantity > ($remaining[$line->invoice_item_id] ?? 0) + 0.0001) {
                    throw ValidationException::withMessages(['quantities' => 'Kuantitas pada Nota Kredit ini melebihi sisa yang dapat dikreditkan (sudah dikreditkan oleh Nota Kredit lain).']);
                }
            }

            [$settlement, $refundCoa] = $this->resolveSettlement($locked, $invoice, $ar, $options);
            $impact = $this->impact($locked, $invoice, $ar, $settlement);
            $total = $impact['total'];
            $applyToAr = $impact['apply_to_ar'];
            $toDeposit = $impact['to_deposit'];
            $toRefund = $impact['to_refund'];

            // Retur net sales (periode sama dengan invoice): tandai sebelum jurnal agar journalPlan mendebit akun Penjualan,
            // dan beri nomor Invoice Pengganti <invoice>-01, -02 ... (disimpan bersama status terbit di bawah).
            if ($this->qualifiesForNetSales($locked, $invoice)) {
                $locked->forceFill(['net_sales' => true, 'replacement_number' => $this->nextReplacementNumber($invoice)]);
            }

            $this->postJournal($locked, $invoice, $applyToAr, $toDeposit, $actor, $toRefund, $refundCoa);
            $this->applyToReceivable($ar, $invoice, $total, $applyToAr, $impact['excess']);
            if ($toDeposit > self::EPS) {
                $this->creditDeposit($locked, $invoice, $toDeposit, $actor);
            }

            $locked->forceFill([
                'status' => CreditNote::STATUS_ISSUED, 'applied_to_ar' => $applyToAr, 'applied_to_deposit' => $toDeposit,
                'excess_settlement' => $settlement, 'applied_to_refund' => $toRefund, 'refund_coa_id' => $refundCoa?->id,
                'refund_note' => $refundCoa && filled($options['refund_note'] ?? null) ? mb_substr(trim((string) $options['refund_note']), 0, 255) : null,
                'issued_by' => $actor->getKey(), 'issued_at' => now(),
                'tax_document_number' => filled($options['tax_document_number'] ?? null) ? trim((string) $options['tax_document_number']) : $locked->tax_document_number,
            ])->save();

            $this->finalizeInvoice($invoice, $ar->refresh(), $locked);

            return $locked->refresh();
        });
    }

    /**
     * Dampak PENERBITAN (fungsi murni): dipakai `issue()` DAN pratinjau modal (ImpactPreview) sehingga pesan tidak pernah berbeda dari hasil nyata.
     * Bagian piutang = min(total, sisa piutang); kelebihan → Deposit Customer (`deposit`/null) atau dikembalikan tunai (`refund`); status invoice sesudahnya.
     *
     * @return array{total: float, apply_to_ar: float, excess: float, to_deposit: float, to_refund: float, settlement: ?string, ar_after: array{total: float, paid: float, remaining: float}, invoice_status_after: ?string, fully_credited: bool}
     */
    public function impact(CreditNote $creditNote, Invoice $invoice, AccountReceivable $ar, ?string $settlement = null): array
    {
        $total = round((float) $creditNote->total, 2);
        $applyToAr = round(min($total, max(0.0, (float) $ar->remaining)), 2);
        $excess = round($total - $applyToAr, 2);
        $refund = $settlement === CreditNote::SETTLEMENT_REFUND;

        $after = [
            'total' => max(0.0, (float) $ar->total - $total),
            'paid' => max(0.0, (float) $ar->paid - $excess),
            'remaining' => max(0.0, (float) $ar->remaining - $applyToAr),
        ];
        $creditedAfter = (float) CreditNote::query()->where('invoice_id', $invoice->id)->where('status', CreditNote::STATUS_ISSUED)->where('id', '!=', $creditNote->id)->sum('total') + $total;
        $status = $this->statusAfter($invoice, $creditedAfter, $after['remaining'], $after['paid']);

        return [
            'total' => $total, 'apply_to_ar' => $applyToAr, 'excess' => $excess,
            'to_deposit' => $refund ? 0.0 : $excess, 'to_refund' => $refund ? $excess : 0.0,
            'settlement' => $excess > self::EPS ? ($settlement ?? CreditNote::SETTLEMENT_DEPOSIT) : null, 'ar_after' => $after,
            'invoice_status_after' => $status, 'fully_credited' => $status === 'cancelled',
        ];
    }

    /** Status invoice sesudah Nota Kredit: penuh dikreditkan → cancelled; piutang habis → paid; masih ada pembayaran → partially_paid; selain itu null (tidak berubah). */
    private function statusAfter(Invoice $invoice, float $creditedTotal, float $remaining, float $paid): ?string
    {
        if ($creditedTotal >= (float) $invoice->total - self::EPS) {
            return 'cancelled';
        }
        if ($remaining <= self::EPS) {
            return 'paid';
        }

        return $paid > 0 ? 'partially_paid' : null;
    }

    // ------------------------------------------------------------------ internal

    private function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw ValidationException::withMessages(['credit_note' => 'Nota Kredit belum diaktifkan (SALES_CONTROLS_CREDIT_NOTES).']);
        }
    }

    private function assertInvoiceCreditable(Invoice $invoice): void
    {
        $status = strtolower((string) $invoice->status);
        if ($status === 'cancelled' || $status === 'canceled') {
            throw ValidationException::withMessages(['invoice' => "Invoice {$invoice->invoice_number} sudah dibatalkan."]);
        }
        if (! in_array($status, self::POSTED_STATUSES, true)) {
            throw ValidationException::withMessages(['invoice' => "Invoice {$invoice->invoice_number} berstatus \"{$status}\" (belum terbit); invoice draf cukup dihapus."]);
        }
    }

    /** @return array{invoice_item_id: int, product_id: int|null, description: string, quantity: float, unit_price: float, subtotal: float, tax_amount: float, total: float} */
    /**
     * Retur yang memenuhi syarat net sales: jenis retur, fitur aktif, dan tanggal Nota Kredit sebulan (periode) dengan
     * tanggal invoice. Retur beda periode tetap versi lengkap (Invoice + Nota Retur, akun Retur Penjualan).
     */
    public function qualifiesForNetSales(CreditNote $creditNote, Invoice $invoice): bool
    {
        if (! config('sales.controls.net_sales_same_period_return', true) || $creditNote->type !== CreditNote::TYPE_RETURN) {
            return false;
        }
        if (! $creditNote->credit_date || ! $invoice->invoice_date) {
            return false;
        }

        return \Illuminate\Support\Carbon::parse($creditNote->credit_date)->format('Y-m') === \Illuminate\Support\Carbon::parse($invoice->invoice_date)->format('Y-m');
    }

    /** Nomor Invoice Pengganti berikutnya: <invoice>-01, -02 ... (nomor yang pernah dipakai, termasuk void, tidak dipakai ulang). */
    private function nextReplacementNumber(Invoice $invoice): string
    {
        $used = CreditNote::withTrashed()->where('invoice_id', $invoice->id)->whereNotNull('replacement_number')->count();

        return $invoice->invoice_number.'-'.str_pad((string) ($used + 1), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Baris Invoice Pengganti (netto): setiap baris invoice dikurangi kuantitas & nilai yang dikreditkan oleh Nota Kredit
     * net sales yang terbit s.d. Nota Kredit ini. Nilai diambil dari selisih nilai tersimpan, jadi total = piutang setelah retur.
     *
     * @return array{items: \Illuminate\Support\Collection<int, InvoiceItem>, shipping_credited: bool, shipping_dpp: float, shipping_tax: float, tax: float, total: float}
     */
    public function replacementInvoiceData(CreditNote $creditNote): array
    {
        $invoice = $creditNote->invoice()->with(['invoiceItem.product.uom'])->firstOrFail();
        $netNotes = CreditNote::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', CreditNote::STATUS_ISSUED)
            ->where('net_sales', true)
            ->where('id', '<=', $creditNote->id)
            ->get(['id', 'total', 'tax_amount', 'other_fee_amount']);
        $noteIds = $netNotes->pluck('id');

        $credited = CreditNoteItem::query()
            ->whereIn('credit_note_id', $noteIds)
            ->whereNotNull('invoice_item_id')
            ->selectRaw('invoice_item_id, SUM(quantity) qty, SUM(subtotal) subtotal, SUM(tax_amount) tax, SUM(total) total')
            ->groupBy('invoice_item_id')
            ->get()
            ->keyBy('invoice_item_id');

        $items = collect();
        foreach ($invoice->invoiceItem as $item) {
            $c = $credited->get($item->id);
            $qty = (float) $item->quantity;
            $netQty = round($qty - (float) ($c->qty ?? 0), 4);
            if ($netQty <= 0.0001) {
                continue;
            }
            $ratio = $qty > 0 ? $netQty / $qty : 1.0;
            $line = $item->replicate();
            $line->id = $item->id;
            $line->quantity = $netQty;
            $line->subtotal = round((float) $item->subtotal - (float) ($c->subtotal ?? 0), 2);
            $line->tax_amount = round((float) $item->tax_amount - (float) ($c->tax ?? 0), 2);
            $line->total = round((float) $item->total - (float) ($c->total ?? 0), 2);
            if ($item->gross_amount !== null) {
                $line->gross_amount = round((float) $item->gross_amount * $ratio, 2);
            }
            if ($item->discount_amount !== null) {
                $line->discount_amount = round((float) $item->discount_amount * $ratio, 2);
            }
            $line->setRelation('product', $item->product);
            $line->setRelation('invoice', $invoice);
            $items->push($line);
        }

        $shipping = $netNotes->map(fn (CreditNote $note) => $this->shippingComponents($invoice, (float) $note->other_fee_amount));

        return [
            'items' => $items,
            'shipping_credited' => (float) $netNotes->sum('other_fee_amount') > self::EPS,
            // Ongkir dan PPN faktur setelah retur, untuk Faktur Pajak (ekspor Coretax)
            'shipping_dpp' => max(0.0, round((float) $invoice->shipping_dpp - $shipping->sum('dpp'), 2)),
            'shipping_tax' => max(0.0, round((float) $invoice->shipping_tax - $shipping->sum('tax'), 2)),
            'tax' => round((float) $invoice->tax - (float) $netNotes->sum('tax_amount') - $shipping->sum('tax'), 2),
            'total' => round((float) $invoice->total - (float) $netNotes->sum('total'), 2),
        ];
    }

    private function lineFor(InvoiceItem $item, float $qty, float $remainingQty, bool $includeDrafts): array
    {
        $invoiceQty = (float) $item->quantity;
        $creditedSubtotal = $this->creditedAmount($item, 'subtotal', $includeDrafts);
        $creditedTax = $this->creditedAmount($item, 'tax_amount', $includeDrafts);

        // Sisa terakhir memakai selisih terhadap nilai baris agar kumulatif tepat (tanpa sisa pembulatan)
        $isLast = $qty >= $remainingQty - 0.0001;
        // Nota retur ke Coretax: rupiah bulat sama dengan faktur penjualan (SalesInvoiceLineBuilder::invoiceDecimals)
        $dec = \App\Services\SalesInvoiceLineBuilder::invoiceDecimals();
        $subtotal = $isLast ? round((float) $item->subtotal - $creditedSubtotal, $dec) : round($qty * ((float) $item->subtotal / max($invoiceQty, 0.0001)), $dec);
        $tax = $isLast ? round((float) $item->tax_amount - $creditedTax, $dec) : round($qty * ((float) $item->tax_amount / max($invoiceQty, 0.0001)), $dec);

        return [
            'invoice_item_id' => $item->id, 'product_id' => $item->product_id, 'description' => $item->product?->name,
            'quantity' => $qty, 'unit_price' => $qty > 0 ? round($subtotal / $qty, 4) : 0,
            'subtotal' => max(0.0, $subtotal), 'tax_amount' => max(0.0, $tax), 'total' => max(0.0, round($subtotal + $tax, 2)),
        ];
    }

    private function creditedAmount(InvoiceItem $item, string $column, bool $includeDrafts): float
    {
        return (float) CreditNoteItem::query()
            ->join('credit_notes', 'credit_notes.id', '=', 'credit_note_items.credit_note_id')
            ->whereNull('credit_notes.deleted_at')
            ->where('credit_note_items.invoice_item_id', $item->id)
            ->whereIn('credit_notes.status', $includeDrafts ? [CreditNote::STATUS_DRAFT, CreditNote::STATUS_ISSUED] : [CreditNote::STATUS_ISSUED])
            ->sum("credit_note_items.{$column}");
    }

    /**
     * Biaya pengiriman invoice yang belum dikreditkan: biaya lain lama (other_fee) + ongkir baru (shipping_dpp + shipping_tax).
     * other_fee_amount Nota Kredit menyimpan gabungan ketiganya; pembagiannya ke akun ada di shippingComponents().
     */
    public function creditableShipping(Invoice $invoice): float
    {
        $creditedFee = (float) CreditNote::query()->where('invoice_id', $invoice->id)->whereIn('status', [CreditNote::STATUS_DRAFT, CreditNote::STATUS_ISSUED])->sum('other_fee_amount');
        $baseFee = array_sum($this->invoiceShippingParts($invoice));

        return max(0.0, round($baseFee - $creditedFee, 2));
    }

    /** @return array{other_fee: float, dpp: float, tax: float} */
    private function invoiceShippingParts(Invoice $invoice): array
    {
        return [
            'other_fee' => round(max(0.0, (float) ($invoice->other_fee_total ?? 0)), 2),
            'dpp' => round(max(0.0, (float) ($invoice->shipping_dpp ?? 0)), 2),
            'tax' => round(max(0.0, (float) ($invoice->shipping_tax ?? 0)), 2),
        ];
    }

    /**
     * Bagi biaya pengiriman Nota Kredit ke komponen invoice (biaya lain / DPP ongkir / PPN ongkir) secara proporsional;
     * sisa pembulatan masuk komponen terakhir yang bernilai agar jumlahnya tepat sama dengan biaya Nota Kredit.
     *
     * @return array{other_fee: float, dpp: float, tax: float}
     */
    private function shippingComponents(Invoice $invoice, float $fee): array
    {
        $parts = $this->invoiceShippingParts($invoice);
        $base = array_sum($parts);
        if ($fee <= self::EPS) {
            return ['other_fee' => 0.0, 'dpp' => 0.0, 'tax' => 0.0];
        }
        if ($base <= self::EPS) {
            // Invoice tanpa komponen ongkir tercatat (data lama): perlakukan sebagai biaya lain seperti sebelumnya
            return ['other_fee' => round($fee, 2), 'dpp' => 0.0, 'tax' => 0.0];
        }

        $out = [];
        $allocated = 0.0;
        $lastKey = null;
        foreach ($parts as $key => $value) {
            $out[$key] = round($fee * $value / $base, 2);
            $allocated += $out[$key];
            if ($value > 0) {
                $lastKey = $key;
            }
        }
        $out[$lastKey] = round($out[$lastKey] + round($fee, 2) - round($allocated, 2), 2);

        return $out;
    }

    /**
     * Rencana jurnal penerbitan (murni; tanpa menulis): dipakai `postJournal()` DAN pratinjau modal.
     *
     * @return array<int, array{coa_id: int, description: string, debit: float, credit: float}>
     *
     * @throws \RuntimeException akun belum diatur / jurnal tidak seimbang
     */
    public function journalPlan(CreditNote $creditNote, Invoice $invoice, float $applyToAr, float $toDeposit, float $toRefund = 0.0, ?ChartOfAccount $refundCoa = null): array
    {
        $settings = app(AccountingSettings::class);
        $arCoa = ($invoice->arCoa?->exists ? $invoice->arCoa : null) ?? $settings->first('accounts_receivable');
        $vatCoa = ($invoice->ppnKeluaranCoa?->exists ? $invoice->ppnKeluaranCoa : null) ?? $settings->first('sales_output_vat');
        $shipCoa = ($invoice->biayaPengirimanCoa?->exists ? $invoice->biayaPengirimanCoa : null) ?? $settings->first('sales_shipping');
        $returnDefault = $settings->first('sales_returns');

        if (! $arCoa) {
            throw new \RuntimeException('Akun Piutang Dagang tidak ditemukan; atur di Pengaturan Akuntansi.');
        }

        $entries = [];
        $push = function (?ChartOfAccount $coa, string $description, float $debit, float $credit, string $missing) use (&$entries) {
            if ($debit <= 0 && $credit <= 0) {
                return;
            }
            if (! $coa) {
                throw new \RuntimeException("{$missing} tidak ditemukan; atur di Pengaturan Akuntansi.");
            }
            $entries[] = ['coa_id' => $coa->id, 'description' => $description, 'debit' => round($debit, 2), 'credit' => round($credit, 2)];
        };

        // Retur net sales: membalik akun Penjualan yang dikredit saat invoice (akun penjualan produk → akun pendapatan
        // invoice → default), bukan akun Retur Penjualan. Draf/pratinjau dinilai ulang; yang sudah terbit pakai tandanya.
        $netSales = $creditNote->isIssued() ? (bool) $creditNote->net_sales : ($creditNote->net_sales || $this->qualifiesForNetSales($creditNote, $invoice));
        $revenueDefault = ($invoice->revenueCoa?->exists ? $invoice->revenueCoa : null) ?? $settings->first('sales_revenue');

        // Dr Retur Penjualan / Penjualan per baris (akun produk; bila kosong akun default), digabung per akun
        $returnByAccount = [];
        foreach ($creditNote->items()->whereNotNull('invoice_item_id')->with('product')->get() as $line) {
            $coa = $netSales
                ? (($line->product?->salesCoa?->exists ? $line->product->salesCoa : null) ?? $revenueDefault)
                : (($line->product?->salesReturnCoa?->exists ? $line->product->salesReturnCoa : null) ?? $returnDefault);
            if (! $coa) {
                throw new \RuntimeException($netSales ? 'Akun Penjualan tidak ditemukan; atur di Pengaturan Akuntansi.' : 'Akun Retur Penjualan tidak ditemukan; atur di Pengaturan Akuntansi.');
            }
            $returnByAccount[$coa->id]['coa'] = $coa;
            $returnByAccount[$coa->id]['amount'] = ($returnByAccount[$coa->id]['amount'] ?? 0) + (float) $line->subtotal;
        }
        foreach ($returnByAccount as $row) {
            $push($row['coa'], $netSales ? 'Nota Kredit - Retur mengurangi Penjualan (net sales)' : 'Nota Kredit - Retur/Koreksi Penjualan', $row['amount'], 0, $netSales ? 'Akun Penjualan' : 'Akun Retur Penjualan');
        }
        // Ongkir dibalik ke akun yang dikredit saat invoice diposting (InvoiceObserver::postSalesInvoice):
        // biaya lain lama → akun Biaya Pengiriman; DPP ongkir baru → akun penjualan barang pertama; PPN ongkir → PPN Keluaran.
        $ship = $this->shippingComponents($invoice, (float) $creditNote->other_fee_amount);
        if ($ship['dpp'] > 0) {
            $firstProduct = $invoice->invoiceItem()->with('product.salesCoa')->orderBy('id')->first()?->product;
            $shipRevenueCoa = ($firstProduct?->salesCoa?->exists ? $firstProduct->salesCoa : null) ?? $revenueDefault;
            $push($shipRevenueCoa, 'Nota Kredit - Pembalikan Pendapatan Ongkos Kirim', $ship['dpp'], 0, 'Akun Penjualan untuk ongkos kirim');
        }
        $push($vatCoa, 'Nota Kredit - Pembalikan PPn Keluaran', round((float) $creditNote->tax_amount + $ship['tax'], 2), 0, 'Akun PPN Keluaran');
        $push($shipCoa, 'Nota Kredit - Pembalikan Biaya Pengiriman', $ship['other_fee'], 0, 'Akun Biaya Pengiriman');
        $push($arCoa, 'Nota Kredit - Pengurangan Piutang', 0, $applyToAr, 'Akun Piutang Dagang');
        if ($toDeposit > self::EPS) {
            $push($this->depositCoa($invoice), 'Nota Kredit - Kelebihan Bayar ke Deposit Customer', 0, $toDeposit, 'Akun Deposit Customer');
        }
        if ($toRefund > self::EPS) {
            $push($refundCoa, 'Nota Kredit - Pengembalian Uang ke Customer', 0, $toRefund, 'Akun kas/bank pengembalian uang');
        }

        $debit = round(array_sum(array_column($entries, 'debit')), 2);
        $credit = round(array_sum(array_column($entries, 'credit')), 2);
        if (abs($debit - $credit) > self::EPS) {
            throw new \RuntimeException("Jurnal Nota Kredit {$creditNote->credit_note_number} tidak seimbang (debit {$debit} ≠ kredit {$credit}); dibatalkan.");
        }

        return $entries;
    }

    private function postJournal(CreditNote $creditNote, Invoice $invoice, float $applyToAr, float $toDeposit, User $actor, float $toRefund = 0.0, ?ChartOfAccount $refundCoa = null): void
    {
        $entries = $this->journalPlan($creditNote, $invoice, $applyToAr, $toDeposit, $toRefund, $refundCoa);
        $currencyId = is_numeric($invoice->currency_id ?? null) ? (int) $invoice->currency_id : CurrencyConversionResolver::resolveCurrencyIdByCode('IDR');
        $rate = (float) ($invoice->exchange_rate ?: 1);
        $rate = $rate > 0 ? $rate : 1.0;

        if ($creditNote->type === CreditNote::TYPE_CANCELLATION) {
            $entries = array_merge($entries, $this->cogsReversalPlan($invoice));
        }

        foreach ($entries as $entry) {
            JournalEntry::create($entry + [
                'date' => $creditNote->credit_date?->toDateString() ?? now()->toDateString(), 'reference' => $creditNote->credit_note_number, 'journal_type' => 'credit_note',
                'source_type' => CreditNote::class, 'source_id' => $creditNote->id, 'cabang_id' => $creditNote->cabang_id,
                'currency_id' => $currencyId, 'exchange_rate' => $rate, 'amount_original_currency' => round(max($entry['debit'], $entry['credit']) / $rate, 4),
            ]);
        }
    }

    /**
     * Cermin jurnal HPP invoice (Dr HPP / Cr Barang Terkirim) per akun → Dr Barang Terkirim / Cr HPP. Nilainya persis yang dijurnal invoice
     * sehingga 1140.20 kembali memuat nilai SJ dan invoice pengganti melepasnya lagi tanpa HPP ganda.
     *
     * @return array<int, array{coa_id: int, description: string, debit: float, credit: float}>
     */
    private function cogsReversalPlan(Invoice $invoice): array
    {
        $lines = JournalEntry::query()
            ->where('source_type', Invoice::class)->where('source_id', $invoice->id)
            ->where('is_reversal', false)->whereNull('reversal_of_transaction_id')
            ->where(fn ($q) => $q->where('description', 'like', 'Sales Invoice - Cost of Goods Sold%')
                ->orWhere('description', 'like', 'Sales Invoice - Release Barang Terkirim%'))
            ->selectRaw('coa_id, SUM(debit) as debit, SUM(credit) as credit')
            ->groupBy('coa_id')
            ->get();

        return $lines->map(fn ($line) => [
            'coa_id' => (int) $line->coa_id,
            'description' => 'Nota Kredit Pembatalan - Pembalikan HPP ke Barang Terkirim',
            'debit' => round((float) $line->credit, 2),
            'credit' => round((float) $line->debit, 2),
        ])->filter(fn ($entry) => $entry['debit'] > 0 || $entry['credit'] > 0)->values()->all();
    }

    /**
     * Pilihan penyelesaian kelebihan + akun kas/bank (refund). Tanpa kelebihan → [null, null] (pilihan diabaikan).
     *
     * @return array{0: ?string, 1: ?ChartOfAccount}
     *
     * @throws ValidationException
     */
    private function resolveSettlement(CreditNote $creditNote, Invoice $invoice, AccountReceivable $ar, array $options): array
    {
        $excess = $this->impact($creditNote, $invoice, $ar)['excess'];
        if ($excess <= self::EPS) {
            return [null, null];
        }

        $choice = filled($options['excess_settlement'] ?? null) ? (string) $options['excess_settlement'] : null;
        $amount = \App\Support\LineAmounts::money($excess);
        if ($choice === null) {
            if ($options['settlement_required'] ?? false) {
                throw ValidationException::withMessages(['excess_settlement' => "Nota Kredit melebihi sisa piutang sebesar {$amount}. Pilih \"Kembalikan uang\" atau \"Jadikan saldo customer\", lalu terbitkan lagi."]);
            }
            $choice = CreditNote::SETTLEMENT_DEPOSIT;
        }
        if (! array_key_exists($choice, CreditNote::SETTLEMENT_LABELS)) {
            throw ValidationException::withMessages(['excess_settlement' => "Pilihan \"{$choice}\" tidak dikenal. Pilih \"Kembalikan uang\" atau \"Jadikan saldo customer\"."]);
        }
        if ($choice === CreditNote::SETTLEMENT_DEPOSIT) {
            return [$choice, null];
        }

        $coaId = (int) ($options['refund_coa_id'] ?? 0);
        if ($coaId <= 0) {
            throw ValidationException::withMessages(['refund_coa_id' => "Pengembalian uang {$amount} butuh akun kas/bank. Pilih akun kas/bank sumber uang, lalu terbitkan lagi."]);
        }
        $coa = ChartOfAccount::query()->cashBank()->where('chart_of_accounts.id', $coaId)->first();
        if (! $coa) {
            throw ValidationException::withMessages(['refund_coa_id' => 'Akun yang dipilih bukan akun kas/bank aktif. Pilih akun kas/bank dari daftar.']);
        }

        return [$choice, $coa];
    }

    private function depositCoa(Invoice $invoice): ?ChartOfAccount
    {
        $settings = app(AccountingSettings::class);

        return $settings->explicit('customer_deposit') ?? $settings->first('customer_deposit');
    }

    /** AR.total −= NK; remaining −= bagian piutang; paid −= kelebihan (ke Deposit atau dikembalikan). Invarian: total − paid = remaining. */
    private function applyToReceivable(AccountReceivable $ar, Invoice $invoice, float $total, float $applyToAr, float $excess): void
    {
        $rate = (float) ($ar->exchange_rate ?? 1);
        $rate = $rate > 0 ? $rate : 1.0;

        $ar->total = max(0.0, (float) $ar->total - $total);
        $ar->paid = max(0.0, (float) $ar->paid - $excess);
        $ar->remaining = max(0.0, (float) $ar->remaining - $applyToAr);
        $ar->total_original = round((float) $ar->total / $rate, 4);
        $ar->paid_original = round((float) $ar->paid / $rate, 4);
        $ar->remaining_original = round((float) $ar->remaining / $rate, 4);
        $ar->status = $ar->remaining > self::EPS ? 'Belum Lunas' : 'Lunas';
        $ar->save();

        if ($ar->remaining <= self::EPS && $ar->ageingSchedule()->exists()) {
            $ar->ageingSchedule->delete();   // tak ada lagi yang jatuh tempo
        }
    }

    private function creditDeposit(CreditNote $creditNote, Invoice $invoice, float $amount, User $actor): void
    {
        $customerId = $this->customerIdOf($invoice);
        $deposit = Deposit::where('from_model_type', \App\Models\Customer::class)->where('from_model_id', $customerId)->lockForUpdate()->first();

        if (! $deposit) {
            $coa = $this->depositCoa($invoice);
            $deposit = Deposit::create([
                'from_model_type' => \App\Models\Customer::class, 'from_model_id' => $customerId, 'amount' => $amount, 'used_amount' => 0,
                'remaining_amount' => $amount, 'coa_id' => $coa?->id, 'status' => 'active', 'created_by' => $actor->getKey(),
                'deposit_number' => (new DepositNumberGenerator)->generate(), 'note' => "Dari Nota Kredit {$creditNote->credit_note_number}",
            ]);
        } else {
            // Tanpa observer: DepositObserver::updated menulis ulang jurnal DEP-{id} saat amount berubah (H3); jurnal Deposit sudah dibuat di sini.
            $deposit->forceFill(['amount' => (float) $deposit->amount + $amount, 'remaining_amount' => (float) $deposit->remaining_amount + $amount, 'status' => 'active'])->saveQuietly();
        }

        DepositLog::create([
            'deposit_id' => $deposit->id, 'type' => 'add', 'reference_type' => CreditNote::class, 'reference_id' => $creditNote->id,
            'amount' => $amount, 'note' => "Kelebihan bayar dari Nota Kredit {$creditNote->credit_note_number} (invoice {$invoice->invoice_number})", 'created_by' => $actor->getKey(),
        ]);
    }

    /** Status invoice: penuh dikreditkan → cancelled; piutang habis → paid. Tanpa observer (jurnal sudah dikerjakan di sini). */
    private function finalizeInvoice(Invoice $invoice, AccountReceivable $ar, CreditNote $creditNote): void
    {
        $creditedTotal = (float) CreditNote::query()->where('invoice_id', $invoice->id)->where('status', CreditNote::STATUS_ISSUED)->sum('total');
        $status = $this->statusAfter($invoice, $creditedTotal, (float) $ar->remaining, (float) $ar->paid);

        if ($status === 'cancelled') {
            $invoice->forceFill([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $creditNote->issued_by, 'cancel_reason' => $creditNote->reason,
            ])->saveQuietly();
        } elseif ($status !== null) {
            $invoice->forceFill(['status' => $status])->saveQuietly();
        }
    }

    private function customerIdOf(Invoice $invoice): ?int
    {
        $id = $invoice->fromModel?->customer_id ?? null;

        return $id ? (int) $id : null;
    }

    private function nextNumber(?int $cabangId): string
    {
        if (DocumentNumberService::enabled()) {
            return app(DocumentNumberService::class)->next('credit_note', $cabangId);
        }

        return SequentialNumberGenerator::generate('credit_notes', 'credit_note_number', 'CN-', 4, 'Ymd');
    }

    private function fmt(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',') ?: '0';
    }
}
