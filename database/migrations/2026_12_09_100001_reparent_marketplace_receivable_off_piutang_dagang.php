<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Laporan 9 Des 2026 (REC-266932): penerimaan customer biasa terjurnal ke 1121.01 PIUTANG TOKOPEDIA. Di server, akun
 * 1121 PIUTANG MARKET PLACE menginduk ke 1120 PIUTANG DAGANG (COA dibuat ulang 6 Des), sehingga 1120 dianggap akun induk
 * dan sistem turun ke sub-akun pertama. Standar bagan akun (lihat ChartOfAccountSeeder dan migration 2026_11_06_150000):
 * 1121/1122 menginduk ke 1100, dan 1120 adalah akun transaksi. Migration ini mengulang perbaikan itu.
 * Jurnal lama tidak diubah; koreksi saldo lama dilakukan akuntan lewat jurnal memorial.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dagang = DB::table('chart_of_accounts')->where('code', '1120')->whereNull('deleted_at')->first();
        if (! $dagang) {
            return;
        }
        $target = DB::table('chart_of_accounts')->whereIn('code', ['1100', '1000'])->whereNull('deleted_at')->orderByDesc('code')->first();
        if (! $target) {
            Log::warning('Migrasi 2026_12_09_100001: akun 1100/1000 tidak ditemukan, 1121 tetap menginduk ke 1120.');

            return;
        }

        $moved = DB::table('chart_of_accounts')
            ->where('parent_id', $dagang->id)
            ->where('code', 'not like', '1120.%')
            ->whereNull('deleted_at')
            ->update(['parent_id' => $target->id, 'updated_at' => now()]);

        if ($moved > 0) {
            Log::info("Migrasi 2026_12_09_100001: {$moved} akun dipindah dari induk 1120 ke {$target->code}.");
        }
    }

    public function down(): void
    {
        // Perbaikan struktur bagan akun ke standar; tidak dibalik.
    }
};
