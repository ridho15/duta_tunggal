<?php

use App\Models\StockOpname;
use App\Models\User;
use App\Models\Warehouse;
use Spatie\Permission\Models\Role;

/**
 * 21 Des 2026: sesi opname yang dihapus (soft delete) masih memegang nomornya di indeks unik,
 * sehingga "Sesi Opname Baru" error 500 Duplicate entry OPN-YYYYMMDD-001.
 */
it('nomor opname berikutnya melewati nomor sesi yang sudah dihapus', function () {
    $wh = Warehouse::factory()->create(['status' => 1]);
    $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $user = User::factory()->create();
    $user->assignRole($role);
    $old = StockOpname::create([
        'opname_number' => 'OPN-'.now()->format('Ymd').'-001',
        'opname_date' => now()->toDateString(),
        'warehouse_id' => $wh->id,
        'status' => 'draft',
        'created_by' => $user->id,
    ]);
    $old->delete();

    expect(StockOpname::generateOpnameNumber())->toStartWith('OPN-'.now()->format('Ymd').'-002');

    $this->actingAs($user)->post(route('gudang.opname.store'), [
        'opname_number' => 'OPN-'.now()->format('Ymd').'-001',
        'suggested_number' => 'OPN-'.now()->format('Ymd').'-001',
        'opname_date' => now()->toDateString(),
        'warehouse_id' => $wh->id,
    ])->assertRedirect();

    expect(StockOpname::where('opname_number', 'like', 'OPN-'.now()->format('Ymd').'-002%')->exists())->toBeTrue();
});
