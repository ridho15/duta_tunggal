<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Biaya Landed Cost (Ko Handy 29 Nov 2026, sketsa pembelian): biaya handling / sea freight / pihak ke-3
 * ditautkan ke Penerimaan Barang (GR), diserap proporsional nilai barang lalu per qty ke HPP.
 * Porsi yang sudah terjual langsung ke HPP Penjualan. PPN masuk PPN Masukan, hutang vendor = biaya + PPN.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landed_costs', function (Blueprint $table) {
            $table->id();
            $table->string('number')->unique();
            $table->foreignId('purchase_receipt_id')->constrained('purchase_receipts');
            $table->unsignedBigInteger('supplier_id')->index();
            $table->unsignedBigInteger('cabang_id')->nullable()->index();
            $table->date('cost_date');
            $table->date('due_date');
            $table->string('supplier_ref')->nullable();          // no. tagihan vendor
            $table->string('tax_invoice_number')->nullable();    // no. faktur pajak vendor
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->decimal('exchange_rate', 18, 8)->default(1); // = kurs transaksi barang (PO)
            $table->string('status', 20)->default('draft')->index(); // draft | posted | cancelled
            $table->decimal('subtotal', 18, 2)->default(0);
            $table->decimal('ppn_total', 18, 2)->default(0);
            $table->decimal('total', 18, 2)->default(0);
            $table->decimal('total_idr', 18, 2)->default(0);
            $table->decimal('hpp_total_idr', 18, 2)->default(0);
            $table->unsignedBigInteger('invoice_id')->nullable()->index(); // tagihan (hutang) vendor
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('landed_cost_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landed_cost_id')->constrained('landed_costs')->cascadeOnDelete();
            $table->string('description');
            $table->decimal('amount', 18, 2);
            $table->decimal('ppn_amount', 18, 2)->default(0);
            $table->boolean('masuk_hpp')->default(true);
            $table->unsignedBigInteger('expense_coa_id')->nullable();
            $table->timestamps();
        });

        Schema::create('landed_cost_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('landed_cost_id')->constrained('landed_costs')->cascadeOnDelete();
            $table->unsignedBigInteger('purchase_receipt_item_id');
            $table->unsignedBigInteger('product_id')->index();
            $table->decimal('qty', 18, 4);
            $table->decimal('goods_value_idr', 18, 2);
            $table->decimal('share_pct', 9, 6);
            $table->decimal('absorbed_idr', 18, 2);
            $table->decimal('per_unit_idr', 18, 6);
            $table->decimal('stock_qty', 18, 4)->default(0);
            $table->decimal('stock_idr', 18, 2)->default(0);
            $table->decimal('sold_idr', 18, 2)->default(0);
            $table->decimal('cost_before', 18, 4)->default(0);
            $table->decimal('cost_after', 18, 4)->default(0);
            $table->timestamps();
        });

        // Akses: peran yang bisa membuka Invoice Pembelian otomatis bisa membuka halaman ini.
        AccessDefaults::ensurePermissions();
        $keys = collect(Access::allKeys())->filter(fn ($k) => str_starts_with($k, 'pembelian.landed-costs.'))->values()->all();
        foreach (Role::query()->get() as $role) {
            if (! $role->permissions()->where('name', Access::CONFIGURED)->exists()) {
                continue;
            }
            $current = AccessManager::roleKeys($role);
            if (! in_array('pembelian.invoices.view', $current, true)) {
                continue;
            }
            $add = array_values(array_diff($keys, $current));
            if ($add !== []) {
                AccessManager::saveRoleKeys($role, [...$current, ...$add], 'update', 'Menu baru Biaya Landed Cost');
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        Schema::dropIfExists('landed_cost_allocations');
        Schema::dropIfExists('landed_cost_lines');
        Schema::dropIfExists('landed_costs');
    }
};
