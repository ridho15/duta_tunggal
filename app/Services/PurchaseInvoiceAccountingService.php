<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Helpers\MoneyHelper;
use App\Models\AccountPayable;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\OrderRequest;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use App\Support\CurrencyConversionResolver;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class PurchaseInvoiceAccountingService
{
    private static bool $deferPosting = false;

    public static function isPostingDeferred(): bool
    {
        return self::$deferPosting;
    }

    public static function withoutObserverPosting(callable $callback): mixed
    {
        $previous = self::$deferPosting;
        self::$deferPosting = true;

        try {
            return $callback();
        } finally {
            self::$deferPosting = $previous;
        }
    }

    public function normalizeFormData(array $data): array
    {
        $receiptBacked = $this->expectedReceiptBackedInvoiceDataFromReceiptIds(
            $data['purchase_receipts'] ?? $data['selected_purchase_receipts'] ?? []
        );

        $currencyId = $receiptBacked['currency_id'] ?? $data['currency_id'] ?? null;
        $idrCurrencyId = CurrencyConversionResolver::resolveCurrencyIdByCode('IDR');
        $isForeignCurrency = is_numeric($currencyId) && $idrCurrencyId && (int) $currencyId !== (int) $idrCurrencyId;

        if ($receiptBacked !== null) {
            $submittedItems = collect($data['invoiceItem'] ?? []);
            $expectedItems = $receiptBacked['invoice_items'];
            $mergedItems = [];
            $totalVariance = 0.0;

            foreach ($expectedItems as $idx => $expItem) {
                // Cocokkan per baris GRN: satu produk bisa muncul di beberapa baris dengan harga berbeda.
                // Payload lama tanpa purchase_receipt_item_id tetap dicocokkan per product_id.
                $subItem = $submittedItems->first(fn ($item) => is_array($item)
                    && (int) ($item['purchase_receipt_item_id'] ?? 0) === (int) ($expItem['purchase_receipt_item_id'] ?? -1));
                if (! $subItem && $submittedItems->every(fn ($item) => empty($item['purchase_receipt_item_id']))) {
                    $subItem = $submittedItems->firstWhere('product_id', $expItem['product_id'])
                        ?? ($submittedItems->get($idx) ?? null);
                }

                $poPrice = (float) $expItem['price'];
                $quantity = (float) $expItem['quantity'];
                $unitPrice = $poPrice;

                if ($subItem && isset($subItem['price']) && $subItem['price'] !== '') {
                    $enteredPrice = $this->parseSubmittedItemPrice($subItem['price'], $isForeignCurrency);
                    if (abs($enteredPrice - ($poPrice * 100)) <= 0.05) {
                        $unitPrice = $poPrice;
                    } elseif ($enteredPrice > 0) {
                        $unitPrice = $enteredPrice;
                    }
                }

                $taxRate = (float) ($expItem['tax_rate'] ?? 0);
                $lineTotal = round($unitPrice * $quantity, 2);
                $lineTaxAmount = round($lineTotal * (\App\Support\LineAmounts::effectiveRate($taxRate) / 100), 2);   // 12% → 11% efektif (PMK 131/2024)
                $lineVariance = round(($unitPrice - $poPrice) * $quantity, 2);
                $totalVariance += $lineVariance;

                $mergedItems[] = array_merge($expItem, [
                    'price' => $unitPrice,
                    'po_price' => $poPrice,
                    'subtotal' => $lineTotal,
                    'total' => $lineTotal,
                    'tax_amount' => $lineTaxAmount,
                ]);
            }

            $data['invoiceItem'] = $mergedItems;
            $data['price_variance_amount'] = round($totalVariance, 2);

            if (! empty($receiptBacked['purchase_order_ids'])) {
                $data['purchase_order_ids'] = $receiptBacked['purchase_order_ids'];
                $data['selected_purchase_orders'] = $receiptBacked['purchase_order_ids'];
            }

            if (! empty($receiptBacked['from_model_id'])) {
                $data['from_model_type'] = PurchaseOrder::class;
                $data['from_model_id'] = $receiptBacked['from_model_id'];
            }

            if (! empty($receiptBacked['cabang_id'])) {
                $data['cabang_id'] = $receiptBacked['cabang_id'];
            }

            if (! empty($receiptBacked['currency_id'])) {
                $data['currency_id'] = $receiptBacked['currency_id'];
                $data['exchange_rate'] = $receiptBacked['exchange_rate'] ?? 1.0;
            }

            $data['other_fees'] = [];
            $data['receiptBiayaItems'] = $receiptBacked['receipt_fees'];
        } else {
            $poCurrencyContext = $this->currencyContextFromPurchaseOrderIds(
                $data['purchase_order_ids'] ?? $data['selected_purchase_orders'] ?? (! empty($data['from_model_id']) && ($data['from_model_type'] ?? null) === PurchaseOrder::class ? [$data['from_model_id']] : [])
            );

            if ($poCurrencyContext !== null) {
                $data['currency_id'] = $poCurrencyContext['currency_id'];
                $data['exchange_rate'] = $poCurrencyContext['exchange_rate'];
            }
        }

        $data['invoiceItem'] = $this->normalizeInvoiceItems($data['invoiceItem'] ?? []);

        $data['subtotal'] = $this->resolveSubtotal($data);
        $data['dpp'] = $data['subtotal'];

        $taxSummary = $this->resolveTaxSummaryFromFormData($data);
        $data['invoiceItem'] = $taxSummary['items'];
        $data['tax'] = $taxSummary['effective_rate'];
        $data['ppn_rate'] = $taxSummary['effective_rate'];
        $data['ppn_amount'] = $taxSummary['tax_amount'];
        if (empty($data['tipe_pajak']) && ! empty($taxSummary['all_non_tax'])) {
            $data['tipe_pajak'] = 'none';
        }

        $data['pph22_amount'] = (float) MoneyHelper::safeParse($data['pph22_amount'] ?? 0);
        $data['bea_masuk_amount'] = (float) MoneyHelper::safeParse($data['bea_masuk_amount'] ?? 0);

        $data['other_fee'] = $this->normalizeOtherFees($data);

        $otherFeeTotal = (float) collect($data['other_fee'])->sum(fn (array $fee) => (float) ($fee['amount'] ?? 0));
        $data['total'] = round(
            (float) $data['subtotal']
            + (float) $data['ppn_amount']
            + $otherFeeTotal
            + (float) $data['pph22_amount']
            + (float) $data['bea_masuk_amount'],
            2
        );

        $data['cabang_id'] = $this->resolveSourceCabangId($data) ?? ($data['cabang_id'] ?? null);

        return $data;
    }

    /**
     * Validate a receipt-backed purchase invoice and replace all source fields
     * with values resolved from the database.
     */
    public function validateReceiptBackedCreateData(array $data, bool $lockForUpdate = false): array
    {
        $selectedPurchaseOrderIds = collect($data['selected_purchase_orders'] ?? $data['purchase_order_ids'] ?? [])
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->unique()
            ->values();
        $selectedReceiptIds = collect($data['selected_purchase_receipts'] ?? $data['purchase_receipts'] ?? [])
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->unique()
            ->values();

        if ($selectedPurchaseOrderIds->isEmpty()) {
            throw ValidationException::withMessages([
                'selected_purchase_orders' => 'Minimal satu Purchase Order harus dipilih.',
            ]);
        }

        if ($selectedReceiptIds->isEmpty()) {
            throw ValidationException::withMessages([
                'selected_purchase_receipts' => 'Minimal satu Purchase Receipt harus dipilih.',
            ]);
        }

        $receiptQuery = PurchaseReceipt::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', $selectedReceiptIds);
        if ($lockForUpdate) {
            $receiptQuery->lockForUpdate();
        }

        $receiptsById = $receiptQuery->get()->keyBy('id');
        if ($receiptsById->count() !== $selectedReceiptIds->count()) {
            throw ValidationException::withMessages([
                'selected_purchase_receipts' => 'Satu atau lebih Purchase Receipt tidak ditemukan atau sudah tidak tersedia.',
            ]);
        }

        $receipts = $selectedReceiptIds->map(fn (int $id) => $receiptsById->get($id));
        if ($receipts->contains(fn (PurchaseReceipt $receipt) => ! in_array(strtolower((string) $receipt->status), ['partial', 'completed'], true))) {
            throw ValidationException::withMessages([
                'selected_purchase_receipts' => 'Purchase Receipt harus berstatus partial atau completed.',
            ]);
        }

        $receiptPurchaseOrderIds = $receipts
            ->pluck('purchase_order_id')
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->unique()
            ->values();

        if ($receiptPurchaseOrderIds->count() !== $selectedPurchaseOrderIds->count()
            || $receiptPurchaseOrderIds->diff($selectedPurchaseOrderIds)->isNotEmpty()
            || $selectedPurchaseOrderIds->diff($receiptPurchaseOrderIds)->isNotEmpty()) {
            throw ValidationException::withMessages([
                'selected_purchase_receipts' => 'Setiap receipt harus berasal dari Purchase Order yang dipilih, dan setiap Purchase Order harus memiliki receipt terpilih.',
            ]);
        }

        $purchaseOrderQuery = PurchaseOrder::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->with('supplier')
            ->whereIn('id', $receiptPurchaseOrderIds);
        if ($lockForUpdate) {
            $purchaseOrderQuery->lockForUpdate();
        }

        $purchaseOrders = $purchaseOrderQuery->get()->keyBy('id');
        if ($purchaseOrders->count() !== $receiptPurchaseOrderIds->count()) {
            throw ValidationException::withMessages([
                'selected_purchase_orders' => 'Satu atau lebih Purchase Order tidak ditemukan atau sudah tidak tersedia.',
            ]);
        }

        if ($purchaseOrders->contains(fn (PurchaseOrder $purchaseOrder) => ! in_array(strtolower((string) $purchaseOrder->status), ['approved', 'partially_received', 'completed'], true))) {
            throw ValidationException::withMessages([
                'selected_purchase_orders' => 'Purchase Order harus berstatus approved, partially received, atau completed.',
            ]);
        }

        $supplierId = is_numeric($data['selected_supplier'] ?? null)
            ? (int) $data['selected_supplier']
            : (is_numeric($data['supplier_id'] ?? null) ? (int) $data['supplier_id'] : null);
        if (! $supplierId || $purchaseOrders->contains(fn (PurchaseOrder $purchaseOrder) => (int) $purchaseOrder->supplier_id !== $supplierId)) {
            throw ValidationException::withMessages([
                'selected_supplier' => 'Supplier tidak sesuai dengan Purchase Order yang dipilih.',
            ]);
        }

        $orderRequestId = is_numeric($data['selected_order_request'] ?? null) ? (int) $data['selected_order_request'] : null;
        if ($orderRequestId && $purchaseOrders->contains(fn (PurchaseOrder $purchaseOrder) => $purchaseOrder->refer_model_type === OrderRequest::class && (int) $purchaseOrder->refer_model_id !== $orderRequestId)) {
            throw ValidationException::withMessages([
                'selected_order_request' => 'Order Request tidak sesuai dengan Purchase Order yang dipilih.',
            ]);
        }

        $requestedCabangId = is_numeric($data['cabang_id'] ?? null) ? (int) $data['cabang_id'] : null;
        $sourceCabangIds = $receipts->pluck('cabang_id')
            ->merge($purchaseOrders->map(fn (PurchaseOrder $purchaseOrder) => $purchaseOrder->cabang_id))
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->unique()
            ->values();
        if ($sourceCabangIds->count() !== 1) {
            throw ValidationException::withMessages([
                'cabang_id' => 'Purchase Order dan Purchase Receipt harus berasal dari satu cabang yang sama.',
            ]);
        }

        $cabangId = (int) $sourceCabangIds->first();
        if ($requestedCabangId && $requestedCabangId !== $cabangId) {
            throw ValidationException::withMessages([
                'cabang_id' => 'Cabang invoice harus sama dengan cabang Purchase Order dan Purchase Receipt.',
            ]);
        }

        $user = Auth::user();
        $canManageAllCabang = in_array('all', (array) ($user?->manage_type ?? []), true);
        if ($user && ! $canManageAllCabang && ! in_array((int) $cabangId, $user->cabangIds(), true)) {
            throw ValidationException::withMessages([
                'cabang_id' => 'Anda tidak memiliki akses untuk membuat invoice pada cabang sumber receipt.',
            ]);
        }

        $alreadyInvoicedReceiptIds = Invoice::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('status', '!=', Invoice::STATUS_CANCELLED)
            ->where('from_model_type', PurchaseOrder::class)
            ->whereNotNull('purchase_receipts')
            ->get(['purchase_receipts'])
            ->pluck('purchase_receipts')
            ->flatten()
            ->map(fn ($id) => (int) $id)
            ->intersect($selectedReceiptIds);
        if ($alreadyInvoicedReceiptIds->isNotEmpty()) {
            throw ValidationException::withMessages([
                'selected_purchase_receipts' => 'Satu atau lebih Purchase Receipt sudah digunakan pada invoice pembelian lain.',
            ]);
        }

        $supplierInvoiceNumber = trim((string) ($data['supplier_invoice_number'] ?? ''));
        if (!empty($supplierInvoiceNumber) && $supplierId) {
            $existing = Invoice::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('status', '!=', Invoice::STATUS_CANCELLED)
                ->where('from_model_type', PurchaseOrder::class)
                ->where('supplier_invoice_number', $supplierInvoiceNumber)
                ->where('supplier_id', $supplierId);
            if (!empty($data['id'])) {
                $existing->where('id', '!=', $data['id']);
            }
            if ($existing->exists()) {
                throw ValidationException::withMessages([
                    'supplier_invoice_number' => "Nomor invoice supplier '{$supplierInvoiceNumber}' sudah pernah digunakan untuk supplier ini.",
                ]);
            }
        }

        $taxInvoiceNumber = trim((string) ($data['tax_invoice_number'] ?? ''));
        if (!empty($taxInvoiceNumber)) {
            $existingTax = Invoice::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('status', '!=', Invoice::STATUS_CANCELLED)
                ->where('tax_invoice_number', $taxInvoiceNumber);
            if (!empty($data['id'])) {
                $existingTax->where('id', '!=', $data['id']);
            }
            if ($existingTax->exists()) {
                throw ValidationException::withMessages([
                    'tax_invoice_number' => "Nomor faktur pajak '{$taxInvoiceNumber}' sudah pernah digunakan pada invoice lain.",
                ]);
            }
        }

        // 3-Way Match Price Tolerance check (Issue #5)
        // Batas toleransi: 1% atau Rp 10.000 (mana yang lebih besar)
        $tolerancePct = 0.01; // 1%
        $toleranceMinNominal = 10000.0; // Rp 10.000

        if (! empty($data['invoiceItem']) && is_array($data['invoiceItem'])) {
            foreach ($data['invoiceItem'] as $item) {
                $poPrice = (float) ($item['po_price'] ?? $item['price'] ?? 0);
                $price = (float) MoneyHelper::safeParse($item['price'] ?? 0);
                $qty = (float) ($item['quantity'] ?? 1);
                $poLineTotal = round($poPrice * $qty, 2);
                $invoiceLineTotal = round($price * $qty, 2);
                $lineVariance = abs($invoiceLineTotal - $poLineTotal);
                $allowedTolerance = max($poLineTotal * $tolerancePct, $toleranceMinNominal);

                if ($lineVariance > $allowedTolerance) {
                    $prod = \App\Models\Product::find($item['product_id'] ?? null);
                    $prodName = $prod ? ($prod->sku ? "{$prod->sku} - {$prod->name}" : $prod->name) : 'Produk';
                    throw ValidationException::withMessages([
                        'invoiceItem' => "Selisih harga untuk '{$prodName}' (Invoice: Rp " . number_format($price, 2, ',', '.') . " vs PO: Rp " . number_format($poPrice, 2, ',', '.') . ") sebesar Rp " . number_format($lineVariance, 2, ',', '.') . " melebihi batas toleransi yang diizinkan (maksimal 1% atau Rp 10.000). Silakan revisi PO terlebih dahulu.",
                    ]);
                }
            }
        }

        $firstPurchaseOrder = $purchaseOrders->get($selectedPurchaseOrderIds->first());

        return array_merge($data, [
            'from_model_type' => PurchaseOrder::class,
            'from_model_id' => $selectedPurchaseOrderIds->first(),
            'purchase_order_ids' => $selectedPurchaseOrderIds->all(),
            'purchase_receipts' => $selectedReceiptIds->all(),
            'supplier_id' => $supplierId ?: $firstPurchaseOrder?->supplier_id,
            'supplier_name' => $firstPurchaseOrder?->supplier?->perusahaan,
            'supplier_phone' => $firstPurchaseOrder?->supplier?->phone ?? '',
            'cabang_id' => $cabangId,
        ]);
    }

    public function expectedReceiptBackedInvoiceData(Invoice $invoice): ?array
    {
        return $this->expectedReceiptBackedInvoiceDataFromReceiptIds($invoice->purchase_receipts ?? []);
    }

    public function expectedReceiptBackedInvoiceDataFromReceiptIds($receiptIds): ?array
    {
        $receiptIds = collect($receiptIds)
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->values();

        if ($receiptIds->isEmpty()) {
            return null;
        }

        $receipts = PurchaseReceipt::withoutGlobalScopes()
            ->with([
                'purchaseOrder.purchaseOrderItem.currency',
                'purchaseOrder.purchaseOrderItem.product.unit',
                'purchaseOrder.purchaseOrderCurrency.currency',
                'purchaseReceiptItem.purchaseOrderItem.currency',
                'purchaseReceiptItem.purchaseOrderItem.product.unit',
                'purchaseReceiptItem.product.unit',
                'purchaseReceiptBiaya.currency',
            ])
            ->whereIn('id', $receiptIds)
            ->get();

        $receiptOrder = $receiptIds->flip();
        $receipts = $receipts
            ->sortBy(fn (PurchaseReceipt $receipt) => $receiptOrder->get($receipt->id, PHP_INT_MAX))
            ->values();

        if ($receipts->isEmpty()) {
            return null;
        }

        $items = [];
        $receiptFees = [];
        $subtotal = 0.0;
        $taxAmount = 0.0;
        $currencySnapshots = collect();

        foreach ($receipts as $receipt) {
            $purchaseOrder = $receipt->purchaseOrder;

            foreach ($receipt->purchaseReceiptItem as $receiptItem) {
                $purchaseOrderItem = $this->resolvePurchaseOrderItemForReceiptItem($receiptItem, $purchaseOrder);

                if (! $purchaseOrderItem || ! $purchaseOrderItem->exists) {
                    continue;
                }

                // Qty yang sudah diretur (disetujui) sebelum ditagih tidak ikut difakturkan.
                $quantity = (float) ($receiptItem->qty_accepted ?? 0)
                    - app(\App\Services\PurchaseReturnService::class)->unbilledReturnedQuantityForReceiptItem((int) $receiptItem->id);
                if ($quantity <= 0) {
                    continue;
                }

                $line = $this->buildReceiptBackedInvoiceItem($receiptItem, $purchaseOrderItem, $quantity);
                $items[] = $line;
                $subtotal += (float) $line['total'];
                $taxAmount += (float) $line['tax_amount'];

                $currencySnapshots = $currencySnapshots->merge(
                    $this->resolvePurchaseOrderItemCurrencySnapshots($purchaseOrderItem, $purchaseOrder)
                );
            }

            foreach ($receipt->purchaseReceiptBiaya as $fee) {
                $amount = (float) MoneyHelper::safeParse($fee->total ?? 0);
                if ($amount <= 0) {
                    continue;
                }

                $feeCurrencyId = is_numeric($fee->currency_id ?? null) ? (int) $fee->currency_id : null;
                $feeExchangeRate = $this->resolvePurchaseOrderCurrencyRate($purchaseOrder, $feeCurrencyId);
                $currencySnapshots->push([
                    'currency_id' => $feeCurrencyId,
                    'exchange_rate' => $feeExchangeRate,
                ]);

                $receiptFees[] = [
                    'receipt_id' => $receipt->id,
                    'nama_biaya' => $fee->nama_biaya,
                    'name' => $fee->nama_biaya ?: 'Biaya Lain',
                    'amount' => $amount,
                    'total' => $amount,
                    'currency_id' => $feeCurrencyId,
                    'exchange_rate' => $feeExchangeRate,
                    'amount_original' => $amount,
                    'amount_idr' => round($amount * $feeExchangeRate, 2),
                ];
            }
        }

        $currencyContext = $this->assertSingleCurrencyContext($currencySnapshots);
        $currency = CurrencyConversionResolver::resolveCurrency($currencyContext['currency_id']);
        $subtotal = round($subtotal, 2);
        $taxAmount = round($taxAmount, 2);
        $otherFeeTotal = round((float) collect($receiptFees)->sum(fn (array $fee) => (float) ($fee['amount'] ?? 0)), 2);

        return [
            'receipt_ids' => $receiptIds->all(),
            'purchase_order_ids' => $receipts->pluck('purchase_order_id')->filter()->unique()->values()->all(),
            'from_model_id' => $receipts->pluck('purchase_order_id')->filter()->first(),
            'cabang_id' => $receipts->pluck('cabang_id')->filter()->first(),
            'invoice_items' => $items,
            'receipt_fees' => $receiptFees,
            'currency_id' => $currencyContext['currency_id'],
            'currency_code' => $currency?->code ?? 'IDR',
            'currency_symbol' => $currency?->symbol ?? 'Rp',
            'exchange_rate' => $currencyContext['exchange_rate'],
            'subtotal' => $subtotal,
            'dpp' => $subtotal,
            'ppn_amount' => $taxAmount,
            'ppn_rate' => $subtotal > 0 ? round(($taxAmount / $subtotal) * 100, 6) : 0.0,
            'other_fee_total' => $otherFeeTotal,
            'total' => round($subtotal + $taxAmount + $otherFeeTotal, 2),
        ];
    }

    public function auditReceiptBackedInvoice(Invoice $invoice): array
    {
        $invoice->loadMissing('invoiceItem.product', 'accountPayable');

        $expected = $this->expectedReceiptBackedInvoiceData($invoice);
        $currentItems = $invoice->invoiceItem->map(fn ($item) => [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'product' => $item->product?->name,
            'quantity' => (float) $item->quantity,
            'price' => (float) $item->price,
            'subtotal' => (float) $item->subtotal,
            'total' => (float) $item->total,
            'tax_rate' => (float) $item->tax_rate,
            'tax_amount' => (float) $item->tax_amount,
        ])->values()->all();

        if ($expected === null) {
            return [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'receipt_backed' => false,
                'is_mismatched' => false,
                'current_items' => $currentItems,
                'expected_items' => [],
                'current' => [
                    'subtotal' => (float) $invoice->subtotal,
                    'dpp' => (float) $invoice->dpp,
                    'ppn_rate' => (float) $invoice->ppn_rate,
                    'total' => (float) $invoice->total,
                    'account_payable_total' => (float) ($invoice->accountPayable?->total_original ?? $invoice->accountPayable?->total ?? 0),
                ],
                'expected' => null,
            ];
        }

        $expectedItems = collect($expected['invoice_items'])->map(fn (array $item) => [
            'product_id' => $item['product_id'],
            'quantity' => (float) $item['quantity'],
            'price' => (float) $item['price'],
            'subtotal' => (float) $item['subtotal'],
            'total' => (float) $item['total'],
            'tax_rate' => (float) $item['tax_rate'],
            'tax_amount' => (float) $item['tax_amount'],
        ])->values()->all();

        $itemsMismatch = count($currentItems) !== count($expectedItems);
        if (! $itemsMismatch) {
            foreach ($expectedItems as $index => $expectedItem) {
                $currentItem = $currentItems[$index] ?? [];
                foreach (['product_id', 'quantity', 'price', 'subtotal', 'total', 'tax_rate', 'tax_amount'] as $key) {
                    $currentValue = $key === 'product_id' ? (int) ($currentItem[$key] ?? 0) : (float) ($currentItem[$key] ?? 0);
                    $expectedValue = $key === 'product_id' ? (int) $expectedItem[$key] : (float) $expectedItem[$key];
                    $tolerance = $key === 'product_id' ? 0 : 0.01;
                    if (abs($currentValue - $expectedValue) > $tolerance) {
                        $itemsMismatch = true;
                        break 2;
                    }
                }
            }
        }

        $currentTotal = (float) $invoice->total;
        $expectedTotal = (float) $expected['total'];

        return [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'receipt_backed' => true,
            'is_mismatched' => $itemsMismatch
                || abs((float) $invoice->subtotal - (float) $expected['subtotal']) > 0.01
                || abs((float) $invoice->dpp - (float) $expected['dpp']) > 0.01
                || abs((float) $invoice->ppn_rate - (float) $expected['ppn_rate']) > 0.01
                || abs($currentTotal - $expectedTotal) > 0.01
                || abs((float) ($invoice->accountPayable?->total_original ?? $invoice->accountPayable?->total ?? 0) - $expectedTotal) > 0.01,
            'current_items' => $currentItems,
            'expected_items' => $expectedItems,
            'current' => [
                'subtotal' => (float) $invoice->subtotal,
                'dpp' => (float) $invoice->dpp,
                'ppn_rate' => (float) $invoice->ppn_rate,
                'ppn_amount' => (float) $invoice->ppn_amount,
                'total' => $currentTotal,
                'account_payable_total' => (float) ($invoice->accountPayable?->total_original ?? $invoice->accountPayable?->total ?? 0),
                'account_payable_remaining' => (float) ($invoice->accountPayable?->remaining_original ?? $invoice->accountPayable?->remaining ?? 0),
            ],
            'expected' => [
                'subtotal' => (float) $expected['subtotal'],
                'dpp' => (float) $expected['dpp'],
                'ppn_rate' => (float) $expected['ppn_rate'],
                'ppn_amount' => (float) $expected['ppn_amount'],
                'total' => $expectedTotal,
            ],
        ];
    }

    public function repairReceiptBackedInvoice(Invoice $invoice, bool $reverseExistingJournals = true): Invoice
    {
        return DB::transaction(function () use ($invoice, $reverseExistingJournals): Invoice {
            $invoice = Invoice::withoutGlobalScopes()
                ->with('invoiceItem', 'accountPayable')
                ->lockForUpdate()
                ->findOrFail($invoice->id);

            $expected = $this->expectedReceiptBackedInvoiceData($invoice);
            if ($expected === null) {
                throw new \RuntimeException("Invoice {$invoice->id} tidak memiliki purchase receipt yang dapat dijadikan source of truth.");
            }
            if (! empty($invoice->tax_adjustment)) {
                throw new \RuntimeException("Faktur {$invoice->invoice_number} sudah disamakan dengan Faktur Pajak supplier oleh Finance (DPP/PPN), "
                    . 'sehingga tidak diperbaiki otomatis. Solusi: periksa manual bersama Finance Manager.');
            }

            $hasOpenJournal = false;
            if ($reverseExistingJournals) {
                $hasOpenJournal = JournalEntry::withoutGlobalScopes()
                    ->where('source_type', Invoice::class)
                    ->where('source_id', $invoice->id)
                    ->where('is_reversal', false)
                    ->whereNull('reversal_of_transaction_id')
                    ->exists();

                if ($hasOpenJournal) {
                    app(LedgerPostingService::class)->reverseInvoiceJournalEntries($invoice);
                }
            }

            self::withoutObserverPosting(function () use ($invoice, $expected): void {
                $invoice->invoiceItem()->delete();

                foreach ($expected['invoice_items'] as $item) {
                    $invoice->invoiceItem()->create($item);
                }

                $invoice->forceFill([
                    'from_model_type' => PurchaseOrder::class,
                    'from_model_id' => $expected['from_model_id'] ?? $invoice->from_model_id,
                    'purchase_order_ids' => $expected['purchase_order_ids'],
                    'currency_id' => $expected['currency_id'] ?? $invoice->currency_id,
                    'exchange_rate' => $expected['exchange_rate'] ?? $invoice->exchange_rate ?? 1,
                    'subtotal' => $expected['subtotal'],
                    'dpp' => $expected['dpp'],
                    'tax' => $expected['ppn_rate'],
                    'ppn_rate' => $expected['ppn_rate'],
                    'other_fee' => $expected['receipt_fees'],
                    'total' => $expected['total'],
                    'cabang_id' => $expected['cabang_id'] ?? $invoice->cabang_id,
                ])->save();
            });

            $fresh = $invoice->fresh(['invoiceItem', 'accountPayable']);

            // For repair, always sync AP regardless of draft status — we are correcting
            // potentially corrupted legacy data that may already have an AP record.
            $repairedFull = $this->finaliseInvoice($fresh, replaceExistingJournals: false);

            // If the invoice is still in DRAFT after finaliseInvoice (which skips AP for
            // draft), explicitly sync the AP so the repair always corrects the balance.
            if (strtolower((string) $repairedFull->status) === Invoice::STATUS_DRAFT) {
                $this->syncAccountPayable(
                    $repairedFull->fresh(),
                    (float) $repairedFull->total,
                    $repairedFull->cabang_id
                );
            }

            if ($hasOpenJournal && strtolower((string) $repairedFull->status) === Invoice::STATUS_DRAFT) {
                app(LedgerPostingService::class)->postInvoice(
                    $repairedFull->fresh(),
                    allowRepostAfterReversal: true
                );
            }

            return $repairedFull->fresh(['invoiceItem', 'accountPayable']);
        });
    }

    public function normalizeInvoiceItems(array $items): array
    {
        return collect($items)
            ->map(function (array $item): array {
                $quantity = (float) ($item['quantity'] ?? 0);
                $price = (float) MoneyHelper::safeParse($item['price'] ?? 0);
                $total = (float) MoneyHelper::safeParse($item['total'] ?? 0);

                if ($total <= 0 && $quantity > 0 && $price > 0) {
                    $total = round($quantity * $price, 2);
                }

                $item['quantity'] = $quantity;
                $item['price'] = $price;
                $item['po_price'] = isset($item['po_price']) ? (float) MoneyHelper::safeParse($item['po_price']) : $price;
                $item['total'] = $total;
                $item['subtotal'] = (float) MoneyHelper::safeParse($item['subtotal'] ?? $total);
                $item['tax_rate'] = (float) MoneyHelper::safeParse($item['tax_rate'] ?? 0);
                $item['tax_amount'] = (float) MoneyHelper::safeParse($item['tax_amount'] ?? 0);
                $item['discount'] = (float) MoneyHelper::safeParse($item['discount'] ?? 0);
                unset($item['price_display'], $item['total_display']);

                return $item;
            })
            ->values()
            ->all();
    }

    public function finaliseInvoice(Invoice $invoice, bool $replaceExistingJournals = true): Invoice
    {
        return DB::transaction(function () use ($invoice, $replaceExistingJournals): Invoice {
            $invoice->refresh();

            // Penyesuaian Faktur Pajak (Finance) dilepas dulu agar hitung ulang mulai dari angka sistem, lalu diterapkan lagi
            $taxAdjustment = $invoice->tax_adjustment;
            if (! empty($taxAdjustment)) {
                app(PurchaseInvoiceTaxAdjustment::class)->apply($invoice, null, null, null, authorized: true);
                $invoice->refresh();
            }

            $itemSubtotal = (float) $invoice->invoiceItem()->sum('total');
            $subtotal = $itemSubtotal > 0 ? $itemSubtotal : (float) $invoice->subtotal;
            $taxSummary = $this->resolveTaxSummaryForInvoice($invoice->fresh('invoiceItem'), persistItems: true);
            $ppnRate = $taxSummary['effective_rate'];
            $ppnAmount = $taxSummary['tax_amount'];
            $otherFeeTotal = (float) $invoice->other_fee_total;
            $total = round(
                $subtotal
                + $ppnAmount
                + $otherFeeTotal
                + (float) ($invoice->pph22_amount ?? 0)
                + (float) ($invoice->bea_masuk_amount ?? 0),
                2
            );

            $cabangId = $this->resolveInvoiceCabangId($invoice) ?? $invoice->cabang_id;

            $totalVariance = 0.0;
            foreach ($invoice->invoiceItem as $item) {
                if ($item->po_price !== null && (float) $item->po_price > 0) {
                    $totalVariance += round(((float)$item->price - (float)$item->po_price) * (float)$item->quantity, 2);
                }
            }

            $invoice->forceFill([
                'subtotal' => $subtotal,
                'dpp' => $subtotal,
                'tax' => $ppnRate,
                'ppn_rate' => $ppnRate,
                'total' => $total,
                'price_variance_amount' => round($totalVariance, 2),
                'cabang_id' => $cabangId,
            ])->saveQuietly();

            if (! empty($taxAdjustment)) {
                app(PurchaseInvoiceTaxAdjustment::class)->apply(
                    $invoice, (float) $taxAdjustment['faktur_dpp'], (float) $taxAdjustment['faktur_ppn'], null, authorized: true,
                    keepAudit: $taxAdjustment
                );
                $invoice->refresh();
                $total = (float) $invoice->total;
            }

            // Only sync AP and post journals if invoice is NOT in draft status
            if (strtolower((string) $invoice->status) !== Invoice::STATUS_DRAFT) {
                $this->syncAccountPayable($invoice->fresh(), $total, $cabangId);

                if ($replaceExistingJournals) {
                    JournalEntry::withoutGlobalScopes()
                        ->where('source_type', Invoice::class)
                        ->where('source_id', $invoice->id)
                        ->where('is_reversal', false)
                        ->forceDelete();
                }

                app(LedgerPostingService::class)->postInvoice($invoice->fresh(), allowRepostAfterReversal: ! $replaceExistingJournals);

                // Landed cost v2 Step 1: biaya supplier "masuk HPP" diserap ke HPP barang invoice ini (sekali per invoice)
                app(PurchaseCostService::class)->postSupplierFees($invoice->fresh(), auth()->id());
            }

            return $invoice->fresh(['invoiceItem', 'accountPayable']);
        });
    }

    public function postAndApproveInvoice(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice): Invoice {
            $invoice->forceFill(['status' => Invoice::STATUS_SENT])->saveQuietly();
            return $this->finaliseInvoice($invoice);
        });
    }

    public function auditInvoice(Invoice $invoice): array
    {
        $invoice->loadMissing('invoiceItem', 'accountPayable');

        $expectedSubtotal = (float) $invoice->invoiceItem->sum('total');
        if ($expectedSubtotal <= 0) {
            $expectedSubtotal = $this->expectedSubtotalFromReceipts($invoice);
        }

        $taxSummary = $this->resolveTaxSummaryForInvoice($invoice);
        $expectedPpn = $taxSummary['tax_amount'];
        $expectedTotal = round(
            $expectedSubtotal
            + $expectedPpn
            + (float) $invoice->other_fee_total
            + (float) ($invoice->pph22_amount ?? 0)
            + (float) ($invoice->bea_masuk_amount ?? 0),
            2
        );
        $expectedCabangId = $this->resolveInvoiceCabangId($invoice) ?? $invoice->cabang_id;

        $journalEntries = JournalEntry::withoutGlobalScopes()
            ->where('source_type', Invoice::class)
            ->where('source_id', $invoice->id)
            ->where('is_reversal', false)
            ->whereNull('reversal_of_transaction_id')
            ->get();

        return [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'current' => [
                'subtotal' => (float) $invoice->subtotal,
                'dpp' => (float) $invoice->dpp,
                'total' => (float) $invoice->total,
                'cabang_id' => $invoice->cabang_id,
                'account_payable_total' => (float) ($invoice->accountPayable?->total ?? 0),
                'journal_debit' => (float) $journalEntries->sum('debit'),
                'journal_credit' => (float) $journalEntries->sum('credit'),
            ],
            'expected' => [
                'subtotal' => $expectedSubtotal,
                'dpp' => $expectedSubtotal,
                'ppn_amount' => $expectedPpn,
                'ppn_rate' => $taxSummary['effective_rate'],
                'total' => $expectedTotal,
                'cabang_id' => $expectedCabangId,
            ],
            'is_mismatched' => abs((float) $invoice->subtotal - $expectedSubtotal) > 0.01
                || abs((float) $invoice->total - $expectedTotal) > 0.01
                || abs((float) ($invoice->ppn_rate ?? 0) - (float) $taxSummary['effective_rate']) > 0.01
                || (int) ($invoice->cabang_id ?? 0) !== (int) ($expectedCabangId ?? 0)
                || abs((float) ($invoice->accountPayable?->total ?? 0) - $expectedTotal) > 0.01,
        ];
    }

    protected function resolveTaxSummaryFromFormData(array $data): array
    {
        $items = $data['invoiceItem'] ?? [];
        $sourceLines = $this->sourceTaxLinesFromReceiptIds($data['purchase_receipts'] ?? $data['selected_purchase_receipts'] ?? []);

        if ($sourceLines->isEmpty()) {
            $purchaseOrderIds = collect($data['purchase_order_ids'] ?? $data['selected_purchase_orders'] ?? [])
                ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
                ->filter()
                ->values();

            if ($purchaseOrderIds->isEmpty() && ! empty($data['from_model_id']) && ($data['from_model_type'] ?? null) === PurchaseOrder::class) {
                $purchaseOrderIds = collect([(int) $data['from_model_id']]);
            }

            $sourceLines = $this->sourceTaxLinesFromPurchaseOrderIds($purchaseOrderIds);
        }

        $defaultPpnRate = $sourceLines->isEmpty()
            ? (float) MoneyHelper::safeParse($data['ppn_rate'] ?? $data['tax'] ?? 0)
            : null;

        return $this->applyTaxLinesToItems($items, $sourceLines, $defaultPpnRate, (float) ($data['subtotal'] ?? 0));
    }

    protected function resolveTaxSummaryForInvoice(Invoice $invoice, bool $persistItems = false): array
    {
        $invoice->loadMissing('invoiceItem');
        $sourceLines = $this->sourceTaxLinesFromReceiptIds($invoice->purchase_receipts ?? []);

        if ($sourceLines->isEmpty() && $invoice->from_model_type === PurchaseOrder::class && $invoice->from_model_id) {
            $sourceLines = $this->sourceTaxLinesFromPurchaseOrderIds([(int) $invoice->from_model_id]);
        }

        $defaultPpnRate = $sourceLines->isEmpty()
            ? (float) ($invoice->ppn_rate ?? $invoice->tax ?? 0)
            : null;

        $summary = $this->applyTaxLinesToItems($invoice->invoiceItem->map(fn ($item) => [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'quantity' => $item->quantity,
            'price' => $item->price,
            'subtotal' => $item->subtotal,
            'total' => $item->total,
            'tax_rate' => $item->tax_rate,
            'tax_amount' => $item->tax_amount,
            'discount' => $item->discount,
        ])->all(), $sourceLines, $defaultPpnRate, (float) ($invoice->subtotal ?? 0));

        foreach ($summary['items'] as $item) {
            if ($persistItems && ! empty($item['id'])) {
                $invoice->invoiceItem()
                    ->whereKey($item['id'])
                    ->update([
                        'tax_rate' => $item['tax_rate'],
                        'tax_amount' => $item['tax_amount'],
                        'subtotal' => $item['subtotal'],
                    ]);
            }
        }

        return $summary;
    }

    protected function applyTaxLinesToItems(array $items, \Illuminate\Support\Collection $sourceLines, ?float $defaultPpnRate = null, float $fallbackSubtotal = 0): array
    {
        $remainingLines = $sourceLines->values();
        $taxAmount = 0.0;
        $subtotal = 0.0;
        $hasSourceLines = $sourceLines->isNotEmpty();

        $items = collect($items)->map(function (array $item) use (&$remainingLines, &$taxAmount, &$subtotal, $hasSourceLines, $defaultPpnRate): array {
            $lineTotal = (float) MoneyHelper::safeParse($item['total'] ?? $item['subtotal'] ?? 0);
            $sourceIndex = $remainingLines->search(fn (array $line) => (int) ($line['product_id'] ?? 0) === (int) ($item['product_id'] ?? 0));
            $sourceLine = $sourceIndex === false ? null : $remainingLines->get($sourceIndex);

            if ($sourceLine) {
                $remainingLines->forget($sourceIndex);
                $taxRate = $this->resolveSourceTaxRate($sourceLine['tax_rate'] ?? 0, $sourceLine['tipe_pajak'] ?? null);
                if ($taxRate > 100 && $lineTotal > 0) {
                    $lineTaxAmount = $taxRate;
                    $taxRate = min(100.0, round(($lineTaxAmount / $lineTotal) * 100, 2));
                } else {
                    $taxRate = min(100.0, max(0.0, $taxRate));
                    $lineTaxAmount = round($lineTotal * \App\Support\LineAmounts::effectiveRate($taxRate) / 100, 2);
                }
            } else {
                $taxRate = (float) MoneyHelper::safeParse($item['tax_rate'] ?? 0);
                if (! $hasSourceLines && $taxRate <= 0 && $defaultPpnRate !== null) {
                    $taxRate = $defaultPpnRate;
                }
                if ($taxRate > 100 && $lineTotal > 0) {
                    $taxRate = min(100.0, round(($taxRate / $lineTotal) * 100, 2));
                } else {
                    $taxRate = min(100.0, max(0.0, $taxRate));
                }
                $lineTaxAmount = (float) MoneyHelper::safeParse($item['tax_amount'] ?? 0);
                if ($lineTaxAmount <= 0 && $lineTotal > 0 && $taxRate > 0) {
                    $lineTaxAmount = round($lineTotal * \App\Support\LineAmounts::effectiveRate($taxRate) / 100, 2);
                }
            }

            $item['subtotal'] = $lineTotal;
            $item['total'] = $lineTotal;
            $item['tax_rate'] = $taxRate;
            $item['tax_amount'] = $lineTaxAmount;

            $subtotal += $lineTotal;
            $taxAmount += $lineTaxAmount;

            return $item;
        })->values()->all();

        if (empty($items) && $fallbackSubtotal > 0 && $defaultPpnRate !== null) {
            $subtotal = $fallbackSubtotal;
            $taxAmount = round($fallbackSubtotal * $defaultPpnRate / 100, 2);
        }

        $allNonTax = $hasSourceLines
            && $sourceLines->every(fn (array $line) => $this->isNonTaxType($line['tipe_pajak'] ?? null));

        return [
            'items' => $items,
            'tax_amount' => round($taxAmount, 2),
            'effective_rate' => $subtotal > 0 ? round(($taxAmount / $subtotal) * 100, 6) : 0.0,
            'all_non_tax' => $allNonTax,
        ];
    }

    protected function sourceTaxLinesFromReceiptIds($receiptIds): \Illuminate\Support\Collection
    {
        $receiptIds = collect($receiptIds)
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->values();

        if ($receiptIds->isEmpty()) {
            return collect();
        }

        return PurchaseReceipt::withoutGlobalScopes()
            ->with('purchaseReceiptItem.purchaseOrderItem')
            ->whereIn('id', $receiptIds)
            ->get()
            ->flatMap(fn (PurchaseReceipt $receipt) => $receipt->purchaseReceiptItem->map(fn ($item) => [
                'product_id' => $item->product_id,
                'quantity' => (float) ($item->qty_accepted ?? 0),
                'tax_rate' => $this->resolveSourceTaxRate($item->purchaseOrderItem?->tax, $item->purchaseOrderItem?->tipe_pajak),
                'tipe_pajak' => $item->purchaseOrderItem?->tipe_pajak,
            ]))
            ->values();
    }

    protected function resolvePurchaseOrderItemForReceiptItem($receiptItem, ?PurchaseOrder $purchaseOrder): ?\App\Models\PurchaseOrderItem
    {
        if ($receiptItem?->purchaseOrderItem?->exists) {
            return $receiptItem->purchaseOrderItem;
        }

        if ($purchaseOrder && is_numeric($receiptItem?->purchase_order_item_id ?? null)) {
            $item = $purchaseOrder->purchaseOrderItem->firstWhere('id', (int) $receiptItem->purchase_order_item_id);
            if ($item) {
                return $item;
            }
        }

        return $purchaseOrder?->purchaseOrderItem?->firstWhere('product_id', $receiptItem?->product_id);
    }

    protected function buildReceiptBackedInvoiceItem($receiptItem, \App\Models\PurchaseOrderItem $purchaseOrderItem, float $quantity): array
    {
        $unitPrice = (float) ($purchaseOrderItem->unit_price ?? 0);
        $taxRate = $this->resolveSourceTaxRate($purchaseOrderItem->tax, $purchaseOrderItem->tipe_pajak);
        $dppUnitPrice = \App\Support\JournalCurrencyAmountResolver::purchaseOrderItemDppUnitPrice($purchaseOrderItem);

        $lineTotal = round($dppUnitPrice * $quantity, 2);
        $lineTaxAmount = round($lineTotal * (\App\Support\LineAmounts::effectiveRate($taxRate) / 100), 2);   // 12% → 11% efektif (PMK 131/2024)

        $product = $receiptItem->product ?? $purchaseOrderItem->product ?? null;

        return [
            'purchase_receipt_item_id' => (int) $receiptItem->id,
            'product_id' => $receiptItem->product_id,
            'product_name' => $product?->name ?? 'Produk #' . $receiptItem->product_id,
            'sku' => $product?->sku ?? '-',
            'uom' => $product?->unit?->name ?? $product?->uom?->name ?? 'Pcs',
            'po_price' => $unitPrice,
            'quantity' => $quantity,
            'price' => round($dppUnitPrice, 10),
            'discount' => 0,
            'tax_rate' => $taxRate,
            'tax_amount' => $lineTaxAmount,
            'subtotal' => $lineTotal,
            'total' => $lineTotal,
        ];
    }

    /**
     * Parse harga item yang dikirim form: untuk valas, string numerik standar (mis. "5.505")
     * dipertahankan sebagai desimal agar tidak dianggap pemisah ribuan Indonesia.
     */
    protected function parseSubmittedItemPrice(mixed $value, bool $isForeignCurrency = false): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if ($isForeignCurrency && is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && is_numeric($trimmed)) {
                return (float) $trimmed;
            }
        }

        return (float) MoneyHelper::safeParse($value);
    }

    protected function resolvePurchaseOrderItemCurrencySnapshots(\App\Models\PurchaseOrderItem $item, ?PurchaseOrder $purchaseOrder): \Illuminate\Support\Collection
    {
        $currencyId = is_numeric($item->currency_id ?? null) ? (int) $item->currency_id : null;

        // Jika item PO punya currency_id yang jelas, hanya ambil kurs untuk mata uang item itu
        // agar baris mata uang lain di purchase_order_currencies (mis. IDR bawaan header) tidak memicu multi-currency palsu.
        if ($currencyId && CurrencyConversionResolver::resolveCurrency($currencyId)) {
            return collect([[
                'currency_id' => $currencyId,
                'exchange_rate' => $this->resolvePurchaseOrderCurrencyRate($purchaseOrder, $currencyId),
            ]]);
        }

        $purchaseOrder?->loadMissing('purchaseOrderCurrency');
        $poCurrencySnapshots = $purchaseOrder?->purchaseOrderCurrency
            ?->map(fn ($poCurrency) => [
                'currency_id' => is_numeric($poCurrency->currency_id ?? null) ? (int) $poCurrency->currency_id : null,
                'exchange_rate' => (float) ($poCurrency->nominal ?? 1),
            ])
            ->filter(fn (array $snapshot) => ! empty($snapshot['currency_id']))
            ->values() ?? collect();

        if ($poCurrencySnapshots->isNotEmpty()) {
            return $poCurrencySnapshots;
        }

        return collect([[
            'currency_id' => CurrencyConversionResolver::resolveCurrencyIdByCode('IDR'),
            'exchange_rate' => 1.0,
        ]]);
    }

    protected function resolvePurchaseOrderCurrencyRate(?PurchaseOrder $purchaseOrder, ?int $currencyId): float
    {
        if (! $currencyId) {
            return 1.0;
        }

        $purchaseOrder?->loadMissing('purchaseOrderCurrency');
        $poCurrency = $purchaseOrder?->purchaseOrderCurrency?->firstWhere('currency_id', $currencyId);
        $rate = (float) ($poCurrency?->nominal ?? CurrencyConversionResolver::resolveRate($currencyId));

        return $rate > 0 ? $rate : 1.0;
    }

    protected function assertSingleCurrencyContext(\Illuminate\Support\Collection $snapshots): array
    {
        $normalized = $snapshots
            ->map(function (array $snapshot): array {
                $currencyId = is_numeric($snapshot['currency_id'] ?? null) ? (int) $snapshot['currency_id'] : null;
                $exchangeRate = (float) ($snapshot['exchange_rate'] ?? CurrencyConversionResolver::resolveRate($currencyId));

                return [
                    'currency_id' => $currencyId,
                    'exchange_rate' => $exchangeRate > 0 ? $exchangeRate : 1.0,
                ];
            })
            ->unique(fn (array $snapshot) => ($snapshot['currency_id'] ?? 'null') . ':' . number_format((float) $snapshot['exchange_rate'], 8, '.', ''))
            ->values();

        if ($normalized->count() > 1) {
            throw ValidationException::withMessages([
                'currency_id' => 'Purchase invoice hanya boleh berisi satu mata uang dan satu rate. Pisahkan receipt/PO multi-currency ke invoice berbeda.',
            ]);
        }

        return $normalized->first() ?? [
            'currency_id' => CurrencyConversionResolver::resolveCurrencyIdByCode('IDR'),
            'exchange_rate' => 1.0,
        ];
    }

    public function currencyContextFromPurchaseOrderIds($purchaseOrderIds): ?array
    {
        $purchaseOrderIds = collect($purchaseOrderIds)
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->values();

        if ($purchaseOrderIds->isEmpty()) {
            return null;
        }

        $purchaseOrders = PurchaseOrder::withoutGlobalScopes()
            ->with(['purchaseOrderItem', 'purchaseOrderCurrency'])
            ->whereIn('id', $purchaseOrderIds)
            ->get();

        if ($purchaseOrders->isEmpty()) {
            return null;
        }

        $snapshots = $purchaseOrders->flatMap(function (PurchaseOrder $purchaseOrder) {
            if ($purchaseOrder->purchaseOrderItem->isEmpty() && $purchaseOrder->purchaseOrderCurrency->isNotEmpty()) {
                return $purchaseOrder->purchaseOrderCurrency
                    ->map(fn ($poCurrency) => [
                        'currency_id' => is_numeric($poCurrency->currency_id ?? null) ? (int) $poCurrency->currency_id : null,
                        'exchange_rate' => (float) ($poCurrency->nominal ?? 1),
                    ])
                    ->filter(fn (array $snapshot) => ! empty($snapshot['currency_id']))
                    ->values();
            }

            return $purchaseOrder->purchaseOrderItem->flatMap(
                fn ($item) => $this->resolvePurchaseOrderItemCurrencySnapshots($item, $purchaseOrder)
            );
        });

        return $this->assertSingleCurrencyContext($snapshots);
    }

    protected function sourceTaxLinesFromPurchaseOrderIds($purchaseOrderIds): \Illuminate\Support\Collection
    {
        $purchaseOrderIds = collect($purchaseOrderIds)
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->values();

        if ($purchaseOrderIds->isEmpty()) {
            return collect();
        }

        return PurchaseOrder::withoutGlobalScopes()
            ->with('purchaseOrderItem')
            ->whereIn('id', $purchaseOrderIds)
            ->get()
            ->flatMap(fn (PurchaseOrder $purchaseOrder) => $purchaseOrder->purchaseOrderItem->map(fn ($item) => [
                'product_id' => $item->product_id,
                'quantity' => (float) ($item->quantity ?? 0),
                'tax_rate' => $this->resolveSourceTaxRate($item->tax, $item->tipe_pajak),
                'tipe_pajak' => $item->tipe_pajak,
            ]))
            ->values();
    }

    protected function isNonTaxType(?string $tipePajak): bool
    {
        $raw = strtolower(trim((string) $tipePajak));
        if ($raw === '' || $raw === 'null') {
            return false;
        }

        return TaxService::normalizeType($tipePajak) === 'Non Pajak';
    }

    protected function resolveSourceTaxRate(mixed $rawTaxRate, ?string $tipePajak): float
    {
        if ($this->isNonTaxType($tipePajak)) {
            return 0.0;
        }

        return max(0.0, (float) ($rawTaxRate ?? 0));
    }

    public function repairInvoice(Invoice $invoice, bool $reverseExistingJournals = true): Invoice
    {
        return DB::transaction(function () use ($invoice, $reverseExistingJournals): Invoice {
            $hasJournal = false;
            if ($reverseExistingJournals) {
                $hasJournal = JournalEntry::withoutGlobalScopes()
                    ->where('source_type', Invoice::class)
                    ->where('source_id', $invoice->id)
                    ->where('is_reversal', false)
                    ->whereNull('reversal_of_transaction_id')
                    ->exists();

                if ($hasJournal) {
                    app(LedgerPostingService::class)->reverseInvoiceJournalEntries($invoice);
                }
            }

            $repaired = $this->finaliseInvoice($invoice, replaceExistingJournals: false);

            if ($hasJournal || ($invoice->accountPayable && $invoice->accountPayable->exists) || strtolower((string) $repaired->status) === Invoice::STATUS_DRAFT) {
                $this->syncAccountPayable(
                    $repaired->fresh(),
                    (float) $repaired->total,
                    $repaired->cabang_id
                );
            }

            if ($hasJournal && strtolower((string) $repaired->status) === Invoice::STATUS_DRAFT) {
                app(LedgerPostingService::class)->postInvoice(
                    $repaired->fresh(),
                    allowRepostAfterReversal: true
                );
            }

            return $repaired->fresh(['invoiceItem', 'accountPayable']);
        });
    }

    protected function resolveSubtotal(array $data): float
    {
        $itemSubtotal = (float) collect($data['invoiceItem'] ?? [])
            ->sum(fn (array $item) => (float) MoneyHelper::safeParse($item['total'] ?? 0));

        if ($itemSubtotal > 0) {
            return round($itemSubtotal, 2);
        }

        return round((float) MoneyHelper::safeParse($data['subtotal'] ?? $data['dpp'] ?? 0), 2);
    }

    protected function normalizeOtherFees(array $data): array
    {
        $otherFees = [];
        if (isset($data['other_fees']) && is_array($data['other_fees'])) {
            $otherFees = array_merge($otherFees, $data['other_fees']);
        }
        if (isset($data['receiptBiayaItems']) && is_array($data['receiptBiayaItems'])) {
            $otherFees = array_merge($otherFees, $data['receiptBiayaItems']);
        }

        return collect($otherFees)
            ->map(function (array $fee): ?array {
                $amount = (float) MoneyHelper::safeParse($fee['total'] ?? $fee['amount'] ?? 0);

                if ($amount <= 0) {
                    return null;
                }

                return [
                    'name' => $fee['nama_biaya'] ?? $fee['name'] ?? 'Biaya Lain',
                    'amount' => $amount,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    protected function syncAccountPayable(Invoice $invoice, float $total, ?int $cabangId): void
    {
        if ($invoice->from_model_type !== PurchaseOrder::class) {
            return;
        }

        $supplierId = $invoice->fromModel?->supplier_id;
        if (! $supplierId) {
            return;
        }

        $accountPayable = AccountPayable::firstOrNew(['invoice_id' => $invoice->id]);
        $currencyId = is_numeric($invoice->currency_id ?? null) ? (int) $invoice->currency_id : CurrencyConversionResolver::resolveCurrencyIdByCode('IDR');
        $exchangeRate = (float) ($invoice->exchange_rate ?? CurrencyConversionResolver::resolveRate($currencyId));
        $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;

        $totalOriginal = round($total, 4);
        $paidOriginal = $accountPayable->exists
            ? (float) ($accountPayable->paid_original ?? (($accountPayable->paid ?? 0) / $exchangeRate))
            : 0.0;
        $remainingOriginal = max(0, $totalOriginal - $paidOriginal);

        $totalIdr = round($totalOriginal * $exchangeRate, 2);
        $paidIdr = round($paidOriginal * $exchangeRate, 2);
        $remainingIdr = max(0, round($remainingOriginal * $exchangeRate, 2));

        $accountPayable->fill([
            'supplier_id' => $supplierId,
            'currency_id' => $currencyId,
            'exchange_rate' => $exchangeRate,
            'total_original' => $totalOriginal,
            'paid_original' => $paidOriginal,
            'remaining_original' => $remainingOriginal,
            'total' => $totalIdr,
            'paid' => $paidIdr,
            'remaining' => $remainingIdr,
            'status' => $remainingOriginal <= 0.01 ? PaymentStatus::PAID->value : PaymentStatus::UNPAID->value,
            'cabang_id' => $cabangId,
        ]);
        $accountPayable->save();

        if (! $accountPayable->ageingSchedule()->exists()) {
            try {
                $daysOutstanding = ($invoice->invoice_date && $invoice->due_date)
                    ? Carbon::parse($invoice->invoice_date)->diffInDays(Carbon::parse($invoice->due_date))
                    : 0;
            } catch (\Throwable) {
                $daysOutstanding = 0;
            }

            $accountPayable->ageingSchedule()->create([
                'invoice_date' => $invoice->invoice_date,
                'due_date' => $invoice->due_date,
                'days_outstanding' => $daysOutstanding,
                'bucket' => 'Current',
            ]);
        }
    }

    protected function resolveSourceCabangId(array $data): ?int
    {
        $receiptIds = collect($data['purchase_receipts'] ?? $data['selected_purchase_receipts'] ?? [])
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->values();

        if ($receiptIds->isNotEmpty()) {
            $receiptCabangId = PurchaseReceipt::withoutGlobalScopes()
                ->whereIn('id', $receiptIds)
                ->whereNotNull('cabang_id')
                ->value('cabang_id');

            if ($receiptCabangId) {
                return (int) $receiptCabangId;
            }
        }

        $purchaseOrderIds = collect($data['purchase_order_ids'] ?? $data['selected_purchase_orders'] ?? [])
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->values();

        if ($purchaseOrderIds->isEmpty() && ! empty($data['from_model_id']) && ($data['from_model_type'] ?? null) === PurchaseOrder::class) {
            $purchaseOrderIds = collect([(int) $data['from_model_id']]);
        }

        if ($purchaseOrderIds->isNotEmpty()) {
            $purchaseOrder = PurchaseOrder::withoutGlobalScopes()->find($purchaseOrderIds->first());
            return $purchaseOrder ? $this->resolvePurchaseOrderCabangId($purchaseOrder) : null;
        }

        return null;
    }

    protected function resolveInvoiceCabangId(Invoice $invoice): ?int
    {
        $receiptIds = collect($invoice->purchase_receipts ?? [])
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->values();

        if ($receiptIds->isNotEmpty()) {
            $receiptCabangId = PurchaseReceipt::withoutGlobalScopes()
                ->whereIn('id', $receiptIds)
                ->whereNotNull('cabang_id')
                ->value('cabang_id');

            if ($receiptCabangId) {
                return (int) $receiptCabangId;
            }
        }

        if ($invoice->from_model_type === PurchaseOrder::class && $invoice->from_model_id) {
            $purchaseOrder = PurchaseOrder::withoutGlobalScopes()->find($invoice->from_model_id);
            return $purchaseOrder ? $this->resolvePurchaseOrderCabangId($purchaseOrder) : null;
        }

        return null;
    }

    protected function resolvePurchaseOrderCabangId(PurchaseOrder $purchaseOrder): ?int
    {
        if ($purchaseOrder->cabang_id) {
            return (int) $purchaseOrder->cabang_id;
        }

        $purchaseOrder->loadMissing('purchaseOrderItem.referItemModel');
        foreach ($purchaseOrder->purchaseOrderItem as $item) {
            if ($item->referItemModel?->cabang_id) {
                return (int) $item->referItemModel->cabang_id;
            }
        }

        if ($purchaseOrder->refer_model_type && $purchaseOrder->refer_model_id && class_exists($purchaseOrder->refer_model_type)) {
            $referModel = $purchaseOrder->refer_model_type::withoutGlobalScopes()->find($purchaseOrder->refer_model_id);
            if ($referModel?->cabang_id) {
                return (int) $referModel->cabang_id;
            }
        }

        return null;
    }

    protected function expectedSubtotalFromReceipts(Invoice $invoice): float
    {
        $receiptIds = collect($invoice->purchase_receipts ?? [])
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter()
            ->values();

        if ($receiptIds->isEmpty()) {
            return 0.0;
        }

        $receipts = PurchaseReceipt::withoutGlobalScopes()
            ->with('purchaseReceiptItem.purchaseOrderItem')
            ->whereIn('id', $receiptIds)
            ->get();

        return (float) $receipts->sum(function (PurchaseReceipt $receipt): float {
            return (float) $receipt->purchaseReceiptItem->sum(function ($item): float {
                return (float) ($item->qty_accepted ?? 0) * (float) ($item->purchaseOrderItem?->unit_price ?? 0);
            });
        });
    }
}
