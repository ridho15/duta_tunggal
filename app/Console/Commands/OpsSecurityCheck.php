<?php

namespace App\Console\Commands;

use App\Support\HealthReport;
use Illuminate\Console\Command;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

/**
 * Audit keamanan & kesehatan server (HANYA MEMBACA, tidak mengubah apa pun):
 * konfigurasi produksi, password bawaan, izin .env, file mencurigakan (web shell) di folder unggahan,
 * pindai ClamAV opsional, dan cek kesehatan (DB, disk, scheduler, umur backup & latihan DR).
 * Exit code 1 bila ada temuan "fail" sehingga bisa dipakai cron / CI untuk alarm.
 */
class OpsSecurityCheck extends Command
{
    protected $signature = 'ops:security-check {--json : Keluaran JSON} {--no-health : Lewati cek kesehatan}';

    protected $description = 'Audit keamanan & kesehatan server (hanya membaca)';

    private const WEAK_PASSWORDS = ['', 'secret', 'password', 'root', 'change-me-root', 'changeme', '123456', 'duta_tunggal'];

    private const EXECUTABLE_EXT = ['php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'shtml', 'cgi', 'pl', 'py', 'sh', 'asp', 'aspx', 'jsp'];

    /** @var array<int, array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    public function handle(): int
    {
        $this->configChecks();
        $this->uploadScan();
        $this->clamav();
        if (! $this->option('no-health')) {
            foreach (HealthReport::run()['checks'] as $name => $c) {
                $this->add($c['status'], "health:{$name}", $c['message']);
            }
        }

        $fail = collect($this->rows)->contains(fn ($r) => $r[0] === 'fail');
        if ($this->option('json')) {
            $this->line(json_encode(['status' => $fail ? 'fail' : 'ok', 'checks' => array_map(fn ($r) => ['status' => $r[0], 'check' => $r[1], 'message' => $r[2]], $this->rows)],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['Status', 'Cek', 'Hasil / solusi'], array_map(fn ($r) => [strtoupper($r[0]), $r[1], $r[2]], $this->rows));
            $fail ? $this->error('Ada temuan FAIL. Tindak lanjuti sesuai kolom solusi.') : $this->info('Tidak ada temuan FAIL.');
        }

        return $fail ? self::FAILURE : self::SUCCESS;
    }

    private function add(string $status, string $check, string $message): void
    {
        $this->rows[] = [$status, $check, $message];
    }

    private function configChecks(): void
    {
        $prod = app()->environment('production');
        $this->add($prod ? 'ok' : 'warn', 'app.env', 'APP_ENV=' . app()->environment() . ($prod ? '.' : '. Solusi: server publik harus APP_ENV=production.'));
        $this->add(config('app.debug') ? 'fail' : 'ok', 'app.debug', config('app.debug')
            ? 'APP_DEBUG=true: halaman error membocorkan kode & konfigurasi. Solusi: set APP_DEBUG=false lalu php artisan config:cache.'
            : 'APP_DEBUG=false.');
        $this->add(config('app.key') ? 'ok' : 'fail', 'app.key', config('app.key') ? 'APP_KEY terisi.' : 'APP_KEY kosong. Solusi: php artisan key:generate (sekali, simpan cadangannya).');

        $conn = config('database.default');
        $pw = (string) config("database.connections.{$conn}.password");
        $weak = in_array(strtolower($pw), self::WEAK_PASSWORDS, true) || strlen($pw) < 12;
        $this->add($weak ? 'fail' : 'ok', 'db.password', $weak
            ? 'Password database lemah / bawaan. Solusi: ganti dengan password acak ≥ 16 karakter (DB & .env), lalu config:cache.'
            : 'Password database tidak memakai nilai bawaan.');

        $https = str_starts_with((string) config('app.url'), 'https://');
        $secure = (bool) config('session.secure');
        $this->add($https && ! $secure ? 'warn' : 'ok', 'session.secure', $https && ! $secure
            ? 'Cookie sesi belum Secure padahal situs HTTPS. Solusi: SESSION_SECURE_COOKIE=true.'
            : 'Pengaturan cookie sesi sesuai.');

        $env = base_path('.env');
        if (is_file($env)) {
            $mode = fileperms($env) & 0o777;
            $this->add($mode & 0o007 ? 'warn' : 'ok', 'env.permission', $mode & 0o007
                ? sprintf('.env bisa dibaca semua user (%o). Solusi: chmod 640 .env.', $mode)
                : sprintf('Izin .env %o.', $mode));
        }
    }

    /** Folder unggahan & public tidak boleh berisi skrip (web shell); file gambar/PDF tidak boleh berisi kode PHP. */
    private function uploadScan(): void
    {
        $found = [];
        foreach (config('ops.scan_paths', []) as $rel) {
            $dir = base_path($rel);
            if (! is_dir($dir)) {
                continue;
            }
            $finder = (new Finder)->files()->in($dir)->ignoreDotFiles(false)->exclude(['build', 'vendor'])->size('< 20M');
            foreach ($finder as $file) {
                $path = $rel . '/' . $file->getRelativePathname();
                if ($path === 'public/index.php') {
                    continue;
                }
                $ext = strtolower($file->getExtension());
                if (in_array($ext, self::EXECUTABLE_EXT, true) || $file->getFilename() === '.htaccess' && $rel !== 'public') {
                    $found[] = $path;

                    continue;
                }
                $head = (string) @file_get_contents($file->getPathname(), false, null, 0, 262144);
                if (preg_match('/<\?php|<\?=|\beval\s*\(\s*(base64_decode|gzinflate|str_rot13)/i', $head)) {
                    $found[] = $path . ' (berisi kode PHP)';
                }
            }
        }
        $this->add($found ? 'fail' : 'ok', 'upload.scan', $found
            ? 'File mencurigakan: ' . implode(', ', array_slice($found, 0, 10)) . (count($found) > 10 ? ' (+' . (count($found) - 10) . ')' : '')
                . '. Solusi: periksa manual, pindahkan ke karantina (jangan dibuka), ganti password, cek log akses.'
            : 'Tidak ada skrip / web shell di folder unggahan & public.');
    }

    private function clamav(): void
    {
        if (! config('ops.clamav')) {
            $this->add('warn', 'antimalware.clamav', 'ClamAV tidak aktif. Solusi: apt install clamav, freshclam, lalu OPS_CLAMAV=true.');

            return;
        }
        $paths = array_values(array_filter(array_map('base_path', config('ops.scan_paths', [])), 'is_dir'));
        $p = new Process(array_merge(['clamscan', '-r', '-i', '--no-summary'], $paths));
        $p->setTimeout(1800);
        try {
            $p->run();
        } catch (\Throwable $e) {
            $this->add('fail', 'antimalware.clamav', 'clamscan tidak bisa dijalankan: ' . $e->getMessage() . '. Solusi: pastikan paket clamav terpasang.');

            return;
        }
        match ($p->getExitCode()) {
            0 => $this->add('ok', 'antimalware.clamav', 'ClamAV: bersih.'),
            1 => $this->add('fail', 'antimalware.clamav', 'ClamAV menemukan malware: ' . trim(mb_substr($p->getOutput(), 0, 500)) . '. Solusi: karantina file & investigasi.'),
            default => $this->add('fail', 'antimalware.clamav', 'clamscan error: ' . trim(mb_substr($p->getErrorOutput(), 0, 300)) . '. Solusi: jalankan freshclam / cek instalasi.'),
        };
    }
}
