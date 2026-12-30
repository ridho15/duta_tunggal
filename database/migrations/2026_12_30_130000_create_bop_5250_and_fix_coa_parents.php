<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 1. Rapikan parent_id 2160.05 (Titipan Belum Teridentifikasi) agar menginduk ke 2160 (HUTANG LAIN LAIN).
 *    Pada install baru, migrasi 2026_12_14_160000 berjalan sebelum ChartOfAccountSeeder sehingga parent_id sempat NULL.
 * 2. Tambahkan akun leaf 5250 - BIAYA OVERHEAD PRODUKSI (BOP) di bawah 5200 (HPP BARANG PRODUKSI)
 *    dan alihkan produk yang default overhead-nya menunjuk akun induk 6000 (BIAYA) ke 5250.
 *    Reklasifikasi jurnal historis (bila ada) dilakukan terpisah setelah backup terverifikasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. Reparent 2160.05 -> 2160 bila parent_id masih NULL
        $parent2160 = DB::table('chart_of_accounts')->where('code', '2160')->whereNull('deleted_at')->first();
        if ($parent2160) {
            DB::table('chart_of_accounts')
                ->where('code', config('coa.unidentified_deposit', '2160.05'))
                ->whereNull('parent_id')
                ->whereNull('deleted_at')
                ->update(['parent_id' => $parent2160->id, 'updated_at' => now()]);
        }

        // 2. Pastikan akun leaf 5250 - BIAYA OVERHEAD PRODUKSI (BOP) tersedia di bawah 5200
        $parent5200 = DB::table('chart_of_accounts')->where('code', '5200')->whereNull('deleted_at')->first();
        $bop5250 = DB::table('chart_of_accounts')->where('code', '5250')->whereNull('deleted_at')->first();
        if (! $bop5250) {
            $bopId = DB::table('chart_of_accounts')->insertGetId([
                'code' => '5250',
                'name' => 'BIAYA OVERHEAD PRODUKSI (BOP)',
                'type' => 'Expense',
                'parent_id' => $parent5200?->id,
                'is_active' => true,
                'is_cash_bank' => false,
                'is_current' => null,
                'opening_balance' => 0,
                'debit' => 0,
                'credit' => 0,
                'ending_balance' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $bopId = $bop5250->id;
        }

        // 3. Alihkan products.manufacturing_overhead_coa_id dari akun induk 6000 -> 5250
        $parent6000 = DB::table('chart_of_accounts')->where('code', '6000')->whereNull('deleted_at')->first();
        if ($parent6000 && $bopId) {
            DB::table('products')
                ->where('manufacturing_overhead_coa_id', $parent6000->id)
                ->update(['manufacturing_overhead_coa_id' => $bopId, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Perbaikan integritas bagan akun ke standar leaf; tidak dibalik.
    }
};
