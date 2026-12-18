<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Tagihan Non-Barang (Ko Handy 17 Des 2026): pembelian non-barang dagang secara tempo (ATK, servis, renovasi)
 * dan saldo awal hutang non-barang per vendor. Hutang dibayar di Pembayaran Hutang (Invoice + AccountPayable).
 */
return new class extends Migration
{
    private const KEYS = [
        'pembelian.non-goods-bills.view',
        'pembelian.non-goods-bills.create',
        'pembelian.non-goods-bills.cancel',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('non_goods_bills')) {
            Schema::create('non_goods_bills', function (Blueprint $table) {
                $table->id();
                $table->string('number')->unique();
                $table->string('kind', 20)->default('bill')->index(); // bill | opening (saldo awal, tanpa jurnal)
                $table->unsignedBigInteger('supplier_id')->index();
                $table->unsignedBigInteger('cabang_id')->nullable()->index();
                $table->date('bill_date');
                $table->date('due_date');
                $table->string('supplier_ref', 100)->nullable();
                $table->string('tax_invoice_number', 50)->nullable();
                $table->decimal('subtotal', 18, 2)->default(0);
                $table->decimal('ppn_amount', 18, 2)->default(0);
                $table->decimal('total', 18, 2)->default(0);
                $table->string('status', 20)->default('posted')->index();
                $table->unsignedBigInteger('invoice_id')->nullable()->index();
                $table->unsignedBigInteger('ap_coa_id')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('cancelled_by')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason')->nullable();
                $table->timestamps();
            });
        }
        if (! Schema::hasTable('non_goods_bill_items')) {
            Schema::create('non_goods_bill_items', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('non_goods_bill_id')->index();
                $table->unsignedBigInteger('coa_id')->nullable();
                $table->string('description')->nullable();
                $table->decimal('amount', 18, 2)->default(0);
                $table->timestamps();
            });
        }

        AccessDefaults::ensurePermissions();
        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;
            }
            foreach (self::KEYS as $key) {
                if (AccessDefaults::defaultFor($role, $key)) {
                    $role->givePermissionTo(Access::PREFIX . $key);
                }
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        Schema::dropIfExists('non_goods_bill_items');
        Schema::dropIfExists('non_goods_bills');
        \Spatie\Permission\Models\Permission::query()->whereIn('name', array_map(fn ($k) => Access::PREFIX . $k, self::KEYS))->delete();
        Access::flush();
    }
};
