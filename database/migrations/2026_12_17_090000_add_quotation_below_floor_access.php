<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Centang baru "Penawaran Harga > Setujui harga di bawah batas" (Ko Handy 17 Des 2026). Peran yang sudah memegang izin lama
 * "approve below-floor quotation" mendapat centang ini supaya tidak kehilangan wewenang; peran lain baru bisa bila dicentang Owner.
 */
return new class extends Migration
{
    private const KEY = 'penjualan.quotations.approve-below-floor';

    public function up(): void
    {
        AccessDefaults::ensurePermissions();
        foreach (Role::query()->get() as $role) {
            try {
                $legacy = $role->hasPermissionTo('approve below-floor quotation');
            } catch (\Spatie\Permission\Exceptions\PermissionDoesNotExist $e) {
                $legacy = false;
            }
            if ($legacy) {
                $role->givePermissionTo(Access::PREFIX . self::KEY);
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        \Spatie\Permission\Models\Permission::query()->where('name', Access::PREFIX . self::KEY)->delete();
        Access::flush();
    }
};
