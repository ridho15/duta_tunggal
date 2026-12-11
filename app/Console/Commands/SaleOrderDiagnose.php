<?php

namespace App\Console\Commands;

use App\Models\Deposit;
use App\Models\SaleOrder;
use App\Services\CreditValidationService;
use App\Services\SaleOrderAutoApproval;
use Illuminate\Console\Command;

/**
 * Menjelaskan kenapa SO tertahan (belum bisa dibuat DO). Hanya membaca, tidak mengubah data.
 * Contoh: php artisan so:diagnosa SO-00269 SO-00264
 */
class SaleOrderDiagnose extends Command
{
    protected $signature = 'so:diagnosa {numbers* : Nomor SO, boleh tanpa awalan (00269)}';

    protected $description = 'Cek kenapa SO tertahan: status, COD/verifikasi kasir, saldo titip, kredit, DO (hanya membaca)';

    public function handle(CreditValidationService $credit, SaleOrderAutoApproval $auto): int
    {
        foreach ($this->argument('numbers') as $raw) {
            $upper = strtoupper(trim((string) $raw));
            $number = preg_match('/^(SO-|LEGACY-)/', $upper) ? $upper : 'SO-'.$upper;
            $so = SaleOrder::withoutGlobalScopes()->with('customer')->where('so_number', $number)->first();
            if (! $so) {
                $this->line("{$number}: tidak ditemukan.");

                continue;
            }

            $total = $so->grandTotal();
            $titip = $so->customer_id ? Deposit::availableForCustomer((int) $so->customer_id) : 0.0;
            $dos = $so->deliveryOrder()->withoutGlobalScopes()->get(['delivery_orders.do_number', 'delivery_orders.status'])
                ->map(fn ($d) => "{$d->do_number} ({$d->status})")->implode(', ');

            $this->line(sprintf('%s | %s | customer: %s (%s) | total Rp %s | status: %s | kasir: %s | titip bebas Rp %s | DO: %s',
                $so->so_number, $so->order_date?->format('d/m/Y') ?? '-', $so->customer?->name ?? '-', $so->customer?->tipe_pembayaran ?? '-',
                number_format($total, 0, ',', '.'), $so->status, $so->isCod() ? ($so->isCashierApproved() ? 'sudah' : 'BELUM') : 'bukan COD',
                number_format($titip, 0, ',', '.'), $dos !== '' ? $dos : '-'));
            $this->line('  -> '.$this->diagnose($so, $total, $titip, $credit, $auto));
        }

        return self::SUCCESS;
    }

    private function diagnose(SaleOrder $so, float $total, float $titip, CreditValidationService $credit, SaleOrderAutoApproval $auto): string
    {
        if (in_array($so->status, ['draft'], true)) {
            return 'Masih Draft: sales belum mengajukan approval.';
        }
        if ($so->isCod() && ! $so->isCashierApproved()) {
            $saldo = $titip + 0.005 >= $total
                ? 'Saldo titip cukup.'
                : 'Saldo titip KURANG Rp '.number_format($total - $titip, 0, ',', '.').': catat titip dana dulu, atau Owner/Finance Manager isi alasan pengecualian.';

            return in_array($so->status, array_merge(['request_approve'], SaleOrder::DELIVERABLE_STATUSES), true)
                ? "Menunggu Verifikasi Kasir (tombol di halaman SO). {$saldo}"
                : "Status {$so->status} tidak bisa diverifikasi kasir.";
        }
        if ($so->status === 'request_approve') {
            $reasons = [];
            if ($so->priceLimitViolations() !== []) {
                $reasons[] = 'ada harga di bawah batas';
            }
            if ($so->customer && $so->customer->tipe_pembayaran === 'Kredit') {
                $check = $credit->canCustomerMakePurchase($so->customer, $total);
                foreach ($check['blocks'] ?? [] as $msg) {
                    $reasons[] = $msg;
                }
            }
            $autoReason = $auto->reasonFor($so);

            return 'Menunggu approval atasan'.($reasons ? ': '.implode('; ', $reasons) : '').($autoReason ? ' (memenuhi approve otomatis, akan disetujui saat diajukan ulang)' : '').'.';
        }
        if ($so->canCreateDeliveryOrder()) {
            return 'Tidak tertahan: DO bisa dibuat dari halaman SO.';
        }

        return "Status {$so->status}: DO tidak bisa dibuat (".SaleOrder::statusLabel($so->status).').';
    }
}
