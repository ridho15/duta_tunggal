<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\JournalEntry;
use App\Models\StockMovement;
use App\Models\AccountPayable;
use App\Models\ChartOfAccount;
use App\Models\InventoryStock;
use App\Models\QualityControl;
use App\Models\PurchaseOrderItem;
use App\Support\JournalCurrencyAmountResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;

class PurchaseReturnService
{
    public function generateNotaRetur()
    {
        $date = now()->format('Ymd');
        $prefix = 'NR-' . $date . '-';

        do {
            $random = str_pad(rand(0, 9999), 4, '0', STR_PAD_LEFT);
            $candidate = $prefix . $random;
            $exists = PurchaseReturn::where('nota_retur', $candidate)->exists();
        } while ($exists);

        return $candidate;
    }

    /**
     * Create a PurchaseReturn automatically from a completed QC that has rejected items.
     *
     * @param  QualityControl  $qc           The completed QC record (from_model_type = PurchaseOrderItem)
     * @param  string          $action       One of PurchaseReturn::QC_ACTION_* constants
     * @param  int|null        $mergePoId    Target PO id when action = merge_next_order
     * @return PurchaseReturn
     * @throws \Exception
     */
    public function createFromQualityControl(QualityControl $qc, string $action, ?int $mergePoId = null): PurchaseReturn
    {
        if ($qc->rejected_quantity <= 0) {
            throw new \Exception('Cannot create purchase return: QC has no rejected items.');
        }

        $validActions = [
            PurchaseReturn::QC_ACTION_REDUCE_STOCK,
            PurchaseReturn::QC_ACTION_WAIT_NEXT_DELIVERY,
            PurchaseReturn::QC_ACTION_MERGE_NEXT_ORDER,
            PurchaseReturn::QC_ACTION_RETURN_SUPPLIER,
        ];
        if (!in_array($action, $validActions, true)) {
            throw new \Exception("Invalid failed_qc_action: {$action}");
        }

        if ($action === PurchaseReturn::QC_ACTION_MERGE_NEXT_ORDER && !$mergePoId) {
            throw new \Exception('merge_next_order requires a target purchase order (merge_target_po_id).');
        }

        /** @var PurchaseOrderItem $poItem */
        $poItem = $qc->fromModel;
        if (!$poItem || !$poItem->purchaseOrder) {
            throw new \Exception('Cannot locate PurchaseOrderItem or its PurchaseOrder for this QC.');
        }

        $purchaseOrder = $poItem->purchaseOrder;
        $unitPrice     = $poItem->unit_price;

        return DB::transaction(function () use ($qc, $action, $mergePoId, $poItem, $purchaseOrder, $unitPrice) {
            $lockedQc = QualityControl::where('id', $qc->id)->lockForUpdate()->first();
            if ($lockedQc && ($lockedQc->purchase_return_processed || PurchaseReturn::where('quality_control_id', $lockedQc->id)->exists())) {
                $existing = PurchaseReturn::where('quality_control_id', $lockedQc->id)->first();
                if ($existing) {
                    Log::warning('Purchase return already exists for QC, returning existing record', [
                        'qc_id' => $lockedQc->id,
                        'purchase_return_id' => $existing->id,
                        'nota_retur' => $existing->nota_retur,
                    ]);
                    return $existing;
                }
            }

            $purchaseReturn = PurchaseReturn::create([
                'quality_control_id' => $qc->id,
                'purchase_receipt_id' => null,          // receipt not yet created at QC stage
                'failed_qc_action'   => $action,
                'replacement_po_id'  => $action === PurchaseReturn::QC_ACTION_MERGE_NEXT_ORDER ? $mergePoId : null,
                'nota_retur'         => $this->generateNotaRetur(),
                'return_date'        => now(),
                'created_by'         => Auth::id(),
                'status'             => 'draft',
                'cabang_id'          => $purchaseOrder->cabang_id ?? Auth::user()?->cabang_id,
                'notes'              => $this->buildQcReturnNotes($qc, $action),
            ]);

            // Create one return item for the rejected product
            PurchaseReturnItem::create([
                'purchase_return_id'      => $purchaseReturn->id,
                'purchase_receipt_item_id' => null,     // no receipt item yet
                'product_id'             => $qc->product_id ?? $poItem->product_id,
                'qty_returned'           => $qc->rejected_quantity,
                'unit_price'             => $unitPrice,  // original PO price preserved
                'reason'                 => $qc->reason_reject ?? 'Rejected in QC: ' . $qc->qc_number,
            ]);

            // Mark QC purchase return as processed
            if ($lockedQc) {
                $lockedQc->update(['purchase_return_processed' => now()]);
            } else {
                $qc->update(['purchase_return_processed' => now()]);
            }

            Log::info('PurchaseReturn created from QC', [
                'purchase_return_id' => $purchaseReturn->id,
                'qc_id'              => $qc->id,
                'action'             => $action,
                'rejected_qty'       => $qc->rejected_quantity,
                'unit_price'         => $unitPrice,
            ]);

            return $purchaseReturn;
        });
    }

    private function buildQcReturnNotes(QualityControl $qc, string $action): string
    {
        $labels = PurchaseReturn::qcActionOptions();
        $actionLabel = $labels[$action] ?? $action;
        return "Retur otomatis dari QC #{$qc->qc_number}. Tindakan: {$actionLabel}. "
             . "Qty ditolak: {$qc->rejected_quantity}. Alasan: " . ($qc->reason_reject ?? '-');
    }

    /**
     * Execute the QC resolution action when a QC-based return is approved.
     *
     * reduce_stock       → decrement PO item quantity by the returned qty
     * wait_next_delivery → update tracking notes; PO remains open so supplier resends
     * merge_next_order   → create a new PO item on the target PO carrying the original price
     */
    public function executeQcResolution(PurchaseReturn $purchaseReturn): void
    {
        if (!$purchaseReturn->isQcReturn()) {
            return;
        }

        $action = $purchaseReturn->failed_qc_action;
        $qc     = $purchaseReturn->qualityControl;

        if (!$qc || !$qc->fromModel) {
            Log::warning('executeQcResolution: QC or fromModel not found', ['return_id' => $purchaseReturn->id]);
            return;
        }

        $fromModel = $qc->fromModel;
        $poItem = $fromModel instanceof PurchaseOrderItem
            ? $fromModel
            : ($fromModel instanceof PurchaseReceiptItem ? $fromModel->purchaseOrderItem : null);

        switch ($action) {
            case PurchaseReturn::QC_ACTION_REDUCE_STOCK:
                $this->resolveByReducingPoQty($purchaseReturn, $poItem);
                break;

            case PurchaseReturn::QC_ACTION_WAIT_NEXT_DELIVERY:
                $this->resolveByWaitingNextDelivery($purchaseReturn, $poItem);
                break;

            case PurchaseReturn::QC_ACTION_RETURN_SUPPLIER:
                $this->resolveByReturnSupplier($purchaseReturn, $poItem);
                break;

            case PurchaseReturn::QC_ACTION_MERGE_NEXT_ORDER:
                $this->resolveByMergingNextOrder($purchaseReturn, $poItem);
                break;
        }
    }

    private function resolveByReturnSupplier(PurchaseReturn $purchaseReturn, ?PurchaseOrderItem $poItem): void
    {
        $totalRejected = $purchaseReturn->purchaseReturnItem->sum('qty_returned');
        $purchaseReturn->update([
            'supplier_response' => 'return_to_supplier',
            'tracking_notes'    => ($purchaseReturn->tracking_notes ?? '')
                . "\n[Dokumen Retur] Barang ditolak sebanyak {$totalRejected} unit untuk dikembalikan ke supplier.",
        ]);

        Log::info('QC return resolved: return_supplier', [
            'return_id'  => $purchaseReturn->id,
            'po_item_id' => $poItem?->id,
        ]);
    }

    /**
     * Option A – Reduce PO item qty so the order reflects actual received amount.
     */
    private function resolveByReducingPoQty(PurchaseReturn $purchaseReturn, ?PurchaseOrderItem $poItem): void
    {
        if (! $poItem) {
            return;
        }

        $totalRejected = $purchaseReturn->purchaseReturnItem->sum('qty_returned');

        // Lock the PO item row to prevent concurrent returns from reading stale qty.
        DB::transaction(function () use ($purchaseReturn, $poItem, $totalRejected) {
            $lockedPoItem = PurchaseOrderItem::where('id', $poItem->id)
                ->lockForUpdate()
                ->first();

            // Clamp so qty doesn't go negative
            $oldQty = $lockedPoItem->quantity;
            $newQty = max(0, $oldQty - $totalRejected);
            $lockedPoItem->update(['quantity' => $newQty]);

            $purchaseReturn->update([
                'tracking_notes' => ($purchaseReturn->tracking_notes ?? '')
                    . "\n[Approved] PO item qty reduced from {$oldQty} to {$newQty}.",
            ]);

            Log::info('QC return resolved: reduce_stock', [
                'return_id'    => $purchaseReturn->id,
                'po_item_id'   => $lockedPoItem->id,
                'old_qty'      => $oldQty,
                'new_qty'      => $newQty,
                'rejected_qty' => $totalRejected,
            ]);
        });
    }

    /**
     * Option B – Flag the return as pending supplier resend; PO stays open.
     */
    private function resolveByWaitingNextDelivery(PurchaseReturn $purchaseReturn, ?PurchaseOrderItem $poItem): void
    {
        $purchaseReturn->update([
            'supplier_response' => 'pending_resend',
            'tracking_notes'    => ($purchaseReturn->tracking_notes ?? '')
                . "\n[Approved] Waiting for supplier to resend " . $purchaseReturn->purchaseReturnItem->sum('qty_returned') . " unit(s).",
        ]);

        // Keep PO open so future deliveries can be received
        Log::info('QC return resolved: wait_next_delivery', [
            'return_id'  => $purchaseReturn->id,
            'po_item_id' => $poItem?->id,
        ]);
    }

    /**
     * Option C – Add a new line item to the target PO carrying the original unit price.
     */
    private function resolveByMergingNextOrder(PurchaseReturn $purchaseReturn, ?PurchaseOrderItem $originalPoItem): void
    {
        if (! $originalPoItem) {
            return;
        }

        $targetPoId    = $purchaseReturn->replacement_po_id;
        $totalRejected = $purchaseReturn->purchaseReturnItem->sum('qty_returned');
        $originalPrice = $originalPoItem->unit_price;

        if (!$targetPoId) {
            Log::warning('resolveByMergingNextOrder: no replacement_po_id set', ['return_id' => $purchaseReturn->id]);
            return;
        }

        // Create a new PO item on the target PO with the original price
        PurchaseOrderItem::create([
            'purchase_order_id'    => $targetPoId,
            'product_id'           => $originalPoItem->product_id,
            'quantity'             => $totalRejected,
            'unit_price'           => $originalPrice,    // original price inherited
            'uom_id'               => $originalPoItem->uom_id,
            'notes'                => "Merged from rejected QC #{$purchaseReturn->qualityControl?->qc_number} "
                                     . "(original PO item #{$originalPoItem->id}, price IDR {$originalPrice})",
            'refer_item_model_type' => get_class($originalPoItem),
            'refer_item_model_id'  => $originalPoItem->id,
        ]);

        $purchaseReturn->update([
            'replacement_notes' => ($purchaseReturn->replacement_notes ?? '')
                . "\n[Approved] {$totalRejected} unit(s) merged into PO #{$targetPoId} at original price IDR {$originalPrice}.",
        ]);

        Log::info('QC return resolved: merge_next_order', [
            'return_id'    => $purchaseReturn->id,
            'target_po_id' => $targetPoId,
            'qty'          => $totalRejected,
            'unit_price'   => $originalPrice,
        ]);
    }

    /**
     * Create journal entries for purchase return
     */
    public function createJournalEntry(PurchaseReturn $purchaseReturn): bool
    {
        try {
            DB::transaction(function () use ($purchaseReturn) {
                $purchaseReturn->load([
                    'purchaseReturnItem.product.inventoryCoa',
                    'purchaseReturnItem.product.purchaseReturnCoa',
                    'purchaseReturnItem.purchaseReceiptItem.purchaseOrderItem.currency',
                    'purchaseReturnItem.purchaseReceiptItem.purchaseReceipt.purchaseOrder.purchaseOrderCurrency.currency',
                ]);

                // Prevent duplicate posting
                if (JournalEntry::where('source_type', PurchaseReturn::class)
                    ->where('source_id', $purchaseReturn->id)
                    ->exists()) {
                    return;
                }

                // Nilai retur = DPP per unit faktur (bila sudah ditagih) atau biaya perolehan GRN (neto diskon, tanpa PPN).
                $accountPayable = $this->findRelatedAccountPayable($purchaseReturn);
                $hasAp = $accountPayable !== null;
                $resolvedLines = $purchaseReturn->purchaseReturnItem
                    ->map(fn ($item) => $this->resolveReturnItemJournalAmount($item, $accountPayable?->invoice))
                    ->filter(fn (array $line) => $line['amount_idr'] > 0)
                    ->values();

                $totalReturnAmount = round((float) $resolvedLines->sum('amount_idr'), 2);

                if ($totalReturnAmount <= 0) {
                    return;
                }

                // Isu 9: nota_retur sudah unik (prefix NR-…); "PR-" + nota_retur dulu membuat referensi ganda "PR-NR-…" yang membingungkan.
                $reference = $purchaseReturn->nota_retur;
                $description = 'Purchase Return: ' . $purchaseReturn->nota_retur;
                $date = $purchaseReturn->return_date ?? now();

                $defaultInventoryCoa = $this->findFirstExistingCoa([
                    config('coa.inventory'),
                    '1140.01',
                    '1101.01',
                    '1140.10',
                ]);

                $purchaseReturnCoa = $this->findFirstExistingCoa([
                    '5120.10',
                    '5120',
                ]);

                // Retur sebelum ditagih membalik akun belum-tertagih yang dikredit saat penerimaan = akun MILIK PRODUK (bila semua
                // item retur memakai akun yang sama), selaras faktur pembelian (catatan akunting 24 Nov 2026).
                $productUnbilledCoas = $hasAp ? collect() : $purchaseReturn->purchaseReturnItem
                    ->map(fn ($item) => $item->product?->resolveUnbilledPurchaseCoaOrDefault())
                    ->filter(fn ($coa) => $coa && $coa->id)
                    ->unique('id');

                $liabilityCoa = $hasAp
                    ? $this->accountsPayableCoa()
                    : ($productUnbilledCoas->count() === 1 ? $productUnbilledCoas->first() : null) ?? $this->findFirstExistingCoa([
                        config('coa.unbilled_purchase'),
                        '2100.10',
                        '2190.10',
                        config('coa.accounts_payable'),
                        '2110',
                    ]);

                // Determine if purchase had VAT (PPN Masukan) to reverse
                $ppnReturnAmount = 0.0;
                $ppnMasukanCoa = null;

                if ($hasAp && $accountPayable?->invoice) {
                    $invoice = $accountPayable->invoice;
                    $ppnRate = (float) ($invoice->ppn_rate ?? 0);
                    if ($ppnRate <= 0 && (float) $invoice->subtotal > 0 && (float) $invoice->tax > 0) {
                        $ppnRate = round(((float) $invoice->tax / (float) $invoice->subtotal) * 100, 2);
                    }

                    if ($ppnRate > 0) {
                        $ppnReturnAmount = round($totalReturnAmount * ($ppnRate / 100), 2);
                        $ppnMasukanCoa = $this->findFirstExistingCoa([
                            config('coa.ppn_masukan'),
                            '1170.06',
                            '1170',
                            '1500',
                        ]);
                    }
                }

                $grossApDebit = round($totalReturnAmount + $ppnReturnAmount, 2);

                $inventoryCredits = [];

                foreach ($resolvedLines as $line) {
                    $item = $line['item'];
                    $lineAmount = $line['amount_idr'];

                    if ($lineAmount <= 0) {
                        continue;
                    }

                    $inventoryCoa = $item->product?->resolveInventoryCoaOrDefault() ?? $defaultInventoryCoa;

                    if (!$inventoryCoa || !$inventoryCoa->id) {
                        Log::error('Missing inventory COA for purchase return journal line', [
                            'purchase_return_id' => $purchaseReturn->id,
                            'product_id' => $item->product_id,
                            'fallback_inventory_code' => config('coa.inventory'),
                        ]);

                        throw new \Exception('Akun COA persediaan tidak ditemukan untuk jurnal retur pembelian. Periksa konfigurasi inventory COA produk atau default inventory COA.');
                    }

                    if (!isset($inventoryCredits[$inventoryCoa->id])) {
                        $inventoryCredits[$inventoryCoa->id] = [
                            'coa' => $inventoryCoa,
                            'amount' => 0,
                        ];
                    }

                    $inventoryCredits[$inventoryCoa->id]['amount'] += $lineAmount;
                }

                if (empty($inventoryCredits) || !$liabilityCoa) {
                    Log::error('Missing COA accounts for purchase return journal', [
                        'inventory' => $defaultInventoryCoa?->id,
                        'purchase_return' => $purchaseReturnCoa?->id,
                        'liability' => $liabilityCoa?->id,
                        'purchase_return_id' => $purchaseReturn->id,
                    ]);
                    throw new \Exception('Akun COA tidak ditemukan untuk jurnal retur pembelian. Periksa akun persediaan dan hutang dagang yang aktif.');
                }

                $entries = [];

                // Debit Liability (Accounts Payable or Unbilled Purchase GRNI)
                $liabilityDesc = $hasAp ? ' - Reduce accounts payable' : ' - Reduce unbilled purchase (GRNI)';
                $entries[] = JournalEntry::create([
                    'coa_id' => $liabilityCoa->id,
                    'date' => $date,
                    'reference' => $reference,
                    'description' => $description . $liabilityDesc,
                    'debit' => round($grossApDebit, 2),
                    'credit' => 0,
                    'journal_type' => 'purchase_return',
                    'source_type' => PurchaseReturn::class,
                    'source_id' => $purchaseReturn->id,
                    'cabang_id' => $purchaseReturn->cabang_id,
                ]);

                foreach ($inventoryCredits as $inventoryCredit) {
                    $entries[] = JournalEntry::create([
                        'coa_id' => $inventoryCredit['coa']->id,
                        'date' => $date,
                        'reference' => $reference,
                        'description' => $description . ' - Reduce inventory value',
                        'debit' => 0,
                        'credit' => round($inventoryCredit['amount'], 2),
                        'journal_type' => 'purchase_return',
                        'source_type' => PurchaseReturn::class,
                        'source_id' => $purchaseReturn->id,
                        'cabang_id' => $purchaseReturn->cabang_id,
                    ]);
                }

                // If invoice had VAT (PPN Masukan), reverse PPN Masukan
                if ($ppnReturnAmount > 0 && $ppnMasukanCoa) {
                    $entries[] = JournalEntry::create([
                        'coa_id' => $ppnMasukanCoa->id,
                        'date' => $date,
                        'reference' => $reference,
                        'description' => $description . ' - Reversal PPN Masukan atas retur beli',
                        'debit' => 0,
                        'credit' => round($ppnReturnAmount, 2),
                        'journal_type' => 'purchase_return',
                        'source_type' => PurchaseReturn::class,
                        'source_id' => $purchaseReturn->id,
                        'cabang_id' => $purchaseReturn->cabang_id,
                    ]);
                }

                Log::info('Purchase return journal entries created', [
                    'purchase_return_id' => $purchaseReturn->id,
                    'nota_retur' => $purchaseReturn->nota_retur,
                    'total_amount' => $totalReturnAmount,
                    'entries_count' => count($entries),
                    'purchase_return_coa' => $purchaseReturnCoa?->code,
                    'accounts_payable_coa' => $liabilityCoa?->code,
                    'inventory_coa_ids' => array_keys($inventoryCredits),
                ]);
            });

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to create purchase return journal entries', [
                'purchase_return_id' => $purchaseReturn->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    private function findFirstExistingCoa(array $codes): ?ChartOfAccount
    {
        foreach (array_filter(array_unique($codes)) as $code) {
            $coa = ChartOfAccount::where('code', $code)->first();
            if ($coa) {
                return $coa;
            }
        }

        return null;
    }

    /**
     * Resolve purchase return line amount to IDR. Legacy lines without receipt/PO
     * currency context are treated as already IDR.
     *
     * @return array{item: PurchaseReturnItem, amount_idr: float, raw_unit_price: float, unit_price_idr: float, currency_id: ?int, currency_code: ?string, exchange_rate: float, amount_original_currency: float}
     */
    private function resolveReturnItemJournalAmount(PurchaseReturnItem $item, ?\App\Models\Invoice $invoice = null): array
    {
        $qty = max(0, (float) ($item->qty_returned ?? 0));
        $fallbackRawUnitPrice = (float) ($item->unit_price ?? 0);

        if ($item->purchaseReceiptItem?->exists) {
            $unitCost = JournalCurrencyAmountResolver::resolvePurchaseReceiptItemUnitCost($item->purchaseReceiptItem);
            $unitPriceIdr = (float) ($unitCost['unit_price_idr'] > 0 ? $unitCost['unit_price_idr'] : $fallbackRawUnitPrice);
            $rawUnitPrice = (float) ($unitCost['raw_unit_price'] > 0 ? $unitCost['raw_unit_price'] : $fallbackRawUnitPrice);

            // Sudah ditagih: nilai retur mengikuti DPP per unit di faktur (harga yang benar-benar diakui sebagai hutang).
            $invoiceItem = $invoice?->invoiceItem()->where('product_id', $item->product_id)->where('price', '>', 0)->first();
            if ($invoiceItem) {
                $rate = is_numeric($invoice->currency_id ?? null) && (float) $invoice->exchange_rate > 0
                    ? (float) $invoice->exchange_rate
                    : (float) $unitCost['exchange_rate'];
                $rawUnitPrice = (float) $invoiceItem->price;
                $unitPriceIdr = round($rawUnitPrice * ($rate > 0 ? $rate : 1.0), 6);
            }
            $amountIdr = round($qty * $unitPriceIdr, 2);

            return [
                'item' => $item,
                'amount_idr' => $amountIdr,
                'raw_unit_price' => $rawUnitPrice,
                'unit_price_idr' => $unitPriceIdr,
                'currency_id' => $unitCost['currency_id'],
                'currency_code' => $unitCost['currency_code'],
                'exchange_rate' => $unitCost['exchange_rate'],
                'amount_original_currency' => $unitCost['exchange_rate'] > 0
                    ? round($amountIdr / $unitCost['exchange_rate'], 4)
                    : round($qty * $rawUnitPrice, 4),
            ];
        }

        $resolved = JournalCurrencyAmountResolver::resolve(round($qty * $fallbackRawUnitPrice, 4), null, 1);

        return [
            'item' => $item,
            'amount_idr' => $resolved['amount_idr'],
            'raw_unit_price' => $fallbackRawUnitPrice,
            'unit_price_idr' => $fallbackRawUnitPrice,
            'currency_id' => $resolved['currency_id'],
            'currency_code' => $resolved['currency_code'],
            'exchange_rate' => $resolved['exchange_rate'],
            'amount_original_currency' => $resolved['amount_original_currency'],
        ];
    }

    private function calculateReturnTotalIdr(PurchaseReturn $purchaseReturn): float
    {
        $purchaseReturn->loadMissing([
            'purchaseReturnItem.purchaseReceiptItem.purchaseOrderItem.currency',
            'purchaseReturnItem.purchaseReceiptItem.purchaseReceipt.purchaseOrder.purchaseOrderCurrency.currency',
        ]);

        return round((float) $purchaseReturn->purchaseReturnItem
            ->sum(fn (PurchaseReturnItem $item) => $this->resolveReturnItemJournalAmount($item)['amount_idr']), 2);
    }

    private function accountsPayableCoa(): ?ChartOfAccount
    {
        return $this->findFirstExistingCoa([config('coa.accounts_payable'), '2110', '2101.01']);
    }

    /**
     * Pengurang hutang (DPP + PPN, IDR) yang BENAR-BENAR dijurnal ke akun Hutang Dagang oleh retur ini. Retur sebelum
     * ditagih dijurnal ke 2100.10 sehingga nilainya 0 (qty-nya sudah dikeluarkan dari faktur), jadi subledger = GL.
     */
    public function accountsPayableDebitForReturn(PurchaseReturn $purchaseReturn): float
    {
        $apCoa = $this->accountsPayableCoa();
        if (! $apCoa) {
            return 0.0;
        }

        return round((float) JournalEntry::withoutGlobalScopes()->whereNull('deleted_at')
            ->where('source_type', PurchaseReturn::class)
            ->where('source_id', $purchaseReturn->id)
            ->where('coa_id', $apCoa->id)
            ->sum('debit'), 2);
    }

    /**
     * Qty yang sudah diretur dari satu baris GRN oleh retur gudang aktif (bukan ditolak).
     * Retur QC tidak dihitung: qty ditolak QC sudah tidak termasuk qty_accepted, jadi tidak boleh mengurangi sisa retur lagi.
     */
    public function returnedQuantityForReceiptItem(int $receiptItemId, ?int $exceptReturnId = null): float
    {
        return (float) PurchaseReturnItem::query()
            ->where('purchase_receipt_item_id', $receiptItemId)
            ->when($exceptReturnId, fn ($q) => $q->where('purchase_return_id', '!=', $exceptReturnId))
            ->whereHas('purchaseReturn', function ($q) {
                $q->withoutGlobalScopes()
                    ->whereNull('deleted_at')
                    ->where('status', '!=', 'rejected')
                    ->whereNull('quality_control_id')
                    ->whereNull('failed_qc_action');
            })
            ->sum('qty_returned');
    }

    /**
     * Qty retur gudang yang disetujui SEBELUM GRN ditagih (jurnal ke 2100.10, bukan ke hutang) untuk satu baris GRN.
     * Qty ini tidak boleh ikut difakturkan.
     */
    public function unbilledReturnedQuantityForReceiptItem(int $receiptItemId): float
    {
        $apCoa = $this->accountsPayableCoa();

        return (float) PurchaseReturnItem::query()
            ->where('purchase_receipt_item_id', $receiptItemId)
            ->whereHas('purchaseReturn', function ($q) use ($apCoa) {
                $q->withoutGlobalScopes()
                    ->where('status', 'approved')
                    ->whereNull('quality_control_id')
                    ->whereNull('failed_qc_action')
                    ->when($apCoa, fn ($q) => $q->whereNotExists(function ($sub) use ($apCoa) {
                        $sub->selectRaw('1')->from('journal_entries')
                            ->whereColumn('journal_entries.source_id', 'purchase_returns.id')
                            ->where('journal_entries.source_type', PurchaseReturn::class)
                            ->where('journal_entries.coa_id', $apCoa->id)
                            ->whereNull('journal_entries.deleted_at');
                    }));
            })
            ->sum('qty_returned');
    }

    /**
     * Adjust stock for purchase return
     */
    public function adjustStock(PurchaseReturn $purchaseReturn): bool
    {
        // Never adjust inventory stock for returns of QC rejected items
        // because rejected goods never entered available warehouse inventory.
        if ($purchaseReturn->isQcReturn()) {
            return true;
        }

        DB::transaction(function () use ($purchaseReturn) {
            $purchaseReturn->loadMissing([
                'purchaseReturnItem.product',
                'purchaseReturnItem.purchaseReceiptItem.purchaseOrderItem.currency',
                'purchaseReturnItem.purchaseReceiptItem.purchaseReceipt.purchaseOrder.purchaseOrderCurrency.currency',
            ]);
            $invoice = $this->findRelatedAccountPayable($purchaseReturn)?->invoice;

            foreach ($purchaseReturn->purchaseReturnItem as $item) {
                // Nilai keluar = nilai retur yang sama dengan jurnal (DPP faktur/GRN) → HPP rata-rata dihitung ulang oleh
                // StockMovementObserver (InventoryValuation::applyPurchaseReturnToAverage).
                $resolvedLine = $this->resolveReturnItemJournalAmount($item, $invoice);
                $qtyReturned = (float) $item->qty_returned;
                $productName = $item->product?->name ?? "Produk #{$item->product_id}";

                // Tanpa fallback gudang sembarang: stok harus dikurangi dari gudang penerimaan barang.
                $warehouseId = $item->purchaseReceiptItem?->warehouse_id
                    ?? $purchaseReturn->purchaseReceipt?->warehouse_id
                    ?? $purchaseReturn->qualityControl?->warehouse_id;
                if (! $warehouseId) {
                    throw new \Exception("Gudang asal untuk {$productName} pada retur {$purchaseReturn->nota_retur} tidak diketahui (baris penerimaan tanpa gudang). Solusi: lengkapi gudang pada Penerimaan Barang terkait, lalu setujui ulang retur.");
                }

                // Kunci baris stok agar dua retur bersamaan tidak membaca qty yang sama.
                $stocks = InventoryStock::where('product_id', $item->product_id)
                    ->where('warehouse_id', $warehouseId)
                    ->orderByDesc('qty_available')
                    ->lockForUpdate()
                    ->get();
                $available = (float) $stocks->sum('qty_available');
                if ($available + 0.0001 < $qtyReturned) {
                    throw new \Exception("Stok {$productName} di gudang tidak mencukupi untuk retur {$purchaseReturn->nota_retur}: tersedia {$available}, diretur {$qtyReturned}. Solusi: periksa stok fisik / kartu stok (barang mungkin sudah terjual atau dipindah), sesuaikan qty retur, lalu setujui ulang.");
                }

                $toDeduct = $qtyReturned;
                foreach ($stocks as $inventoryStock) {
                    if ($toDeduct <= 0) {
                        break;
                    }
                    $take = min($toDeduct, (float) $inventoryStock->qty_available);
                    if ($take <= 0) {
                        continue;
                    }
                    $inventoryStock->decrement('qty_available', $take);
                    if (\Illuminate\Support\Facades\Schema::hasColumn('inventory_stocks', 'qty_on_hand')) {
                        $inventoryStock->decrement('qty_on_hand', $take);
                    }
                    $toDeduct -= $take;
                }

                StockMovement::create([
                    'product_id' => $item->product_id,
                    'warehouse_id' => $warehouseId,
                    'rak_id' => $item->rak_id,
                    'quantity' => $qtyReturned,
                    'value' => $resolvedLine['amount_idr'],
                    'type' => 'purchase_return',
                    'date' => $purchaseReturn->return_date ?? now(),
                    'notes' => 'Stock outbound from purchase return: ' . $purchaseReturn->nota_retur,
                    'meta' => [
                        'source' => 'purchase_return',
                        'purchase_return_id' => $purchaseReturn->id,
                        'nota_retur' => $purchaseReturn->nota_retur,
                        'unit_price' => $item->unit_price,
                        'raw_unit_price' => $resolvedLine['raw_unit_price'],
                        'unit_price_idr' => $resolvedLine['unit_price_idr'],
                        'currency_id' => $resolvedLine['currency_id'],
                        'currency_code' => $resolvedLine['currency_code'],
                        'exchange_rate' => $resolvedLine['exchange_rate'],
                        'amount_original_currency' => $resolvedLine['amount_original_currency'],
                        'reason' => $item->reason,
                        // qty_available already decremented above — StockMovementObserver must not apply this again.
                        'skip_stock_update' => true,
                    ],
                    'from_model_type' => PurchaseReturn::class,
                    'from_model_id' => $purchaseReturn->id,
                ]);
            }
        });

        return true;
    }

    /**
     * Find related AccountPayable for a purchase return
     */
    public function findRelatedAccountPayable(PurchaseReturn $purchaseReturn): ?AccountPayable
    {
        $purchaseReceipt = $purchaseReturn->purchaseReceipt;
        $poId = $purchaseReceipt?->purchase_order_id ?? $purchaseReturn->qualityControl?->purchase_order_id;

        if ($purchaseReceipt && $purchaseReceipt->id) {
            $invoice = \App\Models\Invoice::withoutGlobalScopes()->where(function ($q) use ($purchaseReceipt) {
                    $q->where(function ($m) use ($purchaseReceipt) {
                        $m->where('from_model_type', \App\Models\PurchaseReceipt::class)
                          ->where('from_model_id', $purchaseReceipt->id);
                    })
                    ->orWhereJsonContains('purchase_receipts', (int) $purchaseReceipt->id)
                    ->orWhereJsonContains('purchase_receipts', (string) $purchaseReceipt->id);
                })
                ->whereNotIn('status', [\App\Models\Invoice::STATUS_CANCELLED, 'canceled'])
                ->first();

            if ($invoice) {
                return AccountPayable::withoutGlobalScopes()->where('invoice_id', $invoice->id)->first();
            }
        }

        if ($poId) {
            $invoice = \App\Models\Invoice::withoutGlobalScopes()->where('from_model_type', \App\Models\PurchaseOrder::class)
                ->where('from_model_id', $poId)
                ->where('status', '!=', \App\Models\Invoice::STATUS_CANCELLED)
                ->first();

            if ($invoice) {
                return AccountPayable::withoutGlobalScopes()->where('invoice_id', $invoice->id)->first();
            }
        }

        return null;
    }

    /**
     * Adjust Account Payable when a purchase return is approved.
     */
    public function adjustAccountPayable(PurchaseReturn $purchaseReturn): bool
    {
        try {
            $accountPayable = $this->findRelatedAccountPayable($purchaseReturn);
            if (!$accountPayable) {
                Log::info('adjustAccountPayable: No active AccountPayable found for purchase return', [
                    'purchase_return_id' => $purchaseReturn->id,
                    'receipt_id' => $purchaseReturn->purchase_receipt_id,
                ]);
                return false;
            }

            // Pengurang hutang = nilai yang dijurnal Dr Hutang Dagang oleh retur ini (DPP faktur + PPN), sehingga subledger = GL.
            $returnAmountGrossIdr = $this->accountsPayableDebitForReturn($purchaseReturn);
            if ($returnAmountGrossIdr <= 0) {
                return false;
            }
            $returnAmountIdr = $returnAmountGrossIdr;

            $exchangeRate = (float) ($accountPayable->exchange_rate ?? $accountPayable->invoice?->exchange_rate ?? 1);
            $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;
            $returnAmountOriginal = round($returnAmountGrossIdr / $exchangeRate, 2);

            $totalIdr = (float) $accountPayable->total;
            $totalOriginal = (float) ($accountPayable->total_original ?? ($totalIdr / $exchangeRate));

            // Tanpa pembatasan min(): bila hutang sudah lunas, kelebihan retur menjadi saldo DEBIT subledger (remaining
            // negatif) = nota debit / piutang ke supplier, sama dengan saldo debit akun Hutang Dagang di GL.
            $newPaidIdr = round((float) $accountPayable->paid + $returnAmountGrossIdr, 2);
            $newRemainingIdr = round($totalIdr - $newPaidIdr, 2);

            $newPaidOriginal = round((float) ($accountPayable->paid_original ?? 0) + $returnAmountOriginal, 4);
            $newRemainingOriginal = round($totalOriginal - $newPaidOriginal, 4);

            if ($newRemainingIdr < -0.01) {
                Log::info('Retur pembelian melebihi sisa hutang: kelebihan dicatat sebagai nota debit (saldo debit hutang supplier)', [
                    'purchase_return_id' => $purchaseReturn->id,
                    'account_payable_id' => $accountPayable->id,
                    'debit_note_idr' => abs($newRemainingIdr),
                ]);
            }

            $newStatus = ($newRemainingIdr <= 0.01) ? PaymentStatus::PAID->value : PaymentStatus::UNPAID->value;

            $accountPayable->forceFill([
                'paid' => $newPaidIdr,
                'remaining' => $newRemainingIdr,
                'paid_original' => $newPaidOriginal,
                'remaining_original' => $newRemainingOriginal,
                'status' => $newStatus,
            ])->save();

            // Sync invoice status
            if ($accountPayable->invoice) {
                $accountPayable->invoice->status = ($newRemainingIdr <= 0.01)
                    ? \App\Models\Invoice::STATUS_PAID
                    : ($newPaidIdr > 0 ? \App\Models\Invoice::STATUS_PARTIALLY_PAID : $accountPayable->invoice->status);
                $accountPayable->invoice->saveQuietly();
            }

            Log::info('AccountPayable adjusted successfully from PurchaseReturn approval', [
                'purchase_return_id' => $purchaseReturn->id,
                'account_payable_id' => $accountPayable->id,
                'invoice_id' => $accountPayable->invoice_id,
                'return_amount_idr' => $returnAmountIdr,
                'new_remaining_idr' => $newRemainingIdr,
                'status' => $newStatus,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('Failed to adjust AccountPayable for purchase return', [
                'purchase_return_id' => $purchaseReturn->id,
                'error' => $e->getMessage(),
            ]);

            // Jurnal Dr Hutang sudah dibuat dalam transaksi yang sama: subledger wajib ikut, jadi gagalkan seluruh persetujuan.
            throw new \Exception('Gagal memperbarui saldo hutang supplier untuk retur ' . $purchaseReturn->nota_retur . ': ' . $e->getMessage()
                . '. Solusi: periksa data Hutang Dagang faktur terkait, lalu setujui ulang retur.', 0, $e);
        }
    }

    /**
     * Process credit note for purchase return
     */
    public function processCreditNote(PurchaseReturn $purchaseReturn, array $data): bool
    {
        try {
            // Update purchase return with credit note info
            $purchaseReturn->update([
                'credit_note_number' => $data['credit_note_number'] ?? null,
                'credit_note_date' => $data['credit_note_date'] ?? now(),
                'credit_note_amount' => $data['credit_note_amount'] ?? $this->calculateReturnTotalIdr($purchaseReturn),
            ]);

            // Update account payable
            $accountPayable = $this->findRelatedAccountPayable($purchaseReturn);
            if ($accountPayable) {
                $accountPayable->decrement('remaining', $purchaseReturn->credit_note_amount);
                $accountPayable->increment('paid', $purchaseReturn->credit_note_amount);

                if ($accountPayable->remaining <= 0) {
                    $accountPayable->update(['status' => PaymentStatus::PAID->value]);
                }
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to process credit note', [
                'purchase_return_id' => $purchaseReturn->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Process refund for purchase return
     */
    public function processRefund(PurchaseReturn $purchaseReturn, array $data): bool
    {
        try {
            // Update purchase return with refund info
            $purchaseReturn->update([
                'refund_amount' => $data['refund_amount'],
                'refund_date' => $data['refund_date'] ?? now(),
                'refund_method' => $data['refund_method'] ?? 'cash',
            ]);

            // Update account payable
            $accountPayable = $this->findRelatedAccountPayable($purchaseReturn);
            if ($accountPayable) {
                $accountPayable->decrement('remaining', $purchaseReturn->refund_amount);
                $accountPayable->increment('paid', $purchaseReturn->refund_amount);

                if ($accountPayable->remaining <= 0) {
                    $accountPayable->update(['status' => PaymentStatus::PAID->value]);
                }
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to process refund', [
                'purchase_return_id' => $purchaseReturn->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Submit purchase return for approval
     */
    public function submitForApproval(PurchaseReturn $purchaseReturn): bool
    {
        if ($purchaseReturn->status !== 'draft') {
            throw new \Exception('Retur pembelian hanya bisa diajukan saat masih berstatus draft.');
        }

        $purchaseReturn->update(['status' => 'pending_approval']);
        return true;
    }

    /**
     * Approve purchase return
     */
    public function approve(PurchaseReturn $purchaseReturn, array $data = []): bool
    {
        DB::transaction(function () use ($purchaseReturn, $data) {
            // Kunci baris & cek ulang status di dalam transaksi: klik ganda tidak boleh memotong stok dan hutang dua kali.
            $lockedStatus = PurchaseReturn::withoutGlobalScopes()->whereKey($purchaseReturn->id)->lockForUpdate()->value('status');
            if (! in_array($lockedStatus, ['draft', 'pending_approval'], true)) {
                throw new \Exception('Retur pembelian hanya bisa disetujui saat statusnya draft atau menunggu persetujuan. '
                    . 'Status saat ini: ' . ($lockedStatus ?? 'tidak ditemukan') . '. Muat ulang halaman untuk melihat status terbaru.');
            }
            $purchaseReturn->status = $lockedStatus;

            $purchaseReturn->update([
                'status' => 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'approval_notes' => $data['approval_notes'] ?? null,
            ]);

            if ($purchaseReturn->isQcReturn()) {
                $this->executeQcResolution($purchaseReturn);
            }

            // Only create journal, adjust stock, and adjust AP for warehouse returns (goods physically entered warehouse and were billed)
            if (! $purchaseReturn->isQcReturn() && $purchaseReturn->purchase_receipt_id) {
                if (!$this->createJournalEntry($purchaseReturn)) {
                    throw new \Exception('Gagal membuat jurnal akuntansi retur pembelian. Silakan periksa konfigurasi akun COA inventory dan hutang dagang aktif.');
                }
                if (!$this->adjustStock($purchaseReturn)) {
                    throw new \Exception('Gagal menyesuaikan stok untuk retur pembelian. Silakan coba lagi atau hubungi administrator.');
                }
                $this->adjustAccountPayable($purchaseReturn);
            }
        });

        return true;
    }

    /**
     * Menghitung total nilai retur pembelian yang disetujui (termasuk PPN jika ada) untuk sebuah faktur pembelian.
     */
    public function calculateApprovedReturnsTotalForInvoice(?\App\Models\Invoice $invoice): float
    {
        if (! $invoice) {
            return 0.0;
        }

        $receiptIds = [];
        if ($invoice->from_model_type === \App\Models\PurchaseReceipt::class && $invoice->from_model_id) {
            $receiptIds[] = (int) $invoice->from_model_id;
        }

        if (! empty($invoice->purchase_receipts) && is_array($invoice->purchase_receipts)) {
            foreach ($invoice->purchase_receipts as $rId) {
                $receiptIds[] = (int) $rId;
            }
        }

        if ($invoice->from_model_type === \App\Models\PurchaseOrder::class && $invoice->from_model_id) {
            $poReceiptIds = \App\Models\PurchaseReceipt::where('purchase_order_id', $invoice->from_model_id)->pluck('id')->all();
            $receiptIds = array_merge($receiptIds, $poReceiptIds);
        }

        $receiptIds = array_unique(array_filter($receiptIds));
        if (empty($receiptIds)) {
            return 0.0;
        }

        $approvedReturns = PurchaseReturn::whereIn('purchase_receipt_id', $receiptIds)
            ->where('status', 'approved')
            ->whereNull('quality_control_id')
            ->get();

        if ($approvedReturns->isEmpty()) {
            return 0.0;
        }

        // Hanya retur yang dijurnal ke Hutang Dagang (sesudah ditagih); retur pra-faktur sudah dikeluarkan dari qty faktur.
        $totalReturnGrossIdr = 0.0;
        foreach ($approvedReturns as $pr) {
            if ($pr->isQcReturn()) {
                continue;
            }
            $totalReturnGrossIdr += $this->accountsPayableDebitForReturn($pr);
        }

        return round($totalReturnGrossIdr, 2);
    }

    /**
     * Reject purchase return
     */
    public function reject(PurchaseReturn $purchaseReturn, array $data = []): bool
    {
        if ($purchaseReturn->status !== 'pending_approval') {
            throw new \Exception('Retur pembelian hanya bisa ditolak saat statusnya masih menunggu persetujuan.');
        }

        $purchaseReturn->update([
            'status' => 'rejected',
            'rejected_by' => Auth::id(),
            'rejected_at' => now(),
            'rejection_notes' => $data['rejection_notes'] ?? null,
        ]);

        return true;
    }

    /**
     * Create a new purchase return with proper cabang scope
     */
    public function create(array $data): PurchaseReturn
    {
        $data['nota_retur'] = $data['nota_retur'] ?? $this->generateNotaRetur();
        $data['created_by'] = $data['created_by'] ?? Auth::id();
        $data['status'] = $data['status'] ?? 'draft';

        // Set cabang_id from authenticated user or from purchase receipt
        if (!isset($data['cabang_id'])) {
            if (isset($data['purchase_receipt_id'])) {
                $purchaseReceipt = \App\Models\PurchaseReceipt::find($data['purchase_receipt_id']);
                $data['cabang_id'] = $purchaseReceipt?->cabang_id;
            } else {
                $data['cabang_id'] = Auth::user()?->cabang_id;
            }
        }

        return PurchaseReturn::create($data);
    }

    /**
     * Process replacement for purchase return
     */
    public function processReplacement(PurchaseReturn $purchaseReturn, array $data): bool
    {
        try {
            // Update purchase return with replacement info
            $purchaseReturn->update([
                'replacement_po_id' => $data['replacement_po_id'],
                'replacement_date' => $data['replacement_date'] ?? now(),
                'replacement_notes' => $data['replacement_notes'] ?? null,
            ]);

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to process replacement', [
                'purchase_return_id' => $purchaseReturn->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Update tracking status for purchase return
     */
    public function updateTracking(PurchaseReturn $purchaseReturn, array $data): bool
    {
        try {
            $purchaseReturn->update([
                'supplier_response' => $data['supplier_response'] ?? null,
                'credit_note_received' => $data['credit_note_received'] ?? false,
                'case_closed_date' => $data['case_closed_date'] ?? null,
                'tracking_notes' => $data['tracking_notes'] ?? null,
            ]);

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to update tracking', [
                'purchase_return_id' => $purchaseReturn->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Initiate physical return process
     */
    public function initiatePhysicalReturn(PurchaseReturn $purchaseReturn, array $data): bool
    {
        try {
            $purchaseReturn->update([
                'delivery_note' => $data['delivery_note'] ?? null,
                'shipping_details' => $data['shipping_details'] ?? null,
                'physical_return_date' => $data['physical_return_date'] ?? now(),
                'status' => 'physical_return_initiated',
            ]);

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to initiate physical return', [
                'purchase_return_id' => $purchaseReturn->id,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }
}
