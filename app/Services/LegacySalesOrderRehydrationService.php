<?php

namespace App\Services;

use App\Models\LegacyTransactionArchive;
use App\Support\LineAmounts;
use App\Support\TaxTypeHelper;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LegacySalesOrderRehydrationService
{
    private array $customerMap = [];
    private array $productMap = [];
    private array $legacyCustomerExists = [];
    /** id SO V2 yang sudah ada per id V1, dimuat sekali per potongan dokumen (hindari satu query per dokumen). */
    private array $existingSaleOrders = [];
    private ?int $idrCurrencyId = null;

    /** sale_status V1 (huruf kecil) → status SO V2. 'Barang Sudah Diterima Semua Di Cabang' & status lain diturunkan dari qty terkirim. */
    private const STATUS_MAP = [
        'selesai' => 'completed',
        'retur semua' => 'closed',
        'baru' => 'request_approve',
        'barang sudah diterima semua di cabang' => null,
    ];

    public function rehydrate(array $options = []): array
    {
        $sourceNames = $this->normalizeSources($options['source'] ?? []);
        $execute = (bool) ($options['execute'] ?? false);
        $limit = max(0, (int) ($options['limit'] ?? 0));
        $chunkSize = max(50, (int) ($options['chunk_size'] ?? 500));
        $dateFrom = $this->normalizeDate($options['from'] ?? null, false);
        $dateTo = $this->normalizeDate($options['to'] ?? null, true);
        $createdBy = $this->resolveCreatedBy($options['created_by'] ?? null);
        $onProgress = $options['on_progress'] ?? null;

        $summary = [
            'mode' => $execute ? 'execute' : 'dry-run',
            'sources' => $sourceNames,
            'date_from' => $dateFrom?->toDateString(),
            'date_to' => $dateTo?->toDateString(),
            'limit' => $limit,
            'created_by' => $createdBy,
            'rows' => [],
            'notes' => [
                'Rehydrasi sales membuat dokumen aktif ke sale_orders dan sale_order_items dari arsip legacy tanpa men-trigger observer model karena memakai query builder.',
                'Idempotensi dijaga lewat pasangan legacy_source_name + legacy_legacy_id pada sale_orders.',
                'Pajak baris dari sales_tax_type header V1: 0 = non pajak, 1 = PPN eksklusif, 2 = PPN inklusif (tarif dari sales_tax_value, atau tax_value baris bila 0).',
                'Biaya penjualan V1 (sales_cost) masuk shipping_cost; total_amount = total_sales V1 dikurangi biaya.',
                'Qty terkirim = qty_deliver V1 (barang sudah diserahkan ke customer); sisa dapat dikirim lewat Delivery Order V2.',
            ],
        ];

        foreach ($sourceNames as $sourceName) {
            $target = $this->sourceTarget($sourceName, $options);

            $totalDocuments = $this->documentsQuery($sourceName, $dateFrom, $dateTo, 0)->count();
            if ($limit > 0) {
                $totalDocuments = min($totalDocuments, $limit);
            }

            $processed = 0;
            $upserted = 0;
            $skippedCustomer = 0;
            $skippedItems = 0;
            $missingProducts = 0;
            $createdCustomers = 0;
            $unmappedStatus = [];
            $unknownTaxType = 0;
            $goodsMismatch = 0;

            // Pre-load lookup maps for fast in-memory resolution (avoids per-record DB queries)
            $this->preloadMaps($sourceName, $target['cabang_id']);
            // Gudang baris = gudang V2 tempat V1 pengambilan barangnya (sales_inventory); tanpa tempat / lebih dari satu tempat = gudang toko.
            $resolver = app(LegacyV1TargetResolver::class);
            $placeWarehouse = $resolver->placeWarehouses($sourceName, $target['warehouse_id'] ?: null);
            $skippedStore = 0;

            $this->documentsQuery($sourceName, $dateFrom, $dateTo, 0)
                ->chunkById($chunkSize, function ($documents) use (
                    $sourceName, $target, $resolver, $placeWarehouse, $execute, $createdBy, $limit, $onProgress,
                    &$processed, &$upserted, &$skippedCustomer, &$skippedItems, &$missingProducts,
                    &$createdCustomers, &$unmappedStatus, &$unknownTaxType, &$goodsMismatch, &$skippedStore
                ) {
                    $stopRequested = false;

                    // Batch-load all detail rows for this chunk in one query
                    $docIds = $documents->pluck('legacy_id')->all();
                    $this->existingSaleOrders = DB::table('sale_orders')->where('legacy_source_name', $sourceName)
                        ->whereIn('legacy_legacy_id', $docIds)->pluck('id', 'legacy_legacy_id')->all();
                    $detailByParent = LegacyTransactionArchive::query()
                        ->where('source_name', $sourceName)
                        ->where('table_name', 'sales_detail')
                        ->whereIn('parent_legacy_id', $docIds)
                        ->orderBy('legacy_id')
                        ->get()
                        ->groupBy('parent_legacy_id');
                    $placesByLine = [];
                    foreach (LegacyTransactionArchive::query()->where('source_name', $sourceName)->where('table_name', 'sales_inventory')
                        ->whereIn('parent_legacy_id', $docIds)->get(['parent_legacy_id', 'payload']) as $link) {
                        $linkPayload = is_array($link->payload) ? $link->payload : [];
                        $place = LegacyV1TargetResolver::placeKey($linkPayload['location_type'] ?? '', $linkPayload['location_id'] ?? 0);
                        $placesByLine[$link->parent_legacy_id . ':' . (int) ($linkPayload['product_id'] ?? 0)][$place] = true;
                    }
                    $costByParent = LegacyTransactionArchive::query()
                        ->where('source_name', $sourceName)
                        ->where('table_name', 'sales_cost')
                        ->whereIn('parent_legacy_id', $docIds)
                        ->orderBy('legacy_id')
                        ->get()
                        ->groupBy('parent_legacy_id');

                    foreach ($documents as $document) {
                        if ($limit > 0 && $processed >= $limit) {
                            $stopRequested = true;
                            break;
                        }

                        $docPayload = is_array($document->payload) ? $document->payload : [];
                        // Cabang & gudang bawaan dokumen = toko V1 penjualan itu (sales.store_id); opsi command menimpa semua.
                        $docTarget = $target['cabang_id'] && $target['warehouse_id'] ? $target : $resolver->documentTarget($sourceName, $docPayload);
                        if (! $docTarget || ! $docTarget['warehouse_id']) {
                            $skippedStore++;
                            $processed++;
                            if ($onProgress) {
                                ($onProgress)($processed);
                            }
                            continue;
                        }
                        $customerId = $this->resolveCustomerIdFromMap($sourceName, (string) $document->party_code)
                            ?? $this->resolveCustomerIdFromMap($sourceName, $this->generatedCustomerCode($sourceName, (int) $document->party_legacy_id));

                        if (! $customerId && (int) $document->party_legacy_id > 0 && ! $this->legacyCustomerExists($sourceName, (int) $document->party_legacy_id)) {
                            // Customer V1 tidak ada di tabel customers V1: dokumen tetap dimigrasi ke customer penanda per id V1.
                            $customerId = $this->missingCustomerId($sourceName, (int) $document->party_legacy_id, $docPayload, $docTarget['cabang_id'], $execute);
                            $createdCustomers++;
                        }

                        if (! $customerId) {
                            $skippedCustomer++;
                            $processed++;
                            if ($onProgress) {
                                ($onProgress)($processed);
                            }
                            continue;
                        }

                        $detailRows = $detailByParent->get((string) $document->legacy_id, collect());

                        [$taxType, $headerRate, $taxKnown] = $this->headerTax($docPayload, $detailRows);
                        $unknownTaxType += $taxKnown ? 0 : 1;

                        $items = [];
                        $documentMissingProducts = 0;

                        foreach ($detailRows as $detailRow) {
                            $productId = $this->resolveProductIdFromMap($sourceName, (string) $detailRow->product_code);
                            if (! $productId) {
                                $documentMissingProducts++;
                                continue;
                            }

                            $payload = is_array($detailRow->payload) ? $detailRow->payload : [];
                            $quantity = (float) ($detailRow->quantity ?? 0);

                            if ($quantity <= 0) {
                                continue;
                            }

                            $lineRate = $taxType === TaxTypeHelper::NONE ? 0.0 : ($headerRate > 0 ? $headerRate : (float) ($payload['tax_value'] ?? 0));
                            $linePlaces = array_keys($placesByLine[$document->legacy_id . ':' . (int) ($payload['product_id'] ?? 0)] ?? []);
                            $items[] = [
                                'product_id' => $productId,
                                'quantity' => $quantity,
                                'delivered_quantity' => min((float) ($payload['qty_deliver'] ?? 0), $quantity),
                                'unit_price' => round((float) ($detailRow->unit_price ?? 0), 2),
                                'discount' => (int) round((float) ($payload['discount_value'] ?? 0)),
                                'tax' => (int) round($lineRate),
                                'tipe_pajak' => $lineRate > 0 ? $taxType : TaxTypeHelper::NONE,
                                'warehouse_id' => count($linePlaces) === 1 ? ($placeWarehouse[$linePlaces[0]] ?? $docTarget['warehouse_id']) : $docTarget['warehouse_id'],
                                'rak_id' => null,
                            ];
                        }

                        $missingProducts += $documentMissingProducts;

                        if ($items === []) {
                            $skippedItems++;
                            $processed++;
                            if ($onProgress) {
                                ($onProgress)($processed);
                            }
                            continue;
                        }

                        $shippingCost = round((float) $costByParent->get((string) $document->legacy_id, collect())
                            ->sum(fn ($row) => (float) (($row->payload['cost_value'] ?? 0))), 2);
                        $goodsTotal = round((float) ($document->amount ?? 0) - $shippingCost, 2);
                        $lineTotal = round(array_sum(array_map(fn (array $i) => LineAmounts::calculate($i['quantity'], $i['unit_price'], $i['discount'], $i['tax'], $i['tipe_pajak'])['total'], $items)), 2);
                        $goodsMismatch += abs($lineTotal - $goodsTotal) > 1 ? 1 : 0;   // diskon header V1 / produk hilang: total V1 tetap dipakai

                        $v1Status = strtolower(trim((string) ($document->status ?? '')));
                        if (! array_key_exists($v1Status, self::STATUS_MAP)) {
                            $unmappedStatus[$v1Status] = ($unmappedStatus[$v1Status] ?? 0) + 1;
                        }

                        if ($execute) {
                            $this->upsertSaleOrder($document, $items, $customerId, $docTarget, $createdBy, $goodsTotal, $shippingCost, $detailRows);
                            $upserted++;
                        }

                        $processed++;
                        if ($onProgress) {
                            ($onProgress)($processed);
                        }
                    }

                    return ! $stopRequested;
                });

            $summary['rows'][] = [
                'source' => $sourceName,
                'target_cabang_id' => $target['cabang_id'] ?: 'per toko V1',
                'target_warehouse_id' => $target['warehouse_id'] ?: 'per toko V1',
                'documents' => $totalDocuments,
                'processed' => $processed,
                'upserted' => $upserted,
                'skipped_missing_customer' => $skippedCustomer,
                'skipped_unmapped_store' => $skippedStore,
                'skipped_without_items' => $skippedItems,
                'missing_products' => $missingProducts,
                'created_missing_customers' => $createdCustomers,
                'unknown_tax_type' => $unknownTaxType,
                'goods_total_differs' => $goodsMismatch,
            ];
            foreach ($unmappedStatus as $value => $count) {
                $summary['notes'][] = "{$sourceName}: {$count} SO berstatus V1 \"{$value}\" tidak dikenal; status V2 diturunkan dari qty terkirim (confirmed/partially_delivered/received). Periksa apakah itu benar.";
            }
            if ($skippedStore > 0) {
                $summary['notes'][] = "{$sourceName}: {$skippedStore} penjualan dilewati karena toko V1-nya (sales.store_id) belum punya cabang/gudang V2. Solusi: jalankan pengecekan php artisan legacy:migrasi-v1 dan perbaiki [GAGAL] pemetaan toko, lalu --execute lagi.";
            }
            if ($createdCustomers > 0) {
                $summary['notes'][] = "{$sourceName}: {$createdCustomers} penjualan merujuk customer yang tidak ada di V1; dibuat customer penanda V1-...-CUST-<id>. Ganti ke customer yang benar bila diketahui.";
            }
            if ($unknownTaxType > 0) {
                $summary['notes'][] = "{$sourceName}: {$unknownTaxType} SO dengan sales_tax_type V1 tidak dikenal; tipe pajak diambil dari tax_type baris V1.";
            }
            if ($goodsMismatch > 0) {
                $summary['notes'][] = "{$sourceName}: {$goodsMismatch} SO dengan jumlah baris V2 berbeda dari total V1 (diskon header atau produk tidak ditemukan); total_amount tetap nilai V1.";
            }
        }

        return $summary;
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

        // Note: limit is handled in the chunk callback to avoid breaking chunkById
        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query;
    }

    private function upsertSaleOrder(LegacyTransactionArchive $document, array $items, int $customerId, array $target, int $createdBy, float $goodsTotal, float $shippingCost, Collection $detailRows): void
    {
        $payload = is_array($document->payload) ? $document->payload : [];
        $documentDate = $document->document_date ? Carbon::parse($document->document_date) : now();
        $deliveryDate = $this->normalizeDate($payload['delivery_date'] ?? null, true) ?: $documentDate;
        $paymentDueDate = $this->normalizeDate($payload['payment_due_date'] ?? null, false);
        // Hari kalender utuh (tanggal jual → jatuh tempo); jam diabaikan agar 30 hari tidak menjadi 31.
        $tempoPembayaran = $paymentDueDate ? max(0, (int) $documentDate->copy()->startOfDay()->diffInDays($paymentDueDate, false)) : 0;
        $status = $this->mapStatus((string) ($document->status ?? ''), $items);
        $cashierDate = $this->filledString($payload['cashier_date'] ?? null) ? Carbon::parse($payload['cashier_date']) : null;
        $now = now();

        $returned = $detailRows->filter(fn ($row) => (float) (($row->payload['qty_retur'] ?? 0)) > 0);
        $returnDate = $returned->map(fn ($row) => $row->payload['last_retur_date'] ?? null)->filter()->max();
        $notes = array_filter([
            'Migrasi V1 ' . $document->source_name . ' id ' . $document->legacy_id . ' (status V1: ' . ($document->status ?: '-') . ', pembayaran V1: ' . ($document->payment_status ?: '-') . ').',
            $this->filledString($payload['invoice_no'] ?? null) ? 'No. faktur V1: ' . trim((string) $payload['invoice_no']) . '.' : null,
            $this->filledString($payload['efaktur_no'] ?? null) ? 'No. e-Faktur V1: ' . trim((string) $payload['efaktur_no']) . '.' : null,
            $returned->isNotEmpty() ? 'Retur V1: ' . $returned->sum(fn ($row) => (float) $row->payload['qty_retur']) . ' unit dikembalikan customer.' : null,
        ]);

        DB::transaction(function () use ($document, $items, $customerId, $target, $createdBy, $documentDate, $deliveryDate, $tempoPembayaran, $status, $payload, $now, $goodsTotal, $shippingCost, $cashierDate, $returnDate, $notes) {
            $existingId = $this->existingSaleOrders[(int) $document->legacy_id] ?? null;

            $saleOrderData = [
                'customer_id' => $customerId,
                'quotation_id' => null,
                'so_number' => $this->legacySoNumber($document->source_name, (int) $document->legacy_id),
                'order_date' => $documentDate,
                'status' => $status,
                'delivery_date' => $deliveryDate,
                'tempo_pembayaran' => $tempoPembayaran,
                'total_amount' => $goodsTotal,
                'shipping_cost' => $shippingCost,
                'currency_id' => $this->idrCurrencyId ??= \App\Support\CurrencyConversionResolver::resolveCurrencyIdByCode('IDR'),
                'exchange_rate' => 1,
                'created_by' => $createdBy,
                'shipped_to' => $this->filledString($payload['customer_invaddress'] ?? null) ?: $this->filledString($payload['description'] ?? null) ?: '-',
                'tipe_pengiriman' => 'Kirim Langsung',
                'cabang_id' => $target['cabang_id'],
                'notes' => implode(' ', $notes),
                // Sudah melewati kasir V1: SO COD boleh dikirim sisanya lewat Delivery Order V2.
                'approve_by' => $cashierDate ? $createdBy : null,
                'approve_at' => $cashierDate,
                'cashier_approved_by' => $cashierDate ? $createdBy : null,
                'cashier_approved_at' => $cashierDate,
                'completed_at' => $status === 'completed' ? ($this->normalizeDate($payload['lunas_date'] ?? null, false) ?: $deliveryDate) : null,
                'close_by' => $status === 'closed' ? $createdBy : null,
                'close_at' => $status === 'closed' ? ($returnDate ? Carbon::parse($returnDate) : $deliveryDate) : null,
                'reason_close' => $status === 'closed'
                    ? 'Retur Semua di V1: seluruh barang dikembalikan customer. ' . ($this->filledString($payload['retur_description'] ?? null) ?: '')
                    : null,
                'legacy_source_name' => $document->source_name,
                'legacy_legacy_id' => (int) $document->legacy_id,
                'legacy_reference_number' => $document->reference_number,
                'updated_at' => $now,
            ];

            if ($existingId) {
                DB::table('sale_orders')->where('id', $existingId)->update($saleOrderData);
                $saleOrderId = (int) $existingId;
            } else {
                $saleOrderId = (int) DB::table('sale_orders')->insertGetId(array_merge($saleOrderData, [
                    'created_at' => $documentDate,
                ]));
            }

            DB::table('sale_order_items')->where('sale_order_id', $saleOrderId)->delete();

            $itemRows = array_map(fn (array $item) => array_merge($item, [
                'sale_order_id' => $saleOrderId,
                'created_at' => $documentDate,
                'updated_at' => $now,
                'deleted_at' => null,
            ]), $items);

            DB::table('sale_order_items')->insert($itemRows);
        });
    }

    private function preloadMaps(string $sourceName, int $targetCabangId): void
    {
        // Pre-load all customer codes → id
        $this->customerMap = [];
        $customerRows = DB::table('customers')->whereNull('deleted_at')->get(['id', 'code']);
        foreach ($customerRows as $row) {
            $this->customerMap[strtolower((string) $row->code)] = (int) $row->id;
        }

        // Pre-load all product skus → id, preferring target cabang
        $this->productMap = [];
        $productRows = DB::table('products')
            ->whereNull('deleted_at')
            ->orderByRaw('CASE WHEN cabang_id = ? THEN 0 ELSE 1 END', [$targetCabangId])
            ->get(['id', 'sku']);
        foreach ($productRows as $row) {
            $key = strtolower((string) $row->sku);
            if (! isset($this->productMap[$key])) {
                $this->productMap[$key] = (int) $row->id;
            }
        }
    }

    private function resolveCustomerIdFromMap(string $sourceName, string $partyCode): ?int
    {
        if ($partyCode === '') {
            return null;
        }

        $candidates = $sourceName === 'inventory_cab'
            ? ['CAB-' . $partyCode, $partyCode]
            : [$partyCode];

        foreach ($candidates as $candidate) {
            $id = $this->customerMap[strtolower($candidate)] ?? null;
            if ($id !== null) {
                return $id;
            }
        }

        return null;
    }

    private function resolveProductIdFromMap(string $sourceName, string $productCode): ?int
    {
        if ($productCode === '') {
            return null;
        }

        $candidates = $sourceName === 'inventory_cab'
            ? ['CAB-' . $productCode, $productCode]
            : [$productCode];

        foreach ($candidates as $candidate) {
            $id = $this->productMap[strtolower($candidate)] ?? null;
            if ($id !== null) {
                return $id;
            }
        }

        return null;
    }

    private function resolveCustomerId(string $sourceName, string $partyCode): ?int
    {
        if ($partyCode === '') {
            return null;
        }

        $candidates = $sourceName === 'inventory_cab'
            ? ['CAB-' . $partyCode, $partyCode]
            : [$partyCode];

        return $this->resolveByCodes('customers', 'code', $candidates);
    }

    private function resolveProductId(string $sourceName, string $productCode, int $targetCabangId): ?int
    {
        if ($productCode === '') {
            return null;
        }

        $candidates = $sourceName === 'inventory_cab'
            ? ['CAB-' . $productCode, $productCode]
            : [$productCode];

        $products = DB::table('products')
            ->whereNull('deleted_at')
            ->whereIn('sku', $candidates)
            ->orderByRaw('CASE WHEN cabang_id = ? THEN 0 ELSE 1 END', [$targetCabangId])
            ->get(['id', 'sku']);

        foreach ($candidates as $candidate) {
            $match = $products->firstWhere('sku', $candidate);
            if ($match) {
                return (int) $match->id;
            }
        }

        return null;
    }

    private function resolveByCodes(string $table, string $column, array $candidates): ?int
    {
        $candidates = array_values(array_unique(array_filter($candidates, fn ($value) => trim((string) $value) !== '')));
        if ($candidates === []) {
            return null;
        }

        $rows = DB::table($table)
            ->whereNull('deleted_at')
            ->whereIn($column, $candidates)
            ->get(['id', $column]);

        foreach ($candidates as $candidate) {
            $match = $rows->firstWhere($column, $candidate);
            if ($match) {
                return (int) $match->id;
            }
        }

        return null;
    }

    private function legacySoNumber(string $sourceName, int $legacyId): string
    {
        $prefix = $sourceName === 'inventory_cab' ? 'CAB' : 'INV';

        return sprintf('LEGACY-SO-%s-%08d', $prefix, $legacyId);
    }

    /** Status SO V2 dari sale_status V1 (cocok persis); status tak dikenal / "Diterima Di Cabang" diturunkan dari qty terkirim. */
    private function mapStatus(string $status, array $items): string
    {
        $mapped = self::STATUS_MAP[strtolower(trim($status))] ?? null;
        if ($mapped !== null) {
            return $mapped;
        }

        $ordered = array_sum(array_column($items, 'quantity'));
        $delivered = array_sum(array_column($items, 'delivered_quantity'));

        return match (true) {
            $delivered <= 0 => 'confirmed',
            $delivered + 0.0001 < $ordered => 'partially_delivered',
            default => 'received',
        };
    }

    /**
     * Tipe & tarif pajak penjualan dari header V1 (sales_tax_type): 0 = non pajak, 1 = PPN eksklusif, 2 = PPN inklusif.
     * Tarif: sales_tax_value header, atau tax_value baris V1 bila header 0. Nilai tak dikenal: tax_type baris V1 (dilaporkan).
     *
     * @return array{0: string, 1: float, 2: bool}  [tipe kanonik TaxTypeHelper, tarif header, dikenal]
     */
    private function headerTax(array $payload, Collection $detailRows): array
    {
        $rate = (float) ($payload['sales_tax_value'] ?? 0);

        return match (trim((string) ($payload['sales_tax_type'] ?? ''))) {
            '0' => [TaxTypeHelper::NONE, 0.0, true],
            '1' => [TaxTypeHelper::EKLUSIF, $rate, true],
            '2' => [TaxTypeHelper::INKLUSIF, $rate, true],
            default => [TaxTypeHelper::normalize(($detailRows->first()?->payload['tax_type'] ?? null), TaxTypeHelper::NONE), $rate, false],
        };
    }

    private function generatedCustomerCode(string $sourceName, int $legacyId): string
    {
        // Sama dengan kode buatan LegacyInventoryMigrationService bila customer_code V1 kosong.
        return strtoupper('CUST-' . str_replace('_', '-', $sourceName) . '-' . $legacyId);
    }

    private function legacyCustomerExists(string $sourceName, int $legacyId): bool
    {
        $key = $sourceName . ':' . $legacyId;
        if (! isset($this->legacyCustomerExists[$key])) {
            try {
                $this->legacyCustomerExists[$key] = DB::table($sourceName . '.' . LegacyV1MigrationService::PREFIX[$sourceName] . '_customers')
                    ->where('id', $legacyId)->exists();
            } catch (\Throwable $e) {
                throw new InvalidArgumentException("Tabel customers V1 di database {$sourceName} tidak dapat dibaca ({$e->getMessage()}). Pastikan database V1 dimuat dan user DB V2 punya akses SELECT, lalu ulangi.");
            }
        }

        return $this->legacyCustomerExists[$key];
    }

    /** Customer penanda untuk penjualan V1 yang merujuk customer_id yang tidak ada di V1 (satu per sumber + id V1). */
    private function missingCustomerId(string $sourceName, int $legacyId, array $payload, int $cabangId, bool $execute): ?int
    {
        $code = 'V1-' . strtoupper(str_replace('_', '-', $sourceName)) . '-CUST-' . $legacyId;
        if (isset($this->customerMap[strtolower($code)])) {
            return $this->customerMap[strtolower($code)];
        }
        if (! $execute) {
            return -1;   // dry-run: dihitung sebagai customer penanda yang akan dibuat
        }

        $now = now();
        DB::table('customers')->upsert([[
            'code' => $code,
            'name' => "Customer V1 tidak ditemukan ({$sourceName} id {$legacyId})",
            'address' => '-',
            'phone' => '-',
            'telephone' => '-',
            'email' => '',
            'perusahaan' => '-',
            'tipe' => trim((string) ($payload['sales_tax_type'] ?? '0')) === '0' ? 'PRI' : 'PKP',
            'fax' => '',
            'isSpecial' => 0,
            'tempo_kredit' => 0,
            'kredit_limit' => 0,
            'tipe_pembayaran' => 'Bebas',
            'nik_npwp' => '',
            'keterangan' => "Dibuat otomatis saat migrasi V1: penjualan V1 merujuk customer_id {$legacyId} yang tidak ada di tabel customers V1 ({$sourceName}). Nama pada faktur V1 tersimpan di faktur. Gabungkan ke customer yang benar bila diketahui.",
            'cabang_id' => $cabangId,
            'deleted_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['code'], ['deleted_at', 'updated_at']);

        return $this->customerMap[strtolower($code)] = (int) DB::table('customers')->where('code', $code)->value('id');
    }

    private function normalizeSources(array $sourceNames): array
    {
        $sourceNames = array_values(array_filter(array_map('trim', $sourceNames)));

        if ($sourceNames === []) {
            return ['inventory', 'inventory_cab'];
        }

        foreach ($sourceNames as $sourceName) {
            if (! in_array($sourceName, ['inventory', 'inventory_cab'], true)) {
                throw new InvalidArgumentException('Source rehydrasi sales harus inventory atau inventory_cab.');
            }
        }

        return array_values(array_unique($sourceNames));
    }

    /** Opsi command --inventory[-cab]-cabang-id / -warehouse-id menimpa target semua dokumen; kosong = per toko V1 dokumen (documentTarget). */
    private function sourceTarget(string $sourceName, array $options): array
    {
        $prefix = $sourceName === 'inventory_cab' ? 'inventory_cab_' : 'inventory_';

        return [
            'cabang_id' => (int) ($options[$prefix . 'cabang_id'] ?? 0),
            'warehouse_id' => (int) ($options[$prefix . 'warehouse_id'] ?? 0),
        ];
    }

    private function resolveCreatedBy(mixed $createdBy): int
    {
        if ($createdBy !== null && $createdBy !== '') {
            return (int) $createdBy;
        }

        return (int) DB::table('users')->orderBy('id')->value('id');
    }

    private function normalizeDate(mixed $value, bool $endOfDay): ?Carbon
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $date = Carbon::parse((string) $value);

        return $endOfDay ? $date->endOfDay() : $date->startOfDay();
    }

    private function filledString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}