<?php

namespace App\Console\Commands;

use App\Services\LegacyUserMigrationService;
use Illuminate\Console\Command;

class LegacyImportUsers extends Command
{
    protected $signature = 'legacy:import-users
        {source : Nama sumber di config/legacy.php (mis. inventory_cab)}
        {--execute : Tulis data ke tabel users V2. Tanpa opsi ini hanya simulasi}';

    protected $description = 'Impor akun pengguna dari database V1 (*_users + *_levels) ke tabel users V2 beserta peran';

    public function handle(LegacyUserMigrationService $service): int
    {
        $source = (string) $this->argument('source');
        $execute = (bool) $this->option('execute');

        $stats = $service->import($source, $execute);
        $mode = $execute ? 'EKSEKUSI' : 'SIMULASI';
        $unmapped = $stats['unmapped_levels'] ? json_encode($stats['unmapped_levels']) : '0';
        $this->info("[{$mode}] Impor user {$source}: total={$stats['total']}, baru={$stats['created']}, update={$stats['updated']}, aktif={$stats['active']}, nonaktif={$stats['inactive']}, email_sintetik={$stats['synthetic_email']}, role_terpetakan={$stats['role_mapped']}, level_tak_terpetakan={$unmapped}, bcrypt_prefixed={$stats['bcrypt_prefixed']}.");

        return self::SUCCESS;
    }
}
