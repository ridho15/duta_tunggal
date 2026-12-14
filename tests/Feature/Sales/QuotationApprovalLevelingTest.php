<?php

use App\Models\Cabang;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);

/**
 * Leveling approval penawaran (Ko Handy, 14 Des 2026):
 *  - Penawaran harga NORMAL: boleh di-approve Super Admin, Sales Manager, atau penyetuju yang ditunjuk.
 *  - Penawaran di bawah HARGA BATAS: hanya Owner/Super Admin atau penyetuju yang ditunjuk
 *    (izin "approve below-floor quotation"); Sales Manager biasa ditolak.
 */

function qoLvlEnv(): array
{
    $cabang = Cabang::factory()->create();
    $currency = Currency::factory()->create(['code' => 'IDR', 'symbol' => 'Rp']);
    $customer = Customer::factory()->create();

    // Floor nominal Rp 64.000 (harga_batas > 100 dipakai apa adanya); cost rendah agar floor tetap 64.000.
    $product = Product::factory()->create([
        'sku' => 'QO-LVL', 'name' => 'Produk Leveling',
        'sell_price' => 80000, 'cost_price' => 10000, 'harga_batas' => 64000,
    ]);

    foreach ([
        'view any quotation', 'view quotation', 'create quotation',
        'request-approve quotation', 'approve quotation', 'reject quotation',
        'approve below-floor quotation',
    ] as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    }

    return compact('cabang', 'currency', 'customer', 'product');
}

function qoLvlQuotation(array $env, float $unitPrice): Quotation
{
    $q = Quotation::create([
        'quotation_number' => 'QO-LVL-' . uniqid(),
        'customer_id' => $env['customer']->id,
        'cabang_id'   => $env['cabang']->id,
        'date'        => now()->toDateString(),
        'valid_until' => now()->addDays(30)->toDateString(),
        'currency_id' => $env['currency']->id,
        'status'      => Quotation::STATUS_REQUEST_APPROVE,
    ]);
    QuotationItem::create([
        'quotation_id' => $q->id,
        'product_id'   => $env['product']->id,
        'quantity'     => 2,
        'unit_price'   => $unitPrice,
    ]);

    return $q;
}

function qoLvlUser(array $env, string $roleName, array $directPermissions = []): User
{
    $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::firstOrCreate(['name' => 'approve quotation', 'guard_name' => 'web']));

    $user = User::factory()->create(['cabang_id' => $env['cabang']->id, 'manage_type' => ['all']]);
    $user->assignRole($role);
    foreach ($directPermissions as $p) {
        $user->givePermissionTo($p);
    }

    return $user->fresh();
}

it('detects below-floor quotation', function () {
    $env = qoLvlEnv();
    expect(qoLvlQuotation($env, 50000)->hasBelowFloorPrice())->toBeTrue();
    expect(qoLvlQuotation($env, 80000)->hasBelowFloorPrice())->toBeFalse();
});

it('sales manager can approve a normal-price quotation', function () {
    $env = qoLvlEnv();
    $sm = qoLvlUser($env, 'Sales Manager');
    expect(Gate::forUser($sm)->allows('approve', qoLvlQuotation($env, 80000)))->toBeTrue();
});

it('sales manager cannot approve a below-floor quotation', function () {
    $env = qoLvlEnv();
    $sm = qoLvlUser($env, 'Sales Manager');
    expect(Gate::forUser($sm)->allows('approve', qoLvlQuotation($env, 50000)))->toBeFalse();
});

it('assigned user with below-floor permission can approve a below-floor quotation', function () {
    $env = qoLvlEnv();
    $assigned = qoLvlUser($env, 'Sales Manager', ['approve below-floor quotation']);
    expect(Gate::forUser($assigned)->allows('approve', qoLvlQuotation($env, 50000)))->toBeTrue();
});

it('super admin can approve a below-floor quotation', function () {
    $env = qoLvlEnv();
    $owner = qoLvlUser($env, 'Super Admin');
    expect(Gate::forUser($owner)->allows('approve', qoLvlQuotation($env, 50000)))->toBeTrue();
});
