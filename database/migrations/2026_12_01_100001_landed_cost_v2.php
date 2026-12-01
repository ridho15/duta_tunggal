<?php

use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Landed cost v2 (docs/sdlc/SPEC-landed-cost-v2.md, Ko Handy 30 Nov + 1 Des 2026):
 * biaya pembelian dicatat per Invoice Pembelian (1 biaya = 1 REF), diserap averaging ke HPP rata-rata stok,
 * hutang vendor pihak ke-3 dibuat dari REF lewat "Tagihan Biaya Vendor". Akun penampung 2100.20.
 * Menggantikan v1 "Biaya Landed Cost" per GR (tabel landed_cost*, belum pernah dipakai di produksi).
 */
return new class extends Migration
{
    public function up(): void
    {
        // v1 dibuang (tidak pernah di-deploy ke produksi)
        Schema::dropIfExists('landed_cost_allocations');
        Schema::dropIfExists('landed_cost_lines');
        Schema::dropIfExists('landed_costs');
        DB::table('user_access_overrides')->where('access_key', 'like', 'pembelian.landed-costs.%')->delete();
        Permission::query()->where('name', 'like', Access::PREFIX . 'pembelian.landed-costs.%')->get()->each->delete();

        Schema::create('purchase_cost_bills', function (Blueprint $table) {
            $table->id();
            $table->string('number')->unique();
            $table->unsignedBigInteger('supplier_id')->index();          // vendor penagih (pihak ke-3)
            $table->unsignedBigInteger('cabang_id')->nullable()->index();
            $table->date('bill_date');
            $table->date('due_date');
            $table->string('supplier_ref')->nullable();                  // no. tagihan vendor
            $table->string('tax_invoice_number')->nullable();            // no. faktur pajak vendor
            $table->decimal('subtotal', 18, 2)->default(0);              // Σ REF (IDR)
            $table->decimal('ppn_amount', 18, 2)->default(0);
            $table->decimal('total', 18, 2)->default(0);
            $table->string('status', 20)->default('posted')->index();   // posted | cancelled
            $table->unsignedBigInteger('invoice_id')->nullable()->index(); // hutang vendor (Invoice + AccountPayable)
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_costs', function (Blueprint $table) {
            $table->id();
            $table->string('number')->unique();                          // REF-YYYYMM-####
            $table->unsignedBigInteger('invoice_id')->index();          // invoice pembelian yang menanggung biaya
            $table->string('source', 20);                               // supplier (Step 1, ikut hutang supplier) | third_party (Step 2)
            $table->string('description');
            $table->unsignedBigInteger('currency_id')->nullable();
            $table->decimal('exchange_rate', 18, 8)->default(1);         // = kurs invoice pembelian (IDR = 1)
            $table->decimal('amount', 18, 2);                            // dalam mata uang biaya
            $table->decimal('amount_idr', 18, 2);
            $table->boolean('masuk_hpp')->default(true);
            $table->unsignedBigInteger('expense_coa_id')->nullable();    // bila tidak masuk HPP
            $table->date('cost_date');
            $table->string('status', 20)->default('posted')->index();   // posted | cancelled
            $table->unsignedBigInteger('purchase_cost_bill_id')->nullable()->index(); // ditagih lewat tagihan vendor
            $table->unsignedBigInteger('cabang_id')->nullable()->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_cost_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_cost_id')->constrained('purchase_costs')->cascadeOnDelete();
            $table->unsignedBigInteger('invoice_item_id');
            $table->unsignedBigInteger('product_id')->index();
            $table->decimal('qty', 18, 4);
            $table->decimal('unit_idr', 18, 4);
            $table->decimal('goods_value_idr', 18, 2);
            $table->decimal('share_pct', 9, 6);
            $table->decimal('absorbed_idr', 18, 2);
            $table->decimal('per_unit_idr', 18, 6);
            $table->decimal('stock_qty', 18, 4)->default(0);
            $table->decimal('stock_idr', 18, 2)->default(0);             // ke Persediaan (HPP rata-rata stok tersisa)
            $table->decimal('sold_idr', 18, 2)->default(0);              // ke HPP penjualan (stok produk habis)
            $table->decimal('cost_before', 18, 4)->default(0);
            $table->decimal('cost_after', 18, 4)->default(0);
            $table->timestamps();
        });

        // Akun penampung 2100.20 (Liability, induk 2100); akun yang sudah ada tidak diubah
        if (! DB::table('chart_of_accounts')->where('code', '2100.20')->exists()) {
            DB::table('chart_of_accounts')->insert([
                'code' => '2100.20', 'name' => 'BIAYA PEMBELIAN BELUM DITAGIH', 'type' => 'Liability',
                'parent_id' => DB::table('chart_of_accounts')->where('code', '2100')->value('id'),
                'is_active' => true, 'is_current' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Akses: peran yang bisa membuka Invoice Pembelian mendapat aksi biaya landed cost + Tagihan Biaya Vendor
        AccessDefaults::ensurePermissions();
        $keys = collect(Access::allKeys())
            ->filter(fn ($k) => $k === 'pembelian.invoices.costs' || str_starts_with($k, 'pembelian.cost-bills.'))->values()->all();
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
                AccessManager::saveRoleKeys($role, [...$current, ...$add], 'update', 'Landed cost v2: biaya pembelian + Tagihan Biaya Vendor');
            }
        }
        Access::flush();
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_cost_allocations');
        Schema::dropIfExists('purchase_costs');
        Schema::dropIfExists('purchase_cost_bills');
        $id = DB::table('chart_of_accounts')->where('code', '2100.20')->value('id');
        if ($id && ! DB::table('journal_entries')->where('coa_id', $id)->exists()) {
            DB::table('chart_of_accounts')->where('id', $id)->delete();
        }
    }
};
