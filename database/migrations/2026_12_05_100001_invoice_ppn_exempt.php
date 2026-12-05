<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Ko Handy 5 Des 2026: Accounting / Finance Manager / Super Admin (+ Owner) boleh membuat invoice penjualan dengan PPN 0%
 * untuk customer berfasilitas bebas PPN (kawasan berikat, BUMN, bendahara negara).
 *  - invoices.ppn_exempt_reason: alasan PPN 0% (null = PPN sesuai SO).
 *  - Centang baru "Ubah PPN jadi 0%" (penjualan.invoices.ppn) diberikan ke peran Accounting / Finance Manager (+ duplikatnya)
 *    yang checklist-nya sudah tersimpan.
 */
return new class extends Migration
{
    private const KEY = 'penjualan.invoices.ppn';

    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('invoices', 'ppn_exempt_reason')) {
                $table->string('ppn_exempt_reason', 255)->nullable();
            }
        });

        AccessDefaults::ensurePermissions();
        $super = config('access.super_roles', []);
        foreach (Role::query()->get() as $role) {
            if (in_array($role->name, $super, true) || ! $role->permissions()->where('name', Access::CONFIGURED)->exists()
                || ! AccessDefaults::roleMayHold($role, self::KEY)) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            if (! in_array(self::KEY, $current, true)) {
                AccessManager::saveRoleKeys($role, [...$current, self::KEY], 'update',
                    'Fitur baru: invoice penjualan PPN 0% (keputusan Ko Handy 5 Des 2026)');
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            if (Schema::hasColumn('invoices', 'ppn_exempt_reason')) {
                $table->dropColumn('ppn_exempt_reason');
            }
        });
    }
};
