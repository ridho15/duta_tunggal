<?php

namespace App\Services;

use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Rak;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockOpnameService
{
    public function cancelStockOpname(StockOpname $stockOpname, string $reason): StockOpname
    {
        return DB::transaction(function () use ($stockOpname, $reason) {
            /** @var StockOpname $lockedOpname */
            $lockedOpname = StockOpname::query()
                ->whereKey($stockOpname->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOpname->status === 'approved') {
                throw ValidationException::withMessages([
                    'status' => 'Stock opname yang sudah disetujui tidak dapat dibatalkan karena mutasi kartu stok dan jurnal telah terbentuk.',
                ]);
            }

            $notes = trim(($lockedOpname->notes ? $lockedOpname->notes."\n\n" : '')."DIBATALKAN: {$reason} (".now()->format('d/m/Y H:i').')');

            $lockedOpname->forceFill([
                'status' => 'cancelled',
                'notes' => $notes,
            ])->save();

            return $lockedOpname->fresh();
        });
    }

    public function approveStockOpname(StockOpname $stockOpname, ?int $approvedBy = null): StockOpname
    {
        return DB::transaction(function () use ($stockOpname, $approvedBy) {
            /** @var StockOpname $lockedOpname */
            $lockedOpname = StockOpname::query()
                ->whereKey($stockOpname->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedOpname->load([
                'items.product',
                'items.rak',
                'warehouse',
            ]);

            if ($lockedOpname->status !== 'completed') {
                throw ValidationException::withMessages([
                    'status' => 'Hanya stock opname berstatus selesai yang dapat disetujui.',
                ]);
            }

            if ($lockedOpname->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Tambahkan minimal satu item sebelum menyetujui stock opname.',
                ]);
            }

            foreach ($lockedOpname->items as $item) {
                if (! $item->product_id) {
                    throw ValidationException::withMessages([
                        'items' => 'Setiap item stock opname harus memiliki produk.',
                    ]);
                }

                if ($item->rak_id && (! $item->rak || (int) $item->rak->warehouse_id !== (int) $lockedOpname->warehouse_id)) {
                    throw ValidationException::withMessages([
                        'items' => sprintf(
                            'Rak untuk produk %s harus berasal dari gudang stock opname yang sama.',
                            $item->product?->name ?? $item->product_id
                        ),
                    ]);
                }
            }

            // Generate stock movements for physical variance so inventory balances update
            foreach ($lockedOpname->items as $item) {
                $diffQty = (float) $item->difference_qty;
                if ($diffQty === 0.0) {
                    continue;
                }

                // Nilai selisih dihitung ulang dengan HPP rata-rata saat disetujui (#4B) agar kartu stok = jurnal = GL persediaan.
                $hpp = $this->calculateProductCost((int) $item->product_id);
                if ($hpp <= 0) {
                    throw ValidationException::withMessages([
                        'items' => sprintf(
                            'HPP produk %s masih 0, sehingga selisih opname (%s) tidak dapat dinilai dan dijurnal. Isi HPP (cost_price) produk di Master Produk, lalu setujui stock opname lagi.',
                            $item->product?->name ?? $item->product_id,
                            rtrim(rtrim(number_format($diffQty, 2, ',', '.'), '0'), ',')
                        ),
                    ]);
                }
                if (abs((float) $item->unit_cost - $hpp) > 0.00001) {
                    $item->update(['unit_cost' => $hpp, 'average_cost' => $hpp]);
                }

                $type = $diffQty > 0 ? 'adjustment_in' : 'adjustment_out';
                $existingMovement = StockMovement::query()
                    ->where('from_model_type', StockOpname::class)
                    ->where('from_model_id', $lockedOpname->id)
                    ->where('meta->stock_opname_item_id', $item->id)
                    ->where('type', $type)
                    ->first();

                $payload = [
                    'product_id' => $item->product_id,
                    'warehouse_id' => $lockedOpname->warehouse_id,
                    'rak_id' => $item->rak_id ?: null,
                    'quantity' => abs($diffQty),
                    'value' => abs((float) $item->difference_value),
                    'type' => $type,
                    'reference_id' => $lockedOpname->opname_number,
                    'date' => $lockedOpname->opname_date,
                    'notes' => 'Penyesuaian hasil opname '.$lockedOpname->opname_number,
                    'from_model_type' => StockOpname::class,
                    'from_model_id' => $lockedOpname->id,
                    'meta' => [
                        'stock_opname_item_id' => $item->id,
                    ],
                ];

                if ($existingMovement) {
                    $existingMovement->update($payload);
                } else {
                    StockMovement::create($payload);
                }
            }

            $lockedOpname->forceFill([
                'status' => 'approved',
                'approved_by' => $approvedBy,
                'approved_at' => now(),
            ])->saveQuietly();

            $lockedOpname->createAdjustmentJournalEntries();

            return $lockedOpname->fresh();
        });
    }

    /**
     * Start physical counting: populates products for warehouse into opname items and sets status to in_progress
     */
    public function startPhysicalCount(StockOpname $stockOpname): int
    {
        return DB::transaction(function () use ($stockOpname) {
            /** @var StockOpname $lockedOpname */
            $lockedOpname = StockOpname::query()
                ->whereKey($stockOpname->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOpname->status === 'approved') {
                throw ValidationException::withMessages([
                    'status' => 'Stock opname yang sudah disetujui tidak dapat diubah.',
                ]);
            }

            $warehouseHasRaks = Rak::where('warehouse_id', $lockedOpname->warehouse_id)->exists();

            $stocks = InventoryStock::query()
                ->where('warehouse_id', $lockedOpname->warehouse_id)
                ->with(['product', 'rak'])
                ->get();

            if ($warehouseHasRaks) {
                // Filter out empty ghost rows with rak_id = null and qty <= 0 in racked warehouses
                $stocks = $stocks->filter(function ($stock) {
                    return ! (is_null($stock->rak_id) && (float) $stock->qty_available <= 0);
                });
            }

            $count = 0;

            if ($stocks->isNotEmpty()) {
                foreach ($stocks as $stock) {
                    if (! $stock->product_id) {
                        continue;
                    }

                    // Stok tanpa rak tetap dihitung sebagai stok gantung (rak kosong), tidak dipindah ke rak pertama (Ko Handy 16 Des).
                    $resolvedRakId = $stock->rak_id;

                    $systemQty = (float) $stock->qty_available;
                    $avgCost = $this->calculateProductCost((int) $stock->product_id);

                    $existingItem = StockOpnameItem::query()
                        ->where('stock_opname_id', $lockedOpname->id)
                        ->where('product_id', $stock->product_id)
                        ->when($resolvedRakId, fn ($q) => $q->where('rak_id', $resolvedRakId), fn ($q) => $q->whereNull('rak_id'))
                        ->first();

                    if (! $existingItem) {
                        // physical_qty starts NULL — "belum dihitung fisik", not a count of 0/system qty.
                        // difference_qty/value and total_value stay null too (StockOpnameItem::booted()
                        // recomputes them once physical_qty is actually entered).
                        StockOpnameItem::create([
                            'stock_opname_id' => $lockedOpname->id,
                            'product_id' => $stock->product_id,
                            'rak_id' => $resolvedRakId,
                            'system_qty' => $systemQty,
                            'physical_qty' => null,
                            'unit_cost' => $avgCost,
                            'average_cost' => $avgCost,
                        ]);
                        $count++;
                    } elseif (is_null($existingItem->physical_qty)) {
                        // Not counted yet — only refresh the system-known figures, don't fabricate a variance.
                        $existingItem->update([
                            'system_qty' => $systemQty,
                            'unit_cost' => (float) ($existingItem->unit_cost ?: $avgCost),
                            'average_cost' => $avgCost,
                        ]);
                        $count++;
                    } else {
                        // Already counted once — sync system qty with current stock and recompute variance.
                        $physicalQty = (float) $existingItem->physical_qty;
                        $diffQty = $physicalQty - $systemQty;
                        $unitCost = (float) ($existingItem->unit_cost ?: $avgCost);

                        $existingItem->update([
                            'system_qty' => $systemQty,
                            'difference_qty' => $diffQty,
                            'unit_cost' => $unitCost,
                            'average_cost' => $avgCost,
                            'difference_value' => $diffQty * $unitCost,
                            'total_value' => $physicalQty * $unitCost,
                        ]);
                        $count++;
                    }
                }
            } else {
                // If warehouse has no inventory stock rows yet, load active products
                $products = Product::active()->get();
                foreach ($products as $product) {
                    $avgCost = (float) ($product->cost_price ?? 0);
                    StockOpnameItem::firstOrCreate([
                        'stock_opname_id' => $lockedOpname->id,
                        'product_id' => $product->id,
                        'rak_id' => null,
                    ], [
                        'system_qty' => 0,
                        'physical_qty' => null,
                        'unit_cost' => $avgCost,
                        'average_cost' => $avgCost,
                    ]);
                    $count++;
                }
            }

            if ($lockedOpname->status === 'draft') {
                $lockedOpname->update(['status' => 'in_progress']);
            }

            return $count;
        });
    }

    /**
     * Complete physical counting: sets status from in_progress to completed
     */
    public function completePhysicalCount(StockOpname $stockOpname, bool $skipUncounted = false): StockOpname
    {
        return DB::transaction(function () use ($stockOpname, $skipUncounted) {
            /** @var StockOpname $lockedOpname */
            $lockedOpname = StockOpname::query()
                ->whereKey($stockOpname->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOpname->status !== 'in_progress') {
                throw ValidationException::withMessages([
                    'status' => 'Hanya stock opname berstatus sedang berlangsung yang dapat ditandai selesai.',
                ]);
            }

            if ($lockedOpname->items()->count() === 0) {
                throw ValidationException::withMessages([
                    'items' => 'Stock opname belum memiliki item hasil hitung.',
                ]);
            }

            // Opname sebagian (Ko Handy 19 Des 2026): barang yang tidak dihitung dikeluarkan dari sesi, stoknya tidak disesuaikan
            if ($skipUncounted) {
                $uncounted = $lockedOpname->items()->whereNull('physical_qty');
                $skipped = (clone $uncounted)->count();
                if ($skipped > 0 && $skipped === $lockedOpname->items()->count()) {
                    throw ValidationException::withMessages([
                        'items' => 'Belum ada barang yang dihitung. Isi Hasil Fisik minimal satu barang, atau batalkan sesi opname.',
                    ]);
                }
                if ($skipped > 0) {
                    $uncounted->delete();
                    $lockedOpname->update(['notes' => trim(($lockedOpname->notes ? $lockedOpname->notes . "\n" : '')
                        . "Opname sebagian: {$skipped} barang tidak dihitung dan tidak ikut disesuaikan.")]);
                }
            }

            if ($lockedOpname->items()->whereNull('physical_qty')->exists()) {
                throw ValidationException::withMessages([
                    'items' => 'Terdapat item opname yang belum diisi kuantitas fisiknya. Solusi: isi Hasil Fisik semua barang, atau centang "Opname sebagian" agar barang yang tidak dihitung tidak ikut disesuaikan.',
                ]);
            }

            $lockedOpname->update(['status' => 'completed']);

            return $lockedOpname->fresh();
        });
    }

    /**
     * Barang yang ditemukan saat hitung tapi belum ada di daftar sesi (Ko Handy 16 Des): dibuat sebagai baris baru
     * dengan stok sistem dari gudang/rak itu (biasanya 0), sehingga selisihnya tercatat sebagai barang masuk.
     * Rak null = stok gantung.
     */
    public function newCountItem(StockOpname $opname, int $productId, ?int $rakId): StockOpnameItem
    {
        $systemQty = (float) InventoryStock::query()
            ->where('warehouse_id', $opname->warehouse_id)
            ->where('product_id', $productId)
            ->when($rakId, fn ($q) => $q->where('rak_id', $rakId), fn ($q) => $q->whereNull('rak_id'))
            ->sum('qty_available');
        $cost = $this->calculateProductCost($productId);

        return new StockOpnameItem([
            'stock_opname_id' => $opname->id,
            'product_id' => $productId,
            'rak_id' => $rakId,
            'system_qty' => $systemQty,
            'physical_qty' => null,
            'unit_cost' => $cost,
            'average_cost' => $cost,
        ]);
    }

    /**
     * Keputusan #4B: nilai selisih opname = selisih qty x HPP rata-rata bergerak (products.cost_price), sama dengan nilai
     * persediaan di GL. Harga penerimaan pembelian tidak dipakai (kolom harga tidak ada di purchase_receipt_items).
     */
    protected function calculateProductCost(int $productId): float
    {
        return (float) (Product::query()->whereKey($productId)->value('cost_price') ?? 0);
    }
}
