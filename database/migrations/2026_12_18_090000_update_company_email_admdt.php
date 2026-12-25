<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Email kop dokumen diganti ke admdt123@gmail.com (Ko Handy 18 Des 2026). Hanya pengaturan yang masih berisi email lama
 * yang diubah; email lain yang sudah diatur admin dibiarkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('app_settings')->where('key', 'company_email')->where('value', 'admin@dutatunggal.co.id')
            ->update(['value' => 'admdt123@gmail.com', 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Tidak dikembalikan: email lama tidak lagi dipakai.
    }
};
