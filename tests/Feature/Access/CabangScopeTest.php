<?php

/**
 * Audit L2 (14 Des 2026): CabangScope dulu MELEWATI filter untuk user tanpa cabang_id, sehingga user operasional
 * tanpa cabang bisa melihat data SEMUA cabang. Celah ditutup: tanpa cabang & tanpa hak lintas cabang -> tidak melihat
 * apa pun. Lintas cabang hanya untuk centang "Semua" (manage_type=all) atau peran super (Owner/Super Admin/Admin).
 */

use App\Models\Cabang;
use App\Models\Driver;
use App\Models\User;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

function csUser(?int $cabangId, array $manageType, ?string $role = null): User
{
    $u = uniqid();
    $user = User::factory()->create([
        'email' => "cs_{$u}@example.test",
        'username' => "cs_{$u}",
        'cabang_id' => $cabangId,
        'manage_type' => $manageType,
    ]);
    if ($role) {
        $user->assignRole(Role::firstOrCreate(['name' => $role]));
    }

    return $user;
}

function csVisibleDrivers(): int
{
    return Driver::query()->count();
}

it('membatasi per cabang & menutup celah user tanpa cabang', function () {
    $a = Cabang::create(['kode' => 'CS-A', 'nama' => 'Cabang A', 'alamat' => 'Jl. A', 'telepon' => '0211', 'status' => true]);
    $b = Cabang::create(['kode' => 'CS-B', 'nama' => 'Cabang B', 'alamat' => 'Jl. B', 'telepon' => '0212', 'status' => true]);
    Driver::withoutGlobalScopes()->create(['name' => 'Sopir A', 'cabang_id' => $a->id]);
    Driver::withoutGlobalScopes()->create(['name' => 'Sopir B', 'cabang_id' => $b->id]);

    // Punya cabang + manage_type biasa: hanya cabangnya (perilaku lama, tidak berubah).
    actingAs(csUser($a->id, ['cabang'], 'Sales'));
    expect(csVisibleDrivers())->toBe(1);

    // Punya cabang + "Semua": lihat semua (perilaku lama).
    actingAs(csUser($a->id, ['all'], 'Sales'));
    expect(csVisibleDrivers())->toBe(2);

    // TANPA cabang + manage_type biasa + bukan super: dulu lihat SEMUA (celah), kini TIDAK melihat apa pun.
    actingAs(csUser(null, ['cabang'], 'Sales'));
    expect(csVisibleDrivers())->toBe(0);

    // TANPA cabang + "Semua": lintas cabang, lihat semua (tidak terkunci).
    actingAs(csUser(null, ['all'], 'Sales'));
    expect(csVisibleDrivers())->toBe(2);

    // TANPA cabang + peran super (Super Admin): lintas cabang, lihat semua (tidak terkunci).
    actingAs(csUser(null, ['cabang'], 'Super Admin'));
    expect(csVisibleDrivers())->toBe(2);
});
