<?php

namespace App\Listeners;

class LogLogout
{
    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(object $event): void
    {
        activity()
            ->causedBy($event->user)
            ->withProperties(['context' => \App\Support\AuditTrail::context(),
                'ip' => request()->ip(),
            ])
            ->log('User logout');
    }
}
