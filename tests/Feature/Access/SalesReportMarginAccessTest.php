<?php

use App\Exports\SalesReportExport;
use App\Models\User;
use App\Services\Reports\SalesReportService;
use App\Support\Access;
use App\Support\AccessDefaults;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

// Keputusan Ko Handy 15 Des 2026: HPP, margin & laba kotor Laporan Penjualan hanya untuk akunting & super,
// diatur lewat centang "Lihat HPP & Margin" di Peran & Hak Akses.

function marginRole(string $name, array $keys): Role
{
    $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    foreach (array_merge([Access::CONFIGURED], array_map(fn ($k) => Access::PREFIX . $k, $keys)) as $perm) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
    }

    return $role;
}

function marginUser(Role $role): User
{
    $ctx = stkContext();
    $user = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => []]);
    $user->assignRole($role);
    Access::flush();

    return $user;
}

it('peran tanpa centang HPP & Margin tidak melihat HPP, margin dan laba kotor', function () {
    $user = marginUser(marginRole('Admin Inventory V2 2', ['penjualan.laporan.view', 'penjualan.laporan.print']));

    $html = $this->actingAs($user)->get(route('penjualan.laporan.index', ['mode' => 'invoice']))->assertOk()->getContent();

    expect($html)->toContain('Grand Total')->toContain('Piutang Belum Tertagih')
        ->not->toContain('Beban Pokok (HPP)')->not->toContain('Laba Kotor')
        ->not->toContain('Margin (Rp)')->not->toContain('Margin %');

    $this->actingAs($user)->get(route('penjualan.laporan.index', ['mode' => 'delivery']))->assertOk()
        ->assertDontSee('HPP Stok')->assertDontSee('Margin %');
});

it('peran dengan centang HPP & Margin tetap melihat HPP dan margin', function () {
    $user = marginUser(marginRole('Akunting Uji', ['penjualan.laporan.view', 'penjualan.laporan.margin']));

    $this->actingAs($user)->get(route('penjualan.laporan.index', ['mode' => 'invoice']))->assertOk()
        ->assertSee('Beban Pokok (HPP)')->assertSee('Laba Kotor')->assertSee('Margin (Rp)');
});

it('PDF dan Excel tanpa centang tidak memuat kolom maupun ringkasan HPP/margin', function () {
    $service = app(SalesReportService::class);
    foreach ([SalesReportService::MODE_INVOICE, SalesReportService::MODE_DELIVERY] as $mode) {
        $payload = SalesReportService::withoutCost($service->pdfPayload(['mode' => $mode]));
        foreach ([...$payload['columns'], ...array_keys($payload['summary_lines'])] as $label) {
            expect(SalesReportService::isCostLabel($label))->toBeFalse("{$mode}: {$label}");
        }

        $query = $service->query(['mode' => $mode]);
        $hidden = new SalesReportExport($query, $mode, false);
        foreach ($hidden->headings() as $heading) {
            expect(SalesReportService::isCostLabel($heading))->toBeFalse("{$mode} excel: {$heading}");
        }
        foreach ($hidden->collection() as $row) {
            expect(count($row))->toBe(count($hidden->headings()));
        }
        expect((new SalesReportExport($query, $mode, true))->headings())->toContain('Margin (Rp)');
    }
});

it('bawaan: hanya Owner; peran lain termasuk akunting tidak tercentang', function () {
    $keys = fn (string $name) => AccessDefaults::keysFor(Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']));

    foreach (['Accounting', 'Finance Manager', 'Sales Manager', 'Admin Inventory'] as $name) {
        expect($keys($name))->not->toContain('penjualan.laporan.margin');
    }
    expect(AccessDefaults::defaultFor(Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']), 'penjualan.laporan.margin'))->toBeTrue();

    $owner = marginUser(Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']));
    $this->actingAs($owner)->get(route('penjualan.laporan.index', ['mode' => 'invoice']))->assertOk()->assertSee('Laba Kotor');
});
