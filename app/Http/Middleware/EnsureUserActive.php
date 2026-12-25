<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * User yang dinonaktifkan di Pengaturan User langsung keluar di klik berikutnya, termasuk sesi lama
 * dan cookie "Ingat saya" (Ko Handy 24 Des 2026: penonaktifan sebelumnya tidak berpengaruh).
 */
class EnsureUserActive
{
    public const MESSAGE = 'Akun Anda sudah dinonaktifkan. Hubungi Owner atau admin untuk mengaktifkannya kembali.';

    /** Hanya status 0 yang berarti nonaktif; kolom kosong ikut bawaan database (aktif). */
    public static function isInactive($user): bool
    {
        return $user->status !== null && (int) $user->status === 0;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! self::isInactive($user) || $request->routeIs('login', 'logout')) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'message' => self::MESSAGE], 403);
        }

        return redirect()->route('login')->withErrors(['login' => self::MESSAGE]);
    }
}
