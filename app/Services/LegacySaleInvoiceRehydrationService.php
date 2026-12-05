<?php

namespace App\Services;

use App\Models\AccountReceivable;
use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\LegacyTransactionArchive;
use App\Models\SaleOrder;
use App\Support\CurrencyConversionResolver;
use App\Models\User;
use App\Support\CustomerReceiptAccounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class LegacySaleInvoiceRehydrationService
{
    // Preloaded maps for fast in-memory lookup
    private array $saleOrderMap = [];   // (sourceName:legacyId) => {id, customer_id, total_amount, status, cabang_id, created_at}
    private array $customerMap  = [];   // customer_id => {id, name, phone}
    private array $productSku = [];       // product_id => sku
    private array $productSalesCoa = [];  // product_id => sales_coa_id
    private array $coaCache = [];
    private ?int $idrCurrencyId = null;
    private array $creditNoteErrors = [];  // return_number => pesan (draf Nota Kredit gagal)

    public function __construct(private SalesInvoiceLineBuilder $lineBuilder)
    {
    }

    public function rehydrate(array $options = []): array
    {
        $sourceNames  = $this->normalizeSources($options['source'] ?? []);
        $execute      = (bool) ($options['execute'] ?? false);
        $limit        = max(0, (int) ($options['limit'] ?? 0));
        $chunkSize    = max(50, (int) ($options['chunk_size'] ?? 500));
        $dateFrom     = $this->normalizeDate($options['from'] ?? null, false);
        $dateTo       = $this->normalizeDate($options['to'] ?? null, true);
        $createdBy    = $this->resolveCreatedBy($options['created_by'] ?? null);
        $onProgress   = $options['on_progress'] ?? null;
        $this->idrCurrencyId = CurrencyConversionResolver::resolveCurrencyIdByCode('IDR');

        $summary = [
            'mode'      => $execute ? 'execute' : 'dry-run',
            'sources'   => $sourceNames,
            'date_from' => $dateFrom?->toDateString(),
            'date_to'   => $dateTo?->toDateString(),
            'limit'     => $limit,
            'created_by' => $createdBy,
            'rows'      => [],
            'notes'     => [
                'Rehidrasi invoice penjualan membuat invoice + invoice_items + account_receivable + customer_receipt dari arsip legacy, tanpa jurnal GL (histori V1 tidak diposting ulang).',
                'Idempotensi: skip jika invoice_number LEGACY-INV-SO-{source}-{legacy_id} sudah ada.',
                'Angka header invoice = angka V1: total = total_sales, PPN = total_tax_sales, biaya lain (sales_cost) di other_fee, DPP = total - PPN - biaya.',
                'Penjualan V1 tanpa nomor/tanggal faktur dan tanpa pembayaran (belum melewati kasir V1) tidak dibuatkan invoice; SO-nya menunggu approve kasir di V2.',
            ],
        ];

        // Pre-load sale_orders map once (all sources)
        $this->preloadSaleOrderMap();
        $this->preloadCustomerMap();

        foreach ($sourceNames as $sourceName) {
            $cabangId = (int) (($options[$sourceName . '_cabang_id'] ?? null) ?: (app(LegacyV1TargetResolver::class)->target($sourceName)['cabang_id'] ?? 0));
            if ($cabangId <= 0) {
                throw new InvalidArgumentException("Cabang V2 untuk toko V1 {$sourceName} belum ada. Jalankan php artisan legacy:migrasi-v1 --execute (membuat cabang dari data V1) atau isi opsi --{$this->optionName($sourceName)}-cabang-id.");
            }

            $totalDocuments = $this->documentsQuery($sourceName, $dateFrom, $dateTo, 0)->count();
            if ($limit > 0) {
                $totalDocuments = min($totalDocuments, $limit);
            }

            $counts = array_fill_keys(['processed', 'invoices', 'ar', 'receipts', 'no_so', 'duplicate', 'not_invoiced', 'returns',
                'credit_notes', 'status_mismatch', 'line_rule_differs', 'receipts_without_coa'], 0);
            $unmappedMethods = [];
            $this->creditNoteErrors = [];

            $this->documentsQuery($sourceName, $dateFrom, $dateTo, 0)
                ->chunkById($chunkSize, function ($documents) use (
                    $sourceName, $cabangId, $execute, $createdBy, $limit, $onProgress, &$counts, &$unmappedMethods
                ) {
                    $stopRequested = false;

                    $docIds = $documents->pluck('legacy_id')->all();
                    $children = LegacyTransactionArchive::query()
                        ->where('source_name', $sourceName)
                        ->whereIn('table_name', ['sales_payment', 'sales_cost', 'sales_detail'])
                        ->whereIn('parent_legacy_id', $docIds)
                        ->orderBy('legacy_id')
                        ->get()
                        ->groupBy(fn ($row) => $row->table_name . ':' . $row->parent_legacy_id);

                    foreach ($documents as $document) {
                        if ($limit > 0 && $counts['processed'] >= $limit) {
                            $stopRequested = true;
                            break;
                        }

                        $counts['processed']++;
                        $result = $this->rehydrateDocument($document, $sourceName, $cabangId, $execute, $createdBy, $children, $unmappedMethods);
                        foreach ($result as $key => $value) {
                            $counts[$key] += $value;
                        }

                        if ($onProgress) {
                            ($onProgress)($counts['processed']);
                        }
                    }

                    return ! $stopRequested;
                });

            $summary['rows'][] = [
                'source'              => $sourceName,
                'cabang_id'           => $cabangId,
                'documents'           => $totalDocuments,
                'processed'           => $counts['processed'],
                'invoices_created'    => $counts['invoices'],
                'ar_created'          => $counts['ar'],
                'receipts_created'    => $counts['receipts'],
                'returns_created'     => $counts['returns'],
                'credit_note_drafts'  => $counts['credit_notes'],
                'skipped_no_so'       => $counts['no_so'],
                'skipped_duplicate'   => $counts['duplicate'],
                'skipped_not_invoiced' => $counts['not_invoiced'],
            ];

            if ($counts['not_invoiced'] > 0) {
                $summary['notes'][] = "{$sourceName}: {$counts['not_invoiced']} penjualan V1 belum difakturkan di V1 (tanpa nomor/tanggal faktur dan pembayaran); tidak dibuat invoice.";
            }
            if ($counts['status_mismatch'] > 0) {
                $summary['notes'][] = "{$sourceName}: {$counts['status_mismatch']} invoice dengan payment_status V1 tidak sesuai jumlah pembayaran V1; status V2 mengikuti jumlah pembayaran. Periksa di V1.";
            }
            if ($counts['line_rule_differs'] > 0) {
                $summary['notes'][] = "{$sourceName}: {$counts['line_rule_differs']} invoice dengan DPP/PPN hitungan baris V2 berbeda dari V1; header invoice memakai angka V1.";
            }
            if ($counts['receipts_without_coa'] > 0) {
                $summary['notes'][] = "{$sourceName}: {$counts['receipts_without_coa']} penerimaan tanpa akun kas/bank (akun untuk metodenya tidak ditemukan). Tandai akun kas/bank di Bagan Akun (COA), lalu isi akun pada penerimaan tersebut.";
            }
            foreach ($this->creditNoteErrors as $returnNumber => $message) {
                $summary['notes'][] = "{$sourceName}: draf Nota Kredit untuk {$returnNumber} tidak dibuat: {$message} Buat manual dari halaman retur.";
            }
            if ($counts['credit_notes'] > 0 && ! CreditNoteService::enabled()) {
                $summary['notes'][] = "{$sourceName}: {$counts['credit_notes']} draf Nota Kredit dibuat, tetapi Nota Kredit belum aktif. Set SALES_CONTROLS_CREDIT_NOTES=true agar bisa diterbitkan.";
            }
            foreach ($unmappedMethods as $value => $count) {
                $summary['notes'][] = "{$sourceName}: {$count} pembayaran V1 berjenis \"{$value}\" tidak dikenal; dicatat sebagai " . ($value === '' ? 'Cash' : 'Cash/Transfer (Transfer bila ada nama bank)') . '. Periksa.';
            }
        }

        return $summary;
    }

    /** @return array<string, int> penambahan hitungan ringkasan */
    private function rehydrateDocument(LegacyTransactionArchive $document, string $sourceName, int $cabangId, bool $execute, int $createdBy, Collection $children, array &$unmappedMethods): array
    {
        $counts = [];
        $saleOrder = $this->saleOrderMap[$sourceName . ':' . $document->legacy_id] ?? null;
        if (! $saleOrder) {
            return ['no_so' => 1];
        }

        $invoiceNumber = 'LEGACY-INV-SO-' . $sourceName . '-' . (int) $document->legacy_id;
        if (DB::table('invoices')->where('invoice_number', $invoiceNumber)->exists()) {
            // Jalankan ulang: retur yang sudah ada tetapi belum punya draf Nota Kredit (migrasi sebelum fitur ini) dilengkapi
            return ['duplicate' => 1, 'credit_notes' => $execute ? $this->draftCreditNote($this->returnNumber($sourceName, $document), $createdBy) : 0];
        }

        $payload = is_array($document->payload) ? $document->payload : [];
        $legacyId = (string) $document->legacy_id;
        $paymentRows = $children->get('sales_payment:' . $legacyId, collect())
            ->filter(fn ($row) => round((float) ($row->payload['payment_value'] ?? 0), 2) > 0)->values();
        $costRows = $children->get('sales_cost:' . $legacyId, collect());
        $detailRows = $children->get('sales_detail:' . $legacyId, collect());

        $invoiceDate = $this->parseDate($payload['invoice_date'] ?? null);
        if (! $invoiceDate && ! $this->filledString($payload['invoice_no'] ?? null) && $paymentRows->isEmpty()) {
            return ['not_invoiced' => 1];   // belum difakturkan di V1
        }
        $invoiceDate = ($invoiceDate ?? ($document->document_date ? Carbon::parse($document->document_date) : now()))->startOfDay();
        $dueDate = $this->parseDate($payload['payment_due_date'] ?? null)
            ?? $invoiceDate->copy()->addDays((int) ($saleOrder->tempo_pembayaran ?? 0));

        // Angka V1 adalah kebenaran
        $total = round((float) ($document->amount ?? 0), 2);
        $tax = round((float) ($payload['total_tax_sales'] ?? 0), 2);
        $otherFee = $costRows->map(fn ($row) => [
            'name' => $this->filledString($row->payload['cost_name'] ?? null) ?: 'Biaya Lain / Ongkos Kirim',
            'amount' => round((float) ($row->payload['cost_value'] ?? 0), 2),
        ])->filter(fn ($fee) => $fee['amount'] > 0)->values()->all();
        $dpp = round($total - $tax - array_sum(array_column($otherFee, 'amount')), 2);

        $soItems = DB::table('sale_order_items')->where('sale_order_id', $saleOrder->id)->whereNull('deleted_at')->orderBy('id')->get();
        $taxType = SalesInvoiceTaxResolver::normalizeType((string) ($soItems->first()->tipe_pajak ?? 'none'));
        $rate = $taxType === 'None' ? 0.0 : (float) ($soItems->first()->tax ?? 0);
        $costByProduct = [];
        foreach ($detailRows as $row) {
            if ((float) ($row->quantity ?? 0) > 0) {
                // net_cost = HPP V1 tanpa PPN (cost termasuk PPN); persediaan V2 dinilai tanpa PPN
                $costByProduct[(string) $row->product_code][] = isset($row->payload['net_cost']) ? (float) $row->payload['net_cost'] : null;
            }
        }

        $lines = [];
        foreach ($soItems as $item) {
            $productCode = $this->productSku[(int) $item->product_id] ?? null;
            $line = $this->lineBuilder->attributes(
                (int) $item->product_id,
                (float) $item->quantity,
                (float) $item->unit_price,
                (float) $item->discount,
                (float) $item->tax,
                $item->tipe_pajak,
                $this->productSalesCoa[(int) $item->product_id] ?? null,
            );
            // HPP V1 per unit (sales_detail.net_cost) dicocokkan per kode produk sesuai urutan baris
            $unitCost = $this->takeCost($costByProduct, $productCode);
            if ($unitCost !== null) {
                $line['cost_price'] = $unitCost;
                $line['cogs_amount'] = round($unitCost * (float) $item->quantity, 2);
                $line['cogs_source'] = InvoiceItem::COGS_SOURCE_STOCK;
            }
            $lines[] = $line;
        }
        $lineDpp = round(array_sum(array_column($lines, 'subtotal')), 2);
        $lineTax = round(array_sum(array_column($lines, 'tax_amount')), 2);
        $counts['line_rule_differs'] = (abs($lineDpp - $dpp) > 1 || abs($lineTax - $tax) > 1) ? 1 : 0;

        $totalPaid = round((float) $paymentRows->sum(fn ($row) => (float) ($row->payload['payment_value'] ?? 0)), 2);
        $remaining = round(max(0, $total - $totalPaid), 2);
        $status = match (true) {
            $remaining <= 0.005 => Invoice::STATUS_PAID,
            $totalPaid > 0 => Invoice::STATUS_PARTIALLY_PAID,
            default => Invoice::STATUS_SENT,
        };
        $v1PaymentStatus = trim((string) ($document->payment_status ?? ''));
        $expected = match ($v1PaymentStatus) {
            'Lunas' => Invoice::STATUS_PAID,
            'Belum Lunas' => Invoice::STATUS_PARTIALLY_PAID,
            'Belum Dibayar' => Invoice::STATUS_SENT,
            default => null,
        };
        $counts['status_mismatch'] = $expected !== $status ? 1 : 0;

        if (! $execute) {
            $returns = $detailRows->contains(fn ($row) => (float) ($row->payload['qty_retur'] ?? 0) > 0) ? 1 : 0;

            return $counts + ['invoices' => 1, 'ar' => 1, 'receipts' => $paymentRows->count(), 'returns' => $returns, 'credit_notes' => $returns];
        }

        DB::transaction(function () use (
            $document, $sourceName, $cabangId, $createdBy, $saleOrder, $invoiceNumber, $invoiceDate, $dueDate, $total, $tax, $dpp,
            $otherFee, $taxType, $rate, $lines, $status, $totalPaid, $remaining, $paymentRows, $detailRows, $payload, &$counts, &$unmappedMethods
        ) {
            $now = now();
            $customer = $this->customerMap[(int) $saleOrder->customer_id] ?? null;

            $invoiceId = (int) DB::table('invoices')->insertGetId([
                'invoice_number'  => $invoiceNumber,
                'tax_invoice_number' => $this->filledString($payload['efaktur_no'] ?? null),
                'from_model_type' => SaleOrder::class,
                'from_model_id'   => (int) $saleOrder->id,
                'sale_order_id'   => (int) $saleOrder->id,
                'currency_id'     => $this->idrCurrencyId,
                'exchange_rate'   => 1,
                'invoice_date'    => $invoiceDate->toDateString(),
                'due_date'        => $dueDate->toDateString(),
                'subtotal'        => $dpp,
                'dpp'             => $dpp,
                'dpp_nilai_lain'  => $rate > 0 ? round($dpp * 11 / 12, SalesInvoiceLineBuilder::invoiceDecimals()) : 0,
                'tax'             => $tax,
                'other_fee'       => json_encode($otherFee),
                'shipping_dpp'    => 0,
                'shipping_tax'    => 0,
                'total'           => $total,
                'ppn_rate'        => $rate,
                'tipe_pajak'      => $taxType,
                'status'          => $status,
                'customer_name'   => $this->filledString($payload['customer_invname'] ?? null) ?: ($customer->name ?? '-'),
                'customer_phone'  => $this->filledString($payload['customer_invphone'] ?? null) ?: ($customer->phone ?? null),
                'cabang_id'       => $cabangId,
                'created_at'      => $invoiceDate,
                'updated_at'      => $now,
            ]);

            $invoiceItemIds = [];
            foreach ($lines as $line) {
                $invoiceItemIds[] = [(int) $line['product_id'], (int) DB::table('invoice_items')->insertGetId(array_merge($line, [
                    'invoice_id' => $invoiceId,
                    'created_at' => $invoiceDate,
                    'updated_at' => $now,
                ]))];
            }

            $arId = (int) DB::table('account_receivables')->insertGetId([
                'invoice_id'  => $invoiceId,
                'customer_id' => (int) $saleOrder->customer_id,
                'currency_id' => $this->idrCurrencyId,
                'exchange_rate' => 1,
                'total'       => $total,
                'paid'        => $totalPaid,
                'remaining'   => $remaining,
                'total_original' => $total,
                'paid_original' => $totalPaid,
                'remaining_original' => $remaining,
                'status'      => $remaining <= 0.005 ? 'Lunas' : 'Belum Lunas',
                'cabang_id'   => $cabangId,
                'created_by'  => $createdBy,
                'created_at'  => $invoiceDate,
                'updated_at'  => $now,
            ]);
            $counts['ar'] = 1;

            if ($remaining > 0.005) {
                // Sama seperti InvoiceObserver::createSalesInvoiceAr: piutang terbuka punya jadwal umur
                DB::table('ageing_schedules')->insert([
                    'from_model_type' => AccountReceivable::class,
                    'from_model_id' => $arId,
                    'invoice_date' => $invoiceDate->toDateString(),
                    'due_date' => $dueDate->toDateString(),
                    'days_outstanding' => (int) $invoiceDate->diffInDays($dueDate),
                    'bucket' => 'Current',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $runningPaid = 0.0;
            foreach ($paymentRows as $paymentRow) {
                $p = is_array($paymentRow->payload) ? $paymentRow->payload : [];
                $pDate = $this->parseDate($p['payment_date'] ?? null) ?? $invoiceDate;
                $pValue = round((float) ($p['payment_value'] ?? 0), 2);
                $bank = $this->filledString($p['payment_bank'] ?? null);
                $method = $this->mapPaymentMethod($p['payment_type'] ?? null, $bank, $unmappedMethods);
                $coa = $this->receiptCoa($method, $bank);
                $runningPaid = round($runningPaid + $pValue, 2);
                $counts['receipts_without_coa'] = ($counts['receipts_without_coa'] ?? 0) + ($coa ? 0 : 1);

                $receiptId = (int) DB::table('customer_receipts')->insertGetId([
                    'invoice_id'        => $invoiceId,
                    'customer_id'       => (int) $saleOrder->customer_id,
                    'selected_invoices' => json_encode([$invoiceId]),
                    'invoice_receipts'  => json_encode([(string) $invoiceId => $pValue]),
                    'currency_id'       => $this->idrCurrencyId,
                    'exchange_rate'     => 1,
                    'payment_date'      => $pDate->toDateString(),
                    'total_payment'     => $pValue,
                    'total_payment_idr' => $pValue,
                    'coa_id'            => $coa?->id,
                    'payment_method'    => $method,
                    'payment_reference' => $this->filledString($p['payment_detail'] ?? null),
                    'bank_name'         => $bank ?: ($method === 'Cash' ? null : $coa?->name),
                    'notes'             => 'Pembayaran V1 ' . $sourceName . ' id ' . $paymentRow->legacy_id . ' (' . ($p['payment_type'] ?? '-') . ').',
                    'status'            => $runningPaid + 0.005 >= $total ? 'Paid' : 'Partial',
                    'diskon'            => 0,
                    'payment_adjustment' => 0,
                    'cabang_id'         => $cabangId,
                    'created_by'        => $createdBy,
                    'created_at'        => $pDate,
                    'updated_at'        => $now,
                ]);

                DB::table('customer_receipt_items')->insert([
                    'customer_receipt_id' => $receiptId,
                    'invoice_id'          => $invoiceId,
                    'currency_id'         => $this->idrCurrencyId,
                    'exchange_rate'       => 1,
                    'method'              => $method,
                    'amount'              => $pValue,
                    'amount_idr'          => $pValue,
                    'coa_id'              => $coa?->id,
                    'payment_date'        => $pDate->toDateString(),
                    'selected_invoices'   => json_encode([$invoiceId]),
                    'created_at'          => $pDate,
                    'updated_at'          => $now,
                ]);

                $counts['receipts'] = ($counts['receipts'] ?? 0) + 1;
            }

            $counts['returns'] = $this->createCustomerReturn($document, $sourceName, $cabangId, $createdBy, $saleOrder, $invoiceId, $invoiceItemIds, $detailRows, $payload);
            $counts['credit_notes'] = $counts['returns'] ? $this->draftCreditNote($this->returnNumber($sourceName, $document), $createdBy) : 0;
            $counts['invoices'] = 1;
        });

        return $counts;
    }

    /**
     * Retur V1 (sales_detail.qty_retur > 0) → customer_returns berstatus Selesai, keputusan "Refund / Nota Kredit".
     * Stok barang retur sudah termasuk saldo stok V1 yang diimpor, jadi stock_restored_at diisi (tidak ditambah lagi).
     * V1 tidak mencatat pengembalian uang; draf Nota Kredit dibuat terpisah (draftCreditNote), penyelesaiannya dipilih saat terbit.
     */
    private function createCustomerReturn(LegacyTransactionArchive $document, string $sourceName, int $cabangId, int $createdBy, object $saleOrder, int $invoiceId, array $invoiceItemIds, Collection $detailRows, array $payload): int
    {
        $returned = $detailRows->filter(fn ($row) => (float) ($row->payload['qty_retur'] ?? 0) > 0);
        if ($returned->isEmpty()) {
            return 0;
        }

        $returnDate = Carbon::parse($returned->map(fn ($row) => $row->payload['last_retur_date'] ?? null)->filter()->max()
            ?? $payload['updated_date'] ?? $document->document_date);
        $retDescription = $this->filledString($payload['retur_description'] ?? null);
        $returnId = (int) DB::table('customer_returns')->insertGetId([
            'return_number' => $this->returnNumber($sourceName, $document),
            'invoice_id' => $invoiceId,
            'customer_id' => (int) $saleOrder->customer_id,
            'cabang_id' => $cabangId,
            'warehouse_id' => DB::table('sale_order_items')->where('sale_order_id', $saleOrder->id)->value('warehouse_id'),
            'return_date' => $returnDate->toDateString(),
            'reason' => $retDescription ?: 'Retur penjualan V1 (' . ($document->status ?: '-') . ').',
            'status' => 'completed',
            'received_by' => $createdBy,
            'received_at' => $returnDate,
            'approved_by' => $createdBy,
            'approved_at' => $returnDate,
            'stock_restored_at' => $returnDate,
            'completed_at' => $returnDate,
            'notes' => 'Migrasi V1: stok barang retur sudah termasuk saldo stok V1. Pengembalian uang V1: '
                . ($this->filledString($payload['payment_retur_status'] ?? null) ?: 'tidak tercatat')
                . '. Draf Nota Kredit dibuat; saat terbit pilih Kembalikan uang atau Jadikan saldo customer.',
            'created_at' => $returnDate,
            'updated_at' => now(),
        ]);

        $used = [];
        foreach ($returned as $row) {
            $productId = null;
            $invoiceItemId = null;
            foreach ($invoiceItemIds as $index => [$pid, $iid]) {
                if (! isset($used[$index]) && $this->skuMatches($this->productSku[$pid] ?? null, $row->product_code)) {
                    [$productId, $invoiceItemId] = [$pid, $iid];
                    $used[$index] = true;
                    break;
                }
            }
            if (! $productId) {
                continue;   // produk tidak ditemukan saat rehidrasi SO (sudah dilaporkan di langkah SO)
            }
            DB::table('customer_return_items')->insert([
                'customer_return_id' => $returnId,
                'product_id' => $productId,
                'invoice_item_id' => $invoiceItemId,
                'quantity' => (float) $row->payload['qty_retur'],
                'decision' => 'credit',
                'qc_result' => 'pass',   // retur V1 sudah selesai; stok V1 sudah memuat barang retur
                'qc_notes' => 'Retur V1 ' . ($row->payload['last_retur_date'] ?? ''),
                'created_at' => $returnDate,
                'updated_at' => now(),
            ]);
        }

        return 1;
    }

    /**
     * Draf Nota Kredit dari retur LEGACY-CR lewat CreditNoteService::draftFromReturn (hanya draf: tanpa jurnal, piutang, deposit
     * atau stok; semuanya terjadi saat pengguna menerbitkan). Tanggal = tanggal migrasi: penyelesaian uangnya terjadi di V2.
     * Idempoten: retur yang sudah pernah punya Nota Kredit (termasuk draf yang dihapus pengguna) dilewati.
     *
     * @return int 1 bila draf dibuat
     */
    private function draftCreditNote(string $returnNumber, int $createdBy): int
    {
        $return = CustomerReturn::withoutGlobalScopes()->where('return_number', $returnNumber)->first();
        if (! $return || CreditNote::withoutGlobalScopes()->withTrashed()->where('customer_return_id', $return->id)->exists()) {
            return 0;
        }

        // Flag menu Nota Kredit tidak menghalangi pembuatan draf migrasi; penerbitan tetap mengikuti flag.
        $enabled = config('sales.controls.credit_notes');
        config(['sales.controls.credit_notes' => true]);
        try {
            app(CreditNoteService::class)->draftFromReturn($return, User::query()->find($createdBy), now()->toDateString());

            return 1;
        } catch (ValidationException $e) {
            $this->creditNoteErrors[$returnNumber] = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return 0;
        } finally {
            config(['sales.controls.credit_notes' => $enabled]);
        }
    }

    private function returnNumber(string $sourceName, LegacyTransactionArchive $document): string
    {
        return 'LEGACY-CR-' . $sourceName . '-' . (int) $document->legacy_id;
    }

    // ─── Private Helpers ────────────────────────────────────────────────────────

    private function preloadSaleOrderMap(): void
    {
        $this->saleOrderMap = [];
        $rows = DB::table('sale_orders')
            ->whereNotNull('legacy_source_name')
            ->whereNotNull('legacy_legacy_id')
            ->whereNull('deleted_at')
            ->get(['id', 'customer_id', 'total_amount', 'tempo_pembayaran', 'status', 'cabang_id', 'created_at', 'legacy_source_name', 'legacy_legacy_id']);

        foreach ($rows as $row) {
            $key = $row->legacy_source_name . ':' . $row->legacy_legacy_id;
            $this->saleOrderMap[$key] = $row;
        }
    }

    private function preloadCustomerMap(): void
    {
        $this->customerMap = [];
        $rows = DB::table('customers')
            ->whereNull('deleted_at')
            ->get(['id', 'name', 'phone']);

        foreach ($rows as $row) {
            $this->customerMap[(int) $row->id] = $row;
        }

        $this->productSku = [];
        $this->productSalesCoa = [];
        $productIds = DB::table('sale_order_items')
            ->join('sale_orders', 'sale_orders.id', '=', 'sale_order_items.sale_order_id')
            ->whereNotNull('sale_orders.legacy_source_name')
            ->distinct()->pluck('sale_order_items.product_id');
        foreach ($productIds->chunk(1000) as $chunk) {
            foreach (DB::table('products')->whereIn('id', $chunk)->get(['id', 'sku', 'sales_coa_id']) as $product) {
                $this->productSku[(int) $product->id] = (string) $product->sku;
                $this->productSalesCoa[(int) $product->id] = $product->sales_coa_id ? (int) $product->sales_coa_id : null;
            }
        }
    }

    /** SKU V2 = kode produk V1, atau "CAB-" + kode V1 (kode ganda sumber cabang). */
    private function skuMatches(?string $sku, ?string $legacyCode): bool
    {
        $sku = strtolower(trim((string) $sku));
        $code = strtolower(trim((string) $legacyCode));

        return $code !== '' && ($sku === $code || $sku === 'cab-' . $code);
    }

    /** HPP per unit V1 (sales_detail.cost) untuk baris berikutnya dengan produk yang sama. */
    private function takeCost(array &$costByProduct, ?string $sku): ?float
    {
        foreach ($costByProduct as $code => $costs) {
            if ($costs !== [] && $this->skuMatches($sku, (string) $code)) {
                return array_shift($costByProduct[$code]);
            }
        }

        return null;
    }

    /**
     * Akun kas/bank penerima seperti form Penerimaan Customer (CustomerReceiptAccounts): bila ada beberapa kandidat,
     * pilih yang namanya memuat nama bank V1; tunai memilih akun "Kas Penjualan" (sama dengan kasir POS); selain itu kode terkecil.
     */
    private function receiptCoa(string $method, ?string $bank): ?object
    {
        $key = $method . '|' . strtolower((string) $bank);
        if (! array_key_exists($key, $this->coaCache)) {
            $candidates = CustomerReceiptAccounts::query($method)->orderBy('chart_of_accounts.code')
                ->get(['chart_of_accounts.id', 'chart_of_accounts.code', 'chart_of_accounts.name']);
            $preferred = $bank ? $candidates->first(fn ($coa) => stripos((string) $coa->name, $bank) !== false) : null;
            $preferred ??= $method === 'Cash' ? $candidates->first(fn ($coa) => stripos((string) $coa->name, 'penjualan') !== false) : null;
            $this->coaCache[$key] = $preferred ?? $candidates->first();
        }

        return $this->coaCache[$key];
    }

    private function optionName(string $sourceName): string
    {
        return str_replace('_', '-', $sourceName);
    }

    private function filledString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private function documentsQuery(string $sourceName, ?Carbon $dateFrom, ?Carbon $dateTo, int $limit)
    {
        $query = LegacyTransactionArchive::query()
            ->where('source_name', $sourceName)
            ->where('table_name', 'sales')
            ->where('row_kind', 'document')
            ->orderBy('id');

        if ($dateFrom) {
            $query->whereDate('document_date', '>=', $dateFrom->toDateString());
        }

        if ($dateTo) {
            $query->whereDate('document_date', '<=', $dateTo->toDateString());
        }

        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query;
    }

    /** Metode V2 (Cash/Transfer/Giro/Cheque) dari payment_type V1; nilai tak dikenal: Transfer bila ada nama bank, selain itu Cash (dilaporkan). */
    private function mapPaymentMethod(?string $legacyType, ?string $bank, array &$unmapped): string
    {
        $type = strtolower(trim((string) $legacyType));

        $method = match ($type) {
            'cash', 'cash cabang', 'tunai' => 'Cash',
            'transfer', 'debit', 'kartu debit', 'kredit', 'kartu kredit', 'credit card', 'edc', 'qris' => 'Transfer',
            'giro', 'bilyet giro' => 'Giro',
            'cek', 'cheque' => 'Cheque',
            default => null,
        };
        if ($method === null) {
            $unmapped[$type] = ($unmapped[$type] ?? 0) + 1;
            $method = $bank ? 'Transfer' : 'Cash';
        }

        return $method;
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $value);
        } catch (\Exception) {
            return null;
        }
    }

    private function normalizeDate(mixed $value, bool $endOfDay): ?Carbon
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $date = Carbon::parse((string) $value);
        return $endOfDay ? $date->endOfDay() : $date->startOfDay();
    }

    private function normalizeSources(array $sourceNames): array
    {
        $sourceNames = array_values(array_filter(array_map('trim', $sourceNames)));

        if ($sourceNames === []) {
            return ['inventory', 'inventory_cab'];
        }

        foreach ($sourceNames as $sourceName) {
            if (! in_array($sourceName, ['inventory', 'inventory_cab'], true)) {
                throw new InvalidArgumentException('Source harus inventory atau inventory_cab.');
            }
        }

        return array_values(array_unique($sourceNames));
    }

    private function resolveCreatedBy(mixed $createdBy): int
    {
        if ($createdBy !== null && $createdBy !== '') {
            return (int) $createdBy;
        }

        return (int) DB::table('users')->orderBy('id')->value('id');
    }
}
