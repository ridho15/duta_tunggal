<?php

namespace App\Services\Reports;

use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\StockAdjustmentItem;
use App\Models\StockMovement;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class InventoryReportService
{
    public const ADJUSTMENT_TYPES = ['adjustment_in', 'adjustment_out'];

    /** @var array<string, StockMovement|null> Movement terakhir per produk:gudang:rak (view aging memanggilnya 3x per baris). */
    private array $lastMovements = [];

    public function stockQuery(array $filters = []): Builder
    {
        return InventoryStock::query()
            ->when($filters['warehouse_id'] ?? null, fn ($query, $warehouseId) => $query->where('warehouse_id', $warehouseId))
            ->when($filters['product_id'] ?? null, fn ($query, $productId) => $query->where('product_id', $productId))
            ->with(['product', 'warehouse', 'rak'])
            ->orderBy('warehouse_id')
            ->orderBy('product_id');
    }

    public function movementQuery(array $filters = []): Builder
    {
        return StockMovement::query()
            ->when($filters['start_date'] ?? null, fn ($query, $startDate) => $query->whereDate('date', '>=', $startDate))
            ->when($filters['end_date'] ?? null, fn ($query, $endDate) => $query->whereDate('date', '<=', $endDate))
            ->when($filters['warehouse_id'] ?? null, fn ($query, $warehouseId) => $query->where('warehouse_id', $warehouseId))
            ->when($filters['product_id'] ?? null, fn ($query, $productId) => $query->where('product_id', $productId))
            // Penyesuaian stok punya tab sendiri (Ko Handy 10 Des 2026); ikut di Mutasi hanya bila diminta.
            ->when(empty($filters['include_adjustment']), fn ($query) => $query->whereNotIn('type', self::ADJUSTMENT_TYPES))
            ->with(['product', 'warehouse', 'rak'])
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc');
    }

    /** Baris barang penyesuaian stok yang sudah disetujui (yang benar-benar mengubah stok), terbaru dulu. */
    public function adjustmentQuery(array $filters = []): Builder
    {
        return StockAdjustmentItem::query()
            ->select('stock_adjustment_items.*')
            ->join('stock_adjustments', 'stock_adjustments.id', '=', 'stock_adjustment_items.stock_adjustment_id')
            ->whereNull('stock_adjustments.deleted_at')
            ->where('stock_adjustments.status', 'approved')
            ->when($filters['start_date'] ?? null, fn ($q, $d) => $q->whereDate('stock_adjustments.adjustment_date', '>=', $d))
            ->when($filters['end_date'] ?? null, fn ($q, $d) => $q->whereDate('stock_adjustments.adjustment_date', '<=', $d))
            ->when($filters['warehouse_id'] ?? null, fn ($q, $id) => $q->where('stock_adjustments.warehouse_id', $id))
            ->when($filters['product_id'] ?? null, fn ($q, $id) => $q->where('stock_adjustment_items.product_id', $id))
            ->with(['product', 'rak', 'stockAdjustment.warehouse', 'stockAdjustment.creator'])
            ->orderByDesc('stock_adjustments.adjustment_date')
            ->orderByDesc('stock_adjustment_items.id');
    }

    public function adjustmentRows(array $filters = []): Collection
    {
        return $this->adjustmentQuery($filters)->get()->map(fn (StockAdjustmentItem $item) => [
            'Tanggal' => optional($item->stockAdjustment->adjustment_date)->format('Y-m-d') ?? (string) $item->stockAdjustment->adjustment_date,
            'No. Penyesuaian' => $item->stockAdjustment->adjustment_number,
            'Gudang' => $item->stockAdjustment->warehouse->name ?? '-',
            'Kode Produk' => $item->product->sku ?? '-',
            'Nama Produk' => $item->product->name ?? '-',
            'Rak' => $item->rak->name ?? '-',
            'Qty Sebelum' => (float) $item->current_qty,
            'Qty Sesudah' => (float) $item->adjusted_qty,
            'Selisih' => (float) $item->difference_qty,
            'Nilai Selisih' => (float) $item->difference_value,
            'Alasan' => $item->stockAdjustment->reason ?? '-',
            'Keterangan' => trim(($item->stockAdjustment->notes ?? '') . ($item->notes ? ' / ' . $item->notes : ''), ' /') ?: '-',
            'Dibuat Oleh' => $item->stockAdjustment->creator->name ?? '-',
        ]);
    }

    public function agingQuery(array $filters = []): Builder
    {
        return $this->stockQuery($filters);
    }

    public function stockRows(array $filters = []): Collection
    {
        return $this->withoutEmptyRaklessDuplicates($this->stockQuery($filters)->get())
            ->map(function (InventoryStock $stock) {
                $qtyOnHand = $this->qtyOnHand($stock);

                return [
                    'Gudang' => $stock->warehouse->name ?? '-',
                    'Kode Produk' => $stock->product->code ?? $stock->product->sku ?? '-',
                    'Nama Produk' => $stock->product->name ?? '-',
                    'Rak' => $stock->rak->name ?? '-',
                    'Qty Fisik' => $stock->qty_available,
                    'Qty Reserved' => $stock->qty_reserved,
                    'Qty Minimum' => $stock->qty_min,
                    'Qty Tersedia Bebas' => $qtyOnHand,
                    'Status' => $this->stockStatus($qtyOnHand, (float) ($stock->qty_min ?? 0)),
                ];
            });
    }

    /**
     * Baris stok tanpa rak yang kosong dibuang bila produk itu punya baris ber-rak di gudang yang sama (sisa sebelum stok
     * dipindah ke rak). Pasangan produk:gudang ber-rak diambil sekali, bukan satu kueri exists per baris.
     */
    private function withoutEmptyRaklessDuplicates(Collection $stocks): Collection
    {
        $candidates = $stocks->filter(fn (InventoryStock $stock) => $stock->rak_id === null
            && (float) ($stock->qty_available ?? 0) === 0.0 && (float) ($stock->qty_reserved ?? 0) === 0.0);
        if ($candidates->isEmpty()) {
            return $stocks->values();
        }

        $withRak = [];
        foreach ($candidates->pluck('product_id')->unique()->chunk(1000) as $productIds) {
            InventoryStock::query()->whereIn('product_id', $productIds->values())->whereNotNull('rak_id')
                ->distinct()->get(['product_id', 'warehouse_id'])
                ->each(function ($row) use (&$withRak) { $withRak[$row->product_id . ':' . $row->warehouse_id] = true; });
        }

        return $stocks->reject(fn (InventoryStock $stock) => $stock->rak_id === null
            && (float) ($stock->qty_available ?? 0) === 0.0 && (float) ($stock->qty_reserved ?? 0) === 0.0
            && isset($withRak[$stock->product_id . ':' . $stock->warehouse_id]))->values();
    }

    public function movementRows(array $filters = []): Collection
    {
        return $this->movementQuery($filters)
            ->get()
            ->map(function (StockMovement $movement) {
                return [
                    'Tanggal' => $movement->date,
                    'Kode Produk' => $movement->product->code ?? $movement->product->sku ?? '-',
                    'Nama Produk' => $movement->product->name ?? '-',
                    'Gudang' => $movement->warehouse->name ?? '-',
                    'Rak' => $movement->rak->name ?? '-',
                    'Tipe Movement' => $movement->type,
                    'Quantity' => $movement->quantity,
                    'Nilai' => $movement->value,
                    'Referensi' => $this->movementReference($movement),
                    'Catatan' => $movement->notes ?? '-',
                ];
            });
    }

    public function agingRows(array $filters = []): Collection
    {
        $asOf = $this->resolveAsOfDate($filters['as_of_date'] ?? null);

        $stocks = $this->withoutEmptyRaklessDuplicates($this->agingQuery($filters)->get());
        $this->primeLastMovements($stocks);

        return $stocks
            ->map(function (InventoryStock $stock) use ($asOf) {
                $qtyOnHand = $this->qtyOnHand($stock);
                $lastMovement = $this->lastMovement($stock);
                $agingDays = $this->agingDays($stock, $asOf, $lastMovement);

                return [
                    'Gudang' => $stock->warehouse->name ?? '-',
                    'Kode Produk' => $stock->product->code ?? $stock->product->sku ?? '-',
                    'Nama Produk' => $stock->product->name ?? '-',
                    'Rak' => $stock->rak->name ?? '-',
                    'Qty Fisik' => $stock->qty_available,
                    'Qty Reserved' => $stock->qty_reserved,
                    'Qty Tersedia Bebas' => $qtyOnHand,
                    'Terakhir Movement' => $lastMovement?->date,
                    'Hari Aging' => $agingDays === null ? 'Tidak Ada Data' : $agingDays,
                    'Kategori Aging' => $this->agingCategory($agingDays),
                ];
            });
    }

    public function pdfPayload(array $filters = []): array
    {
        $type = $filters['type'] ?? 'stock';

        $data = match ($type) {
            'movement' => $this->movementRows($filters),
            'adjustment' => $this->adjustmentRows($filters),
            'aging' => $this->agingRows($filters),
            default => $this->stockRows($filters),
        };

        return [
            'data' => $data,
            'type' => $type,
            'start_date' => $filters['start_date'] ?? null,
            'end_date' => $filters['end_date'] ?? null,
            'warehouse' => ! empty($filters['warehouse_id']) ? Warehouse::find($filters['warehouse_id']) : null,
            'product' => ! empty($filters['product_id']) ? Product::find($filters['product_id']) : null,
        ];
    }

    public function qtyOnHand(InventoryStock $stock): float
    {
        return (float) $stock->qty_available - (float) $stock->qty_reserved;
    }

    public function stockStatusForRecord(InventoryStock $stock): string
    {
        return $this->stockStatus($this->qtyOnHand($stock), (float) ($stock->qty_min ?? 0));
    }

    public function lastMovementDateForRecord(InventoryStock $stock): ?Carbon
    {
        $date = $this->lastMovement($stock)?->date;

        return $date ? Carbon::parse($date) : null;
    }

    public function agingDaysForRecord(InventoryStock $stock, Carbon|string|null $asOfDate = null): ?int
    {
        return $this->agingDays($stock, $this->resolveAsOfDate($asOfDate), $this->lastMovement($stock));
    }

    public function agingCategoryForRecord(InventoryStock $stock, Carbon|string|null $asOfDate = null): string
    {
        return $this->agingCategory($this->agingDaysForRecord($stock, $asOfDate));
    }

    public function movementReference(StockMovement $movement): string
    {
        if ($movement->from_model_type && $movement->from_model_id) {
            return class_basename($movement->from_model_type) . ' #' . $movement->from_model_id;
        }

        return '-';
    }

    private function stockStatus(float $qtyOnHand, float $qtyMin): string
    {
        if ($qtyOnHand <= 0) {
            return 'Habis';
        }

        if ($qtyOnHand <= $qtyMin) {
            return 'Minimum';
        }

        return 'Normal';
    }

    /**
     * Movement terakhir untuk satu halaman stok dalam satu kueri. Pemakai hanya membaca tanggalnya, jadi cukup MAX(date)
     * per produk:gudang:rak (sama dengan baris pertama urutan date desc).
     */
    public function primeLastMovements(iterable $stocks): void
    {
        $stocks = collect($stocks)->reject(fn (InventoryStock $stock) => array_key_exists($this->movementKey($stock), $this->lastMovements));
        if ($stocks->isEmpty()) {
            return;
        }

        // Per 1000 produk agar daftar IN tetap kecil saat ekspor seluruh stok
        $latest = collect();
        foreach ($stocks->pluck('product_id')->unique()->chunk(1000) as $productIds) {
            $latest = $latest->merge(StockMovement::query()
                ->whereIn('product_id', $productIds->values())
                ->whereIn('warehouse_id', $stocks->pluck('warehouse_id')->unique()->values())
                ->selectRaw('product_id, warehouse_id, rak_id, MAX(date) as date')
                ->groupBy('product_id', 'warehouse_id', 'rak_id')
                ->get()
                ->keyBy(fn (StockMovement $movement) => $this->movementKey($movement)));
        }

        foreach ($stocks as $stock) {
            $this->lastMovements[$this->movementKey($stock)] = $latest->get($this->movementKey($stock));
        }
    }

    private function movementKey(InventoryStock|StockMovement $row): string
    {
        return $row->product_id . ':' . $row->warehouse_id . ':' . ($row->rak_id ?? 'null');
    }

    private function lastMovement(InventoryStock $stock): ?StockMovement
    {
        $key = $this->movementKey($stock);
        if (array_key_exists($key, $this->lastMovements)) {
            return $this->lastMovements[$key];
        }

        return $this->lastMovements[$key] = StockMovement::query()
            ->where('product_id', $stock->product_id)
            ->where('warehouse_id', $stock->warehouse_id)
            ->where(function (Builder $query) use ($stock) {
                if ($stock->rak_id === null) {
                    $query->whereNull('rak_id');
                } else {
                    $query->where('rak_id', $stock->rak_id);
                }
            })
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->first();
    }

    private function agingDays(InventoryStock $stock, Carbon $asOfDate, ?StockMovement $lastMovement = null): ?int
    {
        $movement = $lastMovement ?? $this->lastMovement($stock);

        if (! $movement?->date) {
            return null;
        }

        return Carbon::parse($movement->date)
            ->startOfDay()
            ->diffInDays($asOfDate->copy()->startOfDay());
    }

    private function agingCategory(?int $days): string
    {
        if ($days === null) {
            return 'Tidak Ada Movement';
        }

        if ($days <= 30) {
            return 'Aktif';
        }

        if ($days <= 90) {
            return 'Slow Moving';
        }

        if ($days <= 180) {
            return 'Stagnan';
        }

        return 'Dead Stock';
    }

    private function resolveAsOfDate(Carbon|string|null $asOfDate): Carbon
    {
        if ($asOfDate instanceof Carbon) {
            return $asOfDate->copy();
        }

        if (is_string($asOfDate) && $asOfDate !== '') {
            return Carbon::parse($asOfDate);
        }

        return now();
    }
}