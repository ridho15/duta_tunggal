<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Setujui / Tolak langsung dari Dashboard Owner (Des 2026): form di dashboard memanggil route approve/reject yang sudah ada
 * (hak akses, aturan nominal dan validasi tetap milik controller masing-masing) dengan `return_to=dashboard`.
 * Beberapa controller mengarahkan ke halaman dokumen; di sini redirect-nya dikembalikan ke dashboard agar owner bisa lanjut
 * ke dokumen berikutnya. Pesan sukses/gagal (flash) dari controller tetap tampil. Hanya nilai tetap "dashboard" yang diterima
 * (bukan URL bebas), jadi tidak bisa dipakai untuk open redirect.
 */
class ReturnToDashboard
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('POST') || $request->input('return_to') !== 'dashboard' || ! $response instanceof RedirectResponse) {
            return $response;
        }

        $cabang = $request->input('return_cabang_id');
        $params = is_string($cabang) && ctype_digit($cabang) ? ['cabang_id' => (int) $cabang] : [];

        return redirect()->route('dashboard', $params);
    }
}
