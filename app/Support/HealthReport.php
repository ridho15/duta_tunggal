<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Cek kesehatan mendalam (observability). Tiap cek: status ok|warn|fail + pesan sebab & solusi.
 * Dipakai endpoint /api/ops/health dan perintah ops:security-check.
 */
class HealthReport
{
    public const HEARTBEAT_KEY = 'ops:scheduler-heartbeat';

    /** @return array{status: string, checks: array<string, array{status: string, message: string}>} */
    public static function run(): array
    {
        $checks = [
            'database' => self::guard(fn () => self::database()),
            'cache' => self::guard(fn () => self::cache()),
            'disk' => self::guard(fn () => self::disk()),
            'queue' => self::guard(fn () => self::failedJobs()),
            'scheduler' => self::guard(fn () => self::scheduler()),
            'backup' => self::guard(fn () => self::statusFile(config('ops.backup_status_file'), config('ops.backup_max_age_hours') * 3600, 'Backup terakhir',
                'jalankan ops/backup/backup.sh dan periksa log/cron-nya')),
            'dr_test' => self::guard(fn () => self::statusFile(config('ops.dr_test_status_file'), config('ops.dr_test_max_age_days') * 86400, 'Latihan restore terakhir',
                'jalankan ops/backup/verify-restore.sh')),
        ];
        $states = array_column($checks, 'status');
        $status = in_array('fail', $states, true) ? 'fail' : (in_array('warn', $states, true) ? 'warn' : 'ok');

        return ['status' => $status, 'checks' => $checks];
    }

    private static function guard(callable $fn): array
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            return self::r('fail', 'Cek gagal: ' . $e->getMessage());
        }
    }

    private static function r(string $status, string $message): array
    {
        return ['status' => $status, 'message' => $message];
    }

    private static function database(): array
    {
        $t = microtime(true);
        DB::select('select 1');
        $ms = (int) round((microtime(true) - $t) * 1000);

        return $ms > 500 ? self::r('warn', "Database lambat ({$ms} ms). Solusi: cek beban server / query berat.") : self::r('ok', "Database terhubung ({$ms} ms).");
    }

    private static function cache(): array
    {
        $key = 'ops:health-probe';
        Cache::put($key, $v = (string) microtime(true), 30);

        return Cache::get($key) === $v ? self::r('ok', 'Cache baca/tulis normal.') : self::r('fail', 'Cache tidak menyimpan data. Solusi: cek driver CACHE_STORE dan izin folder storage.');
    }

    private static function disk(): array
    {
        $path = storage_path();
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);
        if (! $total || $free === false) {
            return self::r('warn', 'Ruang disk tidak terbaca.');
        }
        $pct = (int) floor($free / $total * 100);
        if (! is_writable(storage_path('logs'))) {
            return self::r('fail', 'Folder storage/logs tidak bisa ditulis. Solusi: perbaiki izin (chown www-data).');
        }

        return $pct < config('ops.disk_min_free_percent')
            ? self::r('warn', "Disk tersisa {$pct}%. Solusi: hapus log/backup lama atau tambah kapasitas.")
            : self::r('ok', "Disk tersisa {$pct}%.");
    }

    private static function failedJobs(): array
    {
        $table = config('queue.failed.table', 'failed_jobs');
        if (! Schema::hasTable($table)) {
            return self::r('ok', 'Tabel failed_jobs tidak ada (antrean tidak dipakai).');
        }
        $n = DB::table($table)->where('failed_at', '>=', now()->subDay())->count();

        return $n > 0 ? self::r('warn', "{$n} job gagal dalam 24 jam. Solusi: php artisan queue:failed lalu queue:retry.") : self::r('ok', 'Tidak ada job gagal 24 jam terakhir.');
    }

    private static function scheduler(): array
    {
        $at = Cache::get(self::HEARTBEAT_KEY);
        if (! $at) {
            return self::r('warn', 'Belum ada detak scheduler. Solusi: pasang cron "* * * * * php artisan schedule:run".');
        }
        $age = Carbon::parse($at)->diffInMinutes(now());

        return $age > config('ops.scheduler_max_age_minutes')
            ? self::r('fail', "Scheduler terakhir jalan {$age} menit lalu. Solusi: cek cron schedule:run.")
            : self::r('ok', 'Scheduler berjalan.');
    }

    private static function statusFile(?string $file, int $maxAgeSeconds, string $label, string $solution): array
    {
        if (! $file) {
            return self::r('warn', "{$label}: belum dikonfigurasi. Solusi: isi path file status di .env lalu {$solution}.");
        }
        if (! is_readable($file)) {
            return self::r('fail', "{$label}: file status tidak ditemukan. Solusi: {$solution}.");
        }
        $age = time() - (int) filemtime($file);
        $when = Carbon::createFromTimestamp(filemtime($file))->timezone(config('app.timezone'))->format('d M Y H:i');

        return $age > $maxAgeSeconds
            ? self::r('fail', "{$label}: {$when} (terlalu lama). Solusi: {$solution}.")
            : self::r('ok', "{$label}: {$when}.");
    }
}
