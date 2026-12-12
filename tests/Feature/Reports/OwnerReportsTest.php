<?php

/**
 * Laporan Gambaran Usaha untuk owner (29 Nov 2026): Ringkasan Bisnis (buku besar), Laba per Produk & Customer,
 * Modal Tertahan di Stok. Semua angka dari data nyata; kosong = pesan sebab + langkah.
 */

use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function orUser(array $ctx, string $role): User
{
    $u = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => ['all']]);
    $u->assignRole(Role::findByName($role));
    Access::flush();

    return $u;
}

function orJournal(string $code, float $debit, float $credit, string $date, int $cabangId): void
{
    JournalEntry::withoutGlobalScopes()->create([
        'coa_id' => ChartOfAccount::where('code', $code)->value('id'), 'date' => $date, 'reference' => 'UJI-OR',
        'description' => 'uji laporan owner', 'debit' => $debit, 'credit' => $credit, 'journal_type' => 'manual', 'cabang_id' => $cabangId,
    ]);
}

beforeEach(function () {
    Cache::flush();
    $this->ctx = stkContext();
    $this->owner = orUser($this->ctx, 'Owner');
    ChartOfAccount::firstOrCreate(['code' => '6100.05'], ['name' => 'Beban Listrik', 'type' => 'Expense', 'is_active' => true]);
});

it('Ringkasan Bisnis: laba rugi dari buku besar, dibanding bulan lalu, posisi kas; bulan tanpa jurnal = pesan jujur', function () {
    $c = $this->ctx['cabang']->id;
    $thisMonth = now()->startOfMonth()->toDateString();
    $lastMonth = now()->subMonthNoOverflow()->startOfMonth()->toDateString();
    // Bulan ini: jual 1.000.000, HPP 600.000, beban 100.000
    orJournal('1112.01', 1000000, 0, $thisMonth, $c); orJournal('4000', 0, 1000000, $thisMonth, $c);
    orJournal('5100.10', 600000, 0, $thisMonth, $c); orJournal('1140.10', 0, 600000, $thisMonth, $c);
    orJournal('6100.05', 100000, 0, $thisMonth, $c); orJournal('1112.01', 0, 100000, $thisMonth, $c);
    // Bulan lalu (tanggal 1, masuk periode pembanding yang sama panjang): jual 800.000
    orJournal('1112.01', 800000, 0, $lastMonth, $c); orJournal('4000', 0, 800000, $lastMonth, $c);

    $this->actingAs($this->owner)->get(route('laporan.pusat.index'))->assertOk()
        ->assertSee('Gambaran Usaha')->assertSee('Ringkasan Bisnis')->assertSee('Modal Tertahan di Stok');

    $res = $this->get(route('laporan.ringkasan-bisnis.index'))->assertOk();
    $res->assertSee('Rp 1.000.000')->assertSee('Rp 400.000')->assertSee('40,0%')->assertSee('Rp 300.000')
        ->assertSee('naik')->assertSee('25,0%')            // 1.000.000 vs 800.000
        ->assertSee('Rp 1.700.000');                      // kas: 1.000.000 - 100.000 + 800.000

    $this->get(route('laporan.ringkasan-bisnis.index', ['bulan' => '2025-01']))->assertOk()
        ->assertSee('Belum ada jurnal penjualan atau beban')
        ->assertSee('hanya tersedia untuk bulan berjalan');
    $this->get(route('laporan.ringkasan-bisnis.index', ['bulan' => 'salah']))->assertSessionHasErrors('bulan');

    // Peran tanpa Laporan Keuangan tidak bisa membuka
    $this->actingAs(orUser($this->ctx, 'Sales'))->get(route('laporan.ringkasan-bisnis.index'))->assertForbidden();
});

it('Laba per Produk & Customer: faktur dari Surat Jalan ikut, HPP snapshot / perkiraan, produk rugi terlihat', function () {
    [$so] = stkSaleOrder($this->ctx, 10);
    $b = stkProduct($this->ctx, ['name' => 'Barang Rugi', 'cost_price' => 12000]);
    $inv = Invoice::withoutEvents(fn () => Invoice::create([
        'invoice_number' => 'INV-OR-1', 'from_model_type' => \App\Models\SuratJalan::class, 'from_model_id' => 999,
        'sale_order_id' => $so->id, 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
        'status' => 'sent', 'cabang_id' => $this->ctx['cabang']->id, 'subtotal' => 150000, 'total' => 150000, 'tipe_pajak' => 'None',
    ]));
    DB::table('invoice_items')->insert([
        ['invoice_id' => $inv->id, 'product_id' => $this->ctx['product']->id, 'quantity' => 10, 'price' => 10000, 'discount' => 0, 'subtotal' => 100000,
            'total' => 100000, 'tax_rate' => 0, 'tax_amount' => 0, 'cogs_amount' => 60000, 'created_at' => now(), 'updated_at' => now()],
        ['invoice_id' => $inv->id, 'product_id' => $b->id, 'quantity' => 5, 'price' => 10000, 'discount' => 0, 'subtotal' => 50000,
            'total' => 50000, 'tax_rate' => 0, 'tax_amount' => 0, 'cogs_amount' => null, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $res = $this->actingAs($this->owner)->get(route('laporan.laba-produk-customer.index'))->assertOk();
    // laba = (100.000 - 60.000) + (50.000 - 5 × 12.000) = 40.000 - 10.000 = 30.000
    $res->assertSee('Rp 30.000')->assertSee('Rp 150.000')->assertSee('1 produk rugi')->assertSee('Barang Rugi')
        ->assertSee('-Rp 10.000')->assertSee('diperkirakan');
    $this->get(route('laporan.laba-produk-customer.index', ['by' => 'customer']))->assertOk()
        ->assertSee($this->ctx['customer']->name)->assertSee('Rp 30.000');
    $this->get(route('laporan.laba-produk-customer.index', ['date_from' => '2020-01-01', 'date_to' => '2020-01-31']))->assertOk()
        ->assertSee('Tidak ada faktur penjualan');
});

it('Modal Tertahan di Stok: nilai stok menurut kapan terakhir terjual, barang tidak laku di atas', function () {
    $slow = stkProduct($this->ctx, ['name' => 'Barang Tidak Laku', 'cost_price' => 2000]);
    stkSetStock($this->ctx['product'], $this->ctx['warehouse'], 10);   // 10 × 5.000, terjual kemarin
    stkSetStock($slow, $this->ctx['warehouse'], 4);                     // 4 × 2.000, belum pernah terjual
    $inv = Invoice::withoutEvents(fn () => Invoice::create([
        'invoice_number' => 'INV-OR-2', 'from_model_type' => \App\Models\SaleOrder::class, 'from_model_id' => 1,
        'invoice_date' => now()->subDay()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'sent',
        'cabang_id' => $this->ctx['cabang']->id, 'subtotal' => 10000, 'total' => 10000, 'tipe_pajak' => 'None',
    ]));
    DB::table('invoice_items')->insert(['invoice_id' => $inv->id, 'product_id' => $this->ctx['product']->id, 'quantity' => 1, 'price' => 10000,
        'discount' => 0, 'subtotal' => 10000, 'total' => 10000, 'tax_rate' => 0, 'tax_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);

    $res = $this->actingAs($this->owner)->get(route('laporan.stok-lambat.index'))->assertOk();
    $res->assertSee('Rp 58.000')->assertSee('Rp 8.000')->assertSee('Barang Tidak Laku')->assertSee('Belum pernah')
        ->assertDontSee('Alat Uji Stok</span>', false);
    $this->get(route('laporan.stok-lambat.index', ['kelompok' => 'le30']))->assertOk()->assertSee('Alat Uji Stok')->assertDontSee('Barang Tidak Laku');
});

it('Modal Tertahan di Stok: filter kelompok & penjualan terbesar per periode', function () {
    $other = stkProduct($this->ctx, ['name' => 'Barang Laku Kecil', 'cost_price' => 1000]);
    stkSetStock($this->ctx['product'], $this->ctx['warehouse'], 10);
    $inv = Invoice::withoutEvents(fn () => Invoice::create([
        'invoice_number' => 'INV-OR-TOP', 'from_model_type' => \App\Models\SaleOrder::class, 'from_model_id' => 1,
        'invoice_date' => now()->subDays(10)->toDateString(), 'due_date' => now()->addDays(30)->toDateString(), 'status' => 'sent',
        'cabang_id' => $this->ctx['cabang']->id, 'subtotal' => 100000, 'total' => 100000, 'tipe_pajak' => 'None',
    ]));
    foreach ([[$this->ctx['product']->id, 3, 75000], [$other->id, 5, 25000]] as [$pid, $qty, $total]) {
        DB::table('invoice_items')->insert(['invoice_id' => $inv->id, 'product_id' => $pid, 'quantity' => $qty, 'price' => $total / $qty,
            'discount' => 0, 'subtotal' => $total, 'total' => $total, 'tax_rate' => 0, 'tax_amount' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    $html = $this->actingAs($this->owner)->get(route('laporan.stok-lambat.index', ['kelompok' => 'top', 'periode' => 30]))->assertOk()
        ->assertSee('Kelompok produk')->assertSee('Penjualan terbesar, 30 hari terakhir')->assertSee('Rp 100.000')
        ->assertSee('Rp 75.000')->assertSee('75,0%')->assertSee('25,0%')->getContent();
    expect(strpos($html, 'Alat Uji Stok'))->toBeLessThan(strpos($html, 'Barang Laku Kecil'));

    $this->get(route('laporan.stok-lambat.index', ['kelompok' => 'never']))->assertOk()->assertSee('Belum pernah terjual, nilai terbesar dulu');
    $this->get(route('laporan.stok-lambat.index', ['kelompok' => 'top', 'periode' => 7]))->assertSessionHasErrors('periode');
});

