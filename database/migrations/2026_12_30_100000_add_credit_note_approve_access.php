<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Nota Kredit: centang baru "Setujui & Terbitkan" (approve) menggantikan "Terbitkan / Faktur Pajak" (issue), Ko Handy 30 Des 2026.
 * Centang lama bawaannya aktif di hampir semua peran sehingga tidak bisa dipakai sebagai tanda penyetuju. Yang mendapat centang baru:
 * Sales Manager, Finance Manager (dan duplikatnya), serta peran yang sudah punya izin lama "approve credit note".
 */
return new class extends Migration
{
    private const OLD = 'penjualan.credit-notes.issue';

    private const NEW = 'penjualan.credit-notes.approve';

    public function up(): void
    {
        AccessDefaults::ensurePermissions();
        foreach (Role::query()->with('permissions')->get() as $role) {
            $names = $role->permissions->pluck('name')->flip();
            if (! isset($names[Access::CONFIGURED]) || in_array($role->name, config('access.super_roles', []), true)) {
                continue;   // peran tanpa checklist memakai bawaan AccessDefaults
            }
            if (AccessDefaults::defaultFor($role, self::NEW) || (isset($names['approve credit note']) && isset($names[Access::PREFIX . self::OLD]))) {
                $role->givePermissionTo(Access::PREFIX . self::NEW);
            }
        }

        // Tambah / cabut khusus per user adalah keputusan Owner: ikut pindah ke centang baru
        if (Schema::hasTable('user_access_overrides')) {
            foreach (DB::table('user_access_overrides')->where('access_key', self::OLD)->get() as $row) {
                DB::table('user_access_overrides')->updateOrInsert(
                    ['user_id' => $row->user_id, 'access_key' => self::NEW],
                    ['allowed' => $row->allowed, 'created_at' => now(), 'updated_at' => now()],
                );
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        \Spatie\Permission\Models\Permission::query()->where('name', Access::PREFIX . self::NEW)->delete();
        if (Schema::hasTable('user_access_overrides')) {
            DB::table('user_access_overrides')->where('access_key', self::NEW)->delete();
        }
        Access::flush();
    }
};
