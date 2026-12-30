<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Livewire\Settings\Profile;
use App\Livewire\Settings\Password;
use App\Livewire\Settings\Appearance;
use App\Http\Controllers\Reports\StockReportController;
use App\Http\Controllers\Reports\FinancialReportPreviewController;
use App\Http\Controllers\Reports\TrialBalancePreviewController;
use App\Http\Controllers\Reports\CogmPreviewController;
use App\Http\Controllers\InventoryCardController;
use App\Http\Controllers\PdfPreviewController;

use App\Http\Controllers\DashboardController;

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/saran', [DashboardController::class, 'suggestions'])->name('dashboard.suggestions');

    Route::get('settings/profile', Profile::class)->name('settings.profile');
    Route::get('settings/password', Password::class)->name('settings.password');
    Route::get('settings/appearance', Appearance::class)->name('settings.appearance');
});

use App\Http\Controllers\Auth\LoginController;

// Rute Autentikasi Pengguna
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1');
});

Route::post('/logout', [LoginController::class, 'logout'])->name('logout')->middleware('auth');

// Rute Home untuk Pengguna Terotentikasi
Route::middleware('auth')->group(function () {
    Route::get('/', function () {
        return redirect()->route('dashboard');
    })->name('home');
});

// Local-only route to serve temporary exported files (used by Filament/Livewire JSON flow)
Route::get('exports/download/{filename}', function ($filename) {
    if (app()->environment() !== 'local') {
        abort(404);
    }

    $path = storage_path('app/exports/' . basename($filename));
    if (! file_exists($path)) {
        abort(404);
    }

    return response()->download($path, $filename)->deleteFileAfterSend(true);
})->name('exports.download');

if (app()->environment('local')) {
    Route::get('/dev-autologin', function () {
        $user = \App\Models\User::first();
        if ($user) {
            \Illuminate\Support\Facades\Auth::login($user);
        }
        return redirect()->route('pembelian.order-request.create');
    });

    Route::get('/dev-autologin-po', function () {
        $user = \App\Models\User::first();
        if ($user) {
            \Illuminate\Support\Facades\Auth::login($user);
        }
        return redirect()->route('pembelian.po.create');
    });

    Route::get('/dev-autologin-qo', function () {
        $user = \App\Models\User::first();
        if ($user) {
            \Illuminate\Support\Facades\Auth::login($user);
        }
        return redirect()->route('penjualan.penawaran.create');
    });

    Route::get('/dev-autologin-so', function () {
        $user = \App\Models\User::first();
        if ($user) {
            \Illuminate\Support\Facades\Auth::login($user);
        }
        return redirect()->route('penjualan.so.create');
    });

    Route::get('/dev-login', function () {
        $user = request('role')
            ? \App\Models\User::role(request('role'))->first()
            : \App\Models\User::first();
        if ($user) {
            \Illuminate\Support\Facades\Auth::login($user);
        }
        return redirect()->route('dashboard');
    });
}

// Reports preview routes
Route::middleware(['auth', 'throttle:60,1'])->group(function () {
    Route::get('/reports/stock-report/preview', [StockReportController::class, 'preview'])
        ->name('reports.stock-report.preview');

    Route::get('/reports/trial-balance/preview', [TrialBalancePreviewController::class, 'preview'])
        ->name('reports.trial-balance.preview');

    Route::get('/reports/cogm/preview', [CogmPreviewController::class, 'preview'])
        ->name('reports.cogm.preview');

    // Financial report standalone previews (no Filament layout)
    Route::get('/reports/financial-statement/preview', [FinancialReportPreviewController::class, 'financialStatement'])->name('reports.financial-statement.preview');
    Route::get('/reports/financial-statement/download-pdf', [FinancialReportPreviewController::class, 'financialStatementPdf'])->name('reports.financial-statement.pdf');
    Route::get('/reports/financial-statement/download-excel', [FinancialReportPreviewController::class, 'financialStatementExcel'])->name('reports.financial-statement.excel');
    Route::get('/reports/drill-down-financial-report/preview', [FinancialReportPreviewController::class, 'drillDownFinancialReport'])->name('reports.drill-down-financial-report.preview');
    Route::get('/reports/drill-down-financial-report/download-pdf', [FinancialReportPreviewController::class, 'drillDownFinancialReportPdf'])->name('reports.drill-down-financial-report.pdf');
    Route::get('/reports/drill-down-financial-report/download-excel', [FinancialReportPreviewController::class, 'drillDownFinancialReportExcel'])->name('reports.drill-down-financial-report.excel');
    Route::get('/reports/alk-grafik/preview', [FinancialReportPreviewController::class, 'alkGrafik'])->name('reports.alk-grafik.preview');
    Route::get('/reports/alk-grafik/download-pdf', [FinancialReportPreviewController::class, 'alkGrafikPdf'])->name('reports.alk-grafik.pdf');
    Route::get('/reports/alk-grafik/download-excel', [FinancialReportPreviewController::class, 'alkGrafikExcel'])->name('reports.alk-grafik.excel');
    Route::get('/reports/balance-sheet/preview',   [FinancialReportPreviewController::class, 'balanceSheet'])->name('reports.balance-sheet.preview');
    Route::get('/reports/profit-and-loss/preview', [FinancialReportPreviewController::class, 'profitAndLoss'])->name('reports.profit-and-loss.preview');
    Route::get('/reports/profit-loss-multi-division/preview', [FinancialReportPreviewController::class, 'profitLossMultiDivision'])->name('reports.profit-loss-multi-division.preview');
    Route::get('/reports/profit-loss-multi-division/download-excel', [FinancialReportPreviewController::class, 'profitLossMultiDivisionExcel'])->name('reports.profit-loss-multi-division.excel');
    Route::get('/reports/cash-flow/preview',       [FinancialReportPreviewController::class, 'cashFlow'])->name('reports.cash-flow.preview');
    Route::get('/reports/hpp/preview',             [FinancialReportPreviewController::class, 'hpp'])->name('reports.hpp.preview');
    Route::get('/reports/ageing-report/preview',   [FinancialReportPreviewController::class, 'ageingReport'])->name('reports.ageing-report.preview');
    Route::get('/reports/journal-consolidation/preview', [FinancialReportPreviewController::class, 'journalConsolidation'])->name('reports.journal-consolidation.preview');

    // Kartu Persediaan — print / PDF / Excel
    Route::get('/reports/inventory-card/print',          [InventoryCardController::class, 'printView'])->name('inventory-card.print');
    Route::get('/reports/inventory-card/download-pdf',   [InventoryCardController::class, 'downloadPdf'])->name('inventory-card.pdf');
    Route::get('/reports/inventory-card/download-excel', [InventoryCardController::class, 'downloadExcel'])->name('inventory-card.excel');

    // Bukti penerimaan customer (disk privat, berotorisasi lewat CustomerReceiptPolicy::view)
    Route::get('/customer-receipts/{receipt}/proof', [\App\Http\Controllers\CustomerReceiptProofController::class, 'show'])
        ->name('customer-receipts.proof')
        ->whereNumber('receipt');

    // Document PDF streaming (opens in new tab)
    Route::get('/pdf/{type}/{id}', [PdfPreviewController::class, 'stream'])
        ->name('pdf-stream')
        ->where('type', 'order-request|purchase-order|purchase-invoice|quotation|sale-order|sales-invoice|delivery-order|delivery-schedule|surat-jalan|credit-note|customer-receipt');

    // Customer Return PDF streaming
    Route::get('/pdf/customer-return/{id}', function (int $id) {
        $return = \App\Models\CustomerReturn::with([
            'invoice', 'customer', 'cabang', 'customerReturnItems.product',
            'receivedBy', 'qcInspectedBy', 'approvedBy'
        ])->findOrFail($id);

        \Illuminate\Support\Facades\Gate::authorize('view', $return);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.customer-return', [
            'return' => $return,
            'doc' => app(\App\Services\DocumentPrintBuilder::class)->customerReturn($return),
        ])->setPaper('a4', 'portrait');
        return $pdf->stream("CustomerReturn_{$return->return_number}.pdf");
    })->name('pdf-customer-return');

    // Tahap 3 — picking list per gudang (PDF)
    Route::get('/pdf/picking-list', \App\Http\Controllers\Hp\PickingListController::class)->name('pdf.picking-list');

    // ==========================================
    // RUTE WEB MODUL ERP (Custom Blade + Tailwind)
    // ==========================================

    // Modul Penjualan
    Route::prefix('penjualan')->name('penjualan.')->group(function () {
        Route::get('/so', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'index'])->name('so.index');
        Route::get('/so/create', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'create'])->name('so.create');
        Route::get('/so/products/search', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'searchProducts'])->name('so.products.search');
        Route::get('/customers/search', \App\Http\Controllers\Penjualan\CustomerSearchController::class)->name('customers.search');
        Route::post('/so', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'store'])->name('so.store');
        Route::get('/so/{saleOrder}', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'show'])->name('so.show');
        Route::get('/so/{saleOrder}/edit', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'edit'])->name('so.edit');
        Route::put('/so/{saleOrder}', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'update'])->name('so.update');
        Route::post('/so/{saleOrder}/approve', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'approve'])->name('so.approve');
        Route::post('/so/{saleOrder}/verifikasi-kasir', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'cashierVerify'])->name('so.cashier-verify');
        Route::post('/so/{saleOrder}/reject', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'reject'])->name('so.reject');
        Route::post('/so/{saleOrder}/cancel', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'cancel'])->name('so.cancel');
        Route::post('/so/{saleOrder}/revise', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'revise'])->name('so.revise');
        Route::post('/so/{saleOrder}/complete', [\App\Http\Controllers\Penjualan\SaleOrderController::class, 'complete'])->name('so.complete');

        // Perintah Kirim (Delivery Order / DO)
        Route::get('/do', [\App\Http\Controllers\Penjualan\DeliveryOrderController::class, 'index'])->name('do.index');
        Route::get('/do/create', [\App\Http\Controllers\Penjualan\DeliveryOrderController::class, 'create'])->name('do.create');
        Route::post('/do', [\App\Http\Controllers\Penjualan\DeliveryOrderController::class, 'store'])->name('do.store');
        Route::get('/do/{deliveryOrder}', [\App\Http\Controllers\Penjualan\DeliveryOrderController::class, 'show'])->name('do.show');
        Route::get('/do/{deliveryOrder}/pdf', [\App\Http\Controllers\Penjualan\DeliveryOrderController::class, 'pdf'])->name('do.pdf');
        Route::post('/do/{deliveryOrder}/request-cancel', [\App\Http\Controllers\Penjualan\DeliveryOrderController::class, 'requestCancel'])->name('do.request-cancel');
        Route::post('/do/{deliveryOrder}/cancel', [\App\Http\Controllers\Penjualan\DeliveryOrderController::class, 'cancel'])->name('do.cancel');
        Route::post('/do/{deliveryOrder}/confirm-stock', [\App\Http\Controllers\Penjualan\DeliveryOrderController::class, 'confirmStock'])->name('do.confirmStock');
        Route::post('/do/{deliveryOrder}/send', [\App\Http\Controllers\Penjualan\DeliveryOrderController::class, 'send'])->name('do.send');

        // Aliases for English / plural URL compatibility
        Route::get('/delivery-orders', function () { return redirect()->route('penjualan.do.index'); });
        Route::get('/delivery-orders/create', function () { return redirect()->route('penjualan.do.create', request()->query()); });
        Route::get('/delivery-orders/{deliveryOrder}', function ($deliveryOrder) { return redirect()->route('penjualan.do.show', $deliveryOrder); });

        // Surat Jalan
        Route::get('/surat-jalan', [\App\Http\Controllers\Penjualan\SuratJalanController::class, 'index'])->name('sj.index');
        Route::get('/surat-jalan/create', [\App\Http\Controllers\Penjualan\SuratJalanController::class, 'create'])->name('sj.create');
        Route::post('/surat-jalan', [\App\Http\Controllers\Penjualan\SuratJalanController::class, 'store'])->name('sj.store');
        Route::get('/surat-jalan/{suratJalan}', [\App\Http\Controllers\Penjualan\SuratJalanController::class, 'show'])->name('sj.show');
        Route::get('/surat-jalan/{suratJalan}/pdf', [\App\Http\Controllers\Penjualan\SuratJalanController::class, 'pdf'])->name('sj.pdf');
        Route::post('/surat-jalan/{suratJalan}/cancel', [\App\Http\Controllers\Penjualan\SuratJalanController::class, 'cancel'])->name('sj.cancel');

        // Jadwal Pengiriman Armada (Delivery Schedule)
        Route::get('/jadwal-kirim', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'index'])->name('schedules.index');
        Route::get('/jadwal-kirim/create', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'create'])->name('schedules.create');
        Route::post('/jadwal-kirim', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'store'])->name('schedules.store');
        Route::post('/jadwal-kirim/quick-driver', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'storeDriver'])->name('schedules.quickDriver');
        Route::post('/jadwal-kirim/quick-vehicle', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'storeVehicle'])->name('schedules.quickVehicle');
        Route::get('/jadwal-kirim/{deliverySchedule}', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'show'])->name('schedules.show');
        Route::get('/jadwal-kirim/{deliverySchedule}/edit', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'edit'])->name('schedules.edit');
        Route::put('/jadwal-kirim/{deliverySchedule}', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'update'])->name('schedules.update');
        Route::delete('/jadwal-kirim/{deliverySchedule}', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'destroy'])->name('schedules.destroy');
        Route::post('/jadwal-kirim/{deliverySchedule}/start', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'start'])->name('schedules.start');
        Route::post('/jadwal-kirim/{deliverySchedule}/complete', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'complete'])->name('schedules.complete');
        Route::post('/jadwal-kirim/{deliverySchedule}/fail', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'fail'])->name('schedules.fail');
        Route::post('/jadwal-kirim/{deliverySchedule}/cancel', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'cancel'])->name('schedules.cancel');
        Route::get('/jadwal-kirim/{deliverySchedule}/pdf', [\App\Http\Controllers\Penjualan\DeliveryScheduleController::class, 'pdf'])->name('schedules.pdf');

        // Aliases for English / plural URL compatibility
        Route::get('/delivery-schedules', function () { return redirect()->route('penjualan.schedules.index'); });
        Route::get('/delivery-schedules/create', function () { return redirect()->route('penjualan.schedules.create', request()->query()); });
        Route::get('/delivery-schedules/{deliverySchedule}', function ($deliverySchedule) { return redirect()->route('penjualan.schedules.show', $deliverySchedule); });

        // Faktur Penjualan (Sales Invoice)
        Route::get('/invoice', [\App\Http\Controllers\Penjualan\SalesInvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoice/create', [\App\Http\Controllers\Penjualan\SalesInvoiceController::class, 'create'])->name('invoices.create');
        Route::post('/invoice', [\App\Http\Controllers\Penjualan\SalesInvoiceController::class, 'store'])->name('invoices.store');
        Route::get('/invoice/{invoice}', [\App\Http\Controllers\Penjualan\SalesInvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/invoice/{invoice}/edit', function (\App\Models\Invoice $invoice) {
            return redirect()->route('penjualan.invoices.show', $invoice->id)
                ->with('error', 'Invoice dengan status "' . ($invoice->status_label ?? $invoice->status) . '" telah diposting dan terkunci demi integritas jurnal. Koreksi finansial harus dilakukan melalui Credit Note.');
        })->name('invoices.edit');
        Route::post('/invoice/{invoice}/tax-number', [\App\Http\Controllers\Penjualan\SalesInvoiceController::class, 'updateTaxNumber'])->name('invoices.updateTaxNumber');
        Route::post('/invoice/{invoice}/cancel', [\App\Http\Controllers\Penjualan\SalesInvoiceController::class, 'cancel'])->name('invoices.cancel');
        Route::get('/invoice/{invoice}/pdf', [\App\Http\Controllers\Penjualan\SalesInvoiceController::class, 'pdf'])->name('invoices.pdf');

        // Aliases for plural URL compatibility
        // Ekspor Faktur Pajak (Coretax): file impor Single / Multi (gabungan)
        Route::get('/faktur-pajak-coretax', [\App\Http\Controllers\Penjualan\CoretaxExportController::class, 'index'])->name('coretax.index');
        Route::post('/faktur-pajak-coretax/unduh', [\App\Http\Controllers\Penjualan\CoretaxExportController::class, 'download'])->name('coretax.download');
        Route::post('/faktur-pajak-coretax/pengaturan', [\App\Http\Controllers\Penjualan\CoretaxExportController::class, 'settings'])->name('coretax.settings');
        Route::post('/faktur-pajak-coretax/kode-ppn-0', [\App\Http\Controllers\Penjualan\CoretaxExportController::class, 'facility'])->name('coretax.facility');
        Route::post('/faktur-pajak-coretax/pengecualian', [\App\Http\Controllers\Penjualan\CoretaxExportController::class, 'exclusions'])->name('coretax.exclusions');

        Route::get('/invoices', function () { return redirect()->route('penjualan.invoices.index'); });
        Route::get('/invoices/create', function () { return redirect()->route('penjualan.invoices.create', request()->query()); });
        Route::get('/invoices/{invoice}', function ($invoice) { return redirect()->route('penjualan.invoices.show', $invoice); });

        // Terima Pembayaran Customer (Pelunasan Piutang)
        Route::get('/piutang', [\App\Http\Controllers\Penjualan\ReceivableController::class, 'index'])->name('piutang.index');
        Route::get('/piutang/excel', [\App\Http\Controllers\Penjualan\ReceivableController::class, 'excel'])->name('piutang.excel');
        Route::get('/piutang/{customer}', [\App\Http\Controllers\Penjualan\ReceivableController::class, 'show'])->name('piutang.show');
        Route::get('/terima-pembayaran', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'index'])->name('receipts.index');
        Route::get('/terima-pembayaran/titip-dana/excel', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'depositExcel'])->name('receipts.titip.excel');
        Route::get('/giro-masuk', [\App\Http\Controllers\Penjualan\GiroReceiptController::class, 'index'])->name('receipts.giro');
        Route::get('/giro-masuk/excel', [\App\Http\Controllers\Penjualan\GiroReceiptController::class, 'excel'])->name('receipts.giro.excel');
        Route::post('/giro-masuk/{customerReceipt}/cair', [\App\Http\Controllers\Penjualan\GiroReceiptController::class, 'clear'])->name('receipts.giro-clear');
        Route::post('/giro-masuk/{customerReceipt}/tolak', [\App\Http\Controllers\Penjualan\GiroReceiptController::class, 'bounce'])->name('receipts.giro-bounce');
        Route::get('/dana-tanpa-nama', [\App\Http\Controllers\Penjualan\UnidentifiedReceiptController::class, 'index'])->name('receipts.unidentified');
        Route::get('/dana-tanpa-nama/excel', [\App\Http\Controllers\Penjualan\UnidentifiedReceiptController::class, 'excel'])->name('receipts.unidentified.excel');
        Route::post('/dana-tanpa-nama', [\App\Http\Controllers\Penjualan\UnidentifiedReceiptController::class, 'store'])->name('receipts.unidentified-store');
        Route::post('/dana-tanpa-nama/{unidentifiedReceipt}/alihkan', [\App\Http\Controllers\Penjualan\UnidentifiedReceiptController::class, 'assign'])->name('receipts.unidentified-assign');
        Route::get('/terima-pembayaran/create', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'create'])->name('receipts.create');
        Route::get('/terima-pembayaran/customer-invoices/{customer}', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'customerInvoices'])->name('receipts.customerInvoices');
        Route::post('/terima-pembayaran', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'store'])->name('receipts.store');
        Route::get('/terima-pembayaran/{customerReceipt}', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'show'])->name('receipts.show');
        Route::get('/terima-pembayaran/{customerReceipt}/pdf', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'pdf'])->name('receipts.pdf');
        Route::get('/terima-pembayaran/titip-dana/{deposit}/voucher', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'depositVoucher'])->name('receipts.deposit-voucher');
        Route::get('/terima-pembayaran/{customerReceipt}/voucher', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'voucher'])->name('receipts.voucher');
        Route::patch('/terima-pembayaran/{customerReceipt}/bukti-potong/{item}', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'withholdingReference'])->name('receipts.withholding-reference');
        Route::post('/terima-pembayaran/{customerReceipt}/cancel', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'cancel'])->name('receipts.cancel');
        Route::post('/terima-pembayaran/titip-dana/{deposit}/ajukan-batal', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'depositCancelRequest'])->name('receipts.deposit-cancel-request');
        Route::post('/terima-pembayaran/titip-dana/{deposit}/setujui-batal', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'depositCancelApprove'])->name('receipts.deposit-cancel-approve');
        Route::post('/terima-pembayaran/titip-dana/{deposit}/tolak-batal', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'depositCancelReject'])->name('receipts.deposit-cancel-reject');
        Route::post('/terima-pembayaran/titip-dana/{deposit}/ajukan-refund', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'depositRefundRequest'])->name('receipts.deposit-refund-request');
        Route::post('/terima-pembayaran/refund-titip/{depositRefund}/setujui', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'depositRefundApprove'])->name('receipts.deposit-refund-approve');
        Route::post('/terima-pembayaran/refund-titip/{depositRefund}/tolak', [\App\Http\Controllers\Penjualan\CustomerReceiptController::class, 'depositRefundReject'])->name('receipts.deposit-refund-reject');

        // Aliases for plural URL compatibility
        Route::get('/receipts', function () { return redirect()->route('penjualan.receipts.index'); });
        Route::get('/receipts/create', function () { return redirect()->route('penjualan.receipts.create', request()->query()); });
        Route::get('/receipts/{customerReceipt}', function ($customerReceipt) { return redirect()->route('penjualan.receipts.show', $customerReceipt); });

        // Retur Penjualan (Customer Return)
        Route::get('/retur', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'index'])->name('returns.index');
        Route::get('/retur/create', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'create'])->name('returns.create');
        Route::get('/retur/customer-invoices/{customer}', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'customerInvoices'])->name('returns.customerInvoices');
        Route::post('/retur', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'store'])->name('returns.store');
        Route::get('/retur/{customerReturn}', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'show'])->name('returns.show');
        Route::get('/retur/{customerReturn}/pdf', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'pdf'])->name('returns.pdf');
        Route::post('/retur/{customerReturn}/mark-received', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'markReceived'])->name('returns.markReceived');
        Route::post('/retur/{customerReturn}/start-qc', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'startQc'])->name('returns.startQc');
        Route::post('/retur/{customerReturn}/save-qc', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'saveQc'])->name('returns.saveQc');
        Route::post('/retur/{customerReturn}/approve', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'approve'])->name('returns.approve');
        Route::post('/retur/{customerReturn}/reject', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'reject'])->name('returns.reject');
        Route::post('/retur/{customerReturn}/complete', [\App\Http\Controllers\Penjualan\CustomerReturnController::class, 'complete'])->name('returns.complete');

        // Aliases for plural URL compatibility
        Route::get('/returns', function () { return redirect()->route('penjualan.returns.index'); });
        Route::get('/returns/create', function () { return redirect()->route('penjualan.returns.create', request()->query()); });
        Route::get('/returns/{customerReturn}', function ($customerReturn) { return redirect()->route('penjualan.returns.show', $customerReturn); });

        // Nota Kredit (Credit Note)
        Route::get('/nota-kredit', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'index'])->name('credit-notes.index');
        Route::get('/nota-kredit/create', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'create'])->name('credit-notes.create');
        Route::get('/nota-kredit/customer-invoices/{customer}', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'customerInvoices'])->name('credit-notes.customerInvoices');
        Route::get('/nota-kredit/invoice-details/{invoice}', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'invoiceDetails'])->name('credit-notes.invoiceDetails');
        Route::post('/nota-kredit', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'store'])->name('credit-notes.store');
        Route::post('/nota-kredit/from-return/{customerReturn}', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'storeFromReturn'])->name('credit-notes.fromReturn');
        Route::get('/nota-kredit/{creditNote}', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'show'])->name('credit-notes.show');
        Route::post('/nota-kredit/{creditNote}/issue', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'issue'])->name('credit-notes.issue');
        Route::post('/nota-kredit/{creditNote}/tax-document', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'updateTaxDocument'])->name('credit-notes.updateTaxDocument');
        Route::post('/nota-kredit/{creditNote}/void', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'void'])->name('credit-notes.void');
        Route::delete('/nota-kredit/{creditNote}', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'destroy'])->name('credit-notes.destroy');
        Route::get('/nota-kredit/{creditNote}/pdf', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'pdf'])->name('credit-notes.pdf');
        Route::get('/nota-kredit/{creditNote}/invoice-pengganti', [\App\Http\Controllers\Penjualan\CreditNoteController::class, 'replacementPdf'])->name('credit-notes.replacementPdf');

        // Aliases for English / plural URL compatibility
        Route::get('/credit-notes', function () { return redirect()->route('penjualan.credit-notes.index'); });
        Route::get('/credit-notes/create', function () { return redirect()->route('penjualan.credit-notes.create', request()->query()); });
        Route::get('/credit-notes/{creditNote}', function ($creditNote) { return redirect()->route('penjualan.credit-notes.show', $creditNote); });

        // Penawaran Harga (Quotation)
        Route::prefix('penawaran')->name('quotations.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Penjualan\QuotationController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Penjualan\QuotationController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Penjualan\QuotationController::class, 'store'])->name('store');
            Route::get('/{quotation}', [\App\Http\Controllers\Penjualan\QuotationController::class, 'show'])->name('show');
            Route::get('/{quotation}/edit', [\App\Http\Controllers\Penjualan\QuotationController::class, 'edit'])->name('edit');
            Route::put('/{quotation}', [\App\Http\Controllers\Penjualan\QuotationController::class, 'update'])->name('update');
            Route::delete('/{quotation}', [\App\Http\Controllers\Penjualan\QuotationController::class, 'destroy'])->name('destroy');
            Route::post('/{quotation}/request-approve', [\App\Http\Controllers\Penjualan\QuotationController::class, 'requestApprove'])->name('requestApprove');
            Route::post('/{quotation}/approve', [\App\Http\Controllers\Penjualan\QuotationController::class, 'approve'])->name('approve');
            Route::post('/{quotation}/reject', [\App\Http\Controllers\Penjualan\QuotationController::class, 'reject'])->name('reject');
            Route::post('/{quotation}/revision', [\App\Http\Controllers\Penjualan\QuotationController::class, 'createRevision'])->name('revision');
            Route::get('/{quotation}/convert-so', [\App\Http\Controllers\Penjualan\QuotationController::class, 'convertToSaleOrder'])->name('convertToSaleOrder');
            Route::get('/{quotation}/pdf', [\App\Http\Controllers\Penjualan\QuotationController::class, 'pdf'])->name('pdf');
        });

        // Aliases for English / plural URL compatibility
        Route::get('/quotations', function () { return redirect()->route('penjualan.quotations.index'); });
        Route::get('/quotations/create', function () { return redirect()->route('penjualan.quotations.create', request()->query()); });
        Route::get('/quotations/{quotation}', function ($quotation) { return redirect()->route('penjualan.quotations.show', $quotation); });

        // Laporan Penjualan
        Route::prefix('laporan')->name('laporan.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Penjualan\SalesReportController::class, 'index'])->name('index');
            Route::get('/pdf', [\App\Http\Controllers\Penjualan\SalesReportController::class, 'exportPdf'])->name('pdf');
            Route::get('/excel', [\App\Http\Controllers\Penjualan\SalesReportController::class, 'exportExcel'])->name('excel');
        });
    });

    // --------------------------------------------------------------------------
    // Modul Kasir / Point of Sale (POS Ritel)
    // --------------------------------------------------------------------------
    Route::prefix('kasir')->name('kasir.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Kasir\PosController::class, 'index'])->name('pos.index');
        Route::get('/cari-produk', [\App\Http\Controllers\Kasir\PosController::class, 'searchProduct'])->name('pos.search');
        Route::post('/transaksi', [\App\Http\Controllers\Kasir\PosController::class, 'store'])->name('pos.store');
        Route::get('/struk/{posOrder}', [\App\Http\Controllers\Kasir\PosController::class, 'receipt'])->name('pos.receipt');
        Route::get('/riwayat', [\App\Http\Controllers\Kasir\PosController::class, 'history'])->name('pos.history');
        Route::get('/detail/{posOrder}', [\App\Http\Controllers\Kasir\PosController::class, 'show'])->name('pos.show');

        // Shift Kasir & Laporan Rekap POS
        Route::get('/shift', [\App\Http\Controllers\Kasir\PosShiftController::class, 'index'])->name('shift.index');
        Route::post('/shift/buka', [\App\Http\Controllers\Kasir\PosShiftController::class, 'open'])->name('shift.open');
        Route::post('/shift/tutup', [\App\Http\Controllers\Kasir\PosShiftController::class, 'close'])->name('shift.close');
        Route::post('/shift/{posShift}/force-close', [\App\Http\Controllers\Kasir\PosShiftController::class, 'forceClose'])->name('shift.forceClose');
        Route::get('/shift/{posShift}/rekap', [\App\Http\Controllers\Kasir\PosShiftController::class, 'summary'])->name('shift.summary');
        Route::get('/laporan', [\App\Http\Controllers\Kasir\PosShiftController::class, 'report'])->name('laporan.index');
        Route::get('/laporan/pdf', [\App\Http\Controllers\Kasir\PosShiftController::class, 'exportPdf'])->name('laporan.pdf');
        Route::get('/laporan/excel', [\App\Http\Controllers\Kasir\PosShiftController::class, 'exportExcel'])->name('laporan.excel');
    });

    Route::get('/pos', function () { return redirect()->route('kasir.pos.index'); });

    // Modul Gudang & Stok
    Route::prefix('gudang')->name('gudang.')->group(function () {
        Route::get('/kiriman', [\App\Http\Controllers\Gudang\KirimanController::class, 'index'])->name('kiriman.index');
        Route::get('/kiriman/picking-list', [\App\Http\Controllers\Gudang\KirimanController::class, 'pickingList'])->name('kiriman.pickingList');
        Route::get('/kiriman/excel', [\App\Http\Controllers\Gudang\KirimanController::class, 'excel'])->name('kiriman.excel');
        Route::get('/kiriman/{deliveryOrder}/check', [\App\Http\Controllers\Gudang\KirimanController::class, 'check'])->name('kiriman.check');
        Route::post('/kiriman/{deliveryOrder}/check', [\App\Http\Controllers\Gudang\KirimanController::class, 'submitCheck'])->name('kiriman.submitCheck');
        Route::post('/kiriman/{deliveryOrder}/edit-qty', [\App\Http\Controllers\Gudang\KirimanController::class, 'editQty'])->name('kiriman.editQty');
        Route::get('/kiriman/{deliveryOrder}/retur', [\App\Http\Controllers\Gudang\KirimanController::class, 'retur'])->name('kiriman.retur');
        Route::post('/kiriman/{deliveryOrder}/retur', [\App\Http\Controllers\Gudang\KirimanController::class, 'submitRetur'])->name('kiriman.submitRetur');
        Route::get('/retur-do', [\App\Http\Controllers\Gudang\DoReturnApprovalController::class, 'index'])->name('retur-do.index');
        Route::post('/retur-do/{returnProduct}/approve', [\App\Http\Controllers\Gudang\DoReturnApprovalController::class, 'approve'])->name('retur-do.approve');
        Route::post('/retur-do/{returnProduct}/reject', [\App\Http\Controllers\Gudang\DoReturnApprovalController::class, 'reject'])->name('retur-do.reject');
        // Penerimaan Barang (Goods Receipt / Surat Jalan Masuk)
        Route::get('/penerimaan', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'index'])->name('penerimaan.index');
        Route::get('/penerimaan/create', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'create'])->name('penerimaan.create');
        Route::post('/penerimaan', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'store'])->name('penerimaan.store');
        Route::get('/penerimaan/{penerimaan}', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'show'])->name('penerimaan.show');
        Route::get('/penerimaan/{penerimaan}/edit', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'edit'])->name('penerimaan.edit');
        Route::put('/penerimaan/{penerimaan}', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'update'])->name('penerimaan.update');
        Route::delete('/penerimaan/{penerimaan}', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'destroy'])->name('penerimaan.destroy');
        Route::post('/penerimaan/{penerimaan}/confirm', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'confirm'])->name('penerimaan.confirm');
        Route::post('/penerimaan/{penerimaan}/void', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'void'])->name('penerimaan.void');
        Route::get('/penerimaan/{penerimaan}/pdf', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'pdf'])->name('penerimaan.pdf');
        Route::get('/penerimaan-po-items/{purchaseOrder}', [\App\Http\Controllers\Gudang\PenerimaanBarangController::class, 'poItems'])->name('penerimaan.po-items');

        // Cek Stok Real-Time & Kartu Persediaan
        Route::get('/stok', [\App\Http\Controllers\Gudang\StockController::class, 'index'])->name('stok.index');
        Route::get('/stok/kartu-persediaan', [\App\Http\Controllers\Gudang\StockController::class, 'inventoryCardReport'])->name('stok.inventory-card');
        Route::get('/stok/kartu-persediaan/pdf', [\App\Http\Controllers\Gudang\StockController::class, 'inventoryCardReportPdf'])->name('stok.inventory-card.pdf');
        Route::get('/stok/{product}/kartu', [\App\Http\Controllers\Gudang\StockController::class, 'stockCard'])->name('stok.card');
        Route::get('/stok/{product}/kartu/pdf', [\App\Http\Controllers\Gudang\StockController::class, 'stockCardPdf'])->name('stok.card.pdf');
        Route::get('/stok/{product}/kartu/excel', [\App\Http\Controllers\Gudang\StockController::class, 'stockCardExcel'])->name('stok.card.excel');

        // Pindah Stok / Transfer Antar Gudang
        Route::get('/transfer', [\App\Http\Controllers\Gudang\StockTransferController::class, 'index'])->name('transfer.index');
        Route::get('/transfer/create', [\App\Http\Controllers\Gudang\StockTransferController::class, 'create'])->name('transfer.create');
        Route::post('/transfer', [\App\Http\Controllers\Gudang\StockTransferController::class, 'store'])->name('transfer.store');
        Route::get('/transfer/{transfer}', [\App\Http\Controllers\Gudang\StockTransferController::class, 'show'])->name('transfer.show');
        Route::get('/transfer/{transfer}/edit', [\App\Http\Controllers\Gudang\StockTransferController::class, 'edit'])->name('transfer.edit');
        Route::put('/transfer/{transfer}', [\App\Http\Controllers\Gudang\StockTransferController::class, 'update'])->name('transfer.update');
        Route::delete('/transfer/{transfer}', [\App\Http\Controllers\Gudang\StockTransferController::class, 'destroy'])->name('transfer.destroy');
        Route::post('/transfer/{transfer}/request', [\App\Http\Controllers\Gudang\StockTransferController::class, 'requestTransfer'])->name('transfer.request');
        Route::post('/transfer/{transfer}/approve', [\App\Http\Controllers\Gudang\StockTransferController::class, 'approve'])->name('transfer.approve');
        Route::post('/transfer/{transfer}/reject', [\App\Http\Controllers\Gudang\StockTransferController::class, 'reject'])->name('transfer.reject');
        Route::post('/transfer/{transfer}/ship', [\App\Http\Controllers\Gudang\StockTransferController::class, 'ship'])->name('transfer.ship');
        Route::post('/transfer/{transfer}/close-remaining', [\App\Http\Controllers\Gudang\StockTransferController::class, 'closeRemaining'])->name('transfer.close-remaining');
        Route::post('/transfer-shipment/{shipment}/receive', [\App\Http\Controllers\Gudang\StockTransferController::class, 'receive'])->name('transfer.receive');
        Route::post('/transfer-shipment-item/{shipmentItem}/resolve-shortage', [\App\Http\Controllers\Gudang\StockTransferController::class, 'resolveShortage'])->name('transfer.resolve-shortage');
        Route::post('/transfer/{transfer}/revert-draft', [\App\Http\Controllers\Gudang\StockTransferController::class, 'revertDraft'])->name('transfer.revert-draft');
        Route::post('/transfer/{transfer}/void', [\App\Http\Controllers\Gudang\StockTransferController::class, 'void'])->name('transfer.void');
        Route::get('/transfer/{transfer}/pdf', [\App\Http\Controllers\Gudang\StockTransferController::class, 'pdf'])->name('transfer.pdf');
        Route::get('/transfer-available-products/{warehouse}', [\App\Http\Controllers\Gudang\StockTransferController::class, 'availableProducts'])->name('transfer.available-products');

        // Penyesuaian Stok
        Route::get('/penyesuaian', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'index'])->name('adjustment.index');
        Route::get('/penyesuaian/create', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'create'])->name('adjustment.create');
        Route::get('/penyesuaian/produk', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'products'])->name('adjustment.products');
        Route::get('/penyesuaian/rak', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'raks'])->name('adjustment.raks');
        Route::get('/penyesuaian/stok', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'stock'])->name('adjustment.stock');
        Route::post('/penyesuaian', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'store'])->name('adjustment.store');
        Route::get('/penyesuaian/{adjustment}', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'show'])->name('adjustment.show');
        Route::get('/penyesuaian/{adjustment}/edit', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'edit'])->name('adjustment.edit');
        Route::put('/penyesuaian/{adjustment}', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'update'])->name('adjustment.update');
        Route::delete('/penyesuaian/{adjustment}', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'destroy'])->name('adjustment.destroy');
        Route::post('/penyesuaian/{adjustment}/approve', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'approve'])->name('adjustment.approve');
        Route::post('/penyesuaian/{adjustment}/reject', [\App\Http\Controllers\Gudang\StockAdjustmentController::class, 'reject'])->name('adjustment.reject');
        Route::get('/warehouse-raks/{warehouse}', [\App\Http\Controllers\Gudang\StockTransferController::class, 'warehouseRaks'])->name('warehouse-raks');

        // Stock Opname & Penyesuaian Persediaan
        Route::get('/opname', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'index'])->name('opname.index');
        Route::get('/opname/create', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'create'])->name('opname.create');
        Route::post('/opname', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'store'])->name('opname.store');
        Route::get('/opname/{opname}', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'show'])->name('opname.show');
        Route::delete('/opname/{opname}', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'destroy'])->name('opname.destroy');
        Route::post('/opname/{opname}/start', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'startCount'])->name('opname.start');
        Route::post('/opname/{opname}/save-progress', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'saveProgress'])->name('opname.save-progress');
        Route::post('/opname/{opname}/complete', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'completeCount'])->name('opname.complete');
        Route::post('/opname/{opname}/recount', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'recount'])->name('opname.recount');
        Route::post('/opname/{opname}/approve', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'approve'])->name('opname.approve');
        Route::post('/opname/{opname}/cancel', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'cancel'])->name('opname.cancel');
        Route::get('/opname/{opname}/pdf', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'pdf'])->name('opname.pdf');
        Route::get('/opname/{opname}/excel', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'excel'])->name('opname.excel');
        // Lembar hitung Excel: unduh & unggah hasil fisik (bagian dari "Hitung / Simpan / Selesai", bukan Export/Import data)
        Route::get('/opname/{opname}/lembar-hitung', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'sheet'])->name('opname.sheet');
        Route::post('/opname/{opname}/lembar-hitung', [\App\Http\Controllers\Gudang\StockOpnameController::class, 'upload'])->name('opname.upload');

        // Laporan Persediaan & Mutasi Stok
        Route::prefix('laporan')->name('laporan.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Gudang\InventoryReportController::class, 'index'])->name('index');
            Route::get('/pdf', [\App\Http\Controllers\Gudang\InventoryReportController::class, 'exportPdf'])->name('pdf');
            Route::get('/excel', [\App\Http\Controllers\Gudang\InventoryReportController::class, 'exportExcel'])->name('excel');
            Route::get('/produk', [\App\Http\Controllers\Gudang\InventoryReportController::class, 'products'])->name('products');
        });
    });

    // Modul Pembelian
    Route::prefix('pembelian')->name('pembelian.')->group(function () {
        // Permintaan Pembelian (Order Request / OR)
        Route::prefix('permintaan')->name('or.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'store'])->name('store');
            Route::get('/{orderRequest}', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'show'])->name('show');
            Route::get('/{orderRequest}/edit', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'edit'])->name('edit');
            Route::put('/{orderRequest}', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'update'])->name('update');
            Route::delete('/{orderRequest}', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'destroy'])->name('destroy');
            Route::post('/{orderRequest}/request-approve', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'requestApprove'])->name('request-approve');
            Route::post('/{orderRequest}/approve', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'approve'])->name('approve');
            Route::post('/{orderRequest}/reject', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'reject'])->name('reject');
            Route::post('/{orderRequest}/close', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'close'])->name('close');
            Route::get('/{orderRequest}/pdf', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'pdf'])->name('pdf');
        });

        // Pesanan Pembelian (Purchase Order / PO)
        Route::get('/po', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'index'])->name('po.index');
        Route::get('/po/create', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'create'])->name('po.create');
        Route::post('/po', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'store'])->name('po.store');
        Route::get('/po/{purchaseOrder}', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'show'])->name('po.show');
        Route::get('/po/{purchaseOrder}/edit', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'edit'])->name('po.edit');
        Route::put('/po/{purchaseOrder}', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'update'])->name('po.update');
        Route::delete('/po/{purchaseOrder}', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'destroy'])->name('po.destroy');
        Route::post('/po/{purchaseOrder}/approve', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'approve'])->name('po.approve');
        Route::post('/po/{purchaseOrder}/request-close', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'requestClose'])->name('po.request-close');
        Route::post('/po/{purchaseOrder}/close', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'close'])->name('po.close');
        Route::post('/po/{purchaseOrder}/cancel', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'cancel'])->name('po.cancel');
        Route::get('/po/{purchaseOrder}/pdf', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'pdf'])->name('po.pdf');
        Route::get('/supplier-details/{supplier}', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'supplierDetails'])->name('supplier-details');
        Route::get('/product-details/{product}', [\App\Http\Controllers\Pembelian\PurchaseOrderController::class, 'productDetails'])->name('product-details');
        Route::get('/products/search', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'searchProducts'])->name('products.search');
        Route::get('/suppliers/search', [\App\Http\Controllers\Pembelian\OrderRequestController::class, 'searchSuppliers'])->name('suppliers.search');

        // Aliases for English / plural URL compatibility
        Route::get('/purchase-orders', function () { return redirect()->route('pembelian.po.index'); });
        Route::get('/purchase-orders/create', function () { return redirect()->route('pembelian.po.create', request()->query()); });
        Route::get('/purchase-orders/{purchaseOrder}', function ($purchaseOrder) { return redirect()->route('pembelian.po.show', $purchaseOrder); });

        // Aliases for Penerimaan Pembelian
        Route::get('/penerimaan', function () { return redirect()->route('gudang.penerimaan.index', request()->query()); })->name('receipts.index');
        Route::get('/penerimaan/create', function () { return redirect()->route('gudang.penerimaan.create', request()->query()); })->name('receipts.create');
        Route::get('/penerimaan/{penerimaan}', function ($penerimaan) { return redirect()->route('gudang.penerimaan.show', $penerimaan); })->name('receipts.show');

        // Faktur Pembelian (Purchase Invoice / AP)
        Route::get('/invoice', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoice/create', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'create'])->name('invoices.create');
        Route::post('/invoice', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'store'])->name('invoices.store');
        Route::get('/invoice/{invoice}', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/invoice/{invoice}/edit', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'edit'])->name('invoices.edit');
        Route::put('/invoice/{invoice}', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'update'])->name('invoices.update');
        Route::delete('/invoice/{invoice}', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'destroy'])->name('invoices.destroy');
        Route::post('/invoice/{invoice}/post', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'post'])->name('invoices.post');
        Route::post('/invoice/{invoice}/cancel', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'cancel'])->name('invoices.cancel');
        Route::get('/invoice/{invoice}/pdf', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'pdf'])->name('invoices.pdf');
        // Landed cost v2 Step 2: biaya pihak ke-3 (REF) pada invoice pembelian
        Route::post('/invoice/{invoice}/biaya', [\App\Http\Controllers\Pembelian\PurchaseCostController::class, 'store'])->name('invoices.costs.store');
        Route::post('/invoice/{invoice}/biaya/{purchaseCost}/batal', [\App\Http\Controllers\Pembelian\PurchaseCostController::class, 'cancel'])->name('invoices.costs.cancel');
        Route::get('/invoice-available-receipts/{supplier}', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'availableReceipts'])->name('invoices.available-receipts');
        Route::get('/invoice-receipt-details', [\App\Http\Controllers\Pembelian\PurchaseInvoiceController::class, 'receiptDetails'])->name('invoices.receipt-details');

        // Pembayaran Hutang Vendor (Vendor Payment / AP Settlement)
        Route::get('/pembayaran', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'index'])->name('payments.index');
        Route::get('/pembayaran/create', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'create'])->name('payments.create');
        Route::post('/pembayaran', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'store'])->name('payments.store');
        Route::get('/pembayaran/{payment}', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'show'])->name('payments.show');
        Route::get('/pembayaran/{payment}/edit', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'edit'])->name('payments.edit');
        Route::put('/pembayaran/{payment}', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'update'])->name('payments.update');
        Route::delete('/pembayaran/{payment}', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'destroy'])->name('payments.destroy');
        Route::post('/pembayaran/{payment}/post', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'post'])->name('payments.post');
        Route::post('/pembayaran/{payment}/cancel', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'cancel'])->name('payments.cancel');
        Route::get('/pembayaran/{payment}/pdf', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'pdf'])->name('payments.pdf');
        Route::get('/pembayaran-supplier-invoices/{supplier}', [\App\Http\Controllers\Pembelian\VendorPaymentController::class, 'supplierInvoices'])->name('payments.supplier-invoices');

        // Aliases for vendor payments
        Route::get('/vendor-payments', function () { return redirect()->route('pembelian.payments.index'); });
        Route::get('/vendor-payments/create', function () { return redirect()->route('pembelian.payments.create', request()->query()); });
        Route::get('/vendor-payments/{payment}', function ($payment) { return redirect()->route('pembelian.payments.show', $payment); });

        // Retur Pembelian & Debit Note (Purchase Return & Debit Note)
        Route::get('/retur', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'index'])->name('returns.index');
        Route::get('/retur/create', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'create'])->name('returns.create');
        Route::post('/retur', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'store'])->name('returns.store');
        Route::get('/retur/{return}', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'show'])->name('returns.show');
        Route::get('/retur/{return}/edit', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'edit'])->name('returns.edit');
        Route::put('/retur/{return}', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'update'])->name('returns.update');
        Route::delete('/retur/{return}', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'destroy'])->name('returns.destroy');
        Route::post('/retur/{return}/submit', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'submit'])->name('returns.submit');
        Route::post('/retur/{return}/approve', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'approve'])->name('returns.approve');
        Route::post('/retur/{return}/reject', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'reject'])->name('returns.reject');
        Route::post('/retur/{return}/resolution', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'updateResolution'])->name('returns.resolution');
        Route::get('/retur/{return}/pdf', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'pdf'])->name('returns.pdf');
        Route::get('/retur-supplier-receipts/{supplier}', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'supplierReceipts'])->name('returns.supplier-receipts');
        Route::get('/retur-receipt-items/{receipt}', [\App\Http\Controllers\Pembelian\PurchaseReturnController::class, 'receiptItems'])->name('returns.receipt-items');

        // Aliases for English / plural URL compatibility
        Route::get('/purchase-returns', function () { return redirect()->route('pembelian.returns.index'); });
        Route::get('/purchase-returns/create', function () { return redirect()->route('pembelian.returns.create', request()->query()); });
        Route::get('/purchase-returns/{return}', function ($return) { return redirect()->route('pembelian.returns.show', $return); });

        // Laporan Pembelian
        Route::prefix('laporan')->name('laporan.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Pembelian\PurchaseReportController::class, 'index'])->name('index');
            Route::get('/pdf', [\App\Http\Controllers\Pembelian\PurchaseReportController::class, 'exportPdf'])->name('pdf');
            Route::get('/excel', [\App\Http\Controllers\Pembelian\PurchaseReportController::class, 'exportExcel'])->name('excel');
        });
    });

    // Modul Keuangan & Akuntansi
    Route::prefix('keuangan')->name('keuangan.')->group(function () {
        // Tutup Buku (periode akuntansi)
        Route::get('/tutup-buku', [\App\Http\Controllers\Keuangan\AccountingPeriodController::class, 'index'])->name('period.index');
        Route::get('/tutup-buku/create', [\App\Http\Controllers\Keuangan\AccountingPeriodController::class, 'create'])->name('period.create');
        Route::post('/tutup-buku', [\App\Http\Controllers\Keuangan\AccountingPeriodController::class, 'store'])->name('period.store');
        Route::get('/tutup-buku/{period}/tutup', [\App\Http\Controllers\Keuangan\AccountingPeriodController::class, 'closeForm'])->name('period.close.form');
        Route::post('/tutup-buku/{period}/tutup', [\App\Http\Controllers\Keuangan\AccountingPeriodController::class, 'close'])->name('period.close');
        Route::post('/tutup-buku/{period}/buka', [\App\Http\Controllers\Keuangan\AccountingPeriodController::class, 'reopen'])->name('period.reopen');
        Route::delete('/tutup-buku/{period}', [\App\Http\Controllers\Keuangan\AccountingPeriodController::class, 'destroy'])->name('period.destroy');

        // Kas & Bank (Mutasi Masuk & Keluar)
        Route::get('/kas-bank', [\App\Http\Controllers\Keuangan\CashBankController::class, 'index'])->name('cashbank.index');
        Route::get('/kas-bank/create', [\App\Http\Controllers\Keuangan\CashBankController::class, 'create'])->name('cashbank.create');
        Route::post('/kas-bank', [\App\Http\Controllers\Keuangan\CashBankController::class, 'store'])->name('cashbank.store');
        Route::get('/kas-bank/{transaction}', [\App\Http\Controllers\Keuangan\CashBankController::class, 'show'])->name('cashbank.show');
        Route::delete('/kas-bank/{transaction}', [\App\Http\Controllers\Keuangan\CashBankController::class, 'destroy'])->name('cashbank.destroy');
        Route::get('/kas-bank/{transaction}/pdf', [\App\Http\Controllers\Keuangan\CashBankController::class, 'pdf'])->name('cashbank.pdf');

        // Transfer Antar Kas & Bank
        Route::get('/transfer/create', [\App\Http\Controllers\Keuangan\CashBankController::class, 'createTransfer'])->name('cashbank.transfer.create');
        Route::post('/transfer', [\App\Http\Controllers\Keuangan\CashBankController::class, 'storeTransfer'])->name('cashbank.transfer.store');
        Route::get('/transfer/{transfer}', [\App\Http\Controllers\Keuangan\CashBankController::class, 'showTransfer'])->name('cashbank.transfer.show');
        Route::post('/transfer/{transfer}/cancel', [\App\Http\Controllers\Keuangan\CashBankController::class, 'cancelTransfer'])->name('cashbank.transfer.cancel');
        Route::delete('/transfer/{transfer}', [\App\Http\Controllers\Keuangan\CashBankController::class, 'destroyTransfer'])->name('cashbank.transfer.destroy');
        Route::get('/transfer/{transfer}/pdf', [\App\Http\Controllers\Keuangan\CashBankController::class, 'pdfTransfer'])->name('cashbank.transfer.pdf');

        // Aliases for compatibility
        Route::get('/kas-bank-transfer/create', function () { return redirect()->route('keuangan.cashbank.transfer.create'); });

        // Buku Besar & Jurnal Umum
        Route::get('/jurnal', [\App\Http\Controllers\Keuangan\JournalController::class, 'index'])->name('journal.index');
        Route::get('/jurnal/buku-besar', [\App\Http\Controllers\Keuangan\JournalController::class, 'ledger'])->name('journal.ledger');
        Route::get('/jurnal/create', [\App\Http\Controllers\Keuangan\JournalController::class, 'create'])->name('journal.create');
        Route::post('/jurnal', [\App\Http\Controllers\Keuangan\JournalController::class, 'store'])->name('journal.store');
        Route::get('/jurnal/{reference}', [\App\Http\Controllers\Keuangan\JournalController::class, 'show'])->name('journal.show');
        Route::post('/jurnal/{reference}/reverse', [\App\Http\Controllers\Keuangan\JournalController::class, 'reverse'])->name('journal.reverse');
        Route::delete('/jurnal/{reference}', [\App\Http\Controllers\Keuangan\JournalController::class, 'destroy'])->name('journal.destroy');
        Route::get('/jurnal/{reference}/pdf', [\App\Http\Controllers\Keuangan\JournalController::class, 'pdf'])->name('journal.pdf');

        // Bagan Akun (COA) Alias
        Route::get('/coa', function () { return redirect()->route('master.coa.index'); })->name('coa.index');

        // Manajemen Aset Tetap
        Route::prefix('aset')->name('asset.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Keuangan\AssetController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Keuangan\AssetController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Keuangan\AssetController::class, 'store'])->name('store');

            // Pusat Depresiasi Bulanan (Harus didefinisikan sebelum /{asset})
            Route::prefix('depresiasi')->name('depreciation.')->group(function () {
                Route::get('/', [\App\Http\Controllers\Keuangan\AssetDepreciationController::class, 'index'])->name('index');
                Route::post('/process-monthly', [\App\Http\Controllers\Keuangan\AssetDepreciationController::class, 'processMonthly'])->name('process-monthly');
                Route::post('/{asset}/process-single', [\App\Http\Controllers\Keuangan\AssetDepreciationController::class, 'processSingle'])->name('process-single');
                Route::post('/{depreciation}/reverse', [\App\Http\Controllers\Keuangan\AssetDepreciationController::class, 'reverse'])->name('reverse');
                Route::get('/pdf', [\App\Http\Controllers\Keuangan\AssetDepreciationController::class, 'pdf'])->name('pdf');
            });

            // Mutasi Transfer Aset Antar Cabang
            Route::prefix('transfer')->name('transfer.')->group(function () {
                Route::get('/', [\App\Http\Controllers\Keuangan\AssetTransferController::class, 'index'])->name('index');
                Route::get('/create', [\App\Http\Controllers\Keuangan\AssetTransferController::class, 'create'])->name('create');
                Route::post('/', [\App\Http\Controllers\Keuangan\AssetTransferController::class, 'store'])->name('store');
                Route::get('/{transfer}', [\App\Http\Controllers\Keuangan\AssetTransferController::class, 'show'])->name('show');
                Route::post('/{transfer}/approve', [\App\Http\Controllers\Keuangan\AssetTransferController::class, 'approve'])->name('approve');
                Route::post('/{transfer}/complete', [\App\Http\Controllers\Keuangan\AssetTransferController::class, 'complete'])->name('complete');
                Route::post('/{transfer}/cancel', [\App\Http\Controllers\Keuangan\AssetTransferController::class, 'cancel'])->name('cancel');
                Route::post('/{transfer}/void', [\App\Http\Controllers\Keuangan\AssetTransferController::class, 'void'])->name('void');
                Route::get('/{transfer}/pdf', [\App\Http\Controllers\Keuangan\AssetTransferController::class, 'pdf'])->name('pdf');
            });

            // Pelepasan / Disposal Aset Tetap
            Route::prefix('disposal')->name('disposal.')->group(function () {
                Route::get('/', [\App\Http\Controllers\Keuangan\AssetDisposalController::class, 'index'])->name('index');
                Route::get('/create', [\App\Http\Controllers\Keuangan\AssetDisposalController::class, 'create'])->name('create');
                Route::post('/', [\App\Http\Controllers\Keuangan\AssetDisposalController::class, 'store'])->name('store');
                Route::get('/{disposal}', [\App\Http\Controllers\Keuangan\AssetDisposalController::class, 'show'])->name('show');
                Route::post('/{disposal}/void', [\App\Http\Controllers\Keuangan\AssetDisposalController::class, 'void'])->name('void');
                Route::get('/{disposal}/pdf', [\App\Http\Controllers\Keuangan\AssetDisposalController::class, 'pdf'])->name('pdf');
            });

            Route::get('/{asset}', [\App\Http\Controllers\Keuangan\AssetController::class, 'show'])->name('show');
            Route::get('/{asset}/edit', [\App\Http\Controllers\Keuangan\AssetController::class, 'edit'])->name('edit');
            Route::put('/{asset}', [\App\Http\Controllers\Keuangan\AssetController::class, 'update'])->name('update');
            Route::delete('/{asset}', [\App\Http\Controllers\Keuangan\AssetController::class, 'destroy'])->name('destroy');
            Route::get('/{asset}/pdf', [\App\Http\Controllers\Keuangan\AssetController::class, 'pdf'])->name('pdf');
            Route::post('/{asset}/post-acquisition-journal', [\App\Http\Controllers\Keuangan\AssetController::class, 'postAcquisitionJournal'])->name('post-acquisition-journal');
            Route::post('/{asset}/calculate-depreciation', [\App\Http\Controllers\Keuangan\AssetController::class, 'calculateDepreciation'])->name('calculate-depreciation');
        });
    });

    // Landed cost v2: Tagihan Biaya Vendor dari REF biaya pembelian (Step 3); PPh 23 dipotong saat bayar
    Route::prefix('pembelian/tagihan-biaya-vendor')->name('pembelian.cost-bills.')->controller(\App\Http\Controllers\Pembelian\PurchaseCostBillController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/buat', 'create')->name('create');
        Route::get('/cari-vendor', 'supplierSearch')->name('supplier-search');
        Route::get('/cari-ref', 'refSearch')->name('ref-search');
        Route::post('/', 'store')->name('store');
        Route::get('/{costBill}', 'show')->name('show');
        Route::post('/{costBill}/batal', 'cancel')->name('cancel');
    });

    Route::prefix('pembelian/tagihan-non-barang')->name('pembelian.non-goods-bills.')->controller(\App\Http\Controllers\Pembelian\NonGoodsBillController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/buat', 'create')->name('create');
        Route::get('/cari-vendor', 'supplierSearch')->name('supplier-search');
        Route::get('/import/template', 'importTemplate')->name('import-template');
        Route::post('/import', 'importStore')->name('import-store');
        Route::post('/', 'store')->name('store');
        Route::get('/{bill}', 'show')->name('show');
        Route::post('/{bill}/batal', 'cancel')->name('cancel');
    });

    // Permintaan Bayar non-barang (Keuangan) + tanda tangan digital pengguna
    Route::prefix('keuangan/permintaan-bayar')->name('keuangan.payment-requests.')->controller(\App\Http\Controllers\Keuangan\ExpenseRequestController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/buat', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/{paymentRequest}', 'show')->name('show');
        Route::get('/{paymentRequest}/ubah', 'edit')->name('edit');
        Route::put('/{paymentRequest}', 'update')->name('update');
        Route::post('/{paymentRequest}/ajukan', 'submit')->name('submit');
        Route::post('/{paymentRequest}/setujui', 'approve')->name('approve');
        Route::post('/{paymentRequest}/tolak', 'reject')->name('reject');
        Route::post('/{paymentRequest}/bayar', 'pay')->name('pay');
        Route::post('/{paymentRequest}/batal', 'cancel')->name('cancel');
        Route::get('/{paymentRequest}/voucher', 'pdf')->name('pdf');
    });
    Route::get('/tanda-tangan-saya', [\App\Http\Controllers\SignatureController::class, 'edit'])->name('signature.edit');
    Route::post('/tanda-tangan-saya', [\App\Http\Controllers\SignatureController::class, 'update'])->name('signature.update');
    Route::get('/tanda-tangan/{signature}', [\App\Http\Controllers\SignatureController::class, 'image'])->name('signature.image');

    // Pusat Laporan (satu menu untuk semua laporan; Excel khusus Owner / Super Admin lewat checklist akses)
    Route::prefix('laporan')->name('laporan.')->controller(\App\Http\Controllers\Laporan\ReportCenterController::class)->group(function () {
        Route::get('/', 'index')->name('pusat.index');
        Route::get('/detail-penjualan', 'salesDetail')->name('penjualan-detail.index');
        Route::get('/detail-penjualan/pdf', 'salesDetailPdf')->name('penjualan-detail.pdf');
        Route::get('/detail-penjualan/excel', 'salesDetailExcel')->name('penjualan-detail.excel');
        Route::get('/detail-pembelian', 'purchaseDetail')->name('pembelian-detail.index');
        Route::get('/detail-pembelian/supplier', 'purchaseDetailSuppliers')->name('pembelian-detail.suppliers');
        Route::get('/detail-pembelian/pdf', 'purchaseDetailPdf')->name('pembelian-detail.pdf');
        Route::get('/detail-pembelian/excel', 'purchaseDetailExcel')->name('pembelian-detail.excel');
        Route::get('/stok-terjual', 'soldStock')->name('stok-terjual.index');
        Route::get('/stok-terjual/pdf', 'soldStockPdf')->name('stok-terjual.pdf');
        Route::get('/stok-terjual/excel', 'soldStockExcel')->name('stok-terjual.excel');
        Route::get('/cetak-produk', 'productList')->name('cetak-produk.index');
        Route::get('/cetak-produk/pdf', 'productListPdf')->name('cetak-produk.pdf');
        Route::get('/cetak-produk/excel', 'productListExcel')->name('cetak-produk.excel');
    });

    // Pusat Laporan > Gambaran Usaha (owner)
    Route::prefix('laporan')->name('laporan.')->controller(\App\Http\Controllers\Laporan\OwnerReportController::class)->group(function () {
        Route::get('/ringkasan-bisnis', 'summary')->name('ringkasan-bisnis.index');
        Route::get('/ringkasan-bisnis/excel', 'summaryExcel')->name('ringkasan-bisnis.excel');
        Route::get('/laba-produk-customer', 'profitability')->name('laba-produk-customer.index');
        Route::get('/laba-produk-customer/excel', 'profitabilityExcel')->name('laba-produk-customer.excel');
        Route::get('/modal-tertahan-stok', 'slowStock')->name('stok-lambat.index');
        Route::get('/modal-tertahan-stok/excel', 'slowStockExcel')->name('stok-lambat.excel');
        Route::get('/bypass', 'overrides')->name('bypass.index');
        Route::get('/bypass/excel', 'overridesExcel')->name('bypass.excel');
        Route::get('/sj-belum-diinvoice', 'uninvoiced')->name('sj-belum-invoice.index');
        Route::get('/sj-belum-diinvoice/excel', 'uninvoicedExcel')->name('sj-belum-invoice.excel');
    });

    // Modul Laporan Keuangan
    Route::prefix('laporan')->name('laporan.')->group(function () {
        Route::get('/keuangan', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'index'])->name('financial.index');
        Route::get('/keuangan/neraca-saldo', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'trialBalance'])->name('financial.trial-balance');
        Route::get('/keuangan/neraca-saldo/pdf', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'trialBalancePdf'])->name('financial.trial-balance.pdf');
        Route::get('/keuangan/neraca-saldo/excel', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'trialBalanceExcel'])->name('financial.trial-balance.excel');
        Route::get('/keuangan/laba-rugi', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'incomeStatement'])->name('financial.income-statement');
        Route::get('/keuangan/laba-rugi/pdf', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'incomeStatementPdf'])->name('financial.income-statement.pdf');
        Route::get('/keuangan/laba-rugi/excel', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'incomeStatementExcel'])->name('financial.income-statement.excel');
        Route::get('/keuangan/neraca', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'balanceSheet'])->name('financial.balance-sheet');
        Route::get('/keuangan/neraca/pdf', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'balanceSheetPdf'])->name('financial.balance-sheet.pdf');
        Route::get('/keuangan/neraca/excel', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'balanceSheetExcel'])->name('financial.balance-sheet.excel');
        Route::get('/keuangan/arus-kas', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'cashFlow'])->name('financial.cash-flow');
        Route::get('/keuangan/arus-kas/excel', [\App\Http\Controllers\Laporan\FinancialReportController::class, 'cashFlowExcel'])->name('financial.cash-flow.excel');
    });

    // Master Data
    Route::prefix('master')->name('master.')->group(function () {
        // Master Produk
        Route::get('/produk/api/generate-sku', [\App\Http\Controllers\Master\ProductController::class, 'generateSku'])->name('products.generate-sku');
        Route::post('/produk/{product}/toggle-active', [\App\Http\Controllers\Master\ProductController::class, 'toggleActive'])->name('products.toggle-active');
        Route::resource('produk', \App\Http\Controllers\Master\ProductController::class)
            ->names('products')
            ->parameters(['produk' => 'product']);

        // Master Customer
        Route::get('/customer/api/generate-code', [\App\Http\Controllers\Master\CustomerController::class, 'generateCode'])->name('customers.generate-code');
        Route::get('/customer/api/check-duplicates', [\App\Http\Controllers\Master\CustomerController::class, 'checkDuplicates'])->name('customers.check-duplicates');
        Route::get('/customer/{customer}/gabung', [\App\Http\Controllers\Master\CustomerMergeController::class, 'create'])->name('customers.merge.create');
        Route::post('/customer/{customer}/gabung', [\App\Http\Controllers\Master\CustomerMergeController::class, 'store'])->name('customers.merge.store');
        Route::post('/customer-gabung/{merge}/batal', [\App\Http\Controllers\Master\CustomerMergeController::class, 'revert'])->name('customers.merge.revert');
        Route::resource('customer', \App\Http\Controllers\Master\CustomerController::class)->names('customers');

        // Master Supplier
        Route::get('/supplier/api/generate-code', [\App\Http\Controllers\Master\SupplierController::class, 'generateCode'])->name('suppliers.generate-code');
        Route::get('/supplier/api/check-duplicates', [\App\Http\Controllers\Master\SupplierController::class, 'checkDuplicates'])->name('suppliers.check-duplicates');
        Route::post('/supplier/{supplier}/toggle-active', [\App\Http\Controllers\Master\SupplierController::class, 'toggleActive'])->name('suppliers.toggle-active');
        Route::post('/supplier/{supplier}/merge', [\App\Http\Controllers\Master\SupplierController::class, 'merge'])->name('suppliers.merge');
        Route::resource('supplier', \App\Http\Controllers\Master\SupplierController::class)->names('suppliers');

        // Master Bagan Akun (COA)
        Route::resource('coa', \App\Http\Controllers\Master\ChartOfAccountController::class)
            ->names('coa')
            ->parameters(['coa' => 'coa']);

        // Master Cabang
        Route::resource('cabang', \App\Http\Controllers\Master\CabangController::class)
            ->names('cabang')
            ->parameters(['cabang' => 'cabang']);

        // Master Gudang & Rak
        Route::resource('gudang', \App\Http\Controllers\Master\WarehouseController::class)
            ->names('gudang')
            ->parameters(['gudang' => 'gudang']);

        Route::resource('rak', \App\Http\Controllers\Master\RakController::class)
            ->only(['store', 'update', 'destroy'])
            ->names('rak')
            ->parameters(['rak' => 'rak']);

        // Master Satuan (UOM)
        Route::resource('satuan', \App\Http\Controllers\Master\UnitOfMeasureController::class)
            ->names('satuan')
            ->parameters(['satuan' => 'satuan']);

        // Master Kategori Produk
        Route::resource('kategori', \App\Http\Controllers\Master\ProductCategoryController::class)
            ->names('kategori')
            ->parameters(['kategori' => 'kategori']);

        // Master Armada: Kendaraan & Driver
        Route::resource('kendaraan', \App\Http\Controllers\Master\VehicleController::class)
            ->names('kendaraan')
            ->parameters(['kendaraan' => 'kendaraan']);

        Route::resource('driver', \App\Http\Controllers\Master\DriverController::class)
            ->names('driver')
            ->parameters(['driver' => 'driver']);

        // Master Mata Uang & Valuta
        Route::resource('mata-uang', \App\Http\Controllers\Master\CurrencyController::class)
            ->names('mata-uang')
            ->parameters(['mata-uang' => 'mata_uang']);

        // Master Pengaturan Pajak
        Route::resource('pajak', \App\Http\Controllers\Master\TaxSettingController::class)
            ->names('pajak')
            ->parameters(['pajak' => 'pajak']);
    });

    // Export / Import Excel-CSV semua halaman data, khusus Owner / Super Admin (akhiran route = "export"/"import*")
    Route::prefix('data/{page}')->name('data-transfer.')->where(['page' => '[a-z0-9.-]+'])->group(function () {
        Route::get('/export', [\App\Http\Controllers\DataTransferController::class, 'export'])->name('export');
        Route::get('/import', [\App\Http\Controllers\DataTransferController::class, 'importForm'])->name('import');
        Route::get('/import/template', [\App\Http\Controllers\DataTransferController::class, 'importTemplate'])->name('import-template');
        Route::post('/import/periksa', [\App\Http\Controllers\DataTransferController::class, 'importCheck'])->name('import-check');
        Route::post('/import/proses', [\App\Http\Controllers\DataTransferController::class, 'importStore'])->name('import-store');
        // Import dokumen transaksi: setiap No. Ref menjadi dokumen BARU berstatus Draft (Ko Handy 16 Des 2026)
        Route::get('/import-dokumen', [\App\Http\Controllers\DataTransferController::class, 'importDocForm'])->name('import-doc');
        Route::get('/import-dokumen/template', [\App\Http\Controllers\DataTransferController::class, 'importDocTemplate'])->name('import-doc-template');
        Route::post('/import-dokumen', [\App\Http\Controllers\DataTransferController::class, 'importDocStore'])->name('import-doc-store');
    });

    // Pengaturan
    Route::prefix('pengaturan')->name('settings.')->group(function () {
        Route::post('/pengguna/{user}/toggle-active', [\App\Http\Controllers\Pengaturan\UserController::class, 'toggleActive'])->name('users.toggle-active');
        Route::post('/pengguna/{user}/reset-password', [\App\Http\Controllers\Pengaturan\UserController::class, 'resetPassword'])->name('users.reset-password');
        // Peran & Hak Akses (checklist), khusus Owner / Super Admin
        Route::get('/pengguna/{user}/akses', [\App\Http\Controllers\Pengaturan\UserAccessController::class, 'edit'])->name('users.access.edit');
        Route::put('/pengguna/{user}/akses', [\App\Http\Controllers\Pengaturan\UserAccessController::class, 'update'])->name('users.access.update');
        Route::post('/pengguna/{user}/akses/salin', [\App\Http\Controllers\Pengaturan\UserAccessController::class, 'copyFrom'])->name('users.access.copy');
        Route::post('/pengguna/{user}/akses/reset', [\App\Http\Controllers\Pengaturan\UserAccessController::class, 'reset'])->name('users.access.reset');
        // Jam kerja sistem & lembur per peran, khusus Owner / Super Admin
        Route::get('/jam-kerja', [\App\Http\Controllers\Pengaturan\WorkHoursController::class, 'edit'])->name('work-hours.edit');
        Route::put('/jam-kerja', [\App\Http\Controllers\Pengaturan\WorkHoursController::class, 'update'])->name('work-hours.update');
        Route::put('/peran/{role}/jam-kerja', [\App\Http\Controllers\Pengaturan\WorkHoursController::class, 'updateRole'])->name('roles.work-hours.update');
        Route::post('/peran/{role}/duplikat', [\App\Http\Controllers\Pengaturan\RoleAccessController::class, 'duplicate'])->name('roles.duplicate');
        Route::resource('peran', \App\Http\Controllers\Pengaturan\RoleAccessController::class)
            ->except(['show'])
            ->names('roles')
            ->parameters(['peran' => 'role']);
        Route::resource('pengguna', \App\Http\Controllers\Pengaturan\UserController::class)
            ->names('users')
            ->parameters(['pengguna' => 'user']);
        Route::get('/audit-trail', [\App\Http\Controllers\Pengaturan\AuditTrailController::class, 'index'])->name('audit-trail.index');
        Route::get('/audit-trail/{activity}', [\App\Http\Controllers\Pengaturan\AuditTrailController::class, 'show'])->name('audit-trail.show')->whereNumber('activity');
        Route::put('/aturan-persetujuan/approve-otomatis-so', [\App\Http\Controllers\Pengaturan\ApprovalRuleController::class, 'updateAutoSaleOrder'])->name('approval-rules.auto-so');
        Route::put('/aturan-persetujuan/selisih-pembayaran', [\App\Http\Controllers\Pengaturan\ApprovalRuleController::class, 'updateReceiptRounding'])->name('approval-rules.receipt-rounding');
        Route::resource('aturan-persetujuan', \App\Http\Controllers\Pengaturan\ApprovalRuleController::class)
            ->only(['index', 'create', 'store', 'edit', 'update'])
            ->names('approval-rules')
            ->parameters(['aturan-persetujuan' => 'approvalRule']);
    });

    // Modul Manufaktur & Produksi
    Route::prefix('manufaktur')->name('manufaktur.')->group(function () {
        // Resep Produksi (Bill of Material / BOM)
        Route::prefix('pecah-satuan')->name('pecah-satuan.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Manufaktur\UnitBreakdownController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Manufaktur\UnitBreakdownController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Manufaktur\UnitBreakdownController::class, 'store'])->name('store');
            Route::get('/api/products', [\App\Http\Controllers\Manufaktur\UnitBreakdownController::class, 'products'])->name('products');
            Route::get('/api/raks', [\App\Http\Controllers\Manufaktur\UnitBreakdownController::class, 'raks'])->name('raks');
            Route::get('/api/stock', [\App\Http\Controllers\Manufaktur\UnitBreakdownController::class, 'stock'])->name('stock');
            Route::get('/{unitBreakdown}', [\App\Http\Controllers\Manufaktur\UnitBreakdownController::class, 'show'])->name('show')->whereNumber('unitBreakdown');
        });

        Route::prefix('bom')->name('bom.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'store'])->name('store');
            Route::get('/api/generate-code', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'generateCode'])->name('generate-code');
            Route::get('/api/product-details/{product}', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'productDetails'])->name('product-details');
            Route::get('/{billOfMaterial}', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'show'])->name('show');
            Route::get('/{billOfMaterial}/edit', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'edit'])->name('edit');
            Route::put('/{billOfMaterial}', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'update'])->name('update');
            Route::delete('/{billOfMaterial}', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'destroy'])->name('destroy');
            Route::post('/{billOfMaterial}/toggle-active', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'toggleActive'])->name('toggle-active');
            Route::get('/{billOfMaterial}/pdf', [\App\Http\Controllers\Manufaktur\BillOfMaterialController::class, 'pdf'])->name('pdf');
        });

        // Surat Perintah Kerja (SPK / Manufacturing Order)
        Route::prefix('spk')->name('spk.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'store'])->name('store');
            Route::get('/api/bom-details/{billOfMaterial}', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'bomDetails'])->name('bom-details');
            Route::get('/{manufacturingOrder}', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'show'])->name('show');
            Route::get('/{manufacturingOrder}/edit', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'edit'])->name('edit');
            Route::put('/{manufacturingOrder}', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'update'])->name('update');
            Route::delete('/{manufacturingOrder}', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'destroy'])->name('destroy');
            Route::post('/{manufacturingOrder}/start', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'start'])->name('start');
            Route::post('/{manufacturingOrder}/cancel', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'cancel'])->name('cancel');
            Route::get('/{manufacturingOrder}/pdf', [\App\Http\Controllers\Manufaktur\ManufacturingOrderController::class, 'pdf'])->name('pdf');
        });

        // Pengeluaran & Retur Bahan Baku (Material Issue & Return)
        Route::prefix('material-issue')->name('material-issue.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'store'])->name('store');
            Route::get('/api/spk-materials/{manufacturingOrder}', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'apiSpkMaterials'])->name('spk-materials');
            Route::get('/api/product-details/{product}', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'apiProductDetails'])->name('product-details');
            Route::get('/{materialIssue}', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'show'])->name('show');
            Route::get('/{materialIssue}/edit', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'edit'])->name('edit');
            Route::put('/{materialIssue}', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'update'])->name('update');
            Route::delete('/{materialIssue}', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'destroy'])->name('destroy');
            Route::post('/{materialIssue}/submit-approval', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'submitApproval'])->name('submit-approval');
            Route::post('/{materialIssue}/confirm-warehouse', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'confirmWarehouse'])->name('confirm-warehouse');
            Route::post('/{materialIssue}/complete', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'complete'])->name('complete');
            Route::post('/{materialIssue}/reject', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'reject'])->name('reject');
            Route::post('/{materialIssue}/cancel', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'cancel'])->name('cancel');
            Route::post('/{materialIssue}/void', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'void'])->name('void');
            Route::get('/{materialIssue}/pdf', [\App\Http\Controllers\Manufaktur\MaterialIssueController::class, 'pdf'])->name('pdf');
        });

        // Hasil Produksi (Production Output)
        Route::prefix('production')->name('production.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'store'])->name('store');
            Route::get('/api/spk-details', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'apiSpkDetails'])->name('spk-details');
            Route::get('/{production}', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'show'])->name('show');
            Route::get('/{production}/edit', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'edit'])->name('edit');
            Route::put('/{production}', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'update'])->name('update');
            Route::delete('/{production}', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'destroy'])->name('destroy');
            Route::post('/{production}/finish', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'finish'])->name('finish');
            Route::post('/{production}/revert-draft', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'revertDraft'])->name('revert-draft');
            Route::get('/{production}/pdf', [\App\Http\Controllers\Manufaktur\ProductionController::class, 'pdf'])->name('pdf');
        });

        // Quality Control Manufacture (QC Pabrik)
        Route::prefix('qc')->name('qc.')->group(function () {
            Route::get('/', [\App\Http\Controllers\Manufaktur\QualityControlManufactureController::class, 'index'])->name('index');
            Route::get('/create', [\App\Http\Controllers\Manufaktur\QualityControlManufactureController::class, 'create'])->name('create');
            Route::post('/', [\App\Http\Controllers\Manufaktur\QualityControlManufactureController::class, 'store'])->name('store');
            Route::get('/api/raks', [\App\Http\Controllers\Manufaktur\QualityControlManufactureController::class, 'apiRaks'])->name('raks');
            Route::get('/{qc}', [\App\Http\Controllers\Manufaktur\QualityControlManufactureController::class, 'show'])->name('show');
            Route::get('/{qc}/process', [\App\Http\Controllers\Manufaktur\QualityControlManufactureController::class, 'processForm'])->name('process-form');
            Route::post('/{qc}/process', [\App\Http\Controllers\Manufaktur\QualityControlManufactureController::class, 'process'])->name('process');
            Route::get('/{qc}/pdf', [\App\Http\Controllers\Manufaktur\QualityControlManufactureController::class, 'pdf'])->name('pdf');
        });

        // Aliases for compatibility
        Route::get('/manufacturing-orders', function () { return redirect()->route('manufaktur.spk.index'); });
        Route::get('/bill-of-materials', function () { return redirect()->route('manufaktur.bom.index'); });
        Route::get('/material-issues', function () { return redirect()->route('manufaktur.material-issue.index'); });
        Route::get('/productions', function () { return redirect()->route('manufaktur.production.index'); });
        Route::get('/quality-controls', function () { return redirect()->route('manufaktur.qc.index'); });
    });

    // Redirect Lockdown Filament: Seluruh lalu lintas /admin dialihkan langsung ke /dashboard Blade Native
    Route::any('/admin/{any?}', function () {
        return redirect()->route('dashboard');
    })->where('any', '.*')->name('admin.lockdown');
});