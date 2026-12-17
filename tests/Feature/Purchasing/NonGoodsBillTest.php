<?php
/**
 * Tagihan Non-Barang (Ko Handy 17 Des 2026): pembelian non-barang secara tempo (ATK, servis, renovasi) dan saldo awal
 * hutang non-barang per vendor. Hutang di 2160.02 Hutang Pihak Ke Tiga, dibayar di Pembayaran Hutang.
 */

use App\Models\AccountPayable;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\NonGoodsBill;
use App\Models\Supplier;
use App\Models\VendorPayment;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    $this->ctx = purContext();
    $coa = fn (string $code, string $name, string $type) => ChartOfAccount::firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_active' => true, 'opening_balance' => 0]);
    $this->apNonGoods = $coa('2160.02', 'Hutang Pihak Ke Tiga', 'Liability');
    $this->atk = $coa('6110.01', 'Beban ATK', 'Expense');
    $this->servis = $coa('6120.05', 'Beban Servis Kendaraan', 'Expense');
    $this->ppnIn = ChartOfAccount::firstOrCreate(['code' => config('coa.ppn_masukan')], ['name' => 'PPN Masukan', 'type' => 'Asset', 'is_active' => true, 'opening_balance' => 0]);
    $this->apTrade = ChartOfAccount::where('code', config('coa.accounts_payable'))->firstOrFail();
    $this->vendor = Supplier::factory()->create(['code' => 'SUP-NGB-01', 'perusahaan' => 'CV Bengkel Jaya', 'cabang_id' => $this->ctx['cabang']->id]);
    $this->actingAs($this->ctx['user']);
});

function ngbGl(ChartOfAccount $coa, ?string $sourceType = null): float
{
    return round((float) JournalEntry::withoutGlobalScopes()->where('coa_id', $coa->id)->when($sourceType, fn ($q) => $q->where('source_type', $sourceType))
        ->selectRaw('COALESCE(SUM(credit) - SUM(debit), 0) n')->value('n'), 2);
}

it('tagihan baru: jurnal Dr biaya + PPN, Cr 2160.02; dibayar di Pembayaran Hutang mendebit 2160.02', function () {
    $this->post(route('pembelian.non-goods-bills.store'), [
        'kind' => 'bill', 'supplier_id' => $this->vendor->id, 'supplier_ref' => 'INV-BJ-77',
        'bill_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'ppn_amount' => 110000,
        'lines' => [
            ['coa_id' => $this->atk->id, 'description' => 'Kertas & tinta', 'amount' => 400000],
            ['coa_id' => $this->servis->id, 'description' => 'Servis truk', 'amount' => 600000],
        ],
    ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');

    $bill = NonGoodsBill::sole();
    expect($bill->total)->toBe(1110000.0)->and($bill->number)->toStartWith('TNB-')
        ->and((float) AccountPayable::where('invoice_id', $bill->invoice_id)->value('remaining'))->toBe(1110000.0)
        ->and(-ngbGl($this->atk, NonGoodsBill::class))->toBe(400000.0)
        ->and(-ngbGl($this->servis, NonGoodsBill::class))->toBe(600000.0)
        ->and(-ngbGl($this->ppnIn, NonGoodsBill::class))->toBe(110000.0)
        ->and(ngbGl($this->apNonGoods, NonGoodsBill::class))->toBe(1110000.0)
        ->and(ngbGl($this->apTrade, NonGoodsBill::class))->toBe(0.0);

    $this->get(route('pembelian.non-goods-bills.show', $bill))->assertOk()->assertSee('Kertas &amp; tinta', false)->assertSee('Bayar hutang');
    $this->get(route('pembelian.non-goods-bills.index'))->assertOk()->assertSee($bill->number)->assertSee('CV Bengkel Jaya');

    // Muncul di Pembayaran Hutang dan pembayarannya mengurangi 2160.02, bukan Hutang Dagang
    $this->get(route('pembelian.payments.supplier-invoices', $this->vendor))->assertOk()->assertJsonPath('invoices.0.id', $bill->invoice_id);
    $this->post(route('pembelian.payments.store'), [
        'action' => 'save_and_post', 'supplier_id' => $this->vendor->id, 'cabang_id' => $this->ctx['cabang']->id, 'payment_date' => now()->toDateString(),
        'payment_method' => 'Bank Transfer', 'coa_id' => $this->ctx['bank']->id, 'selected_invoices' => [$bill->invoice_id],
        'allocations' => [$bill->invoice_id => 1110000],
    ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');
    $pay = VendorPayment::sole();
    expect((float) AccountPayable::where('invoice_id', $bill->invoice_id)->value('remaining'))->toBe(0.0)
        ->and((float) $pay->journalEntries()->withoutGlobalScopes()->where('coa_id', $this->apNonGoods->id)->sum('debit'))->toBe(1110000.0)
        ->and((float) $pay->journalEntries()->withoutGlobalScopes()->where('coa_id', $this->apTrade->id)->sum('debit'))->toBe(0.0)
        ->and((float) $pay->journalEntries()->withoutGlobalScopes()->where('coa_id', $this->ctx['bank']->id)->sum('credit'))->toBe(1110000.0)
        ->and(ngbGl($this->apNonGoods))->toBe(0.0);

    // Sudah dibayar: tidak bisa dibatalkan
    $this->post(route('pembelian.non-goods-bills.cancel', $bill), ['cancel_reason' => 'salah'])->assertSessionHas('error', fn ($m) => str_contains($m, 'Pembayaran Hutang'));
    expect($bill->fresh()->status)->toBe('posted');
});

it('saldo awal: hutang per vendor tanpa jurnal, bisa dibayar dan mengurangi 2160.02', function () {
    $this->post(route('pembelian.non-goods-bills.store'), [
        'kind' => 'opening', 'supplier_id' => $this->vendor->id, 'bill_date' => '2026-11-20', 'due_date' => '2026-12-20', 'amount' => 2750000,
    ])->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');

    $bill = NonGoodsBill::sole();
    expect($bill->isOpening())->toBeTrue()->and($bill->number)->toStartWith('SAH-')
        ->and($bill->journalEntries()->withoutGlobalScopes()->count())->toBe(0)
        ->and((float) AccountPayable::where('invoice_id', $bill->invoice_id)->value('remaining'))->toBe(2750000.0);
    $this->get(route('pembelian.non-goods-bills.show', $bill))->assertOk()->assertSee('Saldo awal tidak dijurnal');

    $this->post(route('pembelian.payments.store'), [
        'action' => 'save_and_post', 'supplier_id' => $this->vendor->id, 'cabang_id' => $this->ctx['cabang']->id, 'payment_date' => now()->toDateString(),
        'payment_method' => 'Bank Transfer', 'coa_id' => $this->ctx['bank']->id, 'selected_invoices' => [$bill->invoice_id],
        'allocations' => [$bill->invoice_id => 1000000],
    ])->assertRedirect()->assertSessionMissing('error');
    expect((float) AccountPayable::where('invoice_id', $bill->invoice_id)->value('remaining'))->toBe(1750000.0)
        ->and(ngbGl($this->apNonGoods))->toBe(-1000000.0);   // saldo awal 2.750.000 ada di Bagan Akun; jurnal bayar mengurangi 1.000.000
});

it('batal tagihan yang belum dibayar membalik jurnal dan menutup hutang; tolak akun kas & nomor dobel', function () {
    $payload = [
        'kind' => 'bill', 'supplier_id' => $this->vendor->id, 'supplier_ref' => 'NOTA-1',
        'bill_date' => now()->toDateString(), 'due_date' => now()->addDays(14)->toDateString(),
        'lines' => [['coa_id' => $this->atk->id, 'amount' => 250000]],
    ];
    $this->post(route('pembelian.non-goods-bills.store'), $payload)->assertRedirect()->assertSessionMissing('error');
    $this->post(route('pembelian.non-goods-bills.store'), $payload)->assertSessionHasErrors('supplier_ref');
    $this->post(route('pembelian.non-goods-bills.store'), ['lines' => [['coa_id' => $this->ctx['bank']->id, 'amount' => 1000]], 'supplier_ref' => 'NOTA-2'] + $payload)
        ->assertSessionHasErrors('lines');

    $bill = NonGoodsBill::sole();
    $this->post(route('pembelian.non-goods-bills.cancel', $bill), ['cancel_reason' => 'Nota salah vendor'])->assertRedirect()->assertSessionMissing('error');
    expect($bill->fresh()->status)->toBe('cancelled')
        ->and(ngbGl($this->apNonGoods))->toBe(0.0)
        ->and(ngbGl($this->atk))->toBe(0.0)
        ->and((float) AccountPayable::where('invoice_id', $bill->invoice_id)->value('remaining'))->toBe(0.0);
});

it('import Excel: tagihan & saldo awal sekaligus; satu baris salah membatalkan semua', function () {
    $write = function (array $rows): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'ngb') . '.xlsx';
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $book->getActiveSheet()->fromArray(array_merge([\App\Services\NonGoodsBillService::IMPORT_COLUMNS], $rows));
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);

        return new UploadedFile($path, 'tagihan.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    };

    // Import butuh centang Export / Import > Import (Owner selalu boleh); user tanpa peran ditolak.
    $this->post(route('pembelian.non-goods-bills.import-store'), ['file' => $write([])])->assertForbidden();
    \Spatie\Permission\Models\Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);
    $this->ctx['user']->assignRole('Owner');
    \App\Support\Access::flush();

    $r = $this->post(route('pembelian.non-goods-bills.import-store'), ['file' => $write([
        ['Tagihan', 'SUP-NGB-01', 'ATK-01', '2026-12-17', '2027-01-16', '6110.01', 'ATK Desember', 1500000, 0],
        ['Saldo Awal', 'SUP-NGB-01', '', '2026-11-30', '2026-12-31', '', 'Sisa hutang lama', 900000, 0],
        ['Tagihan', 'SUP-TIDAK-ADA', 'X-1', '2026-12-17', '2027-01-16', '6110.01', '', 100, 0],
    ])]);
    $r->assertSessionHas('import_errors', fn ($e) => str_contains(implode(' ', $e), 'SUP-TIDAK-ADA'));
    expect(NonGoodsBill::count())->toBe(0);

    $this->post(route('pembelian.non-goods-bills.import-store'), ['file' => $write([
        ['Tagihan', 'SUP-NGB-01', 'ATK-01', '2026-12-17', '2027-01-16', '6110.01', 'ATK Desember', 1500000, 0],
        ['Saldo Awal', 'SUP-NGB-01', '', '2026-11-30', '2026-12-31', '', 'Sisa hutang lama', 900000, 0],
    ])])->assertRedirect(route('pembelian.non-goods-bills.index'))->assertSessionHas('success');
    expect(NonGoodsBill::count())->toBe(2)
        ->and(NonGoodsBill::where('kind', 'opening')->sole()->total)->toBe(900000.0)
        ->and(-ngbGl($this->atk))->toBe(1500000.0)
        ->and(ngbGl($this->apNonGoods))->toBe(1500000.0);

    $this->get(route('pembelian.non-goods-bills.import-template'))->assertOk();
});

