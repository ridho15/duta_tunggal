<?php

namespace App\Http\Controllers\Penjualan;

use App\Exceptions\ClosedPeriodException;
use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\CustomerReceipt;
use App\Services\GiroReceiptService;
use App\Support\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Daftar giro / cek mundur dari customer: cairkan atau tolak (Ko Handy 14 Des 2026). */
class GiroReceiptController extends Controller
{
    public function __construct(private readonly GiroReceiptService $service) {}

    /** Excel giro dengan filter status dan pencarian yang sama seperti daftar. */
    public function excel(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $status = $request->query('status', CustomerReceipt::GIRO_PENDING);
        $search = trim((string) $request->query('q', ''));
        $labels = [CustomerReceipt::GIRO_PENDING => 'Belum cair', 'cleared' => 'Cair', 'bounced' => 'Ditolak'];

        $giros = CustomerReceipt::query()
            ->with(['customer:id,name,code', 'giroBankCoa:id,code,name'])
            ->whereNotNull('giro_status')
            ->when($status !== 'all', fn ($q) => $q->where('giro_status', $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('payment_reference', 'like', "%{$search}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%"))))
            ->orderBy('giro_due_date')
            ->get();

        $rows = [];
        foreach ($giros as $i => $g) {
            $rows[] = [
                $i + 1, (string) $g->payment_reference, $g->customer?->name ?? '-', (string) $g->bank_name,
                $g->payment_date ? \Illuminate\Support\Carbon::parse($g->payment_date)->format('d/m/Y') : '',
                $g->giro_due_date ? \Illuminate\Support\Carbon::parse($g->giro_due_date)->format('d/m/Y') : '',
                (float) $g->total_payment_idr,
                $labels[$g->giro_status] ?? (string) $g->giro_status,
                $g->giro_settled_date ? \Illuminate\Support\Carbon::parse($g->giro_settled_date)->format('d/m/Y') : '',
                $g->giroBankCoa ? $g->giroBankCoa->code . ' ' . $g->giroBankCoa->name : '',
                (float) ($g->giro_bounce_fee ?? 0),
            ];
        }
        $rows[] = ['', 'TOTAL', '', '', '', '', (float) $giros->sum('total_payment_idr'), '', '', '', (float) $giros->sum('giro_bounce_fee')];
        $headings = ['No', 'No. Giro', 'Customer', 'Bank Penerbit', 'Tgl Terima', 'Jatuh Tempo', 'Nominal', 'Status', 'Tgl Cair/Tolak', 'Bank Setoran', 'Biaya Tolak'];

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\ArrayReportExport($headings, $rows, 'Giro Masuk'),
            'giro-masuk-' . now()->format('Y-m-d-Hi') . '.xlsx'
        );
    }

    public function index(Request $request): View
    {
        $status = $request->query('status', CustomerReceipt::GIRO_PENDING);
        $search = trim((string) $request->query('q', ''));

        $giros = CustomerReceipt::query()
            ->with(['customer:id,name,code', 'giroBankCoa:id,code,name'])
            ->whereNotNull('giro_status')
            ->when($status !== 'all', fn ($q) => $q->where('giro_status', $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('payment_reference', 'like', "%{$search}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%"))))
            ->orderByRaw("giro_status = 'pending' desc")
            ->orderBy('giro_due_date')
            ->paginate(25)
            ->withQueryString();

        $pending = CustomerReceipt::query()->where('giro_status', CustomerReceipt::GIRO_PENDING)
            ->whereNotIn('status', ['Cancelled', 'cancelled']);

        return view('penjualan.giro.index', [
            'giros' => $giros,
            'status' => $status,
            'search' => $search,
            'pendingTotal' => (float) (clone $pending)->sum('total_payment_idr'),
            'pendingCount' => (clone $pending)->count(),
            'dueSoonCount' => (clone $pending)->whereDate('giro_due_date', '<=', today()->addDays(3))->count(),
            'banks' => ChartOfAccount::query()->where('code', 'like', '1112%')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
            'canAct' => Access::allowsRoute('penjualan.receipts.create'),
        ]);
    }

    public function clear(Request $request, CustomerReceipt $customerReceipt): RedirectResponse
    {
        $this->authorizeAct();
        $data = $request->validateWithBag('giro', [
            'bank_coa_id' => ['required', 'integer'],
            'settle_date' => ['required', 'date', 'before_or_equal:today'],
        ], ['bank_coa_id.required' => 'Pilih bank tempat giro dicairkan.', 'settle_date.before_or_equal' => 'Tanggal cair tidak boleh di masa depan.']);

        return $this->run(fn () => $this->service->clear($customerReceipt, (int) $data['bank_coa_id'], $data['settle_date'], Auth::user()),
            "Giro {$customerReceipt->payment_reference} dicairkan: Bank bertambah, Piutang Giro berkurang.");
    }

    public function bounce(Request $request, CustomerReceipt $customerReceipt): RedirectResponse
    {
        $this->authorizeAct();
        $data = $request->validateWithBag('giro', [
            'reason' => ['required', 'string', 'min:5', 'max:300'],
            'fee' => ['nullable', 'numeric', 'min:0'],
            'bank_coa_id' => ['nullable', 'integer'],
            'settle_date' => ['required', 'date', 'before_or_equal:today'],
        ], ['reason.required' => 'Isi alasan penolakan, mis. "Saldo tidak cukup".']);

        return $this->run(fn () => $this->service->bounce($customerReceipt, $data['reason'], (float) ($data['fee'] ?? 0),
            isset($data['bank_coa_id']) ? (int) $data['bank_coa_id'] : null, $data['settle_date'], Auth::user()),
            "Giro {$customerReceipt->payment_reference} ditolak: tagihan customer dibuka lagi" . ((float) ($data['fee'] ?? 0) > 0 ? ', biaya tolak dicatat sebagai beban.' : '.'));
    }

    private function run(callable $fn, string $ok): RedirectResponse
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors(), 'giro')->withInput();
        } catch (ClosedPeriodException $e) {
            return back()->withErrors(['settle_date' => $e->getMessage()], 'giro')->withInput();
        }

        return back()->with('success', $ok);
    }

    private function authorizeAct(): void
    {
        abort_unless(Access::allowsRoute('penjualan.receipts.create'), 403, 'Hanya kasir / finance yang boleh mencairkan atau menolak giro.');
    }
}
