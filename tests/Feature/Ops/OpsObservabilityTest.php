<?php

/**
 * Observability & keamanan opsional (29 Nov 2026): /api/ops/health (mati tanpa token), header keamanan,
 * dan ops:security-check (pemindai web shell di folder unggahan).
 */

use App\Support\HealthReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

it('health endpoint mati tanpa HEALTH_TOKEN, menolak token salah, dan melaporkan cek', function () {
    config(['ops.health_token' => null]);
    $this->getJson('/api/ops/health')->assertNotFound();

    config(['ops.health_token' => 'rahasia-uji-1234567890']);
    $this->getJson('/api/ops/health')->assertUnauthorized();
    $this->withToken('salah')->getJson('/api/ops/health')->assertUnauthorized();

    Cache::put(HealthReport::HEARTBEAT_KEY, now()->toIso8601String(), 60);
    $res = $this->withToken('rahasia-uji-1234567890')->getJson('/api/ops/health');
    expect($res->status())->toBeIn([200, 503]);
    $res->assertJsonStructure(['status', 'time', 'checks' => ['database' => ['status', 'message'], 'cache', 'disk', 'queue', 'scheduler', 'backup', 'dr_test']])
        ->assertJsonPath('checks.database.status', 'ok')
        ->assertJsonPath('checks.scheduler.status', 'ok')
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('umur file status backup: segar = ok, lama = fail', function () {
    $f = storage_path('framework/testing/LAST_SUCCESS');
    File::ensureDirectoryExists(dirname($f));
    File::put($f, 'ok');
    config(['ops.backup_status_file' => $f, 'ops.backup_max_age_hours' => 26]);
    expect(HealthReport::run()['checks']['backup']['status'])->toBe('ok');

    touch($f, time() - 30 * 3600);
    clearstatcache();
    expect(HealthReport::run()['checks']['backup']['status'])->toBe('fail');
    File::delete($f);
});

it('header keamanan terpasang; HSTS hanya bila diaktifkan', function () {
    $res = $this->get('/login');
    $res->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')->assertHeaderMissing('Strict-Transport-Security');

    config(['ops.security_headers' => false]);
    $this->get('/login')->assertHeaderMissing('X-Frame-Options');
});

it('ops:security-check menandai web shell di folder unggahan', function () {
    $dir = storage_path('framework/testing/scan-uji');
    File::ensureDirectoryExists($dir);
    config(['ops.scan_paths' => ['storage/framework/testing/scan-uji'], 'ops.clamav' => false]);
    File::put("$dir/nota.jpg", "\xFF\xD8\xFF\xE0 gambar biasa");

    $this->artisan('ops:security-check', ['--no-health' => true, '--json' => true])
        ->expectsOutputToContain('Tidak ada skrip / web shell');

    File::put("$dir/foto.jpg", 'GIF89a' . '<' . '?php echo "uji"; ?' . '>');
    File::put("$dir/shell.phtml", 'x');
    $this->artisan('ops:security-check', ['--no-health' => true])
        ->expectsOutputToContain('foto.jpg (berisi kode PHP)')
        ->assertExitCode(1);

    File::deleteDirectory($dir);
});
