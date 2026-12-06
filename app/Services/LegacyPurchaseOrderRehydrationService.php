<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\LegacyTransactionArchive;
use App\Support\TaxTypeHelper;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LegacyPurchaseOrderRehydrationService
{
    public function rehydrate(array $options = []): array
    {
        $sourceNames = $this->normalizeSources($options['source'] ?? []);
        $execute = (bool) ($options['execute'] ?? false);
        $limit = max(0, (int) ($options['limit'] ?? 0));
        $dateFrom = $this->normalizeDate($options['from'] ?? null, false);
        $dateTo = $this->normalizeDate($options['to'] ?? null, true);
        $createdBy = $this->resolveCreatedBy($options['created_by'] ?? null);
        $currencyId = $this->resolveRupiahCurrencyId();
        $currencyIds = DB::table('currencies')->whereNull('deleted_at')->pluck('id', 'code')
            ->mapWithKeys(fn ($id, $code) => [strtoupper(trim((string) $code)) => (int) $id])->all();

        $summary = [
            'mode' => $execute ? 'execute' : 'dry-run',
            'sources' => $sourceNames,
            'date_from' => $dateFrom?->toDateString(),
            'date_to' => $dateTo?->toDateString(),
            'limit' => $limit,
            'created_by' => $createdBy,
            'currency_id' => $currencyId,
            'rows' => [],
            'notes' => [
                'Rehidrasi purchase membuat purchase_orders dan purchase_order_items aktif dari arsip legacy tanpa men-trigger observer model karena memakai query builder.',
                'Idempotensi dijaga lewat pasangan legacy_source_name + legacy_legacy_id pada purchase_orders.',
                'Status PO dari qty terima V1: semua diterima = completed, sebagian = partially_received, belum = approved. Status bayar V1 ada di invoice/hutang, bukan di PO (V2 tidak memakai status PO paid).',
                'Qty terima V1 dicatat sebagai penerimaan barang LEGACY-GRN-* (status completed) TANPA mutasi stok & jurnal: stok sudah dari saldo awal V1. Sisa terima PO di V2 = qty PO - qty terima V1, jadi PO lama tidak bisa diterima ulang.',
            ],
        ];

        foreach ($sourceNames as $sourceName) {
            $target = $this->sourceTarget($sourceName, $options);
            $documents = $this->documentsQuery($sourceName, $dateFrom, $dateTo, $limit)->get();

            $processed = 0;
            $upserted = 0;
            $skippedSupplier = 0;
            $skippedItems = 0;
            $skippedCurrency = 0;
            $missingProducts = 0;
            $receipts = 0;
            $skippedStore = 0;
            $resolver = app(LegacyV1TargetResolver::class);

            foreach ($documents as $document) {
                $processed++;
                $supplierId = $this->resolveSupplierId($sourceName, (string) $document->party_code);

                if (! $supplierId) {
                    $skippedSupplier++;
                    continue;
                }

                $documentPayload = is_array($document->payload) ? $document->payload : [];
                // Cabang = toko V1 pembelian (purchases.store_id, atau toko pemilik purchases.location); gudang = tempat location.
                $docTarget = $target ?? $resolver->documentTarget($sourceName, $documentPayload);
                if (! $docTarget || ! $docTarget['warehouse_id']) {
                    $skippedStore++;
                    continue;
                }
                $headerFullyReceived = $this->isFullyReceivedStatus((string) ($documentPayload['purchase_status'] ?? $document->status ?? ''));

                $detailRows = LegacyTransactionArchive::query()
                    ->where('source_name', $sourceName)
                    ->where('table_name', 'purchases_detail')
                    ->where('parent_legacy_id', $document->legacy_id)
                    ->orderBy('legacy_id')
                    ->get();

                $items = [];
                $documentMissingProducts = 0;
                $missingCurrency = null;

                foreach ($detailRows as $detailRow) {
                    $productId = $this->resolveProductId($sourceName, (string) $detailRow->product_code, $docTarget['cabang_id']);
                    if (! $productId) {
                        $documentMissingProducts++;
                        continue;
                    }

                    $payload = is_array($detailRow->payload) ? $detailRow->payload : [];
                    $quantity = (float) ($detailRow->quantity ?? 0);

                    if ($quantity <= 0) {
                        continue;
                    }

                    $currencyCode = strtoupper(trim((string) ($payload['currency'] ?? ''))) ?: 'IDR';
                    $rate = $this->lineRate($currencyCode, $payload, $documentPayload);
                    if (! isset($currencyIds[$currencyCode]) || $rate === null) {
                        $missingCurrency = $currencyCode;
                        break;
                    }

                    $taxRate = round((float) ($payload['purchase_tax_value'] ?? 0), 2);
                    $taxType = TaxTypeHelper::normalize($payload['purchase_tax_type'] ?? null, $taxRate > 0 ? TaxTypeHelper::EKLUSIF : TaxTypeHelper::NONE);
                    $receivedRaw = $payload['receive_qty'] ?? null;
                    $received = ($receivedRaw === null || $receivedRaw === '') ? ($headerFullyReceived ? $quantity : 0.0) : (float) $receivedRaw;
                    $unitPrice = round((float) ($payload['price'] ?? $detailRow->unit_price ?? 0), 2);

                    $items[] = [
                        'product_id' => $productId,
                        'quantity' => $quantity,
                        'currency_id' => $currencyIds[$currencyCode],
                        'unit_price' => $unitPrice,
                        'original_unit_price' => $unitPrice,
                        'discount' => round((float) ($payload['discount_value'] ?? 0), 2),
                        'tax' => $taxType === TaxTypeHelper::NONE ? 0 : $taxRate,
                        'tipe_pajak' => $taxType,
                        '_rate' => $rate,
                        '_received' => max(0.0, min($quantity, $received)),
                        '_receive_date' => $this->filledString($payload['receive_date'] ?? null),
                    ];
                }

                if ($missingCurrency !== null) {
                    $skippedCurrency++;
                    $summary['notes'][] = "PO V1 {$document->reference_number} ({$sourceName}) dilewati: mata uang {$missingCurrency} tidak ada di master Mata Uang V2 atau kursnya 0. Solusi: tambahkan mata uang {$missingCurrency} di master Mata Uang V2 lalu jalankan ulang.";
                    continue;
                }

                $missingProducts += $documentMissingProducts;

                if ($items === []) {
                    $skippedItems++;
                    continue;
                }

                if ($execute) {
                    $receipts += $this->upsertPurchaseOrder($document, $items, $supplierId, $docTarget, $createdBy, $currencyId) ? 1 : 0;
                    $upserted++;
                }
            }

            $summary['rows'][] = [
                'source' => $sourceName,
                'target_cabang_id' => $target['cabang_id'] ?? 'per toko V1',
                'target_warehouse_id' => $target['warehouse_id'] ?? 'per tempat V1',
                'documents' => $documents->count(),
                'processed' => $processed,
                'upserted' => $upserted,
                'receipts' => $receipts,
                'skipped_missing_supplier' => $skippedSupplier,
                'skipped_unmapped_store' => $skippedStore,
                'skipped_without_items' => $skippedItems,
                'skipped_missing_currency' => $skippedCurrency,
                'missing_products' => $missingProducts,
            ];
        }

        return $summary;
    }

    private function documentsQuery(string $sourceName, ?Carbon $dateFrom, ?Carbon $dateTo, int $limit)
    {
        $query = LegacyTransactionArchive::query()
            ->where('source_name', $sourceName)
            ->where('table_name', 'purchases')
            ->where('row_kind', 'document')
            ->orderBy('document_date')
            ->orderBy('legacy_id');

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

    /** @return bool true bila penerimaan legacy (LEGACY-GRN) ditulis */
    private function upsertPurchaseOrder(LegacyTransactionArchive $document, array $items, int $supplierId, array $target, int $createdBy, int $rupiahCurrencyId): bool
    {
        $payload = is_array($document->payload) ? $document->payload : [];
        $documentDate = $document->document_date ? Carbon::parse($document->document_date) : now();
        $deliveryDate = $this->normalizeDate($payload['delivery_date'] ?? null, true) ?: $documentDate;
        $status = $this->mapStatus((string) ($payload['purchase_status'] ?? $document->status ?? ''), $items);
        $receiveDates = array_filter(array_column($items, '_receive_date'));
        $receiptDate = $receiveDates !== [] ? Carbon::parse(max($receiveDates)) : $deliveryDate;
        $totalReceived = array_sum(array_column($items, '_received'));
        $tempoHutang = (int) (DB::table('suppliers')->where('id', $supplierId)->value('tempo_hutang') ?? 0);
        $now = now();
        $target['warehouse_id'] = ($target['places'] ?? [])[LegacyV1TargetResolver::placeKey($payload['location'] ?? '', $payload['location_id'] ?? 0)] ?? $target['warehouse_id'];

        return DB::transaction(function () use ($document, $items, $supplierId, $target, $createdBy, $rupiahCurrencyId, $documentDate, $deliveryDate, $tempoHutang, $status, $payload, $receiptDate, $totalReceived, $now) {
            $existingId = DB::table('purchase_orders')
                ->where('legacy_source_name', $document->source_name)
                ->where('legacy_legacy_id', $document->legacy_id)
                ->value('id');

            $purchaseOrderData = [
                'supplier_id' => $supplierId,
                'po_number' => $this->legacyPoNumber($document->source_name, (int) $document->legacy_id),
                'order_date' => $documentDate,
                'status' => $status,
                'expected_date' => $deliveryDate,
                'total_amount' => round((float) ($document->amount ?? 0), 2),
                'is_asset' => 0,
                'warehouse_id' => $target['warehouse_id'],
                'tempo_hutang' => $tempoHutang,
                'note' => $this->filledString($payload['description'] ?? null) ?: $this->filledString($payload['retur_description'] ?? null),
                'created_by' => $createdBy,
                'date_approved' => $status === 'closed' ? null : $documentDate,
                'approved_by' => $status === 'closed' ? null : $createdBy,
                'completed_at' => $status === 'completed' ? $receiptDate : null,
                'completed_by' => $status === 'completed' ? $createdBy : null,
                'is_import' => 0,
                'cabang_id' => $target['cabang_id'],
                'legacy_source_name' => $document->source_name,
                'legacy_legacy_id' => (int) $document->legacy_id,
                'legacy_reference_number' => $document->reference_number,
                'updated_at' => $now,
            ];

            if ($existingId) {
                DB::table('purchase_orders')->where('id', $existingId)->update($purchaseOrderData);
                $purchaseOrderId = (int) $existingId;
            } else {
                $purchaseOrderId = (int) DB::table('purchase_orders')->insertGetId(array_merge($purchaseOrderData, [
                    'created_at' => $documentDate,
                ]));
            }

            DB::table('purchase_order_items')->where('purchase_order_id', $purchaseOrderId)->delete();
            DB::table('purchase_order_currencies')->where('purchase_order_id', $purchaseOrderId)->delete();

            $receiptItems = [];
            $currencyRates = [];
            foreach ($items as $item) {
                $itemId = (int) DB::table('purchase_order_items')->insertGetId(array_merge(
                    array_diff_key($item, array_flip(['_rate', '_received', '_receive_date'])),
                    ['purchase_order_id' => $purchaseOrderId, 'created_at' => $documentDate, 'updated_at' => $now, 'deleted_at' => null]
                ));
                $currencyRates[$item['currency_id']] ??= $item['_rate'];
                if ($item['_received'] > 0) {
                    $receiptItems[] = [
                        'purchase_order_item_id' => $itemId,
                        'product_id' => $item['product_id'],
                        'qty_received' => $item['_received'],
                        'qty_accepted' => $item['_received'],
                        'qty_rejected' => 0,
                        'warehouse_id' => $target['warehouse_id'],
                        'status' => 'completed',
                        'created_at' => $receiptDate,
                        'updated_at' => $now,
                    ];
                }
            }

            foreach ($currencyRates as $currencyId => $rate) {
                DB::table('purchase_order_currencies')->insert([
                    'purchase_order_id' => $purchaseOrderId, 'currency_id' => $currencyId, 'nominal' => $rate,
                    'created_at' => $documentDate, 'updated_at' => $now,
                ]);
            }

            // Penerimaan V1 → purchase_receipts (dibaca V2 untuk sisa terima PO). Tanpa stok & jurnal: stok dari saldo awal V1.
            $receiptNumber = $this->legacyReceiptNumber($document->source_name, (int) $document->legacy_id);
            $receiptId = DB::table('purchase_receipts')->where('receipt_number', $receiptNumber)->value('id');
            if ($receiptId) {
                DB::table('purchase_receipt_items')->where('purchase_receipt_id', $receiptId)->delete();
            }

            if ($totalReceived <= 0) {
                if ($receiptId) {
                    DB::table('purchase_receipts')->where('id', $receiptId)->delete();
                }

                return false;
            }

            $receiptData = [
                'purchase_order_id' => $purchaseOrderId,
                'receipt_date' => $receiptDate,
                'received_by' => $createdBy,
                'notes' => 'Penerimaan V1 ' . ($document->reference_number ?? '') . ' (migrasi). Stok dari saldo awal V1: tanpa mutasi stok dan jurnal.',
                'currency_id' => count($currencyRates) === 1 ? (int) array_key_first($currencyRates) : $rupiahCurrencyId,
                'status' => 'completed',
                'cabang_id' => $target['cabang_id'],
                'updated_at' => $now,
            ];
            if ($receiptId) {
                DB::table('purchase_receipts')->where('id', $receiptId)->update($receiptData);
            } else {
                $receiptId = (int) DB::table('purchase_receipts')->insertGetId($receiptData + ['receipt_number' => $receiptNumber, 'created_at' => $receiptDate]);
            }

            DB::table('purchase_receipt_items')->insert(array_map(fn (array $row) => $row + ['purchase_receipt_id' => $receiptId], $receiptItems));

            return true;
        });
    }

    private function resolveSupplierId(string $sourceName, string $partyCode): ?int
    {
        if ($partyCode === '') {
            return null;
        }

        $candidates = $sourceName === 'inventory_cab'
            ? ['CAB-' . $partyCode, $partyCode]
            : [$partyCode];

        return $this->resolveByCodes('suppliers', 'code', $candidates);
    }

    private function resolveProductId(string $sourceName, string $productCode, int $targetCabangId): ?int
    {
        $productCode = trim($productCode);

        if ($productCode === '') {
            return null;
        }

        $candidates = $sourceName === 'inventory_cab'
            ? ['CAB-' . $productCode, $productCode]
            : [$productCode];

        $candidates = array_values(array_unique(array_merge(
            $candidates,
            array_map(static fn (string $candidate) => strtolower($candidate), $candidates)
        )));

        $products = DB::table('products')
            ->whereNull('deleted_at')
            ->whereIn('sku', $candidates)
            ->orderByRaw('CASE WHEN cabang_id = ? THEN 0 ELSE 1 END', [$targetCabangId])
            ->get(['id', 'sku']);

        foreach ($candidates as $candidate) {
            $match = $products->first(function ($row) use ($candidate) {
                return strtolower((string) $row->sku) === strtolower($candidate);
            });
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

        $normalizedCandidates = array_values(array_unique(array_merge(
            $candidates,
            array_map(static fn (string $candidate) => strtolower($candidate), $candidates)
        )));

        $rows = DB::table($table)
            ->whereNull('deleted_at')
            ->whereIn($column, $normalizedCandidates)
            ->get(['id', $column]);

        foreach ($normalizedCandidates as $candidate) {
            $match = $rows->first(function ($row) use ($column, $candidate) {
                return strtolower((string) $row->{$column}) === strtolower($candidate);
            });
            if ($match) {
                return (int) $match->id;
            }
        }

        return null;
    }

    private function legacyPoNumber(string $sourceName, int $legacyId): string
    {
        $prefix = $sourceName === 'inventory_cab' ? 'CAB' : 'INV';

        return sprintf('LEGACY-PO-%s-%08d', $prefix, $legacyId);
    }

    public static function legacyReceiptNumber(string $sourceName, int $legacyId): string
    {
        return sprintf('LEGACY-GRN-%s-%08d', $sourceName === 'inventory_cab' ? 'CAB' : 'INV', $legacyId);
    }

    /** Status PO dari qty terima per baris (kebenaran V1); status teks V1 hanya untuk batal. */
    private function mapStatus(string $purchaseStatus, array $items): string
    {
        $status = strtolower(trim($purchaseStatus));
        if (str_contains($status, 'batal') || str_contains($status, 'cancel') || str_contains($status, 'tolak')) {
            return 'closed';
        }

        $ordered = array_sum(array_column($items, 'quantity'));
        $received = array_sum(array_column($items, '_received'));

        return match (true) {
            $ordered > 0 && $received >= $ordered => 'completed',
            $received > 0 => 'partially_received',
            default => 'approved',
        };
    }

    /** 'Sudah Diterima Semua' (bukan 'Belum ...' / '... Sebagian'). */
    private function isFullyReceivedStatus(string $purchaseStatus): bool
    {
        $status = strtolower(trim($purchaseStatus));

        return str_contains($status, 'diterima semua') && ! str_contains($status, 'belum');
    }

    /** Kurs baris ke IDR: currency_value baris, lalu kurs header V1 ({kode}_value); IDR = 1. Null = kurs tidak diketahui. */
    private function lineRate(string $currencyCode, array $line, array $header): ?float
    {
        if ($currencyCode === 'IDR') {
            return 1.0;
        }
        $rate = (float) ($line['currency_value'] ?? 0);
        if ($rate <= 0) {
            $rate = (float) ($header[strtolower($currencyCode) . '_value'] ?? 0);
        }

        return $rate > 0 ? $rate : null;
    }

    private function normalizeSources(array $sourceNames): array
    {
        $sourceNames = array_values(array_filter(array_map('trim', $sourceNames)));

        if ($sourceNames === []) {
            return ['inventory', 'inventory_cab'];
        }

        foreach ($sourceNames as $sourceName) {
            if (! in_array($sourceName, ['inventory', 'inventory_cab'], true)) {
                throw new InvalidArgumentException('Source rehidrasi purchase harus inventory atau inventory_cab.');
            }
        }

        return array_values(array_unique($sourceNames));
    }

    /** Opsi command --inventory[-cab]-cabang-id + -warehouse-id menimpa target semua dokumen; null = per toko/tempat V1 dokumen (documentTarget). */
    private function sourceTarget(string $sourceName, array $options): ?array
    {
        $prefix = $sourceName === 'inventory_cab' ? 'inventory_cab_' : 'inventory_';
        $cabangId = (int) ($options[$prefix . 'cabang_id'] ?? 0);
        $warehouseId = (int) ($options[$prefix . 'warehouse_id'] ?? 0);
        if ($cabangId <= 0 || $warehouseId <= 0) {
            return null;
        }

        // Gudang per tempat V1 (purchases.location + location_id); tempat tanpa gudang V2 memakai gudang opsi.
        return ['cabang_id' => $cabangId, 'warehouse_id' => $warehouseId,
            'places' => app(LegacyV1TargetResolver::class)->placeWarehouses($sourceName, $warehouseId)];
    }

    private function resolveCreatedBy(mixed $createdBy): int
    {
        if ($createdBy !== null && $createdBy !== '') {
            return (int) $createdBy;
        }

        return (int) DB::table('users')->orderBy('id')->value('id');
    }

    private function resolveRupiahCurrencyId(): int
    {
        $id = Currency::withoutGlobalScopes()->where('name', 'Rupiah')->value('id')
            ?? Currency::withoutGlobalScopes()->where('code', 'IDR')->value('id')
            ?? Currency::withoutGlobalScopes()->orderBy('id')->value('id');

        if ($id) {
            return (int) $id;
        }

        return (int) DB::table('currencies')->insertGetId([
            'name' => 'Rupiah',
            'symbol' => 'Rp',
            'code' => 'IDR',
            'to_rupiah' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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