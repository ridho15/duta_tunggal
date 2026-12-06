<?php

namespace App\Providers;

use App\Events\TransferPosted;
use App\Listeners\AutoCreateBankReconciliation;
use Illuminate\Support\ServiceProvider;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use App\Listeners\LogSuccessfulLogin;
use App\Listeners\LogLogout;

class EventServiceProvider extends ServiceProvider
{
    protected $listen = [
        Login::class => [
            LogSuccessfulLogin::class,
        ],
        Logout::class => [
            LogLogout::class
        ],
        TransferPosted::class => [
            AutoCreateBankReconciliation::class,
        ],
    ];
    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Audit trail: percobaan login gagal (tanpa password; hanya identitas yang diketik)
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Failed::class, function (\Illuminate\Auth\Events\Failed $event) {
            $login = (string) ($event->credentials['email'] ?? $event->credentials['login'] ?? $event->credentials['username'] ?? '');
            // Pelaku tidak diketahui (password salah); akun yang dicoba disimpan terpisah, bukan sebagai pelaku
            activity()
                ->event('login_failed')
                ->withProperties(['login' => mb_substr($login, 0, 100), 'account_user_id' => $event->user?->getAuthIdentifier(), 'context' => \App\Support\AuditTrail::context()])
                ->log('Login gagal');
        });
    }
}
