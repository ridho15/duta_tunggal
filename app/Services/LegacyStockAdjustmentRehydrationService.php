<?php

namespace App\Services;

use App\Models\LegacyTransactionArchive;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Rehidrasi stock adjustment dari legacy stock_adjustment ke ERP stock_adjustments.
 *
 * Catatan: Adjustment diimpor sebagai referensi historis saja.
 * Current stock levels sudah benar dari opening stock import — service ini
 * TIDAK mengubah inventory_stocks, hanya membuat rekam jejak di ERP.
 *
 * Setiap baris legacy adjustment (1 produk) → 1 dokumen ERP stock_adjustment dengan 1 item.
 */
class LegacyStockAdjustmentRehydrationService
{
    private array $productMap = []; // SKU (huruf besar) → ERP product_id

    public function rehydrate(array $options = []): array
    {
        $sourceNames  = $this->normalizeSources($options['source'] ?? []);
        $execute      = (bool) ($options['execute'] ?? false);
        $limit        = max(0, (int) ($options['limit'] ?? 0));
        $chunkSize    = max(100, (int) ($options['chunk_size'] ?? 1000));
        $dateFrom     = $this->normalizeDate($options['from'] ?? null, false);
        $dateTo       = $this->normalizeDate($options['to'] ?? null, true);
        $createdBy    = $this->resolveCreatedBy($options['created_by'] ?? null);
        $onProgress   = $options['on_progress'] ?? null;
        $inventoryWarehouseId    = (int) ($options['inventory_warehouse_id'] ?? 0) ?: null;
        $inventoryCabWarehouseId = (int) ($options['inventory_cab_warehouse_id'] ?? 0) ?: null;

        $summary = [
            'mode'      => $execute ? 'execute' : 'dry-run',
            'sources'   => $sourceNames,
            'date_from' => $dateFrom?->toDateString(),
            'date_to'   => $dateTo?->toDateString(),
            'limit'     => $limit,
            'rows'      => [],
            'notes'     => [
                'Stock adjustment diimpor sebagai referensi historis — tidak mengubah inventory_stocks.',
                'Idempotensi: skip jika adjustment_number LEGACY-SA-{source}-{legacy_id} sudah ada.',
                'Setiap baris legacy (1 produk) menjadi 1 dokumen stock_adjustment ERP dengan 1 item.',
            ],
        ];

        $this->preloadProductMap();

        foreach ($sourceNames as $sourceName) {
            $placeWarehouse = $this->placeWarehouses($sourceName, $sourceName === 'inventory_cab' ? $inventoryCabWarehouseId : $inventoryWarehouseId);
            $warehouseId = implode(', ', array_unique($placeWarehouse));
            $skippedPlace = 0;

            $totalDocuments = $this->adjustmentQuery($sourceName, $dateFrom, $dateTo, 0)->count();
            if ($limit > 0) {
                $totalDocuments = min($totalDocuments, $limit);
            }

            $processed = 0;
            $created         = 0;
            $skippedDuplicate = 0;
            $skippedNoProduct = 0;

            $this->adjustmentQuery($sourceName, $dateFrom, $dateTo, 0)
                ->chunkById($chunkSize, function ($rows) use (
                    $sourceName, $placeWarehouse, $execute, $createdBy, $limit, $onProgress,
                    &$processed, &$created, &$skippedDuplicate, &$skippedNoProduct, &$skippedPlace
                ) {
                    $stopRequested = false;

                    foreach ($rows as $row) {
                        if ($limit > 0 && $processed >= $limit) {
                            $stopRequested = true;
                            break;
                        }

                        $processed++;

                        $payload = is_array($row->payload) ? $row->payload : [];
                        $adjNumber = 'LEGACY-SA-' . $sourceName . '-' . (int) $row->legacy_id;

                        // Idempotency
                        $existingId = DB::table('stock_adjustments')
                            ->where('adjustment_number', $adjNumber)
                            ->value('id');

                        if ($existingId) {
                            $skippedDuplicate++;
                            if ($onProgress) {
                                ($onProgress)($processed);
                            }
                            continue;
                        }

                        // Penyesuaian masuk ke gudang V2 tempat V1-nya; tempat tanpa gudang V2 tidak dipaksa ke gudang lain.
                        $warehouseId = $placeWarehouse[LegacyV1TargetResolver::placeKey($payload['place_type'] ?? '', $payload['place_id'] ?? 0)] ?? null;
                        if (! $warehouseId) {
                            $skippedPlace++;
                            if ($onProgress) {
                                ($onProgress)($processed);
                            }
                            continue;
                        }

                        $productId = $this->resolveProduct($sourceName, (string) ($row->product_code ?? ''));

                        if (! $productId) {
                            $skippedNoProduct++;
                            if ($onProgress) {
                                ($onProgress)($processed);
                            }
                            continue;
                        }

                        $oldQty  = (float) ($payload['old_qty'] ?? 0);
                        $newQty  = (float) ($payload['new_qty'] ?? 0);
                        $diffQty = $newQty - $oldQty;
                        $adjType = $diffQty >= 0 ? 'increase' : 'decrease';

                        $adjDate = $this->parseDate($payload['created_date'] ?? null)
                            ?? Carbon::parse($row->document_date ?? now());

                        if ($execute) {
                            $now = now();

                            // Hanya rekam jejak: ditulis lewat DB::table (tanpa observer), inventory_stocks tidak berubah.
                            DB::transaction(function () use ($adjNumber, $adjDate, $warehouseId, $adjType, $payload, $sourceName, $row, $createdBy, $now, $productId, $oldQty, $newQty, $diffQty): void {
                                $adjId = (int) DB::table('stock_adjustments')->insertGetId([
                                    'adjustment_number' => $adjNumber,
                                    'adjustment_date'   => $adjDate->toDateString(),
                                    'warehouse_id'      => $warehouseId,
                                    'adjustment_type'   => $adjType,
                                    'reason'            => $payload['description'] ?? 'Legacy stock adjustment',
                                    'notes'             => 'Migrated from ' . $sourceName . ' (legacy ID: ' . $row->legacy_id . ')',
                                    'status'            => 'approved',
                                    'created_by'        => $createdBy,
                                    'approved_by'       => $createdBy,
                                    'approved_at'       => $adjDate,
                                    'created_at'        => $adjDate,
                                    'updated_at'        => $now,
                                ]);

                                DB::table('stock_adjustment_items')->insert([
                                    'stock_adjustment_id' => $adjId,
                                    'product_id'          => $productId,
                                    'rak_id'              => null,
                                    'current_qty'         => round($oldQty, 2),
                                    'adjusted_qty'        => round($newQty, 2),
                                    'difference_qty'      => round($diffQty, 2),   // V2: negatif untuk pengurangan (StockAdjustmentService)
                                    'unit_cost'           => 0,
                                    'difference_value'    => 0,
                                    'notes'               => null,
                                    'created_at'          => $adjDate,
                                    'updated_at'          => $now,
                                ]);
                            });
                        }

                        $created++;

                        if ($onProgress) {
                            ($onProgress)($processed);
                        }
                    }

                    return ! $stopRequested;
                });

            if ($skippedPlace > 0) {
                $summary['notes'][] = "{$sourceName}: {$skippedPlace} penyesuaian dilewati karena tempat V1-nya tidak terpetakan ke gudang ERP. Data aslinya tetap di arsip legacy.";
            }

            $summary['rows'][] = [
                'source'           => $sourceName,
                'warehouse_id'     => $warehouseId,
                'documents'        => $totalDocuments,
                'processed'        => $processed,
                'created'          => $created,
                'skipped_duplicate' => $skippedDuplicate,
                'skipped_no_product' => $skippedNoProduct,
            ];
        }

        return $summary;
    }

    // ─── Private Helpers ────────────────────────────────────────────────────────

    private function preloadProductMap(): void
    {
        // Kunci SKU tidak membedakan huruf besar/kecil, sama dengan indeks unik products.sku dan import master data.
        $this->productMap = DB::table('products')->whereNull('deleted_at')->pluck('id', 'sku')
            ->mapWithKeys(fn ($id, $sku) => [mb_strtoupper(trim((string) $sku)) => (int) $id])
            ->all();
    }

    private function resolveProduct(string $sourceName, string $productCode): ?int
    {
        $code = mb_strtoupper(trim($productCode));
        if ($code === '') {
            return null;
        }

        // 'CAB-' hanya untuk data lama yang diimpor dengan --key-prefix=CAB-.
        $candidates = $sourceName === 'inventory_cab' ? [$code, 'CAB-' . $code] : [$code];
        foreach ($candidates as $candidate) {
            if (isset($this->productMap[$candidate])) {
                return $this->productMap[$candidate];
            }
        }

        return null;
    }

    /** @return array<string, int> tempat V1 → gudang V2 (LegacyV1TargetResolver); $storeWarehouseId menimpa gudang tempat toko. */
    private function placeWarehouses(string $sourceName, ?int $storeWarehouseId): array
    {
        try {
            return app(LegacyV1TargetResolver::class)->placeWarehouses($sourceName, $storeWarehouseId);
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException(
                "Tempat stok V1 {$sourceName} tidak bisa dibaca: {$exception->getMessage()}. "
                . 'Solusi: muat database V1 (inventory / inventory_cab) di server MySQL yang sama lalu ulangi.'
            );
        }
    }

    private function adjustmentQuery(string $sourceName, ?Carbon $dateFrom, ?Carbon $dateTo, int $limit)
    {
        $query = LegacyTransactionArchive::query()
            ->where('source_name', $sourceName)
            ->where('table_name', 'stock_adjustment')
            ->where('row_kind', 'adjustment')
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
