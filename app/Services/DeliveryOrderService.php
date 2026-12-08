<?php

namespace App\Services;

use App\Exceptions\DeliveryOrderTransitionException;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderLog;
use App\Models\JournalEntry;
use App\Models\ChartOfAccount;
use App\Models\StockReservation;
use App\Models\InventoryStock;
use App\Models\WarehouseConfirmation;
use App\Services\ProductService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;

class DeliveryOrderService
{
    /**
     * Lightweight cache so repeated COA lookups by code stay fast.
     *
     * @var array<string, ?ChartOfAccount>
     */
    protected static array $coaCache = [];

    protected ProductService $productService;

    public function __construct()
    {
        $this->productService = app(ProductService::class);
    }

    public function updateStatus($deliveryOrder, $status, $comments = null, $action = null)
    {
        // T2.3 (flag stock.strict_dispatch): satu pintu — matriks, kunci baris, status item & log ditangani DeliveryOrderTransitions.
        if (DeliveryOrderTransitions::enabled()) {
            app(DeliveryOrderTransitions::class)->to($deliveryOrder, (string) $status, ['comments' => $comments, 'action' => $action]);

            return;
        }

        $deliveryOrder->update([
            'status' => $status
        ]);

        // G-09: sync DO item statuses whenever DO status changes
        $itemStatus = match ($status) {
            'request_stock'           => 'requested',
            'approved'                => 'confirmed',
            'reject', 'rejected'      => 'rejected',
            'partial'                 => 'partial',
            'sent'                    => 'sent',
            'received', 'completed'   => 'received',
            default                   => null,
        };
        if ($itemStatus !== null) {
            $deliveryOrder->deliveryOrderItem()->update(['status' => $itemStatus]);
        }

        $this->createLog(delivery_order_id: $deliveryOrder->id, status: $status, comments: $comments, action: $action);
    }

    public function createLog($delivery_order_id, $status, $comments = null, $action = null)
    {
        // Gunakan user terotentikasi, atau ambil user admin/system pertama dari DB jika dijalankan via background job
        $userId = Auth::id() ?? auth()->id() ?? \App\Models\User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->value('id') ?? \App\Models\User::value('id');

        DeliveryOrderLog::create([
            'delivery_order_id' => $delivery_order_id,
            'status' => $status,
            'confirmed_by' => $userId,
            'action' => $action,
            'comments' => $comments,
        ]);
    }

    public function updateQuantity() {}

    /**
     * Konfirmasi stok oleh gudang (Menunggu Konfirmasi Stok → Siap dicek & dikirim).
     * Jalurnya sama dengan Filament: semua Warehouse Confirmation DO dikonfirmasi, status DO mengikuti (lihat
     * DeliveryOrder::updateStatusFromWarehouseConfirmations). WC yang ditolak tidak diubah; bila hasil akhirnya bukan `approved`
     * seluruh perubahan dibatalkan.
     *
     * @throws DeliveryOrderTransitionException
     */
    public function confirmStock(DeliveryOrder $deliveryOrder): DeliveryOrder
    {
        if (! in_array($deliveryOrder->status, ['request_stock', 'request_approve'], true) || $deliveryOrder->returned_at) {
            throw new DeliveryOrderTransitionException(
                "Perintah Kirim {$deliveryOrder->do_number} berstatus \"".DeliveryOrder::statusLabel($deliveryOrder->status).'", tidak ada stok yang perlu dikonfirmasi.'
            );
        }

        DB::transaction(function () use ($deliveryOrder) {
            if (! $deliveryOrder->warehouseConfirmations()->exists()) {
                $this->createWarehouseConfirmationsForDeliveryOrder($deliveryOrder);
            }

            $deliveryOrder->warehouseConfirmations()->whereIn('status', ['request', 'partial_confirmed'])->get()
                ->each(fn (WarehouseConfirmation $wc) => $wc->update(['status' => 'confirmed']));

            if ($deliveryOrder->fresh()->status !== 'approved') {
                throw new DeliveryOrderTransitionException(
                    "Perintah Kirim {$deliveryOrder->do_number} belum dapat disetujui: ada konfirmasi gudang yang ditolak."
                );
            }
        });

        // Flag strict_dispatch hidup: log ditulis observer. Mati: tanpa ini konfirmasi stok tidak berjejak.
        if (! DeliveryOrderTransitions::enabled()) {
            $this->createLog($deliveryOrder->id, 'approved', 'Stok dikonfirmasi gudang', 'stock_confirmed');
        }

        return $deliveryOrder->refresh();
    }

    /** Turunkan baris sumber gudang (dari yang terakhir) agar jumlahnya tetap sama dengan qty item setelah checker menurunkan qty. */
    private function trimWarehouseSources(\App\Models\DeliveryOrderItem $item, float $newQuantity): void
    {
        $excess = (float) $item->warehouseSources()->sum('quantity') - $newQuantity;

        foreach ($item->warehouseSources()->orderByDesc('id')->get() as $source) {
            if ($excess <= 0.00001) {
                break;
            }
            $cut = min($excess, (float) $source->quantity);
            $remaining = (float) $source->quantity - $cut;
            $remaining > 0.00001 ? $source->update(['quantity' => $remaining]) : $source->delete();
            $excess -= $cut;
        }
    }

    /**
     * Checker Edit Qty: kuantitas item boleh diturunkan (tidak dinaikkan) selama DO belum punya Surat Jalan aktif.
     * Stok, jurnal, dan progres SO mengikuti lewat hook DeliveryOrderItem. Tiap perubahan dicatat di log DO.
     *
     * @param  array<int|string, int|float|string>  $quantities  item DO id => kuantitas baru
     * @return int jumlah item yang berubah
     *
     * @throws DeliveryOrderTransitionException
     */
    public function updateCheckerQuantities(DeliveryOrder $deliveryOrder, array $quantities, ?string $notes = null): int
    {
        if (! in_array($deliveryOrder->status, ['approved', 'confirmed'], true) || $deliveryOrder->hasIssuedSuratJalan()) {
            throw new DeliveryOrderTransitionException("Qty {$deliveryOrder->do_number} tidak dapat diubah: hanya untuk DO Siap dicek yang belum punya Surat Jalan aktif.");
        }

        return DB::transaction(function () use ($deliveryOrder, $quantities, $notes) {
            $changed = 0;

            foreach ($deliveryOrder->deliveryOrderItem()->get() as $item) {
                if (! array_key_exists($item->id, $quantities)) {
                    continue;
                }

                $old = (float) $item->quantity;
                $new = (float) $quantities[$item->id];

                if ($new < 0 || $new > $old) {
                    throw new DeliveryOrderTransitionException("Qty baru harus antara 0 dan {$old} (qty saat ini); checker hanya boleh menurunkan.");
                }
                if (abs($new - $old) < 0.0001) {
                    continue;
                }

                $this->trimWarehouseSources($item, $new);
                $item->update(['quantity' => $new]);
                $changed++;

                DeliveryOrderLog::create([
                    'delivery_order_id' => $deliveryOrder->id,
                    'status' => $deliveryOrder->status,
                    'confirmed_by' => Auth::id(),
                    'user_id' => Auth::id(),
                    'action' => 'quantity_updated_by_checker',
                    'comments' => "Old: {$old}, New: {$new}. ".($notes ?? ''),
                    'old_value' => (string) $old,
                    'new_value' => (string) $new,
                    'notes' => $notes,
                ]);
            }

            if ($changed > 0 && (float) $deliveryOrder->deliveryOrderItem()->sum('quantity') <= 0) {
                throw new DeliveryOrderTransitionException('Seluruh qty tidak boleh nol. Batalkan DO bila memang tidak ada yang dikirim.');
            }

            return $changed;
        });
    }

    public function createWarehouseConfirmationsForDeliveryOrder(DeliveryOrder $deliveryOrder): array
    {
        $deliveryOrder->loadMissing('deliveryOrderItem.warehouseSources', 'deliveryOrderItem.product');

        $confirmations = [];

        foreach ($deliveryOrder->deliveryOrderItem as $item) {
            $sources = $item->warehouseSources;

            if ($sources->isNotEmpty()) {
                foreach ($sources as $source) {
                    $sourceQty = max(0, (float) ($source->quantity ?? 0));

                    if (! $source->warehouse_id || $sourceQty <= 0) {
                        continue;
                    }

                    $confirmations[] = $this->createSingleWarehouseConfirmationForDeliveryOrder(
                        deliveryOrder: $deliveryOrder,
                        item: $item,
                        warehouseId: (int) $source->warehouse_id,
                        quantity: $sourceQty,
                        rakId: $source->rak_id,
                    );
                }

                continue;
            }

            $quantity = max(0, (float) ($item->quantity ?? 0));
            if (! $deliveryOrder->warehouse_id || $quantity <= 0) {
                continue;
            }

            $confirmations[] = $this->createSingleWarehouseConfirmationForDeliveryOrder(
                deliveryOrder: $deliveryOrder,
                item: $item,
                warehouseId: (int) $deliveryOrder->warehouse_id,
                quantity: $quantity,
                rakId: $item->rak_id,
            );
        }

        return array_values(array_filter($confirmations));
    }

    protected function createSingleWarehouseConfirmationForDeliveryOrder(
        DeliveryOrder $deliveryOrder,
        $item,
        int $warehouseId,
        float $quantity,
        $rakId = null,
    ): WarehouseConfirmation {
        $product = $item->product ?? $item->saleOrderItem?->product;
        $productName = $product?->name ?? $item->product_name ?? '-';
        $productSku = $product?->sku ?? '-';

        $warehouseConfirmation = WarehouseConfirmation::create([
            'confirmable_type' => DeliveryOrder::class,
            'confirmable_id' => $deliveryOrder->id,
            'confirmation_type' => 'delivery_order',
            'status' => 'request',
            'note' => sprintf(
                'Auto-created dari DO %s | Produk: %s (%s) | Gudang #%s',
                $deliveryOrder->do_number,
                $productName,
                $productSku,
                $warehouseId,
            ),
        ]);

        $warehouseConfirmation->warehouseConfirmationItems()->create([
            'sale_order_item_id' => $item->sale_order_item_id,
            'product_id' => $item->product_id ?? $product?->id,
            'product_name' => $productName,
            'requested_qty' => $quantity,
            'confirmed_qty' => $quantity,
            'warehouse_id' => $warehouseId,
            'rak_id' => $rakId,
            'status' => 'request',
        ]);

        return $warehouseConfirmation;
    }

    /**
     * Ongkos kirim SO yang BELUM ditagihkan lewat DO lain (UAT B1): Σ SO.shipping_cost − Σ additional_cost DO aktif (bukan closed/reject)
     * yang sudah terhubung ke SO tersebut. Hasilnya mengisi additional_cost DO baru sehingga ongkir tertagih sekali, di invoice DO pertama.
     *
     * @param  array<int, int|string>  $saleOrderIds
     * @return array{amount: float, description: string|null}
     */
    public static function shippingCostToBill(array $saleOrderIds, ?int $excludeDeliveryOrderId = null): array
    {
        $amount = 0.0;
        $numbers = [];

        foreach (\App\Models\SaleOrder::withoutGlobalScopes()->whereIn('id', $saleOrderIds)->get(['id', 'so_number', 'shipping_cost']) as $order) {
            $shipping = (float) $order->shipping_cost;
            if ($shipping <= 0) {
                continue;
            }

            $alreadyBilled = (float) \App\Models\DeliveryOrder::withoutGlobalScopes()
                ->whereIn('id', \Illuminate\Support\Facades\DB::table('delivery_sales_orders')->where('sales_order_id', $order->id)->pluck('delivery_order_id'))
                ->when($excludeDeliveryOrderId, fn ($q) => $q->where('id', '!=', $excludeDeliveryOrderId))
                ->whereNotIn('status', ['closed', 'reject'])
                ->sum('additional_cost');

            $remaining = max(0.0, $shipping - $alreadyBilled);
            if ($remaining > 0.005) {
                $amount += $remaining;
                $numbers[] = $order->so_number;
            }
        }

        return [
            'amount' => round($amount, 2),
            'description' => $numbers === [] ? null : 'Ongkos kirim SO ' . implode(', ', $numbers),
        ];
    }

    public function generateDoNumber(?int $warehouseId = null)
    {
        return static::generateStaticDoNumber(null, $warehouseId);
    }

    /**
     * Static version so models / observers can call it without injecting the service.
     *
     * E.1 (feedback Ko Handy, retest 11 Okt): bila $warehouseId diketahui, counter dibuat per gudang per hari
     * (format DO-{KODE_GUDANG}-{YYYYMMDD}-{SEQ2}) supaya tiap gudang punya urutan sendiri mulai dari 01.
     * Bila gudang belum diketahui saat nomor dibuat (mis. sebelum Sales Order dipilih di form), tetap pakai
     * format lama (counter global per hari) sebagai fallback — dipanggil ulang dengan $warehouseId begitu
     * gudang sudah pasti (lihat CreateDeliveryOrder::mutateFormDataBeforeCreate()).
     */
    public static function generateStaticDoNumber(?int $cabangId = null, ?int $warehouseId = null): string
    {
        // T4.1 (flag central_numbering): penomoran terpusat DO-{KODECABANG}-{YYMM}-{SEQ4}, atomik.
        if (DocumentNumberService::enabled()) {
            return app(DocumentNumberService::class)->next('delivery_order', $cabangId);
        }

        $date = now()->format('Ymd');

        $warehouseCode = $warehouseId ? \App\Models\Warehouse::where('id', $warehouseId)->value('kode') : null;
        $prefix = $warehouseCode
            ? 'DO-' . $warehouseCode . '-' . $date . '-'
            : 'DO-' . $date . '-';
        $padLength = $warehouseCode ? 2 : 4;

        // Sequential approach: no infinite-loop risk, works across branches
        $max = DeliveryOrder::withoutGlobalScopes()
            ->where('do_number', 'like', $prefix . '%')
            ->max('do_number');

        $next = 1;
        if ($max !== null) {
            $suffix = substr((string) $max, strlen($prefix));
            if (is_numeric($suffix)) {
                $next = (int) $suffix + 1;
            }
        }

        return $prefix . str_pad($next, $padLength, '0', STR_PAD_LEFT);
    }

    /**
     * Validate that sufficient stock is available for delivery order items.
     * Checks if qty_available - qty_reserved >= requested quantity.
     */
    public function validateStockAvailability(DeliveryOrder $deliveryOrder): array
    {
        $errors = [];

        $deliveryOrder->loadMissing('deliveryOrderItem.product', 'deliveryOrderItem.warehouseSources');

        foreach ($deliveryOrder->deliveryOrderItem as $item) {
            $qtyRequested = max(0, $item->quantity ?? 0);
            if ($qtyRequested <= 0) {
                continue;
            }

            $product = $item->product;
            if (!$product) {
                $errors[] = "Product not found for delivery item";
                continue;
            }

            $sources = $item->warehouseSources;
            if ($sources->isNotEmpty()) {
                $totalSourceQty = (float) $sources->sum(function ($source) {
                    return (float) ($source->quantity ?? 0);
                });

                if (abs($totalSourceQty - $qtyRequested) > 0.0001) {
                    $errors[] = "Source quantity mismatch for product '{$product->name}'. Source total: {$totalSourceQty}, Item qty: {$qtyRequested}";
                    continue;
                }

                foreach ($sources as $source) {
                    $sourceWarehouseId = $source->warehouse_id;
                    $sourceQty = max(0, (float) ($source->quantity ?? 0));

                    if (!$sourceWarehouseId || $sourceQty <= 0) {
                        $errors[] = "Invalid warehouse source configuration for product '{$product->name}'";
                        continue;
                    }

                    $inventoryQuery = InventoryStock::where('product_id', $product->id)
                        ->where('warehouse_id', $sourceWarehouseId);

                    if (!empty($source->rak_id)) {
                        $inventoryQuery->where('rak_id', $source->rak_id);
                    }

                    $inventoryStock = $inventoryQuery->first();

                    if (!$inventoryStock) {
                        $errors[] = "No inventory stock found for product '{$product->name}' in selected source warehouse";
                        continue;
                    }

                    $availableForDelivery = $inventoryStock->qty_available - $inventoryStock->qty_reserved;

                    if ($availableForDelivery < $sourceQty) {
                        $errors[] = "Insufficient stock for product '{$product->name}' in source warehouse. " .
                            "Available: {$availableForDelivery}, Requested: {$sourceQty}";
                    }
                }

                continue;
            }

            // Skip validation if warehouse_id is null
            if (!$deliveryOrder->warehouse_id) {
                continue;
            }

            $inventoryStock = InventoryStock::where('product_id', $product->id)
                ->where('warehouse_id', $deliveryOrder->warehouse_id)
                ->first();

            if (!$inventoryStock) {
                $errors[] = "No inventory stock found for product '{$product->name}' in selected warehouse";
                continue;
            }

            $availableForDelivery = $inventoryStock->qty_available - $inventoryStock->qty_reserved;

            if ($availableForDelivery < $qtyRequested) {
                $errors[] = "Insufficient stock for product '{$product->name}'. " .
                    "Available: {$availableForDelivery}, Requested: {$qtyRequested}";
            }
        }

        if (!empty($errors)) {
            return [
                'valid' => false,
                'errors' => $errors
            ];
        }

        return ['valid' => true];
    }

    /**
     * Post delivery order to general ledger. Creates JournalEntry rows linked to the delivery order.
     */
    public function postDeliveryOrder(DeliveryOrder $deliveryOrder): array
    {
        $deliveryOrder->loadMissing('deliveryOrderItem.product', 'deliveryOrderItem.warehouseSources');

        // Check if stock movements already exist for this delivery order
        $deliveryOrderItemIds = $deliveryOrder->deliveryOrderItem()->pluck('id');
        $existingStockMovements = \App\Models\StockMovement::where('from_model_type', \App\Models\DeliveryOrderItem::class)
            ->whereIn('from_model_id', $deliveryOrderItemIds)
            ->where('type', 'sales')
            ->exists();

        if ($existingStockMovements) {
            return ['status' => 'skipped', 'message' => 'Delivery order stock movements already created'];
        }

        // Release stock reservations first before validation
        $this->releaseStockReservations($deliveryOrder);

        // Validate stock availability before posting
        $stockValidation = $this->validateStockAvailability($deliveryOrder);
        if (!$stockValidation['valid']) {
            return [
                'status' => 'error',
                'message' => 'Stock validation failed',
                'errors' => $stockValidation['errors']
            ];
        }

        $date = $deliveryOrder->delivery_date ?? Carbon::now()->toDateString();

        // Create stock movements for physical inventory reduction
        foreach ($deliveryOrder->deliveryOrderItem as $item) {
            $qtyDelivered = max(0, $item->quantity ?? 0);
            if ($qtyDelivered <= 0) {
                continue;
            }

            $product = $item->product;
            if (!$product) {
                continue;
            }

            $sources = $item->warehouseSources;
            if ($sources->isNotEmpty()) {
                foreach ($sources as $source) {
                    $sourceQty = max(0, (float) ($source->quantity ?? 0));
                    if ($sourceQty <= 0 || !$source->warehouse_id) {
                        continue;
                    }

                    $this->productService->createStockMovement(
                        product_id: $product->id,
                        warehouse_id: $source->warehouse_id,
                        quantity: $sourceQty,
                        type: 'sales',
                        date: $date,
                        notes: "Sales delivery for DO {$deliveryOrder->do_number}",
                        rak_id: $source->rak_id,
                        fromModel: $item,
                        value: $product->cost_price * $sourceQty
                    );
                }

                continue;
            }

            // Skip if warehouse_id is null
            if (!$deliveryOrder->warehouse_id) {
                continue;
            }

            // Create sales stock movement to reduce physical inventory
            $this->productService->createStockMovement(
                product_id: $product->id,
                warehouse_id: $deliveryOrder->warehouse_id,
                quantity: $qtyDelivered,
                type: 'sales',
                date: $date,
                notes: "Sales delivery for DO {$deliveryOrder->do_number}",
                rak_id: $item->rak_id,
                fromModel: $item,
                value: $product->cost_price * $qtyDelivered
            );
        }

        return ['status' => 'posted'];
    }

    protected function createJournalEntriesForDelivery(DeliveryOrder $deliveryOrder): void
    {
        $existingEntries = JournalEntry::where('source_type', DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->exists();

        if ($existingEntries) {
            return;
        }

        $deliveryOrder->loadMissing('deliveryOrderItem.product.inventoryCoa', 'deliveryOrderItem.product.goodsDeliveryCoa');

        $date = $deliveryOrder->delivery_date ?? now()->toDateString();

        $defaultInventoryCoa = app(AccountingSettings::class)->anyOf('inventory');
        $defaultGoodsDeliveryCoa = app(AccountingSettings::class)->anyOf('goods_in_transit');

        $debitTotals = [];
        $creditTotals = [];

        foreach ($deliveryOrder->deliveryOrderItem as $item) {
            $qtyDelivered = max(0, $item->quantity ?? 0);
            if ($qtyDelivered <= 0) {
                continue;
            }

            $product = $item->product;
            $costPerUnit = $product?->cost_price ?? 0;
            if ($costPerUnit <= 0) {
                continue;
            }

            $lineAmount = round($qtyDelivered * $costPerUnit, 2);
            if ($lineAmount <= 0) {
                continue;
            }

            $inventoryCoa = $product?->resolveInventoryCoaOrDefault() ?? $defaultInventoryCoa;
            $goodsDeliveryCoa = $product?->resolveGoodsDeliveryCoaOrDefault() ?? $defaultGoodsDeliveryCoa;

            if (!$inventoryCoa || !$goodsDeliveryCoa) {
                throw new \RuntimeException(
                    'COA persediaan atau barang terkirim tidak ditemukan untuk delivery order ' . $deliveryOrder->do_number
                );
            }

            $debitTotals[$goodsDeliveryCoa->id]['coa'] = $goodsDeliveryCoa;
            $debitTotals[$goodsDeliveryCoa->id]['amount'] = ($debitTotals[$goodsDeliveryCoa->id]['amount'] ?? 0) + $lineAmount;

            $creditTotals[$inventoryCoa->id]['coa'] = $inventoryCoa;
            $creditTotals[$inventoryCoa->id]['amount'] = ($creditTotals[$inventoryCoa->id]['amount'] ?? 0) + $lineAmount;
        }

        foreach ($debitTotals as $debitData) {
            JournalEntry::create([
                'coa_id' => $debitData['coa']->id,
                'date' => $date,
                'reference' => $deliveryOrder->do_number,
                'description' => 'Goods Delivery - Cost of Goods Sold for ' . $deliveryOrder->do_number,
                'debit' => round($debitData['amount'], 2),
                'credit' => 0,
                'journal_type' => 'sales',
                'source_type' => DeliveryOrder::class,
                'source_id' => $deliveryOrder->id,
                'cabang_id' => $deliveryOrder->cabang_id,
            ]);
        }

        foreach ($creditTotals as $creditData) {
            JournalEntry::create([
                'coa_id' => $creditData['coa']->id,
                'date' => $date,
                'reference' => $deliveryOrder->do_number,
                'description' => 'Goods Delivery - Inventory Reduction for ' . $deliveryOrder->do_number,
                'debit' => 0,
                'credit' => round($creditData['amount'], 2),
                'journal_type' => 'sales',
                'source_type' => DeliveryOrder::class,
                'source_id' => $deliveryOrder->id,
                'cabang_id' => $deliveryOrder->cabang_id,
            ]);
        }
    }

    /**
     * Validate that journal entries are balanced (debit = credit)
     */
    public function validateJournalBalance(array $entries): bool
    {
        $totalDebit = 0;
        $totalCredit = 0;

        foreach ($entries as $entry) {
            if ($entry instanceof JournalEntry) {
                $totalDebit += $entry->debit ?? 0;
                $totalCredit += $entry->credit ?? 0;
            } else {
                $totalDebit += $entry['debit'] ?? 0;
                $totalCredit += $entry['credit'] ?? 0;
            }
        }

        return abs($totalDebit - $totalCredit) < 0.01; // allow small floating point differences
    }

    /**
     * Release stock reservations for delivered items.
     * This should be called after delivery order is posted and stock movements are created.
     */
    public function releaseStockReservations(DeliveryOrder $deliveryOrder): void
    {
        $deliveryOrder->loadMissing('salesOrders', 'deliveryOrderItem.warehouseSources');

        // Get all sale orders linked to this delivery order
        $saleOrderIds = $deliveryOrder->salesOrders->pluck('id')->toArray();

        if (empty($saleOrderIds)) {
            return;
        }

        foreach ($deliveryOrder->deliveryOrderItem as $deliveryItem) {
            $qtyDelivered = max(0, $deliveryItem->quantity ?? 0);
            if ($qtyDelivered <= 0) {
                continue;
            }

            $sources = $deliveryItem->warehouseSources;
            if ($sources->isNotEmpty()) {
                foreach ($sources as $source) {
                    $sourceQty = max(0, (float) ($source->quantity ?? 0));
                    if ($sourceQty <= 0 || !$source->warehouse_id) {
                        continue;
                    }

                    $reservations = StockReservation::whereIn('sale_order_id', $saleOrderIds)
                        ->where('product_id', $deliveryItem->product_id)
                        ->where('warehouse_id', $source->warehouse_id)
                        ->when(!empty($source->rak_id), function ($query) use ($source) {
                            $query->where('rak_id', $source->rak_id);
                        })
                        ->get();

                    $remainingToRelease = $sourceQty;

                    foreach ($reservations as $reservation) {
                        if ($remainingToRelease <= 0) {
                            break;
                        }

                        $releaseQty = min($remainingToRelease, $reservation->quantity);
                        $remainingToRelease -= $releaseQty;

                        if ($releaseQty >= $reservation->quantity) {
                            $reservation->delete();
                        } else {
                            $reservation->quantity -= $releaseQty;
                            $reservation->save();

                            $inventoryStock = InventoryStock::where('product_id', $reservation->product_id)
                                ->where('warehouse_id', $reservation->warehouse_id)
                                ->first();
                            if ($inventoryStock) {
                                $inventoryStock->decrement('qty_reserved', $releaseQty);
                            }
                        }
                    }
                }

                continue;
            }

            // Find stock reservations for this product across all linked sale orders
            $reservations = StockReservation::whereIn('sale_order_id', $saleOrderIds)
                ->where('product_id', $deliveryItem->product_id)
                ->where('warehouse_id', $deliveryOrder->warehouse_id)
                ->get();

            $remainingToRelease = $qtyDelivered;

            foreach ($reservations as $reservation) {
                if ($remainingToRelease <= 0) {
                    break;
                }

                $releaseQty = min($remainingToRelease, $reservation->quantity);
                $remainingToRelease -= $releaseQty;

                if ($releaseQty >= $reservation->quantity) {
                    // Delete the reservation (observer will decrement qty_reserved)
                    $reservation->delete();
                } else {
                    // Partially release: update reservation quantity
                    $reservation->quantity -= $releaseQty;
                    $reservation->save();
                    // Update inventory qty_reserved manually since observer only handles full delete
                    $inventoryStock = InventoryStock::where('product_id', $reservation->product_id)
                        ->where('warehouse_id', $reservation->warehouse_id)
                        ->first();
                    if ($inventoryStock) {
                        $inventoryStock->decrement('qty_reserved', $releaseQty);
                    }
                }
            }
        }
    }

    protected function resolveCoaByCodes(array $codes): ?ChartOfAccount
    {
        foreach ($codes as $code) {
            if (! $code) {
                continue;
            }

            if (! array_key_exists($code, self::$coaCache)) {
                self::$coaCache[$code] = ChartOfAccount::where('code', $code)->first();
            }

            if (self::$coaCache[$code]) {
                return self::$coaCache[$code];
            }
        }

        return null;
    }

    /**
     * Batalkan DO yang belum ber-Surat Jalan: lepas reservasi, kembalikan stok yang sempat dipotong, status closed,
     * sinkronkan reservasi SO dan progres kirimnya. Pemeriksaan boleh-tidaknya dilakukan pemanggil.
     */
    public function cancelUnshipped(DeliveryOrder $deliveryOrder, string $reason): void
    {
        DB::transaction(function () use ($deliveryOrder, $reason) {
            $this->releaseStockReservations($deliveryOrder);

            if (class_exists(\App\Services\DeliveryShipments::class)) {
                app(\App\Services\DeliveryShipments::class)->reverse($deliveryOrder, "DO {$deliveryOrder->do_number} dibatalkan: {$reason}");
            }

            $this->updateStatus(deliveryOrder: $deliveryOrder, status: 'closed', comments: $reason, action: 'cancelled');

            if (class_exists(\App\Services\SaleOrderReservationSynchronizer::class)) {
                app(\App\Services\SaleOrderReservationSynchronizer::class)->syncForDeliveryOrder($deliveryOrder, "DO {$deliveryOrder->do_number} dibatalkan");
            }

            foreach ($deliveryOrder->salesOrders as $so) {
                app(SaleOrderDeliveryProgress::class)->forSaleOrder($so);
            }
        });
    }
}
