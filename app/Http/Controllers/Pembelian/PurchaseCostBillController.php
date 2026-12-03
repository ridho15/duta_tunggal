<?php

namespace App\Http\Controllers\Pembelian;

use App\Exceptions\ClosedPeriodException;
use App\Http\Controllers\Controller;
use App\Models\PurchaseCost;
use App\Models\PurchaseCostBill;
use App\Models\Supplier;
use App\Models\TaxSetting;
use App\Services\PurchaseCostService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/** Landed cost v2 Step 3: Tagihan Biaya Vendor dari REF yang belum ditagih. Akses: pembelian.cost-bills.* */
class PurchaseCostBillController extends Controller
{
    public const TABS = ['unpaid' => 'Belum lunas', 'paid' => 'Lunas', 'cancelled' => 'Dibatalkan'];

    public function __construct(private PurchaseCostService $service) {}

    public function index(Request $request): View
    {
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? $request->query('tab') : null;
        $search = trim((string) $request->query('q', ''));
        $user = Auth::user();
        $base = PurchaseCostBill::query()
            ->when(! in_array('all', (array) ($user?->manage_type ?? []), true) && $user?->cabang_id, fn ($q) => $q->whereIn('cabang_id', $user->cabangIds()))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$search}%")->orWhere('supplier_ref', 'like', "%{$search}%")
                ->orWhereHas('supplier', fn ($s) => $s->withoutGlobalScopes()->where('perusahaan', 'like', "%{$search}%"))
                ->orWhereHas('costs', fn ($c) => $c->where('number', 'like', "%{$search}%"))));
        $byTab = function ($q, ?string $t) {
            $paid = fn ($ap) => $ap->withoutGlobalScopes()->where('remaining', '<=', 0.01);

            return match ($t) {
                'cancelled' => $q->where('status', PurchaseCostBill::STATUS_CANCELLED),
                'paid' => $q->where('status', PurchaseCostBill::STATUS_POSTED)->whereHas('invoice.accountPayable', $paid),
                'unpaid' => $q->where('status', PurchaseCostBill::STATUS_POSTED)->whereDoesntHave('invoice.accountPayable', $paid),
                default => $q,
            };
        };
        $counts = ['semua' => (clone $base)->count()];
        foreach (array_keys(self::TABS) as $t) {
            $counts[$t] = $byTab(clone $base, $t)->count();
        }
        $list = $byTab(clone $base, $tab)->with(['supplier:id,code,perusahaan', 'invoice.accountPayable', 'costs:id,number,purchase_cost_bill_id'])
            ->orderByDesc('id')->paginate(20)->withQueryString();
        $unbilledCount = PurchaseCost::query()->unbilled()->count();

        return view('pembelian.cost-bills.index', compact('list', 'counts', 'tab', 'search', 'unbilledCount'));
    }

    public function create(Request $request): View
    {
        $ids = collect(old('ref_ids', (array) $request->query('ref_ids', [])))->map(fn ($v) => (int) $v)->filter()->values();
        $selected = PurchaseCost::query()->unbilled()->whereIn('id', $ids)->with('invoice:id,invoice_number')->orderBy('id')->get()
            ->map(fn (PurchaseCost $c) => $this->refRow($c))->values();
        $supplier = old('supplier_id') ? Supplier::withoutGlobalScopes()->find(old('supplier_id')) : null;

        return view('pembelian.cost-bills.create', [
            'selected' => $selected,
            'supplierOptions' => $supplier ? [['id' => (string) $supplier->id, 'label' => $supplier->perusahaan, 'subtext' => $supplier->code]] : [],
            'unbilledCount' => PurchaseCost::query()->unbilled()->count(),
            'ppnRate' => (float) (TaxSetting::activeRate('PPN') ?: 12),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'ref_ids' => ['required', 'array', 'min:1'],
            'ref_ids.*' => ['integer'],
            'ppn_amount' => ['nullable', 'numeric', 'min:0'],
            'bill_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:bill_date'],
            'supplier_ref' => ['required', 'string', 'max:100'],
            'tax_invoice_number' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'supplier_id.required' => 'Pilih vendor penagih.',
            'ref_ids.required' => 'Pilih minimal satu REF yang belum ditagih.',
            'supplier_ref.required' => 'Isi nomor tagihan dari vendor.',
            'due_date.after_or_equal' => 'Jatuh tempo tidak boleh sebelum tanggal tagihan.',
        ]);
        try {
            $bill = $this->service->createBill($data, Auth::user());
        } catch (ValidationException $e) {
            throw $e;
        } catch (ClosedPeriodException $e) {
            return back()->withInput()->with('error', 'Tagihan gagal diposting: ' . $e->getMessage() . ' Solusi: pakai tanggal tagihan di periode yang masih terbuka, atau minta Finance membuka periode.');
        } catch (Throwable $e) {
            Log::error('Tagihan biaya vendor gagal', ['error' => $e->getMessage()]);

            return back()->withInput()->with('error', 'Tagihan gagal diposting: ' . $e->getMessage() . '. Solusi: periksa isian lalu coba lagi; bila berulang hubungi tim IT.');
        }

        return redirect()->route('pembelian.cost-bills.show', $bill)
            ->with('success', "{$bill->number} diposting: hutang ke {$bill->supplier?->perusahaan} tercatat dan bisa dibayar di Pembayaran Hutang (PPh 23 dipotong saat bayar).");
    }

    public function show(PurchaseCostBill $costBill): View
    {
        $costBill->load(['supplier', 'invoice.accountPayable', 'costs.invoice:id,invoice_number', 'journalEntries' => fn ($q) => $q->withoutGlobalScopes()->with('coa')->orderBy('id'), 'creator']);

        return view('pembelian.cost-bills.show', ['bill' => $costBill]);
    }

    public function cancel(Request $request, PurchaseCostBill $costBill): RedirectResponse
    {
        try {
            $this->service->cancelBill($costBill, Auth::user(), (string) $request->input('cancel_reason', ''));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->with('error', collect($e->errors())->flatten()->first());
        } catch (ClosedPeriodException $e) {
            return back()->with('error', 'Tagihan gagal dibatalkan: ' . $e->getMessage() . ' Solusi: minta Finance membuka periode berjalan.');
        } catch (Throwable $e) {
            Log::error('Batal tagihan biaya vendor gagal', ['id' => $costBill->id, 'error' => $e->getMessage()]);

            return back()->with('error', 'Tagihan gagal dibatalkan: ' . $e->getMessage() . '. Solusi: coba lagi; bila berulang hubungi tim IT.');
        }

        return redirect()->route('pembelian.cost-bills.show', $costBill)->with('success', "{$costBill->number} dibatalkan: jurnal dibalik, hutang ditutup, REF kembali belum ditagih.");
    }

    /** Async combobox vendor. */
    public function supplierSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $results = Supplier::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('perusahaan', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%")))
            ->orderBy('perusahaan')->limit(25)->get(['id', 'code', 'perusahaan'])
            ->map(fn (Supplier $s) => ['id' => (string) $s->id, 'label' => (string) $s->perusahaan, 'subtext' => (string) $s->code])->values();

        return response()->json(['success' => true, 'results' => $results]);
    }

    /** Async combobox REF yang belum ditagih (semua invoice pembelian). */
    public function refSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $results = PurchaseCost::query()->unbilled()->with('invoice:id,invoice_number')
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('number', 'like', "%{$q}%")->orWhere('description', 'like', "%{$q}%")
                ->orWhereHas('invoice', fn ($i) => $i->withoutGlobalScopes()->where('invoice_number', 'like', "%{$q}%"))))
            ->orderBy('id')->limit(30)->get()
            ->map(fn (PurchaseCost $c) => $this->refRow($c) + ['label' => $c->number, 'subtext' => ($c->invoice?->invoice_number ?? '-') . ' · ' . $c->description . ' · Rp ' . number_format($c->amount_idr, 0, ',', '.')])
            ->values();

        return response()->json(['success' => true, 'results' => $results]);
    }

    private function refRow(PurchaseCost $c): array
    {
        return ['id' => (string) $c->id, 'number' => $c->number, 'invoice' => $c->invoice?->invoice_number ?? '-', 'description' => $c->description, 'amount' => (float) $c->amount_idr];
    }
}
