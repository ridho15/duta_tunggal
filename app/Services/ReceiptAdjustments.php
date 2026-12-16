<?php

namespace App\Services;

use App\Helpers\MoneyHelper;
use App\Models\ChartOfAccount;
use App\Models\User;
use App\Support\MenuAccess;
use Illuminate\Validation\ValidationException;

/**
 * Potongan saat Terima Pembayaran (admin bank, PPh 23/22 dipotong customer, potongan penjualan).
 * Setiap potongan ikut melunasi piutang invoice-nya dan dijurnal Debit ke akun jenisnya (config/receipt_adjustments.php).
 */
class ReceiptAdjustments
{
    /** @return array<string, array{label: string, coa: array<int, string>, limited: bool, reference: bool, restricted: bool}> */
    public static function types(): array
    {
        return config('receipt_adjustments.types', []);
    }

    public static function labels(): array
    {
        return array_column(self::types(), 'label');
    }

    public static function canUseRestricted(?User $user): bool
    {
        return $user && (MenuAccess::isSuper($user) || $user->hasRole('Finance Manager'));
    }

    /** Akun aktif pertama dari daftar kode jenis yang bukan akun induk. */
    public static function account(string $type): ?ChartOfAccount
    {
        foreach (self::types()[$type]['coa'] ?? [] as $code) {
            $coa = ChartOfAccount::where('code', $code)->where('is_active', true)->first();
            if ($coa && $coa->isLeaf()) {
                return $coa;
            }
        }

        return null;
    }

    /**
     * Rapikan & validasi baris potongan dari form.
     *
     * @param  array<int, mixed>  $rows  [{invoice_id, type, amount, reference}]
     * @param  array<int, int>  $invoiceIds  invoice yang dipilih di penerimaan ini
     * @return array<int, array<int, array{type: string, label: string, amount: float, reference: ?string, coa_id: int}>> per invoice_id
     *
     * @throws ValidationException
     */
    public static function normalize(array $rows, array $invoiceIds, ?string $paymentMethod, ?User $user): array
    {
        $types = self::types();
        $limit = CustomerReceiptAllocator::roundingLimit();
        $result = [];
        $errors = [];

        foreach (array_values($rows) as $i => $row) {
            $no = $i + 1;
            $amount = round(MoneyHelper::safeParse($row['amount'] ?? 0), 2);
            $type = (string) ($row['type'] ?? '');
            if ($amount <= 0 && $type === '') {
                continue; // baris kosong
            }
            $invoiceId = (int) ($row['invoice_id'] ?? 0);
            $def = $types[$type] ?? null;

            if (! $def) {
                $errors[] = "Potongan baris {$no}: pilih jenis potongan.";
                continue;
            }
            if ($amount <= 0) {
                $errors[] = "Potongan baris {$no} ({$def['label']}): isi nominal lebih dari 0.";
                continue;
            }
            if (! in_array($invoiceId, $invoiceIds, true)) {
                $errors[] = "Potongan baris {$no} ({$def['label']}): pilih invoice yang ikut dibayar di penerimaan ini.";
                continue;
            }
            if ($def['restricted'] && ! self::canUseRestricted($user)) {
                $errors[] = "{$def['label']} hanya boleh dicatat Owner atau Finance Manager. Solusi: minta mereka mencatat penerimaan ini.";
                continue;
            }
            if ($def['limited'] && $amount > $limit + 0.004) {
                $errors[] = "{$def['label']} " . MoneyHelper::rupiah($amount) . ' melebihi batas ' . MoneyHelper::rupiah($limit)
                    . ' per invoice. Solusi: periksa nominal, atau minta Owner menaikkan batas di Pengaturan > Aturan Persetujuan.';
                continue;
            }
            $coa = self::account($type);
            if (! $coa) {
                $errors[] = "Akun untuk {$def['label']} (" . implode(' / ', $def['coa']) . ') tidak ada atau nonaktif di Bagan Akun. Solusi: aktifkan akun itu dulu.';
                continue;
            }

            $reference = $def['reference'] ? (trim((string) ($row['reference'] ?? '')) ?: null) : null;
            $result[$invoiceId][] = [
                'type' => $type, 'label' => $def['label'], 'amount' => $amount,
                'reference' => $reference !== null ? mb_substr($reference, 0, 100) : null, 'coa_id' => (int) $coa->id,
            ];
        }

        if ($result !== [] && (strtolower((string) $paymentMethod) === 'deposit' || in_array($paymentMethod, GiroReceiptService::GIRO_METHODS, true))) {
            $errors[] = 'Potongan hanya untuk pembayaran tunai / transfer. Untuk ' . $paymentMethod . ', catat potongannya di penerimaan tunai/transfer terpisah.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['adjustments' => implode(' ', array_unique($errors))]);
        }

        return $result;
    }

    /** @param  array<int, array<int, array{amount: float}>>  $normalized */
    public static function totals(array $normalized): array
    {
        return array_map(fn ($lines) => round(array_sum(array_column($lines, 'amount')), 2), $normalized);
    }
}
