<?php

namespace App\Http\Controllers\Pembelian;

use App\Exceptions\ClosedPeriodException;
use App\Exports\ArrayReportExport;
use App\Http\Controllers\Controller;
use App\Models\NonGoodsBill;
use App\Models\Supplier;
use App\Models\TaxSetting;
use App\Services\ExpenseRequestService;
use App\Services\NonGoodsBillService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/** Tagihan Non-Barang: pembelian non-barang secara tempo + saldo awal hutang non-barang per vendor. */
class NonGoodsBillController extends Controller
{
    public const TABS = ['unpaid' => 'Belum lunas', 'paid' => 'Lunas', 'opening' => 'Saldo awal', 'cancelled' => 'Dibatalkan'];

    public function __construct(private NonGoodsBillService $service) {}

    public function index(Request $request): View
    {
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? $request->query('tab') : null;
        $search = trim((string) $request->query('q', ''));
        $base = $this->baseQuery($search);
        $counts = ['semua' => (clone $base)->count()];
        foreach (array_keys(self::TABS) as $t) {
            $counts[$t] = $this->byTab(clone $base, $t)->count();
        }
        $list = $this->byTab(clone $base, $tab)->with(['supplier:id,code,perusahaan', 'invoice.accountPayable'])
            ->orderByDesc('id')->paginate(20)->withQueryString();
        $openRemaining = (float) \App\Models\AccountPayable::withoutGlobalScopes()
            ->whereIn('invoice_id', $this->byTab(clone $base, 'unpaid')->whereNotNull('invoice_id')->select('invoice_id'))
            ->sum('remaining');

        return view('pembelian.non-goods-bills.index', compact('list', 'counts', 'tab', 'search', 'openRemaining'));
    }

    public function create(Request $request): View
    {
        $supplier = old('supplier_id') ? Supplier::withoutGlobalScopes()->find(old('supplier_id')) : null;
        $kind = old('kind', $request->query('jenis') === NonGoodsBill::KIND_OPENING ? NonGoodsBill::KIND_OPENING : NonGoodsBill::KIND_BILL);

        return view('pembelian.non-goods-bills.create', [
            'kind' => $kind,
            'accounts' => ExpenseRequestService::expenseAccountQuery()->get(['id', 'code', 'name', 'type']),
            'supplierOptions' => $supplier ? [['id' => (string) $supplier->id, 'label' => $supplier->perusahaan, 'subtext' => $supplier->code]] : [],
            'ppnRate' => (float) (TaxSetting::activeRate('PPN') ?: 12),
            'apCode' => config('coa.non_goods_payable', '2160.02'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $opening = $request->input('kind') === NonGoodsBill::KIND_OPENING;
        $data = $request->validate([
            'kind' => ['required', 'in:bill,opening'],
            'supplier_id' => ['required', 'integer'],
            'bill_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:bill_date'],
            'supplier_ref' => [$opening ? 'nullable' : 'required', 'string', 'max:100'],
            'tax_invoice_number' => ['nullable', 'string', 'max:50'],
            'ppn_amount' => ['nullable', 'numeric', 'min:0'],
            'amount' => [$opening ? 'required' : 'nullable', 'numeric', 'min:0'],
            'lines' => [$opening ? 'nullable' : 'required', 'array'],
            'lines.*.coa_id' => ['nullable', 'integer'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'supplier_id.required' => 'Pilih vendor.',
            'supplier_ref.required' => 'Isi nomor tagihan dari vendor.',
            'amount.required' => 'Isi sisa hutang saldo awal.',
            'lines.required' => 'Isi minimal satu baris biaya.',
            'due_date.after_or_equal' => 'Jatuh tempo tidak boleh sebelum tanggal tagihan.',
        ]);
        try {
            $bill = $this->service->create($data, Auth::user());
        } catch (ValidationException $e) {
            throw $e;
        } catch (ClosedPeriodException $e) {
            return back()->withInput()->with('error', 'Tagihan gagal diposting: ' . $e->getMessage() . ' Solusi: pakai tanggal di periode yang masih terbuka, atau minta Finance membuka periode.');
        } catch (Throwable $e) {
            Log::error('Tagihan non-barang gagal', ['error' => $e->getMessage()]);

            return back()->withInput()->with('error', 'Tagihan gagal diposting: ' . $e->getMessage() . '. Solusi: periksa isian lalu coba lagi; bila berulang hubungi tim IT.');
        }

        $msg = $bill->isOpening()
            ? "{$bill->number} tercatat: saldo awal hutang ke {$bill->supplier?->perusahaan} bisa dibayar di Pembayaran Hutang (tanpa jurnal, sudah termasuk saldo awal akun hutang)."
            : "{$bill->number} diposting: hutang ke {$bill->supplier?->perusahaan} tercatat dan bisa dibayar di Pembayaran Hutang.";

        return redirect()->route('pembelian.non-goods-bills.show', $bill)->with('success', $msg);
    }

    public function show(NonGoodsBill $bill): View
    {
        $bill->load(['supplier', 'invoice.accountPayable', 'items.coa', 'apCoa', 'creator',
            'journalEntries' => fn ($q) => $q->withoutGlobalScopes()->with('coa')->orderBy('id')]);

        return view('pembelian.non-goods-bills.show', ['bill' => $bill]);
    }

    public function cancel(Request $request, NonGoodsBill $bill): RedirectResponse
    {
        try {
            $this->service->cancel($bill, Auth::user(), (string) $request->input('cancel_reason', ''));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->with('error', collect($e->errors())->flatten()->first());
        } catch (ClosedPeriodException $e) {
            return back()->with('error', 'Tagihan gagal dibatalkan: ' . $e->getMessage() . ' Solusi: minta Finance membuka periode berjalan.');
        } catch (Throwable $e) {
            Log::error('Batal tagihan non-barang gagal', ['id' => $bill->id, 'error' => $e->getMessage()]);

            return back()->with('error', 'Tagihan gagal dibatalkan: ' . $e->getMessage() . '. Solusi: coba lagi; bila berulang hubungi tim IT.');
        }

        return redirect()->route('pembelian.non-goods-bills.show', $bill)->with('success', "{$bill->number} dibatalkan: jurnal dibalik dan hutang ditutup.");
    }

    public function importTemplate(): BinaryFileResponse
    {
        return Excel::download(new ArrayReportExport(NonGoodsBillService::IMPORT_COLUMNS, [
            NonGoodsBillService::IMPORT_EXAMPLE,
            ['Saldo Awal', 'SUP-002', 'NOTA-0098', '2026-11-30', '2026-12-31', '', 'Sisa hutang servis per 30 Nov', 2750000, 0],
        ], 'Template'), 'Template_Tagihan_Non_Barang.xlsx');
    }

    public function importStore(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240']], [
            'file.required' => 'Pilih file Excel.',
            'file.mimes' => 'File harus .xlsx, .xls, atau .csv.',
        ]);
        $result = $this->service->import($request->file('file')->getRealPath(), Auth::user());
        if ($result['errors'] !== []) {
            return back()->with('error', 'Import dibatalkan, tidak ada yang disimpan. Perbaiki baris berikut lalu unggah ulang.')
                ->with('import_errors', array_slice($result['errors'], 0, 50));
        }

        return redirect()->route('pembelian.non-goods-bills.index')
            ->with('success', count($result['created']) . ' tagihan/saldo awal tercatat: ' . implode(', ', array_slice($result['created'], 0, 10)) . (count($result['created']) > 10 ? ', ...' : '') . '.');
    }

    public function supplierSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $results = Supplier::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('perusahaan', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")))
            ->orderBy('perusahaan')->limit(25)->get(['id', 'code', 'perusahaan'])
            ->map(fn (Supplier $s) => ['id' => (string) $s->id, 'label' => (string) $s->perusahaan, 'subtext' => (string) $s->code])->values();

        return response()->json(['success' => true, 'results' => $results]);
    }

    private function baseQuery(string $search): Builder
    {
        $user = Auth::user();

        return NonGoodsBill::query()
            ->when(! in_array('all', (array) ($user?->manage_type ?? []), true) && $user?->cabang_id, fn ($q) => $q->whereIn('cabang_id', $user->cabangIds()))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$search}%")->orWhere('supplier_ref', 'like', "%{$search}%")
                ->orWhereHas('supplier', fn ($s) => $s->withoutGlobalScopes()->where(fn ($x) => $x->where('perusahaan', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")))));
    }

    private function byTab(Builder $q, ?string $tab): Builder
    {
        $paid = fn ($ap) => $ap->withoutGlobalScopes()->where('remaining', '<=', 0.01);

        return match ($tab) {
            'cancelled' => $q->where('status', NonGoodsBill::STATUS_CANCELLED),
            'opening' => $q->where('status', NonGoodsBill::STATUS_POSTED)->where('kind', NonGoodsBill::KIND_OPENING),
            'paid' => $q->where('status', NonGoodsBill::STATUS_POSTED)->whereHas('invoice.accountPayable', $paid),
            'unpaid' => $q->where('status', NonGoodsBill::STATUS_POSTED)->whereDoesntHave('invoice.accountPayable', $paid),
            default => $q,
        };
    }
}
