<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\VendorPayment;
use App\Models\JournalEntry;
use App\Models\ChartOfAccount;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use App\Models\Deposit;
use App\Models\Supplier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Traits\JournalValidationTrait;

class LedgerPostingService
{
    use JournalValidationTrait;
    /**
     * Post invoice to general ledger. Creates JournalEntry rows linked to the invoice.
     */
    public function postInvoice(Invoice $invoice, bool $allowRepostAfterReversal = false): array
    {
        // Invoice pembelian hasil migrasi V1: historis, persediaan & hutang sudah dari saldo awal V1 → tidak pernah dijurnal.
        if (LegacyPurchaseInvoiceRehydrationService::isLegacyInvoiceNumber($invoice->invoice_number)) {
            return ['status' => 'skipped', 'message' => 'Invoice migrasi V1 tidak diposting ke ledger'];
        }

        // Atomic duplicate-posting guard: lock a sentinel row (or gap lock) so that two
        // concurrent requests cannot both pass the exists() check before either commits.
        $alreadyPosted = DB::transaction(function () use ($invoice, $allowRepostAfterReversal) {
            $query = JournalEntry::withoutGlobalScopes()
                ->where('source_type', Invoice::class)
                ->where('source_id', $invoice->id)
                ->whereNull('deleted_at')
                ->lockForUpdate();

            if ($allowRepostAfterReversal) {
                $query->where('is_reversal', false)
                    ->whereNull('reversal_of_transaction_id');
            }

            return $query->exists();
        });
        if ($alreadyPosted) {
            Log::info('Invoice already posted, skipping', ['invoice_id' => $invoice->id]);
            return ['status' => 'skipped', 'message' => 'Invoice already posted to ledger'];
        }

        // Skip sales invoices - they are handled by InvoiceObserver
        if ($invoice->from_model_type === 'App\\Models\\SaleOrder') {
            Log::info('Skipping sales invoice');
            return ['status' => 'skipped', 'message' => 'Sales invoices are posted by InvoiceObserver'];
        }

        // Skip if not a purchase invoice (allow PurchaseOrder or PurchaseReceipt)
        if (! in_array($invoice->from_model_type, [
            'App\\Models\\PurchaseOrder',
            'App\\Models\\PurchaseReceipt'
        ], true)) {
            return ['status' => 'skipped', 'message' => 'Only purchase invoices are handled by this method'];
        }

        $date = $invoice->invoice_date ?? Carbon::now()->toDateString();
        
        $currencyContext = $this->resolveInvoiceCurrencyAndRate($invoice);
        $currencyId = $currencyContext['currency_id'];
        $exchangeRate = $currencyContext['exchange_rate'];

        // Determine COAs
        // Check if this is asset purchase
        $isAssetPurchase = false;
        $isImportPurchase = false;
        if ($invoice->from_model_type === PurchaseOrder::class || $invoice->from_model_type === 'App\\Models\\PurchaseOrder') {
            $purchaseOrder = $invoice->fromModel;
            $isAssetPurchase = $purchaseOrder && $purchaseOrder->is_asset;
            $isImportPurchase = $purchaseOrder && $purchaseOrder->is_import;
        }

        $inventoryCoa = $invoice->inventory_coa_id
            ? ChartOfAccount::find($invoice->inventory_coa_id)
            : (ChartOfAccount::where('code', config('coa.inventory'))->first()
                ?? ChartOfAccount::where('code', '1140.01')->first());
        $fixedAssetCoa = ChartOfAccount::where('code', config('coa.fixed_asset'))->first() ?? ChartOfAccount::find(11); // HARGA PEROLEHAN ASET TETAP fallback
        $ppnMasukanCoa = $invoice->ppn_masukan_coa_id ? ChartOfAccount::find($invoice->ppn_masukan_coa_id) : ChartOfAccount::where('code', config('coa.ppn_masukan'))->first();
        $utangCoa = $invoice->accounts_payable_coa_id ? ChartOfAccount::find($invoice->accounts_payable_coa_id) : ChartOfAccount::where('code', config('coa.accounts_payable'))->first();
        $unbilledPurchaseCoa = ChartOfAccount::where('code', config('coa.unbilled_purchase'))->first();

        // Use fixed asset COA if it's asset purchase, otherwise inventory
        $debitCoa = $isAssetPurchase ? $fixedAssetCoa : $inventoryCoa;

        // Totals are stored on the invoice in the invoice's source currency.
        // Convert once here so journal entries and financial reports stay in IDR.
        $subtotalOriginal = (float) $invoice->subtotal;
        $taxOriginal = (float) $invoice->tax;
        $totalOriginal = (float) $invoice->total;

        $isForeignCurrencyInvoice = $currencyId && $exchangeRate > 1.0;
        $subtotal = $isForeignCurrencyInvoice
            ? round($subtotalOriginal * $exchangeRate, 2)
            : $subtotalOriginal;
        $tax = $isForeignCurrencyInvoice
            ? round($taxOriginal * $exchangeRate, 2)
            : $taxOriginal;
        $total = $isForeignCurrencyInvoice
            ? round($totalOriginal * $exchangeRate, 2)
            : $totalOriginal;

        $entries = [];

        // Resolve branch from source
        $branchId = app(\App\Services\JournalBranchResolver::class)->resolve($invoice);
        $departmentId = app(\App\Services\JournalBranchResolver::class)->resolveDepartment($invoice);
        $projectId = app(\App\Services\JournalBranchResolver::class)->resolveProject($invoice);

        // For purchase invoices, inventory recognition now happens through QC approval
        // So we skip creating inventory debit entries here
        $isPurchaseInvoice = $invoice->from_model_type === PurchaseOrder::class || $invoice->from_model_type === 'App\\Models\\PurchaseOrder';
        $isGoodsReceiptInvoice = $invoice->from_model_type === PurchaseReceipt::class || $invoice->from_model_type === 'App\\Models\\PurchaseReceipt';

        \Illuminate\Support\Facades\Log::info('DEBUG: Invoice type check', [
            'from_model_type' => $invoice->from_model_type,
            'PurchaseOrder_class' => PurchaseOrder::class,
            'isPurchaseInvoice' => $isPurchaseInvoice,
            'isGoodsReceiptInvoice' => $isGoodsReceiptInvoice
        ]);

        // Check if this invoice originates from an asset purchase
        $isAssetPurchase = false;
        $linkedPo = null;
        if ($isPurchaseInvoice && $invoice->from_model_id) {
            $linkedPo = PurchaseOrder::withoutGlobalScopes()->find($invoice->from_model_id);
            $isAssetPurchase = $linkedPo ? (bool) $linkedPo->is_asset : false;
        } elseif ($isGoodsReceiptInvoice && $invoice->from_model_id) {
            $linkedReceipt = PurchaseReceipt::withoutGlobalScopes()->with('purchaseOrder')->find($invoice->from_model_id);
            $linkedPo = $linkedReceipt?->purchaseOrder;
            $isAssetPurchase = $linkedPo ? (bool) $linkedPo->is_asset : false;
        }

        // Check if asset acquisition journal was already posted for this PO
        $alreadyRecognizedAssetCost = 0.0;
        if ($isAssetPurchase && $linkedPo) {
            $existingAssetJournals = JournalEntry::where(function ($q) {
                $q->where('source_type', PurchaseOrder::class)
                  ->orWhere('source_type', 'App\\Models\\PurchaseOrder');
            })
            ->where('source_id', $linkedPo->id)
            ->where('journal_type', 'asset_acquisition')
            ->where('credit', '>', 0)
            ->get();

            if ($existingAssetJournals->isNotEmpty()) {
                $alreadyRecognizedAssetCost = (float) $existingAssetJournals->sum('credit');
            }
        }

        // For purchase invoices and goods receipt invoices: Simplified journal entry format
        if ($isPurchaseInvoice || $isGoodsReceiptInvoice) {
            // Determine whether to debit unbilled purchase, fixed asset, or inventory.
            if ($isPurchaseInvoice) {
                // Check if there are any receipts for this PO
                $hasReceipts = \App\Models\PurchaseReceipt::where('purchase_order_id', $invoice->from_model_id)->exists();
            } elseif ($isGoodsReceiptInvoice) {
                // Invoice originates from a receipt, treat as having receipts
                $hasReceipts = true;
            } else {
                $hasReceipts = false;
            }

            if ($isAssetPurchase) {
                // Asset purchase: Debit Fixed Asset COA, NEVER inventory!
                $assetCoa = ChartOfAccount::where('code', '1500')->first()
                    ?? ChartOfAccount::where('code', config('asset.coa.asset', '1210.01'))->first()
                    ?? ChartOfAccount::where('type', 'Asset')->where('name', 'like', '%aset%')->first();
                $debitCoa = $assetCoa;
            } elseif ($hasReceipts) {
                // If there are receipts, debit unbilled purchase (will be credited when QC approved)
                $debitCoa = $unbilledPurchaseCoa;
            } else {
                // If no receipts, debit inventory directly
                $debitCoa = $inventoryCoa;
            }

            // Debit for subtotal and purchase price variance
            $varianceOriginal = (float) ($invoice->price_variance_amount ?? 0);
            $variance = $isForeignCurrencyInvoice ? round($varianceOriginal * $exchangeRate, 2) : $varianceOriginal;

            if ($isAssetPurchase) {
                // If asset acquisition was already recognized at PO stage, only debit incremental asset cost
                $unbilledAmount = max(0.0, round($subtotal - $alreadyRecognizedAssetCost - $variance, 2));
            } else {
                $unbilledAmount = $hasReceipts ? round($subtotal - $variance, 2) : $subtotal;
            }

            if ($unbilledAmount > 0 && $debitCoa) {
                $descriptionText = $isAssetPurchase
                    ? 'Purchase invoice - fixed asset for ' . $invoice->invoice_number
                    : 'Purchase invoice - ' . ($hasReceipts ? 'unbilled purchase' : 'inventory') . ' for ' . $invoice->invoice_number;

                // Penerimaan barang mengkredit akun "barang belum tertagih" MILIK PRODUK; faktur harus mendebit akun yang sama
                // agar saldonya kembali 0. Dulu selalu ke 2100.10 → bila produk memakai akun lain (2190.10 / 1180.01), 2100.10
                // bersaldo debit (terbaca seperti aset) dan akun produk tidak pernah tertutup (catatan akunting 24 Nov 2026).
                $debitSplits = ($hasReceipts && ! $isAssetPurchase)
                    ? $this->splitUnbilledByProductCoa($invoice, $unbilledAmount, $debitCoa)
                    : [[$debitCoa, $unbilledAmount]];

                foreach ($debitSplits as [$splitCoa, $splitAmount]) {
                    $entries[] = $this->createJournalEntry([
                        'coa_id' => $splitCoa->id,
                        'date' => $date,
                        'reference' => $invoice->invoice_number,
                        'description' => $descriptionText,
                        'debit' => $splitAmount,
                        'credit' => 0,
                        'amounts_are_idr' => true,
                        'journal_type' => 'purchase',
                        'cabang_id' => $branchId,
                        'department_id' => $departmentId,
                        'project_id' => $projectId,
                        'source_type' => Invoice::class,
                        'source_id' => $invoice->id,
                    ], $currencyId, $exchangeRate);
                }
            } else {
                \Illuminate\Support\Facades\Log::info('DEBUG: Skipping debit entry for unbilled purchase / asset', [
                    'subtotal' => $subtotal,
                    'alreadyRecognizedAssetCost' => $alreadyRecognizedAssetCost,
                    'isAssetPurchase' => $isAssetPurchase,
                    'debitCoa_exists' => $debitCoa ? true : false
                ]);
            }

            // Post variance to Selisih Pembelian (COA 5160) if present
            if ($hasReceipts && abs($variance) > 0.001) {
                $varianceCoa = ChartOfAccount::where('code', config('coa.purchase_price_variance', '5160'))->first()
                    ?? ChartOfAccount::where('name', 'like', '%Selisih Pembelian%')->first();
                if ($varianceCoa) {
                    $isDebit = $variance > 0;
                    $entries[] = $this->createJournalEntry([
                        'coa_id' => $varianceCoa->id,
                        'date' => $date,
                        'reference' => $invoice->invoice_number,
                        'description' => 'Selisih harga pembelian PO vs Invoice untuk ' . $invoice->invoice_number,
                        'debit' => $isDebit ? abs($variance) : 0,
                        'credit' => ! $isDebit ? abs($variance) : 0,
                        'amounts_are_idr' => true,
                        'journal_type' => 'purchase',
                        'cabang_id' => $branchId,
                        'department_id' => $departmentId,
                        'project_id' => $projectId,
                        'source_type' => Invoice::class,
                        'source_id' => $invoice->id,
                    ], $currencyId, $exchangeRate);
                }
            }

            // Calculate PPN amount — prefer ppn_rate (percentage) as single source of truth.
            // Fall back to legacy `tax` field for older records that stored it as a rate or absolute amount.
            $ppnAmount = 0;
            $actualPpnAmount = 0; // Track actual PPN amount that gets posted
            $subtotalAmount = $subtotal;
            $invoice->loadMissing('invoiceItem');
            $ppnOriginalFromItems = (float) $invoice->invoiceItem->sum('tax_amount');
            $ppnRateVal = (float) ($invoice->ppn_rate ?? 0);
            if ($ppnOriginalFromItems > 0) {
                // Purchase invoices can store an effective rate derived from rounded
                // line-level tax amounts. Post the stored nominal tax to avoid
                // reintroducing rounding drift in IDR journals.
                $ppnAmount = $isForeignCurrencyInvoice
                    ? round($ppnOriginalFromItems * $exchangeRate, 2)
                    : round($ppnOriginalFromItems, 2);
            } elseif ($ppnRateVal > 0) {
                // Primary: ppn_rate stores the percentage (e.g. 11 for 11%)
                $ppnAmount = round($subtotalAmount * ($ppnRateVal / 100), 2);
            } elseif ((float) ($invoice->tax ?? 0) > 0) {
                // Legacy fallback: tax field may store absolute IDR amount or legacy percentage rate
                $taxValue = (float) $invoice->tax;
                $expectedByRate = round($subtotalAmount * ($taxValue / 100), 2);
                $otherFeeAmount = (float) ($invoice->other_fee_total ?? 0);
                if ($isForeignCurrencyInvoice) {
                    $otherFeeAmount = round($otherFeeAmount * $exchangeRate, 2);
                }
                $looksLikeLegacyRate = $taxValue <= 100
                    && abs($total - ($subtotalAmount + $otherFeeAmount + $expectedByRate)) < 1;
                $ppnAmount = $looksLikeLegacyRate ? $expectedByRate : $taxValue;
            }

            // Import purchase invoices should not post PPN Masukan at invoice stage.
            // PPN impor is posted at payment stage (VendorPayment) when applicable.
            if (! $isImportPurchase && $ppnAmount > 0 && $ppnMasukanCoa) {
                $entries[] = $this->createJournalEntry([
                    'coa_id' => $ppnMasukanCoa->id,
                    'date' => $date,
                    'reference' => $invoice->invoice_number,
                    'description' => 'PPN Masukan for ' . $invoice->invoice_number,
                    'debit' => $ppnAmount,
                    'credit' => 0,
                    'amounts_are_idr' => true,
                    'journal_type' => 'purchase',
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                    'source_type' => Invoice::class,
                    'source_id' => $invoice->id,
                ], $currencyId, $exchangeRate);
                $actualPpnAmount = $ppnAmount;
            }

            // Prefer the normalized other_fee JSON as the source of truth.
            // This prevents Rp 0 shipping/additional fee rows from being journalized
            // while still allowing legacy invoices without structured fees to fall
            // back to the stored grand total difference.
            $normalizedOtherFeeTotal = (float) $invoice->getOtherFeeTotalAttribute();
            if ($isForeignCurrencyInvoice) {
                $normalizedOtherFeeTotal = round($normalizedOtherFeeTotal * $exchangeRate, 2);
            }
            // Landed cost v2 (Step 1): biaya supplier bertanda "masuk HPP" → Dr 2100.20 (diserap ke HPP oleh PurchaseCostService).
            // Hanya faktur format baru (ada tanda masuk_hpp); faktur lama tidak berubah.
            $feeRate = $isForeignCurrencyInvoice ? $exchangeRate : 1.0;
            $hppFeeIdr = round(array_sum(array_column(PurchaseCostService::supplierHppFees($invoice, $feeRate), 'amount_idr')), 2);
            if (PurchaseCostService::hasFlaggedFees($invoice)) {
                $normalizedOtherFeeTotal = round(array_sum(array_map(
                    fn ($fee) => is_array($fee) ? round((float) ($fee['amount'] ?? 0) * $feeRate, 2) : 0.0,
                    (array) $invoice->other_fee
                )), 2);
            }
            if ($normalizedOtherFeeTotal > 0) {
                $totalOtherFees = $normalizedOtherFeeTotal;
            } else {
                // Legacy fallback: derive the amount from the stored grand total.
                // Treat sub-rupiah residuals as rounding noise so they do not become
                // false shipping/additional-fee journal lines.
                // PPN impor ada di total faktur tetapi baru dijurnal saat pembayaran (VendorPayment):
                // jangan sampai terbaca sebagai biaya lain-lain (beban ganda dengan PPN Masukan saat bayar).
                $ppnInTotal = $isImportPurchase ? $ppnAmount : $actualPpnAmount;
                $legacyOtherFee = max(0.0, $total - $subtotal - $ppnInTotal);
                $totalOtherFees = $legacyOtherFee >= 1 ? round($legacyOtherFee) : 0.0;
            }

            $hppFeeIdr = min($hppFeeIdr, $totalOtherFees);
            if ($hppFeeIdr > 0) {
                $purchaseCostCoa = ChartOfAccount::where('code', config('coa.purchase_cost_unbilled', '2100.20'))->first();
                if (! $purchaseCostCoa) {
                    foreach ($entries as $createdEntry) {
                        $createdEntry->forceDelete();
                    }
                    throw new \Exception('Akun ' . config('coa.purchase_cost_unbilled', '2100.20') . ' Biaya Pembelian Belum Ditagih tidak ditemukan untuk biaya masuk HPP faktur '
                        . $invoice->invoice_number . '. Solusi: jalankan php artisan migrate atau buat akun tersebut di Chart of Accounts, lalu posting ulang.');
                }
                $entries[] = $this->createJournalEntry([
                    'coa_id' => $purchaseCostCoa->id,
                    'date' => $date,
                    'reference' => $invoice->invoice_number,
                    'description' => 'Biaya supplier masuk HPP (landed cost) untuk ' . $invoice->invoice_number,
                    'debit' => $hppFeeIdr,
                    'credit' => 0,
                    'amounts_are_idr' => true,
                    'journal_type' => 'purchase',
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                    'source_type' => Invoice::class,
                    'source_id' => $invoice->id,
                ], $currencyId, $exchangeRate);
            }
            $expenseFees = round($totalOtherFees - $hppFeeIdr, 2);

            // Create journal entry for other fees if any
            if ($expenseFees > 0) {
                $expenseCoa = $invoice->expense_coa_id ? ChartOfAccount::find($invoice->expense_coa_id) : ChartOfAccount::where('code', config('coa.general_expense'))->first();
                if (! $expenseCoa) {
                    // Jangan jatuh ke akun sembarang (dulu COA id 1): biaya lain-lain harus ke akun beban yang benar.
                    // Baris yang sudah terbentuk dibatalkan agar tidak tersisa jurnal setengah jadi bila pemanggil tanpa transaksi.
                    foreach ($entries as $createdEntry) {
                        $createdEntry->forceDelete();
                    }
                    throw new \Exception('Akun beban untuk biaya lain-lain faktur ' . $invoice->invoice_number . ' tidak ditemukan (COA '
                        . ($invoice->expense_coa_id ? '#' . $invoice->expense_coa_id : config('coa.general_expense', '6100'))
                        . '). Solusi: buat/aktifkan akun tersebut di Chart of Accounts atau pilih akun beban pada faktur, lalu posting ulang.');
                }
                $entries[] = $this->createJournalEntry([
                    'coa_id' => $expenseCoa->id,
                    'date' => $date,
                    'reference' => $invoice->invoice_number,
                    'description' => 'Biaya lainnya (termasuk dari purchase receipt) untuk ' . $invoice->invoice_number,
                    'debit' => $expenseFees,
                    'credit' => 0,
                    'amounts_are_idr' => true,
                    'journal_type' => 'purchase',
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                    'source_type' => Invoice::class,
                    'source_id' => $invoice->id,
                ], $currencyId, $exchangeRate);
            }

            // Credit Accounts Payable for total amount (subtotal + actual PPN + other fees)
            $totalAmount = $subtotal + $actualPpnAmount + $totalOtherFees;

            // For asset purchases where AP was already recognized at PO approval stage,
            // deduct the already recognized AP to eliminate double AP!
            if ($isAssetPurchase && $alreadyRecognizedAssetCost > 0) {
                $totalAmount = max(0.0, round($totalAmount - $alreadyRecognizedAssetCost, 2));
            }

            if ($totalAmount > 0 && $utangCoa) {
                $apDescription = ($isAssetPurchase && $alreadyRecognizedAssetCost > 0)
                    ? 'Accounts payable (incremental/tax) for ' . $invoice->invoice_number
                    : 'Accounts payable for ' . $invoice->invoice_number;

                $creditEntry = $this->createJournalEntry([
                    'coa_id' => $utangCoa->id,
                    'date' => $date,
                    'reference' => $invoice->invoice_number,
                    'description' => $apDescription,
                    'debit' => 0,
                    'credit' => $totalAmount,
                    'amounts_are_idr' => true,
                    'journal_type' => 'purchase',
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                    'source_type' => Invoice::class,
                    'source_id' => $invoice->id,
                ], $currencyId, $exchangeRate);
                $entries[] = $creditEntry;
            } else {
                \Illuminate\Support\Facades\Log::error('Missing accounts payable COA - cannot post invoice to ledger', [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'totalAmount' => $totalAmount,
                    'utangCoa_exists' => $utangCoa ? true : false
                ]);

                throw new \Exception('Akun Hutang Dagang (COA 2101.01) tidak ditemukan. Jurnal invoice tidak dapat dibuat. Silakan konfigurasi akun tersebut di Chart of Accounts.');
            }
        }

        // Validate that entries are balanced
        try {
            $this->validateJournalEntries($entries);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Ledger posting validation failed for invoice', [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'error' => $e->getMessage(),
            ]);

            return ['status' => 'error', 'message' => 'Journal entries are not balanced', 'error' => $e->getMessage()];
        }

        return ['status' => 'posted', 'entries' => $entries];
    }

    /**
     * Post deposit creation to general ledger. Ensures deposit creation always
     * generates corresponding journal entries regardless of UI path.
     */
    /**
     * @param  int|null  $cabangId  cabang jurnal; bila null, ditentukan JournalBranchResolver (mis. dari pembuat).
     *                              Deposit dari kelebihan penerimaan wajib memakai cabang invoice/penerimaan.
     */
    public function postDeposit(\App\Models\Deposit $deposit, ?int $cabangId = null, ?string $date = null): array
    {
        // Atomic duplicate-posting guard.
        $alreadyPosted = DB::transaction(function () use ($deposit) {
            return \App\Models\JournalEntry::where('source_type', \App\Models\Deposit::class)
                ->where('source_id', $deposit->id)
                ->lockForUpdate()
                ->exists();
        });
        if ($alreadyPosted) {
            return ['status' => 'skipped', 'message' => 'Deposit already posted to ledger'];
        }

        $branchId = $cabangId ?? app(\App\Services\JournalBranchResolver::class)->resolve($deposit);
        $departmentId = app(\App\Services\JournalBranchResolver::class)->resolveDepartment($deposit);
        $projectId = app(\App\Services\JournalBranchResolver::class)->resolveProject($deposit);

        $currencyContext = $this->resolveDepositCurrencyAndRate($deposit);
        $currencyId = $currencyContext['currency_id'];
        $exchangeRate = $currencyContext['exchange_rate'];

        $entries = [];
        // Tanggal jurnal = tanggal uang diterima/dibayar (payment_date) bila diberikan pemanggil, bukan tanggal input.
        $date = $date ? Carbon::parse($date)->toDateString() : now()->toDateString();

        // Supplier deposit (uang muka pembelian)
        if ($deposit->from_model_type === 'App\\Models\\Supplier') {
            // Debit: Uang Muka (deposit account)
            if ($deposit->coa_id) {
                $entries[] = $this->createJournalEntry([
                    'coa_id' => $deposit->coa_id,
                    'date' => $date,
                    'reference' => 'DEP-' . $deposit->id,
                    'description' => 'Deposit to supplier - ' . ($deposit->fromModel->name ?? ''),
                    'debit' => $deposit->amount,
                    'credit' => 0,
                    'journal_type' => 'deposit',
                    'source_type' => \App\Models\Deposit::class,
                    'source_id' => $deposit->id,
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                ], $currencyId, $exchangeRate);
            }

            // Credit: Kas/Bank (try to find default)
            $bankCoa = \App\Models\ChartOfAccount::where('code', 'LIKE', config('coa.cash_and_bank') . '%')->first();
            if ($bankCoa) {
                $entries[] = $this->createJournalEntry([
                    'coa_id' => $bankCoa->id,
                    'date' => $date,
                    'reference' => 'DEP-' . $deposit->id,
                    'description' => 'Payment for deposit to supplier - ' . ($deposit->fromModel->name ?? ''),
                    'debit' => 0,
                    'credit' => $deposit->amount,
                    'journal_type' => 'deposit',
                    'source_type' => \App\Models\Deposit::class,
                    'source_id' => $deposit->id,
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                ], $currencyId, $exchangeRate);
            }
        } elseif ($deposit->from_model_type === 'App\\Models\\Customer') {
            // Customer deposit: Dr Kas/Bank penerima (payment_coa_id) / Cr Deposit Pelanggan (coa_id = akun liabilitas).
            // Data lama menyimpan akun kas di coa_id; bila coa_id bukan liabilitas dan payment_coa_id kosong, coa_id dipakai sebagai kas.
            $liabilityCoa = \App\Models\Deposit::customerDepositAccount();
            if (! $liabilityCoa) {
                throw new \RuntimeException('Akun Deposit Pelanggan (' . config('coa.customer_deposit') . ') tidak ditemukan; jurnal titip dana tidak dapat dibuat. Tambahkan akun tersebut di Chart of Account / Pengaturan Akuntansi.');
            }
            $cashCoaId = $deposit->payment_coa_id
                ?: ((int) $deposit->coa_id !== (int) $liabilityCoa->id && strcasecmp((string) $deposit->coa?->type, 'Liability') !== 0 ? $deposit->coa_id : null);
            if (! $cashCoaId) {
                throw new \RuntimeException("Deposit {$deposit->deposit_number} tidak memiliki akun Kas/Bank penerima (payment_coa_id); jurnal titip dana tidak dapat dibuat.");
            }

            if ($cashCoaId) {
                $entries[] = $this->createJournalEntry([
                    'coa_id' => $cashCoaId,
                    'date' => $date,
                    'reference' => 'DEP-' . $deposit->id,
                    'description' => 'Deposit from customer - ' . ($deposit->fromModel->name ?? ''),
                    'debit' => $deposit->amount,
                    'credit' => 0,
                    'journal_type' => 'deposit',
                    'source_type' => \App\Models\Deposit::class,
                    'source_id' => $deposit->id,
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                ], $currencyId, $exchangeRate);
            }

            // Credit: Customer deposit liability
            if ($liabilityCoa) {
                $entries[] = $this->createJournalEntry([
                    'coa_id' => $liabilityCoa->id,
                    'date' => $date,
                    'reference' => 'DEP-' . $deposit->id,
                    'description' => 'Deposit from customer - ' . ($deposit->fromModel->name ?? ''),
                    'debit' => 0,
                    'credit' => $deposit->amount,
                    'journal_type' => 'deposit',
                    'source_type' => \App\Models\Deposit::class,
                    'source_id' => $deposit->id,
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                ], $currencyId, $exchangeRate);
            }
        }

        // Validate
        $this->validateJournalEntries($entries);

        return ['status' => 'posted', 'entries' => $entries];
    }
    /**
     * Post vendor payment (cash/bank) to ledger. Debits AP and credits bank/cash.
     */
    public function postVendorPayment(VendorPayment $payment): array
    {
        return DB::transaction(function () use ($payment) {
            // Jurnal yang sudah dibalik (pembatalan/perubahan nominal) tidak dihitung sebagai "sudah terposting".
            $alreadyPosted = JournalEntry::where('source_type', VendorPayment::class)
                ->where('source_id', $payment->id)
                ->where('is_reversal', false)
                ->whereNull('reversal_of_transaction_id')
                ->lockForUpdate()
                ->exists();
            if ($alreadyPosted) {
                return ['status' => 'skipped', 'message' => 'VendorPayment already posted to ledger'];
            }

            $rawPaymentDate = $payment->payment_date; // goes through accessor → Carbon or null
            $date = ($rawPaymentDate instanceof \Carbon\Carbon ? $rawPaymentDate->toDateString() : null)
                ?? Carbon::now()->toDateString();
            $details = $payment->vendorPaymentDetail()->with('invoice')->get();
            $detailSnapshots = $this->syncVendorPaymentCurrencySnapshots($payment, $details);

            $total = (float) ($detailSnapshots->sum('amount_idr') ?: $payment->total_payment_idr ?: $payment->total_payment);

            if ($total <= 0) {
                return ['status' => 'skipped', 'message' => 'VendorPayment has no amount to post'];
            }

            $currencyContext = $this->resolveVendorPaymentCurrencyAndRate($payment);
            $currencyId = $currencyContext['currency_id'];
            $exchangeRate = $currencyContext['exchange_rate'];

            $utangCoa = ChartOfAccount::where('code', config('coa.accounts_payable'))->first();
            $defaultBankCoa = $payment->coa_id ? $payment->coa : ChartOfAccount::where('code', config('coa.cash_and_bank'))->first();
            $ppnMasukanCoa = ChartOfAccount::where('code', config('coa.ppn_masukan'))->first();
            $pph22Coa = ChartOfAccount::where('code', config('coa.pph22'))->first();
            $beaMasukCoa = ChartOfAccount::where('code', config('coa.import_duty'))->first();

            $entries = [];

            // Prepare official document reference & narrative description
            $docRef = $payment->payment_number ?: ('VP-' . str_pad($payment->id, 5, '0', STR_PAD_LEFT));
            $supplierName = $payment->supplier?->perusahaan ?? $payment->supplier?->name ?? 'Vendor';
            $trfRef = $payment->transfer_reference_number ? " [Ref Bank: {$payment->transfer_reference_number}]" : '';
            $baseDesc = "Pembayaran Hutang: {$supplierName} ({$docRef}){$trfRef}";

            // Resolve branch from source (prioritize direct property cabang_id)
            $branchId = $payment->cabang_id ?: app(\App\Services\JournalBranchResolver::class)->resolve($payment);
            $departmentId = app(\App\Services\JournalBranchResolver::class)->resolveDepartment($payment);
            $projectId = app(\App\Services\JournalBranchResolver::class)->resolveProject($payment);

            // Faktur Tagihan Non-Barang mengurangi akun hutangnya sendiri (2160.02 Hutang Pihak Ke Tiga), bukan Hutang Dagang.
            $otherApDebits = [];
            foreach ($detailSnapshots as $snap) {
                $apCoaId = \App\Models\NonGoodsBill::apCoaIdForInvoice($snap->invoice ?? null);
                if ($apCoaId && $apCoaId !== $utangCoa?->id && (float) $snap->amount_idr > 0) {
                    $otherApDebits[$apCoaId] = round(($otherApDebits[$apCoaId] ?? 0) + (float) $snap->amount_idr, 2);
                }
            }
            foreach ($otherApDebits as $apCoaId => $apAmount) {
                $entries[] = $this->createJournalEntry([
                    'coa_id' => $apCoaId,
                    'date' => $date,
                    'reference' => $docRef,
                    'description' => $baseDesc,
                    'debit' => $apAmount,
                    'credit' => 0,
                    'amounts_are_idr' => true,
                    'journal_type' => 'payment',
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                    'source_type' => VendorPayment::class,
                    'source_id' => $payment->id,
                ], $currencyId, $exchangeRate);
            }
            $defaultApDebit = round($total - array_sum($otherApDebits), 2);

            if ($utangCoa && $defaultApDebit > 0.005) {
                $entries[] = $this->createJournalEntry([
                    'coa_id' => $utangCoa->id,
                    'date' => $date,
                    'reference' => $docRef,
                    'description' => $baseDesc,
                    'debit' => $defaultApDebit,
                    'credit' => 0,
                    'amounts_are_idr' => true,
                    'journal_type' => 'payment',
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                    'source_type' => VendorPayment::class,
                    'source_id' => $payment->id,
                ], $currencyId, $exchangeRate);
            }

            $depositDetailsAmount = $detailSnapshots->filter(function ($detail) {
                return strtolower($detail->method ?? '') === 'deposit';
            })->sum('amount_idr');

            $paymentMarkedDeposit = strtolower($payment->payment_method ?? '') === 'deposit';
            if ($depositDetailsAmount <= 0 && $paymentMarkedDeposit) {
                $depositDetailsAmount = $total;
            }

            $depositAmount = (float) min($total, $depositDetailsAmount);
            $cashBankAmount = (float) max(0, $total - $depositAmount);

            if ($depositAmount > 0) {
                $depositCoa = $this->resolveDepositCoa($payment);
                if (!$depositCoa) {
                    Log::error('Missing deposit COA for vendor payment', [
                        'payment_id' => $payment->id,
                        'supplier_id' => $payment->supplier_id,
                        'deposit_amount' => $depositAmount,
                    ]);

                    throw new \RuntimeException('Akun deposit / uang muka supplier tidak ditemukan. Jurnal pembayaran tidak dapat dibuat tanpa COA deposit yang valid.');
                }

                $entries[] = $this->createJournalEntry([
                    'coa_id' => $depositCoa->id,
                    'date' => $date,
                    'reference' => $docRef,
                    'description' => "Pemotongan Deposit/Uang Muka: {$supplierName} ({$docRef})",
                    'debit' => 0,
                    'credit' => $depositAmount,
                    'amounts_are_idr' => true,
                    'journal_type' => 'payment',
                    'cabang_id' => $branchId,
                    'department_id' => $departmentId,
                    'project_id' => $projectId,
                    'source_type' => VendorPayment::class,
                    'source_id' => $payment->id,
                ], $currencyId, $exchangeRate);
            }

            $nonDepositDetails = $detailSnapshots->filter(function ($detail) {
                return strtolower($detail->method ?? '') !== 'deposit';
            });

            if ($nonDepositDetails->isNotEmpty()) {
                $grouped = $nonDepositDetails->groupBy(function ($detail) {
                    return $detail->coa_id ?? 'default';
                });

                foreach ($grouped as $coaKey => $group) {
                    // PPh 23 dipotong saat bayar: Kas/Bank keluar neto, potongan ke Utang PPh 23 (di bawah)
                    $amount = round((float) $group->sum('amount_idr') - (float) $group->sum(fn ($d) => $this->vendorPaymentPph23Idr($d)), 2);
                    if ($amount <= 0) {
                        continue;
                    }

                    $coa = $coaKey === 'default'
                        ? $defaultBankCoa
                        : ChartOfAccount::find($group->first()->coa_id);

                    if (!$coa) {
                        $coa = $defaultBankCoa;
                    }

                    if (!$coa) {
                        Log::error('No COA found for payment group', [
                            'coaKey' => $coaKey,
                            'group' => $group->toArray()
                        ]);
                        throw new \Exception('Akun COA untuk metode pembayaran tidak ditemukan (COA ID: ' . $coaKey . '). Jurnal pembayaran tidak dapat dibuat. Silakan periksa konfigurasi akun di Chart of Accounts.');
                    }

                    $methodName = $group->first()->method ?? $payment->payment_method ?? 'Kas/Bank';
                    $entries[] = $this->createJournalEntry([
                        'coa_id' => $coa->id,
                        'date' => $date,
                        'reference' => $docRef,
                        'description' => "Pengeluaran {$methodName}: {$supplierName} ({$docRef}){$trfRef}",
                        'debit' => 0,
                        'credit' => $amount,
                        'amounts_are_idr' => true,
                        'journal_type' => 'payment',
                        'cabang_id' => $branchId,
                        'department_id' => $departmentId,
                        'project_id' => $projectId,
                        'source_type' => VendorPayment::class,
                        'source_id' => $payment->id,
                    ], $currencyId, $exchangeRate);
                }
                $pph23Idr = round((float) $nonDepositDetails->sum(fn ($d) => $this->vendorPaymentPph23Idr($d)), 2);
                if ($pph23Idr > 0) {
                    $pph23Coa = ChartOfAccount::where('code', config('coa.pph23_payable', '2120.02'))->first();
                    if (! $pph23Coa) {
                        throw new \RuntimeException('Akun Utang PPh 23 (' . config('coa.pph23_payable', '2120.02') . ') tidak ditemukan. Solusi: buat akun tersebut di Chart of Accounts lalu posting ulang pembayaran.');
                    }
                    $entries[] = $this->createJournalEntry([
                        'coa_id' => $pph23Coa->id,
                        'date' => $date,
                        'reference' => $docRef,
                        'description' => "Potongan PPh 23: {$supplierName} ({$docRef})",
                        'debit' => 0,
                        'credit' => $pph23Idr,
                        'amounts_are_idr' => true,
                        'journal_type' => 'payment',
                        'cabang_id' => $branchId,
                        'department_id' => $departmentId,
                        'project_id' => $projectId,
                        'source_type' => VendorPayment::class,
                        'source_id' => $payment->id,
                    ], $currencyId, $exchangeRate);
                }
            } elseif ($cashBankAmount > 0) {
                // If no details or all details are deposit, use payment's coa_id or default bank coa
                $coa = $defaultBankCoa ?: ($payment->coa_id ? ChartOfAccount::find($payment->coa_id) : null);
                if ($coa) {
                    $methodName = $payment->payment_method ?: 'Kas/Bank';
                    $entries[] = $this->createJournalEntry([
                        'coa_id' => $coa->id,
                        'date' => $date,
                        'reference' => $docRef,
                        'description' => "Pengeluaran {$methodName}: {$supplierName} ({$docRef}){$trfRef}",
                        'debit' => 0,
                        'credit' => $cashBankAmount,
                        'amounts_are_idr' => true,
                        'journal_type' => 'payment',
                        'cabang_id' => $branchId,
                        'department_id' => $departmentId,
                        'project_id' => $projectId,
                        'source_type' => VendorPayment::class,
                        'source_id' => $payment->id,
                    ], $currencyId, $exchangeRate);
                } else {
                    Log::error('No COA available for payment credit entry', [
                        'payment_id' => $payment->id,
                        'defaultBankCoa_exists' => $defaultBankCoa ? true : false,
                        'payment_coa_id' => $payment->coa_id
                    ]);
                    throw new \Exception('Akun Bank/Kas tidak dikonfigurasi. Jurnal pembayaran tidak dapat diseimbangkan. Silakan hubungi administrator keuangan.');
                }
            }

            if ($payment->is_import_payment && $defaultBankCoa) {
                $importDefinitions = [
                    [
                        'amount' => (float) $payment->ppn_import_amount,
                        'debit_coa' => $ppnMasukanCoa,
                        'description' => 'PPN Impor'
                    ],
                    [
                        'amount' => (float) $payment->pph22_amount,
                        'debit_coa' => $pph22Coa,
                        'description' => 'PPh 22 Impor'
                    ],
                    [
                        'amount' => (float) $payment->bea_masuk_amount,
                        'debit_coa' => $beaMasukCoa,
                        'description' => 'Bea Masuk'
                    ],
                ];

                foreach ($importDefinitions as $definition) {
                    $amount = $definition['amount'];
                    $debitCoa = $definition['debit_coa'];
                    if ($amount <= 0 || !$debitCoa) {
                        continue;
                    }

                    $entries[] = $this->createJournalEntry([
                        'coa_id' => $debitCoa->id,
                        'date' => $date,
                        'reference' => 'PAY-' . ($payment->id ?? 'N/A'),
                        'description' => $definition['description'] . ' payment id ' . $payment->id,
                        'debit' => $amount,
                        'credit' => 0,
                        'amounts_are_idr' => true,
                        'journal_type' => 'payment',
                        'cabang_id' => $branchId,
                        'department_id' => $departmentId,
                        'project_id' => $projectId,
                        'source_type' => VendorPayment::class,
                        'source_id' => $payment->id,
                    ], $currencyId, $exchangeRate);

                    $entries[] = $this->createJournalEntry([
                        'coa_id' => $defaultBankCoa->id,
                        'date' => $date,
                        'reference' => 'PAY-' . ($payment->id ?? 'N/A'),
                        'description' => 'Kas/Bank ' . strtolower($definition['description']) . ' payment id ' . $payment->id,
                        'debit' => 0,
                        'credit' => $amount,
                        'amounts_are_idr' => true,
                        'journal_type' => 'payment',
                        'cabang_id' => $branchId,
                        'department_id' => $departmentId,
                        'project_id' => $projectId,
                        'source_type' => VendorPayment::class,
                        'source_id' => $payment->id,
                    ], $currencyId, $exchangeRate);
                }
            }

            // Validate that entries are balanced
            $this->validateJournalEntries($entries);

            return ['status' => 'posted', 'entries' => $entries];
        });
    }

    /** PPh 23 detail dalam Rupiah (kurs sama dengan amount → amount_idr). */
    private function vendorPaymentPph23Idr($detail): float
    {
        $pph = (float) ($detail->pph23_amount ?? 0);
        if ($pph <= 0) {
            return 0.0;
        }
        $amount = (float) ($detail->amount ?? 0);
        $ratio = $amount > 0 && (float) ($detail->amount_idr ?? 0) > 0 ? (float) $detail->amount_idr / $amount : 1.0;

        return round($pph * $ratio, 2);
    }

    protected function resolveDepositCoa(VendorPayment $payment): ?ChartOfAccount
    {
        $deposit = Deposit::where('from_model_type', Supplier::class)
            ->where('from_model_id', $payment->supplier_id)
            ->where('status', 'active')
            ->first();

        if ($deposit && $deposit->coa) {
            return $deposit->coa;
        }

        // T3.4: akun Deposit Customer dari Pengaturan Akuntansi (bila flag hidup) sebelum daftar bawaan
        if ($explicit = app(AccountingSettings::class)->explicit('customer_deposit')) {
            return $explicit;
        }

        $preferredCodes = ['1150.01', '1150.02', '1150'];
        foreach ($preferredCodes as $code) {
            $coa = ChartOfAccount::where('code', $code)->first();
            if ($coa) {
                return $coa;
            }
        }

        return ChartOfAccount::where('name', 'LIKE', '%UANG MUKA%')->first();
    }

    protected function syncVendorPaymentCurrencySnapshots(VendorPayment $payment, \Illuminate\Support\Collection $details): \Illuminate\Support\Collection
    {
        if ($details->isEmpty()) {
            $context = $this->resolveVendorPaymentCurrencyAndRate($payment);
            $rate = (float) ($context['exchange_rate'] ?? 1);
            $rate = $rate > 0 ? $rate : 1.0;
            $amountOriginal = (float) ($payment->total_payment ?? 0);
            $amountIdr = round($amountOriginal * $rate, 2);

            $payment->forceFill([
                'currency_id' => $this->validCurrencyId($context['currency_id'] ?? null),
                'exchange_rate' => $rate,
                'total_payment_idr' => $amountIdr,
            ])->saveQuietly();

            return collect([(object) [
                'method' => $payment->payment_method,
                'coa_id' => $payment->coa_id,
                'amount' => $amountOriginal,
                'amount_idr' => $amountIdr,
                'currency_id' => $this->validCurrencyId($context['currency_id'] ?? null),
                'exchange_rate' => $rate,
            ]]);
        }

        $snapshots = $details->map(function ($detail) {
            $context = $detail->invoice?->exists
                ? $this->resolveInvoiceCurrencyAndRate($detail->invoice)
                : [
                    'currency_id' => is_numeric($detail->currency_id ?? null) ? (int) $detail->currency_id : null,
                    'exchange_rate' => (float) ($detail->exchange_rate ?? 1),
                ];

            $rate = (float) ($context['exchange_rate'] ?? 1);
            $rate = $rate > 0 ? $rate : 1.0;
            $amountOriginal = (float) ($detail->amount ?? 0);
            $amountIdr = round($amountOriginal * $rate, 2);

            $detail->forceFill([
                'currency_id' => $this->validCurrencyId($context['currency_id'] ?? null),
                'exchange_rate' => $rate,
                'amount_idr' => $amountIdr,
            ])->saveQuietly();

            return (object) [
                'method' => $detail->method,
                'coa_id' => $detail->coa_id,
                'amount' => $amountOriginal,
                'amount_idr' => $amountIdr,
                'pph23_amount' => (float) ($detail->pph23_amount ?? 0),
                'currency_id' => $this->validCurrencyId($context['currency_id'] ?? null),
                'exchange_rate' => $rate,
                'invoice' => $detail->invoice,
            ];
        });

        $uniqueCurrencies = $snapshots
            ->unique(fn ($snapshot) => ($snapshot->currency_id ?? 'null') . ':' . number_format((float) $snapshot->exchange_rate, 8, '.', ''));

        if ($uniqueCurrencies->count() > 1) {
            throw new \RuntimeException('Vendor payment hanya boleh membayar invoice dengan satu mata uang dan satu rate. Pisahkan pembayaran multi-currency.');
        }

        $first = $snapshots->first();
        $payment->forceFill([
            'currency_id' => $first?->currency_id,
            'exchange_rate' => (float) ($first?->exchange_rate ?? 1),
            'total_payment_idr' => round((float) $snapshots->sum('amount_idr'), 2),
        ])->saveQuietly();

        return $snapshots;
    }

    protected function validCurrencyId(mixed $currencyId): ?int
    {
        if (! is_numeric($currencyId)) {
            return null;
        }

        $currencyId = (int) $currencyId;

        return \App\Models\Currency::whereKey($currencyId)->exists() ? $currencyId : null;
    }

    public function postCustomerReceipt(\App\Models\CustomerReceipt $receipt): array
    {
        return DB::transaction(function () use ($receipt) {
            $alreadyPosted = JournalEntry::where('source_type', \App\Models\CustomerReceipt::class)
                ->where('source_id', $receipt->id)
                ->lockForUpdate()
                ->exists();
            if ($alreadyPosted) {
                return ['status' => 'skipped', 'message' => 'CustomerReceipt already posted to ledger'];
            }

            $date = $receipt->payment_date ?? Carbon::now()->toDateString();
            $details = $receipt->customerReceiptItem()->with('invoice')->get();
            $detailSnapshots = $this->syncCustomerReceiptCurrencySnapshots($receipt, $details);

            $total = (float) ($detailSnapshots->sum('amount_idr') ?: $receipt->total_payment_idr ?: $receipt->total_payment);

            if ($total <= 0) {
                return ['status' => 'skipped', 'message' => 'CustomerReceipt has no amount to post'];
            }

            $currencyContext = $this->resolveCustomerReceiptCurrencyAndRate($receipt);
            $currencyId = $currencyContext['currency_id'];
            $exchangeRate = $currencyContext['exchange_rate'];

            // For customer receipt: Debit Cash/Bank, Credit Account Receivable (Piutang Dagang)
            // T3.4 (flag accounting_settings): akun Pengaturan Akuntansi didahulukan; tanpa pengaturan = perilaku lama.
            $settings = app(AccountingSettings::class);
            $piutangCoa = $this->resolveCustomerReceiptPiutangCoa($receipt, $settings);
            $defaultBankCoa = $receipt->coa_id ? $receipt->coa : ($settings->explicit('cash_bank_default') ?? ChartOfAccount::where('code', config('coa.cash_and_bank'))->first());

            $entries = [];

            if ($piutangCoa) {
                $entries[] = $this->createJournalEntry([
                    'coa_id' => $piutangCoa->id,
                    'date' => $date,
                    'reference' => 'REC-' . ($receipt->id ?? 'N/A'),
                    'description' => 'Customer receipt for receipt id ' . $receipt->id,
                    'debit' => 0,
                    'credit' => $total,
                    'amounts_are_idr' => true,
                    'journal_type' => 'receipt',
                    'source_type' => \App\Models\CustomerReceipt::class,
                    'source_id' => $receipt->id,
                ], $currencyId, $exchangeRate);
            }

            $depositDetailsAmount = $detailSnapshots->filter(function ($detail) {
                return strtolower($detail->method ?? '') === 'deposit';
            })->sum('amount_idr');

            $paymentMarkedDeposit = strtolower($receipt->payment_method ?? '') === 'deposit';
            if ($depositDetailsAmount <= 0 && $paymentMarkedDeposit) {
                $depositDetailsAmount = $total;
            }

            $depositAmount = (float) min($total, $depositDetailsAmount);
            $cashBankAmount = (float) max(0, $total - $depositAmount);

            if ($depositAmount > 0) {
                $depositCoa = $this->resolveDepositCoaForCustomer($receipt);
                if (!$depositCoa) {
                    Log::error('Missing deposit COA for customer receipt', [
                        'receipt_id' => $receipt->id,
                        'customer_id' => $receipt->customer_id,
                        'deposit_amount' => $depositAmount,
                    ]);

                    throw new \RuntimeException('Akun deposit / uang muka pelanggan tidak ditemukan. Jurnal penerimaan tidak dapat dibuat tanpa COA deposit yang valid.');
                }

                $entries[] = $this->createJournalEntry([
                    'coa_id' => $depositCoa->id,
                    'date' => $date,
                    'reference' => 'REC-' . ($receipt->id ?? 'N/A'),
                    'description' => 'Deposit / Uang Muka usage for receipt id ' . $receipt->id,
                    'debit' => $depositAmount,
                    'credit' => 0,
                    'amounts_are_idr' => true,
                    'journal_type' => 'receipt',
                    'source_type' => \App\Models\CustomerReceipt::class,
                    'source_id' => $receipt->id,
                ], $currencyId, $exchangeRate);
            }

            $nonDepositDetails = $detailSnapshots->filter(function ($detail) {
                return strtolower($detail->method ?? '') !== 'deposit';
            });

            if ($nonDepositDetails->isNotEmpty()) {
                $grouped = $nonDepositDetails->groupBy(function ($detail) {
                    return $detail->coa_id ?? 'default';
                });

                foreach ($grouped as $coaKey => $group) {
                    $amount = round((float) $group->sum('amount_idr'), 2);
                    if (abs($amount) < 0.005) {
                        continue;
                    }

                    $coa = $coaKey === 'default'
                        ? $defaultBankCoa
                        : ChartOfAccount::find($group->first()->coa_id);

                    if (!$coa) {
                        $coa = $defaultBankCoa;
                    }

                    if (!$coa) {
                        Log::error('No COA found for receipt group', [
                            'coaKey' => $coaKey,
                            'group' => $group->toArray()
                        ]);
                        throw new \Exception('Akun COA untuk metode penerimaan pembayaran tidak ditemukan (COA ID: ' . $coaKey . '). Jurnal penerimaan tidak dapat dibuat. Silakan periksa konfigurasi akun di Chart of Accounts.');
                    }

                    $entries[] = $this->createJournalEntry([
                        'coa_id' => $coa->id,
                        'date' => $date,
                        'reference' => 'REC-' . ($receipt->id ?? 'N/A'),
                        'description' => match (true) {
                            $group->first()->method === \App\Services\CustomerReceiptAllocator::WRITE_OFF_METHOD => 'Selisih pembayaran ke Pembulatan untuk receipt id ' . $receipt->id,
                            in_array($group->first()->method, \App\Services\ReceiptAdjustments::labels(), true) => 'Potongan ' . $group->first()->method . ' untuk receipt id ' . $receipt->id
                                . (($refs = $group->pluck('reference')->filter()->unique()->implode(', ')) !== '' ? ' (bukti potong ' . $refs . ')' : ''),
                            default => 'Bank/Cash for receipt id ' . $receipt->id . ' via ' . ($group->first()->method ?? 'Cash/Bank'),
                        },
                        // Minus = kelebihan bayar kecil yang diakui sebagai pendapatan Pembulatan (kredit).
                        'debit' => max(0, $amount),
                        'credit' => max(0, -$amount),
                        'amounts_are_idr' => true,
                        'journal_type' => 'receipt',
                        'source_type' => \App\Models\CustomerReceipt::class,
                        'source_id' => $receipt->id,
                    ], $currencyId, $exchangeRate);
                }
            } elseif ($cashBankAmount > 0) {
                // If no details or all details are deposit, use receipt's coa_id or default bank coa
                $coa = $defaultBankCoa ?: ($receipt->coa_id ? ChartOfAccount::find($receipt->coa_id) : null);
                if ($coa) {
                    $entries[] = $this->createJournalEntry([
                        'coa_id' => $coa->id,
                        'date' => $date,
                        'reference' => 'REC-' . ($receipt->id ?? 'N/A'),
                        'description' => 'Bank/Cash for receipt id ' . $receipt->id,
                        'debit' => $cashBankAmount,
                        'credit' => 0,
                        'amounts_are_idr' => true,
                        'journal_type' => 'receipt',
                        'source_type' => \App\Models\CustomerReceipt::class,
                        'source_id' => $receipt->id,
                    ], $currencyId, $exchangeRate);
                } else {
                    Log::error('No COA available for receipt debit entry', [
                        'receipt_id' => $receipt->id,
                        'defaultBankCoa_exists' => $defaultBankCoa ? true : false,
                        'receipt_coa_id' => $receipt->coa_id
                    ]);
                    throw new \Exception('Akun Bank/Kas tidak dikonfigurasi untuk penerimaan pembayaran. Jurnal tidak dapat diseimbangkan. Silakan hubungi administrator keuangan.');
                }
            }

            return ['status' => 'success', 'message' => 'CustomerReceipt posted to ledger', 'entries' => $entries];
        });
    }

    protected function syncCustomerReceiptCurrencySnapshots(\App\Models\CustomerReceipt $receipt, \Illuminate\Support\Collection $details): \Illuminate\Support\Collection
    {
        if ($details->isEmpty()) {
            $context = $this->resolveCustomerReceiptCurrencyAndRate($receipt);
            $rate = (float) ($context['exchange_rate'] ?? 1);
            $rate = $rate > 0 ? $rate : 1.0;
            $amountIdr = (float) ($receipt->total_payment_idr ?: ($receipt->total_payment ?? 0));

            $receipt->forceFill([
                'currency_id' => $this->validCurrencyId($context['currency_id'] ?? null),
                'exchange_rate' => $rate,
                'total_payment_idr' => round($amountIdr, 2),
            ])->saveQuietly();

            return collect([(object) [
                'method' => $receipt->payment_method,
                'coa_id' => $receipt->coa_id,
                'amount' => $amountIdr,
                'amount_idr' => round($amountIdr, 2),
                'currency_id' => $this->validCurrencyId($context['currency_id'] ?? null),
                'exchange_rate' => $rate,
            ]]);
        }

        $snapshots = $details->map(function ($detail) {
            $context = $detail->invoice?->exists
                ? $this->resolveInvoiceCurrencyAndRate($detail->invoice)
                : [
                    'currency_id' => is_numeric($detail->currency_id ?? null) ? (int) $detail->currency_id : null,
                    'exchange_rate' => (float) ($detail->exchange_rate ?? 1),
                ];

            $rate = (float) ($context['exchange_rate'] ?? 1);
            $rate = $rate > 0 ? $rate : 1.0;
            $amountIdr = (float) ($detail->amount_idr ?: ($detail->amount ?? 0));

            $detail->forceFill([
                'currency_id' => $this->validCurrencyId($context['currency_id'] ?? null),
                'exchange_rate' => $rate,
                'amount_idr' => round($amountIdr, 2),
            ])->saveQuietly();

            return (object) [
                'method' => $detail->method,
                'coa_id' => $detail->coa_id,
                'amount' => (float) ($detail->amount ?? 0),
                'amount_idr' => round($amountIdr, 2),
                'currency_id' => $this->validCurrencyId($context['currency_id'] ?? null),
                'exchange_rate' => $rate,
            ];
        });

        $uniqueCurrencies = $snapshots
            ->unique(fn ($snapshot) => ($snapshot->currency_id ?? 'null') . ':' . number_format((float) $snapshot->exchange_rate, 8, '.', ''));

        if ($uniqueCurrencies->count() > 1) {
            throw new \RuntimeException('Customer receipt hanya boleh membayar invoice dengan satu mata uang dan satu rate. Pisahkan penerimaan multi-currency.');
        }

        $first = $snapshots->first();
        $receipt->forceFill([
            'currency_id' => $first?->currency_id,
            'exchange_rate' => (float) ($first?->exchange_rate ?? 1),
            'total_payment_idr' => round((float) $snapshots->sum('amount_idr'), 2),
        ])->saveQuietly();

        return $snapshots;
    }

    /**
     * Pemakaian deposit customer selalu mendebit akun liabilitas Deposit Pelanggan (2160.04) — akun yang sama yang dikredit saat
     * titip dana/kelebihan bayar. Dulu memakai deposits.coa_id yang berisi akun KAS sehingga pemakaian deposit mendebit Kas.
     */
    private function resolveDepositCoaForCustomer(\App\Models\CustomerReceipt $receipt): ?ChartOfAccount
    {
        return \App\Models\Deposit::customerDepositAccount();
    }

    /**
     * Reverse a set of journal entries identified by their shared transaction_id.
     *
     * Creates mirror entries (debit ↔ credit swapped) dated on $reversalDate,
     * and marks both the original entries and the new reversal entries with the
     * is_reversal / reversal_of_transaction_id relationship fields.
     *
     * @param  string  $transactionId  The transaction_id shared by the entries to reverse.
     * @param  \Carbon\Carbon|string|null  $reversalDate  Date for the reversal entries (defaults to today).
     * @return \Illuminate\Support\Collection  The newly created reversal JournalEntry models.
     */
    public function reverseJournalEntries(string $transactionId, $reversalDate = null): \Illuminate\Support\Collection
    {
        return DB::transaction(function () use ($transactionId, $reversalDate) {
            $date = $reversalDate
                ? \Carbon\Carbon::parse($reversalDate)->toDateString()
                : now()->toDateString();

            $originals = JournalEntry::where('transaction_id', $transactionId)
                ->where('is_reversal', false)
                ->get();

            if ($originals->isEmpty()) {
                throw new \RuntimeException("Tidak ada jurnal ditemukan untuk transaction_id: {$transactionId}.");
            }

            $reversalTransactionId = 'REV-' . $transactionId . '-' . now()->format('YmdHis');
            $reversals = collect();

            foreach ($originals as $entry) {
                $reversal = JournalEntry::create([
                    'coa_id'                      => $entry->coa_id,
                    'date'                        => $date,
                    'reference'                   => 'REVERSAL: ' . ($entry->reference ?? $transactionId),
                    'description'                 => 'Pembalikan Jurnal: ' . ($entry->description ?? ''),
                    'debit'                       => $entry->credit,  // swap
                    'credit'                      => $entry->debit,   // swap
                    'journal_type'                => $entry->journal_type,
                    'cabang_id'                   => $entry->cabang_id,
                    'department_id'               => $entry->department_id,
                    'project_id'                  => $entry->project_id,
                    'source_type'                 => $entry->source_type,
                    'source_id'                   => $entry->source_id,
                    'transaction_id'              => $reversalTransactionId,
                    'is_reversal'                 => true,
                    'reversal_of_transaction_id'  => $transactionId,
                ]);

                $reversals->push($reversal);
            }

            // Mark original entries as reversed
            JournalEntry::where('transaction_id', $transactionId)
                ->where('is_reversal', false)
                ->update(['reversal_of_transaction_id' => $reversalTransactionId]);

            Log::info('LedgerPostingService: journal reversal created', [
                'original_transaction_id' => $transactionId,
                'reversal_transaction_id' => $reversalTransactionId,
                'entries_reversed'        => $reversals->count(),
            ]);

            return $reversals;
        });
    }

    /**
     * Reverse all journal entries for a given invoice source.
     *
     * This is intended for legacy cleanup/backfill when purchase invoice journal
     * entries were created without a transaction_id. It mirrors the entries and
     * links the originals to the generated reversal batch using reversal_of_transaction_id.
     */
    public function reverseInvoiceJournalEntries(Invoice $invoice, $reversalDate = null): \Illuminate\Support\Collection
    {
        return DB::transaction(function () use ($invoice, $reversalDate) {
            $date = $reversalDate
                ? \Carbon\Carbon::parse($reversalDate)->toDateString()
                : now()->toDateString();

            $originals = JournalEntry::withoutGlobalScopes()
                ->where('source_type', Invoice::class)
                ->where('source_id', $invoice->id)
                ->where('is_reversal', false)
                ->whereNull('reversal_of_transaction_id')
                ->get();

            if ($originals->isEmpty()) {
                throw new \RuntimeException("Tidak ada jurnal ditemukan untuk invoice ID: {$invoice->id}.");
            }

            $reversalTransactionId = 'REV-INVOICE-' . $invoice->id . '-' . now()->format('YmdHis');
            $reversals = collect();

            foreach ($originals as $entry) {
                $reversal = JournalEntry::create([
                    'coa_id'                      => $entry->coa_id,
                    'date'                        => $date,
                    'reference'                   => 'REVERSAL: ' . ($entry->reference ?? $invoice->invoice_number),
                    'description'                 => 'Pembalikan Jurnal Invoice: ' . ($entry->description ?? ''),
                    'debit'                       => $entry->credit,
                    'credit'                      => $entry->debit,
                    'journal_type'                => $entry->journal_type,
                    'cabang_id'                   => $entry->cabang_id,
                    'department_id'               => $entry->department_id,
                    'project_id'                  => $entry->project_id,
                    'source_type'                 => $entry->source_type,
                    'source_id'                   => $entry->source_id,
                    'transaction_id'              => $reversalTransactionId,
                    'is_reversal'                 => true,
                    'reversal_of_transaction_id'  => $invoice->id,
                ]);

                $reversals->push($reversal);
            }

            JournalEntry::withoutGlobalScopes()
                ->where('source_type', Invoice::class)
                ->where('source_id', $invoice->id)
                ->where('is_reversal', false)
                ->whereNull('reversal_of_transaction_id')
                ->update(['reversal_of_transaction_id' => $reversalTransactionId]);

            Log::info('LedgerPostingService: invoice journal reversal created', [
                'invoice_id'              => $invoice->id,
                'invoice_number'          => $invoice->invoice_number,
                'reversal_transaction_id' => $reversalTransactionId,
                'entries_reversed'        => $reversals->count(),
            ]);

            return $reversals;
        });
    }

    /**
     * Helper to create a JournalEntry, automatically handling foreign currency conversion to IDR.
     */
    /**
     * Jurnal dua baris (Dr/Cr, Rupiah) yang menempel pada penerimaan customer: pencairan giro / biaya tolak giro.
     */
    /** Dana masuk tanpa nama customer: Dr Kas/Bank penerima / Cr 2160.05 Titipan Belum Teridentifikasi. */
    public function postUnidentifiedReceipt(\App\Models\UnidentifiedReceipt $receipt, int $holdingCoaId): void
    {
        $date = $receipt->receipt_date->toDateString();
        $description = "Dana masuk belum teridentifikasi {$receipt->number}" . ($receipt->reference ? " ({$receipt->reference})" : '');
        foreach ([[(int) $receipt->coa_id, (float) $receipt->amount, 0], [$holdingCoaId, 0, (float) $receipt->amount]] as [$coaId, $debit, $credit]) {
            $this->createJournalEntry([
                'coa_id' => $coaId,
                'date' => $date,
                'reference' => $receipt->number,
                'description' => $description,
                'debit' => $debit,
                'credit' => $credit,
                'amounts_are_idr' => true,
                'journal_type' => 'unidentified_receipt',
                'cabang_id' => $receipt->cabang_id,
                'source_type' => \App\Models\UnidentifiedReceipt::class,
                'source_id' => $receipt->id,
            ], null, 1.0);
        }
    }

    /** Pengembalian (refund) titip dana customer: Dr Deposit Pelanggan (2160.04) / Cr Kas-Bank pengembalian pada tanggal refund aktual. */
    public function postDepositRefund(\App\Models\DepositRefund $refund, \App\Models\Deposit $deposit, int $liabilityCoaId): void
    {
        $alreadyPosted = \App\Models\JournalEntry::where('source_type', \App\Models\DepositRefund::class)
            ->where('source_id', $refund->id)
            ->exists();
        if ($alreadyPosted) {
            return;
        }

        $date = $refund->refund_date instanceof \DateTimeInterface
            ? $refund->refund_date->format('Y-m-d')
            : substr((string) $refund->refund_date, 0, 10);
        $amount = round((float) $refund->amount, 2);
        $customerName = $deposit->fromModel?->name ?? '';
        $description = "Refund titip dana {$deposit->deposit_number} ({$refund->refund_number})"
            . ($customerName ? " - {$customerName}" : '')
            . ($refund->payment_reference ? " [{$refund->payment_reference}]" : '');
        $branchId = $refund->cabang_id ?? $deposit->cabang_id;

        foreach ([[$liabilityCoaId, $amount, 0], [(int) $refund->coa_id, 0, $amount]] as [$coaId, $debit, $credit]) {
            $this->createJournalEntry([
                'coa_id' => $coaId,
                'date' => $date,
                'reference' => $refund->refund_number,
                'description' => $description,
                'debit' => $debit,
                'credit' => $credit,
                'amounts_are_idr' => true,
                'journal_type' => 'deposit_refund',
                'cabang_id' => $branchId,
                'source_type' => \App\Models\DepositRefund::class,
                'source_id' => $refund->id,
            ], null, 1.0);
        }
    }

    public function postReceiptAdjustment(\App\Models\CustomerReceipt $receipt, int $debitCoaId, int $creditCoaId, float $amount, string $date, string $description, string $type): void
    {
        foreach ([[$debitCoaId, $amount, 0], [$creditCoaId, 0, $amount]] as [$coaId, $debit, $credit]) {
            $this->createJournalEntry([
                'coa_id' => $coaId,
                'date' => $date,
                'reference' => 'REC-' . $receipt->id,
                'description' => $description,
                'debit' => $debit,
                'credit' => $credit,
                'amounts_are_idr' => true,
                'journal_type' => $type,
                'cabang_id' => $receipt->cabang_id,
                'source_type' => \App\Models\CustomerReceipt::class,
                'source_id' => $receipt->id,
            ], null, 1.0);
        }
    }

    private function createJournalEntry(array $data, ?int $currencyId, float $exchangeRate): JournalEntry
    {
        $coaId = $data['coa_id'] ?? null;
        if ($coaId) {
            $this->validateNonParentCoa($coaId);
        }

        $debitOrig = (float) ($data['debit'] ?? 0);
        $creditOrig = (float) ($data['credit'] ?? 0);
        $amountsAreIdr = (bool) ($data['amounts_are_idr'] ?? false);

        unset($data['amounts_are_idr']);

        // Convert amounts to IDR for the ledger
        if (! $amountsAreIdr && $currencyId && $exchangeRate > 1.0) {
            $debitIdr = round($debitOrig * $exchangeRate, 2);
            $creditIdr = round($creditOrig * $exchangeRate, 2);
            $originalAmount = max($debitOrig, $creditOrig);
        } else {
            $debitIdr = $debitOrig;
            $creditIdr = $creditOrig;
            $originalAmount = $amountsAreIdr && $currencyId && $exchangeRate > 1.0
                ? round(max($debitOrig, $creditOrig) / $exchangeRate, 4)
                : max($debitOrig, $creditOrig);

            $currencyId = $currencyId ?: \App\Support\CurrencyConversionResolver::resolveCurrencyIdByCode('IDR');
            $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;
        }

        $entryData = array_merge($data, [
            'debit' => $debitIdr,
            'credit' => $creditIdr,
            'currency_id' => $currencyId,
            'exchange_rate' => $exchangeRate,
            'amount_original_currency' => $originalAmount,
        ]);

        return JournalEntry::create($entryData);
    }

    /**
     * Resolve the currency ID and exchange rate for a given Invoice.
     */
    private function resolveInvoiceCurrencyAndRate(Invoice $invoice): array
    {
        $currencyId = null;
        $exchangeRate = 1.0;

        if (is_numeric($invoice->currency_id ?? null)) {
            $currencyId = (int) $invoice->currency_id;
            $exchangeRate = (float) ($invoice->exchange_rate ?? 1.0);
        } elseif ($invoice->from_model_type === 'App\\Models\\PurchaseOrder' || $invoice->from_model_type === 'App\Models\PurchaseOrder') {
            $po = $invoice->fromModel;
            if ($po) {
                $context = app(PurchaseInvoiceAccountingService::class)->currencyContextFromPurchaseOrderIds([$po->id]);
                if ($context) {
                    $currencyId = $context['currency_id'];
                    $exchangeRate = (float) ($context['exchange_rate'] ?? 1.0);
                }
            }
        } elseif ($invoice->from_model_type === 'App\\Models\\PurchaseReceipt' || $invoice->from_model_type === 'App\Models\PurchaseReceipt') {
            $receipt = $invoice->fromModel;
            if ($receipt) {
                $currencyId = $receipt->currency_id;
                if ($receipt->purchaseOrder) {
                    $poCurrency = $receipt->purchaseOrder->purchaseOrderCurrency()->firstWhere('currency_id', $currencyId);
                    if ($poCurrency) {
                        $exchangeRate = (float) ($poCurrency->nominal ?? 1.0);
                    }
                }
            }
        } elseif ($invoice->from_model_type === 'App\\Models\\SaleOrder' || $invoice->from_model_type === 'App\Models\SaleOrder') {
            $so = $invoice->fromModel;
            if ($so) {
                $currencyId = $so->currency_id;
                $exchangeRate = (float) ($so->exchange_rate ?? 1.0);
            }
        }

        // Fallback to default rate if not resolved
        if ($currencyId && $exchangeRate <= 1.0) {
            $exchangeRate = \App\Support\CurrencyConversionResolver::resolveRate($currencyId);
        }

        return [
            'currency_id' => $currencyId,
            'exchange_rate' => $exchangeRate > 0 ? $exchangeRate : 1.0,
        ];
    }

    /**
     * Resolve the currency ID and exchange rate for a given VendorPayment.
     */
    private function resolveVendorPaymentCurrencyAndRate(VendorPayment $payment): array
    {
        $currencyId = null;
        $exchangeRate = 1.0;

        $invoiceIds = collect($payment->selected_invoices ?? [])
            ->map(fn ($item) => is_array($item) ? ($item['invoice_id'] ?? null) : $item)
            ->filter()->values();

        if ($invoiceIds->isEmpty()) {
            $invoiceIds = $payment->vendorPaymentDetail()
                ->whereNotNull('invoice_id')
                ->pluck('invoice_id')
                ->filter()
                ->values();
        }

        if ($invoiceIds->isNotEmpty()) {
            $invoice = \App\Models\Invoice::find($invoiceIds->first());
            if ($invoice) {
                return $this->resolveInvoiceCurrencyAndRate($invoice);
            }
        }

        if (is_numeric($payment->currency_id ?? null)) {
            return [
                'currency_id' => (int) $payment->currency_id,
                'exchange_rate' => (float) ($payment->exchange_rate ?? 1),
            ];
        }

        return [
            'currency_id' => $currencyId,
            'exchange_rate' => $exchangeRate,
        ];
    }

    /**
     * Resolve the currency ID and exchange rate for a given CustomerReceipt.
     */
    private function resolveCustomerReceiptCurrencyAndRate(\App\Models\CustomerReceipt $receipt): array
    {
        $currencyId = null;
        $exchangeRate = 1.0;

        $invoiceIds = collect($receipt->selected_invoices ?? [])
            ->map(fn ($item) => is_array($item) ? ($item['invoice_id'] ?? null) : $item)
            ->filter()->values();

        if ($invoiceIds->isEmpty()) {
            $invoiceIds = $receipt->customerReceiptItem()
                ->whereNotNull('invoice_id')
                ->pluck('invoice_id')
                ->filter()
                ->values();
        }

        if ($invoiceIds->isNotEmpty()) {
            $invoice = \App\Models\Invoice::find($invoiceIds->first());
            if ($invoice) {
                return $this->resolveInvoiceCurrencyAndRate($invoice);
            }
        }

        if ($receipt->invoice_id) {
            $invoice = \App\Models\Invoice::find($receipt->invoice_id);
            if ($invoice) {
                return $this->resolveInvoiceCurrencyAndRate($invoice);
            }
        }

        if (is_numeric($receipt->currency_id ?? null)) {
            return [
                'currency_id' => (int) $receipt->currency_id,
                'exchange_rate' => (float) ($receipt->exchange_rate ?? 1),
            ];
        }

        return [
            'currency_id' => $currencyId,
            'exchange_rate' => $exchangeRate,
        ];
    }

    /**
     * Resolusi cerdas akun Piutang Dagang (AR) untuk penerimaan customer:
     * 1. Prioritaskan akun eksplisit di AccountingSettings (bila diatur & valid leaf).
     * 2. Cari akun piutang dari invoice yang sedang dibayar (ar_coa_id atau jurnal invoice) agar Debit Faktur == Kredit Pelunasan.
     * 3. Ambil konfigurasi default (config/coa.accounts_receivable). Bila akun tersebut adalah akun induk (punya anak),
     *    otomatis turunkan ke sub-akun transaksi (firstLeaf) agar tidak ditolak validasi jurnal.
     */
    protected function resolveCustomerReceiptPiutangCoa(\App\Models\CustomerReceipt $receipt, AccountingSettings $settings): ?ChartOfAccount
    {
        // 1. Akun eksplisit dari Pengaturan Akuntansi
        $explicit = $settings->explicit('accounts_receivable');
        if ($explicit) {
            return $explicit->isLeaf() ? $explicit : ($explicit->ownLeaf() ?? $explicit->firstLeaf() ?? $explicit);
        }

        // 2. Prioritaskan akun piutang dari invoice yang dibayar
        $invoiceIds = collect($receipt->selected_invoices ?? [])
            ->map(fn ($item) => is_array($item) ? ($item['invoice_id'] ?? null) : $item)
            ->filter()
            ->values();

        if ($invoiceIds->isEmpty() && $receipt->customerReceiptItem()->exists()) {
            $invoiceIds = $receipt->customerReceiptItem()
                ->whereNotNull('invoice_id')
                ->pluck('invoice_id')
                ->filter()
                ->values();
        }

        if ($invoiceIds->isEmpty() && $receipt->invoice_id) {
            $invoiceIds = collect([$receipt->invoice_id]);
        }

        if ($invoiceIds->isNotEmpty()) {
            $invoiceWithArCoa = \App\Models\Invoice::withoutGlobalScopes()
                ->whereIn('id', $invoiceIds)
                ->whereNotNull('ar_coa_id')
                ->with('arCoa')
                ->first();

            if ($invoiceWithArCoa && $invoiceWithArCoa->arCoa) {
                $invCoa = $invoiceWithArCoa->arCoa;
                $leaf = $invCoa->isLeaf() ? $invCoa : ($invCoa->ownLeaf() ?? $invCoa->firstLeaf());
                if ($leaf) {
                    return $leaf;
                }
            }

            $postedArEntry = JournalEntry::withoutGlobalScopes()
                ->where('source_type', \App\Models\Invoice::class)
                ->whereIn('source_id', $invoiceIds)
                ->where('debit', '>', 0)
                ->where('journal_type', 'sales')
                ->with('coa')
                ->first();

            if ($postedArEntry && $postedArEntry->coa) {
                $entryCoa = $postedArEntry->coa;
                $leaf = $entryCoa->isLeaf() ? $entryCoa : ($entryCoa->ownLeaf() ?? $entryCoa->firstLeaf());
                if ($leaf) {
                    return $leaf;
                }
            }
        }

        // 3. Konfigurasi default (config/coa.php)
        $defaultCoa = ChartOfAccount::where('code', config('coa.accounts_receivable'))->first();
        if ($defaultCoa) {
            if ($defaultCoa->isLeaf()) {
                return $defaultCoa;
            }

            // Sub-akun 1120.xx sendiri dulu; firstLeaf() saja jatuh ke 1121.01 PIUTANG TOKOPEDIA (laporan 9 Des 2026).
            $leaf = $defaultCoa->ownLeaf() ?? $defaultCoa->firstLeaf();
            if ($leaf) {
                Log::info("Akun Piutang '{$defaultCoa->code}' merupakan akun induk; otomatis dialihkan ke sub-akun transaksi '{$leaf->code} - {$leaf->name}'.", [
                    'receipt_id' => $receipt->id,
                    'parent_coa' => $defaultCoa->code,
                    'resolved_leaf_coa' => $leaf->code,
                ]);
                return $leaf;
            }

            return $defaultCoa;
        }

        return null;
    }

    /**
     * Resolve the currency ID and exchange rate for a given Deposit.
     */
    private function resolveDepositCurrencyAndRate(\App\Models\Deposit $deposit): array
    {
        $currencyId = null;
        $exchangeRate = 1.0;

        if (isset($deposit->currency_id) && $deposit->currency_id) {
            $currencyId = $deposit->currency_id;
            $exchangeRate = \App\Support\CurrencyConversionResolver::resolveRate($currencyId);
        }

        return [
            'currency_id' => $currencyId,
            'exchange_rate' => $exchangeRate,
        ];
    }

    /**
     * Bagi nilai "barang belum tertagih" faktur pembelian per akun belum-tertagih milik produk (proporsional nilai baris faktur),
     * sama dengan akun yang dikredit saat penerimaan barang. Produk tanpa akun khusus memakai $fallback (2100.10).
     *
     * @return array<int, array{0: ChartOfAccount, 1: float}>
     */
    public function splitUnbilledByProductCoa(Invoice $invoice, float $amount, ChartOfAccount $fallback): array
    {
        $invoice->loadMissing('invoiceItem.product');
        $weights = [];
        $coas = [];
        foreach ($invoice->invoiceItem as $item) {
            $weight = abs((float) ($item->subtotal ?? 0)) ?: abs((float) $item->quantity * (float) $item->price);
            if ($weight <= 0) {
                continue;
            }
            $coa = $item->product?->resolveUnbilledPurchaseCoaOrDefault();
            $coa = ($coa && $coa->id) ? $coa : $fallback;
            $coas[$coa->id] = $coa;
            $weights[$coa->id] = ($weights[$coa->id] ?? 0.0) + $weight;
        }

        $totalWeight = array_sum($weights);
        if ($totalWeight <= 0 || count($weights) === 1) {
            return [[count($coas) === 1 ? reset($coas) : $fallback, $amount]];
        }

        $splits = [];
        $allocated = 0.0;
        $ids = array_keys($weights);
        foreach ($ids as $i => $coaId) {
            $part = $i === count($ids) - 1
                ? round($amount - $allocated, 2)
                : round($amount * $weights[$coaId] / $totalWeight, 2);
            $allocated += $part;
            if (abs($part) >= 0.005) {
                $splits[] = [$coas[$coaId], $part];
            }
        }

        return $splits;
    }
}
