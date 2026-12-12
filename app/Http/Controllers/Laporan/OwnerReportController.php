<?php

namespace App\Http\Controllers\Laporan;

use App\Http\Controllers\Controller;
use App\Models\Cabang;
use App\Services\Reports\Center\BusinessSummaryReport;
use App\Services\Reports\Center\ProfitabilityReport;
use App\Services\Reports\Center\SlowStockReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/** Laporan gambaran usaha untuk owner (Pusat Laporan > Gambaran Usaha). Akses lewat checklist (EnforceAccess). */
class OwnerReportController extends Controller
{
    /** Pengguna terikat satu cabang hanya melihat cabangnya. */
    private function cabangFilter(Request $request): ?int
    {
        $user = Auth::user();
        if ($user && ! in_array('all', (array) ($user->manage_type ?? []), true) && $user->cabang_id && ! \App\Support\Access::isSuper($user)) {
            $requested = $request->integer('cabang_id');

            return in_array($requested, $user->cabangIds(), true) ? $requested : (int) $user->cabang_id;
        }

        return $request->integer('cabang_id') ?: null;
    }

    /** User terbatas cabang hanya memilih salah satu cabang penugasannya (tanpa opsi "Semua cabang"). */
    private function seesAllBranches(): bool
    {
        $user = Auth::user();

        return ! ($user && ! in_array('all', (array) ($user->manage_type ?? []), true) && $user->cabang_id && ! \App\Support\Access::isSuper($user));
    }

    private function branches()
    {
        $user = Auth::user();
        $restricted = ! $this->seesAllBranches();

        return Cabang::query()->when($restricted, fn ($q) => $q->whereIn('id', $user->cabangIds()))->orderBy('nama')->get(['id', 'nama']);
    }

    public function summary(Request $request, BusinessSummaryReport $report): View
    {
        $request->validate(['bulan' => ['nullable', 'date_format:Y-m'], 'cabang_id' => ['nullable', 'integer']],
            ['bulan.date_format' => 'Format bulan harus TTTT-BB, misalnya 2026-11.']);
        $month = BusinessSummaryReport::monthOrCurrent($request->query('bulan'));
        $cabangId = $this->cabangFilter($request);
        $isCurrent = $month->isSameMonth(CarbonImmutable::today());
        $end = $isCurrent ? CarbonImmutable::today() : $month->endOfMonth();
        $prev = $month->subMonthNoOverflow();
        $lastYear = $month->subYearNoOverflow();

        return view('laporan.pusat.ringkasan-bisnis', [
            'month' => $month, 'isCurrent' => $isCurrent, 'cabangId' => $cabangId, 'branches' => $this->branches(), 'allBranches' => $this->seesAllBranches(),
            'now' => $report->pnl($month->startOfMonth(), $end, $cabangId),
            // Bulan berjalan dibanding periode yang sama panjang di bulan lalu (1 s/d tanggal hari ini) agar adil
            'prev' => $report->pnl($prev->startOfMonth(), $isCurrent ? $prev->startOfMonth()->addDays($end->day - 1)->min($prev->endOfMonth()) : $prev->endOfMonth(), $cabangId),
            'lastYear' => $report->pnl($lastYear->startOfMonth(), $isCurrent ? $lastYear->startOfMonth()->addDays($end->day - 1)->min($lastYear->endOfMonth()) : $lastYear->endOfMonth(), $cabangId),
            'prevLabel' => $isCurrent ? '1-' . $end->day . ' ' . BusinessSummaryReport::monthLabel($prev) : BusinessSummaryReport::monthLabel($prev),
            'lastYearLabel' => $isCurrent ? '1-' . $end->day . ' ' . BusinessSummaryReport::monthLabel($lastYear) : BusinessSummaryReport::monthLabel($lastYear),
            'position' => $isCurrent ? $report->position($end, $cabangId) : null,
            'trend' => $report->trend($month, $cabangId),
        ]);
    }

    public function profitability(Request $request, ProfitabilityReport $report): View
    {
        $data = $request->validate([
            'date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'cabang_id' => ['nullable', 'integer'], 'by' => ['nullable', 'in:produk,customer'], 'urut' => ['nullable', 'in:tertinggi,terendah'],
        ], ['date_to.after_or_equal' => 'Tanggal "sampai" harus sama atau setelah tanggal "dari".']);
        $filters = [
            'date_from' => $data['date_from'] ?? now()->startOfMonth()->toDateString(),
            'date_to' => $data['date_to'] ?? now()->toDateString(),
            'cabang_id' => $this->cabangFilter($request),
            'by' => $data['by'] ?? 'produk',
            'urut' => $data['urut'] ?? 'tertinggi',
        ];

        return view('laporan.pusat.laba-produk-customer', [
            'filters' => $filters,
            'branches' => $this->branches(), 'allBranches' => $this->seesAllBranches(),
            'totals' => $report->totals($filters),
            'pareto' => $report->pareto($filters, $filters['by']),
            'rows' => $report->grouped($filters, $filters['by'], $filters['urut'])->paginate(25)->withQueryString(),
        ]);
    }

    public function slowStock(Request $request, SlowStockReport $report): View
    {
        $data = $request->validate([
            'cabang_id' => ['nullable', 'integer'],
            'kelompok' => ['nullable', 'in:slow,top,' . implode(',', array_keys(SlowStockReport::BUCKETS))],
            'periode' => ['nullable', 'in:' . implode(',', array_keys(SlowStockReport::SALES_PERIODS))],
        ]);
        $cabangId = $this->cabangFilter($request);
        $bucket = $data['kelompok'] ?? 'slow';
        $days = (int) ($data['periode'] ?? 90);
        $top = $bucket === 'top' ? $report->topSales($cabangId, $days) : null;

        return view('laporan.pusat.stok-lambat', [
            'cabangId' => $cabangId, 'bucket' => $bucket, 'days' => $days, 'branches' => $this->branches(), 'allBranches' => $this->seesAllBranches(),
            'summary' => $report->summary($cabangId),
            'rows' => ($top ?? $report->rows($cabangId, $bucket))->paginate(25)->withQueryString(),
            'salesTotal' => $top ? (float) DB::query()->fromSub(clone $top, 't')->sum('sales') : 0.0,
        ]);
    }
}
