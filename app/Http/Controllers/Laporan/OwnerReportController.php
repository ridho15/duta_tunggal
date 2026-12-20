<?php

namespace App\Http\Controllers\Laporan;

use App\Http\Controllers\Controller;
use App\Models\Cabang;
use App\Services\Reports\Center\BusinessSummaryReport;
use App\Services\Reports\Center\ProfitabilityReport;
use App\Services\Reports\Center\OverrideReport;
use App\Services\Reports\Center\SlowStockReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use App\Exports\ArrayReportExport;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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

    private function overrideFilters(Request $request): array
    {
        $data = $request->validate([
            'dari' => ['nullable', 'date'], 'sampai' => ['nullable', 'date', 'after_or_equal:dari'],
            'user_id' => ['nullable', 'integer'], 'cabang_id' => ['nullable', 'integer'],
            'jenis' => ['nullable', 'in:' . implode(',', array_keys(OverrideReport::KINDS))],
        ], ['sampai.after_or_equal' => 'Tanggal "sampai" harus sama atau setelah tanggal "dari".']);

        return [
            'from' => $data['dari'] ?? now()->startOfMonth()->toDateString(),
            'to' => $data['sampai'] ?? now()->toDateString(),
            'user_id' => $data['user_id'] ?? null,
            'jenis' => $data['jenis'] ?? null,
            'cabang_id' => $this->cabangFilter($request),
        ];
    }

    public function overrides(Request $request, OverrideReport $report): View
    {
        $filters = $this->overrideFilters($request);

        return view('laporan.pusat.bypass', [
            'filters' => $filters, 'branches' => $this->branches(), 'allBranches' => $this->seesAllBranches(),
            'users' => \App\Models\User::query()->whereIn('id', DB::table('approval_overrides')->select('user_id'))->orderBy('name')->get(['id', 'name']),
            'rows' => $report->query($filters)->paginate(25)->withQueryString(),
        ]);
    }

    public function overridesExcel(Request $request, OverrideReport $report): BinaryFileResponse
    {
        $filters = $this->overrideFilters($request);
        $rows = $report->query($filters)->limit(50000)->get()->map(fn ($r) => [
            \Carbon\Carbon::parse($r->created_at)->format('d/m/Y H:i'), $r->user_name, OverrideReport::kindLabel($r->kind),
            OverrideReport::docLabel($r->document_type) . ' ' . ($r->document_number ?? '#' . $r->document_id),
            $r->customer_name ?? '', $r->amount !== null ? (float) $r->amount : '', $r->reason,
        ])->all();

        return self::excel(['Tanggal & jam', 'User', 'Jenis', 'Dokumen', 'Customer', 'Nilai', 'Alasan'], $rows,
            'Laporan Bypass ' . $filters['from'] . ' s.d. ' . $filters['to'], 'laporan-bypass-' . $filters['from'] . '-' . $filters['to'] . '.xlsx');
    }

    private function uninvoicedFilters(Request $request): array
    {
        $data = $request->validate([
            'dari' => ['nullable', 'date'], 'sampai' => ['nullable', 'date', 'after_or_equal:dari'], 'cabang_id' => ['nullable', 'integer'],
        ], ['sampai.after_or_equal' => 'Tanggal "sampai" harus sama atau setelah tanggal "dari".']);

        // Tanpa tanggal: semua SJ yang belum ditagih, berapa pun umurnya
        return ['from' => $data['dari'] ?? null, 'to' => $data['sampai'] ?? null, 'cabang_id' => $this->cabangFilter($request)];
    }

    public function uninvoiced(Request $request, \App\Services\Reports\Center\UninvoicedDeliveryReport $report): View
    {
        $filters = $this->uninvoicedFilters($request);

        return view('laporan.pusat.sj-belum-invoice', [
            'filters' => $filters, 'branches' => $this->branches(), 'allBranches' => $this->seesAllBranches(),
            'rows' => $report->query($filters)->paginate(25)->withQueryString(),
        ]);
    }

    public function uninvoicedExcel(Request $request, \App\Services\Reports\Center\UninvoicedDeliveryReport $report): BinaryFileResponse
    {
        $filters = $this->uninvoicedFilters($request);
        $rows = $report->query($filters)->limit(50000)->get()->map(function ($sj) {
            $d = \App\Services\Reports\Center\UninvoicedDeliveryReport::describe($sj);

            return [$sj->sj_number, $sj->issued_at?->format('d/m/Y'), $d['age'], $d['customers'], $d['sos'], $d['dos'], $sj->cabang?->nama];
        })->all();

        return self::excel(['No. Surat Jalan', 'Tanggal terbit', 'Umur (hari)', 'Customer', 'SO', 'DO (Gudang)', 'Cabang'], $rows,
            'Surat Jalan Belum Diinvoice per ' . now()->format('d/m/Y'), 'sj-belum-diinvoice-' . now()->format('Y-m-d') . '.xlsx');
    }

    // ---------------------------------------------------------------- Excel (ikut centang Export)

    private static function excel(array $headings, array $rows, string $title, string $file): BinaryFileResponse
    {
        return Excel::download(new ArrayReportExport($headings, $rows, $title), $file);
    }

    public function summaryExcel(Request $request, BusinessSummaryReport $report): BinaryFileResponse
    {
        $view = $this->summary($request, $report)->getData();
        $month = BusinessSummaryReport::monthLabel($view['month']);
        $lines = [['Penjualan (tanpa PPN)', 'sales'], ['Harga pokok penjualan', 'cogs'], ['Laba kotor', 'gross'],
            ['Beban operasional', 'opex'], ['Pendapatan / beban lain & pajak', 'other'], ['Laba bersih', 'net']];
        $rows = [];
        foreach ($lines as [$label, $key]) {
            $rows[] = [$label, (float) $view['now'][$key], (float) $view['prev'][$key], (float) $view['lastYear'][$key]];
        }
        $rows[] = ['Margin laba kotor (%)', $view['now']['gross_margin'], $view['prev']['gross_margin'], $view['lastYear']['gross_margin']];
        if ($view['position']) {
            $pos = $view['position'];
            $rows[] = [];
            $rows[] = ['Posisi hari ini'];
            foreach ([['Saldo kas & bank', 'cash'], ['Piutang', 'ar'], ['Piutang lewat jatuh tempo', 'ar_overdue'], ['Hutang', 'ap'],
                ['Hutang jatuh tempo 30 hari', 'ap_due30'], ['Nilai stok', 'stock']] as [$label, $key]) {
                $rows[] = [$label, (float) ($pos[$key] ?? 0)];
            }
        }
        $rows[] = [];
        $rows[] = ['Bulan', 'Penjualan', 'Laba kotor', 'Margin (%)'];
        foreach (array_reverse($view['trend']) as $t) {
            $rows[] = [$t['month']->locale('id')->translatedFormat('M Y'), (float) $t['sales'], (float) $t['gross'], $t['margin']];
        }

        return self::excel(['Pos', $month, $view['prevLabel'], $view['lastYearLabel']], $rows, 'Ringkasan Bisnis',
            'ringkasan-bisnis-' . $view['month']->format('Y-m') . '.xlsx');
    }

    public function profitabilityExcel(Request $request, ProfitabilityReport $report): BinaryFileResponse
    {
        $filters = $this->profitability($request, $report)->getData()['filters'];
        $byCustomer = $filters['by'] === 'customer';
        $totals = $report->totals($filters);
        $rows = [];
        foreach ($report->grouped($filters, $filters['by'], $filters['urut'])->get() as $r) {
            $rows[] = [
                (string) $r->code, (string) $r->name, (float) $r->gross,
                (float) $r->sales != 0 ? round((float) $r->gross / (float) $r->sales * 100, 1) : null,
                $totals['gross'] > 0 && (float) $r->gross >= 0 ? round((float) $r->gross / $totals['gross'] * 100, 1) : null,
                (float) $r->sales, (float) $r->hpp, (float) $r->qty, $r->estimated > 0 ? 'HPP perkiraan' : '',
            ];
        }

        return self::excel(
            [$byCustomer ? 'Kode customer' : 'SKU', $byCustomer ? 'Customer' : 'Produk', 'Laba kotor', 'Margin (%)', 'Porsi laba (%)', 'Penjualan', 'HPP', $byCustomer ? 'Faktur' : 'Qty', 'Catatan'],
            $rows, 'Laba per ' . ($byCustomer ? 'Customer' : 'Produk'),
            'laba-per-' . $filters['by'] . "-{$filters['date_from']}-{$filters['date_to']}.xlsx"
        );
    }

    public function slowStockExcel(Request $request, SlowStockReport $report): BinaryFileResponse
    {
        $view = $this->slowStock($request, $report)->getData();
        $cabangId = $view['cabangId'];
        $date = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y') : 'Belum pernah';
        if ($view['bucket'] === 'top') {
            $total = (float) $view['salesTotal'];
            $rows = [];
            foreach ($report->topSales($cabangId, $view['days'])->get() as $i => $r) {
                $rows[] = [$i + 1, (string) $r->sku, (string) $r->name, (float) $r->sales, $total > 0 ? round((float) $r->sales / $total * 100, 1) : null,
                    (float) $r->qty_sold, (float) $r->stock_qty, $date($r->last_sold)];
            }

            return self::excel(['#', 'SKU', 'Produk', 'Penjualan', 'Porsi (%)', 'Qty terjual', 'Stok sekarang', 'Terakhir terjual'],
                $rows, 'Penjualan terbesar', "penjualan-terbesar-{$view['days']}-hari.xlsx");
        }
        $rows = [];
        foreach ($report->rows($cabangId, $view['bucket'])->get() as $r) {
            $rows[] = [(string) $r->sku, (string) $r->name, (float) $r->value, $date($r->last_sold), $r->days, (float) $r->qty, (float) $r->cost_price];
        }

        return self::excel(['SKU', 'Produk', 'Nilai tertahan', 'Terakhir terjual', 'Hari tidak terjual', 'Qty', 'HPP rata-rata'],
            $rows, 'Modal Tertahan', 'modal-tertahan-' . now()->format('Y-m-d') . '.xlsx');
    }
}
