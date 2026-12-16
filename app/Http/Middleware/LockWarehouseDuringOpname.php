<?php

namespace App\Http\Middleware;

use App\Models\DeliveryOrder;
use App\Models\StockOpname;
use App\Models\SuratJalan;
use App\Models\Warehouse;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ko Handy 16 Des 2026: selama stock opname sebuah gudang berjalan (Sedang Dihitung / Selesai, belum disetujui),
 * DO dan Surat Jalan dari gudang itu dikunci. Tanpa kunci, barang yang keluar di tengah hitung membuat selisih
 * opname salah (stok sistem dicatat saat Mulai Hitung).
 */
class LockWarehouseDuringOpname
{
    public const LOCKING_STATUSES = ['in_progress', 'completed'];

    /** Aksi yang mengubah stok atau membuat dokumen kirim dari gudang. */
    private const ROUTES = [
        'penjualan.do.store', 'penjualan.do.cancel', 'penjualan.do.confirmStock', 'penjualan.do.send',
        'penjualan.sj.store', 'penjualan.sj.cancel',
        'gudang.kiriman.submitCheck', 'gudang.kiriman.editQty', 'gudang.kiriman.submitRetur',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();
        if (! $name || ! in_array($name, self::ROUTES, true)) {
            return $next($request);
        }

        $opname = self::activeOpnameFor(self::warehouseIds($request));
        if (! $opname) {
            return $next($request);
        }

        $warehouse = Warehouse::withoutGlobalScopes()->find($opname->warehouse_id)?->name ?? ('#' . $opname->warehouse_id);
        $message = "Gudang {$warehouse} sedang stock opname ({$opname->opname_number}). DO dan Surat Jalan dari gudang ini dikunci sampai opname disetujui atau dibatalkan. "
            . 'Solusi: tunggu opname disetujui, atau pilih gudang lain.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 423);
        }

        return back()->withInput()->with('error', $message);
    }

    /** @param array<int, int> $warehouseIds */
    public static function activeOpnameFor(array $warehouseIds): ?StockOpname
    {
        $warehouseIds = array_values(array_unique(array_filter(array_map('intval', $warehouseIds))));
        if ($warehouseIds === []) {
            return null;
        }

        return StockOpname::withoutGlobalScopes()
            ->whereIn('warehouse_id', $warehouseIds)
            ->whereIn('status', self::LOCKING_STATUSES)
            ->orderBy('id')
            ->first();
    }

    /** @return array<int, int> */
    private static function warehouseIds(Request $request): array
    {
        $ids = [];
        $doIds = array_values(array_filter((array) $request->input('delivery_order_ids', []), 'is_numeric'));
        $do = $request->route('deliveryOrder');
        if ($do) {
            $doIds[] = $do instanceof DeliveryOrder ? $do->getKey() : $do;
        }
        $sj = $request->route('suratJalan');
        if ($sj) {
            $sjId = $sj instanceof SuratJalan ? $sj->getKey() : $sj;
            $doIds = array_merge($doIds, DB::table('surat_jalan_delivery_orders')->where('surat_jalan_id', $sjId)->pluck('delivery_order_id')->all());
        }
        if ($doIds !== []) {
            // Gudang DO + gudang sumber per item (satu DO bisa mengambil dari beberapa gudang).
            $ids = array_merge(
                $ids,
                DB::table('delivery_orders')->whereIn('id', $doIds)->pluck('warehouse_id')->all(),
                DB::table('delivery_order_item_warehouse_sources as s')
                    ->join('delivery_order_items as i', 'i.id', '=', 's.delivery_order_item_id')
                    ->whereIn('i.delivery_order_id', $doIds)
                    ->pluck('s.warehouse_id')->all()
            );
        }
        foreach ((array) $request->input('items', []) as $item) {
            foreach ((array) ($item['warehouses'] ?? []) as $whId => $qty) {
                if (is_numeric($qty) && (float) $qty > 0) {
                    $ids[] = (int) $whId;
                }
            }
        }

        return $ids;
    }
}
