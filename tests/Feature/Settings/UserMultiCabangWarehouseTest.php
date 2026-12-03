<?php

/**
 * User bisa mengelola lebih dari 1 cabang / gudang, tapi bukan semua (Ko Handy 3 Des 2026).
 * users.cabang_id / warehouse_id = utama; cabang_user / user_warehouse = tambahan.
 */

use App\Models\Cabang;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\HpWarehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->cabangs = collect(['A', 'B', 'C'])->map(fn ($k) => Cabang::factory()->create(['kode' => "MC-$k", 'nama' => "Cabang $k", 'status' => 1]));
    $this->warehouses = $this->cabangs->map(fn ($c, $i) => Warehouse::withoutGlobalScopes()->create([
        'name' => "Gudang $i", 'kode' => "MCG-$i", 'cabang_id' => $c->id, 'location' => '-', 'tipe' => 'Besar', 'status' => 1,
    ]));

    $this->user = User::factory()->create([
        'manage_type' => ['cabang', 'warehouse'], 'cabang_id' => $this->cabangs[0]->id, 'warehouse_id' => $this->warehouses[0]->id,
    ]);
    $this->user->syncAssignments([$this->cabangs[1]->id], [$this->warehouses[1]->id]);
});

it('data dibatasi ke cabang utama + cabang tambahan', function () {
    $this->actingAs($this->user);
    $user = $this->user->fresh();

    expect($user->cabangIds())->toEqualCanonicalizing([$this->cabangs[0]->id, $this->cabangs[1]->id])
        ->and($user->canAccessCabang($this->cabangs[1]->id))->toBeTrue()
        ->and($user->canAccessCabang($this->cabangs[2]->id))->toBeFalse();

    // Model ber-CabangScope (Warehouse): hanya cabang A & B yang terlihat.
    $visible = Warehouse::query()->whereIn('id', $this->warehouses->pluck('id'))->pluck('id')->all();
    expect($visible)->toEqualCanonicalizing([$this->warehouses[0]->id, $this->warehouses[1]->id]);
});

it('layar gudang hanya menawarkan gudang utama + gudang tambahan', function () {
    $user = $this->user->fresh();
    $this->actingAs($user);

    expect(HpWarehouse::options($user)->pluck('id')->all())->toEqualCanonicalizing([$this->warehouses[0]->id, $this->warehouses[1]->id])
        ->and(HpWarehouse::canSwitch($user))->toBeTrue()
        ->and(HpWarehouse::allows($user, $this->warehouses[1]->id))->toBeTrue()
        ->and(HpWarehouse::allows($user, $this->warehouses[2]->id))->toBeFalse()
        ->and(HpWarehouse::currentId($user))->toBe($this->warehouses[0]->id);

    // Satu gudang saja: terkunci, tidak bisa berganti (perilaku lama).
    $user->syncAssignments([], []);
    $user = $user->fresh();
    expect(HpWarehouse::canSwitch($user))->toBeFalse()
        ->and(HpWarehouse::allows($user, $this->warehouses[1]->id))->toBeFalse();
});

it('admin menyimpan cabang & gudang tambahan lewat form user', function () {
    $admin = User::factory()->create(['manage_type' => ['all'], 'cabang_id' => $this->cabangs[0]->id]);
    $admin->assignRole(Role::firstOrCreate(['name' => 'Super Admin']));

    $payload = [
        'first_name' => 'Multi', 'last_name' => 'Cabang', 'username' => 'multi_cabang', 'email' => 'multi@example.com',
        'posisi' => 'Admin Gudang', 'password' => 'secret123', 'password_confirmation' => 'secret123',
        'manage_type' => ['cabang'], 'cabang_id' => '', 'warehouse_id' => '',
        'extra_cabang_ids' => [$this->cabangs[1]->id, $this->cabangs[2]->id],
        'extra_warehouse_ids' => [$this->warehouses[2]->id],
        'roles' => [Role::firstOrCreate(['name' => 'Warehouse Staff'])->name], 'status' => 1,
    ];
    $this->actingAs($admin)->post(route('settings.users.store'), $payload)->assertRedirect(route('settings.users.index'));

    $created = User::where('username', 'multi_cabang')->firstOrFail();
    // Utama kosong: tambahan pertama otomatis jadi utama.
    expect($created->cabang_id)->toBe($this->cabangs[1]->id)
        ->and($created->cabangIds())->toEqualCanonicalizing([$this->cabangs[1]->id, $this->cabangs[2]->id])
        ->and($created->warehouse_id)->toBe($this->warehouses[2]->id);

    $this->actingAs($admin)->get(route('settings.users.edit', $created))->assertOk()
        ->assertSee('Cabang Tambahan')->assertSee('name="extra_cabang_ids[]" value="' . $this->cabangs[2]->id . '"', false);

    $this->actingAs($admin)->put(route('settings.users.update', $created), array_merge($payload, [
        'password' => '', 'password_confirmation' => '', 'cabang_id' => $this->cabangs[0]->id, 'extra_cabang_ids' => [], 'extra_warehouse_ids' => [],
    ]))->assertRedirect(route('settings.users.index'));

    $created = $created->fresh();
    expect($created->cabangIds())->toBe([$this->cabangs[0]->id])
        ->and($created->warehouseIds())->toBe([]);   // gudang utama dikosongkan & tambahan dihapus
});
