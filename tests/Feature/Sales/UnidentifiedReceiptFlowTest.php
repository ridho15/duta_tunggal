<?php

/**
 * Dana masuk tanpa nama customer (Ko Handy 14 Des 2026): catat → Dr Bank / Cr 2160.05;
 * kasir alihkan ke customer → titip dana (Dr 2160.05 / Cr 2160.04), Bank tidak bertambah dua kali.
 */

use App\Models\ChartOfAccount;
use App\Models\Deposit;
use App\Models\JournalEntry;
use App\Models\UnidentifiedReceipt;
use App\Support\CustomerReceiptAccounts;
use Spatie\Permission\Models\Role;

function dbtNet(int $coaId): float
{
    $q = JournalEntry::withoutGlobalScopes()->where('coa_id', $coaId);

    return round((float) $q->sum('debit') - (float) $q->sum('credit'), 2);
}

it('dana tanpa nama: dicatat ke penampung, lalu dialihkan kasir jadi titip dana customer yang bisa dipakai', function () {
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $bank = ChartOfAccount::firstOrCreate(['code' => '1112.01'], ['name' => 'Bank BCA', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]);
    $deposit = ChartOfAccount::firstOrCreate(['code' => config('coa.customer_deposit')], ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]);
    $holding = ChartOfAccount::firstOrCreate(['code' => config('coa.unidentified_deposit')], ['name' => 'Titipan Belum Teridentifikasi', 'type' => 'Liability', 'is_active' => true]);

    $this->actingAs($ctx['user'])->post(route('penjualan.receipts.unidentified-store'), [
        'receipt_date' => now()->toDateString(), 'payment_method' => 'Transfer', 'coa_id' => $bank->id,
        'amount' => 5000000, 'reference' => 'TRF BCA 0912',
    ])->assertSessionHasNoErrors();

    $row = UnidentifiedReceipt::firstOrFail();
    expect($row->isOpen())->toBeTrue()
        ->and(dbtNet($bank->id))->toBe(5000000.0)
        ->and(dbtNet($holding->id))->toBe(-5000000.0)
        ->and(Deposit::availableForCustomer($ctx['customer']->id))->toBe(0.0);

    // Penampung tidak boleh dipakai sebagai akun "Titipan" untuk melunasi invoice.
    expect(CustomerReceiptAccounts::options('Deposit'))->not->toHaveKey($holding->id);

    $this->get(route('penjualan.receipts.unidentified'))->assertOk()->assertSee($row->number)->assertSee('Alihkan ke customer');

    $this->post(route('penjualan.receipts.unidentified-assign', $row), [
        'customer_id' => $ctx['customer']->id, 'assigned_date' => now()->toDateString(),
    ])->assertSessionHasNoErrors();

    $row->refresh();
    expect($row->status)->toBe(UnidentifiedReceipt::STATUS_ASSIGNED)
        ->and($row->customer_id)->toBe($ctx['customer']->id)
        ->and(Deposit::availableForCustomer($ctx['customer']->id))->toBe(5000000.0)
        ->and(dbtNet($bank->id))->toBe(5000000.0)          // bank tidak bertambah lagi
        ->and(dbtNet($holding->id))->toBe(0.0)             // penampung kembali nol
        ->and(dbtNet($deposit->id))->toBe(-5000000.0);     // jadi titipan customer

    // Dialihkan dua kali ditolak.
    $this->post(route('penjualan.receipts.unidentified-assign', $row), [
        'customer_id' => $ctx['customer']->id, 'assigned_date' => now()->toDateString(),
    ])->assertSessionHasErrors('customer_id', null, 'dana');
    expect(Deposit::count())->toBe(1);

    // 23 Des 2026: Ekspor Excel ikut tab. Tab "Belum dialihkan" sekarang kosong, tab "Sudah dialihkan" berisi dana ini.
    \Maatwebsite\Excel\Facades\Excel::fake();
    $this->get(route('penjualan.receipts.unidentified', ['status' => 'assigned']))->assertOk()->assertSee('Ekspor Excel');
    $this->get(route('penjualan.receipts.unidentified.excel', ['status' => 'assigned']))->assertOk();
    \Maatwebsite\Excel\Facades\Excel::assertDownloaded('dana-belum-teridentifikasi-'.now()->format('Y-m-d-Hi').'.xlsx',
        fn (\App\Exports\ArrayReportExport $e) => in_array($row->number, array_column($e->array(), 1), true));
    $this->get(route('penjualan.receipts.unidentified.excel', ['status' => 'open']))->assertOk();
    \Maatwebsite\Excel\Facades\Excel::assertDownloaded('dana-belum-teridentifikasi-'.now()->format('Y-m-d-Hi').'.xlsx',
        fn (\App\Exports\ArrayReportExport $e) => ! in_array($row->number, array_column($e->array(), 1), true));
});

it('user tanpa akses terima pembayaran tidak bisa mencatat dana tanpa nama', function () {
    $ctx = stkContext();
    $bank = ChartOfAccount::firstOrCreate(['code' => '1112.01'], ['name' => 'Bank BCA', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]);
    $outsider = \App\Models\User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => []]);
    // Peran yang sudah dikonfigurasi di Peran & Hak Akses tanpa akses Terima Pembayaran.
    $role = Role::firstOrCreate(['name' => 'Staf Lain', 'guard_name' => 'web']);
    $role->givePermissionTo(\Spatie\Permission\Models\Permission::firstOrCreate(['name' => \App\Support\Access::CONFIGURED, 'guard_name' => 'web']));
    $outsider->assignRole($role);

    $this->actingAs($outsider)->post(route('penjualan.receipts.unidentified-store'), [
        'receipt_date' => now()->toDateString(), 'payment_method' => 'Transfer', 'coa_id' => $bank->id, 'amount' => 100000,
    ]);
    expect(UnidentifiedReceipt::count())->toBe(0)->and(JournalEntry::withoutGlobalScopes()->count())->toBe(0);
});
