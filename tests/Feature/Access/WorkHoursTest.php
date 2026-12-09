<?php

/**
 * Jam kerja sistem & lembur per peran (Rey 9 Des 2026): di luar jam kerja sistem tidak bisa dibuka,
 * hari libur tertutup penuh, lembur per peran sampai jam tertentu, Owner tidak dibatasi.
 */

use App\Models\User;
use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\WorkHours;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->ctx = stkContext();
    AccessDefaults::ensurePermissions();
    $this->owner = $this->ctx['user'];
    $this->owner->syncRoles([Role::findByName('Owner')]);
    $this->sales = User::factory()->create(['cabang_id' => $this->owner->cabang_id, 'manage_type' => ['all']]);
    $this->sales->assignRole('Sales');
    Access::flush();
    WorkHours::forget();
    // Senin 7 Des 2026; Minggu 13 Des 2026
    $this->monday = '2026-12-07';
    $this->sunday = '2026-12-13';
});

afterEach(fn () => Carbon::setTestNow());

function workDays(): array
{
    $days = [];
    foreach (range(1, 7) as $d) {
        $days[$d] = ['start' => '08:00', 'end' => '17:00'] + ($d <= 6 ? ['open' => '1'] : []);
    }

    return $days;
}

function enableWorkHours($test): void
{
    Carbon::setTestNow(Carbon::parse($test->monday . ' 10:00'));
    $test->actingAs($test->owner)->put(route('settings.work-hours.update'), ['enabled' => '1', 'days' => workDays()])
        ->assertRedirect(route('settings.work-hours.edit'));
    auth()->logout();
}

it('nonaktif secara default: sistem bisa dibuka kapan saja', function () {
    Carbon::setTestNow(Carbon::parse($this->sunday . ' 23:00'));
    $this->actingAs($this->sales)->get(route('penjualan.so.index'))->assertOk();
});

it('di luar jam kerja user dikeluarkan ke login dengan alasan; di dalam jam kerja bisa', function () {
    enableWorkHours($this);

    Carbon::setTestNow(Carbon::parse($this->monday . ' 10:00'));
    $this->actingAs($this->sales)->get(route('penjualan.so.index'))->assertOk();

    Carbon::setTestNow(Carbon::parse($this->monday . ' 17:30'));
    $this->actingAs($this->sales)->get(route('penjualan.so.index'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['login']);
    expect(session('errors')->first('login'))->toContain('jam kerja Senin 08:00–17:00');
    $this->assertGuest();

    Carbon::setTestNow(Carbon::parse($this->monday . ' 07:59'));
    $this->actingAs($this->sales)->getJson(route('penjualan.so.index'))->assertForbidden();
});

it('hari libur tertutup penuh, termasuk lembur', function () {
    enableWorkHours($this);

    Carbon::setTestNow(Carbon::parse($this->sunday . ' 10:00'));
    $this->actingAs($this->sales)->get(route('penjualan.so.index'))->assertRedirect(route('login'));
    expect(session('errors')->first('login'))->toContain('hari Minggu libur');

    $this->actingAs($this->owner)->put(route('settings.roles.work-hours.update', Role::findByName('Sales')), [
        'overtime' => '1', 'overtime_until' => '20:00',
    ])->assertSessionHasErrors(['overtime_until']);
});

it('lembur per peran membuka sistem sampai jam yang diisi, hanya hari itu dan hanya peran itu', function () {
    enableWorkHours($this);
    $gudang = User::factory()->create(['cabang_id' => $this->owner->cabang_id, 'manage_type' => ['all']]);
    $gudang->assignRole('Warehouse Staff');

    Carbon::setTestNow(Carbon::parse($this->monday . ' 16:00'));
    $this->actingAs($this->owner)->put(route('settings.roles.work-hours.update', Role::findByName('Sales')), [
        'overtime' => '1', 'overtime_until' => '20:00', 'overtime_note' => 'Kejar target akhir bulan',
    ])->assertSessionHasNoErrors();
    auth()->logout();

    Carbon::setTestNow(Carbon::parse($this->monday . ' 19:30'));
    $this->actingAs($this->sales)->get(route('penjualan.so.index'))->assertOk();
    $this->actingAs($gudang)->get(route('dashboard'))->assertRedirect(route('login'));

    Carbon::setTestNow(Carbon::parse($this->monday . ' 20:00'));
    $this->actingAs($this->sales)->get(route('penjualan.so.index'))->assertRedirect(route('login'));

    // Besoknya lembur tidak berlaku lagi
    Carbon::setTestNow(Carbon::parse('2026-12-08 19:30'));
    $this->actingAs($this->sales)->get(route('penjualan.so.index'))->assertRedirect(route('login'));
});

it('jadwal khusus peran menggantikan jadwal umum', function () {
    enableWorkHours($this);
    $days = workDays();
    $days[1] = ['open' => '1', 'start' => '06:00', 'end' => '22:00'];

    Carbon::setTestNow(Carbon::parse($this->monday . ' 10:00'));
    $this->actingAs($this->owner)->put(route('settings.roles.work-hours.update', Role::findByName('Sales')), [
        'use_custom' => '1', 'days' => $days,
    ])->assertSessionHasNoErrors();
    auth()->logout();

    Carbon::setTestNow(Carbon::parse($this->monday . ' 21:00'));
    $this->actingAs($this->sales)->get(route('penjualan.so.index'))->assertOk();
});

it('Owner tidak dibatasi dan hanya Owner / Super Admin yang bisa mengatur', function () {
    enableWorkHours($this);

    Carbon::setTestNow(Carbon::parse($this->sunday . ' 23:00'));
    $this->actingAs($this->owner)->get(route('settings.work-hours.edit'))->assertOk()->assertSee('Jam Kerja Sistem');
    $this->get(route('settings.roles.edit', Role::findByName('Sales')))->assertOk()->assertSee('Lembur hari ini');

    Carbon::setTestNow(Carbon::parse($this->monday . ' 10:00'));
    $this->actingAs($this->sales)->get(route('settings.work-hours.edit'))->assertForbidden();
    $this->put(route('settings.work-hours.update'), ['days' => workDays()])->assertForbidden();
});

it('jam tutup harus setelah jam buka', function () {
    $days = workDays();
    $days[2] = ['open' => '1', 'start' => '17:00', 'end' => '08:00'];
    $this->actingAs($this->owner)->put(route('settings.work-hours.update'), ['enabled' => '1', 'days' => $days])
        ->assertSessionHasErrors(['days.2.end']);
});
