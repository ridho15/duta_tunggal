<?php

use App\Providers\EventServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('web')
                ->group(base_path('routes/auth.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(\App\Http\Middleware\IncreaseMemoryLimit::class);
        // Checklist Peran & Hak Akses (27 Nov 2026): tolak route halaman/aksi yang tidak dicentang
        // Jam kerja sistem & lembur per peran (Pengaturan → Jam Kerja Sistem); nonaktif sampai Owner menyalakannya.
        // User nonaktif langsung dikeluarkan, termasuk sesi lama & cookie "Ingat saya" (24 Des 2026).
        $middleware->web(append: [\App\Http\Middleware\EnsureUserActive::class]);
        $middleware->web(append: [\App\Http\Middleware\EnforceWorkHours::class]);
        $middleware->web(append: [\App\Http\Middleware\EnforceAccess::class]);
        // DO & Surat Jalan dikunci untuk gudang yang sedang stock opname (Ko Handy 16 Des 2026).
        $middleware->web(append: [\App\Http\Middleware\LockWarehouseDuringOpname::class]);
        // Audit trail: IP, perangkat, halaman & aksi untuk setiap perubahan; satu simpan = satu kelompok (batch)
        $middleware->web(append: [\App\Http\Middleware\AuditRequestContext::class]);
        // Setujui / Tolak dari Dashboard Owner: kembali ke dashboard setelah aksi (lihat middleware).
        $middleware->web(append: [\App\Http\Middleware\ReturnToDashboard::class]);
        $middleware->api(\App\Http\Middleware\IncreaseMemoryLimit::class);
        // api/v1 memakai sesi login (grup web), jadi wajib token CSRF; axios mengirim X-XSRF-TOKEN otomatis (audit 24 Des 2026).
        // Hanya endpoint diagnostik bertoken yang dikecualikan.
        $middleware->validateCsrfTokens(except: ['api/diagnostik/*']);
        // Profiler request: tidak melakukan apa pun kecuali PERF_PROFILE=true (config/perf.php).
        // Global (bukan grup web/api) agar semua request terprofil.
        $middleware->append(\App\Http\Middleware\ProfileRequest::class);
        // Tautan lama /admin diarahkan ke Dashboard Blade.
        $middleware->append(\App\Http\Middleware\RedirectAdminToDashboard::class);
        // Header keamanan HTTP (config/ops.php; SECURITY_HEADERS=false untuk mematikan).
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', '*'));
    })
    ->withProviders([
        EventServiceProvider::class,
        \App\Providers\AuthServiceProvider::class,
    ])
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\App\Exceptions\ClosedPeriodException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson() || $request->header('X-Livewire')) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'error' => 'CLOSED_ACCOUNTING_PERIOD',
                ], 422);
            }

            return back()->withErrors(['date' => $e->getMessage()])->with('error', $e->getMessage());
        });

        // Spesifikasi UI/UX 6.6: error server tampil sebagai pesan umum + kode, detail hanya di log.
        // Kode (mis. SJ-500-7KQ2) memuat `error_ref` yang sama dengan entri log.
        $exceptions->context(fn () => ['error_ref' => \App\Support\ErrorCode::ref()]);

        $exceptions->render(function (\Throwable $e, \Illuminate\Http\Request $request) {
            if (config('app.debug')) {
                return null; // mode pengembangan: biarkan halaman error Laravel tampil
            }

            if ($e instanceof \Illuminate\Validation\ValidationException
                || $e instanceof \Illuminate\Auth\AuthenticationException) {
                return null;
            }

            $status = $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                ? $e->getStatusCode()
                : 500;

            if ($status < 500) {
                return null; // 403/404/419 memakai view resources/views/errors/{status}.blade.php
            }

            $code = \App\Support\ErrorCode::make($status, $request);
            $message = "Terjadi kesalahan sistem. Silakan hubungi admin (kode: {$code}).";

            if ($request->expectsJson() && ! $request->header('X-Livewire')) {
                return response()->json(['message' => $message, 'error_code' => $code], $status);
            }

            return response()
                ->view('errors.500', ['errorCode' => $code, 'status' => $status], $status)
                ->header('X-Error-Code', $code);
        });
    })->create();
