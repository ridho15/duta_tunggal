<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    /**
     * Tampilkan halaman formulir login kustom ERP.
     */
    public function showLoginForm()
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        return view('auth.login');
    }

    /**
     * Proses otentikasi login pengguna.
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'login'    => ['required', 'string'],
            'password' => ['required', 'string'],
        ], [
            'login.required'    => 'Email atau Username wajib diisi.',
            'password.required' => 'Password wajib diisi.',
        ]);

        $this->ensureIsNotRateLimited($request);

        $loginInput = $credentials['login'];
        $password   = $credentials['password'];
        $remember   = $request->boolean('remember');

        // Tentukan apakah input berupa email atau username
        $fieldType = filter_var($loginInput, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

        $attempt = Auth::attempt([$fieldType => $loginInput, 'password' => $password], $remember);

        // Jika gagal dengan fieldType pertama, coba field alternatif jika ada
        if (! $attempt && $fieldType === 'username') {
            $attempt = Auth::attempt(['email' => $loginInput, 'password' => $password], $remember);
        }

        if (! $attempt) {
            RateLimiter::hit($this->throttleKey($request));

            throw ValidationException::withMessages([
                'login' => 'Email/Username atau password yang Anda masukkan salah.',
            ]);
        }

        if (\App\Http\Middleware\EnsureUserActive::isInactive(Auth::user())) {
            Auth::logout();
            throw ValidationException::withMessages(['login' => \App\Http\Middleware\EnsureUserActive::MESSAGE]);
        }

        RateLimiter::clear($this->throttleKey($request));
        $request->session()->regenerate();

        // "Ingat saya": sesi tetap masuk lewat cookie remember Laravel (sekitar 400 hari) dan, setelah keluar, nama login
        // terisi lagi di form. Hanya nama login yang disimpan (terenkripsi), tidak pernah password.
        if ($remember) {
            Cookie::queue('dt_login_name', $loginInput, 60 * 24 * 365);
        } else {
            Cookie::queue(Cookie::forget('dt_login_name'));
        }

        return redirect()->intended(route('dashboard'));
    }

    /**
     * Logout pengguna dari sesi aplikasi.
     */
    public function logout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Anda telah berhasil keluar dari sistem.');
    }

    /**
     * Pastikan request login belum melebihi batas percobaan.
     */
    protected function ensureIsNotRateLimited(Request $request): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey($request), 5)) {
            return;
        }

        $seconds = RateLimiter::availableIn($this->throttleKey($request));

        throw ValidationException::withMessages([
            'login' => "Terlalu banyak percobaan login. Silakan coba lagi dalam {$seconds} detik.",
        ]);
    }

    /**
     * Dapatkan throttle key untuk rate limiting.
     */
    protected function throttleKey(Request $request): string
    {
        return Str::transliterate(Str::lower($request->input('login', '')).'|'.$request->ip());
    }
}
