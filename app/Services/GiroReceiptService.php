<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\CustomerReceipt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Giro / cek mundur dari customer (Ko Handy 14 Des 2026).
 * Terima: Dr 1122 Piutang Giro Mundur / Cr Piutang Dagang (tagihan lunas, giro tetap menyedot plafon kredit).
 * Cair:   Dr Bank / Cr 1122.
 * Tolak:  penerimaan dibatalkan (jurnal dibalik = Dr Piutang Dagang / Cr 1122, tagihan terbuka lagi);
 *         biaya tolak bank jadi beban perusahaan: Dr 8000.01 Biaya Administrasi Bank / Cr Bank.
 */
class GiroReceiptService
{
    public const GIRO_METHODS = ['Giro', 'Cheque'];

    public const GIRO_COA_CODE = '1122';

    public const BANK_FEE_COA_CODE = '8000.01';

    public function __construct(
        private readonly LedgerPostingService $ledger,
        private readonly CustomerReceiptCancellation $cancellation,
    ) {}

    public static function giroCoa(): ChartOfAccount
    {
        $coa = ChartOfAccount::query()->where('code', self::GIRO_COA_CODE)->where('is_active', true)->first();
        if (! $coa) {
            throw ValidationException::withMessages(['payment_method' => 'Akun 1122 Piutang Giro Mundur belum ada atau nonaktif. Solusi: aktifkan / buat akun 1122 di Bagan Akun, lalu simpan lagi.']);
        }

        return $coa;
    }

    /** Jumlah giro belum cair per customer; tetap dihitung sebagai pemakaian plafon kredit. */
    public static function pendingAmount(int $customerId): float
    {
        return (float) CustomerReceipt::withoutGlobalScopes()
            ->where('customer_id', $customerId)
            ->where('giro_status', CustomerReceipt::GIRO_PENDING)
            ->whereNotIn('status', ['Cancelled', 'cancelled'])
            ->whereNull('deleted_at')
            ->sum('total_payment_idr');
    }

    public function clear(CustomerReceipt $receipt, int $bankCoaId, string $date, User $user): CustomerReceipt
    {
        return DB::transaction(function () use ($receipt, $bankCoaId, $date, $user) {
            $locked = $this->lockPending($receipt);
            if (\Illuminate\Support\Carbon::parse($date)->lt(\Illuminate\Support\Carbon::parse($locked->payment_date)->startOfDay())) {
                throw ValidationException::withMessages(['clear_date' => 'Tanggal cair tidak boleh sebelum tanggal giro diterima (' . $locked->payment_date . ').']);
            }
            $bank = $this->bankCoa($bankCoaId);
            AccountingPeriod::ensureDateIsOpen($date, $locked->cabang_id);

            $amount = $this->giroFaceAmount($locked);
            if ($amount <= 0) {
                throw ValidationException::withMessages(['giro' => "Nominal giro REC-{$locked->id} tidak ditemukan pada rincian penerimaan. "
                    .'Solusi: batalkan penerimaan giro ini lalu catat ulang, atau hubungi admin keuangan untuk memeriksa rinciannya.']);
            }

            $this->ledger->postReceiptAdjustment($locked, $bank->id, self::giroCoa()->id, $amount, $date,
                "Pencairan {$locked->payment_method} {$locked->payment_reference} (REC-{$locked->id})", 'giro_clear');

            $locked->forceFill([
                'giro_status' => CustomerReceipt::GIRO_CLEARED, 'giro_bank_coa_id' => $bank->id,
                'giro_settled_date' => $date, 'giro_settled_by' => $user->getKey(),
            ])->saveQuietly();

            return $locked->fresh();
        });
    }

    public function bounce(CustomerReceipt $receipt, string $reason, float $fee, ?int $feeBankCoaId, string $date, User $user): CustomerReceipt
    {
        return DB::transaction(function () use ($receipt, $reason, $fee, $feeBankCoaId, $date, $user) {
            $locked = $this->lockPending($receipt);
            $fee = round(max(0, $fee), 2);
            $bank = $fee > 0 ? $this->bankCoa((int) ($feeBankCoaId ?: $locked->giro_bank_coa_id)) : null;
            if ($fee > 0) {
                AccountingPeriod::ensureDateIsOpen($date, $locked->cabang_id);
            }

            $this->cancellation->cancel($locked, 'Giro ditolak: ' . trim($reason), $user, true);

            if ($fee > 0) {
                $feeCoa = ChartOfAccount::query()->where('code', self::BANK_FEE_COA_CODE)->where('is_active', true)->first();
                if (! $feeCoa) {
                    throw ValidationException::withMessages(['fee' => 'Akun 8000.01 Biaya Administrasi Bank belum ada. Solusi: buat akun itu di Bagan Akun, atau kosongkan biaya tolak dan catat lewat jurnal memorial.']);
                }
                $this->ledger->postReceiptAdjustment($locked, $feeCoa->id, $bank->id, $fee, $date,
                    "Biaya tolak {$locked->payment_method} {$locked->payment_reference} (REC-{$locked->id})", 'giro_bounce_fee');
            }

            $locked->forceFill([
                'giro_status' => CustomerReceipt::GIRO_BOUNCED, 'giro_settled_date' => $date,
                'giro_settled_by' => $user->getKey(), 'giro_bounce_fee' => $fee > 0 ? $fee : null,
            ])->saveQuietly();

            return $locked->fresh();
        });
    }

    /**
     * Nominal yang benar-benar didebit ke 1122 saat giro diterima = nilai lembar giro: rincian uang (bukan rincian
     * penghapusan selisih/Pembulatan, yang sudah dijurnal ke akun Pembulatan). total_payment_idr tidak dipakai karena
     * ikut memuat penghapusan selisih, sehingga kurang bayar kecil ikut masuk bank dan lebih bayar kecil tertinggal di 1122.
     */
    private function giroFaceAmount(CustomerReceipt $receipt): float
    {
        return round((float) $receipt->customerReceiptItem()
            ->where(fn ($q) => $q->whereNull('method')->orWhereNotIn('method', [CustomerReceiptAllocator::WRITE_OFF_METHOD, 'Deposit']))
            ->sum(DB::raw('COALESCE(NULLIF(amount_idr, 0), amount)')), 2);
    }

    private function lockPending(CustomerReceipt $receipt): CustomerReceipt
    {
        $locked = CustomerReceipt::withoutGlobalScopes()->lockForUpdate()->findOrFail($receipt->getKey());
        if ($locked->giro_status !== CustomerReceipt::GIRO_PENDING || in_array(strtolower((string) $locked->status), ['cancelled'], true)) {
            throw ValidationException::withMessages(['giro' => 'Giro ini sudah ' . ($locked->giro_status === CustomerReceipt::GIRO_CLEARED ? 'cair' : 'diproses') . '. Muat ulang halaman.']);
        }

        return $locked;
    }

    private function bankCoa(int $coaId): ChartOfAccount
    {
        $coa = ChartOfAccount::query()->whereKey($coaId)->where('is_active', true)->where('code', 'like', '1112%')->first();
        if (! $coa) {
            throw ValidationException::withMessages(['bank_coa_id' => 'Pilih akun Bank (kode 1112) yang aktif.']);
        }

        return $coa;
    }
}
