<?php

/**
 * Dashboard Owner (permintaan Ko Handy 29 Nov 2026): ringkas untuk pemilik usaha, termasuk semua persetujuan yang menunggu.
 * Hanya data nyata: tanpa data tampil keterangan kosong, bukan angka contoh (mockup lama: Rp 186.400.000, SO-00009, dst).
 */

use App\Models\Cabang;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\ExpenseRequest;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\SaleOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Dashboard\ExecutiveDashboardService;
use App\Support\Access;
use App\Support\MenuAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function dashUser(string $role, ?int $cabangId = null): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    $u = User::factory()->create(['cabang_id' => $cabangId, 'manage_type' => ['all']]);
    $u->assignRole($role);
    Access::flush();
    MenuAccess::flush();

    return $u;
}

/** SO, PO dan Permintaan Bayar yang menunggu persetujuan, dibuat oleh staf lain (bukan penyetuju). */
function dashPendingDocuments(): array
{
    $cabang = Cabang::factory()->create();
    $staff = dashUser('Sales', $cabang->id);
    $customer = Customer::factory()->create(['cabang_id' => $cabang->id, 'name' => 'PT Pelanggan Dashboard', 'tipe_pembayaran' => 'Bebas']);
    $so = SaleOrder::factory()->create([
        'customer_id' => $customer->id, 'cabang_id' => $cabang->id, 'so_number' => 'SO-DASH-0001', 'status' => 'request_approve',
        'total_amount' => 2500000, 'created_by' => $staff->id,
    ]);
    $supplier = Supplier::factory()->create();
    $po = PurchaseOrder::factory()->create([
        'supplier_id' => $supplier->id, 'cabang_id' => $cabang->id, 'po_number' => 'PO-DASH-0001', 'status' => 'request_approve',
        'total_amount' => 4000000, 'created_by' => $staff->id,
    ]);
    // Observer PO menghitung ulang total dari item (belum ada item): set nominal langsung, tanpa event.
    PurchaseOrder::whereKey($po->id)->update(['total_amount' => 4000000]);
    $er = ExpenseRequest::create([
        'number' => 'PB-DASH-0001', 'request_date' => now()->toDateString(), 'cabang_id' => $cabang->id, 'requested_by' => $staff->id,
        'payee' => 'Bengkel Maju', 'description' => 'Servis truk', 'amount' => 750000, 'status' => ExpenseRequest::STATUS_SUBMITTED,
    ]);

    return compact('cabang', 'so', 'po', 'er');
}

it('DB kosong: owner melihat keterangan kosong, tidak ada angka atau dokumen karangan', function () {
    // SO lain status draft: dulu memicu "growth 12%" + jumlah semua SO sebagai penjualan
    SaleOrder::factory()->create(['so_number' => 'SO-DRAFT-1', 'status' => 'draft', 'total_amount' => 7777777]);

    $this->actingAs(dashUser('Owner'))->get(route('dashboard', ['refresh' => 1]))
        ->assertOk()
        ->assertSee('Perlu Anda kerjakan')
        ->assertSee('Tidak ada yang menunggu Anda.')
        ->assertSee('Belum ada jurnal penjualan, HPP, atau biaya')
        ->assertDontSee('186.400.000')->assertDontSee('186,4 jt')
        ->assertDontSee('31.200.000')->assertDontSee('12.800.000')
        ->assertDontSee('SO-00009')->assertDontSee('SO-00011')->assertDontSee('DAYA TEKNIK MEDIKA')
        ->assertDontSee('COPPER ELBO')->assertDontSee('FITTING TEE')->assertDontSee('PO-2026-0041')
        ->assertDontSee('1,24 M')->assertDontSee('12%')->assertDontSee('7.777.777');
});

it('saldo kas & bank sama dengan buku besar akun kas/bank (saldo awal + debit - kredit)', function () {
    $cabang = Cabang::factory()->create();
    $kas = ChartOfAccount::create(['code' => '1111.01', 'name' => 'Kas Besar', 'type' => 'Asset', 'is_active' => true, 'opening_balance' => 1000000]);
    $bank = ChartOfAccount::create(['code' => '1112.01', 'name' => 'Bank BCA', 'type' => 'Asset', 'is_active' => true, 'opening_balance' => 0]);
    $sales = ChartOfAccount::create(['code' => '4000', 'name' => 'Penjualan', 'type' => 'Revenue', 'is_active' => true, 'opening_balance' => 0]);
    $je = fn ($coa, $d, $c, $date = null) => JournalEntry::create([
        'coa_id' => $coa->id, 'date' => $date ?? now()->toDateString(), 'reference' => 'T-DASH', 'description' => 'uji dashboard',
        'debit' => $d, 'credit' => $c, 'journal_type' => 'manual', 'cabang_id' => $cabang->id,
    ]);
    $je($kas, 5000000, 0);
    $je($kas, 0, 1250000);
    $je($bank, 3000000, 0);
    $je($sales, 0, 8000000);                                    // bukan akun kas: tidak ikut
    $je($bank, 999000, 0, now()->addDays(3)->toDateString());   // jurnal masa depan: tidak ikut saldo hari ini

    $owner = dashUser('Owner');
    $cash = app(ExecutiveDashboardService::class)->cashBank(null, Carbon::today());

    $ledger = 1000000 + (float) JournalEntry::whereIn('coa_id', [$kas->id, $bank->id])->whereDate('date', '<=', today())->sum(\DB::raw('debit - credit'));
    expect($cash['balance'])->toBe(7750000.0)->and($cash['balance'])->toBe($ledger);

    $this->actingAs($owner)->get(route('dashboard', ['refresh' => 1]))
        ->assertOk()
        ->assertSee('Rp 7.750.000')
        ->assertSee('Kas Besar')->assertSee('Bank BCA');
});

it('owner melihat SO, PO dan Permintaan Bayar yang menunggu, dengan Setujui dan Tolak langsung di tiap baris', function () {
    $docs = dashPendingDocuments();

    $res = $this->actingAs(dashUser('Owner'))->get(route('dashboard', ['refresh' => 1]))->assertOk();

    $res->assertSee('Pesanan penjualan (SO)')->assertSee('SO-DASH-0001')->assertSee('PT Pelanggan Dashboard')->assertSee('Rp 2.500.000')
        ->assertSee('Pesanan pembelian (PO)')->assertSee('PO-DASH-0001')->assertSee('Rp 4.000.000')
        ->assertSee('Permintaan bayar')->assertSee('PB-DASH-0001')->assertSee('Bengkel Maju')
        ->assertSee(route('penjualan.so.show', $docs['so']), false)
        ->assertSee(route('pembelian.po.approve', $docs['po']), false)
        ->assertSee(route('keuangan.payment-requests.approve', $docs['er']), false)
        ->assertSee(route('penjualan.so.approve', $docs['so']), false)
        ->assertSee(route('penjualan.so.reject', $docs['so']), false)
        ->assertSee(route('pembelian.po.cancel', $docs['po']), false)
        ->assertSee(route('keuangan.payment-requests.reject', $docs['er']), false)
        ->assertSee('Tolak SO-DASH-0001?')->assertSee('Alasan penolakan')
        ->assertDontSee('Tidak ada yang menunggu Anda.');
});

it('tolak dari dashboard: alasan wajib, dokumen ditolak, kembali ke dashboard (termasuk controller yang biasanya ke halaman dokumen)', function () {
    $docs = dashPendingDocuments();
    $owner = dashUser('Owner');
    $back = ['return_to' => 'dashboard', 'return_cabang_id' => (string) $docs['cabang']->id];

    // Tanpa alasan: ditolak validasi, SO tetap menunggu, tetap di dashboard
    $this->actingAs($owner)->from(route('dashboard'))->post(route('penjualan.so.reject', $docs['so']), $back)
        ->assertRedirect(route('dashboard', ['cabang_id' => $docs['cabang']->id]))->assertSessionHasErrors('reason');
    expect($docs['so']->fresh()->status)->toBe('request_approve');

    $this->post(route('penjualan.so.reject', $docs['so']), $back + ['reason' => 'Harga belum disepakati'])
        ->assertRedirect(route('dashboard', ['cabang_id' => $docs['cabang']->id]));
    expect($docs['so']->fresh()->status)->toBe('reject');

    // PO: tolak = batalkan PO
    $this->post(route('pembelian.po.cancel', $docs['po']), $back + ['reason' => 'Supplier lain lebih murah'])
        ->assertRedirect(route('dashboard', ['cabang_id' => $docs['cabang']->id]));
    expect($docs['po']->fresh()->status)->toBe('cancelled');

    // OR approve biasanya mengarah ke halaman OR; dari dashboard kembali ke dashboard
    $or = \App\Models\OrderRequest::factory()->create(['status' => 'request_approve']);
    $this->from(route('dashboard'))->post(route('pembelian.or.approve', $or), ['return_to' => 'dashboard'])
        ->assertRedirect(route('dashboard'));
    expect($or->fresh()->status)->toBe('approved');

    // Nilai return_to selain "dashboard" diabaikan (tidak bisa dipakai untuk open redirect)
    $or2 = \App\Models\OrderRequest::factory()->create(['status' => 'request_approve']);
    $this->post(route('pembelian.or.approve', $or2), ['return_to' => 'https://contoh.invalid'])
        ->assertRedirect(route('pembelian.or.show', $or2));
});

it('peran yang tidak berwenang tidak melihat jenis persetujuan itu (Accounting: bukan penyetuju SO/PO/Permintaan Bayar)', function () {
    dashPendingDocuments();

    $res = $this->actingAs(dashUser('Accounting'))->get(route('dashboard', ['refresh' => 1]))->assertOk();

    $res->assertSee('Perlu Anda kerjakan')
        ->assertDontSee('SO-DASH-0001')->assertDontSee('PO-DASH-0001')->assertDontSee('PB-DASH-0001')
        ->assertDontSee('menunggu persetujuan Anda');
});

it('Finance Manager melihat Permintaan Bayar dan PO, tetapi persetujuan tidak dibagi lewat cache antar user', function () {
    dashPendingDocuments();

    // Accounting membuka lebih dulu (cache angka bisnis terisi), lalu Finance Manager: daftar persetujuan tetap miliknya sendiri.
    $this->actingAs(dashUser('Accounting'))->get(route('dashboard'))->assertOk()->assertDontSee('PB-DASH-0001');

    $this->actingAs(dashUser('Finance Manager'))->get(route('dashboard'))->assertOk()
        ->assertSee('menunggu persetujuan Anda')
        ->assertSee('PB-DASH-0001')->assertSee('PO-DASH-0001');
});

it('menyetujui PO dari dashboard memakai route approve yang sudah ada', function () {
    $docs = dashPendingDocuments();
    \App\Models\PurchaseOrderItem::factory()->create(['purchase_order_id' => $docs['po']->id]);

    $this->actingAs(dashUser('Owner'))->from(route('dashboard'))
        ->post(route('pembelian.po.approve', $docs['po']))
        ->assertRedirect(route('dashboard'));

    expect($docs['po']->fresh()->status)->toBe('approved');
    $this->get(route('dashboard'))->assertOk()->assertSee('berhasil disetujui');   // pesan sukses (flash) tampil sekali
    $this->get(route('dashboard'))->assertOk()->assertDontSee('PO-DASH-0001');
});

it('staf (Sales) memakai beranda yang sama: daftar kerja sesuai hak akses, tanpa angka uang dan laba', function () {
    $this->actingAs(dashUser('Sales'))->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Halo,')
        ->assertSee('Perlu Anda kerjakan')
        ->assertDontSee('Uang &amp; laba', false)
        ->assertDontSee('Kas &amp; bank', false);
});

it('tugas antrean muncul sesuai hak akses: piutang lewat tempo hanya untuk yang boleh menerima pembayaran', function () {
    $cabang = Cabang::factory()->create();
    $customer = Customer::factory()->create(['cabang_id' => $cabang->id]);
    $invoice = \App\Models\Invoice::factory()->create([
        'cabang_id' => $cabang->id, 'due_date' => today()->subDays(10)->toDateString(), 'total' => 1250000,
        'from_model_type' => SaleOrder::class, 'from_model_id' => SaleOrder::factory()->create(['customer_id' => $customer->id, 'cabang_id' => $cabang->id])->id,
    ]);
    \App\Models\AccountReceivable::create([
        'invoice_id' => $invoice->id, 'customer_id' => $customer->id, 'cabang_id' => $cabang->id,
        'total' => 1250000, 'paid' => 0, 'remaining' => 1250000, 'status' => 'Belum Lunas',
    ]);

    $this->actingAs(dashUser('Owner'))->get(route('dashboard', ['refresh' => 1]))->assertOk()
        ->assertSee('>Telat</span>', false)
        ->assertSee('1 invoice penjualan lewat jatuh tempo')
        ->assertSee(route('penjualan.invoices.index', ['tab' => 'overdue']), false);

    // Peran gudang dengan checklist hanya modul gudang: tidak melihat tugas menagih piutang.
    $role = Role::firstOrCreate(['name' => 'Gudang Uji Beranda', 'guard_name' => 'web']);
    \App\Support\AccessManager::saveRoleKeys($role, ['gudang.kiriman.view', 'gudang.stok.view']);
    $this->actingAs(dashUser('Gudang Uji Beranda'))->get(route('dashboard', ['refresh' => 1]))->assertOk()
        ->assertSee('Perlu Anda kerjakan')
        ->assertDontSee('invoice penjualan lewat jatuh tempo');
});

it('sidebar: grup menu bisa dilipat dengan tombol yang terbaca pembaca layar', function () {
    $this->actingAs(dashUser('Owner'))->get(route('dashboard'))->assertOk()
        ->assertSee('data-nav-group="penjualan"', false)
        ->assertSee('aria-controls="nav-group-penjualan"', false)
        ->assertSee('id="nav-group-penjualan"', false);
});

it('laba bulan ini dari buku besar dibanding tanggal yang sama bulan lalu', function () {
    $cabang = Cabang::factory()->create();
    $sales = ChartOfAccount::create(['code' => '4000', 'name' => 'Penjualan', 'type' => 'Revenue', 'is_active' => true, 'opening_balance' => 0]);
    $hpp = ChartOfAccount::create(['code' => '5100.10', 'name' => 'HPP', 'type' => 'Expense', 'is_active' => true, 'opening_balance' => 0]);
    $je = fn ($coa, $d, $c, $date) => JournalEntry::create([
        'coa_id' => $coa->id, 'date' => $date, 'reference' => 'T-LR', 'description' => 'uji laba',
        'debit' => $d, 'credit' => $c, 'journal_type' => 'manual', 'cabang_id' => $cabang->id,
    ]);
    $first = today()->startOfMonth()->toDateString();
    $prevFirst = today()->startOfMonth()->subMonthNoOverflow()->toDateString();
    $je($sales, 0, 10000000, $first);
    $je($hpp, 6000000, 0, $first);
    $je($sales, 0, 8000000, $prevFirst);
    $je($hpp, 5000000, 0, $prevFirst);

    $this->actingAs(dashUser('Owner'))->get(route('dashboard', ['refresh' => 1]))
        ->assertOk()
        ->assertSee('Rp 10.000.000')->assertSee('Rp 4.000.000')      // penjualan & laba kotor bulan ini
        ->assertSee('40,0%')                                        // margin kotor
        ->assertSee('Rp 8.000.000')->assertSee('Rp 3.000.000')       // bulan lalu, tanggal yang sama
        ->assertSee('naik')->assertSee('25,0%');
});

it('peran salinan Admin tanpa akses Keuangan mendapat beranda tugas, bukan angka kas/laba', function () {
    $role = Role::firstOrCreate(['name' => 'Operasional Umum', 'guard_name' => 'web']);
    \Illuminate\Support\Facades\DB::table('roles')->where('id', $role->id)->update(['base_role' => 'Admin']);
    \App\Support\AccessManager::saveRoleKeys($role->fresh(), ['penjualan.so.view', 'penjualan.so.create', 'keuangan.payment-request.view']);
    $user = dashUser('Operasional Umum');

    $this->actingAs($user)->get(route('dashboard'))->assertOk()
        ->assertSee('Halo, ' . $user->name)
        ->assertDontSee('Uang &amp; laba', false)->assertDontSee('Kas &amp; bank', false)->assertDontSee('Saldo Rekening')->assertDontSee('Laba Rugi');

    \App\Support\AccessManager::saveRoleKeys($role->fresh(), ['penjualan.so.view', 'keuangan.cashbank.view']);
    Access::flush();
    MenuAccess::flush();
    $this->actingAs($user->fresh())->get(route('dashboard'))->assertOk()->assertSee('Uang &amp; laba', false)->assertSee('Kas &amp; bank', false);
});
