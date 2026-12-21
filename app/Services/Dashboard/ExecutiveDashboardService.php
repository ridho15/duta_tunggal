<?php

namespace App\Services\Dashboard;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\BalanceSheetService;
use App\Services\IncomeStatementService;
use App\Services\Reports\Center\BusinessSummaryReport;
use Carbon\CarbonImmutable;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Dashboard Owner / Eksekutif: menjawab empat pertanyaan pemilik usaha.
 *  (Persetujuan dan antrean kerja: TaskListService, dipakai semua peran.)
 *  2. Uang: kas cukup?                    -> buku besar akun kas/bank, piutang (AR), hutang (AP)
 *  3. Untung bulan ini?                   -> IncomeStatementService (sama dengan Laporan Laba Rugi)
 *
 * Hanya data nyata. Bila data kosong, nilai tetap 0/null dan view menampilkan penyebab + langkah berikutnya.
 */
class ExecutiveDashboardService
{
    /** Angka bisnis (bukan persetujuan) di-cache singkat per cabang. */
    public const CACHE_TTL_SECONDS = 300;

    public function __construct(
        private IncomeStatementService $incomeStatement,
        private BusinessSummaryReport $businessSummary,
    ) {}

    public function getDashboardData(User $user, ?int $cabangId = null, bool $forceRefresh = false): array
    {
        $today = Carbon::today();
        $cacheKey = sprintf('dashboard_owner_v3_%s_%s', $cabangId ?: 'all', $today->toDateString());

        if ($forceRefresh) {
            Cache::forget($cacheKey);
        }

        $business = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, fn () => [
            'money' => $this->money($cabangId, $today),
            'profit' => $this->profit($cabangId, $today),
            // Penjualan 6 bulan terakhir (bulan ini s.d. hari ini), sumber sama dengan Ringkasan Bisnis
            'sales_trend' => array_slice($this->businessSummary->trend(CarbonImmutable::today()->startOfMonth(), $cabangId), -6),
            'computed_at' => Carbon::now()->format('H:i'),
        ]);

        return $business;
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
            ->where('date', '<=', $today->toDateString())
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
        $todayDate = $today->toDateString();
        $over30Date = $today->copy()->subDays(30)->toDateString();

        $row = AccountReceivable::query()
            ->leftJoin('invoices', fn ($j) => $j->on('invoices.id', '=', 'account_receivables.invoice_id')->whereNull('invoices.deleted_at'))
            ->when($cabangId, fn ($q) => $q->where('account_receivables.cabang_id', $cabangId))
            ->where('account_receivables.status', '!=', 'Lunas')
            ->where('account_receivables.remaining', '>', 0)
            ->selectRaw(
                'COALESCE(SUM(account_receivables.remaining), 0) AS total, '
                . 'COALESCE(SUM(CASE WHEN invoices.due_date < ? THEN account_receivables.remaining ELSE 0 END), 0) AS overdue, '
                . 'SUM(CASE WHEN invoices.due_date < ? THEN 1 ELSE 0 END) AS overdue_count, '
                . 'COUNT(DISTINCT CASE WHEN invoices.due_date < ? THEN account_receivables.customer_id END) AS overdue_customers, '
                . 'COALESCE(SUM(CASE WHEN invoices.due_date < ? THEN account_receivables.remaining ELSE 0 END), 0) AS overdue_over_30, '
                . 'MIN(CASE WHEN invoices.due_date < ? THEN invoices.due_date END) AS oldest_due',
                [$todayDate, $todayDate, $todayDate, $over30Date, $todayDate]
            )
            ->first();

        $oldestDue = $row->oldest_due ?? null;

        return [
            'total' => (float) ($row->total ?? 0),
            'overdue' => (float) ($row->overdue ?? 0),
            'overdue_count' => (int) ($row->overdue_count ?? 0),
            'overdue_customers' => (int) ($row->overdue_customers ?? 0),
            'overdue_over_30' => (float) ($row->overdue_over_30 ?? 0),
            'oldest_overdue_days' => $oldestDue ? (int) Carbon::parse($oldestDue)->startOfDay()->diffInDays($today) : null,
        ];
    }

    protected function payable(?int $cabangId, Carbon $today): array
    {
        $todayDate = $today->toDateString();
        $dueSoonBefore = $today->copy()->addDays(8)->toDateString();

        $row = AccountPayable::query()
            ->leftJoin('invoices', fn ($j) => $j->on('invoices.id', '=', 'account_payables.invoice_id')->whereNull('invoices.deleted_at'))
            ->when($cabangId, fn ($q) => $q->where('account_payables.cabang_id', $cabangId))
            ->where('account_payables.status', '!=', 'Lunas')
            ->where('account_payables.remaining', '>', 0)
            ->selectRaw(
                'COALESCE(SUM(account_payables.remaining), 0) AS total, '
                . 'COALESCE(SUM(CASE WHEN invoices.due_date < ? THEN account_payables.remaining ELSE 0 END), 0) AS due_soon, '
                . 'COUNT(DISTINCT CASE WHEN invoices.due_date < ? THEN account_payables.supplier_id END) AS due_soon_suppliers, '
                . 'COALESCE(SUM(CASE WHEN invoices.due_date < ? THEN account_payables.remaining ELSE 0 END), 0) AS overdue, '
                . 'SUM(CASE WHEN invoices.due_date < ? THEN 1 ELSE 0 END) AS overdue_count, '
                . 'COUNT(DISTINCT CASE WHEN invoices.due_date < ? THEN account_payables.supplier_id END) AS overdue_suppliers, '
                . 'MIN(CASE WHEN invoices.due_date < ? THEN invoices.due_date END) AS nearest_due',
                [$dueSoonBefore, $dueSoonBefore, $todayDate, $todayDate, $todayDate, $dueSoonBefore]
            )
            ->first();

        $nearest = $row->nearest_due ?? null;

        return [
            'total' => (float) ($row->total ?? 0),
            'due_soon' => (float) ($row->due_soon ?? 0),
            'due_soon_suppliers' => (int) ($row->due_soon_suppliers ?? 0),
            'overdue' => (float) ($row->overdue ?? 0),
            'overdue_count' => (int) ($row->overdue_count ?? 0),
            'overdue_suppliers' => (int) ($row->overdue_suppliers ?? 0),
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
}
