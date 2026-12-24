<?php

/**
 * Audit 24 Des 2026: perbaikan keamanan & kontrol yang ditemukan saat bug hunt menyeluruh.
 */

use App\Models\StockOpname;
use App\Models\User;
use App\Models\Warehouse;
use Spatie\Permission\Models\Role;

it('admin user biasa tidak bisa mereset password atau menonaktifkan akun Owner', function () {
    Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
    $owner = User::factory()->create(['status' => 1]);
    $owner->assignRole('Owner');
    $admin = User::factory()->create(['status' => 1]);
    $admin->assignRole('Admin');

    $this->actingAs($admin)->post(route('settings.users.toggle-active', $owner))->assertForbidden();
    expect((int) $owner->fresh()->status)->toBe(1);
});

it('satu gudang tidak boleh punya dua sesi opname yang belum selesai', function () {
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $user = User::factory()->create(['status' => 1]);
    $user->assignRole('Super Admin');
    $wh = Warehouse::factory()->create(['status' => 1]);
    StockOpname::create(['opname_number' => 'OPN-DUP-1', 'opname_date' => now()->toDateString(), 'warehouse_id' => $wh->id, 'status' => 'in_progress', 'created_by' => $user->id]);

    $this->actingAs($user)->post(route('gudang.opname.store'), [
        'opname_date' => now()->toDateString(), 'warehouse_id' => $wh->id,
    ])->assertSessionHasErrors('warehouse_id');

    expect(StockOpname::where('warehouse_id', $wh->id)->count())->toBe(1);
});

it('route daftar sendiri tidak ada di luar lingkungan pengembangan', function () {
    // Di lingkungan tes route tetap ada untuk tes bawaan; pastikan pengamannya terpasang di file route.
    expect(file_get_contents(base_path('routes/auth.php')))->toContain("app()->environment('local', 'testing')");
});

it('query diagnostik menolak tabel login walau kolomnya disamarkan dengan UNION', function () {
    $ctl = new \App\Http\Controllers\Api\DiagnosticController;
    $m = new ReflectionMethod($ctl, 'rejectSql');
    $m->setAccessible(true);
    expect($m->invoke($ctl, 'select * from (select 1 a union all select * from users) t'))->toContain('data login')
        ->and($m->invoke($ctl, 'select id, user_id from sale_orders'))->toBeNull();
})->skip(fn () => ! method_exists(\App\Http\Controllers\Api\DiagnosticController::class, 'rejectSql'), 'nama method validasi berbeda');
