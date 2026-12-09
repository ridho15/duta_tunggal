<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Laporan 9 Des 2026: penerimaan customer biasa terjurnal ke 1121.01 PIUTANG TOKOPEDIA. Akun 1120 PIUTANG DAGANG adalah induk
 * (anaknya 1121 PIUTANG MARKET PLACE), dan sistem turun ke sub-akun pertama = Tokopedia. Migration ini menambah sub-akun transaksi
 * 1120.01 PIUTANG DAGANG di bawah 1120 bila belum ada sub-akun "1120.xx", sehingga piutang dagang punya akun sendiri.
 * Tidak mengubah jurnal lama; koreksi saldo lama dilakukan akuntan lewat jurnal memorial.
 */
return new class extends Migration
{
    public function up(): void
    {
        $parent = DB::table('chart_of_accounts')->where('code', '1120')->whereNull('deleted_at')->first();
        if (! $parent) {
            return;
        }
        $hasChildren = DB::table('chart_of_accounts')->where('parent_id', $parent->id)->where('id', '!=', $parent->id)->whereNull('deleted_at')->exists();
        $hasOwnLeaf = DB::table('chart_of_accounts')->where('code', 'like', '1120.%')->exists();
        if (! $hasChildren || $hasOwnLeaf) {
            return;   // 1120 sudah akun transaksi, atau sub-akun 1120.xx sudah ada
        }

        DB::table('chart_of_accounts')->insert([
            'code' => '1120.01',
            'name' => 'PIUTANG DAGANG',
            'type' => $parent->type ?: 'Asset',
            'parent_id' => $parent->id,
            'is_active' => true,
            'is_cash_bank' => false,
            'is_current' => $parent->is_current,
            'description' => 'Piutang dagang customer (bukan marketplace). Dibuat otomatis 9 Des 2026.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $id = DB::table('chart_of_accounts')->where('code', '1120.01')->where('description', 'like', '%Dibuat otomatis 9 Des 2026%')->value('id');
        if ($id && ! DB::table('journal_entries')->where('coa_id', $id)->exists()) {
            DB::table('chart_of_accounts')->where('id', $id)->delete();
        }
    }
};
