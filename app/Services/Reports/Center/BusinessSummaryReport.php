<?php

namespace App\Services\Reports\Center;

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Services\IncomeStatementService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Ringkasan Bisnis untuk owner: laba rugi bulan terpilih dibanding bulan lalu & bulan yang sama tahun lalu (dari buku besar,
 * sama dengan Laporan Keuangan), posisi uang (kas & bank, piutang, hutang, persediaan) dan tren 12 bulan.
 */
class BusinessSummaryReport
{
    private const CACHE_SECONDS = 600;

    public function __construct(private IncomeStatementService $incomeStatement) {}

    /** Laba rugi ringkas satu periode (buku besar). */
    public function pnl(CarbonImmutable $start, CarbonImmutable $end, ?int $cabangId): array
    {
        $key = 'owner-pnl:' . $start->toDateString() . ':' . $end->toDateString() . ':' . ($cabangId ?? 'all');

        return Cache::remember($key, self::CACHE_SECONDS, function () use ($start, $end, $cabangId) {
            $s = $this->incomeStatement->getSummary(['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'cabang_id' => $cabangId]);
            $sales = (float) $s['total_sales_revenue'];

            return [
                'sales' => $sales,
                'cogs' => (float) $s['total_cogs'],
                'gross' => (float) $s['gross_profit'],
                'gross_margin' => $sales > 0 ? round((float) $s['gross_profit'] / $sales * 100, 1) : null,
                'opex' => (float) $s['total_operating_expenses'],
                'other' => (float) $s['net_other_income_expense'] - (float) $s['total_tax_expense'],
                'net' => (float) $s['net_profit'],
                'net_margin' => $sales > 0 ? round((float) $s['net_profit'] / $sales * 100, 1) : null,
            ];
        });
    }

    /**
     * Tren penjualan & laba kotor 12 bulan sampai bulan terpilih (lama ke baru). Satu kueri dikelompokkan per bulan,
     * dengan aturan akun yang sama dengan IncomeStatementService (pendapatan 4xxx Revenue, HPP 5xxx Expense, tanpa jurnal penutup).
     */
    public function trend(CarbonImmutable $month, ?int $cabangId): array
    {
        $from = $month->subMonthsNoOverflow(11)->startOfMonth();
        $to = $month->endOfMonth();
        $key = 'owner-trend:' . $from->toDateString() . ':' . $to->toDateString() . ':' . ($cabangId ?? 'all');

        $byMonth = Cache::remember($key, self::CACHE_SECONDS, function () use ($from, $to, $cabangId) {
            $salesIds = ChartOfAccount::where('type', 'Revenue')->where('code', 'LIKE', '4%')->where('is_active', true)->pluck('id');
            $cogsIds = ChartOfAccount::where('type', 'Expense')->where('code', 'LIKE', '5%')->where('is_active', true)->pluck('id');
            if ($salesIds->isEmpty() && $cogsIds->isEmpty()) {
                return [];
            }
            $sales = $salesIds->isEmpty() ? '0' : 'CASE WHEN coa_id IN (' . $salesIds->implode(',') . ') THEN credit - debit ELSE 0 END';
            $cogs = $cogsIds->isEmpty() ? '0' : 'CASE WHEN coa_id IN (' . $cogsIds->implode(',') . ') THEN debit - credit ELSE 0 END';

            return JournalEntry::query()->whereIn('coa_id', $salesIds->merge($cogsIds))
                ->where('date', '>=', $from->toDateString())->where('date', '<=', $to->toDateString())
                ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
                ->where(fn ($q) => $q->whereNull('journal_type')->orWhere('journal_type', '!=', 'closing'))
                ->groupByRaw("DATE_FORMAT(date, '%Y-%m')")
                ->selectRaw("DATE_FORMAT(date, '%Y-%m') AS ym, SUM($sales) AS sales, SUM($cogs) AS cogs")
                ->get()->mapWithKeys(fn ($r) => [$r->ym => ['sales' => (float) $r->sales, 'cogs' => (float) $r->cogs]])->all();
        });

        $rows = [];
        for ($i = 11; $i >= 0; $i--) {
            $m = $month->subMonthsNoOverflow($i);
            $sales = $byMonth[$m->format('Y-m')]['sales'] ?? 0.0;
            $gross = $sales - ($byMonth[$m->format('Y-m')]['cogs'] ?? 0.0);
            $rows[] = ['month' => $m, 'sales' => $sales, 'gross' => $gross, 'margin' => $sales > 0 ? round($gross / $sales * 100, 1) : null];
        }

        return $rows;
    }

    /**
     * Posisi uang per tanggal: kas & bank dari buku besar; piutang/hutang/persediaan = posisi saat ini (sistem tidak menyimpan
     * saldo historisnya), sehingga hanya ditampilkan untuk bulan berjalan.
     */
    public function position(CarbonImmutable $asOf, ?int $cabangId): array
    {
        $today = CarbonImmutable::today();
        $cashIds = ChartOfAccount::query()->cashBank()->pluck('chart_of_accounts.id');
        $cash = (float) DB::table('journal_entries')->whereNull('deleted_at')->whereIn('coa_id', $cashIds)
            ->whereDate('date', '<=', $asOf)->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
            ->sum(DB::raw('debit - credit'));
        // Saldo awal COA kas/bank: aturan cabang sama dengan Buku Besar & Neraca (hanya konsolidasi / cabang atribusi)
        if (\App\Services\BalanceSheetService::includesOpeningBalance($cabangId)) {
            $cash += (float) ChartOfAccount::query()->whereIn('id', $cashIds)->sum('opening_balance');
        }

        $ar = DB::table('account_receivables as ar')->join('invoices as i', 'i.id', '=', 'ar.invoice_id')
            ->whereNull('ar.deleted_at')->whereNull('i.deleted_at')->where('ar.remaining', '>', 0.5)
            ->when($cabangId, fn ($q) => $q->where('ar.cabang_id', $cabangId))
            ->selectRaw('COALESCE(SUM(ar.remaining),0) AS total, COALESCE(SUM(CASE WHEN i.due_date < ? THEN ar.remaining ELSE 0 END),0) AS overdue, COUNT(DISTINCT CASE WHEN i.due_date < ? THEN ar.customer_id END) AS overdue_customers', [$today, $today])
            ->first();
        $ap = DB::table('account_payables as ap')->join('invoices as i', 'i.id', '=', 'ap.invoice_id')
            ->whereNull('ap.deleted_at')->whereNull('i.deleted_at')->where('ap.remaining', '>', 0.5)
            ->when($cabangId, fn ($q) => $q->where('ap.cabang_id', $cabangId))
            ->selectRaw('COALESCE(SUM(ap.remaining),0) AS total, COALESCE(SUM(CASE WHEN i.due_date <= ? THEN ap.remaining ELSE 0 END),0) AS due30', [$today->addDays(30)])
            ->first();
        $stock = (float) DB::table('inventory_stocks as s')->join('products as p', 'p.id', '=', 's.product_id')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->whereNull('s.deleted_at')->whereNull('p.deleted_at')->whereNull('w.deleted_at')->where('s.qty_available', '>', 0)
            ->when($cabangId, fn ($q) => $q->where('w.cabang_id', $cabangId))
            ->sum(DB::raw('s.qty_available * COALESCE(p.cost_price, 0)'));

        // Hari piutang & hari persediaan dari 3 bulan terakhir (90 hari)
        $last90 = $this->pnl($asOf->subDays(89)->startOfDay(), $asOf, $cabangId);
        $dailySales = $last90['sales'] / 90;
        $dailyCogs = $last90['cogs'] / 90;

        return [
            'as_of' => $asOf,
            'cash' => $cash,
            'ar' => (float) $ar->total,
            'ar_overdue' => (float) $ar->overdue,
            'ar_overdue_customers' => (int) $ar->overdue_customers,
            'ap' => (float) $ap->total,
            'ap_due30' => (float) $ap->due30,
            'stock' => $stock,
            // Piutang termasuk PPN, penjualan buku besar tanpa PPN: dibagi 1,11 agar sebanding (perkiraan)
            'ar_days' => $dailySales > 0 ? (int) round(((float) $ar->total / 1.11) / $dailySales) : null,
            'stock_days' => $dailyCogs > 0 ? (int) round($stock / $dailyCogs) : null,
        ];
    }

    public static function monthOrCurrent(?string $value): CarbonImmutable
    {
        if ($value && preg_match('/^\d{4}-\d{2}$/', $value)) {
            $m = CarbonImmutable::createFromFormat('Y-m-d', $value . '-01')->startOfMonth();
            if ($m->lte(CarbonImmutable::today()->startOfMonth())) {
                return $m;
            }
        }

        return CarbonImmutable::today()->startOfMonth();
    }

    public static function monthLabel(Carbon|CarbonImmutable $m): string
    {
        return $m->locale('id')->translatedFormat('F Y');
    }
}
