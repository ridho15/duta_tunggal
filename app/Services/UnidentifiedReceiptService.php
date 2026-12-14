<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\UnidentifiedReceipt;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dana masuk tanpa nama customer (Ko Handy 14 Des 2026).
 * Catat:   Dr Kas/Bank / Cr 2160.05 Titipan Belum Teridentifikasi.
 * Alihkan: kasir memilih customer → titip dana customer baru (Dr 2160.05 / Cr 2160.04 Deposit Pelanggan),
 *          saldonya langsung bisa dipakai melunasi invoice. Kas/Bank tidak bertambah dua kali.
 */
class UnidentifiedReceiptService
{
    public function __construct(private readonly LedgerPostingService $ledger) {}

    public function record(array $data, User $user): UnidentifiedReceipt
    {
        $holding = $this->holdingAccount();
        $bank = \App\Support\CustomerReceiptAccounts::query($data['payment_method'] ?? 'Transfer')->whereKey((int) $data['coa_id'])->first();
        if (! $bank) {
            throw ValidationException::withMessages(['coa_id' => 'Pilih akun ' . (($data['payment_method'] ?? '') === 'Cash' ? 'Kas' : 'Bank') . ' penerima yang aktif.']);
        }
        AccountingPeriod::ensureDateIsOpen($data['receipt_date'], $user->cabang_id);

        return DB::transaction(function () use ($data, $user, $holding, $bank) {
            $receipt = UnidentifiedReceipt::create([
                'number' => $this->nextNumber($data['receipt_date']),
                'cabang_id' => $user->cabang_id,
                'receipt_date' => $data['receipt_date'],
                'coa_id' => $bank->id,
                'amount' => round((float) $data['amount'], 2),
                'payment_method' => $data['payment_method'] ?? 'Transfer',
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => UnidentifiedReceipt::STATUS_OPEN,
                'created_by' => $user->getKey(),
            ]);
            $this->ledger->postUnidentifiedReceipt($receipt, $holding->id);

            return $receipt;
        });
    }

    public function assign(UnidentifiedReceipt $receipt, int $customerId, string $date, User $user): Deposit
    {
        $holding = $this->holdingAccount();
        $depositAccount = Deposit::customerDepositAccount();
        if (! $depositAccount) {
            throw ValidationException::withMessages(['customer_id' => 'Akun Deposit Pelanggan (' . config('coa.customer_deposit') . ') belum ada di Bagan Akun.']);
        }
        $customer = Customer::find($customerId);
        if (! $customer) {
            throw ValidationException::withMessages(['customer_id' => 'Pilih customer pemilik dana.']);
        }

        return DB::transaction(function () use ($receipt, $customer, $date, $user, $holding, $depositAccount) {
            $locked = UnidentifiedReceipt::query()->lockForUpdate()->findOrFail($receipt->getKey());
            if (! $locked->isOpen()) {
                throw ValidationException::withMessages(['customer_id' => "Dana {$locked->number} sudah dialihkan ke customer. Muat ulang halaman."]);
            }
            if ($date < $locked->receipt_date->toDateString()) {
                throw ValidationException::withMessages(['assigned_date' => 'Tanggal alih tidak boleh sebelum tanggal dana masuk (' . $locked->receipt_date->format('d/m/Y') . ').']);
            }
            AccountingPeriod::ensureDateIsOpen($date, $locked->cabang_id);

            $deposit = Deposit::create([
                'deposit_number' => app(DepositNumberGenerator::class)->generate(),
                'from_model_type' => Customer::class,
                'from_model_id' => $customer->id,
                'amount' => (float) $locked->amount,
                'used_amount' => 0,
                'remaining_amount' => (float) $locked->amount,
                'coa_id' => $depositAccount->id,
                'payment_coa_id' => $holding->id, // sumber: akun penampung, bukan bank (bank sudah dicatat saat dana masuk)
                'note' => mb_substr("Dari dana belum teridentifikasi {$locked->number}" . ($locked->reference ? " ({$locked->reference})" : ''), 0, 255),
                'status' => 'active',
                'created_by' => $user->getKey(),
                'payment_date' => $date,
                'payment_method' => $locked->payment_method,
                'payment_reference' => $locked->reference,
                'cabang_id' => $locked->cabang_id,
            ]);
            $this->ledger->postDeposit($deposit, $locked->cabang_id ? (int) $locked->cabang_id : null, $date);

            $locked->update([
                'status' => UnidentifiedReceipt::STATUS_ASSIGNED,
                'customer_id' => $customer->id,
                'deposit_id' => $deposit->id,
                'assigned_date' => $date,
                'assigned_by' => $user->getKey(),
            ]);

            return $deposit;
        });
    }

    private function holdingAccount(): ChartOfAccount
    {
        $coa = UnidentifiedReceipt::account();
        if (! $coa) {
            throw ValidationException::withMessages(['amount' => 'Akun ' . config('coa.unidentified_deposit') . ' Titipan Belum Teridentifikasi belum ada atau nonaktif. Solusi: jalankan update (migrate) atau buat akun itu di Bagan Akun.']);
        }

        return $coa;
    }

    private function nextNumber(string $date): string
    {
        $prefix = 'DBT-' . str_replace('-', '', substr($date, 0, 10)) . '-';
        $last = UnidentifiedReceipt::query()->where('number', 'like', $prefix . '%')->lockForUpdate()->orderByDesc('number')->value('number');

        return $prefix . str_pad((string) ((int) substr((string) $last, -3) + 1), 3, '0', STR_PAD_LEFT);
    }
}
