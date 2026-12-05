<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Ko Handy 5 Des 2026: Admin Keuangan juga boleh invoice penjualan PPN 0%. Centang "Ubah PPN jadi 0%" diberikan ke peran
 * Admin Keuangan (+ duplikatnya) yang checklist-nya sudah tersimpan. Aman diulang (peran yang sudah punya dilewati).
 */
return new class extends Migration
{
    private const KEY = 'penjualan.invoices.ppn';

    public function up(): void
    {
        AccessDefaults::ensurePermissions();
        foreach (Role::query()->get() as $role) {
            if (in_array($role->name, config('access.super_roles', []), true)
                || ! $role->permissions()->where('name', Access::CONFIGURED)->exists()
                || ! AccessDefaults::roleMayHold($role, self::KEY)) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            if (! in_array(self::KEY, $current, true)) {
                AccessManager::saveRoleKeys($role, [...$current, self::KEY], 'update',
                    'Keputusan Ko Handy: Admin Keuangan juga boleh invoice PPN 0%');
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        // Tidak dikembalikan: centang bisa dicabut lewat halaman Peran & Hak Akses.
    }
};
