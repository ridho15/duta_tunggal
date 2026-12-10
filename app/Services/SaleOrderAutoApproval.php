<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Quotation;
use App\Models\SaleOrder;
use Illuminate\Support\Facades\Log;

/**
 * Approve otomatis SO yang diajukan (Rey / Ko Handy 9 Des 2026). SO langsung Disetujui bila:
 * - semua harga item sesuai batas harga master (atau harga dari Penawaran yang sudah di-approve), dan
 * - customer Kredit tidak melewati plafon / tidak punya tagihan lewat jatuh tempo, dan
 * - grand total <= batas nominal pengaturan, ATAU SO dibuat dari Penawaran yang sudah di-approve (bila pengaturan itu aktif).
 * Selain itu SO tetap menunggu approval manual seperti biasa. Kedua pengaturan nonaktif secara default.
 */
class SaleOrderAutoApproval
{
    public const KEY_MAX = 'so_auto_approve_max';

    public const KEY_FROM_QUOTATION = 'so_auto_approve_from_quotation';

    public function __construct(private CreditValidationService $credit) {}

    public static function maxAmount(): float
    {
        return max(0.0, (float) AppSetting::get(self::KEY_MAX, 0));
    }

    public static function fromQuotationEnabled(): bool
    {
        return (bool) AppSetting::get(self::KEY_FROM_QUOTATION, false);
    }

    /**
     * Alasan SO boleh disetujui otomatis, atau null bila harus approval manual.
     */
    public function reasonFor(SaleOrder $so): ?string
    {
        if ($so->status !== 'request_approve') {
            return null;
        }
        // COD: kasir membuka kunci dulu (saldo titip cukup), baru sistem approve otomatis (Ko Handy 10 Des 2026).
        if ($so->isCod() && ! $so->isCashierApproved()) {
            return null;
        }
        $max = self::maxAmount();
        $fromQuotation = self::fromQuotationEnabled() && $so->quotation_id
            && Quotation::withoutGlobalScopes()->whereKey($so->quotation_id)->value('status') === Quotation::STATUS_APPROVE;
        if ($max <= 0 && ! $fromQuotation) {
            return null;
        }

        if ($so->priceLimitViolations() !== []) {
            return null;
        }

        $grandTotalIdr = $so->grandTotal() * ((float) $so->exchange_rate > 0 ? (float) $so->exchange_rate : 1.0);
        $so->loadMissing('customer');
        if ($so->customer && $so->customer->tipe_pembayaran === 'Kredit'
            && ! $this->credit->canCustomerMakePurchase($so->customer, $grandTotalIdr)['can_purchase']) {
            return null;
        }

        if ($fromQuotation) {
            $number = Quotation::withoutGlobalScopes()->whereKey($so->quotation_id)->value('quotation_number');

            return "Dari Penawaran {$number} yang sudah di-approve; harga & kredit sesuai batas.";
        }

        if ($grandTotalIdr <= $max + 0.005) {
            return 'Grand total Rp ' . number_format($grandTotalIdr, 0, ',', '.') . ' di bawah batas approve otomatis Rp '
                . number_format($max, 0, ',', '.') . '; harga & kredit sesuai batas.';
        }

        return null;
    }

    /** Setujui otomatis bila memenuhi syarat. Mengembalikan alasan bila disetujui. */
    public function attempt(SaleOrder $so): ?string
    {
        try {
            $reason = $this->reasonFor($so);
            if ($reason === null) {
                return null;
            }
            $so->update([
                'status' => 'approved',
                'approve_at' => now(),
                'approve_by' => null,
                'auto_approved_reason' => $reason,
            ]);

            return $reason;
        } catch (\Throwable $e) {
            // Gagal approve otomatis tidak menggagalkan simpan SO: SO tetap menunggu approval manual.
            Log::warning('Approve otomatis SO gagal, SO tetap menunggu approval', ['so' => $so->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
