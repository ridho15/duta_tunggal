<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Pecah Satuan / ecer (Ko Handy 10 Des 2026): Dus -> Pcs, Batang -> Meter antar dua kode barang dalam satu gudang.
 * Stok barang asal keluar dan barang hasil masuk (mutasi manufacture_out / manufacture_in). Biaya produksi (kemasan, ongkos)
 * per unit hasil atau total menambah HPP barang hasil; lawannya akun Kas/Bank (cost_coa_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_breakdowns', function (Blueprint $table) {
            $table->id();
            $table->string('breakdown_number')->unique();
            $table->date('date');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('from_product_id');
            $table->unsignedBigInteger('from_rak_id')->nullable();
            $table->decimal('from_qty', 15, 2);
            $table->unsignedBigInteger('to_product_id');
            $table->unsignedBigInteger('to_rak_id')->nullable();
            $table->decimal('to_qty', 15, 2);
            $table->decimal('value', 18, 2);
            $table->string('cost_mode', 10)->nullable();
            $table->decimal('cost_input', 18, 2)->default(0);
            $table->decimal('production_cost', 18, 2)->default(0);
            $table->unsignedBigInteger('cost_coa_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
            $table->index('date');
        });

        // Menu baru: peran yang sudah bisa membuka Penyesuaian Stok atau Hasil Produksi ikut mendapat Pecah Satuan.
        AccessDefaults::ensurePermissions();
        $keys = collect(Access::allKeys())->filter(fn ($k) => str_starts_with($k, 'manufaktur.pecah-satuan.'))->values()->all();
        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            if (array_intersect(['gudang.adjustment.view', 'manufaktur.production.view'], $current) === []) {
                continue;
            }
            $add = array_values(array_diff($keys, $current));
            if ($add !== []) {
                AccessManager::saveRoleKeys($role, [...$current, ...$add], 'update', 'Menu baru Pecah Satuan (Ecer)');
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_breakdowns');
    }
};
