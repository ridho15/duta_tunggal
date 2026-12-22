<?php

namespace App\Http\Controllers\Gudang;

use App\Http\Controllers\Controller;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\Rak;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\StockTransferShipment;
use App\Models\StockTransferShipmentItem;
use App\Models\Warehouse;
use App\Services\StockTransferService;
use App\Support\MenuAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockTransferController extends Controller
{
    protected StockTransferService $stockTransferService;

    public function __construct(StockTransferService $stockTransferService)
    {
        $this->stockTransferService = $stockTransferService;
    }

    /**
     * Menampilkan daftar Transfer Stok Antar Gudang.
     */
    public function index(Request $request)
    {
        $this->authorizeAccess('view any stock transfer');

        $search = trim($request->input('search', ''));
        $fromWarehouseId = $request->integer('from_warehouse_id') ?: null;
        $toWarehouseId = $request->integer('to_warehouse_id') ?: null;
        $status = $request->input('status', 'all');
        $request->validate(
            ['start_date' => ['nullable', 'date'], 'end_date' => ['nullable', 'date']],
            ['start_date.date' => 'Tanggal "dari" tidak valid. Solusi: pilih tanggal dari kalender.', 'end_date.date' => 'Tanggal "sampai" tidak valid. Solusi: pilih tanggal dari kalender.']
        );
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');

        // Query dasar
        $query = StockTransfer::query()
            ->with([
                'fromWarehouse',
                'toWarehouse',
                'stockTransferItem.product.uom',
            ]);

        // Filter pencarian no transfer atau nama item
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('transfer_number', 'like', "%{$search}%")
                    ->orWhereHas('stockTransferItem.product', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%")
                            ->orWhere('sku', 'like', "%{$search}%");
                    });
            });
        }

        // Filter gudang asal
        if ($fromWarehouseId) {
            $query->where('from_warehouse_id', $fromWarehouseId);
        }

        // Filter gudang tujuan
        if ($toWarehouseId) {
            $query->where('to_warehouse_id', $toWarehouseId);
        }

        // Filter status
        if ($status !== 'all' && $status !== '') {
            $query->where('status', $status);
        }

        // Filter rentang tanggal
        if ($startDate && $endDate) {
            $query->whereBetween('transfer_date', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay(),
            ]);
        } elseif ($startDate) {
            $query->where('transfer_date', '>=', Carbon::parse($startDate)->startOfDay());
        } elseif ($endDate) {
            $query->where('transfer_date', '<=', Carbon::parse($endDate)->endOfDay());
        }

        // KPI Metrik
        $kpi = [
            'total' => StockTransfer::count(),
            'draft' => StockTransfer::where('status', 'Draft')->count(),
            'request' => StockTransfer::whereIn('status', ['Request', 'Pending'])->count(),
            'approved' => StockTransfer::whereIn('status', ['Approved', 'Shipped', 'Completed', 'completed'])->count(),
            'rejected' => StockTransfer::whereIn('status', ['Reject', 'cancelled'])->count(),
        ];

        $transfers = $query->orderByDesc('transfer_date')->orderByDesc('id')->paginate(15)->withQueryString();
        $warehouses = Warehouse::where('status', 1)->orderBy('name')->get();

        return view('gudang.transfer.index', compact(
            'transfers',
            'warehouses',
            'kpi',
            'search',
            'fromWarehouseId',
            'toWarehouseId',
            'status',
            'startDate',
            'endDate'
        ));
    }

    /**
     * Form pembuatan Transfer Stok Baru.
     */
    public function create(Request $request)
    {
        $this->authorizeAccess('create stock transfer');

        // "Buat Mutasi Stok" dari detail GRN: isi awal gudang asal (gudang GRN/tujuan PO), barang, dan keterangan; gudang tujuan dipilih user.
        $prefill = $this->prefillFromPurchaseReceipt($request->query('from_purchase_receipt'));

        $warehouses = Warehouse::where('status', 1)->where(fn ($q) => $q->where('is_transit', false)->orWhereNull('is_transit'))
            ->when($prefill, fn ($q) => $q->orWhere('id', $prefill['from_warehouse_id']))
            ->orderBy('name')->get();
        $suggestedNumber = $this->stockTransferService->generateTransferNumber();

        return view('gudang.transfer.create', compact('warehouses', 'suggestedNumber', 'prefill'));
    }

    /**
     * "Buat Mutasi Stok" dari sebuah GRN (keputusan Ko Handy 10 Nov 2026): barang diterima di gudang tujuan PO, lalu
     * bila fisik barang sebenarnya di gudang lain (mis. supplier salah kirim), dibuat mutasi dari gudang GRN → gudang lain.
     * Gudang asal = gudang GRN (tujuan PO); gudang tujuan dipilih user. Barang = seluruh qty diterima baik.
     */
    private function prefillFromPurchaseReceipt($receiptId): ?array
    {
        if (! $receiptId) {
            return null;
        }

        $receipt = PurchaseReceipt::with(['purchaseReceiptItem'])->find($receiptId);
        if (! $receipt || $receipt->status !== 'completed') {
            return null;
        }

        $accepted = $receipt->purchaseReceiptItem
            ->filter(fn ($i) => $i->warehouse_id && (float) $i->qty_accepted > 0);
        if ($accepted->isEmpty()) {
            return null;
        }

        // Gudang asal mutasi = gudang penerimaan (tujuan PO). Bila GRN tercatat di >1 gudang, ambil gudang dengan qty terbanyak.
        $fromWarehouseId = (int) $accepted->groupBy('warehouse_id')
            ->map(fn ($rows) => (float) $rows->sum('qty_accepted'))->sortDesc()->keys()->first();

        return [
            'receipt_number' => $receipt->receipt_number,
            'from_warehouse_id' => $fromWarehouseId,
            'to_warehouse_id' => null,   // dipilih user (gudang tempat barang sebenarnya berada)
            'notes' => 'Mutasi karena supplier salah kirim lokasi gudang (dari penerimaan '.$receipt->receipt_number.')',
            'items' => $accepted->where('warehouse_id', $fromWarehouseId)
                ->groupBy('product_id')
                ->map(fn ($rows, $productId) => [
                    'product_id' => (int) $productId,
                    'quantity' => (float) $rows->sum('qty_accepted'),
                    'from_rak_id' => $rows->first()->rak_id,
                    'to_rak_id' => null,
                ])->values()->all(),
        ];
    }

    /**
     * Menyimpan data Transfer Stok Baru.
     */
    public function store(Request $request)
    {
        $this->authorizeAccess('create stock transfer');

        $validated = $request->validate([
            'transfer_number' => 'nullable|string|max:50',
            'transfer_date' => 'required|date',
            'from_warehouse_id' => 'required|exists:warehouses,id',
            'to_warehouse_id' => 'required|exists:warehouses,id|different:from_warehouse_id',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.from_rak_id' => 'nullable|exists:raks,id',
            'items.*.to_rak_id' => 'nullable|exists:raks,id',
        ], [
            'to_warehouse_id.different' => 'Gudang tujuan harus berbeda dari gudang asal.',
            'items.required' => 'Harap tambahkan minimal satu barang untuk dipindahkan.',
            'items.*.quantity.min' => 'Kuantitas transfer minimal 0.01.',
        ]);

        // Tombol Simpan terkirim dua kali (klik ganda / koneksi lambat) pernah membuat dua mutasi
        // ST-20261222-0002 yang identik (22 Des 2026). Kunci ini membuat simpan berjalan satu per satu.
        try {
            return Cache::lock('stock-transfer-store', 20)->block(15, fn () => $this->storeTransfer($validated, $request));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return back()->withInput()->with('error', 'Sistem sedang menyimpan mutasi lain. Tunggu beberapa detik lalu klik Simpan sekali lagi. Cek dulu daftar Pindah Stok supaya tidak tersimpan dua kali.');
        }
    }

    private function storeTransfer(array $validated, Request $request)
    {
        $duplicate = $this->findDuplicateSubmit($validated);
        if ($duplicate) {
            return redirect()->route('gudang.transfer.show', $duplicate)
                ->with('success', "Transfer {$duplicate->transfer_number} sudah tersimpan sebelumnya. Form yang terkirim dua kali tidak dibuat ulang.");
        }

        return DB::transaction(function () use ($validated, $request) {
            $fromWarehouseId = $validated['from_warehouse_id'];
            $toWarehouseId = $validated['to_warehouse_id'];

            // Validasi ketersediaan stok sumber di gudang asal (sadar reservasi stok bebas)
            foreach ($validated['items'] as $index => $itemData) {
                $stockQuery = InventoryStock::where('warehouse_id', $fromWarehouseId)
                    ->where('product_id', $itemData['product_id']);

                if (!empty($itemData['from_rak_id'])) {
                    $stockQuery->where('rak_id', $itemData['from_rak_id']);
                }

                $physical = (float) ($stockQuery->sum('qty_available') ?? 0);
                $reserved = (float) ($stockQuery->sum('qty_reserved') ?? 0);
                $freeStock = max(0, $physical - $reserved);

                if ($freeStock < (float) $itemData['quantity']) {
                    $product = Product::find($itemData['product_id']);
                    $fromWh = Warehouse::find($fromWarehouseId);
                    $whName = $fromWh?->name ?? 'Gudang Asal';
                    $productCode = $product->sku ?: $product->name;
                    $qtyTransfer = (string) (float) $itemData['quantity'];
                    $qtyFree = (string) (float) $freeStock;
                    $msg = "Kuantitas transfer untuk {$productCode} ({$qtyTransfer} pcs) melebihi stok bebas yang tersedia di {$whName} ({$qtyFree} pcs).";
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => $msg,
                        "items" => $msg,
                    ]);
                }
            }

            $transferNumber = ($validated['transfer_number'] ?? '') ?: $this->stockTransferService->generateTransferNumber();
            if (StockTransfer::withTrashed()->where('transfer_number', $transferNumber)->exists()) {
                // Nomor saran sudah dipakai mutasi lain (dua form dibuka bersamaan): pakai nomor berikutnya.
                $transferNumber = StockTransfer::generateTransferNumber();
                while (StockTransfer::withTrashed()->where('transfer_number', $transferNumber)->exists()) {
                    $transferNumber = StockTransfer::generateTransferNumber();
                }
            }

            $transfer = StockTransfer::create([
                'transfer_number' => $transferNumber,
                'from_warehouse_id' => $fromWarehouseId,
                'to_warehouse_id' => $toWarehouseId,
                'transfer_date' => $validated['transfer_date'],
                'status' => 'Draft',
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($validated['items'] as $itemData) {
                StockTransferItem::create([
                    'stock_transfer_id' => $transfer->id,
                    'product_id' => $itemData['product_id'],
                    'quantity' => $itemData['quantity'],
                    'from_warehouse_id' => $fromWarehouseId,
                    'from_rak_id' => $itemData['from_rak_id'] ?? null,
                    'to_warehouse_id' => $toWarehouseId,
                    'to_rak_id' => $itemData['to_rak_id'] ?? null,
                ]);
            }

            // Jika user memilih tombol "Simpan & Ajukan"
            if ($request->input('action') === 'submit_request') {
                $this->stockTransferService->requestTransfer($transfer);
                return redirect()->route('gudang.transfer.show', $transfer)
                    ->with('success', "Transfer {$transfer->transfer_number} berhasil disimpan dan diajukan untuk persetujuan.");
            }

            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('success', "Draft transfer {$transfer->transfer_number} berhasil dibuat.");
        });
    }

    /**
     * Mutasi yang sama persis (nomor, gudang asal-tujuan, barang & qty) dibuat < 10 menit lalu
     * dianggap kiriman ganda dari form yang sama.
     */
    private function findDuplicateSubmit(array $validated): ?StockTransfer
    {
        $number = $validated['transfer_number'] ?? null;
        if (! $number) {
            return null;
        }

        $existing = StockTransfer::with('stockTransferItem')
            ->where('transfer_number', $number)
            ->where('from_warehouse_id', $validated['from_warehouse_id'])
            ->where('to_warehouse_id', $validated['to_warehouse_id'])
            ->where('created_at', '>=', now()->subMinutes(10))
            ->latest('id')
            ->first();
        if (! $existing) {
            return null;
        }

        $sig = fn ($rows) => collect($rows)
            ->map(fn ($r) => (int) $r['product_id'].':'.round((float) $r['quantity'], 4).':'.(int) ($r['from_rak_id'] ?? 0).':'.(int) ($r['to_rak_id'] ?? 0))
            ->sort()->values()->all();

        $existingRows = $existing->stockTransferItem->map(fn ($i) => [
            'product_id' => $i->product_id, 'quantity' => $i->quantity,
            'from_rak_id' => $i->from_rak_id, 'to_rak_id' => $i->to_rak_id,
        ]);

        return $sig($existingRows) === $sig($validated['items']) ? $existing : null;
    }

    /**
     * Menampilkan detail berkas Transfer Stok.
     */
    public function show(StockTransfer $transfer)
    {
        $this->authorizeAccess('view stock transfer');

        $transfer->load([
            'fromWarehouse',
            'toWarehouse',
            'stockTransferItem.product.uom',
            'stockTransferItem.fromRak',
            'stockTransferItem.toRak',
            'shipments.items.transferItem.product',
            'shipments.shipper',
            'shipments.receiver',
            'shipments.items.resolver',
        ]);

        $canResolveShortage = self::mayResolveShortage(Auth::user());

        return view('gudang.transfer.show', compact('transfer', 'canResolveShortage'));
    }

    /**
     * Form edit berkas Transfer Stok (hanya saat Draft).
     */
    public function edit(StockTransfer $transfer)
    {
        $this->authorizeAccess('update stock transfer');

        if ($transfer->status !== 'Draft') {
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('error', 'Hanya transfer berstatus Draft yang dapat diubah.');
        }

        $transfer->load(['stockTransferItem.product.uom', 'stockTransferItem.fromRak', 'stockTransferItem.toRak']);
        $warehouses = Warehouse::where('status', 1)->where(fn ($q) => $q->where('is_transit', false)->orWhereNull('is_transit'))->orderBy('name')->get();

        return view('gudang.transfer.edit', compact('transfer', 'warehouses'));
    }

    /**
     * Memperbarui data Transfer Stok (hanya saat Draft).
     */
    public function update(Request $request, StockTransfer $transfer)
    {
        $this->authorizeAccess('update stock transfer');

        if ($transfer->status !== 'Draft') {
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('error', 'Hanya transfer berstatus Draft yang dapat diperbarui.');
        }

        $validated = $request->validate([
            'transfer_date' => 'required|date',
            'from_warehouse_id' => 'required|exists:warehouses,id',
            'to_warehouse_id' => 'required|exists:warehouses,id|different:from_warehouse_id',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.from_rak_id' => 'nullable|exists:raks,id',
            'items.*.to_rak_id' => 'nullable|exists:raks,id',
        ]);

        return DB::transaction(function () use ($validated, $transfer, $request) {
            $fromWarehouseId = $validated['from_warehouse_id'];
            $toWarehouseId = $validated['to_warehouse_id'];

            // Validasi ketersediaan stok sumber di gudang asal
            foreach ($validated['items'] as $index => $itemData) {
                $stockQuery = InventoryStock::where('warehouse_id', $fromWarehouseId)
                    ->where('product_id', $itemData['product_id']);

                if (!empty($itemData['from_rak_id'])) {
                    $stockQuery->where('rak_id', $itemData['from_rak_id']);
                }

                // Sadar reservasi: barang yang sudah dikunci DO tidak boleh dipindah (stok bebas = fisik − terpesan).
                $physical = (float) ($stockQuery->sum('qty_available') ?? 0);
                $reserved = (float) ($stockQuery->sum('qty_reserved') ?? 0);
                $available = max(0, $physical - $reserved);
                if ($available < (float) $itemData['quantity']) {
                    $product = Product::find($itemData['product_id']);
                    throw ValidationException::withMessages([
                        "items.{$index}.quantity" => "Stok bebas untuk {$product->name} di gudang asal hanya {$available} (sisanya terkunci DO). Diminta: {$itemData['quantity']}.",
                    ]);
                }
            }

            $transfer->update([
                'transfer_date' => $validated['transfer_date'],
                'from_warehouse_id' => $fromWarehouseId,
                'to_warehouse_id' => $toWarehouseId,
                'notes' => $validated['notes'] ?? null,
            ]);

            // Hapus item lama dan buat ulang
            $transfer->stockTransferItem()->forceDelete();

            foreach ($validated['items'] as $itemData) {
                StockTransferItem::create([
                    'stock_transfer_id' => $transfer->id,
                    'product_id' => $itemData['product_id'],
                    'quantity' => $itemData['quantity'],
                    'from_warehouse_id' => $fromWarehouseId,
                    'from_rak_id' => $itemData['from_rak_id'] ?? null,
                    'to_warehouse_id' => $toWarehouseId,
                    'to_rak_id' => $itemData['to_rak_id'] ?? null,
                ]);
            }

            if ($request->input('action') === 'submit_request') {
                $this->stockTransferService->requestTransfer($transfer);
                return redirect()->route('gudang.transfer.show', $transfer)
                    ->with('success', "Transfer {$transfer->transfer_number} berhasil diperbarui dan diajukan.");
            }

            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('success', "Transfer {$transfer->transfer_number} berhasil diperbarui.");
        });
    }

    /**
     * Menghapus berkas Transfer Stok (hanya saat Draft).
     */
    public function destroy(StockTransfer $transfer)
    {
        $this->authorizeAccess('delete stock transfer');

        if (!in_array(strtolower((string) $transfer->status), ['draft', 'reject', 'cancelled'], true)) {
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('error', 'Hanya transfer stok berstatus Draft, Ditolak, atau Dibatalkan yang dapat dihapus. Transfer yang telah disetujui memiliki mutasi fisik dan harus di-void terlebih dahulu demi integritas persediaan.');
        }

        $transferNumber = $transfer->transfer_number;
        $transfer->stockTransferItem()->forceDelete();
        $transfer->delete();

        return redirect()->route('gudang.transfer.index')
            ->with('success', "Transfer {$transferNumber} berhasil dihapus.");
    }

    /**
     * Mengembalikan status transfer stok yang ditolak kembali ke Draft agar dapat direvisi.
     */
    public function revertDraft(StockTransfer $transfer)
    {
        $this->authorizeAccess('update stock transfer');

        try {
            $this->stockTransferService->revertToDraft($transfer);
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('success', "Transfer {$transfer->transfer_number} berhasil dikembalikan ke status Draft untuk direvisi.");
        } catch (ValidationException $e) {
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('error', collect($e->errors())->flatten()->first());
        }
    }

    /**
     * Void transfer stok yang sudah disetujui (Approved) khusus Super Admin / Kepala Gudang.
     */
    public function void(Request $request, StockTransfer $transfer)
    {
        $user = Auth::user();
        $isSuperAdmin = $user && (MenuAccess::isSuper($user) || (method_exists($user, 'canManageAllCabang') && $user->canManageAllCabang()) || self::userMay($user, 'response stock transfer') || \App\Support\Access::grantsCurrentRoute($user));

        if (! $isSuperAdmin) {
            abort(403, 'Hanya Super Admin atau Kepala Gudang yang berhak melakukan Void Transfer Stok.');
        }

        $validated = $request->validate([
            'cancel_reason' => 'required|string|max:500',
        ]);

        try {
            $this->stockTransferService->voidStockTransfer($transfer, $validated['cancel_reason']);
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('success', "Transfer {$transfer->transfer_number} berhasil di-void! Mutasi persediaan di gudang asal dan tujuan telah dibalikkan secara aman.");
        } catch (ValidationException $e) {
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('error', collect($e->errors())->flatten()->first());
        } catch (\Throwable $e) {
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('error', 'Gagal memproses void transfer: ' . $e->getMessage());
        }
    }

    /**
     * Mengajukan transfer stok dari Draft ke Request.
     */
    public function requestTransfer(StockTransfer $transfer)
    {
        $this->authorizeAccess('request stock transfer');

        try {
            $this->stockTransferService->requestTransfer($transfer);
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('success', "Transfer {$transfer->transfer_number} berhasil diajukan untuk persetujuan supervisor/kepala gudang.");
        } catch (ValidationException $e) {
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('error', collect($e->errors())->flatten()->first());
        }
    }

    /**
     * Menyetujui transfer stok dan memotong stok asal serta menambah stok tujuan.
     */
    public function approve(StockTransfer $transfer)
    {
        $this->authorizeAccess('response stock transfer');

        try {
            $this->stockTransferService->approveStockTransfer($transfer);
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('success', "Transfer {$transfer->transfer_number} disetujui. Stok gudang asal sudah dicadangkan — lanjutkan dengan Kirim Barang oleh gudang asal.");
        } catch (ValidationException $e) {
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('error', collect($e->errors())->flatten()->first());
        }
    }

    /**
     * KIRIM oleh gudang asal: qty yang benar-benar naik kendaraan (boleh sebagian item & sebagian qty).
     */
    public function ship(Request $request, StockTransfer $transfer)
    {
        $this->authorizeAccess('update stock transfer');
        $validated = $request->validate([
            'quantities' => 'required|array',
            'quantities.*' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
        ], ['quantities.required' => 'Isi qty kirim minimal satu barang.']);

        try {
            $shipment = $this->stockTransferService->shipTransfer($transfer, $validated['quantities'], $validated['notes'] ?? null, Auth::id());

            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('success', "Pengiriman {$shipment->shipment_number} tercatat. Stok keluar dari gudang asal dan menunggu diterima gudang tujuan.");
        } catch (ValidationException $e) {
            return redirect()->route('gudang.transfer.show', $transfer)->with('error', collect($e->errors())->flatten()->first());
        }
    }

    /**
     * TERIMA oleh gudang tujuan untuk satu pengiriman.
     */
    public function receive(Request $request, StockTransferShipment $shipment)
    {
        $this->authorizeAccess('update stock transfer');
        $transfer = $shipment->stockTransfer;
        $validated = $request->validate([
            'received' => 'nullable|array',
            'received.*' => 'nullable|numeric|min:0',
            'receive_note' => 'nullable|string|max:500',
        ], [
            'received.*.numeric' => 'Qty diterima harus berupa angka.',
            'received.*.min' => 'Qty diterima tidak boleh minus.',
        ]);

        try {
            $received = $this->stockTransferService->receiveShipment($shipment, Auth::id(), $validated['received'] ?? null, $validated['receive_note'] ?? null);
            $short = $received->items()->get()->contains(fn ($line) => $line->hasPendingShortage());

            return redirect()->route('gudang.transfer.show', $transfer)->with('success', $short
                ? "Pengiriman {$shipment->shipment_number} diterima dengan selisih. Barang yang kurang tetap di gudang transit sampai diputuskan: kembalikan ke gudang asal atau catat kerugian."
                : "Pengiriman {$shipment->shipment_number} diterima. Stok gudang tujuan sudah bertambah.");
        } catch (ValidationException $e) {
            return redirect()->route('gudang.transfer.show', $transfer)->with('error', collect($e->errors())->flatten()->first());
        }
    }

    /**
     * PUTUSKAN SELISIH TERIMA: kekurangan dikembalikan ke gudang asal atau dicatat kerugian cabang pengirim.
     */
    public function resolveShortage(Request $request, StockTransferShipmentItem $shipmentItem)
    {
        $this->authorizeAccess('response stock transfer');
        if (! self::mayResolveShortage(Auth::user()) && ! \App\Support\Access::grantsCurrentRoute(Auth::user())) {
            abort(403, 'Selisih terima mutasi hanya bisa diputuskan oleh Owner / Inventory Manager. Solusi: minta Owner atau Inventory Manager membuka mutasi ini.');
        }
        $transfer = $shipmentItem->shipment->stockTransfer;
        $validated = $request->validate([
            'resolution' => 'required|in:return,loss',
            'note' => 'required|string|min:5|max:500',
        ], [
            'resolution.required' => 'Pilih keputusan selisih.', 'resolution.in' => 'Keputusan selisih tidak dikenal.',
            'note.required' => 'Catatan keputusan wajib diisi.', 'note.min' => 'Catatan keputusan minimal 5 karakter.',
        ]);

        try {
            $this->stockTransferService->resolveShortage($shipmentItem, $validated['resolution'], $validated['note'], Auth::id());

            return redirect()->route('gudang.transfer.show', $transfer)->with('success', $validated['resolution'] === 'return'
                ? 'Selisih dikembalikan ke gudang asal. Stok gudang asal sudah bertambah.'
                : 'Selisih dicatat sebagai kerugian cabang pengirim (jurnal HPP / Persediaan).');
        } catch (ValidationException $e) {
            return redirect()->route('gudang.transfer.show', $transfer)->with('error', collect($e->errors())->flatten()->first());
        }
    }

    /**
     * TUTUP SISA: qty yang belum dikirim dibatalkan, cadangan stok asal dilepas.
     */
    public function closeRemaining(Request $request, StockTransfer $transfer)
    {
        $this->authorizeAccess('response stock transfer');
        $validated = $request->validate(['reason' => 'required|string|min:5|max:500'], [
            'reason.required' => 'Alasan menutup sisa wajib diisi.', 'reason.min' => 'Alasan minimal 5 karakter.',
        ]);

        try {
            $this->stockTransferService->closeRemaining($transfer, $validated['reason'], Auth::id());

            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('success', "Sisa mutasi {$transfer->transfer_number} ditutup; cadangan stok gudang asal dilepas.");
        } catch (ValidationException $e) {
            return redirect()->route('gudang.transfer.show', $transfer)->with('error', collect($e->errors())->flatten()->first());
        }
    }

    /**
     * Menolak transfer stok.
     */
    public function reject(Request $request, StockTransfer $transfer)
    {
        $this->authorizeAccess('response stock transfer');

        try {
            $this->stockTransferService->rejectTransfer($transfer, $request->input('reason'));
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('success', "Transfer {$transfer->transfer_number} telah ditolak.");
        } catch (ValidationException $e) {
            return redirect()->route('gudang.transfer.show', $transfer)
                ->with('error', collect($e->errors())->flatten()->first());
        }
    }

    /**
     * Cetak Surat Jalan Transfer Stok Antar Gudang (PDF).
     */
    public function pdf(StockTransfer $transfer)
    {
        $this->authorizeAccess('view stock transfer');

        $transfer->load([
            'fromWarehouse',
            'toWarehouse',
            'stockTransferItem.product.uom',
            'stockTransferItem.fromRak',
            'stockTransferItem.toRak',
        ]);

        $pdf = Pdf::loadView('pdf.gudang.surat-jalan-transfer', compact('transfer'))
            ->setPaper('a4', 'landscape');

        return $pdf->stream("Surat-Jalan-Transfer-{$transfer->transfer_number}.pdf");
    }

    /**
     * Helper AJAX: Mengambil produk yang memiliki stok tersedia di gudang terpilih.
     */
    public function availableProducts(Warehouse $warehouse)
    {
        $this->authorizeAccess('view any stock transfer');

        // Hanya tawarkan STOK BEBAS (fisik − terpesan DO): barang yang sudah dikunci DO tidak boleh dipindah.
        $stocks = InventoryStock::where('warehouse_id', $warehouse->id)
            ->whereRaw('(qty_available - qty_reserved) > 0')
            ->with(['product.uom', 'rak'])
            ->get();

        $data = $stocks->map(function ($stock) {
            $free = max(0, (float) $stock->qty_available - (float) $stock->qty_reserved);

            return [
                'product_id' => $stock->product_id,
                'name' => $stock->product?->name ?? '-',
                'sku' => $stock->product?->sku ?? '-',
                'barcode' => $stock->product?->barcode ?? '',
                'uom_name' => $stock->product?->uom?->name ?? 'Pcs',
                'rak_id' => $stock->rak_id,
                'rak_name' => $stock->rak?->name ?? '-',
                // qty_available di payload ini = stok BEBAS (yang boleh dipindah), bukan stok fisik.
                'qty_available' => $free,
                'free_qty' => $free,
                'qty_physical' => (float) $stock->qty_available,
            ];
        })->values();

        return response()->json($data);
    }

    /**
     * Helper AJAX: Mengambil daftar rak pada gudang terpilih.
     */
    public function warehouseRaks(Warehouse $warehouse)
    {
        $this->authorizeAccess('view any stock transfer');

        $raks = Rak::where('warehouse_id', $warehouse->id)
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        return response()->json($raks);
    }

    /**
     * Helper otorisasi peran / permission.
     */
    protected function authorizeAccess(string $permission): void
    {
        $user = Auth::user();
        if (! $user) {
            abort(401);
        }

        if (self::userMay($user, $permission) || \App\Support\Access::grantsCurrentRoute($user)) {
            return;
        }

        abort(403, 'Anda tidak memiliki hak akses untuk fitur ini.');
    }



    /** Aturan akses Pindah Stok; dipakai juga untuk menampilkan tombol yang menuju ke sini (mis. dari detail GRN). */
    /** Putuskan selisih terima: hanya Owner / Super Admin / Inventory Manager (+ duplikatnya), keputusan Ko Handy 4 Des 2026. */
    public static function mayResolveShortage($user): bool
    {
        return $user && (MenuAccess::isSuper($user)
            || $user->roles->contains(fn ($role) => \App\Support\AccessDefaults::roleMayHold($role, 'gudang.transfer.resolve')));
    }

    public static function userMay($user, string $permission): bool
    {
        return $user && (MenuAccess::isSuper($user) || in_array('GDG', MenuAccess::codesFor($user)) || $user->can($permission));
    }
}
