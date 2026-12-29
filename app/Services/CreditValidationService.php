<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\AccountReceivable;
use App\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CreditValidationService
{
    public function canCustomerMakePurchase(Customer $customer, float $orderAmount, bool $lock = true): array
    {
        $result = [
            'can_purchase' => true,
            'messages' => [],
            'warnings' => [],
            'blocks' => [],
        ];

        if ($customer->tipe_pembayaran === 'Kredit') {
            $creditLimitCheck = $this->checkCreditLimit($customer, $orderAmount, $lock);
            if (!$creditLimitCheck['is_valid']) {
                $result['can_purchase'] = false;
                $result['messages'][] = $creditLimitCheck['message'];
                $result['blocks']['limit'] = $creditLimitCheck['message'];
            }

            $overdueCheck = $this->checkOverdueCredits($customer);
            if (!$overdueCheck['is_valid']) {
                $result['can_purchase'] = false;
                $result['messages'][] = $overdueCheck['message'];
                $result['blocks']['overdue'] = $overdueCheck['message'];
                $result['overdue_detail'] = $overdueCheck['detail'];
            }

            $creditUsage = $this->getCreditUsagePercentage($customer);
            if ($creditUsage >= 80 && $creditUsage < 100) {
                $result['warnings'][] = "Peringatan: Penggunaan kredit customer sudah mencapai {$creditUsage}% dari limit";
            }
        } elseif ($this->policyEnabled()) {
            // D7: COD/Bebas tidak diblokir oleh limit — hanya informasi (tagihan jatuh tempo & piutang berjalan).
            $overdueCheck = $this->checkOverdueCredits($customer);
            if (! $overdueCheck['is_valid']) {
                $result['warnings'][] = 'Peringatan: ' . $overdueCheck['message'];
            }
        }

        return $result;
    }

    /**
     * Check credit limit atomically using a row-level lock to prevent race conditions
     * where two concurrent SO submissions both pass the credit limit check.
     */
    public function checkCreditLimit(Customer $customer, float $orderAmount, bool $lock = true): array
    {
        if ($customer->kredit_limit <= 0) {
            return [
                'is_valid' => false,
                'message' => 'Customer tidak memiliki kredit limit yang valid'
            ];
        }

        $evaluate = function (Customer $targetCustomer) use ($orderAmount): array {
            // T3.2 (flag credit_policy, D27): pemakaian = paparan (piutang + SO aktif yang belum ditagih); perilaku lama: piutang saja.
            $exposure = $this->policyEnabled() ? app(CreditExposure::class) : null;
            $currentCreditUsage = $exposure ? $exposure->exposure($targetCustomer) : $this->getCurrentCreditUsage($targetCustomer);
            $totalAfterOrder = $currentCreditUsage + $orderAmount;

            if ($totalAfterOrder > $targetCustomer->kredit_limit) {
                $openSo = $exposure ? $exposure->openSalesOrders($targetCustomer)['total'] : 0;

                return [
                    'is_valid' => false,
                    'message' => sprintf(
                        'Kredit limit tidak mencukupi. Limit: Rp %s, Terpakai: Rp %s%s, Order: Rp %s, Total akan menjadi: Rp %s',
                        number_format($targetCustomer->kredit_limit, 0, ',', '.'),
                        number_format($currentCreditUsage, 0, ',', '.'),
                        $openSo > 0 ? ' (termasuk SO terbuka Rp ' . number_format($openSo, 0, ',', '.') . ')' : '',
                        number_format($orderAmount, 0, ',', '.'),
                        number_format($totalAfterOrder, 0, ',', '.')
                    )
                ];
            }

            return [
                'is_valid' => true,
                'message' => 'Kredit limit mencukupi'
            ];
        };

        if (! $lock) {
            return $evaluate($customer);
        }

        // Lock the customer row for the duration of this check so that concurrent
        // requests cannot both read the same outstanding balance before either commits.
        return DB::transaction(function () use ($customer, $evaluate) {
            // Re-fetch inside the transaction with a write lock.
            $lockedCustomer = Customer::withoutGlobalScopes()
                ->where('id', $customer->id)
                ->lockForUpdate()
                ->first();

            return $evaluate($lockedCustomer);
        });
    }

    public function checkOverdueCredits(Customer $customer): array
    {
        $overdueInvoices = $this->getOverdueInvoices($customer);

        if ($overdueInvoices->count() > 0) {
            $remainingOverdue = (float) $overdueInvoices->sum('ar_remaining');
            $oldestOverdue = $overdueInvoices->first();
            $daysPastDue = (int) Carbon::parse($oldestOverdue->due_date)->startOfDay()->diffInDays(Carbon::today());
            $legacyCount = $overdueInvoices->filter(fn ($invoice) => \App\Models\Invoice::isMigratedNumber($invoice->invoice_number))->count();

            return [
                'is_valid' => false,
                'detail' => [
                    'count' => $overdueInvoices->count(),
                    'remaining' => $remainingOverdue,
                    'oldest_days' => $daysPastDue,
                    'oldest_number' => (string) $oldestOverdue->invoice_number,
                    'legacy_count' => $legacyCount,
                ],
                'message' => sprintf(
                    'Customer memiliki %d tagihan lewat jatuh tempo, sisa Rp %s. Tertua lewat %d hari (Invoice: %s)%s',
                    $overdueInvoices->count(),
                    number_format($remainingOverdue, 0, ',', '.'),
                    $daysPastDue,
                    $oldestOverdue->invoice_number,
                    $legacyCount > 0 ? sprintf('. %d di antaranya hasil migrasi V1, cocokkan dengan V1', $legacyCount) : ''
                )
            ];
        }

        return [
            'is_valid' => true,
            'message' => 'Tidak ada tagihan yang jatuh tempo'
        ];
    }

    public function getCurrentCreditUsage(Customer $customer): float
    {
        // Hitung seluruh sisa piutang aktif yang masih memiliki outstanding balance (Unpaid maupun Partial)
        return (float) (CreditExposure::withoutLegacyInvoices(AccountReceivable::where('customer_id', $customer->id), 'invoice_id')
            ->where('remaining', '>', 0)
            ->sum('remaining') ?? 0);
    }

    public function getCreditUsagePercentage(Customer $customer): float
    {
        if ($customer->kredit_limit <= 0) {
            return 0;
        }

        $currentUsage = $this->getCurrentCreditUsage($customer);
        return round(($currentUsage / $customer->kredit_limit) * 100, 2);
    }

    public function getOverdueInvoices(Customer $customer)
    {
        // Cari faktur jatuh tempo yang masih memiliki sisa piutang aktif (mendukung model SuratJalan maupun SaleOrder)
        return CreditExposure::withoutLegacyInvoices(Invoice::withoutGlobalScope('App\Models\Scopes\CabangScope'), 'invoices.id')
            ->join('account_receivables', 'invoices.id', '=', 'account_receivables.invoice_id')
            ->where('account_receivables.customer_id', $customer->id)
            ->where('account_receivables.remaining', '>', 0)
            ->whereNull('account_receivables.deleted_at')
            ->where('invoices.due_date', '<', Carbon::now())
            ->whereNotIn('invoices.status', [Invoice::STATUS_CANCELLED, 'canceled', 'paid'])
            ->select('invoices.*', 'account_receivables.remaining as ar_remaining')
            ->orderBy('invoices.due_date', 'asc')
            ->get();
    }

    public function getCreditSummary(Customer $customer): array
    {
        $currentUsage = $this->getCurrentCreditUsage($customer);
        $overdueInvoices = $this->getOverdueInvoices($customer);
        $usagePercentage = $this->getCreditUsagePercentage($customer);

        $legacy = [
            'credit_limit' => $customer->kredit_limit,
            'current_usage' => $currentUsage,
            'available_credit' => $customer->kredit_limit - $currentUsage,
            'usage_percentage' => $usagePercentage,
            'overdue_count' => $overdueInvoices->count(),
            'overdue_total' => $overdueInvoices->sum('total'),
            'tempo_kredit_days' => $customer->tempo_kredit,
            'payment_type' => $customer->tipe_pembayaran
        ];

        // T3.2: kunci tambahan (paparan, SO terbuka, umur tagihan tertua, deposit, kebijakan) untuk SEMUA tipe pembayaran;
        // kunci lama tidak berubah nilainya.
        return $legacy + array_diff_key(app(CreditExposure::class)->summary($customer), $legacy);
    }

    /** Kebijakan kredit T3.2 (paparan, COD/Bebas informasi) aktif? */
    public function policyEnabled(): bool
    {
        return (bool) config('sales.controls.credit_policy', false);
    }
}
