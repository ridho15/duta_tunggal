<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Ekspor Faktur Pajak (Coretax), Des 2026: kode Barang/Jasa Coretax per produk, kode satuan Coretax per satuan,
 * tanda waktu ekspor per faktur, dan akses menu untuk peran yang sudah bisa membuka Invoice Penjualan.
 * Tidak ada perubahan jurnal atau nilai faktur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'coretax_code')) {
                $table->string('coretax_code', 6)->nullable()->after('sku');
            }
        });
        Schema::table('unit_of_measures', function (Blueprint $table) {
            if (! Schema::hasColumn('unit_of_measures', 'coretax_code')) {
                $table->string('coretax_code', 10)->nullable()->after('abbreviation');
            }
        });
        Schema::table('invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('invoices', 'coretax_exported_at')) {
                $table->timestamp('coretax_exported_at')->nullable()->after('tax_invoice_number');
            }
        });

        AccessDefaults::ensurePermissions();
        $keys = collect(Access::allKeys())->filter(fn ($k) => str_starts_with($k, 'penjualan.coretax.'))->values()->all();
        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            if (! in_array('penjualan.invoices.view', $current, true)) {
                continue;
            }
            $add = array_values(array_diff($keys, $current));
            if ($add !== []) {
                AccessManager::saveRoleKeys($role, [...$current, ...$add], 'update', 'Menu baru Ekspor Faktur Pajak (Coretax)');
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('coretax_code'));
        Schema::table('unit_of_measures', fn (Blueprint $t) => $t->dropColumn('coretax_code'));
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('coretax_exported_at'));
    }
};
