<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Detail Pembelian (9 Des 2026): peran yang checklist-nya sudah tersimpan dan bisa melihat Laporan Pembelian atau PO
 * mendapat laporan baru ini sesuai bawaan perannya (Excel tetap mengikuti aturan export).
 */
return new class extends Migration
{
    public function up(): void
    {
        AccessDefaults::ensurePermissions();
        $page = 'laporan.pembelian-detail';
        $from = Access::pages()[$page]['default_from'] ?? [];

        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            if (! collect($from)->contains(fn ($p) => in_array("{$p}.view", $current, true))) {
                continue;
            }
            $add = array_values(array_diff(array_filter(AccessDefaults::keysFor($role), fn ($k) => Access::split($k)[0] === $page), $current));
            if ($add !== []) {
                AccessManager::saveRoleKeys($role, [...$current, ...$add], 'update', 'Laporan baru Detail Pembelian');
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        // Tidak dikembalikan; atur lewat Pengaturan > Peran & Hak Akses bila perlu.
    }
};
