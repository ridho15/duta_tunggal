<?php

namespace App\Observers;

use App\Enums\PaymentStatus;
use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\Invoice;
use App\Helpers\MoneyHelper;
use App\Services\LedgerPostingService;
use App\Services\PurchaseInvoiceAccountingService;
use App\Support\CurrencyConversionResolver;
use App\Support\ProcurementFailureNotifier;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class InvoiceObserver
{
    protected $ledger;

    public function __construct()
    {
        $this->ledger = new LedgerPostingService();
    }

    public function created(Invoice $invoice)
    {
        Log::info('InvoiceObserver: created method called', [
            'invoice_id' => $invoice->id,
            'customer_name_before' => $invoice->customer_name,
            'customer_phone_before' => $invoice->customer_phone,
            'from_model_type' => $invoice->from_model_type,
            'status' => $invoice->status,
        ]);

        // Do not create AP/AR or post journals for draft invoices
        if (strtolower((string) $invoice->status) === Invoice::STATUS_DRAFT) {
            Log::info('InvoiceObserver: invoice is in draft status, skipping AP/AR creation and journal posting', [
                'invoice_id' => $invoice->id,
            ]);
            return;
        }

        // Create AP or AR depending on source
        if ($invoice->from_model_type == 'App\\Models\\PurchaseOrder') {
            if (PurchaseInvoiceAccountingService::isPostingDeferred()) {
                Log::info('InvoiceObserver: purchase invoice posting deferred until items are saved', [
                    'invoice_id' => $invoice->id,
                ]);
                return;
            }

            $fromModel = $invoice->fromModel;
            if (! $fromModel) {
                Log::warning('InvoiceObserver: fromModel is null for purchase invoice, skipping AP creation', [
                    'invoice_id'      => $invoice->id,
                    'from_model_type' => $invoice->from_model_type,
                    'from_model_id'   => $invoice->from_model_id,
                ]);
                return;
            }
            // Create Account Payable
            $currencyId = is_numeric($invoice->currency_id ?? null) ? (int) $invoice->currency_id : null;
            $exchangeRate = (float) ($invoice->exchange_rate ?? CurrencyConversionResolver::resolveRate($currencyId));
            $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;
            $totalOriginal = (float) MoneyHelper::safeParse($invoice->total ?? 0);
            $totalIdr = round($totalOriginal * $exchangeRate, 2);
            $data = [
                'invoice_id' => $invoice->id,
                'supplier_id' => $fromModel->supplier_id,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'total_original' => $totalOriginal,
                'paid_original' => 0,
                'remaining_original' => $totalOriginal,
                'total' => $totalIdr,
                'paid' => 0,
                'remaining' => $totalIdr,
                'status' => PaymentStatus::UNPAID->value,
            ];
            // branch column may not exist on older installs; include only when present
            if (\Illuminate\Support\Facades\Schema::hasColumn('account_payables', 'cabang_id')) {
                $data['cabang_id'] = $invoice->cabang_id;
            }
            $accountPayable = AccountPayable::create($data);
            // Create Ageing Schedule
            try {
                $daysOutstanding = ($invoice->invoice_date && $invoice->due_date)
                    ? Carbon::parse($invoice->invoice_date)->diffInDays(Carbon::parse($invoice->due_date))
                    : 0;
            } catch (\Exception $e) {
                $daysOutstanding = 0;
            }
            $accountPayable->ageingSchedule()->create([
                'invoice_date' => $invoice->invoice_date,
                'due_date' => $invoice->due_date,
                'days_outstanding' => $daysOutstanding,
                'bucket' => 'Current'
            ]);

            // Post journal entries for purchase invoice (accrual basis)
            try {
                $this->ledger->postInvoice($invoice);
            } catch (Throwable $exception) {
                Log::error('InvoiceObserver: failed to post purchase invoice journal on create', [
                    'invoice_id' => $invoice->id,
                    'error'      => $exception->getMessage(),
                ]);
                if (! app()->runningInConsole()) {
                    ProcurementFailureNotifier::danger(
                        'Gagal Posting Jurnal Invoice',
                        $exception,
                        'Invoice berhasil dibuat, tetapi jurnal pembelian belum dapat diposting.'
                    );
                }
            }
        } elseif (in_array($invoice->from_model_type, ['App\\Models\\SaleOrder', 'App\\Models\\SuratJalan', 'App\\Models\\DeliveryOrder'], true) || !empty($invoice->surat_jalan_ids)) {
            $this->createSalesInvoiceAr($invoice);

            // Only post sales journal here if invoice items already exist (e.g. created beforehand).
            // When created via Filament or callers with deferred items, postSalesInvoice will be called
            // explicitly after items are persisted to prevent posting with empty items or fallback to SO.
            $hasInvoiceItems = $invoice->invoiceItem()->exists();
            $isAutoGeneratedFromCompletedSaleOrder = str_contains((string) $invoice->notes, 'Auto-generated from completed Sale Order');

            if ($hasInvoiceItems && ! $isAutoGeneratedFromCompletedSaleOrder) {
                $this->postSalesInvoice($invoice);
            }
        }

        // If invoice already paid on creation, post to ledger
        if (strtolower($invoice->status) === Invoice::STATUS_PAID && ! PurchaseInvoiceAccountingService::isPostingDeferred()) {
            try {
                $this->ledger->postInvoice($invoice);
            } catch (Throwable $exception) {
                Log::error('InvoiceObserver: failed to post paid invoice', [
                    'invoice_id' => $invoice->id,
                    'error'      => $exception->getMessage(),
                ]);
                if (! app()->runningInConsole()) {
                    ProcurementFailureNotifier::danger(
                        'Gagal Posting Invoice Lunas',
                        $exception,
                        'Invoice lunas berhasil disimpan, tetapi jurnal belum dapat diposting.'
                    );
                }
            }
        }
    }

    public function updated(Invoice $invoice)
    {
        if ($invoice->from_model_type == 'App\\Models\\PurchaseOrder' && PurchaseInvoiceAccountingService::isPostingDeferred()) {
            Log::info('InvoiceObserver: purchase invoice update posting deferred until items are saved', [
                'invoice_id' => $invoice->id,
            ]);
            return;
        }

        Log::info('InvoiceObserver: updated method called', [
            'invoice_id' => $invoice->id,
            'customer_name_before' => $invoice->getOriginal('customer_name'),
            'customer_name_after' => $invoice->customer_name,
            'customer_phone_before' => $invoice->getOriginal('customer_phone'),
            'customer_phone_after' => $invoice->customer_phone,
            'changed_attributes' => $invoice->getChanges(),
        ]);

        // Check if critical financial fields changed (amounts, dates, etc.)
        $financialFields = ['subtotal', 'total', 'ppn_rate', 'invoice_date', 'other_fee', 'shipping_dpp', 'shipping_tax'];
        $financialChanged = false;
        foreach ($financialFields as $field) {
            if ($invoice->wasChanged($field)) {
                $financialChanged = true;
                break;
            }
        }

        // If financial fields changed, reverse existing journal entries and re-post (only if invoice is NOT in draft)
        if ($financialChanged && strtolower((string) $invoice->status) !== Invoice::STATUS_DRAFT) {
            Log::info('Invoice financial fields changed, reversing and re-posting journal entries', [
                'invoice_id' => $invoice->id,
                'changed_fields' => array_intersect_key($invoice->getChanges(), array_flip($financialFields))
            ]);

            // Re-post journal entries atomically: rollback deletion if re-post fails
            try {
                \Illuminate\Support\Facades\DB::transaction(function () use ($invoice) {
                    \App\Models\JournalEntry::where('source_type', Invoice::class)
                        ->where('source_id', $invoice->id)
                        ->delete();

                    if ($this->isSalesInvoice($invoice)) {
                        $this->createSalesInvoiceAr($invoice);
                        $this->postSalesInvoice($invoice);
                    } else {
                        $this->ledger->postInvoice($invoice);
                    }
                });
            } catch (Throwable $exception) {
                Log::error('InvoiceObserver: failed to re-post journal on update', [
                    'invoice_id' => $invoice->id,
                    'error'      => $exception->getMessage(),
                ]);
                if (! app()->runningInConsole()) {
                    ProcurementFailureNotifier::warning(
                        'Gagal Memperbarui Jurnal Invoice',
                        $exception,
                        'Perubahan invoice berhasil disimpan, tetapi jurnal belum dapat diperbarui karena terjadi inkonsistensi nilai. Jurnal lama tetap dipertahankan.'
                    );
                }
            }
        }

        // When invoice status transitions from draft to sent/posted/approved, create AP/AR and post journals
        if ($invoice->wasChanged('status')) {
            $oldStatus = strtolower((string) $invoice->getOriginal('status'));
            $newStatus = strtolower((string) $invoice->status);

            if ($oldStatus === Invoice::STATUS_DRAFT && $newStatus !== Invoice::STATUS_DRAFT) {
                Log::info('InvoiceObserver: status changed from draft to ' . $newStatus . ', posting to AP/AR and ledger', [
                    'invoice_id' => $invoice->id,
                ]);

                if ($invoice->from_model_type == 'App\\Models\\PurchaseOrder') {
                    app(PurchaseInvoiceAccountingService::class)->finaliseInvoice($invoice);
                } elseif ($this->isSalesInvoice($invoice)) {
                    $this->createSalesInvoiceAr($invoice);
                    $this->postSalesInvoice($invoice);
                }
            }
        }

        // When invoice status becomes 'paid', post to ledger (if not already posted)
        if (strtolower($invoice->status) === Invoice::STATUS_PAID) {
            try {
                if ($this->isSalesInvoice($invoice)) {
                    $this->postSalesInvoice($invoice);
                } else {
                    $this->ledger->postInvoice($invoice);
                }
            } catch (Throwable $exception) {
                Log::error('InvoiceObserver: failed to post on status=paid', [
                    'invoice_id' => $invoice->id,
                    'error'      => $exception->getMessage(),
                ]);
                if (! app()->runningInConsole()) {
                    ProcurementFailureNotifier::danger(
                        'Gagal Posting Jurnal Invoice',
                        $exception,
                        'Invoice berhasil disimpan, tetapi jurnal belum dapat diposting.'
                    );
                }
            }
        }

        // When invoice status becomes 'approved', post sales invoice journal entries
        if ($invoice->wasChanged('status') && strtolower($invoice->status) === 'approved') {
            try {
                if ($this->isSalesInvoice($invoice)) {
                    $this->postSalesInvoice($invoice);
                }
            } catch (\Throwable $e) {
                Log::error('InvoiceObserver: failed to post on status=approved', [
                    'invoice_id' => $invoice->id,
                    'error'      => $e->getMessage(),
                ]);
            }
        }
    }

    public function isSalesInvoice(Invoice $invoice): bool
    {
        return in_array($invoice->from_model_type, [
            'App\\Models\\SaleOrder',
            \App\Models\SaleOrder::class,
            'App\\Models\\SuratJalan',
            \App\Models\SuratJalan::class,
            'App\\Models\\DeliveryOrder',
            \App\Models\DeliveryOrder::class,
        ], true) || ! empty($invoice->surat_jalan_ids);
    }

    public function createSalesInvoiceAr(Invoice $invoice): void
    {
        $fromModel = $invoice->fromModel;
        if (! $fromModel && ! empty($invoice->surat_jalan_ids)) {
            $fromModel = \App\Models\SuratJalan::find($invoice->surat_jalan_ids[0] ?? null);
        }

        if (! $fromModel && empty($invoice->customer_id) && ! $invoice->customer) {
            Log::warning('InvoiceObserver: fromModel and customer are null for sales invoice, skipping AR creation', [
                'invoice_id'      => $invoice->id,
                'from_model_type' => $invoice->from_model_type,
                'from_model_id'   => $invoice->from_model_id,
            ]);
            return;
        }
        // Create Account Receivable
        $currencyId = is_numeric($invoice->currency_id ?? null) ? (int) $invoice->currency_id : null;
        $exchangeRate = (float) ($invoice->exchange_rate ?? CurrencyConversionResolver::resolveRate($currencyId));
        $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;
        $totalIdr = (float) MoneyHelper::safeParse($invoice->total ?? 0);
        $totalOriginal = round($totalIdr / $exchangeRate, 4);
        $customerId = $fromModel?->customer_id ?? $invoice->customer?->id ?? $invoice->customer_id;
        $accountReceivable = AccountReceivable::firstOrCreate(
            ['invoice_id' => $invoice->id],
            [
                'customer_id' => $customerId,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'total_original' => $totalOriginal,
                'paid_original' => 0,
                'remaining_original' => $totalOriginal,
                'total' => $totalIdr,
                'paid' => 0,
                'remaining' => $totalIdr,
                'status' => PaymentStatus::UNPAID->value,
                'cabang_id' => $invoice->cabang_id,
            ]
        );

        if ($accountReceivable->wasRecentlyCreated === false) {
            $accountReceivable->forceFill([
                'customer_id' => $customerId,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'total_original' => $totalOriginal,
                'paid_original' => round((float) $accountReceivable->paid / $exchangeRate, 4),
                'remaining_original' => round(max(0, $totalIdr - (float) $accountReceivable->paid) / $exchangeRate, 4),
                'total' => $totalIdr,
                'remaining' => $totalIdr - (float) $accountReceivable->paid,
                'status' => PaymentStatus::UNPAID->value,
                'cabang_id' => $invoice->cabang_id,
            ])->save();
        }

        // Create Ageing Schedule
        try {
            $daysOutstanding = ($invoice->invoice_date && $invoice->due_date)
                ? Carbon::parse($invoice->invoice_date)->diffInDays(Carbon::parse($invoice->due_date))
                : 0;
        } catch (\Exception $e) {
            $daysOutstanding = 0;
        }
        $accountReceivable->ageingSchedule()->create([
            'invoice_date' => $invoice->invoice_date,
            'due_date' => $invoice->due_date,
            'days_outstanding' => $daysOutstanding,
            'bucket' => 'Current'
        ]);
    }

    public function deleting(Invoice $invoice)
    {
        // Hapus account payable dan account receivable ketika invoice dihapus
        if ($invoice->from_model_type == 'App\\Models\\PurchaseOrder') {
            $accountPayable = AccountPayable::where('invoice_id', $invoice->id)->first();
            if ($accountPayable) {
                $accountPayable->delete(); // Ini akan trigger deleting di AccountPayable yang menghapus ageing schedule
            }
        } elseif (in_array($invoice->from_model_type, ['App\\Models\\SaleOrder', 'App\\Models\\SuratJalan', 'App\\Models\\DeliveryOrder'], true) || !empty($invoice->surat_jalan_ids)) {
            $accountReceivable = AccountReceivable::where('invoice_id', $invoice->id)->first();
            if ($accountReceivable) {
                $accountReceivable->delete(); // Asumsikan AccountReceivable juga punya logic serupa
            }
        }
    }

    public function deleted(Invoice $invoice)
    {
        // Hapus journal entries yang terkait dengan invoice yang dihapus
        \App\Models\JournalEntry::where('source_type', Invoice::class)
            ->where('source_id', $invoice->id)
            ->delete();

        Log::info('Invoice deleted, related journal entries cleaned up', [
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
        ]);
    }

    /**
     * @param  bool  $allowLegacy  invoice hasil migrasi V1 (nomor LEGACY-...) TIDAK pernah diposting otomatis (histori V1 tidak dijurnal
     *                             ulang; mengubah atau melunasinya di V2 tidak boleh membuat jurnal pendapatan lama). Isi true hanya bila sengaja.
     */
    public function postSalesInvoice(Invoice $invoice, bool $allowLegacy = false)
    {
        if (! $allowLegacy && str_starts_with((string) $invoice->invoice_number, 'LEGACY-')) {
            Log::info('postSalesInvoice: invoice migrasi V1 tidak diposting otomatis', ['invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number]);
            return;
        }

        // Prevent duplicate posting
        if (\App\Models\JournalEntry::where('source_type', Invoice::class)->where('source_id', $invoice->id)->exists()) {
            Log::info('postSalesInvoice: invoice already posted, skipping', ['invoice_id' => $invoice->id]);
            return;
        }

        Log::info('postSalesInvoice: starting ledger posting', [
            'invoice_id'     => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'total'          => $invoice->total,
            'subtotal'       => $invoice->subtotal,
            'tax'            => $invoice->tax,
        ]);

        DB::transaction(function () use ($invoice) {
            $this->executeSalesInvoicePosting($invoice);

            // Hanya bila penguncian titipan COD aktif: cadangan saldo titip melunasi piutang invoice ini (Dr Deposit Pelanggan / Cr Piutang)
            if (config('sales.controls.cod_deposit_lock')) app(\App\Services\SaleOrderCashierVerification::class)->settleInvoice($invoice->fresh());
        });

        Log::info('postSalesInvoice: ledger posting completed', [
            'invoice_id'     => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
        ]);
    }

    private function executeSalesInvoicePosting(Invoice $invoice): void
    {
        $date = $invoice->invoice_date ?? Carbon::now()->toDateString();

        // Get COAs from invoice or fallback to defaults
        $arCodes = $this->getConfiguredSalesCoaCodes('accounts_receivable');
        $revenueCodes = $this->getConfiguredSalesCoaCodes('sales_revenue');

        $arCoa = $invoice->arCoa?->exists ? $invoice->arCoa : $this->resolveCoaByCodes($arCodes);
        $revenueCoa = $invoice->revenueCoa?->exists ? $invoice->revenueCoa : $this->resolveCoaByCodes($revenueCodes, 'Revenue');
        $ppnKeluaranCoa = $invoice->ppnKeluaranCoa?->exists
            ? $invoice->ppnKeluaranCoa
            : $this->resolveCoaByCodes($this->getConfiguredSalesCoaCodes('sales_output_vat'), 'Liability');
        $discountCoa = $this->resolveCoaByCodes($this->getConfiguredSalesCoaCodes('sales_discount'), 'Expense');
        $biayaPengirimanCoa = $invoice->biayaPengirimanCoa?->exists
            ? $invoice->biayaPengirimanCoa
            : $this->resolveCoaByCodes($this->getConfiguredSalesCoaCodes('sales_shipping'), 'Expense');

        // Smart Leaf Resolution: pastikan akun piutang dan pendapatan bukan akun induk (parent header)
        if ($arCoa && $arCoa->isParent()) {
            // Piutang: turun ke sub-akun 1120.xx sendiri, jangan ke cabang Market Place (laporan 9 Des 2026).
            $leafAr = $arCoa->ownLeaf() ?? $arCoa->firstLeaf();
            if ($leafAr) {
                Log::info("postSalesInvoice: Akun Piutang '{$arCoa->code}' merupakan akun induk; dialihkan ke sub-akun transaksi '{$leafAr->code}'.", [
                    'invoice_id' => $invoice->id,
                ]);
                $arCoa = $leafAr;
            }
        }

        if ($revenueCoa && $revenueCoa->isParent()) {
            $leafRev = $revenueCoa->firstLeaf();
            if ($leafRev) {
                $revenueCoa = $leafRev;
            }
        }

        // Sinkronkan ar_coa_id pada invoice agar referensi ke akun piutang eksplisit
        if ($arCoa && (! $invoice->ar_coa_id || $invoice->ar_coa_id !== $arCoa->id)) {
            $invoice->forceFill(['ar_coa_id' => $arCoa->id])->saveQuietly();
        }

        if (!$arCoa || !$revenueCoa) {
            Log::error('postSalesInvoice: essential COA mapping missing — cannot post invoice', [
                'invoice_id'    => $invoice->id,
                'ar_coa_found'  => $arCoa  ? $arCoa->code  : null,
                'rev_coa_found' => $revenueCoa ? $revenueCoa->code : null,
                'expected_ar_codes' => $arCodes,
                'expected_revenue_codes' => $revenueCodes,
            ]);
            throw new \RuntimeException(
                "COA mapping tidak ditemukan untuk invoice {$invoice->invoice_number} — "
                . 'Piutang Dagang: ' . ($arCoa ? 'OK' : 'TIDAK ADA') . ' [' . implode(', ', $arCodes) . '], '
                . 'Penjualan: ' . ($revenueCoa ? 'OK' : 'TIDAK ADA') . ' [' . implode(', ', $revenueCodes) . ']'
            );
        }

        $invoice->loadMissing('invoiceItem.product');
        if ($invoice->from_model_type === 'App\\Models\\SaleOrder') {
            $invoice->loadMissing('fromModel.saleOrderItem.product', 'fromModel.saleOrderItem.currency');
        }

        $invoiceItems = $invoice->invoiceItem;
        if ($invoiceItems->isEmpty() && $invoice->from_model_type === 'App\\Models\\SaleOrder') {
            $invoiceItems = $invoice->fromModel?->saleOrderItem ?? collect();
        } elseif ($invoiceItems->isEmpty() && ($invoice->from_model_type === 'App\\Models\\SuratJalan' || ! empty($invoice->surat_jalan_ids))) {
            $invoiceItems = $invoice->suratJalans()->flatMap(function ($sj) {
                return $sj->deliveryOrder->flatMap(function ($do) {
                    return $do->salesOrders->flatMap(function ($so) {
                        return $so->saleOrderItem;
                    });
                });
            })->values();
        }

        // Calculate totals from invoice items for detailed breakdown
        $totalRevenue = 0;
        $totalTax = 0;
        $totalDiscount = 0;
        $otherFeeTotal = $invoice->getOtherFeeTotalAttribute();

        // DEBIT: Accounts Receivable (customer owes money) - total amount
        $grandTotal = round((float) $invoice->total, 2);
        if ($grandTotal <= 0) {
            Log::warning('postSalesInvoice: grand total <= 0, skipping sales invoice posting', [
                'invoice_id' => $invoice->id,
                'total' => $grandTotal,
            ]);
            return;
        }

        \App\Models\JournalEntry::create([
            'coa_id' => $arCoa->id,
            'date' => $date,
            'reference' => $invoice->invoice_number,
            'description' => 'Sales Invoice - Accounts Receivable',
            'debit' => $grandTotal,
            'credit' => 0,
            'journal_type' => 'sales',
            'source_type' => Invoice::class,
            'source_id' => $invoice->id,
            'cabang_id' => $invoice->cabang_id,
        ] + $this->salesJournalCurrencyPayload($invoice, (float) $grandTotal));

        // Create detailed CREDIT entries for each invoice item
        $createdRevenueEntries = [];
        foreach ($invoiceItems as $item) {
            $productName = $item->product->name ?? 'Unknown Product';

            // CREDIT: Revenue/Sales for this item
            // item->subtotal is already net of discount, so no separate discount entry is needed
            // (using net method: revenue is recorded after discount, keeping entries balanced)
            $lineTotal = (float) ($item->total ?? $item->subtotal ?? 0);
            $lineSubtotal = (float) ($item->subtotal ?? $lineTotal);

            if ($lineTotal > 0) {
                $itemCoaId = $item->product->sales_coa_id ?? $revenueCoa->id;
                $creditEntry = \App\Models\JournalEntry::create([
                    'coa_id' => $itemCoaId,
                    'date' => $date,
                    'reference' => $invoice->invoice_number,
                    'description' => "Sales Invoice - Revenue: {$productName}",
                    'debit' => 0,
                    'credit' => round($lineSubtotal, 2), // Revenue net of discount, stored in IDR
                    'journal_type' => 'sales',
                    'source_type' => Invoice::class,
                    'source_id' => $invoice->id,
                    'cabang_id' => $invoice->cabang_id,
                ] + $this->salesJournalCurrencyPayload($invoice, (float) round($lineSubtotal, 2)));
                $createdRevenueEntries[] = $creditEntry;
                $totalRevenue += round($lineSubtotal, 2);
            }
        }

        // CREDIT: Ongkir faktur baru (Ko Handy 29 Nov 2026) — bagian DPP, dicatat ke akun penjualan barang
        // (akun barang pertama; bila tidak ada, akun Penjualan default). PPN-nya ikut PPN Keluaran di bawah.
        $shippingDpp = round((float) ($invoice->shipping_dpp ?? 0), 2);
        if ($shippingDpp > 0) {
            $shippingCoaId = $invoiceItems->first()?->product?->sales_coa_id ?? $revenueCoa->id;
            $createdRevenueEntries[] = \App\Models\JournalEntry::create([
                'coa_id' => $shippingCoaId,
                'date' => $date,
                'reference' => $invoice->invoice_number,
                'description' => 'Sales Invoice - Revenue: Ongkos Kirim',
                'debit' => 0,
                'credit' => $shippingDpp,
                'journal_type' => 'sales',
                'source_type' => Invoice::class,
                'source_id' => $invoice->id,
                'cabang_id' => $invoice->cabang_id,
            ] + $this->salesJournalCurrencyPayload($invoice, $shippingDpp));
            $totalRevenue += $shippingDpp;
        }

        // CREDIT: PPn Keluaran at invoice level.
        $totalTaxAmount = (float) $invoiceItems->sum('tax_amount');
        if ($totalTaxAmount <= 0) {
            $ppnRateVal = (float) ($invoice->ppn_rate ?? 0);
            if ($ppnRateVal > 0 && $ppnRateVal <= 100) {
                $totalTaxAmount = max(0.0, (float) $invoice->subtotal * ($ppnRateVal / 100));
            } elseif ((float) $invoice->tax > 0) {
                $taxVal = (float) $invoice->tax;
                if ($taxVal > 100) {
                    $totalTaxAmount = $taxVal;
                } else {
                    $totalTaxAmount = max(0.0, (float) $invoice->subtotal * ($taxVal / 100));
                }
            } elseif ((float) $invoice->total > (float) $invoice->subtotal) {
                $diff = (float) $invoice->total - (float) $invoice->subtotal - (float) $otherFeeTotal
                    - (float) ($invoice->shipping_dpp ?? 0) - (float) ($invoice->shipping_tax ?? 0);
                if ($diff > 0) {
                    $totalTaxAmount = $diff;
                }
            }
        }
        $totalTaxAmount = round($totalTaxAmount + (float) ($invoice->shipping_tax ?? 0), 2);
        
        if ($totalTaxAmount > 0 && $ppnKeluaranCoa) {
            \App\Models\JournalEntry::create([
                'coa_id' => $ppnKeluaranCoa->id,
                'date' => $date,
                'reference' => $invoice->invoice_number,
                'description' => 'Sales Invoice - PPn Keluaran',
                'debit' => 0,
                'credit' => $totalTaxAmount,
                'journal_type' => 'sales',
                'source_type' => Invoice::class,
                'source_id' => $invoice->id,
                'cabang_id' => $invoice->cabang_id,
            ] + $this->salesJournalCurrencyPayload($invoice, (float) $totalTaxAmount));
        }

        // CREDIT: Biaya Pengiriman (shipping/other costs)
        $otherFeeTotal = round((float) $otherFeeTotal, 2);
        if ($otherFeeTotal > 0 && $biayaPengirimanCoa) {
            \App\Models\JournalEntry::create([
                'coa_id' => $biayaPengirimanCoa->id,
                'date' => $date,
                'reference' => $invoice->invoice_number,
                'description' => 'Sales Invoice - Biaya Pengiriman',
                'debit' => 0,
                'credit' => $otherFeeTotal,
                'journal_type' => 'sales',
                'source_type' => Invoice::class,
                'source_id' => $invoice->id,
                'cabang_id' => $invoice->cabang_id,
            ] + $this->salesJournalCurrencyPayload($invoice, (float) $otherFeeTotal));
        }

        // Strict double-entry balance check: Total Debit must equal Total Credit
        $totalCredit = round($totalRevenue + $totalTaxAmount + $otherFeeTotal, 2);
        $diff = round($grandTotal - $totalCredit, 2);

        if (abs($diff) > 0.05) {
            throw new \RuntimeException(
                "Jurnal Sales Invoice {$invoice->invoice_number} tidak seimbang: Total Debit AR (Rp "
                . number_format($grandTotal, 2, ',', '.') . ") != Total Kredit (Rp "
                . number_format($totalCredit, 2, ',', '.') . "). Posting dibatalkan."
            );
        }

        // Minor rounding adjustment (<= 0.05) to ensure exact zero difference
        if (abs($diff) > 0 && !empty($createdRevenueEntries)) {
            $lastEntry = end($createdRevenueEntries);
            $adjustedCredit = round((float) $lastEntry->credit + $diff, 2);
            $lastEntry->update([
                'credit' => $adjustedCredit,
            ] + $this->salesJournalCurrencyPayload($invoice, (float) $adjustedCredit));
        }

        Log::info('postSalesInvoice: journal entries created and balanced', [
            'invoice_id'     => $invoice->id,
            'total_revenue'  => $totalRevenue,
            'total_tax'      => $totalTaxAmount,
            'other_fees'     => $otherFeeTotal,
            'grand_total'    => $grandTotal,
        ]);

        $this->postCostOfSalesEntries($invoice, $date);
    }

    private function salesJournalCurrencyPayload(Invoice $invoice, float $amountIdr): array
    {
        $currencyId = is_numeric($invoice->currency_id ?? null)
            ? (int) $invoice->currency_id
            : CurrencyConversionResolver::resolveCurrencyIdByCode('IDR');
        $exchangeRate = (float) ($invoice->exchange_rate ?? CurrencyConversionResolver::resolveRate($currencyId));
        $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;

        return [
            'currency_id' => $currencyId,
            'exchange_rate' => $exchangeRate,
            'amount_original_currency' => round($amountIdr / $exchangeRate, 4),
        ];
    }

    /**
     * Kode akun berurutan untuk kunci Pengaturan Akuntansi (T3.4): [akun pengaturan bila flag hidup] → config/coa.php → kode bawaan.
     * Tanpa pengaturan hasilnya sama dengan daftar lama (config + kode bawaan yang dulu ditulis di sini).
     */
    private function getConfiguredSalesCoaCodes(string $key): array
    {
        return app(\App\Services\AccountingSettings::class)->codes($key);
    }

    private function resolveCoaByCodes(array $codes, ?string $type = null): ?\App\Models\ChartOfAccount
    {
        if (empty($codes)) {
            return null;
        }

        $query = \App\Models\ChartOfAccount::query()
            ->whereIn('code', $codes)
            ->where('is_active', true);

        if ($type !== null) {
            $query->where('type', $type);
        }

        $accounts = $query->get()->keyBy('code');

        foreach ($codes as $code) {
            if ($accounts->has($code)) {
                return $accounts->get($code);
            }
        }

        return null;
    }

    protected function postCostOfSalesEntries(Invoice $invoice, string $date): void
    {
        $invoice->loadMissing([
            'invoiceItem.product.cogsCoa',
            'invoiceItem.product.goodsDeliveryCoa',
        ]);
        if ($invoice->from_model_type === 'App\\Models\\SaleOrder') {
            $invoice->loadMissing([
                'fromModel.saleOrderItem.product.cogsCoa',
                'fromModel.saleOrderItem.product.goodsDeliveryCoa',
            ]);
        }

        $invoiceItems = $invoice->invoiceItem;
        if ($invoiceItems->isEmpty() && $invoice->from_model_type === 'App\\Models\\SaleOrder') {
            $deliveryOrderIds = array_filter((array) $invoice->delivery_orders);
            // If the invoice is backed by delivery orders, do NOT use SO items (which has full SO qty).
            // It will accumulate from delivery order items below.
            if (empty($deliveryOrderIds)) {
                $invoiceItems = $invoice->fromModel?->saleOrderItem ?? collect();
            }
        }

        // Allow fallback sources (delivery orders) when invoice items are absent

        $defaultGoodsDeliveryCoa = app(\App\Services\AccountingSettings::class)->first('goods_in_transit');
        $defaultCogsCoa = app(\App\Services\AccountingSettings::class)->first('cogs');

        $debitTotals = [];
        $creditTotals = [];
        $snapshots = [];   // baris invoice + angka HPP yang SAMA dengan yang dijurnal (Fase 6: satu perhitungan → dua keluaran)
        // HPP = nilai Barang Terkirim yang dijurnal saat DO berangkat (delivery_order_items.unit_cost), bukan HPP rata-rata saat invoice
        $deliveredCosts = $this->deliveredUnitCosts($invoice);

        foreach ($invoiceItems as $item) {
            $quantity = max(0, (float) ($item->quantity ?? 0));
            $costPrice = (float) ($deliveredCosts[(int) $item->product_id] ?? $item->product?->cost_price ?? 0);

            if ($quantity <= 0 || $costPrice <= 0) {
                if ($item instanceof \App\Models\InvoiceItem) {
                    $snapshots[] = [$item, $costPrice, 0.0];
                }
                continue;
            }

            $lineAmount = round($quantity * $costPrice, 2);
            if ($lineAmount <= 0) {
                if ($item instanceof \App\Models\InvoiceItem) {
                    $snapshots[] = [$item, $costPrice, 0.0];
                }
                continue;
            }

            $cogsCoa = $item->product?->resolveCogsCoaOrDefault() ?? $defaultCogsCoa;
            $goodsDeliveryCoa = $item->product?->resolveGoodsDeliveryCoaOrDefault() ?? $defaultGoodsDeliveryCoa;

            $this->pushCostTotals($debitTotals, $creditTotals, $lineAmount, $cogsCoa, $goodsDeliveryCoa);

            if ($item instanceof \App\Models\InvoiceItem) {
                $snapshots[] = [$item, $costPrice, $lineAmount];
            }
        }

        // Snapshot HPP per baris hanya bila jurnal HPP benar-benar berasal dari baris invoice ini
        // (bukan dari fallback item Delivery Order di bawah), supaya Σ snapshot = Σ jurnal HPP invoice.
        if (! empty($debitTotals) && ! empty($creditTotals)) {
            $this->storeCogsSnapshots($snapshots);
        }

        if (empty($debitTotals) || empty($creditTotals)) {
            $this->accumulateFromDeliveryOrders($invoice, $debitTotals, $creditTotals, $defaultCogsCoa, $defaultGoodsDeliveryCoa);
        }

        if (empty($debitTotals) || empty($creditTotals)) {
            throw new \RuntimeException(
                'Sales invoice tidak dapat diposting karena HPP / release barang terkirim tidak dapat dihitung. Pastikan item invoice atau delivery order memiliki cost_price dan mapping COA yang valid.'
            );
        }

        foreach ($debitTotals as $debitData) {
            \App\Models\JournalEntry::create([
                'coa_id' => $debitData['coa']->id,
                'date' => $date,
                'reference' => $invoice->invoice_number,
                'description' => 'Sales Invoice - Cost of Goods Sold for ' . $invoice->invoice_number,
                'debit' => round($debitData['amount'], 2),
                'credit' => 0,
                'journal_type' => 'sales',
                'source_type' => Invoice::class,
                'source_id' => $invoice->id,
                'cabang_id' => $invoice->cabang_id,
            ]);
        }

        foreach ($creditTotals as $creditData) {
            \App\Models\JournalEntry::create([
                'coa_id' => $creditData['coa']->id,
                'date' => $date,
                'reference' => $invoice->invoice_number,
                'description' => 'Sales Invoice - Release Barang Terkirim for ' . $invoice->invoice_number,
                'debit' => 0,
                'credit' => round($creditData['amount'], 2),
                'journal_type' => 'sales',
                'source_type' => Invoice::class,
                'source_id' => $invoice->id,
                'cabang_id' => $invoice->cabang_id,
            ]);
        }
    }

    /**
     * Simpan snapshot HPP (cost_price, cogs_amount) pada baris invoice tanpa memicu observer/log aktivitas.
     *
     * @param  array<int, array{0: \App\Models\InvoiceItem, 1: float, 2: float}>  $snapshots
     */
    protected function storeCogsSnapshots(array $snapshots): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('invoice_items', 'cogs_amount')) {
            return;
        }

        foreach ($snapshots as [$item, $costPrice, $amount]) {
            $item->forceFill([
                'cost_price' => $costPrice,
                'cogs_amount' => $amount,
                'cogs_source' => \App\Models\InvoiceItem::COGS_SOURCE_JOURNAL,
            ])->saveQuietly();
        }
    }

    protected function accumulateFromDeliveryOrders(Invoice $invoice, array &$debitTotals, array &$creditTotals, $defaultCogsCoa, $defaultGoodsDeliveryCoa): void
    {
        $deliveryOrderIds = array_filter((array) $invoice->delivery_orders);
        if (empty($deliveryOrderIds)) {
            return;
        }

        $deliveryOrders = \App\Models\DeliveryOrder::with([
            'deliveryOrderItem.product.cogsCoa',
            'deliveryOrderItem.product.goodsDeliveryCoa',
        ])->whereIn('id', $deliveryOrderIds)->get();

        foreach ($deliveryOrders as $deliveryOrder) {
            foreach ($deliveryOrder->deliveryOrderItem as $item) {
                $quantity = max(0, (float) ($item->quantity ?? 0));
                $costPrice = (float) ($item->unit_cost ?? $item->product?->cost_price ?? 0);

                if ($quantity <= 0 || $costPrice <= 0) {
                    continue;
                }

                $amount = round($quantity * $costPrice, 2);
                $cogsCoa = $item->product?->resolveCogsCoaOrDefault() ?? $defaultCogsCoa;
                $goodsDeliveryCoa = $item->product?->resolveGoodsDeliveryCoaOrDefault() ?? $defaultGoodsDeliveryCoa;

                $this->pushCostTotals($debitTotals, $creditTotals, $amount, $cogsCoa, $goodsDeliveryCoa);
            }
        }
    }

    /**
     * Biaya per unit Barang Terkirim per produk dari DO invoice ini (rata-rata tertimbang bila satu produk ada di beberapa baris DO).
     * Hanya baris DO yang sudah menyimpan unit_cost; DO lama tanpa unit_cost jatuh ke cost_price produk.
     *
     * @return array<int, float> product_id => biaya per unit
     */
    protected function deliveredUnitCosts(Invoice $invoice): array
    {
        $deliveryOrderIds = array_filter((array) $invoice->delivery_orders);
        if (empty($deliveryOrderIds)) {
            return [];
        }

        return \App\Models\DeliveryOrderItem::query()
            ->whereIn('delivery_order_id', $deliveryOrderIds)
            ->whereNotNull('unit_cost')->where('quantity', '>', 0)
            ->get(['product_id', 'quantity', 'unit_cost'])
            ->groupBy('product_id')
            ->map(fn ($rows) => (float) $rows->sum(fn ($row) => (float) $row->quantity * (float) $row->unit_cost) / max(0.0001, (float) $rows->sum('quantity')))
            ->all();
    }

    protected function pushCostTotals(array &$debitTotals, array &$creditTotals, float $amount, $cogsCoa, $goodsDeliveryCoa): void
    {
        if (! $cogsCoa || ! $goodsDeliveryCoa || $amount <= 0) {
            return;
        }

        $debitTotals[$cogsCoa->id]['coa'] = $cogsCoa;
        $debitTotals[$cogsCoa->id]['amount'] = ($debitTotals[$cogsCoa->id]['amount'] ?? 0) + $amount;

        $creditTotals[$goodsDeliveryCoa->id]['coa'] = $goodsDeliveryCoa;
        $creditTotals[$goodsDeliveryCoa->id]['amount'] = ($creditTotals[$goodsDeliveryCoa->id]['amount'] ?? 0) + $amount;
    }
}
