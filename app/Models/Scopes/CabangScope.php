<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

class CabangScope implements Scope
{
    /**
     * Apply the scope to a given Eloquent query builder.
     */
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();

        if (! $user) {
            return;
        }

        $manageType = $user->manage_type ?? [];
        $hasAll = is_array($manageType) && in_array('all', $manageType);

        // User dengan cabang penugasan: perilaku lama persis — centang "Semua" lihat semua, selain itu dibatasi cabang.
        if ($user->cabang_id) {
            if ($hasAll) {
                return;
            }
            $builder->whereIn($model->getTable() . '.cabang_id', $user->cabangIds());

            return;
        }

        // Tanpa cabang penugasan: dulu MELEWATI scope dan melihat SEMUA cabang (celah, audit L2 14 Des 2026).
        // Kini hanya user lintas cabang yang boleh: centang "Semua cabang / gudang" atau peran super (Owner/Super Admin/Admin).
        if ($hasAll || \App\Support\MenuAccess::isSuper($user)) {
            return;
        }

        $builder->whereIn($model->getTable() . '.cabang_id', $user->cabangIds());
    }
}