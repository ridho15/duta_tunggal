<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header keamanan dasar (anti clickjacking, MIME sniffing, kebocoran referrer). Tidak mengubah isi halaman.
 * Matikan dengan SECURITY_HEADERS=false; HSTS hanya bila SECURITY_HSTS=true dan request HTTPS.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! config('ops.security_headers')) {
            return $response;
        }

        $headers = $response->headers;
        $defaults = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
            // CSP dasar: tanpa plugin/objek, base & form hanya ke situs sendiri, tidak bisa di-iframe situs lain.
            // script-src belum dibatasi karena halaman masih memakai script inline & Alpine (audit 24 Des 2026).
            'Content-Security-Policy' => "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'",
        ];
        foreach ($defaults as $name => $value) {
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }
        if (config('ops.hsts') && $request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=' . config('ops.hsts_max_age') . '; includeSubDomains');
        }
        $headers->remove('X-Powered-By');

        return $response;
    }
}
