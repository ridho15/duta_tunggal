<?php

namespace App\Http\Controllers\Laporan;

use App\Http\Controllers\Controller;
use App\Models\Cabang;
use App\Exports\PageViewExport;
use App\Services\BalanceSheetService;
use App\Services\IncomeStatementService;
use App\Services\TrialBalanceService;
use App\Support\MenuAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class FinancialReportController extends Controller
{
    protected TrialBalanceService $trialBalanceService;
    protected IncomeStatementService $incomeStatementService;
    protected BalanceSheetService $balanceSheetService;

    public function __construct(
        TrialBalanceService $trialBalanceService,
        IncomeStatementService $incomeStatementService,
        BalanceSheetService $balanceSheetService
    ) {
        $this->trialBalanceService = $trialBalanceService;
        $this->incomeStatementService = $incomeStatementService;
        $this->balanceSheetService = $balanceSheetService;
    }

    /**
     * Resolves the active cabang considering the user's manage_type permissions.
     */
    protected function resolveCabangId(?string $requestedCabangId): ?int
    {
        $user = Auth::user();
        $canManageAll = in_array('all', (array) ($user?->manage_type ?? []), true);

        if (!$canManageAll && $user?->cabang_id) {
            // Cabang yang diminta dipakai bila termasuk cabang penugasan; selain itu cabang utama.
            return in_array((int) $requestedCabangId, $user->cabangIds(), true) ? (int) $requestedCabangId : (int) $user->cabang_id;
        }

        return $requestedCabangId ? (int) $requestedCabangId : null;
    }

    /** Daftar cabang di filter: semua untuk user 'all', cabang penugasan untuk user terbatas. */
    protected function visibleCabangs()
    {
        $user = Auth::user();
        $restricted = ! in_array('all', (array) ($user?->manage_type ?? []), true) && $user?->cabang_id;

        return Cabang::where('status', 1)->when($restricted, fn ($q) => $q->whereIn('id', $user->cabangIds()))->orderBy('nama')->get();
    }

    /**
     * Pastikan hanya peran Keuangan / Manajemen (atau yang berizin laporan) yang dapat mengakses Laporan Keuangan.
     */
    protected function authorizeReportAccess(): void
    {
        MenuAccess::authorizeRolesOrPermissions(
            MenuAccess::FINANCE_READ_ROLES,
            ['view any financial report', 'view financial report', 'view any journal entry'],
            'Anda tidak memiliki hak akses untuk melihat Laporan Keuangan.'
        );
    }

    /**
     * Hub Utama Laporan Keuangan (Redirects atau menampilkan tab aktif).
     */
    public function index(Request $request): View
    {
        $this->authorizeReportAccess();
        $tab = $request->query('tab', 'neraca-saldo');

        if ($tab === 'laba-rugi') {
            return $this->incomeStatement($request);
        } elseif ($tab === 'neraca') {
            return $this->balanceSheet($request);
        } elseif ($tab === 'arus-kas') {
            return $this->cashFlow($request);
        }

        return $this->trialBalance($request);
    }

    /**
     * Laporan Neraca Saldo (Trial Balance).
     */
    public function trialBalance(Request $request): View
    {
        $this->authorizeReportAccess();
        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->endOfMonth()->toDateString());
        $cabangId = $this->resolveCabangId($request->query('cabang_id'));
        $showZero = filter_var($request->query('show_zero_balance', false), FILTER_VALIDATE_BOOLEAN);

        $reportData = $this->trialBalanceService->generate([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'cabang_id' => $cabangId,
            'show_zero_balance' => $showZero,
        ]);

        $cabangs = $this->visibleCabangs();
        $selectedCabang = $cabangId ? Cabang::find($cabangId) : null;

        return view('laporan.financial.trial-balance', compact(
            'reportData',
            'startDate',
            'endDate',
            'cabangId',
            'showZero',
            'cabangs',
            'selectedCabang'
        ));
    }


    /**
     * Laporan Laba Rugi (Income Statement).
     */
    public function incomeStatement(Request $request): View
    {
        $this->authorizeReportAccess();
        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->endOfMonth()->toDateString());
        $cabangId = $this->resolveCabangId($request->query('cabang_id'));

        $reportData = $this->incomeStatementService->generate([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'cabang_id' => $cabangId,
        ]);

        $cabangs = $this->visibleCabangs();
        $selectedCabang = $cabangId ? Cabang::find($cabangId) : null;

        return view('laporan.financial.income-statement', compact(
            'reportData',
            'startDate',
            'endDate',
            'cabangId',
            'cabangs',
            'selectedCabang'
        ));
    }


    /**
     * Laporan Neraca (Balance Sheet).
     */
    public function balanceSheet(Request $request): View
    {
        $this->authorizeReportAccess();
        $asOfDate = $request->query('as_of_date', now()->toDateString());
        $cabangId = $this->resolveCabangId($request->query('cabang_id'));
        $showZero = filter_var($request->query('show_zero_balance', false), FILTER_VALIDATE_BOOLEAN);

        $reportData = $this->balanceSheetService->generate([
            'as_of_date' => $asOfDate,
            'cabang_id' => $cabangId,
            'display_level' => 'all',
            'show_zero_balance' => $showZero,
        ]);

        $cabangs = $this->visibleCabangs();
        $selectedCabang = $cabangId ? Cabang::find($cabangId) : null;

        return view('laporan.financial.balance-sheet', compact(
            'reportData',
            'asOfDate',
            'cabangId',
            'showZero',
            'cabangs',
            'selectedCabang'
        ));
    }


    /** Data Neraca Saldo untuk cetak PDF & Excel. */
    private function trialBalancePayload(Request $request): array
    {
        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->endOfMonth()->toDateString());
        $cabangId = $this->resolveCabangId($request->query('cabang_id'));
        $reportData = $this->trialBalanceService->generate([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'cabang_id' => $cabangId,
            'show_zero_balance' => filter_var($request->query('show_zero_balance', false), FILTER_VALIDATE_BOOLEAN),
        ]);
        $selectedCabang = $cabangId ? Cabang::find($cabangId) : null;

        return compact('reportData', 'startDate', 'endDate', 'selectedCabang');
    }

    /** Data Laba Rugi untuk cetak PDF & Excel. */
    private function incomeStatementPayload(Request $request): array
    {
        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->endOfMonth()->toDateString());
        $cabangId = $this->resolveCabangId($request->query('cabang_id'));
        $reportData = $this->incomeStatementService->generate([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'cabang_id' => $cabangId,
        ]);
        $selectedCabang = $cabangId ? Cabang::find($cabangId) : null;

        return compact('reportData', 'startDate', 'endDate', 'selectedCabang');
    }

    /** Data Neraca untuk cetak PDF & Excel. */
    private function balanceSheetPayload(Request $request): array
    {
        $asOfDate = $request->query('as_of_date', now()->toDateString());
        $cabangId = $this->resolveCabangId($request->query('cabang_id'));
        $reportData = $this->balanceSheetService->generate([
            'as_of_date' => $asOfDate,
            'cabang_id' => $cabangId,
            'display_level' => 'all',
            'show_zero_balance' => filter_var($request->query('show_zero_balance', false), FILTER_VALIDATE_BOOLEAN),
        ]);
        $selectedCabang = $cabangId ? Cabang::find($cabangId) : null;

        return compact('reportData', 'asOfDate', 'selectedCabang');
    }

    /** Cetak PDF Neraca Saldo (A4 Landscape). */
    public function trialBalancePdf(Request $request): Response
    {
        $this->authorizeReportAccess();
        $data = $this->trialBalancePayload($request);

        return Pdf::loadView('pdf.financial.trial-balance', $data)->setPaper('a4', 'landscape')
            ->stream("Neraca_Saldo_{$data['startDate']}_{$data['endDate']}.pdf");
    }

    public function trialBalanceExcel(Request $request): BinaryFileResponse
    {
        $this->authorizeReportAccess();
        $data = $this->trialBalancePayload($request);

        return Excel::download(new PageViewExport('pdf.financial.trial-balance', $data, 'Neraca Saldo'),
            "Neraca_Saldo_{$data['startDate']}_{$data['endDate']}.xlsx");
    }

    /** Cetak PDF Laba Rugi (A4 Portrait). */
    public function incomeStatementPdf(Request $request): Response
    {
        $this->authorizeReportAccess();
        $data = $this->incomeStatementPayload($request);

        return Pdf::loadView('pdf.financial.income-statement', $data)->setPaper('a4', 'portrait')
            ->stream("Laba_Rugi_{$data['startDate']}_{$data['endDate']}.pdf");
    }

    public function incomeStatementExcel(Request $request): BinaryFileResponse
    {
        $this->authorizeReportAccess();
        $data = $this->incomeStatementPayload($request);

        return Excel::download(new PageViewExport('pdf.financial.income-statement', $data, 'Laba Rugi'),
            "Laba_Rugi_{$data['startDate']}_{$data['endDate']}.xlsx");
    }

    /** Cetak PDF Neraca (A4 Portrait). */
    public function balanceSheetPdf(Request $request): Response
    {
        $this->authorizeReportAccess();
        $data = $this->balanceSheetPayload($request);

        return Pdf::loadView('pdf.financial.balance-sheet', $data)->setPaper('a4', 'portrait')
            ->stream("Neraca_{$data['asOfDate']}.pdf");
    }

    public function balanceSheetExcel(Request $request): BinaryFileResponse
    {
        $this->authorizeReportAccess();
        $data = $this->balanceSheetPayload($request);

        return Excel::download(new PageViewExport('pdf.financial.balance-sheet', $data, 'Neraca'),
            "Neraca_{$data['asOfDate']}.xlsx");
    }

    /**
     * Laporan Arus Kas (metode langsung / tidak langsung) dari buku besar kas & bank.
     */
    /** Data Arus Kas untuk layar & Excel. */
    private function cashFlowPayload(Request $request): array
    {
        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->endOfMonth()->toDateString());
        if ($endDate < $startDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }
        $method = $request->query('method') === 'indirect' ? 'indirect' : 'direct';
        $cabangId = $this->resolveCabangId($request->query('cabang_id'));

        $data = new \App\Services\Reports\CashFlowReportData();
        $data->startDate = $startDate;
        $data->endDate = $endDate;
        $data->method = $method;
        $data->branchIds = $cabangId ? [$cabangId] : [];
        $reportData = $data->getReportData();
        $selectedCabang = $cabangId ? Cabang::find($cabangId) : null;

        return compact('reportData', 'startDate', 'endDate', 'method', 'cabangId', 'selectedCabang');
    }

    public function cashFlow(Request $request): View
    {
        $this->authorizeReportAccess();
        $cabangs = $this->visibleCabangs();
        $payload = $this->cashFlowPayload($request);
        if (! empty($payload['reportData']['error'])) {
            session()->now('error', $payload['reportData']['error']);
        }

        return view('laporan.financial.cash-flow', $payload + compact('cabangs'));
    }

    public function cashFlowExcel(Request $request): BinaryFileResponse|\Illuminate\Http\RedirectResponse
    {
        $this->authorizeReportAccess();
        $p = $this->cashFlowPayload($request);
        $r = $p['reportData'];
        if (! empty($r['error'])) {
            return redirect()->route('laporan.financial.cash-flow', $request->query())->with('error', $r['error']);
        }
        $fmt = fn (string $d) => Carbon::parse($d)->format('d/m/Y');
        $rows = [
            ['Arus Kas (' . ($p['method'] === 'indirect' ? 'metode tidak langsung' : 'metode langsung') . ') ' . $fmt($p['startDate']) . ' s/d ' . $fmt($p['endDate'])
                . ($p['selectedCabang'] ? ' - ' . $p['selectedCabang']->nama : ' - Semua cabang'), ''],
            [],
            ['Saldo kas & bank awal', (float) ($r['opening_balance'] ?? 0)],
            [],
        ];
        foreach ($r['sections'] ?? [] as $section) {
            $rows[] = [$section['label'], ''];
            foreach ($section['items'] as $item) {
                $rows[] = ['  ' . $item['label'], (float) $item['amount']];
                $bd = $item['metadata']['breakdown'] ?? [];
                foreach (['inflow' => 'Masuk', 'outflow' => 'Keluar'] as $dir => $label) {
                    foreach ($bd[$dir] ?? [] as $b) {
                        $rows[] = ['      ' . $label . ' - ' . $b['coa_code'] . ' ' . $b['coa_name'], (float) $b['amount']];
                    }
                }
            }
            $rows[] = ['Kas bersih ' . mb_strtolower($section['label']), (float) $section['total']];
            $rows[] = [];
        }
        $rows[] = ['Kenaikan (penurunan) bersih kas & bank', (float) ($r['net_change'] ?? 0)];
        $rows[] = ['Saldo kas & bank akhir', (float) ($r['closing_balance'] ?? 0)];

        return Excel::download(new \App\Exports\ArrayReportExport(['Keterangan', 'Jumlah (Rp)'], $rows, 'Arus Kas'),
            "Arus_Kas_{$p['startDate']}_{$p['endDate']}.xlsx");
    }
}
