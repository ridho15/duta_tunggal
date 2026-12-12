<?php

use App\Http\Controllers\Api\OrderRequestApiController;
use App\Http\Controllers\Api\PurchaseOrderApiController;
use App\Http\Controllers\Api\QuotationApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group.
|
*/

Route::prefix('v1')->middleware(['web', 'auth'])->group(function () {
    // Pencarian dropdown sisi-server (T7.2) — butuh sesi login dan izin lihat pada modelnya
    Route::get('/search/{type}', [\App\Http\Controllers\Api\SearchController::class, 'index'])->name('api.search');

    // Order Requests
    Route::prefix('order-requests')->group(function () {
        Route::get('/dependencies', [OrderRequestApiController::class, 'dependencies'])->name('api.order-requests.dependencies');
        Route::get('/generate-number', [OrderRequestApiController::class, 'generateNumber'])->name('api.order-requests.generate-number');
        Route::post('/', [OrderRequestApiController::class, 'store'])->name('api.order-requests.store');
        Route::get('/{id}', [OrderRequestApiController::class, 'show'])->name('api.order-requests.show');
        Route::put('/{id}', [OrderRequestApiController::class, 'update'])->name('api.order-requests.update');
    });

    // Purchase Orders
    Route::prefix('purchase-orders')->group(function () {
        Route::get('/dependencies', [PurchaseOrderApiController::class, 'dependencies'])->name('api.purchase-orders.dependencies');
        Route::get('/reference-items', [PurchaseOrderApiController::class, 'referenceItems'])->name('api.purchase-orders.reference-items');
        Route::get('/generate-number', [PurchaseOrderApiController::class, 'generateNumber'])->name('api.purchase-orders.generate-number');
        Route::post('/', [PurchaseOrderApiController::class, 'store'])->name('api.purchase-orders.store');
        Route::get('/{id}', [PurchaseOrderApiController::class, 'show'])->name('api.purchase-orders.show');
        Route::put('/{id}', [PurchaseOrderApiController::class, 'update'])->name('api.purchase-orders.update');
    });

    // Quotations
    Route::prefix('quotations')->group(function () {
        Route::get('/dependencies', [QuotationApiController::class, 'dependencies'])->name('api.quotations.dependencies');
        Route::get('/generate-number', [QuotationApiController::class, 'generateNumber'])->name('api.quotations.generate-number');
        Route::post('/', [QuotationApiController::class, 'store'])->name('api.quotations.store');
        Route::get('/{id}', [QuotationApiController::class, 'show'])->name('api.quotations.show');
        Route::put('/{id}', [QuotationApiController::class, 'update'])->name('api.quotations.update');
    });

    // Sales Orders
    Route::prefix('sales-orders')->group(function () {
        Route::get('/dependencies', [\App\Http\Controllers\Api\SaleOrderApiController::class, 'dependencies'])->name('api.sales-orders.dependencies');
        Route::get('/generate-number', [\App\Http\Controllers\Api\SaleOrderApiController::class, 'generateNumber'])->name('api.sales-orders.generate-number');
        Route::get('/quotation/{id}', [\App\Http\Controllers\Api\SaleOrderApiController::class, 'getQuotation'])->name('api.sales-orders.quotation');
        Route::get('/customer-credit/{id}', [\App\Http\Controllers\Api\SaleOrderApiController::class, 'getCustomerCredit'])->name('api.sales-orders.customer-credit');
        Route::post('/', [\App\Http\Controllers\Api\SaleOrderApiController::class, 'store'])->name('api.sales-orders.store');
        Route::get('/{id}', [\App\Http\Controllers\Api\SaleOrderApiController::class, 'show'])->name('api.sales-orders.show');
        Route::put('/{id}', [\App\Http\Controllers\Api\SaleOrderApiController::class, 'update'])->name('api.sales-orders.update');
    });
});

// Observability: cek kesehatan mendalam untuk monitor eksternal (config/ops.php). Tanpa HEALTH_TOKEN = 404.
Route::get('ops/health', \App\Http\Controllers\OpsHealthController::class)->middleware('throttle:30,1')->name('ops.health');

// Diagnostik hanya-baca untuk tim pengembang (config/diagnostics.php); 404 bila DIAGNOSTIC_TOKEN tidak diisi
Route::prefix('diagnostik')
    ->middleware([\App\Http\Middleware\DiagnosticToken::class, 'throttle:60,1'])
    ->controller(\App\Http\Controllers\Api\DiagnosticController::class)
    ->group(function () {
        Route::get('/ringkasan', 'summary')->name('api.diagnostik.ringkasan');
        Route::get('/piutang-v1', 'legacyReceivables')->name('api.diagnostik.piutang-v1');
        Route::get('/piutang-v1-ringkas', 'legacyReceivablesSummary')->name('api.diagnostik.piutang-v1-ringkas');
        Route::get('/customer', 'customers')->name('api.diagnostik.customer');
        Route::get('/migrasi-v1', 'migrationReports')->name('api.diagnostik.migrasi-v1');
        Route::get('/log', 'errorLog')->name('api.diagnostik.log');
        Route::get('/kartu-stok', 'stockCard')->name('api.diagnostik.kartu-stok');
        Route::post('/sql', 'sql')->name('api.diagnostik.sql');
    });
