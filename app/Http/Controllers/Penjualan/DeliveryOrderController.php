<?php

namespace App\Http\Controllers\Penjualan;

use App\Exceptions\DeliveryOrderTransitionException;
use App\Http\Controllers\Controller;
use App\Models\Cabang;
use App\Models\DeliveryOrder;
use App\Support\MenuAccess;
use App\Models\DeliveryOrderItem;
use App\Models\DeliveryOrderItemWarehouseSource;
use App\Models\InventoryStock;
use App\Models\SaleOrder;
use App\Models\SuratJalan;
use App\Models\Warehouse;
use App\Observers\DeliveryOrderObserver;
use App\Services\DeliveryOrderService;
use App\Services\DeliveryOrderSplitter;
use App\Services\DeliveryOrderTransitions;
use App\Services\SaleOrderDeliveryProgress;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DeliveryOrderController extends Controller
{
    protected DeliveryOrderService $deliveryOrderService;
    protected DeliveryOrderSplitter $deliveryOrderSplitter;
    protected SaleOrderDeliveryProgress $deliveryProgressService;

    public function __construct(
        DeliveryOrderService $deliveryOrderService,
        DeliveryOrderSplitter $deliveryOrderSplitter,
        SaleOrderDeliveryProgress $deliveryProgressService
    ) {
        $this->deliveryOrderService = $deliveryOrderService;
        $this->deliveryOrderSplitter = $deliveryOrderSplitter;
        $this->deliveryProgressService = $deliveryProgressService;
    }

    /**
     * Menampilkan daftar Perintah Kirim (Delivery Order / DO).
     */
    public function index(Request $request): View
    {
        $tab = $request->query('tab', 'semua');
        $search = $request->query('q');
        $cabangId = $request->query('cabang_id');
        $warehouseId = $request->query('warehouse_id');

        $kpiBase = DeliveryOrder::query();
        if ($cabangId) {
            $kpiBase->where('cabang_id', $cabangId);
        }
        if ($warehouseId) {
            $kpiBase->where('warehouse_id', $warehouseId);
        }

        // Live counter per status tab
        $counts = [
            'semua' => (clone $kpiBase)->count(),
            'menunggu_gudang' => (clone $kpiBase)->whereIn('status', ['draft', 'request_stock', 'request_approve'])->count(),
            'siap_dicek' => (clone $kpiBase)->where('status', 'approved')->whereNull('returned_at')->count(),
            'siap_sj' => (clone $kpiBase)->where('status', 'confirmed')->whereNull('returned_at')->whereDoesntHave('suratJalan', function ($q) {
                $q->whereIn('surat_jalans.status', SuratJalan::ACTIVE_STATUSES);
            })->count(),
            'terkirim' => (clone $kpiBase)->where(function ($q) {
                $q->whereIn('status', DeliveryOrder::DELIVERED_STATUSES)
                  ->orWhereHas('suratJalan', function ($sjQ) {
                      $sjQ->whereIn('surat_jalans.status', SuratJalan::ACTIVE_STATUSES);
                  });
            })->count(),
            'diretur' => (clone $kpiBase)->where(function ($q) {
                $q->whereNotNull('returned_at')->orWhereIn('status', ['returned', 'closed', 'reject']);
            })->count(),
        ];

        // Query utama dengan eager loading lengkap
        $query = DeliveryOrder::with([
            'cabang',
            'warehouse',
            'salesOrders.customer',
            'deliveryOrderItem.product.uom',
            'suratJalan',
            'createdBy',
        ])->latest('id');

        if ($cabangId) {
            $query->where('cabang_id', $cabangId);
        }
        if ($warehouseId) {
            $query->where('warehouse_id', $warehouseId);
        }

        // Filter tab
        if ($tab === 'menunggu_gudang') {
            $query->whereIn('status', ['draft', 'request_stock', 'request_approve']);
        } elseif ($tab === 'siap_dicek') {
            $query->where('status', 'approved')->whereNull('returned_at');
        } elseif ($tab === 'siap_sj') {
            $query->where('status', 'confirmed')->whereNull('returned_at')->whereDoesntHave('suratJalan', function ($q) {
                $q->whereIn('surat_jalans.status', SuratJalan::ACTIVE_STATUSES);
            });
        } elseif ($tab === 'terkirim') {
            $query->where(function ($q) {
                $q->whereIn('status', DeliveryOrder::DELIVERED_STATUSES)
                  ->orWhereHas('suratJalan', function ($sjQ) {
                      $sjQ->whereIn('surat_jalans.status', SuratJalan::ACTIVE_STATUSES);
                  });
            });
        } elseif ($tab === 'diretur') {
            $query->where(function ($q) {
                $q->whereNotNull('returned_at')->orWhereIn('status', ['returned', 'closed', 'reject']);
            });
        }

        // Pencarian multi-kolom
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('do_number', 'like', "%{$search}%")
                  ->orWhere('notes', 'like', "%{$search}%")
                  ->orWhereHas('salesOrders', function ($soQ) use ($search) {
                      $soQ->where('so_number', 'like', "%{$search}%")
                          ->orWhereHas('customer', function ($cQ) use ($search) {
                              $cQ->where('name', 'like', "%{$search}%")
                                 ->orWhere('code', 'like', "%{$search}%");
                          });
                  })
                  ->orWhereHas('warehouse', function ($wQ) use ($search) {
                      $wQ->where('name', 'like', "%{$search}%")
                         ->orWhere('kode', 'like', "%{$search}%");
                  });
            });
        }

        $deliveryOrders = $query->paginate(15)->withQueryString();
        $cabangs = Cabang::where('status', true)->get();
        $warehouses = Warehouse::where('status', true)->get();

        return view('penjualan.do.index', compact(
            'deliveryOrders',
            'counts',
            'tab',
            'search',
            'cabangs',
            'warehouses',
            'cabangId',
            'warehouseId'
        ));
    }

    /**
     * Tampilan Form Buat DO Multi-Gudang (Mockup E4_DO-Gudang.html).
     */
    public function create(Request $request): View|RedirectResponse
    {
        $soId = $request->query('so_id');
        if (! $soId) {
            return redirect()->route('penjualan.so.index')
                ->with('error', 'Silakan pilih Sales Order terlebih dahulu untuk membuat Delivery Order.');
        }

        $saleOrder = SaleOrder::with(['customer', 'cabang', 'saleOrderItem.product.uom'])
            ->findOrFail($soId);

        $user = Auth::user();
        if ($user && ! $user->canAccessCabang($saleOrder->cabang_id)) {
            return redirect()->route('penjualan.so.index')
                ->with('error', 'Anda tidak memiliki akses ke cabang Sales Order ini.');
        }

        if (! in_array($saleOrder->status, SaleOrder::DELIVERABLE_STATUSES, true)) {
            return redirect()->route('penjualan.so.show', $saleOrder->id)
                ->with('error', 'Delivery Order hanya dapat dibuat untuk Sales Order yang telah disetujui (Approved). Status SO saat ini: ' . SaleOrder::statusLabel($saleOrder->status) . '.');
        }

        if ($saleOrder->isCod() && ! $saleOrder->isCashierApproved()) {
            return redirect()->route('penjualan.so.show', $saleOrder->id)
                ->with('error', "Sales Order {$saleOrder->so_number} memiliki tipe pembayaran COD dan belum disetujui/diverifikasi oleh Kasir.");
        }

        // Ambil data progres pengiriman per item SO
        $progress = $this->deliveryProgressService->forSaleOrder($saleOrder);
        if (($progress['totals']['available'] ?? 0) <= 0) {
            return redirect()->route('penjualan.so.show', $saleOrder->id)
                ->with('error', "Sales Order {$saleOrder->so_number} tidak memiliki sisa kuantitas yang dapat dikirim (seluruhnya sudah terkirim atau sudah dialokasikan ke Delivery Order lain).");
        }

        $itemProgress = $progress['items'];

        $pendingItems = [];
        $completedItems = [];

        foreach ($saleOrder->saleOrderItem as $item) {
            $itemId = $item->id;
            $prog = $itemProgress[$itemId] ?? null;
            $available = $prog ? (float) $prog['available'] : (float) $item->quantity;
            $ordered = $prog ? (float) $prog['ordered'] : (float) $item->quantity;

            if ($available <= 0) {
                $completedItems[] = [
                    'item' => $item,
                    'ordered' => $ordered,
                ];
                continue;
            }

            // Cari seluruh gudang di cabang ini (atau seluruh gudang) yang memiliki stok bebas > 0
            $warehouseStocks = InventoryStock::query()
                ->with('warehouse')
                ->where('product_id', $item->product_id)
                ->whereRaw('(qty_available - qty_reserved) > 0')
                ->whereHas('warehouse', fn ($w) => self::activeWarehouse($w))
                ->when($saleOrder->cabang_id, function ($q) use ($saleOrder) {
                    $q->whereHas('warehouse', fn ($w) => $w->where('cabang_id', $saleOrder->cabang_id));
                })
                ->get()
                ->map(function ($stock) {
                    return [
                        'warehouse_id' => $stock->warehouse_id,
                        'warehouse_name' => $stock->warehouse?->name ?? 'Gudang #' . $stock->warehouse_id,
                        'warehouse_code' => $stock->warehouse?->code ?? '-',
                        'free_stock' => max(0, (float) ($stock->qty_available - $stock->qty_reserved)),
                    ];
                });

            // Fallback jika tidak ada di cabang sama, tampilkan gudang mana pun yang berstok
            if ($warehouseStocks->isEmpty()) {
                $warehouseStocks = InventoryStock::query()
                    ->with('warehouse')
                    ->where('product_id', $item->product_id)
                    ->whereRaw('(qty_available - qty_reserved) > 0')
                    ->whereHas('warehouse', fn ($w) => self::activeWarehouse($w))
                    ->get()
                    ->map(function ($stock) {
                        return [
                            'warehouse_id' => $stock->warehouse_id,
                            'warehouse_name' => $stock->warehouse?->name ?? 'Gudang #' . $stock->warehouse_id,
                            'warehouse_code' => $stock->warehouse?->code ?? '-',
                            'free_stock' => max(0, (float) ($stock->qty_available - $stock->qty_reserved)),
                        ];
                    });
            }

            $pendingItems[] = [
                'item' => $item,
                'available' => $available,
                'ordered' => $ordered,
                'warehouses' => $warehouseStocks,
            ];
        }

        return view('penjualan.do.create', [
            'saleOrder' => $saleOrder,
            'pendingItems' => $pendingItems,
            'completedItems' => $completedItems,
        ]);
    }

    /**
     * Simpan DO Multi-Gudang & Jalankan Pemisahan Otomatis (Splitter).
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'sale_order_id' => 'required|exists:sale_orders,id',
            'items' => 'required|array|min:1',
            'items.*.item_id' => 'required|exists:sale_order_items,id',
            'items.*.product_id' => 'required|exists:products,id',
            // Barang tanpa stok bebas tidak punya kolom gudang di form: dilewati, barang lain tetap dibuatkan DO (feedback tester #9)
            'items.*.warehouses' => 'nullable|array',
            'items.*.warehouses.*' => 'nullable|numeric|min:0',
        ], [
            'items.*.warehouses.*.numeric' => 'Qty kirim per gudang harus berupa angka.',
            'items.*.warehouses.*.min' => 'Qty kirim per gudang tidak boleh minus.',
        ]);

        $saleOrder = SaleOrder::findOrFail($request->input('sale_order_id'));

        $user = Auth::user();
        if ($user && ! $user->canAccessCabang($saleOrder->cabang_id)) {
            return redirect()->route('penjualan.so.index')
                ->with('error', 'Anda tidak memiliki akses ke cabang Sales Order ini.');
        }

        if (! in_array($saleOrder->status, SaleOrder::DELIVERABLE_STATUSES, true)) {
            return redirect()->route('penjualan.so.show', $saleOrder->id)
                ->with('error', 'Delivery Order hanya dapat dibuat untuk Sales Order yang telah disetujui (Approved). Status SO saat ini: ' . SaleOrder::statusLabel($saleOrder->status) . '.');
        }

        if ($saleOrder->isCod() && ! $saleOrder->isCashierApproved()) {
            return redirect()->route('penjualan.so.show', $saleOrder->id)
                ->with('error', "Sales Order {$saleOrder->so_number} memiliki tipe pembayaran COD dan belum disetujui/diverifikasi oleh Kasir.");
        }

        $progress = $this->deliveryProgressService->forSaleOrder($saleOrder);
        if (($progress['totals']['available'] ?? 0) <= 0) {
            return redirect()->route('penjualan.so.show', $saleOrder->id)
                ->with('error', "Sales Order {$saleOrder->so_number} tidak memiliki sisa kuantitas yang dapat dikirim (seluruhnya sudah terkirim atau sudah dialokasikan ke Delivery Order lain).");
        }

        // Hitung total kuantitas yang dialokasikan ke gudang dan validasi batas kuantitas per item
        $totalAllocatedQty = 0;
        $itemsPayload = $request->input('items');
        $itemProgress = $progress['items'] ?? [];

        foreach ($itemsPayload as $itemData) {
            $itemId = (int) $itemData['item_id'];
            $itemAllocated = 0;
            foreach (($itemData['warehouses'] ?? []) as $whId => $qty) {
                $itemAllocated += (float) $qty;
                $totalAllocatedQty += (float) $qty;
            }

            if ($itemAllocated > 0) {
                $maxAvailable = isset($itemProgress[$itemId]) ? (float) $itemProgress[$itemId]['available'] : 0.0;
                if ($itemAllocated > ($maxAvailable + 0.0001)) {
                    return redirect()->back()
                        ->withInput()
                        ->with('error', "Kuantitas alokasi untuk item SO #{$itemId} ({$itemAllocated}) melebihi sisa kuantitas yang tersedia ({$maxAvailable}).");
                }
            }
        }

        if ($totalAllocatedQty <= 0) {
            return redirect()->back()
                ->withInput()
                ->with('error', 'Kuantitas kirim harus lebih besar dari 0 pada minimal satu gudang.');
        }

        // Laporan operasional 8 Des 2026: stok gudang yang bukan milik usaha ini (data migrasi) ikut terpakai. Gudang nonaktif / karantina ditolak.
        $usedWarehouseIds = collect($itemsPayload)->flatMap(fn ($row) => collect($row['warehouses'] ?? [])->filter(fn ($qty) => (float) $qty > 0)->keys())
            ->map(fn ($id) => (int) $id)->unique()->values();
        $blockedWarehouses = Warehouse::query()->whereIn('id', $usedWarehouseIds)
            ->where(fn ($w) => $w->where('status', '!=', 1)->orWhereNull('status')->orWhere('is_quarantine', true))->pluck('name');
        $missingWarehouses = $usedWarehouseIds->count() - Warehouse::query()->whereIn('id', $usedWarehouseIds)->count();
        if ($blockedWarehouses->isNotEmpty() || $missingWarehouses > 0) {
            return redirect()->back()->withInput()->with('error', 'Gudang sumber '.($blockedWarehouses->implode(', ') ?: 'yang dipilih')
                .' tidak aktif atau tidak ditemukan, jadi tidak boleh dipakai untuk DO. Solusi: pilih gudang aktif milik cabang SO; bila gudang itu memang dipakai, aktifkan dulu di Master Gudang.');
        }

        // Tunda efek stok otomatis (kunci stok) di observer selama pembuatan & splitting
        DeliveryOrderObserver::$deferStockDeduction = true;

        try {
            $createdOrders = DB::transaction(function () use ($saleOrder, $itemsPayload) {
                // Dua "Buat DO" bersamaan tidak boleh melebihi sisa qty SO: kunci SO lalu hitung ulang sisa (audit 24 Des 2026).
                SaleOrder::whereKey($saleOrder->getKey())->lockForUpdate()->first();
                $fresh = $this->deliveryProgressService->forSaleOrder($saleOrder->fresh());
                foreach ($itemsPayload as $row) {
                    $want = collect($row['warehouses'] ?? [])->sum(fn ($q) => (float) $q);
                    $left = (float) ($fresh['items'][(int) $row['item_id']]['available'] ?? 0);
                    if ($want > $left + 0.0001) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'items' => "Sisa kuantitas item SO #{$row['item_id']} tinggal {$left}, kemungkinan baru saja dipakai DO lain. Muat ulang halaman lalu buat DO dengan sisa yang ada.",
                        ]);
                    }
                }

                // Temukan gudang pertama yang memiliki alokasi
                $firstWarehouseId = null;
                foreach ($itemsPayload as $itemData) {
                    foreach (($itemData['warehouses'] ?? []) as $whId => $qty) {
                        if ((float) $qty > 0) {
                            $firstWarehouseId = (int) $whId;
                            break 2;
                        }
                    }
                }

                $doNumber = $this->deliveryOrderService->generateDoNumber($firstWarehouseId);

                $deliveryOrder = DeliveryOrder::create([
                    'do_number' => $doNumber,
                    'delivery_date' => now(),
                    'warehouse_id' => $firstWarehouseId,
                    'cabang_id' => $saleOrder->cabang_id,
                    'status' => 'draft',
                    'created_by' => Auth::id(),
                ]);

                // Hubungkan relasi pivot SO
                $deliveryOrder->salesOrders()->sync([$saleOrder->id]);

                // Simpan items dan sumber gudang
                foreach ($itemsPayload as $itemData) {
                    $totalItemQty = 0;
                    foreach (($itemData['warehouses'] ?? []) as $qty) {
                        $totalItemQty += (float) $qty;
                    }

                    if ($totalItemQty <= 0) {
                        continue;
                    }

                    $doi = DeliveryOrderItem::create([
                        'delivery_order_id' => $deliveryOrder->id,
                        'sale_order_item_id' => $itemData['item_id'],
                        // Barang selalu dari baris SO, bukan dari isian browser (audit 24 Des 2026)
                        'product_id' => $saleOrder->saleOrderItem()->whereKey($itemData['item_id'])->value('product_id') ?? $itemData['product_id'],
                        'quantity' => $totalItemQty,
                    ]);

                    foreach (($itemData['warehouses'] ?? []) as $whId => $qty) {
                        $qtyFloat = (float) $qty;
                        if ($qtyFloat > 0) {
                            DeliveryOrderItemWarehouseSource::create([
                                'delivery_order_item_id' => $doi->id,
                                'warehouse_id' => (int) $whId,
                                'quantity' => $qtyFloat,
                            ]);
                        }
                    }
                }

                // Bersihkan baris sumber gudang bernilai kosong jika ada
                DeliveryOrderItemWarehouseSource::query()
                    ->whereIn('delivery_order_item_id', $deliveryOrder->deliveryOrderItem()->pluck('id'))
                    ->where(fn ($q) => $q->whereNull('quantity')->orWhere('quantity', '<=', 0))
                    ->delete();

                // Jalankan pemecahan DO otomatis per gudang
                $orders = $this->deliveryOrderSplitter->splitByWarehouse($deliveryOrder);

                // Finalisasi tiap DO (kunci stok bebas, buat Warehouse Confirmation, dan majukan status)
                foreach ($orders as $order) {
                    app(DeliveryOrderObserver::class)->createStockMovementsForDeliveryOrder($order, force: true);
                    $this->deliveryOrderService->createWarehouseConfirmationsForDeliveryOrder($order);
                    $this->deliveryOrderService->updateStatus(
                        deliveryOrder: $order,
                        status: 'request_stock',
                        comments: 'DO otomatis dibuat per gudang dari SO ' . $saleOrder->so_number
                    );
                }

                return $orders;
            });
        } finally {
            DeliveryOrderObserver::$deferStockDeduction = false;
        }

        $orderNumbers = collect($createdOrders)->pluck('do_number')->implode(', ');
        $msg = count($createdOrders) > 1
            ? "Pengiriman berhasil dipisah ke " . count($createdOrders) . " gudang berbeda: {$orderNumbers}."
            : "Perintah Kirim {$orderNumbers} berhasil diterbitkan.";

        return redirect()->route('penjualan.so.show', $saleOrder->id)->with('success', $msg);
    }

    /**
     * Menampilkan detail Perintah Kirim (Delivery Order / DO).
     */
    public function show(DeliveryOrder $deliveryOrder): View
    {
        $deliveryOrder->loadMissing([
            'cabang',
            'warehouse',
            'salesOrders.customer',
            'salesOrders.saleOrderItem',
            'deliveryOrderItem.product.uom',
            'deliveryOrderItem.warehouseSources.warehouse',
            'deliveryOrderItem.itemCheck.checker',
            'suratJalan.cabang',
            'suratJalan.deliverySchedules.driver',
            'suratJalan.deliverySchedules.vehicle',
            'replacementFor',
            'replacements',
            'createdBy',
        ]);

        $canCreateSj = $deliveryOrder->status === 'confirmed'
            && empty($deliveryOrder->returned_at)
            && ! $deliveryOrder->hasIssuedSuratJalan();

        $isCancellable = empty($deliveryOrder->returned_at)
            && ! in_array($deliveryOrder->status, ['closed', 'returned', 'sent', 'received', 'completed'], true)
            && ! $deliveryOrder->hasIssuedSuratJalan()
            && ! $deliveryOrder->isCheckerConfirmed();
        // Ko Handy #4: Sales/pembuat/atasan/Super Admin MENGAJUKAN; Gudang/Manager/Super Admin MENGHAPUS.
        $canRequestCancel = $isCancellable && $this->canRequestDoCancel($deliveryOrder) && empty($deliveryOrder->cancel_requested_at);
        $canCancel = $isCancellable && $this->canExecuteDoCancel();

        $canConfirmStock = $this->canRespond('gudang.kiriman.confirm')
            && in_array($deliveryOrder->status, ['request_stock', 'request_approve'], true)
            && empty($deliveryOrder->returned_at);
        $canSend = $this->canRespond('penjualan.do.send')
            && in_array($deliveryOrder->status, ['approved', 'confirmed', 'partial', 'delivery_failed'], true)
            && empty($deliveryOrder->returned_at)
            && (! DeliveryOrderTransitions::requiresSuratJalan() || $deliveryOrder->hasIssuedSuratJalan());

        return view('penjualan.do.show', compact('deliveryOrder', 'canCreateSj', 'canCancel', 'canRequestCancel', 'canConfirmStock', 'canSend'));
    }

    /**
     * Cetak dokumen PDF Delivery Order / Perintah Pengeluaran Barang.
     */
    public function pdf(DeliveryOrder $deliveryOrder)
    {
        $deliveryOrder->loadMissing([
            'cabang',
            'warehouse',
            'salesOrders.customer',
            'deliveryOrderItem.product.uom',
            'deliveryOrderItem.itemCheck.checker',
            'createdBy',
        ]);

        $pdf = Pdf::loadView('pdf.delivery-order', [
            'deliveryOrder' => $deliveryOrder,
            'doc' => app(\App\Services\DocumentPrintBuilder::class)->deliveryOrder($deliveryOrder),
            'so' => $deliveryOrder->salesOrders->first(),
            'customer' => $deliveryOrder->salesOrders->first()?->customer,
        ])->setPaper('a4', 'portrait');

        return $pdf->stream("Perintah_Kirim_{$deliveryOrder->do_number}.pdf");
    }

    /** Gudang yang boleh menjadi sumber DO: aktif dan bukan karantina. */
    private static function activeWarehouse($query)
    {
        return $query->where('status', 1)->where(fn ($q) => $q->where('is_quarantine', false)->orWhereNull('is_quarantine'));
    }

    /**
     * Batalkan Perintah Kirim yang belum diterbitkan Surat Jalan dan kembalikan stok.
     */
    public function cancel(DeliveryOrder $deliveryOrder, Request $request): RedirectResponse
    {
        if (! $this->canExecuteDoCancel()) {
            return redirect()->back()->with('error', 'Hanya Gudang, Manager, atau Super Admin yang dapat menghapus/membatalkan Perintah Kirim.');
        }

        if ($deliveryOrder->hasIssuedSuratJalan()) {
            return redirect()->back()->with('error', "Perintah Kirim {$deliveryOrder->do_number} tidak dapat dibatalkan karena sudah memiliki Surat Jalan aktif.");
        }

        if (in_array($deliveryOrder->status, ['closed', 'returned', 'sent', 'received', 'completed'], true)) {
            return redirect()->back()->with('error', "Perintah Kirim dengan status '{$deliveryOrder->status}' tidak dapat dibatalkan.");
        }

        if ($deliveryOrder->isCheckerConfirmed()) {
            return redirect()->back()->with('error', "Perintah Kirim {$deliveryOrder->do_number} tidak dapat dibatalkan karena barangnya sudah dikonfirmasi checker. "
                .'Solusi: terbitkan Surat Jalan dan kirim seperti biasa; bila customer membatalkan setelah barang keluar, proses lewat Retur Penjualan.');
        }

        $reason = $request->input('reason', 'Dibatalkan oleh staf.');

        $this->deliveryOrderService->cancelUnshipped($deliveryOrder, $reason);

        return redirect()->route('penjualan.do.index')
            ->with('success', "Perintah Kirim {$deliveryOrder->do_number} berhasil dibatalkan. Alokasi stok persediaan telah dikembalikan.");
    }

    /**
     * Gudang mengonfirmasi stok DO: Menunggu Konfirmasi Stok → Siap dicek & dikirim.
     */
    public function confirmStock(DeliveryOrder $deliveryOrder): RedirectResponse
    {
        abort_unless($this->canRespond('gudang.kiriman.confirm'), 403);
        if ($denial = \App\Support\HpWarehouse::deliveryOrderDenial(Auth::user(), $deliveryOrder)) {
            return back()->with('error', $denial);
        }

        try {
            $this->deliveryOrderService->confirmStock($deliveryOrder);
        } catch (DeliveryOrderTransitionException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Stok {$deliveryOrder->do_number} dikonfirmasi. Barang siap dicek checker di Gudang → Siapkan & Kirim.");
    }

    /**
     * Kirim: barang berangkat dari gudang (status Dikirim, stok fisik berkurang). Wajib Surat Jalan terbit bila konfigurasi mengharuskan.
     */
    public function send(DeliveryOrder $deliveryOrder): RedirectResponse
    {
        abort_unless($this->canRespond('penjualan.do.send'), 403);
        if ($denial = \App\Support\HpWarehouse::deliveryOrderDenial(Auth::user(), $deliveryOrder)) {
            return back()->with('error', $denial);
        }

        try {
            app(DeliveryOrderTransitions::class)->to($deliveryOrder, 'sent', ['source' => 'blade']);
        } catch (DeliveryOrderTransitionException $e) {
            return back()->with('error', $e->getMessage());
        }

        // Flag strict_dispatch hidup: log ditulis observer. Mati: tanpa ini pengiriman tidak berjejak.
        if (! DeliveryOrderTransitions::enabled()) {
            $this->deliveryOrderService->createLog($deliveryOrder->id, 'sent', 'Dikirim dari halaman DO', 'dispatched');
        }

        return back()->with('success', "Perintah Kirim {$deliveryOrder->do_number} berstatus Dikirim. Stok gudang sudah dikurangi.");
    }

    /** Sama dengan DeliveryOrderActions::can() di Filament, ditambah peran Checker. */
    /** Boleh MENGAJUKAN pembatalan DO: pembuat DO, Sales / Sales Manager, atau Super Admin/Owner. */
    private function canRequestDoCancel(DeliveryOrder $deliveryOrder): bool
    {
        $user = Auth::user();
        if (! $user) {
            return false;
        }

        return MenuAccess::isSuper($user)
            || (int) $deliveryOrder->created_by === (int) $user->getKey()
            || (bool) array_intersect(MenuAccess::codesFor($user), ['SLS', 'SM'])
            || $user->hasRole(['Owner', 'Manager']);
    }

    /** Boleh MENGHAPUS/membatalkan DO: Gudang (GDG), Manager, atau Super Admin/Owner. */
    private function canExecuteDoCancel(): bool
    {
        $user = Auth::user();
        if (! $user) {
            return false;
        }

        return MenuAccess::isSuper($user)
            || (bool) array_intersect(MenuAccess::codesFor($user), ['GDG'])
            || $user->hasRole(['Sales Manager', 'Inventory Manager', 'Owner', 'Manager'])
            || $user->can('response delivery order');
    }

    /**
     * Mengajukan pembatalan DO (Sales). Tidak mengubah stok; hanya menandai permintaan agar
     * Gudang/Manager menindaklanjuti dengan pembatalan sebenarnya (Ko Handy #4).
     */
    public function requestCancel(DeliveryOrder $deliveryOrder, Request $request): RedirectResponse
    {
        if (! $this->canRequestDoCancel($deliveryOrder)) {
            return redirect()->back()->with('error', 'Anda tidak berwenang mengajukan pembatalan Perintah Kirim ini.');
        }
        if ($deliveryOrder->hasIssuedSuratJalan()) {
            return redirect()->back()->with('error', "Perintah Kirim {$deliveryOrder->do_number} sudah punya Surat Jalan aktif, tidak dapat diajukan batal.");
        }
        if (in_array($deliveryOrder->status, ['closed', 'returned', 'sent', 'received', 'completed'], true)) {
            return redirect()->back()->with('error', "Perintah Kirim berstatus '{$deliveryOrder->status}' tidak dapat diajukan batal.");
        }
        if ($deliveryOrder->isCheckerConfirmed()) {
            return redirect()->back()->with('error', "Perintah Kirim {$deliveryOrder->do_number} sudah dikonfirmasi checker, tidak dapat diajukan batal. Solusi: kirim sesuai DO, lalu proses Retur Penjualan bila customer membatalkan.");
        }
        if ($deliveryOrder->cancel_requested_at) {
            return redirect()->back()->with('error', "Pembatalan Perintah Kirim {$deliveryOrder->do_number} sudah diajukan sebelumnya dan menunggu Gudang.");
        }

        $validated = $request->validate(
            ['reason' => 'required|string|min:5|max:500'],
            ['reason.required' => 'Alasan pengajuan pembatalan wajib diisi.', 'reason.min' => 'Alasan minimal 5 karakter.']
        );

        $deliveryOrder->update([
            'cancel_requested_at' => now(),
            'cancel_requested_by' => Auth::id(),
            'cancel_request_reason' => $validated['reason'],
        ]);

        return redirect()->route('penjualan.do.show', $deliveryOrder->id)->with('success',
            "Pengajuan pembatalan Perintah Kirim {$deliveryOrder->do_number} terkirim. Menunggu Gudang/Manager menghapus DO ini.");
    }

    /** $accessKey: centang di Peran & Hak Akses yang menampilkan tombolnya; tombol tampil = aksi boleh (bug 7 Des 2026). */
    private function canRespond(string $accessKey): bool
    {
        $user = Auth::user();

        return (bool) ($user?->hasRole(['Super Admin', 'Owner', 'Admin', 'Checker']) || $user?->can('response delivery order')
            || ($user && \App\Support\Access::explicitlyGranted($user, $accessKey)));
    }
}
