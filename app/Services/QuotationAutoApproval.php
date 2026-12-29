<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Quotation;
use Illuminate\Support\Facades\Log;

/**
 * Approve otomatis Penawaran (Ko Handy 17 Des 2026): penawaran yang diajukan langsung Disetujui bila semua harga item
 * tidak di bawah batas (customer biasa: harga batas; Tipe 2 / Tipe 3: harga tipenya) dan nilainya tidak melebihi batas nominal
 * pengaturan (0 = tanpa batas). Penawaran dengan harga di bawah batas, atau tempo berbeda dari Master Customer (29 Des 2026),
 * tetap menunggu approval.
 */
class QuotationAutoApproval
{
    public const KEY_ENABLED = 'quotation_auto_approve';

    public const KEY_MAX = 'quotation_auto_approve_max';

    public static function enabled(): bool
    {
        return (bool) AppSetting::get(self::KEY_ENABLED, true);
    }

    public static function maxAmount(): float
    {
        return max(0.0, (float) AppSetting::get(self::KEY_MAX, 0));
    }

    /** Alasan penawaran boleh disetujui otomatis, atau null bila harus approval manual. */
    public function reasonFor(Quotation $quotation): ?string
    {
        if (! self::enabled() || $quotation->status !== Quotation::STATUS_REQUEST_APPROVE) {
            return null;
        }
        if ($quotation->valid_until !== null && $quotation->valid_until->copy()->startOfDay()->lt(now()->startOfDay())) {
            return null;
        }
        if (! $quotation->quotationItem()->exists() || $quotation->needsSpecialApproval()) {
            return null;
        }

        $totalIdr = (float) $quotation->total_amount * ((float) $quotation->exchange_rate > 0 ? (float) $quotation->exchange_rate : 1.0);
        $max = self::maxAmount();
        if ($max > 0 && $totalIdr > $max + 0.005) {
            return null;
        }

        return 'Semua harga tidak di bawah batas' . (($tipe = $quotation->customer?->tipeHarga()) ? " (customer Tipe {$tipe}: batas harga Tipe {$tipe})" : '')
            . ($max > 0 ? '; nilai Rp ' . number_format($totalIdr, 0, ',', '.') . ' di bawah batas approve otomatis Rp ' . number_format($max, 0, ',', '.') : '') . '.';
    }

    /** Setujui otomatis bila memenuhi syarat. Mengembalikan alasan bila disetujui. */
    public function attempt(Quotation $quotation): ?string
    {
        try {
            $reason = $this->reasonFor($quotation);
            if ($reason === null) {
                return null;
            }
            $quotation->update([
                'status' => Quotation::STATUS_APPROVE,
                'approve_at' => now(),
                'approve_by' => null,
                'auto_approved_reason' => $reason,
            ]);

            return $reason;
        } catch (\Throwable $e) {
            // Gagal approve otomatis tidak menggagalkan pengajuan: penawaran tetap menunggu approval manual.
            Log::warning('Approve otomatis penawaran gagal, tetap menunggu approval', ['quotation' => $quotation->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
