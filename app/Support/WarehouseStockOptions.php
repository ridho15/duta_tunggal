<?php

namespace App\Support;

use App\Models\InventoryStock;
use App\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class WarehouseStockOptions
{
    /**
     * Daftar gudang aktif untuk dropdown, difilter per cabang dan disertai label stok.
     *
     * @param  int|null  $productId            ID produk untuk menghitung stok tersedia.
     * @param  int|null  $selectedWarehouseId  Gudang yang sudah terpilih — selalu disertakan
     *                                         meski di luar filter, agar nilai lama tidak hilang.
     * @param  bool      $includeStockLabel    Sertakan "- Stok: X" di label opsi.
     * @param  int|null  $cabangId             Filter eksplisit berdasarkan cabang (mis. cabang SO).
     *                                         Bila diberikan, menggantikan filter cabang user login,
     *                                         sehingga Super Admin pun dibatasi ke cabang ini.
     *                                         Bila null, perilaku lama berlaku (filter per cabang user
     *                                         atau semua gudang untuk manage_type = all).
     * @param  bool      $excludeZeroStock     Sembunyikan gudang dengan stok bebas 0 dari opsi (dipakai
     *                                         gudang SUMBER pengiriman, bukan gudang tujuan). Gudang yang
     *                                         sudah tersimpan sebelumnya ($selectedWarehouseId) tetap selalu
     *                                         disertakan meski stoknya 0, supaya alur Edit tidak rusak.
     */
    public static function forProduct(
        ?int $productId,
        ?int $selectedWarehouseId = null,
        bool $includeStockLabel = true,
        ?int $cabangId = null,
        bool $excludeZeroStock = false,
    ): array {
        $user = Auth::user();
        $manageType = $user?->manage_type ?? [];

        $stockByWarehouse = collect();

        if ($productId) {
            $stockByWarehouse = InventoryStock::query()
                ->selectRaw('warehouse_id, SUM(GREATEST(0, qty_available - qty_reserved)) as free_qty, SUM(qty_available) as total_qty')
                ->where('product_id', $productId)
                ->groupBy('warehouse_id')
                ->get()
                ->keyBy('warehouse_id');
        }

        // Gudang karantina/rusak (retur DO yang reject) bukan sumber stok jual: tidak ditawarkan, kecuali sudah terpilih.
        $query = Warehouse::query()->where('status', 1)->where(fn ($q) => $q->where('is_quarantine', false)->orWhereNull('is_quarantine'))
            ->where(fn ($q) => $q->where('is_transit', false)->orWhereNull('is_transit'));

        if ($cabangId) {
            // Filter eksplisit dari parameter (prioritas utama — misalnya cabang SO).
            // Berlaku untuk semua role termasuk Super Admin/Owner.
            $query->where('cabang_id', $cabangId);
        } elseif (! $user || ! is_array($manageType) || ! in_array('all', $manageType)) {
            // Fallback: filter dari cabang user login (untuk user non-all).
            if ($user?->cabang_id) {
                $query->whereIn('cabang_id', $user->cabangIds());
            }
        }
        // Super Admin tanpa $cabangId eksplisit → melihat semua gudang (behaviour lama).

        $warehouses = $query->orderBy('name')->get();

        // Jika filter menghasilkan 0 gudang dan TIDAK ada filter cabang eksplisit,
        // baru fallback ke semua gudang aktif agar form tidak kosong.
        // Jika ada filter cabang eksplisit ($cabangId), JANGAN fallback ke cabang lain!
        if (! $cabangId && $warehouses->isEmpty()) {
            $warehouses = Warehouse::query()->where('status', 1)->orderBy('name')->get();
        }

        if ($excludeZeroStock) {
            $warehouses = $warehouses->filter(function (Warehouse $warehouse) use ($stockByWarehouse) {
                $freeQty = (float) ($stockByWarehouse[$warehouse->id]->free_qty ?? 0);
                return $freeQty > 0;
            })->values();
        }

        // Selalu sertakan gudang yang sudah terpilih meski di luar filter cabang,
        // agar nilai yang tersimpan sebelumnya tidak menjadi opsi tidak valid.
        if ($selectedWarehouseId && ! $warehouses->contains('id', $selectedWarehouseId)) {
            $selected = Warehouse::find($selectedWarehouseId);
            if ($selected) {
                $warehouses->push($selected);
            }
        }

        return $warehouses
            ->mapWithKeys(function (Warehouse $warehouse) use ($stockByWarehouse, $includeStockLabel) {
                $stockLabel = '';

                if ($includeStockLabel) {
                    $stockData = $stockByWarehouse[$warehouse->id] ?? null;
                    $freeQty = (float) ($stockData?->free_qty ?? 0);
                    $totalQty = (float) ($stockData?->total_qty ?? 0);
                    if ($freeQty != $totalQty) {
                        $stockLabel = ' - Stok Bebas: ' . number_format($freeQty, 0, ',', '.') . ' (Fisik: ' . number_format($totalQty, 0, ',', '.') . ')';
                    } else {
                        $stockLabel = ' - Stok Bebas: ' . number_format($freeQty, 0, ',', '.');
                    }
                }

                return [$warehouse->id => "({$warehouse->kode}) {$warehouse->name}{$stockLabel}"];
            })
            ->toArray();
    }

    /** Gudang bernilai stok bebas > 0 untuk produk (dropdown Pengeluaran Bahan), dibatasi cabang user bila tidak 'all'. */
    public static function issueOptionsForProduct(?int $productId, ?string $search = null): array
    {
        if (! $productId) {
            return [];
        }

        $warehouseIds = InventoryStock::query()
            ->where('product_id', $productId)
            ->whereRaw('(qty_available - qty_reserved) > 0')
            ->distinct()
            ->pluck('warehouse_id')
            ->all();

        if (empty($warehouseIds)) {
            return [];
        }

        $query = Warehouse::withoutGlobalScopes()
            ->whereIn('id', $warehouseIds)
            ->orderBy('kode');

        if (! app()->runningInConsole()) {
            $user = Auth::user();
            $manageType = $user?->manage_type ?? [];

            if (! $user || ! is_array($manageType) || ! in_array('all', $manageType)) {
                $query->whereIn('cabang_id', ($user?->cabangIds() ?? []));
            }
        }

        if (filled($search)) {
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('kode', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        return $query
            ->limit(50)
            ->get()
            ->mapWithKeys(function ($warehouse) {
                return [$warehouse->id => "({$warehouse->kode}) {$warehouse->name}"];
            })
            ->toArray();
    }

    public static function issueWarehouseIdForProduct(?int $productId, ?int $preferredWarehouseId = null): ?int
    {
        if (! $productId) {
            return null;
        }

        $options = self::issueOptionsForProduct($productId);

        if ($preferredWarehouseId && array_key_exists($preferredWarehouseId, $options)) {
            return $preferredWarehouseId;
        }

        $firstWarehouseId = array_key_first($options);

        return $firstWarehouseId !== null ? (int) $firstWarehouseId : null;
    }
}
