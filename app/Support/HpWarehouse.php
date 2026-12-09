<?php

namespace App\Support;

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Collection;

/**
 * Gudang yang sedang dikerjakan user di layar HP (checker, opname, picking list).
 * Sumber: gudang penugasan user (users.warehouse_id + user_warehouse); pilihan aktif disimpan di sesi.
 */
class HpWarehouse
{
    public const SESSION_KEY = 'dt_hp_warehouse_id';

    /**
     * Gudang (bukan karantina/transit, aktif) yang boleh dipilih user.
     * User dengan gudang penugasan (utama + tambahan) hanya melihat gudang tersebut.
     */
    public static function options(User $user): Collection
    {
        $assigned = $user->warehouseIds();

        // Gudang penugasan eksplisit berlaku walau cabangnya bukan cabang penugasan user.
        return Warehouse::query()
            ->when($assigned, fn ($q) => $q->withoutGlobalScope(\App\Models\Scopes\CabangScope::class))
            ->where(fn ($q) => $q->whereNull('is_quarantine')->orWhere('is_quarantine', false))
            ->where(fn ($q) => $q->whereNull('is_transit')->orWhere('is_transit', false))
            ->where('status', 1)
            ->when($assigned, fn ($q) => $q->whereIn('id', $assigned))
            ->orderBy('name')
            ->get(['id', 'kode', 'name', 'cabang_id'])
            ->filter(fn (Warehouse $warehouse) => $assigned || $user->canAccessCabang($warehouse->cabang_id))
            ->values();
    }

    public static function currentId(User $user): ?int
    {
        $options = static::options($user);

        $selected = session(self::SESSION_KEY);
        if ($selected && $options->contains('id', (int) $selected)) {
            return (int) $selected;
        }

        if ($user->warehouse_id && ($options->contains('id', (int) $user->warehouse_id) || $options->isEmpty())) {
            return (int) $user->warehouse_id;
        }

        return $options->count() === 1 ? (int) $options->first()->id : null;
    }

    /** User yang terikat ke tepat satu gudang tidak bisa berganti gudang. */
    public static function canSwitch(User $user): bool
    {
        return count($user->warehouseIds()) !== 1;
    }

    public static function select(User $user, int $warehouseId): bool
    {
        if (! static::canSwitch($user) || ! static::options($user)->contains('id', $warehouseId)) {
            return false;
        }

        session([self::SESSION_KEY => $warehouseId]);

        return true;
    }

    public static function allows(User $user, ?int $warehouseId): bool
    {
        if (! $warehouseId) {
            return false;
        }

        if (count($user->warehouseIds()) === 1) {
            return (int) $user->warehouse_id === (int) $warehouseId;
        }

        return static::options($user)->contains('id', (int) $warehouseId);
    }

    /**
     * Gudang yang dipakai DO: gudang DO + gudang sumber per barang. User yang dibatasi gudang hanya boleh mengerjakan DO
     * yang SEMUA gudangnya termasuk penugasannya (laporan 9 Des 2026: user bisa mengirim dari gudang yang tidak ditugaskan).
     *
     * @return int[] gudang DO yang tidak boleh dikerjakan user (kosong = boleh)
     */
    public static function deniedForDeliveryOrder(User $user, \App\Models\DeliveryOrder $deliveryOrder): array
    {
        if (\App\Support\MenuAccess::isSuper($user)) {
            return [];
        }
        $ids = \Illuminate\Support\Facades\DB::table('delivery_order_item_warehouse_sources as s')
            ->join('delivery_order_items as i', 'i.id', '=', 's.delivery_order_item_id')
            ->where('i.delivery_order_id', $deliveryOrder->id)->whereNull('s.deleted_at')->whereNull('i.deleted_at')
            ->pluck('s.warehouse_id')->push($deliveryOrder->warehouse_id)
            ->filter()->map(fn ($id) => (int) $id)->unique()->values();

        return $ids->reject(fn (int $id) => static::allows($user, $id))->values()->all();
    }

    /** Pesan tolak (sebab + solusi) bila DO memakai gudang di luar penugasan user; null bila boleh. */
    public static function deliveryOrderDenial(User $user, \App\Models\DeliveryOrder $deliveryOrder): ?string
    {
        $denied = static::deniedForDeliveryOrder($user, $deliveryOrder);
        if ($denied === []) {
            return null;
        }
        $codes = Warehouse::withoutGlobalScopes()->whereIn('id', $denied)->get(['kode', 'name'])->map(fn ($w) => $w->kode ?: $w->name)->implode(', ');

        return "{$deliveryOrder->do_number} memakai gudang {$codes} yang bukan gudang tugas Anda. "
            .'Solusi: minta petugas gudang tersebut mengerjakannya, atau minta admin menambah gudang itu di Gudang Tambahan akun Anda.';
    }

    public static function label(?int $warehouseId): ?string
    {
        if (! $warehouseId) {
            return null;
        }

        $warehouse = Warehouse::find($warehouseId);

        return $warehouse ? ($warehouse->kode ?: $warehouse->name) : null;
    }
}
