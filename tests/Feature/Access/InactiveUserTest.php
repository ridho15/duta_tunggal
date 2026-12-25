<?php

/**
 * Ko Handy 24 Des 2026: user yang dinonaktifkan tetap bisa memakai sistem.
 * Sekarang: tidak bisa login, dan sesi yang sedang berjalan keluar di klik berikutnya.
 */

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

it('user nonaktif tidak bisa login', function () {
    User::factory()->create(['username' => 'nonaktif1', 'password' => Hash::make('rahasia123'), 'status' => 0]);

    $this->post(route('login'), ['login' => 'nonaktif1', 'password' => 'rahasia123'])
        ->assertSessionHasErrors('login');
    $this->assertGuest();
});

it('sesi user yang dinonaktifkan Owner langsung berakhir', function () {
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $owner = User::factory()->create(['status' => 1]);
    $owner->assignRole('Super Admin');
    $staff = User::factory()->create(['status' => 1]);

    $this->actingAs($staff)->get(route('dashboard'))->assertOk();

    $this->actingAs($owner)->post(route('settings.users.toggle-active', $staff))->assertRedirect();
    expect((int) $staff->fresh()->status)->toBe(0);

    $this->actingAs($staff->fresh())->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});
