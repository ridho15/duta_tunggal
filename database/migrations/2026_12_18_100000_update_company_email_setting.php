<?php

use App\Models\AppSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

// Ko Handy 18 Des 2026: email perusahaan di kop dokumen diganti admdt123@gmail.com
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('app_settings')) {
            AppSetting::set('company_email', 'admdt123@gmail.com', 'Email perusahaan di kop dokumen cetak');
        }
    }

    public function down(): void
    {
        // Nilai lama tidak dipulihkan; ubah lewat app_settings bila perlu.
    }
};
