<?php

namespace App\Http\Middleware;

use App\Support\AuditTrail;
use Closure;
use Illuminate\Http\Request;
use Spatie\Activitylog\Facades\LogBatch;
use Symfony\Component\HttpFoundation\Response;

/**
 * Jejak audit per request: semua perubahan dalam satu kali simpan (mis. SO + barangnya) dikelompokkan dalam satu batch,
 * dan setiap catatan menyimpan IP, perangkat, halaman, serta tombol/aksi (route) yang dipakai.
 */
class AuditRequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        AuditTrail::setContext([
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            'method' => $request->method(),
            'url' => mb_substr($request->fullUrl(), 0, 500),
            'route' => $request->route()?->getName(),
            'referer' => mb_substr((string) $request->headers->get('referer'), 0, 500) ?: null,
        ]);

        $writes = ! $request->isMethodSafe();
        if ($writes && ! LogBatch::isOpen()) {
            LogBatch::startBatch();
        }

        try {
            return $next($request);
        } finally {
            if ($writes && LogBatch::isOpen()) {
                LogBatch::endBatch();
            }
            AuditTrail::setContext(null);
        }
    }
}
