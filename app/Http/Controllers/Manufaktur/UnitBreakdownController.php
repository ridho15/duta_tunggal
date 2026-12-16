<?php

namespace App\Http\Controllers\Manufaktur;

use App\Http\Controllers\Controller;
use App\Models\ChartOfAccount;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Rak;
use App\Models\UnitBreakdown;
use App\Models\Warehouse;
use App\Services\UnitBreakdownService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Pecah Satuan (Ecer): Dus -> Pcs, Karung -> Bungkus antar dua kode barang. Akses lewat menu manufaktur.pecah-satuan. */
class UnitBreakdownController extends Controller
{
    public function __construct(private UnitBreakdownService $service) {}

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('search', ''));
        $warehouseIds = $this->warehouses()->pluck('id');

        $breakdowns = UnitBreakdown::query()->with(['warehouse', 'toWarehouse', 'fromProduct', 'toProduct', 'creator'])
            ->where(fn ($w) => $w->whereIn('warehouse_id', $warehouseIds)->orWhereIn('to_warehouse_id', $warehouseIds))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '\\%_').'%';
                $q->where(fn ($w) => $w->where('breakdown_number', 'like', $like)
                    ->orWhereHas('fromProduct', fn ($p) => $p->where('name', 'like', $like)->orWhere('sku', 'like', $like))
                    ->orWhereHas('toProduct', fn ($p) => $p->where('name', 'like', $like)->orWhere('sku', 'like', $like)));
            })
            ->latest('date')->latest('id')->paginate(15)->withQueryString();

        return view('manufaktur.pecah-satuan.index', compact('breakdowns', 'search'));
    }

    public function create(): View
    {
        return view('manufaktur.pecah-satuan.create', [
            'warehouses' => $this->warehouses(),
            'cashBankAccounts' => ChartOfAccount::query()->cashBank()->orderBy('code')->get(['id', 'code', 'name']),
            'costModes' => UnitBreakdown::COST_MODES,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $allowed = $this->warehouses()->pluck('id')->all();
        $toWarehouseId = $request->integer('to_warehouse_id') ?: $request->integer('warehouse_id');
        $data = $request->validate([
            'date' => ['required', 'date'],
            'warehouse_id' => ['required', 'integer', Rule::in($allowed)],
            'to_warehouse_id' => ['nullable', 'integer', Rule::in($allowed)],
            'from_product_id' => ['required', 'integer', 'exists:products,id'],
            'from_rak_id' => ['nullable', 'integer', Rule::exists('raks', 'id')->where('warehouse_id', $request->integer('warehouse_id'))],
            'from_qty' => ['required', 'numeric', 'gt:0'],
            'to_product_id' => ['required', 'integer', 'exists:products,id', 'different:from_product_id'],
            'to_rak_id' => ['nullable', 'integer', Rule::exists('raks', 'id')->where('warehouse_id', $toWarehouseId)],
            'to_qty' => ['required', 'numeric', 'gt:0'],
            'cost_mode' => ['nullable', Rule::in(array_keys(UnitBreakdown::COST_MODES))],
            'cost_input' => ['nullable', 'numeric', 'min:0'],
            'cost_coa_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'warehouse_id.in' => 'Gudang asal tidak termasuk gudang yang boleh Anda pakai.',
            'to_warehouse_id.in' => 'Gudang tujuan tidak termasuk gudang yang boleh Anda pakai.',
            'from_rak_id.exists' => 'Rak barang asal bukan rak di gudang asal.',
            'to_rak_id.exists' => 'Rak barang hasil bukan rak di gudang tujuan.',
            'to_product_id.different' => 'Barang hasil harus berbeda dari barang asal.',
            'from_qty.gt' => 'Qty barang asal harus lebih dari 0.',
            'to_qty.gt' => 'Qty barang hasil harus lebih dari 0.',
        ]);

        $breakdown = $this->service->create($data, (int) Auth::id());

        return redirect()->route('manufaktur.pecah-satuan.show', $breakdown)
            ->with('success', "Pecah satuan {$breakdown->breakdown_number} tersimpan. Stok dan HPP sudah diperbarui.");
    }

    public function show(UnitBreakdown $unitBreakdown): View
    {
        $allowed = $this->warehouses();
        abort_unless($allowed->contains('id', $unitBreakdown->warehouse_id) || $allowed->contains('id', $unitBreakdown->to_warehouse_id), 403, 'Gudang transaksi ini bukan gudang yang boleh Anda lihat.');
        $unitBreakdown->load(['warehouse', 'toWarehouse', 'fromProduct', 'toProduct', 'fromRak', 'toRak', 'costCoa', 'creator', 'journalEntries.coa']);

        return view('manufaktur.pecah-satuan.show', ['breakdown' => $unitBreakdown]);
    }

    /** Pencarian produk aktif (maks 25). */
    public function products(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        abort_if($q === '', 422, 'Kata pencarian wajib diisi.');

        $query = Product::query()->with('uom:id,name');
        foreach (preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $like = '%'.addcslashes($term, '\\%_').'%';
            $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like));
        }

        return response()->json($query->orderBy('name')->limit(25)->get()->map(fn ($p) => [
            'id' => $p->id,
            'label' => trim(($p->sku ? "[{$p->sku}] " : '').$p->name),
            'cost_price' => (float) $p->cost_price,
            'uom' => $p->uom?->name,
        ]));
    }

    public function raks(Request $request): JsonResponse
    {
        $warehouseId = $request->integer('warehouse_id');
        abort_unless($this->warehouses()->contains('id', $warehouseId), 403);

        return response()->json(Rak::query()->where('warehouse_id', $warehouseId)->orderBy('name')->get(['id', 'name']));
    }

    public function stock(Request $request): JsonResponse
    {
        abort_unless($this->warehouses()->contains('id', $request->integer('warehouse_id')), 403);

        return response()->json(['qty' => InventoryStock::freeQtyFor($request->integer('product_id') ?: null, $request->integer('warehouse_id'), $request->integer('rak_id') ?: null)]);
    }

    /** Gudang aktif yang boleh dipakai user: semua bila manage_type memuat 'all', selain itu hanya cabangnya. */
    private function warehouses()
    {
        $user = Auth::user();
        $manageType = $user?->manage_type ?? [];

        return Warehouse::query()->where('status', 1)
            ->when(! is_array($manageType) || ! in_array('all', $manageType), fn ($q) => $q->whereIn('cabang_id', ($user?->cabangIds() ?? [])))
            ->orderBy('name')->get();
    }
}
