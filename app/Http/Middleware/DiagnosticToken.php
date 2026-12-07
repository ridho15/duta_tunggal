<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/** Gerbang /api/diagnostik: token Bearer dari DIAGNOSTIC_TOKEN; tanpa token yang sah fitur dianggap tidak ada. */
class DiagnosticToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('diagnostics.token');
        if (mb_strlen($token) < (int) config('diagnostics.min_token_length', 32)) {
            abort(404);
        }

        $given = (string) $request->bearerToken();
        if ($given === '' || ! hash_equals($token, $given)) {
            Log::warning('diagnostik: token ditolak', ['ip' => $request->ip(), 'path' => $request->path()]);

            return response()->json(['message' => 'Token diagnostik salah atau tidak dikirim.'], 401);
        }

        Log::info('diagnostik: akses', ['ip' => $request->ip(), 'path' => $request->path(), 'query' => $request->query()]);

        return $next($request);
    }
}
