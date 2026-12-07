<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Piutang Customer (7 Des 2026): peran yang checklist-nya sudah tersimpan dan bisa melihat Terima Pembayaran atau
 * Invoice Penjualan mendapat "Lihat" Piutang Customer.
 */
return new class extends Migration
{
    public function up(): void
    {
        AccessDefaults::ensurePermissions();
        $from = Access::pages()['penjualan.piutang']['default_from'] ?? [];

        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            $seesSource = collect($from)->contains(fn ($page) => in_array("{$page}.view", $current, true));
            if ($seesSource && ! in_array('penjualan.piutang.view', $current, true)
                && in_array('penjualan.piutang.view', AccessDefaults::keysFor($role), true)) {
                AccessManager::saveRoleKeys($role, [...$current, 'penjualan.piutang.view'], 'update', 'Halaman baru Piutang Customer');
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        // Tidak dikembalikan; atur lewat Pengaturan > Peran & Hak Akses bila perlu.
    }
};
