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

    public static function label(?int $warehouseId): ?string
    {
        if (! $warehouseId) {
            return null;
        }

        $warehouse = Warehouse::find($warehouseId);

        return $warehouse ? ($warehouse->kode ?: $warehouse->name) : null;
    }
}
