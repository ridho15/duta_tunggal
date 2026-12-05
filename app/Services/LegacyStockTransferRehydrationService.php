<?php

namespace App\Services;

use App\Models\LegacyTransactionArchive;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Rehidrasi stock transfer dari legacy mutations ke ERP stock_transfers.
 *
 * Catatan: Stock transfer diimpor sebagai referensi historis saja.
 * Current stock levels sudah benar dari opening stock import — service ini
 * TIDAK mengubah inventory_stocks, hanya membuat rekam jejak mutasi di ERP.
 */
class LegacyStockTransferRehydrationService
{
    private array $productMap = []; // SKU (huruf besar) → ERP product_id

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
        $inventoryWarehouseId    = (int) ($options['inventory_warehouse_id'] ?? 2);
        $inventoryCabWarehouseId = (int) ($options['inventory_cab_warehouse_id'] ?? 3);

        $summary = [
            'mode'      => $execute ? 'execute' : 'dry-run',
            'sources'   => $sourceNames,
            'date_from' => $dateFrom?->toDateString(),
            'date_to'   => $dateTo?->toDateString(),
            'limit'     => $limit,
            'rows'      => [],
            'notes'     => [
                'Stock transfer diimpor sebagai referensi historis saja — tidak mengubah inventory_stocks.',
                'Idempotensi: skip jika transfer_number LEGACY-MT-{source}-{legacy_id} sudah ada.',
                'Tempat asal/tujuan V1 (place_type + id) dipetakan ke gudang ERP hanya bila itu tempat stok sumber tersebut; mutasi ke/dari tempat lain dilewati (tidak dipaksa ke satu gudang).',
                'Hanya mutasi yang sudah diterima semua (Completed, qty = qty diterima) atau batal (Cancelled) yang dibuat; mutasi V1 yang masih berjalan dilewati karena stok V1 saat ini sudah mencerminkannya — selesaikan manual di V2 bila barangnya masih di jalan.',
            ],
        ];

        $this->preloadProductMap();
        $inventory = app(LegacyInventoryMigrationService::class);

        foreach ($sourceNames as $sourceName) {
            $warehouseId = $sourceName === 'inventory_cab' ? $inventoryCabWarehouseId : $inventoryWarehouseId;
            $place = $this->sourcePlace($inventory, $sourceName);
            $placeWarehouse = $place ? [$this->placeKey($place['type'], $place['id']) => $warehouseId] : [];

            $totalDocuments = $this->documentsQuery($sourceName, $dateFrom, $dateTo, 0)->count();
            if ($limit > 0) {
                $totalDocuments = min($totalDocuments, $limit);
            }

            $processed = 0;
            $transfersCreated    = 0;
            $skippedDuplicate    = 0;
            $skippedMissingItems = 0;
            $skipped = ['place' => 0, 'in_progress' => 0, 'line_qty' => 0, 'line_product' => 0];

            $this->documentsQuery($sourceName, $dateFrom, $dateTo, 0)
                ->chunkById($chunkSize, function ($documents) use (
                    $sourceName, $placeWarehouse, $execute, $limit, $onProgress,
                    &$processed, &$transfersCreated, &$skippedDuplicate, &$skippedMissingItems, &$skipped
                ) {
                    $stopRequested = false;

                    // Batch-load detail rows for this chunk
                    $docIds = $documents->pluck('legacy_id')->all();
                    $detailsByParent = LegacyTransactionArchive::query()
                        ->where('source_name', $sourceName)
                        ->where('table_name', 'mutations_detail')
                        ->whereIn('parent_legacy_id', $docIds)
                        ->orderBy('id')
                        ->get()
                        ->groupBy('parent_legacy_id');

                    foreach ($documents as $document) {
                        if ($limit > 0 && $processed >= $limit) {
                            $stopRequested = true;
                            break;
                        }

                        $processed++;

                        $payload = is_array($document->payload) ? $document->payload : [];
                        $transferNumber = 'LEGACY-MT-' . $sourceName . '-' . (int) $document->legacy_id;

                        // Idempotency
                        $existingId = DB::table('stock_transfers')
                            ->where('transfer_number', $transferNumber)
                            ->value('id');

                        if ($existingId) {
                            $skippedDuplicate++;
                            if ($onProgress) {
                                ($onProgress)($processed);
                            }
                            continue;
                        }

                        $fromWarehouseId = $placeWarehouse[$this->placeKey($payload['origin_place'] ?? '', $payload['origin_id'] ?? '')] ?? null;
                        $toWarehouseId = $placeWarehouse[$this->placeKey($payload['dest_place'] ?? '', $payload['dest_id'] ?? '')] ?? null;
                        if (! $fromWarehouseId || ! $toWarehouseId) {
                            $skipped['place']++;
                            if ($onProgress) {
                                ($onProgress)($processed);
                            }
                            continue;
                        }

                        $status = $this->mapStatus((string) ($payload['origin_status'] ?? ''), (string) ($payload['dest_status'] ?? ''));
                        if (! $status) {
                            $skipped['in_progress']++;
                            if ($onProgress) {
                                ($onProgress)($processed);
                            }
                            continue;
                        }

                        $details = $detailsByParent->get((string) $document->legacy_id, collect());
                        $items = [];

                        foreach ($details as $detail) {
                            $dp = is_array($detail->payload) ? $detail->payload : [];
                            $productId = $this->productMap[$this->skuKey($detail->product_code ?? '')] ?? null;
                            if (! $productId) {
                                $skipped['line_product']++;
                                continue;
                            }

                            // Selesai: yang benar-benar diterima; batal: qty yang diminta. Tidak ada qty karangan.
                            $qty = (int) ($status === 'Completed' ? ($dp['qty_receive'] ?? 0) : ($dp['qty'] ?? 0));
                            if ($qty <= 0) {
                                $skipped['line_qty']++;
                                continue;
                            }

                            $items[] = [
                                'product_id'        => $productId,
                                'quantity'          => $qty,
                                'from_warehouse_id' => $fromWarehouseId,
                                'from_rak_id'       => null,
                                'to_warehouse_id'   => $toWarehouseId,
                                'to_rak_id'         => null,
                            ];
                        }

                        if ($items === []) {
                            $skippedMissingItems++;
                            if ($onProgress) {
                                ($onProgress)($processed);
                            }
                            continue;
                        }

                        if ($execute) {
                            $transferDate = $document->document_date
                                ? Carbon::parse($document->document_date)
                                : now();
                            $now = now();
                            $notes = sprintf(
                                'Mutasi V1 %s: %s #%s → %s #%s, status asal "%s", tujuan "%s".',
                                $document->document_number ?? $payload['mutation_no'] ?? $document->legacy_id,
                                $payload['origin_place'] ?? '-', $payload['origin_id'] ?? '-',
                                $payload['dest_place'] ?? '-', $payload['dest_id'] ?? '-',
                                $payload['origin_status'] ?? '-', $payload['dest_status'] ?? '-',
                            );

                            // Hanya rekam jejak: ditulis lewat DB::table (tanpa observer), inventory_stocks tidak berubah.
                            DB::transaction(function () use ($transferNumber, $fromWarehouseId, $toWarehouseId, $transferDate, $status, $notes, $now, $items): void {
                                $transferId = (int) DB::table('stock_transfers')->insertGetId([
                                    'transfer_number'   => $transferNumber,
                                    'from_warehouse_id' => $fromWarehouseId,
                                    'to_warehouse_id'   => $toWarehouseId,
                                    'transfer_date'     => $transferDate,
                                    'status'            => $status,
                                    'notes'             => mb_substr($notes, 0, 500),
                                    'created_at'        => $transferDate,
                                    'updated_at'        => $now,
                                ]);

                                DB::table('stock_transfer_items')->insert(array_map(fn (array $item) => array_merge($item, [
                                    'stock_transfer_id' => $transferId,
                                    'created_at'        => $transferDate,
                                    'updated_at'        => $now,
                                ]), $items));
                            });
                        }

                        $transfersCreated++;

                        if ($onProgress) {
                            ($onProgress)($processed);
                        }
                    }

                    return ! $stopRequested;
                });

            if (array_sum($skipped) > 0) {
                $summary['notes'][] = "{$sourceName}: dilewati {$skipped['place']} dokumen tempat V1 tidak terpetakan, {$skipped['in_progress']} dokumen belum selesai/bukan batal, "
                    . "{$skipped['line_qty']} baris qty ≤ 0, {$skipped['line_product']} baris produk tidak ditemukan di V2. Data aslinya tetap di arsip legacy.";
            }

            $summary['rows'][] = [
                'source'              => $sourceName,
                'warehouse_id'        => $warehouseId,
                'documents'           => $totalDocuments,
                'processed'           => $processed,
                'transfers_created'   => $transfersCreated,
                'skipped_duplicate'   => $skippedDuplicate,
                'skipped_no_items'    => $skippedMissingItems,
            ];
        }

        return $summary;
    }

    // ─── Private Helpers ────────────────────────────────────────────────────────

    private function preloadProductMap(): void
    {
        // Kunci SKU tidak membedakan huruf besar/kecil, sama dengan indeks unik products.sku dan import master data.
        $this->productMap = DB::table('products')->whereNull('deleted_at')->pluck('id', 'sku')
            ->mapWithKeys(fn ($id, $sku) => [$this->skuKey($sku) => (int) $id])
            ->all();
    }

    private function skuKey(mixed $sku): string
    {
        return mb_strtoupper(trim((string) $sku));
    }

    private function placeKey(mixed $type, mixed $id): string
    {
        return strtolower(trim((string) $type)) . '#' . (int) $id;
    }

    private function sourcePlace(LegacyInventoryMigrationService $inventory, string $sourceName): ?array
    {
        try {
            return $inventory->stockPlace($sourceName);
        } catch (InvalidArgumentException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException(
                "Tempat stok V1 {$sourceName} tidak bisa dibaca: {$exception->getMessage()}. "
                . 'Solusi: muat database V1 (inventory / inventory_cab) di server MySQL yang sama lalu ulangi.'
            );
        }
    }

    /** Status V1 (teks bebas, mis. "Sudah Diterima Semua"/"Batal") → status V2 yang tidak memicu pergerakan stok lagi. */
    private function mapStatus(string $originStatus, string $destStatus): ?string
    {
        $origin = mb_strtolower($originStatus);
        $dest = mb_strtolower($destStatus);

        if (str_contains($origin, 'batal') || str_contains($dest, 'batal')) {
            return 'Cancelled';
        }

        if (str_contains($dest, 'diterima') && ! str_contains($dest, 'belum') && ! str_contains($dest, 'sebagian')) {
            return 'Completed';
        }

        return null;
    }

    private function documentsQuery(string $sourceName, ?Carbon $dateFrom, ?Carbon $dateTo, int $limit)
    {
        $query = LegacyTransactionArchive::query()
            ->where('source_name', $sourceName)
            ->where('table_name', 'mutations')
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
