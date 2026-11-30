<?php

namespace App\Services\Dashboard;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\ChartOfAccount;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\SaleOrder;
use App\Models\SuratJalan;
use App\Models\User;
use App\Services\BalanceSheetService;
use App\Services\IncomeStatementService;
use App\Services\SaleOrderDeliveryProgress;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Dashboard Owner / Eksekutif: menjawab empat pertanyaan pemilik usaha.
 *  1. Apa yang menunggu keputusan saya?  -> PendingApprovalService (per user, tanpa cache)
 *  2. Uang: kas cukup?                    -> buku besar akun kas/bank, piutang (AR), hutang (AP)
 *  3. Untung bulan ini?                   -> IncomeStatementService (sama dengan Laporan Laba Rugi)
 *  4. Sinyal operasional                  -> stok di bawah minimum, SO belum dibuatkan DO, surat jalan belum ditagih
 *
 * Hanya data nyata. Bila data kosong, nilai tetap 0/null dan view menampilkan penyebab + langkah berikutnya.
 */
class ExecutiveDashboardService
{
    /** Angka bisnis (bukan persetujuan) di-cache singkat per cabang. */
    public const CACHE_TTL_SECONDS = 120;

    public function __construct(
        private IncomeStatementService $incomeStatement,
        private PendingApprovalService $pendingApprovals,
    ) {}

    public function getDashboardData(User $user, ?int $cabangId = null, bool $forceRefresh = false): array
    {
        $today = Carbon::today();
        $cacheKey = sprintf('dashboard_owner_v2_%s_%s', $cabangId ?: 'all', $today->toDateString());

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        $business = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, fn () => [
            'money' => $this->money($cabangId, $today),
            'profit' => $this->profit($cabangId, $today),
            'signals' => $this->signals($cabangId),
            'computed_at' => Carbon::now()->format('H:i'),
        ]);

        return $business + [
            'filterCabangId' => $cabangId,
            'todayFormatted' => Carbon::now()->locale('id')->isoFormat('dddd, D MMMM Y'),
            'approvals' => $this->pendingApprovals->forUser($user, $cabangId),
        ];
    }

    // ------------------------------------------------------------------ 2. uang

    protected function money(?int $cabangId, Carbon $today): array
    {
        return [
            'cash' => $this->cashBank($cabangId, $today),
            'receivable' => $this->receivable($cabangId, $today),
            'payable' => $this->payable($cabangId, $today),
        ];
    }

    /**
     * Saldo kas & bank = saldo awal COA (sesuai aturan neraca per cabang) + Σ(debit − kredit) jurnal s.d. hari ini
     * pada akun kas/bank paling bawah (scope ChartOfAccount::cashBank, sama dengan pilihan akun di Kas & Bank).
     */
    public function cashBank(?int $cabangId, Carbon $today): array
    {
        $accounts = ChartOfAccount::query()->cashBank()->orderBy('chart_of_accounts.code')
            ->get(['chart_of_accounts.id', 'chart_of_accounts.code', 'chart_of_accounts.name', 'chart_of_accounts.opening_balance']);

        if ($accounts->isEmpty()) {
            return ['has_accounts' => false, 'has_entries' => false, 'balance' => 0.0, 'accounts' => [], 'month_in' => 0.0, 'month_out' => 0.0];
        }

        $ids = $accounts->pluck('id');
        $sums = JournalEntry::query()->whereIn('coa_id', $ids)
            ->whereDate('date', '<=', $today)
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
            ->groupBy('coa_id')
            ->selectRaw('coa_id, SUM(debit) AS d, SUM(credit) AS c')
            ->get()->keyBy('coa_id');

        $month = JournalEntry::query()->whereIn('coa_id', $ids)
            ->whereBetween('date', [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()])
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
            ->selectRaw('COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c')
            ->first();

        $includeOpening = BalanceSheetService::includesOpeningBalance($cabangId);
        $rows = $accounts->map(function ($a) use ($sums, $includeOpening) {
            $s = $sums->get($a->id);

            return [
                'code' => $a->code,
                'name' => $a->name,
                'balance' => ($includeOpening ? (float) $a->opening_balance : 0.0) + (float) ($s->d ?? 0) - (float) ($s->c ?? 0),
            ];
        })->filter(fn ($r) => abs($r['balance']) >= 0.5)->sortByDesc('balance')->values();

        return [
            'has_accounts' => true,
            'has_entries' => $sums->isNotEmpty() || $rows->isNotEmpty(),
            'balance' => (float) $rows->sum('balance'),
            'accounts' => $rows->all(),
            'month_in' => (float) ($month->d ?? 0),
            'month_out' => (float) ($month->c ?? 0),
        ];
    }

    protected function receivable(?int $cabangId, Carbon $today): array
    {
        $open = AccountReceivable::query()
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
            ->where('status', '!=', 'Lunas')->where('remaining', '>', 0);
        $overdue = (clone $open)->whereHas('invoice', fn ($q) => $q->whereDate('due_date', '<', $today));

        return [
            'total' => (float) (clone $open)->sum('remaining'),
            'overdue' => (float) (clone $overdue)->sum('remaining'),
            'overdue_customers' => (clone $overdue)->distinct('customer_id')->count('customer_id'),
        ];
    }

    protected function payable(?int $cabangId, Carbon $today): array
    {
        $open = AccountPayable::query()
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
            ->where('status', '!=', 'Lunas')->where('remaining', '>', 0);
        $dueSoon = (clone $open)->whereHas('invoice', fn ($q) => $q->whereDate('due_date', '<=', $today->copy()->addDays(7)));
        $overdue = (clone $open)->whereHas('invoice', fn ($q) => $q->whereDate('due_date', '<', $today));

        $nearest = \App\Models\Invoice::withoutGlobalScopes()
            ->whereIn('id', (clone $dueSoon)->select('invoice_id'))->min('due_date');

        return [
            'total' => (float) (clone $open)->sum('remaining'),
            'due_soon' => (float) (clone $dueSoon)->sum('remaining'),
            'due_soon_suppliers' => (clone $dueSoon)->distinct('supplier_id')->count('supplier_id'),
            'overdue' => (float) $overdue->sum('remaining'),
            'nearest_date' => $nearest ? Carbon::parse($nearest)->locale('id')->isoFormat('D MMM Y') : null,
        ];
    }

    // ------------------------------------------------------------------ 3. laba

    /**
     * Bulan berjalan (tanggal 1 s.d. hari ini) dibanding periode yang sama bulan lalu, plus bulan lalu penuh.
     * Sumber: IncomeStatementService::getSummary (jurnal akun 4 dan 5), sama dengan Laporan Laba Rugi.
     */
    protected function profit(?int $cabangId, Carbon $today): array
    {
        $curStart = $today->copy()->startOfMonth();
        $prevStart = $curStart->copy()->subMonthNoOverflow();
        $prevMonthEnd = $prevStart->copy()->endOfMonth()->startOfDay();
        $prevSameEnd = $prevStart->copy()->addDays($today->day - 1)->min($prevMonthEnd);

        $current = $this->periodSummary($curStart, $today, $cabangId);
        $previousSame = $this->periodSummary($prevStart, $prevSameEnd, $cabangId);
        $previousFull = $this->periodSummary($prevStart, $prevMonthEnd, $cabangId);

        return [
            'current' => $current + ['label' => $this->rangeLabel($curStart, $today)],
            'previous_same' => $previousSame + ['label' => $this->rangeLabel($prevStart, $prevSameEnd)],
            'previous_full' => $previousFull + ['label' => $prevStart->locale('id')->isoFormat('MMMM Y')],
            'current_month_name' => $curStart->locale('id')->isoFormat('MMMM Y'),
            'sales_delta_pct' => $previousSame['sales'] > 0 ? round(($current['sales'] - $previousSame['sales']) / $previousSame['sales'] * 100, 1) : null,
            'report_url' => route('laporan.financial.income-statement', array_filter([
                'start_date' => $curStart->toDateString(), 'end_date' => $today->toDateString(), 'cabang_id' => $cabangId,
            ])),
        ];
    }

    /** @return array{sales: float, cogs: float, gross_profit: float, margin: float|null, net_profit: float, has_data: bool} */
    protected function periodSummary(Carbon $start, Carbon $end, ?int $cabangId): array
    {
        $s = $this->incomeStatement->getSummary([
            'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'cabang_id' => $cabangId,
        ]);
        $sales = (float) $s['total_sales_revenue'];

        return [
            'sales' => $sales,
            'cogs' => (float) $s['total_cogs'],
            'gross_profit' => (float) $s['gross_profit'],
            'margin' => $sales > 0 ? round((float) $s['gross_profit'] / $sales * 100, 1) : null,
            'net_profit' => (float) $s['net_profit'],
            'has_data' => ($s['sales_revenue_accounts_count'] + $s['cogs_accounts_count'] + $s['operating_expenses_accounts_count']) > 0
                && (abs($sales) + abs((float) $s['total_cogs']) + abs((float) $s['total_operating_expenses'])) > 0,
        ];
    }

    private function rangeLabel(Carbon $start, Carbon $end): string
    {
        return $start->day === $end->day
            ? $start->locale('id')->isoFormat('D MMM Y')
            : $start->day . ' s.d. ' . $end->locale('id')->isoFormat('D MMM Y');
    }

    // ------------------------------------------------------------------ 4. sinyal operasional

    protected function signals(?int $cabangId): array
    {
        $low = InventoryStock::query()
            ->where('qty_min', '>', 0)->whereColumn('qty_available', '<=', 'qty_min')
            ->when($cabangId, fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->where('cabang_id', $cabangId)));

        $undelivered = SaleOrder::query()
            ->whereIn('status', SaleOrder::DELIVERABLE_STATUSES)
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
            ->whereHas('saleOrderItem', fn ($i) => $i->whereRaw(SaleOrderDeliveryProgress::availableQuantitySql('sale_order_items') . ' > 0'));
        $oldestUndelivered = (clone $undelivered)->min('approve_at');

        $unbilled = SuratJalan::query()->where('status', SuratJalan::STATUS_ISSUED)
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
            ->get()->reject(fn (SuratJalan $sj) => $sj->isInvoiced())->count();

        return [
            'low_stock_products' => (clone $low)->distinct('product_id')->count('product_id'),
            'out_of_stock_products' => (clone $low)->where('qty_available', '<=', 0)->distinct('product_id')->count('product_id'),
            'undelivered_so' => $undelivered->count(),
            'undelivered_oldest_days' => $oldestUndelivered ? (int) Carbon::parse($oldestUndelivered)->startOfDay()->diffInDays(Carbon::today()) : null,
            'unbilled_sj' => $unbilled,
        ];
    }
}
