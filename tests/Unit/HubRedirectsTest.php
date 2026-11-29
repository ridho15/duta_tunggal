<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

uses(Tests\TestCase::class);

beforeEach(function () {
    test()->disableBaseSeeding();
});

/*
 * Panel Filament /admin sudah dihapus (diganti Blade). Redirect 301 per hub (dihapus di fd168f71, 25 Okt) diganti
 * satu route "admin.lockdown": semua URL /admin/* — termasuk bookmark hub lama — dialihkan ke /dashboard.
 * Tes ini menjaga agar URL hub lama tidak berakhir 404.
 */
test('all 15 legacy hub urls are caught by the admin lockdown and redirected to dashboard', function () {
    $legacyHubs = [
        'admin/sales-hub',
        'admin/purchase-hub',
        'admin/delivery-hub',
        'admin/accounting-hub',
        'admin/inventory-hub',
        'admin/master-data-hub',
        'admin/user-roles-management-hub',
        'admin/manufacturing-hub',
        'admin/finance-sales-hub',
        'admin/finance-purchase-hub',
        'admin/payment-hub',
        'admin/finance-reports',
        'admin/asset-management-hub',
        'admin/warehouse-hub',
        'admin/dashboard-hub',
    ];

    foreach ($legacyHubs as $uri) {
        $matched = Route::getRoutes()->match(Request::create('/' . $uri, 'GET'));

        expect($matched->getName())->toBe('admin.lockdown', "URL {$uri} harus ditangani route admin.lockdown");

        $this->get('/' . $uri)->assertRedirect(route('dashboard'));
    }
});
