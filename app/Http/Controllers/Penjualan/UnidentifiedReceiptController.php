<?php

namespace App\Http\Controllers\Penjualan;

use App\Exceptions\ClosedPeriodException;
use App\Http\Controllers\Controller;
use App\Models\UnidentifiedReceipt;
use App\Services\UnidentifiedReceiptService;
use App\Support\Access;
use App\Support\CustomerReceiptAccounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Dana masuk tanpa nama customer: dicatat dulu, dialihkan ke titip dana customer oleh kasir (Ko Handy 14 Des 2026). */
class UnidentifiedReceiptController extends Controller
{
    public function __construct(private readonly UnidentifiedReceiptService $service) {}

    public function index(Request $request): View
    {
        $status = in_array($request->query('status'), ['open', 'assigned', 'all'], true) ? $request->query('status') : 'open';
        $search = trim((string) $request->query('q', ''));

        $rows = $this->listQuery($status, $search)
            ->orderByRaw("status = 'open' desc")
            ->orderByDesc('receipt_date')->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        $open = UnidentifiedReceipt::query()->where('status', UnidentifiedReceipt::STATUS_OPEN);

        return view('penjualan.dana-tanpa-nama.index', [
            'rows' => $rows,
            'status' => $status,
            'search' => $search,
            'openTotal' => (float) (clone $open)->sum('amount'),
            'openCount' => (clone $open)->count(),
            'oldestOpen' => (clone $open)->min('receipt_date'),
            'accountsByMethod' => ['Transfer' => CustomerReceiptAccounts::options('Transfer'), 'Cash' => CustomerReceiptAccounts::options('Cash')],
            'canAct' => Access::allowsRoute('penjualan.receipts.create'),
        ]);
    }

    private function listQuery(string $status, string $search)
    {
        return UnidentifiedReceipt::query()
            ->with(['coa:id,code,name', 'customer:id,name,code', 'deposit:id,deposit_number'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$search}%")
                ->orWhere('reference', 'like', "%{$search}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%"))));
    }

    /** Excel Dana Belum Teridentifikasi, mengikuti tab (belum/sudah dialihkan/semua) dan pencarian. */
    public function excel(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $status = in_array($request->query('status'), ['open', 'assigned', 'all'], true) ? $request->query('status') : 'open';
        $items = $this->listQuery($status, trim((string) $request->query('q', '')))
            ->orderBy('receipt_date')->orderBy('id')->get();

        $rows = [];
        foreach ($items as $i => $r) {
            $rows[] = [
                $i + 1, (string) $r->number,
                $r->receipt_date?->format('d/m/Y') ?? '',
                (string) $r->payment_method, (string) $r->reference,
                $r->coa ? $r->coa->code.' '.$r->coa->name : '',
                (float) $r->amount,
                $r->status === UnidentifiedReceipt::STATUS_OPEN ? 'Belum dialihkan' : 'Sudah dialihkan',
                $r->customer?->name ?? '',
                $r->deposit?->deposit_number ?? '',
                $r->assigned_date?->format('d/m/Y') ?? '',
                (string) ($r->notes ?? ''),
            ];
        }
        $rows[] = ['', 'TOTAL', '', '', '', '', (float) $items->sum('amount'), '', '', '', '', ''];
        $headings = ['No', 'No. Dana', 'Tanggal Terima', 'Metode', 'Berita Transfer / Referensi', 'Akun Kas/Bank', 'Nominal', 'Status', 'Dialihkan ke Customer', 'No. Titip Dana', 'Tanggal Dialihkan', 'Catatan'];

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\ArrayReportExport($headings, $rows, 'Dana Belum Teridentifikasi'),
            'dana-belum-teridentifikasi-'.now()->format('Y-m-d-Hi').'.xlsx'
        );
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAct();
        $data = $request->validateWithBag('dana', [
            'receipt_date' => ['required', 'date', 'before_or_equal:today'],
            'payment_method' => ['required', 'in:Transfer,Cash'],
            'coa_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'min:1'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'coa_id.required' => 'Pilih akun Kas/Bank penerima.',
            'amount.min' => 'Nominal dana harus lebih dari 0.',
            'receipt_date.before_or_equal' => 'Tanggal dana masuk tidak boleh di masa depan.',
        ]);

        return $this->run(function () use ($data) {
            $r = $this->service->record($data, Auth::user());

            return "Dana {$r->number} sebesar " . 'Rp ' . number_format((float) $r->amount, 0, ',', '.') . ' tercatat (Debit Kas/Bank, Kredit Titipan Belum Teridentifikasi). Alihkan ke customer setelah namanya diketahui.';
        });
    }

    public function assign(Request $request, UnidentifiedReceipt $unidentifiedReceipt): RedirectResponse
    {
        $this->authorizeAct();
        $data = $request->validateWithBag('dana', [
            'customer_id' => ['required', 'integer'],
            'assigned_date' => ['required', 'date', 'before_or_equal:today'],
        ], ['customer_id.required' => 'Pilih customer pemilik dana.']);

        return $this->run(function () use ($data, $unidentifiedReceipt) {
            $deposit = $this->service->assign($unidentifiedReceipt, (int) $data['customer_id'], $data['assigned_date'], Auth::user());
            $deposit->loadMissing('fromModel');

            return "Dana {$unidentifiedReceipt->number} dialihkan ke {$deposit->fromModel?->name} sebagai titip dana {$deposit->deposit_number}. Saldonya bisa dipakai melunasi invoice.";
        });
    }

    private function run(callable $fn): RedirectResponse
    {
        try {
            $message = $fn();
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors(), 'dana')->withInput();
        } catch (ClosedPeriodException $e) {
            return back()->withErrors(['receipt_date' => $e->getMessage()], 'dana')->withInput();
        }

        return back()->with('success', $message);
    }

    private function authorizeAct(): void
    {
        abort_unless(Access::allowsRoute('penjualan.receipts.create'), 403, 'Hanya kasir / finance yang boleh mencatat atau mengalihkan dana masuk.');
    }
}
