<?php

namespace App\Http\Middleware;

use App\Support\WorkHours;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Di luar jam kerja (lihat App\Support\WorkHours) user dikeluarkan dan diarahkan ke halaman login dengan alasannya.
 */
class EnforceWorkHours
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || $request->routeIs('login', 'logout')) {
            return $next($request);
        }

        $message = WorkHours::denialFor($user);
        if ($message === null) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'message' => $message], 403);
        }

        return redirect()->route('login')->withErrors(['login' => $message]);
    }
}
