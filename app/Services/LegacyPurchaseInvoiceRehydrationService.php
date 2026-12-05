<?php

namespace App\Services;

use App\Models\AccountPayable;
use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\LegacyTransactionArchive;
use App\Models\PurchaseOrder;
use App\Models\VendorPayment;
use App\Support\TaxTypeHelper;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LegacyPurchaseInvoiceRehydrationService
{
    /** Nomor invoice hasil migrasi V1; dipakai LedgerPostingService agar invoice historis tidak pernah diposting ke GL. */
    public const NUMBER_PREFIX = 'LEGACY-INV-PO-';

    // Preloaded maps for fast in-memory lookup
    private array $purchaseOrderMap = []; // (sourceName:legacyId) => {id, supplier_id, total, status, cabang_id, created_at}
    private array $supplierMap      = []; // supplier_id => {id, name, phone}
    private array $currencyIds      = []; // KODE => currency id
    private array $coaIds           = []; // cache akun kas/bank
    private array $lastSequence     = []; // prefix nomor => urutan terakhir

    public static function isLegacyInvoiceNumber(?string $invoiceNumber): bool
    {
        return str_starts_with((string) $invoiceNumber, self::NUMBER_PREFIX);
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
        $targets      = LegacyV1MigrationService::targets();

        $summary = [
            'mode'      => $execute ? 'execute' : 'dry-run',
            'sources'   => $sourceNames,
            'date_from' => $dateFrom?->toDateString(),
            'date_to'   => $dateTo?->toDateString(),
            'limit'     => $limit,
            'created_by' => $createdBy,
            'rows'      => [],
            'notes'     => [
                'Invoice pembelian hanya untuk PO V1 yang barangnya sudah diterima (V1 tidak punya hutang untuk PO "Belum Diterima").',
                'Nilai = V1: total = total_purchases, PPN = total_tax_purchases, biaya include_invoice=1 = other_fee; DPP = total - PPN - biaya. Selisih pembulatan V1 (beberapa rupiah) diserap baris terbesar.',
                'Idempotensi: skip jika invoice_number LEGACY-INV-PO-{source}-{legacy_id} sudah ada. Tanpa jurnal GL (data historis; saldo awal dari V1).',
                'Pembayaran V1 → Pembayaran Hutang (LEGACY-VP-) dengan tanggal bayar V1 apa adanya; biaya V1 → Biaya Pembelian (REF-) tanpa serapan HPP/jurnal.',
            ],
        ];

        // Pre-load maps once for all sources
        $this->preloadPurchaseOrderMap();
        $this->preloadSupplierMap();
        $this->currencyIds = DB::table('currencies')->whereNull('deleted_at')->pluck('id', 'code')
            ->mapWithKeys(fn ($id, $code) => [strtoupper(trim((string) $code)) => (int) $id])->all();
        if (! isset($this->currencyIds['IDR'])) {
            throw new InvalidArgumentException('Mata uang IDR tidak ada di master Mata Uang V2. Solusi: tambahkan mata uang dengan kode IDR lalu jalankan ulang.');
        }

        foreach ($sourceNames as $sourceName) {
            $optionKey = $sourceName === 'inventory_cab' ? 'inventory_cab_cabang_id' : 'inventory_cabang_id';
            $cabangId = (int) (($options[$optionKey] ?? null) ?: ($targets[$sourceName]['cabang_id'] ?? 0));
            if ($cabangId <= 0) {
                throw new InvalidArgumentException("Target cabang untuk {$sourceName} belum diisi. Solusi: isi LEGACY_V1_* di .env (config/legacy.php) atau opsi --" . str_replace('_', '-', $optionKey) . '.');
            }

            $totalDocuments = $this->documentsQuery($sourceName, $dateFrom, $dateTo, 0)->count();
            if ($limit > 0) {
                $totalDocuments = min($totalDocuments, $limit);
            }

            $counts = ['processed' => 0, 'invoices' => 0, 'ap' => 0, 'payments' => 0, 'costs' => 0,
                'no_order' => 0, 'not_received' => 0, 'duplicate' => 0, 'invalid' => 0];

            $this->documentsQuery($sourceName, $dateFrom, $dateTo, 0)
                ->chunkById($chunkSize, function ($documents) use ($sourceName, $cabangId, $execute, $createdBy, $limit, $onProgress, &$counts, &$summary) {
                    $docIds = $documents->pluck('legacy_id')->all();
                    $childrenByParent = LegacyTransactionArchive::query()
                        ->where('source_name', $sourceName)
                        ->where('transaction_type', 'purchase')
                        ->whereIn('row_kind', ['payment', 'cost'])
                        ->whereIn('parent_legacy_id', $docIds)
                        ->orderBy('id')
                        ->get()
                        ->groupBy(fn ($row) => $row->parent_legacy_id . ':' . $row->row_kind);

                    foreach ($documents as $document) {
                        if ($limit > 0 && $counts['processed'] >= $limit) {
                            return false;
                        }
                        $counts['processed']++;
                        $outcome = $this->processDocument(
                            $sourceName, $document, $cabangId, $createdBy, $execute,
                            $childrenByParent->get($document->legacy_id . ':payment', collect()),
                            $childrenByParent->get($document->legacy_id . ':cost', collect()),
                            $summary['notes']
                        );
                        foreach ($outcome as $key => $value) {
                            $counts[$key] += $value;
                        }
                        if ($onProgress) {
                            ($onProgress)($counts['processed']);
                        }
                    }

                    return true;
                });

            $summary['rows'][] = [
                'source'               => $sourceName,
                'cabang_id'            => $cabangId,
                'documents'            => $totalDocuments,
                'processed'            => $counts['processed'],
                'invoices_created'     => $counts['invoices'],
                'ap_created'           => $counts['ap'],
                'payments_created'     => $counts['payments'],
                'costs_created'        => $counts['costs'],
                'skipped_no_order'     => $counts['no_order'],
                'skipped_not_received' => $counts['not_received'],
                'skipped_duplicate'    => $counts['duplicate'],
                'skipped_invalid'      => $counts['invalid'],
            ];
        }

        return $summary;
    }

    /** @return array<string, int> penambah hitungan */
    private function processDocument(string $sourceName, LegacyTransactionArchive $document, int $cabangId, int $createdBy, bool $execute, Collection $paymentRows, Collection $costRows, array &$notes): array
    {
        $purchaseOrder = $this->purchaseOrderMap[$sourceName . ':' . $document->legacy_id] ?? null;
        if (! $purchaseOrder) {
            return ['no_order' => 1];
        }

        $invoiceNumber = self::NUMBER_PREFIX . $sourceName . '-' . (int) $document->legacy_id;
        if (DB::table('invoices')->where('invoice_number', $invoiceNumber)->exists()) {
            return ['duplicate' => 1];
        }

        // V1 tidak punya hutang untuk PO yang belum diterima: tanpa penerimaan → tanpa invoice.
        $receiptId = DB::table('purchase_receipts')
            ->where('receipt_number', LegacyPurchaseOrderRehydrationService::legacyReceiptNumber($sourceName, (int) $document->legacy_id))
            ->whereNull('deleted_at')
            ->value('id');
        if (! $receiptId) {
            return ['not_received' => 1];
        }

        $reference = $document->reference_number ?? ('#' . $document->legacy_id);
        $payload = is_array($document->payload) ? $document->payload : [];
        $plan = $this->buildInvoicePlan($purchaseOrder, $payload, $document, $costRows, $reference, $notes);
        if ($plan === null) {
            return ['invalid' => 1];
        }

        $invoiceDate = $document->document_date ? Carbon::parse($document->document_date)->startOfDay() : now()->startOfDay();
        $dueDate = $invoiceDate->copy()->addDays(max(0, (int) ($purchaseOrder->tempo_hutang ?? 0)));
        $payments = $this->buildPayments($paymentRows, $payload, $plan, $reference, $notes);
        if ($payments === null) {
            return ['invalid' => 1];
        }

        $paidIdr = round(array_sum(array_column($payments, 'value_idr')), 2);
        if ($paidIdr > $plan['total_idr'] + 0.005) {
            $notes[] = "PO V1 {$reference}: pembayaran V1 (" . number_format($paidIdr, 2, ',', '.') . ') melebihi total (' . number_format($plan['total_idr'], 2, ',', '.') . '); hutang V2 dicatat lunas, kelebihan tidak dibawa.';
        }
        $paidIdr = min($paidIdr, $plan['total_idr']);
        $remainingIdr = round($plan['total_idr'] - $paidIdr, 2);
        $isPaid = $remainingIdr <= 1.0;
        $status = $isPaid ? Invoice::STATUS_PAID : ($paidIdr > 0 ? Invoice::STATUS_PARTIALLY_PAID : Invoice::STATUS_SENT);

        $v1PaymentStatus = strtolower(trim((string) ($payload['payment_status'] ?? $document->payment_status ?? '')));
        $expected = match ($v1PaymentStatus) {
            'lunas' => Invoice::STATUS_PAID,
            'belum lunas' => Invoice::STATUS_PARTIALLY_PAID,
            'belum dibayar' => Invoice::STATUS_SENT,
            default => null,
        };
        if ($expected !== $status) {
            $notes[] = "PO V1 {$reference}: status bayar V1 \"" . ($payload['payment_status'] ?? '-') . '" tidak cocok dengan nilai pembayaran V1 (dibayar ' . number_format($paidIdr, 2, ',', '.') . ' dari ' . number_format($plan['total_idr'], 2, ',', '.') . "); V2 memakai nilai pembayaran → status {$status}.";
        }

        if (! $execute) {
            return ['invoices' => 1, 'ap' => 1, 'payments' => count($payments), 'costs' => count($plan['costs'])];
        }

        DB::transaction(function () use ($purchaseOrder, $plan, $payments, $invoiceNumber, $receiptId, $invoiceDate, $dueDate, $status, $paidIdr, $remainingIdr, $isPaid, $cabangId, $createdBy) {
            $now = now();
            $rate = $plan['exchange_rate'];
            $supplierInfo = $this->supplierMap[$purchaseOrder->supplier_id] ?? null;

            $invoiceId = (int) DB::table('invoices')->insertGetId([
                'invoice_number'     => $invoiceNumber,
                'from_model_type'    => PurchaseOrder::class,
                'from_model_id'      => (int) $purchaseOrder->id,
                'purchase_order_ids' => json_encode([(int) $purchaseOrder->id]),
                'purchase_receipts'  => json_encode([(int) $receiptId]),
                'currency_id'        => $plan['currency_id'],
                'exchange_rate'      => $rate,
                'invoice_date'       => $invoiceDate->toDateString(),
                'due_date'           => $dueDate->toDateString(),
                'subtotal'           => $plan['subtotal'],
                'dpp'                => $plan['subtotal'],
                'tax'                => $plan['ppn_rate'],
                'ppn_rate'           => $plan['ppn_rate'],
                'tipe_pajak'         => $plan['tipe_pajak'],
                'other_fee'          => json_encode($plan['other_fee']),
                'total'              => $plan['total'],
                'status'             => $status,
                'supplier_id'        => (int) $purchaseOrder->supplier_id,
                'supplier_name'      => $supplierInfo->perusahaan ?? null,
                'supplier_phone'     => $supplierInfo->phone ?? null,
                'cabang_id'          => $cabangId,
                'created_at'         => $invoiceDate,
                'updated_at'         => $now,
            ]);

            DB::table('invoice_items')->insert(array_map(fn (array $line) => $line + [
                'invoice_id' => $invoiceId, 'created_at' => $invoiceDate, 'updated_at' => $now,
            ], $plan['lines']));

            $apId = (int) DB::table('account_payables')->insertGetId([
                'invoice_id'         => $invoiceId,
                'supplier_id'        => (int) $purchaseOrder->supplier_id,
                'total'              => $plan['total_idr'],
                'paid'               => $paidIdr,
                'remaining'          => $remainingIdr,
                'total_original'     => round($plan['total_idr'] / $rate, 4),
                'paid_original'      => round($paidIdr / $rate, 4),
                'remaining_original' => round($remainingIdr / $rate, 4),
                'currency_id'        => $plan['currency_id'],
                'exchange_rate'      => $rate,
                'status'             => $isPaid ? 'Lunas' : 'Belum Lunas',
                'cabang_id'          => $cabangId,
                'created_by'         => $createdBy,
                'created_at'         => $invoiceDate,
                'updated_at'         => $now,
            ]);
            DB::table('ageing_schedules')->insert([
                'from_model_type'  => AccountPayable::class,
                'from_model_id'    => $apId,
                'invoice_date'     => $invoiceDate->toDateString(),
                'due_date'         => $dueDate->toDateString(),
                'days_outstanding' => (int) $invoiceDate->diffInDays($dueDate),
                'bucket'           => 'Current',
                'created_at'       => $invoiceDate,
                'updated_at'       => $now,
            ]);

            foreach ($plan['costs'] as $cost) {
                DB::table('purchase_costs')->insert($cost + [
                    'number'     => $this->nextNumber('purchase_costs', 'number', 'REF-' . $invoiceDate->format('Ym') . '-'),
                    'invoice_id' => $invoiceId,
                    'masuk_hpp'  => 1,
                    'cost_date'  => $invoiceDate->toDateString(),
                    'status'     => 'posted',
                    'cabang_id'  => $cabangId,
                    'created_by' => $createdBy,
                    'created_at' => $invoiceDate,
                    'updated_at' => $now,
                ]);
            }

            $paidSoFar = 0.0;
            foreach ($payments as $payment) {
                $paidSoFar += $payment['value_idr'];
                $amount = round($payment['value_idr'] / $rate, 2);
                $vpId = (int) DB::table('vendor_payments')->insertGetId([
                    'payment_number'            => $this->nextNumber('vendor_payments', 'payment_number', 'LEGACY-VP-' . $payment['date']->format('Ym') . '-'),
                    'cabang_id'                 => $cabangId,
                    'supplier_id'               => (int) $purchaseOrder->supplier_id,
                    'selected_invoices'         => json_encode([['invoice_id' => $invoiceId, 'amount' => $amount]]),
                    'invoice_receipts'          => json_encode([(string) $invoiceId => $amount]),
                    'currency_id'               => $plan['currency_id'],
                    'exchange_rate'             => $rate,
                    'payment_date'              => $payment['date']->toDateString(),
                    'total_payment'             => $amount,
                    'total_payment_idr'         => $payment['value_idr'],
                    'coa_id'                    => $payment['coa_id'],
                    'payment_method'            => $payment['method'],
                    'transfer_reference_number' => $payment['reference'],
                    'notes'                     => $payment['notes'],
                    'status'                    => $paidSoFar >= $plan['total_idr'] - 1.0 ? VendorPayment::STATUS_PAID : VendorPayment::STATUS_PARTIAL,
                    'created_at'                => $payment['date'],
                    'updated_at'                => $now,
                ]);

                DB::table('vendor_payment_details')->insert([
                    'vendor_payment_id' => $vpId,
                    'invoice_id'        => $invoiceId,
                    'currency_id'       => $plan['currency_id'],
                    'exchange_rate'     => $rate,
                    'method'            => $payment['method'],
                    'amount'            => $amount,
                    'amount_idr'        => $payment['value_idr'],
                    'coa_id'            => $payment['coa_id'],
                    'notes'             => $payment['notes'],
                    'payment_date'      => $payment['date']->toDateString(),
                    'created_at'        => $payment['date'],
                    'updated_at'        => $now,
                ]);
            }
        });

        return ['invoices' => 1, 'ap' => 1, 'payments' => count($payments), 'costs' => count($plan['costs'])];
    }

    /**
     * Baris & header invoice dengan nilai V1 sebagai kebenaran (IDR), dalam mata uang invoice.
     * Aturan pajak V1: Inklusif = bruto (sebelum diskon) × tarif/(100+tarif); Eksklusif = neto × tarif%.
     */
    private function buildInvoicePlan(object $purchaseOrder, array $payload, LegacyTransactionArchive $document, Collection $costRows, string $reference, array &$notes): ?array
    {
        $items = DB::table('purchase_order_items')->where('purchase_order_id', $purchaseOrder->id)->whereNull('deleted_at')->orderBy('id')->get();
        $rates = DB::table('purchase_order_currencies')->where('purchase_order_id', $purchaseOrder->id)->whereNull('deleted_at')->pluck('nominal', 'currency_id');
        $idrId = $this->currencyIds['IDR'];

        $currencyIds = $items->pluck('currency_id')->map(fn ($id) => (int) $id)->unique()->values();
        $currencyId = $currencyIds->count() === 1 ? (int) $currencyIds->first() : $idrId;
        $rate = $currencyId === $idrId ? 1.0 : (float) ($rates[$currencyId] ?? 0);
        if ($rate <= 0) {
            $notes[] = "PO V1 {$reference} dilewati: kurs mata uang PO tidak diketahui. Solusi: jalankan ulang legacy:rehydrate-purchase-orders lalu langkah ini.";

            return null;
        }

        $totalIdr = round((float) ($payload['total_purchases'] ?? $document->amount ?? 0), 2);
        $taxIdr = round((float) ($payload['total_tax_purchases'] ?? $document->tax_amount ?? 0), 2);

        $costs = [];
        $otherFee = [];
        $feesIdr = 0.0;
        foreach ($costRows as $row) {
            $p = is_array($row->payload) ? $row->payload : [];
            $code = strtoupper(trim((string) ($p['currency'] ?? ''))) ?: 'IDR';
            $costRate = $code === 'IDR' ? 1.0 : (float) ($p['currency_value'] ?? 0);
            if (! isset($this->currencyIds[$code]) || $costRate <= 0) {
                $notes[] = "PO V1 {$reference} dilewati: biaya dengan mata uang {$code} tidak ada di master Mata Uang V2 atau kursnya 0. Solusi: tambahkan mata uang {$code} lalu jalankan ulang.";

                return null;
            }
            $amount = round((float) ($p['cost_value'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            $amountIdr = round($amount * $costRate, 2);
            $name = html_entity_decode(trim((string) ($p['cost_name'] ?? '')), ENT_QUOTES | ENT_HTML5) ?: 'Biaya pembelian V1';
            $onInvoice = (int) ($p['include_invoice'] ?? 0) === 1;
            if ($onInvoice) {
                $feesIdr += $amountIdr;
                $otherFee[] = ['name' => $name, 'amount' => round($amountIdr / $rate, 2), 'masuk_hpp' => true];
            }
            $costs[] = [
                'source' => $onInvoice ? 'supplier' : 'third_party',
                'description' => mb_substr($name, 0, 255),
                'currency_id' => $this->currencyIds[$code],
                'exchange_rate' => $costRate,
                'amount' => $amount,
                'amount_idr' => $amountIdr,
            ];
        }

        $lines = [];
        foreach ($items as $item) {
            $qty = (float) $item->quantity;
            $lineRate = (int) $item->currency_id === $idrId ? 1.0 : (float) ($rates[(int) $item->currency_id] ?? 0);
            $grossIdr = $qty * (float) $item->unit_price * $lineRate;
            $netIdr = $grossIdr * (1 - (float) $item->discount / 100);
            $taxRate = (float) $item->tax;
            $taxType = TaxTypeHelper::normalize($item->tipe_pajak, TaxTypeHelper::NONE);
            $lineTaxIdr = match (true) {
                $taxRate <= 0 || $taxType === TaxTypeHelper::NONE => 0.0,
                $taxType === TaxTypeHelper::INKLUSIF => $grossIdr * $taxRate / (100 + $taxRate),
                default => $netIdr * $taxRate / 100,
            };
            $dppIdr = $taxType === TaxTypeHelper::INKLUSIF ? $netIdr - $lineTaxIdr : $netIdr;

            $lines[] = [
                'product_id' => (int) $item->product_id,
                'quantity' => $qty,
                'po_price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'gross_amount' => round($grossIdr / $rate, 2),
                'discount_amount' => round(($grossIdr - $netIdr) / $rate, 2),
                'tax_rate' => $lineTaxIdr > 0 ? $taxRate : 0,
                'tax_amount' => round($lineTaxIdr / $rate, 2),
                'subtotal' => round($dppIdr / $rate, 2),
                '_type' => $taxType,
            ];
        }

        if ($lines === []) {
            $notes[] = "PO V1 {$reference} dilewati: PO V2 tanpa baris barang. Solusi: jalankan ulang legacy:rehydrate-purchase-orders lalu langkah ini.";

            return null;
        }

        // Header V1 = kebenaran; selisih pembulatan ke baris terbesar
        $total = round($totalIdr / $rate, 2);
        $tax = round($taxIdr / $rate, 2);
        $fees = round(array_sum(array_column($otherFee, 'amount')), 2);
        $subtotal = round($total - $tax - $fees, 2);
        $byTax = array_keys(array_column($lines, 'tax_amount'), max(array_column($lines, 'tax_amount')));
        $bySubtotal = array_keys(array_column($lines, 'subtotal'), max(array_column($lines, 'subtotal')));
        $lines[$byTax[0]]['tax_amount'] = round($lines[$byTax[0]]['tax_amount'] + $tax - array_sum(array_column($lines, 'tax_amount')), 2);
        $lines[$bySubtotal[0]]['subtotal'] = round($lines[$bySubtotal[0]]['subtotal'] + $subtotal - array_sum(array_column($lines, 'subtotal')), 2);
        if ($tax != 0.0 && (float) $lines[$byTax[0]]['tax_rate'] <= 0) {
            $notes[] = "PO V1 {$reference}: PPN header V1 ada tetapi tidak ada baris kena pajak; PPN dicatat pada baris terbesar dengan tarif 0.";
        }

        $taxTypeOfLargestTax = $tax > 0 ? $lines[$byTax[0]]['_type'] : TaxTypeHelper::NONE;
        $lines = array_map(function (array $line) {
            unset($line['_type']);
            $line['total'] = $line['subtotal'];
            $line['price'] = $line['quantity'] > 0 ? round($line['subtotal'] / $line['quantity'], 2) : 0;

            return $line;
        }, $lines);

        return [
            'currency_id' => $currencyId,
            'exchange_rate' => $rate,
            'total_idr' => $totalIdr,
            'total' => $total,
            'subtotal' => $subtotal,
            'ppn_rate' => (float) max([0, ...array_map(fn ($l) => (float) $l['tax_amount'] > 0 ? (float) $l['tax_rate'] : 0, $lines)]),   // tarif nominal; nilai PPN V1 ada di item (Invoice::ppn_amount)
            'tipe_pajak' => $taxTypeOfLargestTax,
            'other_fee' => $otherFee,
            'lines' => $lines,
            'costs' => $costs,
        ];
    }

    /** @return list<array{date: Carbon, value_idr: float, method: string, coa_id: int, reference: ?string, notes: string}>|null */
    private function buildPayments(Collection $paymentRows, array $documentPayload, array $plan, string $reference, array &$notes): ?array
    {
        $lunasDate = $this->parseDate($documentPayload['lunas_date'] ?? null);
        $payments = [];
        foreach ($paymentRows as $row) {
            $p = is_array($row->payload) ? $row->payload : [];
            $value = round((float) ($p['payment_value'] ?? 0), 2);
            if ($value <= 0) {
                continue;
            }
            $date = $this->parseDate($p['payment_date'] ?? null);
            if (! $date) {
                $notes[] = "PO V1 {$reference} dilewati: pembayaran V1 tanpa tanggal bayar. Solusi: lengkapi payment_date di V1 lalu jalankan ulang.";

                return null;
            }
            if ($lunasDate && $date->gt($lunasDate)) {
                $notes[] = "PO V1 {$reference}: tanggal bayar V1 {$date->toDateString()} setelah tanggal lunas {$lunasDate->toDateString()} (dibawa apa adanya).";
            }

            $type = trim((string) ($p['payment_type'] ?? ''));
            [$method, $kind] = match (strtolower($type)) {
                'cash', 'cash cabang', 'tunai' => ['Cash', 'cash'],
                'transfer', 'debit' => ['Bank Transfer', 'bank'],
                'giro' => ['Giro', 'bank'],
                'cek', 'cheque' => ['Cheque', 'bank'],
                default => [null, null],
            };
            if ($method === null) {
                $notes[] = "PO V1 {$reference} dilewati: jenis bayar V1 \"{$type}\" belum dikenali. Solusi: tambahkan pemetaannya di LegacyPurchaseInvoiceRehydrationService::buildPayments lalu jalankan ulang.";

                return null;
            }

            $bank = trim((string) ($p['payment_bank'] ?? ''));
            $coaId = $this->resolveCashBankCoaId($kind, $kind === 'bank' && ! is_numeric($bank) ? $bank : '');
            if (! $coaId) {
                $notes[] = "PO V1 {$reference} dilewati: akun " . ($kind === 'cash' ? 'Kas' : 'Bank') . ' aktif tidak ditemukan di Bagan Akun V2. Solusi: aktifkan / tandai akun kas-bank (is_cash_bank) lalu jalankan ulang.';

                return null;
            }

            $detail = trim((string) ($p['payment_detail'] ?? ''));
            $payments[] = [
                'date' => $date,
                'value_idr' => $value,
                'method' => $method,
                'coa_id' => $coaId,
                'reference' => $kind === 'bank' && $detail !== '' ? mb_substr($detail, 0, 100) : null,
                'notes' => trim("Pembayaran V1 ({$type}" . ($bank !== '' && ! is_numeric($bank) ? " {$bank}" : '') . ")" . ($detail !== '' ? ": {$detail}" : '')),
            ];
        }

        usort($payments, fn ($a, $b) => $a['date'] <=> $b['date']);

        return $payments;
    }

    /** Akun kas (Cash, Cash Cabang) atau bank (Transfer, Debit; nama bank V1 dicocokkan ke nama akun bila ada). */
    private function resolveCashBankCoaId(string $kind, string $bankName): ?int
    {
        $key = $kind . ':' . strtolower($bankName);
        if (! array_key_exists($key, $this->coaIds)) {
            $query = fn () => ChartOfAccount::query()->cashBank($kind)->orderBy('chart_of_accounts.code');
            $id = $bankName !== '' ? $query()->where('chart_of_accounts.name', 'like', '%' . $bankName . '%')->value('chart_of_accounts.id') : null;
            $this->coaIds[$key] = $id ?? $query()->value('chart_of_accounts.id');
        }

        return $this->coaIds[$key] ? (int) $this->coaIds[$key] : null;
    }

    /** Nomor berurutan format V2 (VP-YYYYMM-0001 / REF-YYYYMM-0001) per bulan tanggal dokumen. */
    private function nextNumber(string $table, string $column, string $prefix): string
    {
        if (! isset($this->lastSequence[$prefix])) {
            $this->lastSequence[$prefix] = (int) DB::table($table)->where($column, 'like', $prefix . '%')
                ->selectRaw('MAX(CAST(SUBSTRING(' . $column . ', ?) AS UNSIGNED)) AS seq', [strlen($prefix) + 1])->value('seq');
        }

        return $prefix . str_pad((string) ++$this->lastSequence[$prefix], 4, '0', STR_PAD_LEFT);
    }

    // ─── Private Helpers ────────────────────────────────────────────────────────

    private function preloadPurchaseOrderMap(): void
    {
        $this->purchaseOrderMap = [];
        $rows = DB::table('purchase_orders')
            ->whereNotNull('legacy_source_name')
            ->whereNotNull('legacy_legacy_id')
            ->whereNull('deleted_at')
            ->get(['id', 'supplier_id', 'total_amount', 'status', 'cabang_id', 'tempo_hutang', 'created_at', 'legacy_source_name', 'legacy_legacy_id']);

        foreach ($rows as $row) {
            $key = $row->legacy_source_name . ':' . $row->legacy_legacy_id;
            $this->purchaseOrderMap[$key] = $row;
        }
    }

    private function preloadSupplierMap(): void
    {
        $this->supplierMap = [];
        $rows = DB::table('suppliers')
            ->whereNull('deleted_at')
            ->get(['id', 'perusahaan', 'phone']);

        foreach ($rows as $row) {
            $this->supplierMap[(int) $row->id] = $row;
        }
    }

    private function documentsQuery(string $sourceName, ?Carbon $dateFrom, ?Carbon $dateTo, int $limit)
    {
        $query = LegacyTransactionArchive::query()
            ->where('source_name', $sourceName)
            ->where('table_name', 'purchases')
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
