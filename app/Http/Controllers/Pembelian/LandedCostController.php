<?php

namespace App\Http\Controllers\Pembelian;

use App\Http\Controllers\Controller;
use App\Models\LandedCost;
use App\Models\PurchaseReceipt;
use App\Models\Supplier;
use App\Services\ExpenseRequestService;
use App\Services\LandedCostService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/** Biaya Landed Cost per Penerimaan Barang (Ko Handy 29 Nov 2026). Akses lewat checklist (EnforceAccess). */
class LandedCostController extends Controller
{
    public function __construct(private LandedCostService $service) {}

    public function index(Request $request): View
    {
        $tab = in_array($request->query('tab'), ['draft', 'posted', 'cancelled'], true) ? $request->query('tab') : null;
        $search = trim((string) $request->query('q', ''));
        $base = LandedCost::query()->with(['supplier:id,code,perusahaan', 'purchaseReceipt:id,receipt_number', 'currency:id,code']);
        $counts = ['semua' => (clone $base)->count()];
        foreach (['draft', 'posted', 'cancelled'] as $st) {
            $counts[$st] = (clone $base)->where('status', $st)->count();
        }
        $list = (clone $base)
            ->when($tab, fn ($q) => $q->where('status', $tab))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', "%{$search}%")->orWhere('supplier_ref', 'like', "%{$search}%")
                ->orWhereHas('supplier', fn ($s) => $s->where('perusahaan', 'like', "%{$search}%"))
                ->orWhereHas('purchaseReceipt', fn ($r) => $r->where('receipt_number', 'like', "%{$search}%"))))
            ->orderByDesc('id')->paginate(20)->withQueryString();

        return view('pembelian.landed-costs.index', compact('list', 'counts', 'tab', 'search'));
    }

    public function create(Request $request): View
    {
        return $this->form(null, $request->integer('receipt_id') ?: null);
    }

    public function edit(LandedCost $landedCost): View|RedirectResponse
    {
        if (! $landedCost->isEditable()) {
            return redirect()->route('pembelian.landed-costs.show', $landedCost)->with('error', 'Hanya draf yang bisa diubah.');
        }

        return $this->form($landedCost->load('lines', 'purchaseReceipt', 'supplier'), $landedCost->purchase_receipt_id);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->persist($request, null);
    }

    public function update(Request $request, LandedCost $landedCost): RedirectResponse
    {
        if (! $landedCost->isEditable()) {
            return redirect()->route('pembelian.landed-costs.show', $landedCost)->with('error', 'Hanya draf yang bisa diubah.');
        }

        return $this->persist($request, $landedCost);
    }

    public function show(LandedCost $landedCost): View
    {
        $landedCost->load(['lines.expenseCoa', 'allocations.product', 'purchaseReceipt.purchaseOrder', 'supplier', 'currency', 'invoice.accountPayable', 'journalEntries.coa', 'creator']);
        $preview = null;
        $previewError = null;
        if ($landedCost->status === LandedCost::STATUS_DRAFT && $landedCost->hpp_total_idr > 0) {
            try {
                $preview = $this->service->allocate($landedCost->purchaseReceipt, (float) $landedCost->hpp_total_idr);
            } catch (ValidationException $e) {
                $previewError = collect($e->errors())->flatten()->first();
            }
        }

        return view('pembelian.landed-costs.show', ['cost' => $landedCost, 'preview' => $preview, 'previewError' => $previewError]);
    }

    public function post(LandedCost $landedCost): RedirectResponse
    {
        return $this->act(fn () => $this->service->post($landedCost, Auth::user()), $landedCost,
            'Biaya diposting: HPP barang diperbarui, hutang vendor tercatat dan bisa dibayar di Pembayaran Hutang.');
    }

    public function cancel(Request $request, LandedCost $landedCost): RedirectResponse
    {
        return $this->act(fn () => $this->service->cancel($landedCost, Auth::user(), (string) $request->input('cancel_reason', '')), $landedCost,
            'Biaya dibatalkan; jurnal dibalik dan hutang ditutup.');
    }

    /** Async combobox: GR yang punya barang diterima. */
    public function receiptSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $results = PurchaseReceipt::query()->with(['purchaseOrder:id,po_number,supplier_id', 'purchaseOrder.supplier:id,perusahaan'])
            ->whereHas('purchaseReceiptItem', fn ($i) => $i->where('qty_accepted', '>', 0))
            ->when($q !== '', fn ($w) => $w->where(fn ($s) => $s->where('receipt_number', 'like', "%{$q}%")
                ->orWhereHas('purchaseOrder', fn ($po) => $po->where('po_number', 'like', "%{$q}%"))
                ->orWhereHas('purchaseOrder.supplier', fn ($sp) => $sp->where('perusahaan', 'like', "%{$q}%"))))
            ->orderByDesc('id')->limit(25)->get()
            ->map(fn (PurchaseReceipt $r) => [
                'id' => (string) $r->id, 'label' => (string) $r->receipt_number,
                'subtext' => trim(($r->purchaseOrder?->po_number ?? '-') . ' · ' . ($r->purchaseOrder?->supplier?->perusahaan ?? '-') . ' · ' . optional($r->receipt_date)->format('d M Y')),
            ])->values();

        return response()->json(['success' => true, 'results' => $results]);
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

    /** Barang GR + mata uang/kurs yang boleh dipakai (kurs = kurs transaksi barang). */
    public function receiptInfo(PurchaseReceipt $receipt): JsonResponse
    {
        $receipt->loadMissing('purchaseOrder.supplier');

        return response()->json([
            'receipt' => ['id' => $receipt->id, 'number' => $receipt->receipt_number, 'po_number' => $receipt->purchaseOrder?->po_number,
                'supplier' => $receipt->purchaseOrder?->supplier ? ['id' => (string) $receipt->purchaseOrder->supplier->id, 'label' => $receipt->purchaseOrder->supplier->perusahaan] : null],
            'currencies' => $this->service->currencyOptions($receipt),
            'items' => $this->service->receiptItems($receipt)->map(fn ($r) => [
                'product' => $r['item']->product?->name ?? '-', 'sku' => $r['item']->product?->sku ?? '-', 'qty' => $r['qty'],
                'unit_idr' => round($r['unit_idr'], 2), 'value_idr' => $r['value_idr'],
            ])->values(),
        ]);
    }

    // ------------------------------------------------------------------ bantu

    private function form(?LandedCost $cost, ?int $receiptId): View
    {
        $receipt = $receiptId ? PurchaseReceipt::query()->with('purchaseOrder.supplier')->find($receiptId) : null;

        return view('pembelian.landed-costs.form', [
            'cost' => $cost,
            'receipt' => $receipt,
            'expenseAccounts' => ExpenseRequestService::expenseAccountQuery()->get(['id', 'code', 'name']),
            'ppnRate' => (float) (\App\Models\TaxSetting::activeRate('PPN') ?: 12),
        ]);
    }

    private function persist(Request $request, ?LandedCost $cost): RedirectResponse
    {
        $data = $request->validate([
            'purchase_receipt_id' => ['required', 'integer', 'exists:purchase_receipts,id'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'currency_id' => ['required', 'integer'],
            'cost_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:cost_date'],
            'supplier_ref' => ['nullable', 'string', 'max:100'],
            'tax_invoice_number' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.description' => ['nullable', 'string', 'max:255'],
            'lines.*.amount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.ppn_amount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.masuk_hpp' => ['nullable'],
            'lines.*.expense_coa_id' => ['nullable', 'integer'],
        ], [
            'purchase_receipt_id.required' => 'Pilih Penerimaan Barang (GR) yang menanggung biaya ini.',
            'supplier_id.required' => 'Pilih vendor penagih biaya (supplier barang atau pihak ke-3).',
            'due_date.after_or_equal' => 'Jatuh tempo tidak boleh sebelum tanggal biaya.',
        ]);
        try {
            $cost = $this->service->save($cost, $data, Auth::user());
            if ($request->input('action') === 'post') {
                $this->service->post($cost, Auth::user());

                return redirect()->route('pembelian.landed-costs.show', $cost)->with('success', "{$cost->number} diposting: HPP barang diperbarui dan hutang vendor tercatat.");
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('Simpan biaya landed cost gagal', ['error' => $e->getMessage()]);

            return back()->withInput()->with('error', 'Biaya gagal disimpan: ' . $e->getMessage() . '. Solusi: periksa isian lalu coba lagi; bila berulang hubungi tim IT.');
        }

        return redirect()->route('pembelian.landed-costs.show', $cost)->with('success', "Draf {$cost->number} tersimpan. Periksa rincian serapan HPP lalu klik Posting.");
    }

    private function act(callable $fn, LandedCost $cost, string $ok): RedirectResponse
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->with('error', collect($e->errors())->flatten()->first());
        } catch (Throwable $e) {
            Log::error('Aksi biaya landed cost gagal', ['id' => $cost->id, 'error' => $e->getMessage()]);

            return back()->with('error', 'Gagal: ' . $e->getMessage() . '. Solusi: coba lagi; bila berulang hubungi tim IT.');
        }

        return redirect()->route('pembelian.landed-costs.show', $cost)->with('success', $ok);
    }
}
