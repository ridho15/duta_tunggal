<?php

/**
 * Batal titip dana dengan approval (Ko Handy 10 Des 2026): kasir salah pilih Tunai padahal Transfer.
 * Kasir mengajukan, Finance Manager / Owner menyetujui; jurnal dibalik otomatis, saldo titip hilang, data tetap ada.
 */

use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->ctx = stkContext();
    $this->kas = ChartOfAccount::firstOrCreate(['code' => '1110.01'], ['name' => 'Kas Operasional', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]);
    $this->bank = ChartOfAccount::updateOrCreate(['code' => '1112.97'], ['name' => 'Bank BCA Uji', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]);
    $this->depAcc = ChartOfAccount::firstOrCreate(['code' => config('coa.customer_deposit')], ['name' => 'Deposit Pelanggan', 'type' => 'Liability', 'is_active' => true]);
    $make = function (string $role) {
        $u = User::factory()->create(['cabang_id' => $this->ctx['user']->cabang_id, 'manage_type' => ['all']]);
        $u->assignRole(Role::findByName($role));

        return $u;
    };
    $this->kasir = $make('Kasir');
    $this->finance = $make('Finance Manager');
    Access::flush();

    $this->actingAs($this->kasir)->post(route('penjualan.receipts.store'), [
        'customer_id' => $this->ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Cash',
        'coa_id' => $this->kas->id, 'deposit_amount' => 750000,
    ])->assertSessionHasNoErrors();
    $this->deposit = Deposit::where('from_model_type', Customer::class)->sole();
});

$net = fn (int $depositId, int $coaId) => round((float) JournalEntry::where('source_type', Deposit::class)->where('source_id', $depositId)
    ->where('coa_id', $coaId)->get()->sum(fn ($e) => (float) $e->debit - (float) $e->credit), 2);

it('kasir mengajukan, Finance Manager menyetujui: jurnal dibalik, saldo titip nol, catat ulang sebagai Transfer', function () use ($net) {
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-cancel-request', $this->deposit), ['reason' => 'Salah metode, seharusnya Transfer'])
        ->assertSessionHasNoErrors();
    expect($this->deposit->fresh()->cancel_requested_at)->not->toBeNull()
        ->and($this->deposit->fresh()->cancelled_at)->toBeNull()
        ->and(Deposit::availableForCustomer($this->ctx['customer']->id))->toBe(750000.0);

    // Kasir tidak bisa menyetujui sendiri.
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-cancel-approve', $this->deposit))->assertSessionHasErrors('reason');
    expect($this->deposit->fresh()->cancelled_at)->toBeNull();

    $this->actingAs($this->finance)->get(route('penjualan.receipts.index', ['tab' => 'titip']))->assertOk()
        ->assertSee('Diajukan batal')->assertSee('Setujui batal');
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-cancel-approve', $this->deposit))->assertSessionHasNoErrors();

    $dep = $this->deposit->fresh();
    expect($dep->cancelled_at)->not->toBeNull()
        ->and($dep->status)->toBe('closed')
        ->and((int) $dep->cancelled_by)->toBe($this->finance->id)
        ->and(Deposit::availableForCustomer($this->ctx['customer']->id))->toBe(0.0)
        ->and($net($dep->id, $this->kas->id))->toBe(0.0)
        ->and($net($dep->id, $this->depAcc->id))->toBe(0.0)
        ->and(JournalEntry::where('source_type', Deposit::class)->where('source_id', $dep->id)->where('is_reversal', true)->count())->toBe(2);

    $this->actingAs($this->kasir)->post(route('penjualan.receipts.store'), [
        'customer_id' => $this->ctx['customer']->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'Transfer',
        'coa_id' => $this->bank->id, 'deposit_amount' => 750000, 'payment_reference' => 'TRF-DWIKA-01',
    ])->assertSessionHasNoErrors();
    expect(Deposit::availableForCustomer($this->ctx['customer']->id))->toBe(750000.0);

    $this->actingAs($this->kasir)->get(route('penjualan.receipts.index', ['tab' => 'titip']))->assertOk()->assertSee('Dibatalkan');
});

it('Finance Manager membatalkan langsung tanpa pengajuan; penolakan membuat titip dana tetap berlaku', function () {
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-cancel-request', $this->deposit), ['reason' => 'Salah metode, seharusnya Transfer']);
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-cancel-reject', $this->deposit))->assertSessionHasNoErrors();
    expect($this->deposit->fresh()->cancel_requested_at)->toBeNull()->and($this->deposit->fresh()->status)->toBe('active');

    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-cancel-request', $this->deposit), ['reason' => 'Nominal salah ketik oleh kasir'])
        ->assertSessionHasNoErrors();
    expect($this->deposit->fresh()->cancelled_at)->not->toBeNull();
});

it('titip dana yang sudah dipakai tidak bisa dibatalkan', function () {
    $this->deposit->update(['used_amount' => 100000, 'remaining_amount' => 650000]);

    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-cancel-request', $this->deposit), ['reason' => 'Salah metode, seharusnya Transfer'])
        ->assertSessionHasErrors('reason');
    expect($this->deposit->fresh()->cancel_requested_at)->toBeNull();
});

it('penolakan setelah pembatalan disetujui ditolak dan tidak menghapus alasan batal', function () {
    $this->actingAs($this->kasir)->post(route('penjualan.receipts.deposit-cancel-request', $this->deposit), ['reason' => 'Salah metode, seharusnya Transfer']);
    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-cancel-approve', $this->deposit))->assertSessionHasNoErrors();

    $this->actingAs($this->finance)->post(route('penjualan.receipts.deposit-cancel-reject', $this->deposit))
        ->assertSessionHasErrors('reason');
    $dep = $this->deposit->fresh();
    expect($dep->cancelled_at)->not->toBeNull()
        ->and($dep->cancel_reason)->toBe('Salah metode, seharusnya Transfer');
});
