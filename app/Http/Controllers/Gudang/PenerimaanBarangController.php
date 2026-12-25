<?php

namespace App\Http\Controllers\Gudang;

use App\Http\Controllers\Controller;
use App\Http\Requests\Gudang\StorePurchaseReceiptRequest;
use App\Http\Requests\Gudang\UpdatePurchaseReceiptRequest;
use App\Models\Cabang;
use App\Models\Currency;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptBiaya;
use App\Models\PurchaseReceiptItem;
use App\Models\PurchaseReceiptPhoto;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\QualityControl;
use App\Models\Rak;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PurchaseReceiptService;
use App\Services\PurchaseReturnService;
use App\Services\QualityControlService;
use App\Support\OrderRequestQuantityLock;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PenerimaanBarangController extends Controller
{
    protected PurchaseReceiptService $receiptService;

    public function __construct(PurchaseReceiptService $receiptService)
    {
        $this->receiptService = $receiptService;
    }

    /**
     * Menampilkan daftar penerimaan barang (Goods Receipt / GRN).
     */
    public function index(Request $request): View
    {
        $status = $request->query('status', 'all');
        $search = $request->query('q');
        $warehouseId = $request->query('warehouse_id');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $baseQuery = PurchaseReceipt::with([
            'purchaseOrder.supplier',
            'receivedBy',
            'purchaseReceiptItem.product',
            'purchaseReceiptItem.warehouse',
        ])->latest('receipt_date')->latest('id');

        // Counters untuk KPI
        $kpiQuery = PurchaseReceipt::query();
        $counts = [
            'total' => (clone $kpiQuery)->count(),
            'draft' => (clone $kpiQuery)->where('status', 'draft')->count(),
            'partial' => (clone $kpiQuery)->where('status', 'partial')->count(),
            'completed' => (clone $kpiQuery)->where('status', 'completed')->count(),
            'this_month' => (clone $kpiQuery)->whereMonth('receipt_date', now()->month)
                                            ->whereYear('receipt_date', now()->year)
                                            ->count(),
        ];

        $query = clone $baseQuery;

        if ($status !== 'all' && in_array($status, ['draft', 'partial', 'completed'])) {
            $query->where('status', $status);
        }

        if ($warehouseId) {
            $query->whereHas('purchaseReceiptItem', function ($q) use ($warehouseId) {
                $q->where('warehouse_id', $warehouseId);
            });
        }

        if ($startDate) {
            $query->whereDate('receipt_date', '>=', $startDate);
        }

        if ($endDate) {
            $query->whereDate('receipt_date', '<=', $endDate);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('receipt_number', 'like', "%{$search}%")
                  ->orWhere('notes', 'like', "%{$search}%")
                  ->orWhereHas('purchaseOrder', function ($poQuery) use ($search) {
                      $poQuery->where('po_number', 'like', "%{$search}%")
                              ->orWhereHas('supplier', function ($supQuery) use ($search) {
                                  $supQuery->where('name', 'like', "%{$search}%");
                              });
                  });
            });
        }

        $receipts = $query->paginate(15)->withQueryString();
        $warehouses = Warehouse::where('status', 1)->orderBy('name')->get();

        return view('gudang.penerimaan.index', compact(
            'receipts',
            'counts',
            'status',
            'search',
            'warehouseId',
            'startDate',
            'endDate',
            'warehouses'
        ));
    }

    /**
     * Menampilkan form pembuatan penerimaan barang baru.
     */
    public function create(Request $request): View
    {
        $selectedPoId = $request->query('purchase_order_id') ?? $request->query('po_id');
        $user = Auth::user();

        // PO yang siap diterima: status approved atau partially_received
        $purchaseOrders = PurchaseOrder::with(['supplier', 'warehouse', 'currency'])
            ->whereIn('status', ['approved', 'partially_received'])
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        // Gudang tujuan PO harus selalu bisa dipilih walau sudah dinonaktifkan; kalau tidak, dropdown tampil kosong.
        $warehouses = Warehouse::where('status', 1)
            ->orWhereIn('id', $purchaseOrders->pluck('warehouse_id')->filter()->push($selectedPoId ? PurchaseOrder::whereKey($selectedPoId)->value('warehouse_id') : null)->filter())
            ->orderBy('name')->get();
        $users = User::orderBy('name')->limit(100)->get();
        $currencies = Currency::orderBy('name')->get();

        $selectedPo = null;
        $poItemsData = [];

        if ($selectedPoId) {
            $selectedPo = PurchaseOrder::with([
                'supplier',
                'warehouse',
                'currency',
                'purchaseOrderItem.product.unit',
            ])->find($selectedPoId);

            if ($selectedPo) {
                foreach ($selectedPo->purchaseOrderItem as $item) {
                    $limit = OrderRequestQuantityLock::purchaseOrderItemReceiptLimit((int) $item->id);
                    if ($limit['remaining_received'] > 0) {
                        $poItemsData[] = [
                            'purchase_order_item_id' => $item->id,
                            'product_id' => $item->product_id,
                            'product_name' => $item->product->name ?? 'Produk #' . $item->product_id,
                            'product_sku' => $item->product->sku ?? '-',
                            'unit_name' => $item->product->unit->name ?? 'Pcs',
                            'ordered_qty' => (float) $item->quantity,
                            'received_qty' => (float) $limit['received_quantity'],
                            'accepted_qty' => (float) $limit['accepted_quantity'],
                            'remaining_received' => (float) $limit['remaining_received'],
                            'remaining_accepted' => (float) $limit['remaining_accepted'],
                            'qty_received' => (float) $limit['remaining_received'], // default terima semua sisa
                            'qty_accepted' => (float) $limit['remaining_accepted'],
                            'qty_rejected' => 0,
                            'reason_rejected' => '',
                            'warehouse_id' => $selectedPo->warehouse_id,   // tanpa gudang tujuan PO: kosong, petugas wajib memilih
                            'rak_id' => null,
                        ];
                    }
                }
            }
        }

        return view('gudang.penerimaan.create', compact(
            'purchaseOrders',
            'warehouses',
            'users',
            'currencies',
            'selectedPo',
            'selectedPoId',
            'poItemsData'
        ));
    }

    /**
     * Menyimpan penerimaan barang baru ke basis data.
     */
    public function store(StorePurchaseReceiptRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $action = $request->input('action', 'save_draft');

        try {
            return DB::transaction(function () use ($request, $validated, $action) {
                // PO dikunci supaya dua GRN bersamaan tidak sama-sama lolos cek sisa qty PO.
                $purchaseOrder = PurchaseOrder::lockForUpdate()->findOrFail($validated['purchase_order_id']);

                if (! in_array($purchaseOrder->status, ['approved', 'partially_received'], true)) {
                    throw ValidationException::withMessages([
                        'purchase_order_id' => "Penerimaan barang hanya dapat diproses untuk Purchase Order yang telah disetujui (Approved) atau diterima sebagian. Status PO {$purchaseOrder->po_number} saat ini: '{$purchaseOrder->status}'.",
                    ]);
                }

                $this->assertItemsMatchPurchaseOrder($purchaseOrder, $validated['items']);

                // Generate Nomor Penerimaan Resmi (GRN-YYYYMMDD-XXXX)
                $receiptNumber = $this->receiptService->generateReceiptNumber();

                // Format catatan dengan nomor Surat Jalan Vendor jika ada
                $fullNotes = '';
                if (!empty($validated['supplier_delivery_note_number'])) {
                    $fullNotes = "[SJ Vendor: " . trim($validated['supplier_delivery_note_number']) . "]";
                }
                if (!empty($validated['notes'])) {
                    $fullNotes = $fullNotes ? $fullNotes . "\n" . trim($validated['notes']) : trim($validated['notes']);
                }

                $isDirectConfirm = ($action === 'save_and_confirm');
                $receiptStatus = $isDirectConfirm ? 'completed' : 'draft';

                $currencyId = $validated['currency_id']
                    ?? $purchaseOrder->purchaseOrderCurrency->first()?->currency_id
                    ?? $purchaseOrder->purchaseOrderItem->first()?->currency_id
                    ?? Currency::where('code', 'IDR')->value('id')
                    ?? 1;

                $cabangId = Cabang::resolveId(
                    $validated['cabang_id'] ?? null,
                    $purchaseOrder->cabang_id,
                    Auth::user()?->cabang_id,
                );
                if (! $cabangId) {
                    throw ValidationException::withMessages([
                        'cabang_id' => 'Cabang penerimaan tidak ditemukan. Pastikan Purchase Order memiliki cabang atau akun Anda terhubung ke cabang yang aktif.',
                    ]);
                }

                $purchaseReceipt = PurchaseReceipt::create([
                    'receipt_number' => $receiptNumber,
                    'purchase_order_id' => $purchaseOrder->id,
                    'receipt_date' => $validated['receipt_date'],
                    'received_by' => $validated['received_by'] ?? Auth::id() ?? 1,
                    'notes' => $fullNotes ?: null,
                    'warehouse_override_reason' => $this->warehouseOverrideReason($purchaseOrder->warehouse_id, $validated),
                    'currency_id' => $currencyId,
                    'other_cost' => 0,
                    'status' => $receiptStatus,
                    'cabang_id' => $cabangId,
                ]);

                // Simpan item-item penerimaan
                foreach ($validated['items'] as $itemData) {
                    $qtyReceived = (float) $itemData['qty_received'];
                    $qtyAccepted = isset($itemData['qty_accepted']) ? (float) $itemData['qty_accepted'] : $qtyReceived;
                    $qtyRejected = isset($itemData['qty_rejected']) ? (float) $itemData['qty_rejected'] : 0;

                    PurchaseReceiptItem::create([
                        'purchase_receipt_id' => $purchaseReceipt->id,
                        'purchase_order_item_id' => $itemData['purchase_order_item_id'],
                        'product_id' => $itemData['product_id'],
                        'qty_received' => $qtyReceived,
                        'qty_accepted' => $qtyAccepted,
                        'qty_rejected' => $qtyRejected,
                        'reason_rejected' => $qtyRejected > 0 ? ($itemData['reason_rejected'] ?? null) : null,
                        'warehouse_id' => $itemData['warehouse_id'],
                        'rak_id' => $itemData['rak_id'] ?? null,
                        'status' => $isDirectConfirm ? 'completed' : 'pending',
                    ]);
                }

                // Simpan lampiran foto surat jalan/barang fisik
                if ($request->hasFile('photos')) {
                    foreach ($request->file('photos') as $photoFile) {
                        if ($photoFile && $photoFile->isValid()) {
                            $path = $photoFile->store('purchase_receipt_photos', 'public');
                            PurchaseReceiptPhoto::create([
                                'purchase_receipt_id' => $purchaseReceipt->id,
                                'photo_url' => $path,
                            ]);
                        }
                    }
                }

                // Simpan biaya tambahan penerimaan jika ada
                if (!empty($validated['biayas'])) {
                    foreach ($validated['biayas'] as $biaya) {
                        PurchaseReceiptBiaya::create([
                            'purchase_receipt_id' => $purchaseReceipt->id,
                            'nama_biaya' => $biaya['nama_biaya'],
                            'total' => (float) $biaya['total'],
                            'coa_id' => $biaya['coa_id'] ?? null,
                            'currency_id' => $purchaseReceipt->currency_id,
                            'untuk_pembelian' => 0,
                            'masuk_invoice' => 0,
                        ]);
                    }
                }

                // Jika langsung konfirmasi & masuk stok
                if ($isDirectConfirm) {
                    $this->receiptService->postPurchaseReceipt($purchaseReceipt);
                    $this->handleReceivingQcAndAutoReturn($purchaseReceipt);
                    $purchaseOrder->syncReceiptFulfillmentStatus(Auth::id());
                }

                $message = $isDirectConfirm
                    ? "Penerimaan barang {$receiptNumber} berhasil disimpan dan stok gudang telah resmi diperbarui."
                    : "Draf penerimaan barang {$receiptNumber} berhasil disimpan.";

                return redirect()->route('gudang.penerimaan.show', $purchaseReceipt)
                    ->with('success', $message);
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('PenerimaanBarangController@store failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return back()->withInput()->with('error', 'Gagal menyimpan penerimaan barang: ' . $e->getMessage());
        }
    }

    /**
     * Menampilkan detail lengkap penerimaan barang (show view).
     */
    public function show(PurchaseReceipt $penerimaan): View
    {
        $penerimaan->load([
            'purchaseOrder.supplier',
            'purchaseOrder.warehouse',
            'purchaseOrder.currency',
            'receivedBy',
            'cabang',
            'purchaseReceiptItem.product.unit',
            'purchaseReceiptItem.warehouse',
            'purchaseReceiptItem.rak',
            'purchaseReceiptItem.purchaseOrderItem',
            'purchaseReceiptPhoto',
            'purchaseReceiptBiaya.coa',
            'journalEntries.coa',
        ]);

        return view('gudang.penerimaan.show', [
            'receipt' => $penerimaan,
        ]);
    }

    /**
     * Menampilkan formulir edit penerimaan barang (khusus status draft).
     */
    public function edit(PurchaseReceipt $penerimaan): View|RedirectResponse
    {
        if ($penerimaan->status !== 'draft') {
            return redirect()->route('gudang.penerimaan.show', $penerimaan)
                ->with('error', "Penerimaan barang dengan status '{$penerimaan->status}' tidak dapat diedit karena sudah diverifikasi/masuk stok.");
        }

        $penerimaan->load([
            'purchaseOrder.supplier',
            'purchaseOrder.warehouse',
            'purchaseReceiptItem.product.unit',
            'purchaseReceiptItem.warehouse',
            'purchaseReceiptItem.rak',
            'purchaseReceiptItem.purchaseOrderItem',
            'purchaseReceiptPhoto',
            'purchaseReceiptBiaya',
        ]);

        // Gudang tujuan PO dan gudang yang sudah tersimpan di item harus tetap bisa dipilih walau dinonaktifkan.
        $warehouses = Warehouse::where('status', 1)
            ->orWhereIn('id', $penerimaan->purchaseReceiptItem->pluck('warehouse_id')->push($penerimaan->purchaseOrder?->warehouse_id)->filter())
            ->orderBy('name')->get();
        $users = User::orderBy('name')->limit(100)->get();

        $itemsData = $penerimaan->purchaseReceiptItem->map(function ($item) {
            $limit = OrderRequestQuantityLock::purchaseOrderItemReceiptLimit((int) $item->purchase_order_item_id, (int) $item->id);
            return [
                'id' => $item->id,
                'purchase_order_item_id' => $item->purchase_order_item_id,
                'product_id' => $item->product_id,
                'product_name' => $item->product->name ?? 'Produk #' . $item->product_id,
                'product_sku' => $item->product->sku ?? '-',
                'unit_name' => $item->product->unit->name ?? 'Pcs',
                'ordered_qty' => (float) ($item->purchaseOrderItem->quantity ?? 0),
                'remaining_received' => (float) $limit['remaining_received'],
                'qty_received' => (float) $item->qty_received,
                'qty_accepted' => (float) $item->qty_accepted,
                'qty_rejected' => (float) $item->qty_rejected,
                'reason_rejected' => $item->reason_rejected ?? '',
                'warehouse_id' => $item->warehouse_id,
                'rak_id' => $item->rak_id,
            ];
        });

        return view('gudang.penerimaan.edit', [
            'receipt' => $penerimaan,
            'warehouses' => $warehouses,
            'users' => $users,
            'itemsData' => $itemsData,
        ]);
    }

    /**
     * Memperbarui penerimaan barang (khusus status draft).
     */
    public function update(UpdatePurchaseReceiptRequest $request, PurchaseReceipt $penerimaan): RedirectResponse
    {
        if ($penerimaan->status !== 'draft') {
            return redirect()->route('gudang.penerimaan.show', $penerimaan)
                ->with('error', "Penerimaan barang dengan status '{$penerimaan->status}' tidak dapat diperbarui.");
        }

        $validated = $request->validated();
        $action = $request->input('action', 'save_draft');

        try {
            return DB::transaction(function () use ($request, $validated, $action, $penerimaan) {
                // Format catatan dengan nomor Surat Jalan Vendor jika ada
                $fullNotes = '';
                if (!empty($validated['supplier_delivery_note_number'])) {
                    $fullNotes = "[SJ Vendor: " . trim($validated['supplier_delivery_note_number']) . "]";
                }
                if (!empty($validated['notes'])) {
                    $fullNotes = $fullNotes ? $fullNotes . "\n" . trim($validated['notes']) : trim($validated['notes']);
                }

                $purchaseOrder = $penerimaan->purchase_order_id
                    ? PurchaseOrder::lockForUpdate()->find($penerimaan->purchase_order_id)
                    : null;
                if ($purchaseOrder) {
                    $this->assertItemsMatchPurchaseOrder($purchaseOrder, $validated['items'], $penerimaan->id);
                }

                $isDirectConfirm = ($action === 'save_and_confirm');
                $receiptStatus = $isDirectConfirm ? 'completed' : 'draft';

                $penerimaan->update([
                    'receipt_date' => $validated['receipt_date'],
                    'received_by' => $validated['received_by'] ?? $penerimaan->received_by,
                    'notes' => $fullNotes ?: null,
                    'warehouse_override_reason' => $this->warehouseOverrideReason($penerimaan->purchaseOrder?->warehouse_id, $validated),
                    'status' => $receiptStatus,
                ]);

                // Update atau re-create item penerimaan
                // Hapus item lama yang tidak ada di request
                $submittedItemIds = collect($validated['items'])->pluck('id')->filter()->all();
                $penerimaan->purchaseReceiptItem()->whereNotIn('id', $submittedItemIds)->delete();

                foreach ($validated['items'] as $itemData) {
                    $qtyReceived = (float) $itemData['qty_received'];
                    $qtyAccepted = isset($itemData['qty_accepted']) ? (float) $itemData['qty_accepted'] : $qtyReceived;
                    $qtyRejected = isset($itemData['qty_rejected']) ? (float) $itemData['qty_rejected'] : 0;

                    $itemPayload = [
                        'purchase_receipt_id' => $penerimaan->id,
                        'purchase_order_item_id' => $itemData['purchase_order_item_id'],
                        'product_id' => $itemData['product_id'],
                        'qty_received' => $qtyReceived,
                        'qty_accepted' => $qtyAccepted,
                        'qty_rejected' => $qtyRejected,
                        'reason_rejected' => $qtyRejected > 0 ? ($itemData['reason_rejected'] ?? null) : null,
                        'warehouse_id' => $itemData['warehouse_id'],
                        'rak_id' => $itemData['rak_id'] ?? null,
                        'status' => $isDirectConfirm ? 'completed' : 'pending',
                    ];

                    if (!empty($itemData['id'])) {
                        PurchaseReceiptItem::where('id', $itemData['id'])->update($itemPayload);
                    } else {
                        PurchaseReceiptItem::create($itemPayload);
                    }
                }

                // Tambahkan lampiran foto baru jika diunggah
                if ($request->hasFile('photos')) {
                    foreach ($request->file('photos') as $photoFile) {
                        if ($photoFile && $photoFile->isValid()) {
                            $path = $photoFile->store('purchase_receipt_photos', 'public');
                            PurchaseReceiptPhoto::create([
                                'purchase_receipt_id' => $penerimaan->id,
                                'photo_url' => $path,
                            ]);
                        }
                    }
                }

                // Jika langsung konfirmasi & masuk stok
                if ($isDirectConfirm) {
                    $this->receiptService->postPurchaseReceipt($penerimaan);
                    $this->handleReceivingQcAndAutoReturn($penerimaan);
                    if ($penerimaan->purchaseOrder) {
                        $penerimaan->purchaseOrder->syncReceiptFulfillmentStatus(Auth::id());
                    }
                }

                $message = $isDirectConfirm
                    ? "Penerimaan barang {$penerimaan->receipt_number} berhasil dikonfirmasi dan stok gudang telah resmi diperbarui."
                    : "Perubahan draf penerimaan barang {$penerimaan->receipt_number} berhasil disimpan.";

                return redirect()->route('gudang.penerimaan.show', $penerimaan)
                    ->with('success', $message);
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('PenerimaanBarangController@update failed: ' . $e->getMessage());

            return back()->withInput()->with('error', 'Gagal memperbarui penerimaan barang: ' . $e->getMessage());
        }
    }

    /**
     * Konfirmasi penerimaan draf menjadi resmi masuk stok gudang.
     */
    public function confirm(PurchaseReceipt $penerimaan): RedirectResponse
    {
        if ($penerimaan->status === 'completed') {
            return redirect()->route('gudang.penerimaan.show', $penerimaan)
                ->with('info', "Penerimaan barang ini sudah berstatus selesai/terkonfirmasi.");
        }
        // GRN yang sudah di-void tidak boleh dikonfirmasi lagi: stok & jurnal akan masuk dua kali (audit 24 Des 2026).
        if ($penerimaan->status === 'cancelled') {
            return redirect()->route('gudang.penerimaan.show', $penerimaan)
                ->with('error', "Penerimaan barang ini sudah dibatalkan (void). Buat penerimaan baru dari PO bila barang memang diterima.");
        }

        if ($penerimaan->purchaseOrder && ! in_array($penerimaan->purchaseOrder->status, ['approved', 'partially_received'], true)) {
            return redirect()->route('gudang.penerimaan.show', $penerimaan)
                ->with('error', "Penerimaan barang tidak dapat dikonfirmasi karena Purchase Order {$penerimaan->purchaseOrder->po_number} berstatus '{$penerimaan->purchaseOrder->status}'.");
        }

        try {
            DB::transaction(function () use ($penerimaan) {
                // Update semua item penerimaan menjadi completed
                $penerimaan->purchaseReceiptItem()->update(['status' => 'completed']);
                $penerimaan->update(['status' => 'completed']);

                // Posting persediaan dan jurnal via service
                $this->receiptService->postPurchaseReceipt($penerimaan);
                $this->handleReceivingQcAndAutoReturn($penerimaan);

                // Sinkronisasi status pemenuhan PO
                if ($penerimaan->purchaseOrder) {
                    $penerimaan->purchaseOrder->syncReceiptFulfillmentStatus(Auth::id());
                }
            });

            return redirect()->route('gudang.penerimaan.show', $penerimaan)
                ->with('success', "Penerimaan barang {$penerimaan->receipt_number} berhasil dikonfirmasi. Stok masuk gudang dan jurnal persediaan telah dibukukan.");
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('PenerimaanBarangController@confirm failed: ' . $e->getMessage());

            return back()->with('error', 'Gagal mengonfirmasi penerimaan barang: ' . $e->getMessage());
        }
    }

    /**
     * Membatalkan transaksi penerimaan barang yang sudah terkonfirmasi (Void GRN).
     * Membalikkan saldo stok fisik, jurnal akuntansi, dan memulihkan status pemenuhan PO.
     */
    public function void(Request $request, PurchaseReceipt $penerimaan): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => 'required|string|min:5|max:500',
        ], [
            'reason.required' => 'Alasan pembatalan penerimaan barang wajib diisi.',
            'reason.min' => 'Alasan pembatalan minimal 5 karakter.',
        ]);

        if (strtolower((string) $penerimaan->status) === 'cancelled') {
            return back()->with('error', 'Penerimaan barang ini sudah dibatalkan sebelumnya.');
        }

        // Cek apakah sudah ditagihkan ke Faktur Pembelian (Invoice)
        $invoiced = \App\Models\Invoice::where(function ($q) use ($penerimaan) {
                $q->whereJsonContains('purchase_receipts', $penerimaan->id)
                  ->orWhere('purchase_receipts', 'like', '%"' . $penerimaan->id . '"%')
                  ->orWhere('purchase_receipts', 'like', '%[' . $penerimaan->id . ',%')
                  ->orWhere('purchase_receipts', 'like', '%,' . $penerimaan->id . ']%')
                  ->orWhere('purchase_receipts', 'like', '%,' . $penerimaan->id . ',%');
            })
            ->where('status', '!=', \App\Models\Invoice::STATUS_CANCELLED)
            ->exists();

        if ($invoiced) {
            return back()->with('error', 'Penerimaan barang tidak dapat dibatalkan karena sudah ditagihkan pada Faktur Pembelian (Invoice) aktif. Batalkan faktur pembelian terlebih dahulu.');
        }

        // Cek apakah ada retur aktif
        $hasReturn = \App\Models\PurchaseReturn::where('purchase_receipt_id', $penerimaan->id)
            ->where('status', '!=', 'rejected')
            ->exists();

        if ($hasReturn) {
            return back()->with('error', 'Penerimaan barang memiliki dokumen Retur Pembelian aktif. Hapus atau tolak retur pembelian terlebih dahulu.');
        }

        try {
            DB::transaction(function () use ($penerimaan, $validated) {
                $this->receiptService->voidPurchaseReceipt($penerimaan, $validated['reason']);
            });

            return redirect()->route('gudang.penerimaan.show', $penerimaan)
                ->with('success', "Penerimaan barang {$penerimaan->receipt_number} berhasil dibatalkan. Stok gudang dan jurnal telah dipulihkan.");
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('PenerimaanBarangController@void failed: ' . $e->getMessage());
            return back()->with('error', 'Gagal membatalkan penerimaan barang: ' . $e->getMessage());
        }
    }

    /**
     * Menghapus draf penerimaan barang.
     */
    public function destroy(PurchaseReceipt $penerimaan): RedirectResponse
    {
        if ($penerimaan->status !== 'draft') {
            return back()->with('error', "Penerimaan barang dengan status '{$penerimaan->status}' tidak dapat dihapus karena sudah mempengaruhi stok fisik.");
        }

        try {
            DB::transaction(function () use ($penerimaan) {
                $po = $penerimaan->purchaseOrder;
                $penerimaan->delete();

                if ($po && $po->exists) {
                    $po->syncReceiptFulfillmentStatus(Auth::id());
                }
            });

            return redirect()->route('gudang.penerimaan.index')
                ->with('success', "Draf penerimaan barang {$penerimaan->receipt_number} berhasil dihapus.");
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('PenerimaanBarangController@destroy failed: ' . $e->getMessage());

            return back()->with('error', 'Gagal menghapus penerimaan barang: ' . $e->getMessage());
        }
    }

    /**
     * Menghasilkan dokumen PDF Surat Jalan Masuk / Bukti Penerimaan Barang (GRN).
     */
    public function pdf(PurchaseReceipt $penerimaan): Response
    {
        $penerimaan->load([
            'purchaseOrder.supplier',
            'purchaseOrder.warehouse',
            'receivedBy',
            'cabang',
            'purchaseReceiptItem.product.unit',
            'purchaseReceiptItem.warehouse',
            'purchaseReceiptItem.rak',
        ]);

        $pdf = Pdf::loadView('pdf.purchase-receipt', [
            'receipt' => $penerimaan,
            'cabang' => $penerimaan->cabang ?? Cabang::first(),
        ])->setPaper('a4', 'portrait');

        $filename = 'Bukti-Penerimaan-' . ($penerimaan->receipt_number ?: 'GRN-' . $penerimaan->id) . '.pdf';

        return $pdf->stream($filename);
    }

    /** Alasan hanya disimpan bila gudang terima memang berbeda dari tujuan PO (wajib diisi oleh FormRequest). */
    /**
     * Setiap baris GRN harus milik PO yang dipilih (baris PO dan produknya sama), dan total qty per baris PO
     * tidak boleh melebihi sisa PO. Draf GRN yang sedang diubah ($receiptId) tidak dihitung sebagai sudah diterima.
     */
    private function assertItemsMatchPurchaseOrder(PurchaseOrder $purchaseOrder, array $items, ?int $receiptId = null): void
    {
        $poItems = PurchaseOrderItem::withoutGlobalScopes()
            ->with('product')
            ->where('purchase_order_id', $purchaseOrder->id)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('id');

        $totals = [];
        foreach ($items as $index => $item) {
            $poItem = $poItems->get((int) ($item['purchase_order_item_id'] ?? 0));
            if (! $poItem) {
                throw ValidationException::withMessages([
                    "items.{$index}.purchase_order_item_id" => "Baris barang ke-" . ($index + 1) . " bukan bagian dari PO {$purchaseOrder->po_number}. Muat ulang form penerimaan dan pilih barang dari daftar PO tersebut.",
                ]);
            }
            if ((int) $poItem->product_id !== (int) ($item['product_id'] ?? 0)) {
                $productName = $poItem->product?->name ?? "Produk #{$poItem->product_id}";
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => "Produk pada baris ke-" . ($index + 1) . " tidak sama dengan barang di PO {$purchaseOrder->po_number} ({$productName}). Muat ulang form penerimaan supaya produk mengikuti baris PO.",
                ]);
            }

            $qtyReceived = (float) ($item['qty_received'] ?? 0);
            $totals[$poItem->id]['received'] = ($totals[$poItem->id]['received'] ?? 0) + $qtyReceived;
            $totals[$poItem->id]['accepted'] = ($totals[$poItem->id]['accepted'] ?? 0)
                + (isset($item['qty_accepted']) ? (float) $item['qty_accepted'] : $qtyReceived);
            $totals[$poItem->id]['index'] ??= $index;
        }

        foreach ($totals as $poItemId => $total) {
            $poItem = $poItems->get($poItemId);
            $limit = OrderRequestQuantityLock::purchaseOrderItemReceiptLimit((int) $poItemId);
            $ownQty = $receiptId
                ? (float) PurchaseReceiptItem::where('purchase_receipt_id', $receiptId)->where('purchase_order_item_id', $poItemId)->sum('qty_accepted')
                : 0.0;
            $remaining = round((float) $limit['remaining_received'] + $ownQty, 4);

            if (round($total['received'], 4) > $remaining || round($total['accepted'], 4) > $remaining) {
                $productName = $poItem->product?->name ?? "Produk #{$poItem->product_id}";
                $qty = rtrim(rtrim(number_format(max($total['received'], $total['accepted']), 4, ',', '.'), '0'), ',');
                $sisa = rtrim(rtrim(number_format($remaining, 4, ',', '.'), '0'), ',');
                throw ValidationException::withMessages([
                    "items.{$total['index']}.qty_received" => "Qty diterima {$productName} ({$qty}) melebihi sisa PO {$purchaseOrder->po_number} yang belum diterima ({$sisa}). Kurangi qty sesuai sisa PO, atau minta bagian pembelian merevisi PO bila supplier mengirim lebih.",
                ]);
            }
        }
    }

    private function warehouseOverrideReason(?int $poWarehouseId, array $validated): ?string
    {
        $differs = PurchaseReceipt::differsFromPoWarehouse($poWarehouseId, collect($validated['items'])->pluck('warehouse_id')->all());

        return $differs ? trim((string) ($validated['warehouse_override_reason'] ?? '')) : null;
    }

    /**
     * Mengambil item-item PO yang belum diterima via JSON AJAX.
     */
    public function poItems(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $purchaseOrder->load([
            'supplier',
            'warehouse',
            'currency',
            'purchaseOrderItem.product.unit',
        ]);

        $items = [];
        foreach ($purchaseOrder->purchaseOrderItem as $item) {
            $limit = OrderRequestQuantityLock::purchaseOrderItemReceiptLimit((int) $item->id);

            $items[] = [
                'purchase_order_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product->name ?? 'Produk #' . $item->product_id,
                'product_sku' => $item->product->sku ?? '-',
                'unit_name' => $item->product->unit->name ?? 'Pcs',
                'ordered_qty' => (float) $item->quantity,
                'received_qty' => (float) $limit['received_quantity'],
                'accepted_qty' => (float) $limit['accepted_quantity'],
                'remaining_received' => (float) $limit['remaining_received'],
                'remaining_accepted' => (float) $limit['remaining_accepted'],
                'default_qty' => (float) $limit['remaining_received'],
                'warehouse_id' => $purchaseOrder->warehouse_id,
                'warehouse_name' => $purchaseOrder->warehouse->name ?? 'Gudang Utama',
            ];
        }

        return response()->json([
            'success' => true,
            'purchase_order' => [
                'id' => $purchaseOrder->id,
                'po_number' => $purchaseOrder->po_number,
                'supplier_name' => $purchaseOrder->supplier->name ?? '-',
                'warehouse_id' => $purchaseOrder->warehouse_id,
                'warehouse_name' => $purchaseOrder->warehouse->name ?? '-',
                'currency_id' => $purchaseOrder->currency_id,
                'currency_code' => $purchaseOrder->currency->code ?? 'IDR',
                'cabang_id' => $purchaseOrder->cabang_id,
            ],
            'items' => $items,
        ]);
    }

    /**
     * Otomatis membuat QualityControl dan PurchaseReturn draft jika terdapat barang yang ditolak (rejected).
     * Menerapkan aturan idempotensi anti-duplikasi retur (Bug C2 Guard).
     */
    protected function handleReceivingQcAndAutoReturn(PurchaseReceipt $purchaseReceipt): void
    {
        $purchaseReceipt->loadMissing([
            'purchaseReceiptItem.purchaseOrderItem',
            'purchaseReceiptItem.product',
            'purchaseOrder',
        ]);

        $rejectedItems = $purchaseReceipt->purchaseReceiptItem->filter(function ($item) {
            return (float) ($item->qty_rejected ?? 0) > 0;
        });

        if ($rejectedItems->isEmpty()) {
            return;
        }

        $purchaseOrder = $purchaseReceipt->purchaseOrder;
        $qcService = app(QualityControlService::class);
        $purchaseReturnService = app(PurchaseReturnService::class);

        // 1. Cari atau buat 1 dokumen QualityControl untuk mencatat hasil inspeksi
        $qualityControl = QualityControl::where('from_model_type', PurchaseReceipt::class)
            ->where('from_model_id', $purchaseReceipt->id)
            ->first();

        $totalReceived = (float) $purchaseReceipt->purchaseReceiptItem->sum('qty_received');
        $totalPassed = (float) $purchaseReceipt->purchaseReceiptItem->sum('qty_accepted');
        $totalRejected = (float) $rejectedItems->sum('qty_rejected');
        $firstItem = $purchaseReceipt->purchaseReceiptItem->first();
        $reasons = $rejectedItems->pluck('reason_rejected')->filter()->unique()->implode('; ');

        $cabangId = Cabang::resolveId(
            $purchaseReceipt->cabang_id,
            $purchaseOrder?->cabang_id,
            Auth::user()?->cabang_id,
        );
        if (! $cabangId) {
            throw new \DomainException('Cabang penerimaan tidak ditemukan sehingga dokumen QC dan retur otomatis tidak dapat dibuat. Periksa cabang pada PO atau Penerimaan Barang.');
        }

        if (! $qualityControl) {
            $qualityControl = QualityControl::create([
                'qc_number'         => $qcService->generateQcNumber(),
                'purchase_order_id' => $purchaseOrder?->id,
                'inspected_by'      => Auth::id() ?? $purchaseReceipt->received_by ?? 1,
                'passed_quantity'   => $totalPassed,
                'rejected_quantity' => $totalRejected,
                'quantity_received' => $totalReceived,
                'notes'             => "QC Penerimaan Barang #{$purchaseReceipt->receipt_number}",
                'status'            => 1, // Selesai / Terproses
                'warehouse_id'      => $firstItem?->warehouse_id ?? $purchaseOrder?->warehouse_id,
                'reason_reject'     => $reasons ?: 'Barang rusak / ditolak saat penerimaan logistik',
                'product_id'        => $firstItem?->product_id,
                'from_model_type'   => PurchaseReceipt::class,
                'from_model_id'     => $purchaseReceipt->id,
                'purchase_return_processed' => now(),
                'cabang_id'         => $cabangId,
            ]);
        } else {
            $qualityControl->update([
                'passed_quantity'   => $totalPassed,
                'rejected_quantity' => $totalRejected,
                'quantity_received' => $totalReceived,
                'reason_reject'     => $reasons ?: $qualityControl->reason_reject,
                'status'            => 1,
                'purchase_return_processed' => now(),
            ]);
        }

        // 2. Cari atau buat TEPAT 1 dokumen PurchaseReturn (Anti-Duplicate Return Guard Bug C2)
        $purchaseReturn = PurchaseReturn::where('purchase_receipt_id', $purchaseReceipt->id)
            ->orWhere('quality_control_id', $qualityControl->id)
            ->first();

        if (! $purchaseReturn) {
            $purchaseReturn = PurchaseReturn::create([
                'quality_control_id'  => $qualityControl->id,
                'purchase_receipt_id' => $purchaseReceipt->id,
                'failed_qc_action'    => PurchaseReturn::QC_ACTION_RETURN_SUPPLIER,
                'nota_retur'          => $purchaseReturnService->generateNotaRetur(),
                'return_date'         => now(),
                'created_by'          => Auth::id() ?? $purchaseReceipt->received_by ?? 1,
                'status'              => 'draft',
                'cabang_id'           => $cabangId,
                'notes'               => "Retur otomatis dari QC penerimaan #{$purchaseReceipt->receipt_number} untuk PO #{$purchaseOrder?->po_number}.",
            ]);
        } else {
            if (!$purchaseReturn->quality_control_id) {
                $purchaseReturn->update(['quality_control_id' => $qualityControl->id]);
            }
            if (!$purchaseReturn->purchase_receipt_id) {
                $purchaseReturn->update(['purchase_receipt_id' => $purchaseReceipt->id]);
            }
        }

        // 3. Tambahkan item retur jika belum ada (idempotensi per item)
        foreach ($rejectedItems as $rejItem) {
            $hasItem = PurchaseReturnItem::where('purchase_return_id', $purchaseReturn->id)
                ->where(function ($q) use ($rejItem) {
                    $q->where('purchase_receipt_item_id', $rejItem->id)
                      ->orWhere('product_id', $rejItem->product_id);
                })
                ->exists();

            if (! $hasItem) {
                $poItem = $rejItem->purchaseOrderItem;
                PurchaseReturnItem::create([
                    'purchase_return_id'       => $purchaseReturn->id,
                    'purchase_receipt_item_id' => $rejItem->id,
                    'product_id'               => $rejItem->product_id,
                    'qty_returned'             => (float) $rejItem->qty_rejected,
                    'unit_price'               => $poItem?->unit_price ?? $rejItem->product?->cost_price ?? 0,
                    'reason'                   => $rejItem->reason_rejected ?? 'Ditolak saat pemeriksaan penerimaan barang',
                ]);
            }
        }
    }
}
