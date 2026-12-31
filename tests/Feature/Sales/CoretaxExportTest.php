<?php

/**
 * Ekspor Faktur Pajak (Coretax), Des 2026: file impor format template GABUNGAN (sheet Faktur + DetailFaktur),
 * Single (1 file per faktur, >1 = zip) / Multi (gabungan). Nilai = nilai invoice; data kurang = faktur diblokir dengan alasan.
 */

use App\Models\AppSetting;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\ProductCategory;
use App\Models\SuratJalan;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\Coretax\CoretaxFakturExport;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function ctaxUser(array $ctx, string $role): User
{
    $u = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => ['all']]);
    $u->assignRole(Role::findByName($role));
    Access::flush();

    return $u;
}

/** Invoice penjualan (sumber Surat Jalan, terhubung SO) dengan baris bernilai pasti. */
function ctaxInvoice(array $ctx, string $number, $so, string $tipe, array $lines, array $extra = []): Invoice
{
    $dpp = array_sum(array_column($lines, 'subtotal'));
    $tax = array_sum(array_column($lines, 'tax_amount')) + ($extra['shipping_tax'] ?? 0);
    $inv = Invoice::withoutEvents(fn () => Invoice::create(array_merge([
        'invoice_number' => $number, 'from_model_type' => SuratJalan::class, 'from_model_id' => 999, 'sale_order_id' => $so->id,
        'invoice_date' => '2026-11-30', 'due_date' => '2026-12-30', 'status' => 'sent', 'cabang_id' => $ctx['cabang']->id,
        'currency_id' => $ctx['idr']->id, 'subtotal' => $dpp, 'dpp' => $dpp + ($extra['shipping_dpp'] ?? 0), 'tax' => $tax,
        'total' => $dpp + ($extra['shipping_dpp'] ?? 0) + $tax, 'tipe_pajak' => $tipe, 'ppn_rate' => 12,
    ], $extra)));
    foreach ($lines as $l) {
        DB::table('invoice_items')->insert(array_merge(['invoice_id' => $inv->id, 'product_id' => $ctx['product']->id, 'discount' => 0, 'tax_rate' => 12,
            'created_at' => now(), 'updated_at' => now()], $l));
    }

    return $inv;
}

function ctaxSheet(string $path): array
{
    $book = IOFactory::load($path);

    return [$book->getSheetByName('Faktur'), $book->getSheetByName('DetailFaktur')];
}

beforeEach(function () {
    Cache::flush();
    $this->ctx = stkContext();
    $this->ctx['cabang']->update(['npwp' => '98.765.432.1-098.765']);                 // 15 digit lama -> 0987654321098765
    $this->ctx['customer']->update(['tipe' => 'PKP', 'nik_npwp' => '01.234.567.8-901.234', 'perusahaan' => 'PT Pembeli Uji', 'address' => 'Jl. Uji No. 1', 'email' => '']);
    UnitOfMeasure::whereKey($this->ctx['product']->uom_id)->update(['coretax_code' => 'UM.0021']);
    $this->ctx['product']->update(['coretax_code' => '741200']);
    $this->owner = ctaxUser($this->ctx, 'Owner');
    [$this->so] = stkSaleOrder($this->ctx, 10);

    // A: inklusif 3 × 476.000 (DPP 1.286.486, PPN 141.514) + 3 × 37.000 (DPP 100.000, PPN 11.000)
    $this->a = ctaxInvoice($this->ctx, 'INV/UJI/0001', $this->so, 'Inklusif', [
        ['quantity' => 3, 'price' => 476000, 'subtotal' => 1286486, 'tax_amount' => 141514, 'total' => 1428000],
        ['quantity' => 3, 'price' => 37000, 'subtotal' => 100000, 'tax_amount' => 11000, 'total' => 111000],
    ]);
    // B: eksklusif 6 × 155.000 + ongkir 50.000 (PPN 5.500)
    $this->b = ctaxInvoice($this->ctx, 'INV/UJI/0002', $this->so, 'Eksklusif', [
        ['quantity' => 6, 'price' => 155000, 'subtotal' => 930000, 'tax_amount' => 102300, 'total' => 1032300],
    ], ['shipping_dpp' => 50000, 'shipping_tax' => 5500]);
    // C: customer lain, NPWP 16 digit
    $other = Customer::factory()->create(['cabang_id' => $this->ctx['cabang']->id, 'name' => 'Toko Dua', 'tipe' => 'PKP', 'perusahaan' => '', 'nik_npwp' => '1234567890123456',
        'address' => 'Jl. Dua', 'email' => 'dua@contoh.test']);
    [$so2] = stkSaleOrder($this->ctx, 5, ['customer_id' => $other->id]);
    $this->c = ctaxInvoice($this->ctx, 'INV/UJI/0003', $so2, 'Eksklusif', [
        ['quantity' => 1, 'price' => 100000, 'subtotal' => 100000, 'tax_amount' => 11000, 'total' => 111000],
    ]);
    $this->filter = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'];
});

afterEach(function () {
    foreach (glob(storage_path('app/coretax-tmp/*')) ?: [] as $f) {
        @unlink($f);
    }
});

it('Multi: satu workbook berisi 3 faktur, sel & tipe data sesuai template, nilai sama dengan invoice, akuntansi tidak berubah', function () {
    AppSetting::set(CoretaxFakturExport::ONGKIR_UNIT_SETTING, 'UM.0030');
    $journals = JournalEntry::withoutGlobalScopes()->count();
    $before = DB::table('invoices')->whereIn('id', [$this->a->id, $this->b->id, $this->c->id])->get(['id', 'subtotal', 'dpp', 'tax', 'total', 'status', 'updated_at']);

    $res = $this->actingAs($this->owner)->post(route('penjualan.coretax.download'), $this->filter + [
        'mode' => 'multi', 'ids' => [$this->a->id, $this->b->id, $this->c->id],
    ]);
    $res->assertOk();
    $file = $res->baseResponse->getFile()->getPathname();
    expect($res->headers->get('content-disposition'))->toContain('Faktur_SL' . now()->format('Ymd') . '-3faktur.xlsx');

    [$f, $d] = ctaxSheet($file);
    expect($f->getCell('A1')->getValue())->toBe('NPWP Penjual')
        ->and($f->getCell('C1')->getValue())->toBe('0987654321098765')
        ->and($f->getCell('C1')->getDataType())->toBe('s');
    $headers = [];
    foreach (range('A', 'Q') as $col) {
        $headers[] = $f->getCell("{$col}3")->getValue();
    }
    expect($headers)->toBe(['Baris', 'Tanggal Faktur', 'Jenis Faktur', 'Kode Transaksi', 'Keterangan Tambahan', 'Dokumen Pendukung', 'Referensi',
        'Cap Fasilitas', 'ID TKU Penjual', 'NPWP/NIK Pembeli', 'Jenis ID Pembeli', 'Negara Pembeli', 'Nomor Dokumen Pembeli', 'Nama Pembeli',
        'Alamat Pembeli', 'Email Pembeli', 'ID TKU Pembeli']);
    expect($f->getCell('A4')->getValue())->toBe('01')->and($f->getCell('A4')->getDataType())->toBe('s')
        ->and($f->getCell('A6')->getValue())->toBe('03')
        ->and($f->getCell('B4')->getValue())->toBe('30/11/2026')->and($f->getCell('B4')->getDataType())->toBe('s')
        ->and($f->getCell('C4')->getValue())->toBe('Normal')
        ->and($f->getCell('D4')->getValue())->toBe('04')->and($f->getCell('D4')->getDataType())->toBe('s')
        ->and($f->getCell('G4')->getValue())->toBe('INV/UJI/0001')
        ->and($f->getCell('I4')->getValue())->toBe('0987654321098765000000')
        ->and($f->getCell('J4')->getValue())->toBe('0012345678901234')->and($f->getCell('J4')->getDataType())->toBe('s')
        ->and($f->getCell('K4')->getValue())->toBe('TIN')->and($f->getCell('L4')->getValue())->toBe('IDN')
        ->and($f->getCell('M4')->getValue())->toBe('0012345678901234')
        ->and($f->getCell('N4')->getValue())->toBe('PT Pembeli Uji')
        ->and($f->getCell('O4')->getValue())->toBe('Jl. Uji No. 1')
        ->and($f->getCell('P4')->getValue())->toBeNull()
        ->and($f->getCell('Q4')->getValue())->toBe('0012345678901234000000')
        ->and($f->getCell('N6')->getValue())->toBe('Toko Dua')                  // perusahaan kosong -> nama
        ->and($f->getCell('P6')->getValue())->toBe('dua@contoh.test')
        ->and($f->getCell('J6')->getValue())->toBe('1234567890123456')
        ->and($f->getCell('A7')->getValue())->toBe('END');

    $headersD = [];
    foreach (range('A', 'N') as $col) {
        $headersD[] = $d->getCell("{$col}1")->getValue();
    }
    expect($headersD)->toBe(['Baris', 'Barang/Jasa', 'Kode Barang Jasa', 'Nama Barang/Jasa', 'Nam Satuan Ukur', 'Harga Satuan', 'Jumlah Barang Jasa',
        'Total Diskon', 'DPP', 'DPP Nilai Lain', 'Tarif PPN', 'PPN', 'Tarif PPnBM', 'PPnBM']);
    // Baris 2-3: faktur 1 (A), baris 4-5: faktur 2 (B + ongkir), baris 6: faktur 3
    $col = fn (string $c) => array_map(fn ($r) => $d->getCell("{$c}{$r}")->getValue(), range(2, 6));
    expect($col('A'))->toBe([1, 1, 2, 2, 3])
        ->and($d->getCell('A2')->getDataType())->toBe('n')
        ->and($col('B'))->toBe(['A', 'A', 'A', 'B', 'A'])
        ->and($d->getCell('C2')->getValue())->toBe('741200')->and($d->getCell('C2')->getDataType())->toBe('s')
        ->and($d->getCell('C5')->getValue())->toBe('000000')->and($d->getCell('C5')->getDataType())->toBe('s')
        ->and($d->getCell('D5')->getValue())->toBe('Ongkos Kirim')
        ->and($col('E'))->toBe(['UM.0021', 'UM.0021', 'UM.0021', 'UM.0030', 'UM.0021'])
        ->and((float) $d->getCell('F2')->getValue())->toBe(428828.67)   // 1.286.486 / 3, dibulatkan ke atas 2 desimal
        ->and($d->getCell('F2')->getStyle()->getNumberFormat()->getFormatCode())->toBe('###0.00')
        ->and($col('G'))->toEqual([3, 3, 6, 1, 1])
        ->and($col('H'))->toEqual([0.01, 0.02, 0, 0, 0])   // 428.828,67 x 3 = 1.286.486,01; 33.333,34 x 3 = 100.000,02
        ->and($col('I'))->toEqual([1286486, 100000, 930000, 50000, 100000])
        ->and($col('J'))->toEqual([1179279, 91667, 852500, 45833, 91667])
        ->and($col('K'))->toEqual([12, 12, 12, 12, 12])
        ->and($col('L'))->toEqual([141514, 11000, 102300, 5500, 11000])
        ->and($col('M'))->toEqual([0, 0, 0, 0, 0])
        ->and($d->getCell('A7')->getValue())->toBe('END');
    // Cara Coretax menghitung DPP: Harga Satuan x Jumlah - Total Diskon harus sama persis dengan kolom DPP
    foreach (range(2, 6) as $r) {
        $price = round((float) $d->getCell("F{$r}")->getValue(), 2);
        expect(round($price * (float) $d->getCell("G{$r}")->getValue() - (float) $d->getCell("H{$r}")->getValue(), 2))
            ->toEqual((float) $d->getCell("I{$r}")->getValue());
    }
    // PPN file = PPN invoice (yang dijurnal)
    expect(array_sum($col('L')))->toEqual((float) $this->a->tax + (float) $this->b->tax + (float) $this->c->tax);

    // Tanda ekspor terisi; nilai faktur & jurnal tidak berubah
    expect(DB::table('invoices')->whereNotNull('coretax_exported_at')->whereIn('id', [$this->a->id, $this->b->id, $this->c->id])->count())->toBe(3)
        ->and(JournalEntry::withoutGlobalScopes()->count())->toBe($journals)
        ->and(DB::table('invoices')->whereIn('id', [$this->a->id, $this->b->id, $this->c->id])->get(['id', 'subtotal', 'dpp', 'tax', 'total', 'status', 'updated_at'])->toArray())
        ->toEqual($before->toArray());

    // Filter "belum diekspor" kini kosong; ekspor ulang tetap boleh
    $this->get(route('penjualan.coretax.index', $this->filter + ['belum' => 1]))->assertOk()->assertSee('sudah pernah diekspor');
    $this->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'ids' => [$this->c->id]])->assertOk();
});

it('Single: 1 faktur = .xlsx bernama nomor invoice; 2 faktur = .zip berisi 2 xlsx dengan Baris 01', function () {
    $one = $this->actingAs($this->owner)->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'single', 'ids' => [$this->c->id]])->assertOk();
    expect($one->headers->get('content-disposition'))->toContain('Faktur_SL' . now()->format('Ymd') . '-INV-UJI-0003.xlsx');

    $res = $this->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'single', 'ids' => [$this->a->id, $this->c->id]])->assertOk();
    expect($res->headers->get('content-disposition'))->toContain('-2faktur.zip');
    $zip = new ZipArchive();
    expect($zip->open($res->baseResponse->getFile()->getPathname()))->toBeTrue();
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    sort($names);
    $stamp = now()->format('Ymd');
    expect($names)->toBe(["Faktur_SL{$stamp}-INV-UJI-0001.xlsx", "Faktur_SL{$stamp}-INV-UJI-0003.xlsx"]);
    $tmp = storage_path('app/coretax-tmp/uji-single.xlsx');
    file_put_contents($tmp, $zip->getFromName("Faktur_SL{$stamp}-INV-UJI-0003.xlsx"));
    $zip->close();
    [$f, $d] = ctaxSheet($tmp);
    expect($f->getCell('A4')->getValue())->toBe('01')->and($f->getCell('G4')->getValue())->toBe('INV/UJI/0003')
        ->and($f->getCell('A5')->getValue())->toBe('END')
        ->and($d->getCell('A2')->getValue())->toBe(1)->and($d->getCell('A3')->getValue())->toBe('END');
});

it('Data kurang: NPWP customer kosong, satuan tanpa kode Coretax, ongkir tanpa kode satuan diblokir dengan alasan & solusi', function () {
    $this->ctx['customer']->update(['nik_npwp' => '']);
    UnitOfMeasure::whereKey($this->ctx['product']->uom_id)->update(['coretax_code' => null]);

    $page = $this->actingAs($this->owner)->get(route('penjualan.coretax.index', $this->filter))->assertOk();
    $page->assertSee('Data kurang')->assertSee('NIK/NPWP customer')->assertSee('Isi NIK/NPWP 16 digit di Master Customer')
        ->assertSee('belum punya kode satuan Coretax')->assertSee('Buka Master Satuan')
        ->assertSee('kode satuan Coretax untuk ongkir belum diatur')
        ->assertSee(route('master.customers.edit', $this->ctx['customer']->id), false)
        ->assertSee('0 siap');

    $this->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'ids' => [$this->a->id]])
        ->assertRedirect()->assertSessionHas('error', fn ($m) => str_contains($m, 'INV/UJI/0001') && str_contains($m, 'Solusi'));
    $this->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'all' => 1])
        ->assertRedirect()->assertSessionHas('error', fn ($m) => str_contains($m, 'Tidak ada faktur berstatus Siap'));
    expect(DB::table('invoices')->whereNotNull('coretax_exported_at')->count())->toBe(0);

    // Satuan diisi: A & C siap, B (ongkir) masih kurang; "semua yang siap" hanya membawa faktur siap
    UnitOfMeasure::whereKey($this->ctx['product']->uom_id)->update(['coretax_code' => 'UM.0021']);
    $this->ctx['customer']->update(['nik_npwp' => '0012345678901234']);
    $res = $this->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'all' => 1])->assertOk();
    [$f] = ctaxSheet($res->baseResponse->getFile()->getPathname());
    expect($f->getCell('G4')->getValue())->toBe('INV/UJI/0001')->and($f->getCell('G5')->getValue())->toBe('INV/UJI/0003')
        ->and($f->getCell('A6')->getValue())->toBe('END');

    // NPWP penjual kosong -> blokir; draf / batal / tanpa PPN tidak tampil
    $this->ctx['cabang']->update(['npwp' => null]);
    $this->get(route('penjualan.coretax.index', $this->filter))->assertSee('NPWP penjual')->assertSee('Isi NPWP 16 digit di Master Cabang');
    DB::table('invoices')->whereIn('id', [$this->a->id, $this->b->id, $this->c->id])->update(['status' => 'cancelled']);
    $this->get(route('penjualan.coretax.index', $this->filter))->assertSee('Tidak ada invoice penjualan kena PPN');
});

it('Pengaturan kode satuan ongkir dan field master (produk, satuan) tervalidasi', function () {
    $this->actingAs($this->owner)->post(route('penjualan.coretax.settings'), ['ongkir_unit_code' => 'um.0030'])->assertSessionHas('success');
    expect(CoretaxFakturExport::ongkirUnitCode())->toBe('UM.0030');
    $this->post(route('penjualan.coretax.settings'), ['ongkir_unit_code' => 'UM30'])->assertSessionHasErrors('ongkir_unit_code');
    // Format benar tapi tidak ada di daftar resmi Coretax (UM.0001 sampai UM.0039): ditolak
    $this->post(route('penjualan.coretax.settings'), ['ongkir_unit_code' => 'UM.0099'])->assertSessionHasErrors('ongkir_unit_code');
    expect(CoretaxFakturExport::ongkirUnitCode())->toBe('UM.0030');

    $uom = UnitOfMeasure::find($this->ctx['product']->uom_id);
    $this->put(route('master.satuan.update', $uom), ['name' => $uom->name, 'abbreviation' => $uom->abbreviation, 'coretax_code' => 'um.0013'])
        ->assertSessionHasNoErrors();
    expect($uom->fresh()->coretax_code)->toBe('UM.0013');
    $this->put(route('master.satuan.update', $uom), ['name' => $uom->name, 'abbreviation' => $uom->abbreviation, 'coretax_code' => 'PCS'])
        ->assertSessionHasErrors('coretax_code');
    $this->put(route('master.satuan.update', $uom), ['name' => $uom->name, 'abbreviation' => $uom->abbreviation, 'coretax_code' => 'UM.0040'])
        ->assertSessionHasErrors('coretax_code');
    $this->get(route('master.satuan.edit', $uom))->assertOk()->assertSee('UM.0039 Roll')->assertSee('UM.0021 Piece');

    $category = ProductCategory::create(['kode' => 'CAT-CTX', 'name' => 'Kategori Coretax', 'kenaikan_harga' => 0]);
    $base = ['name' => 'Produk Coretax', 'product_category_id' => $category->id, 'uom_id' => $uom->id, 'kode_merk' => 'X',
        'cost_price' => 1000, 'sell_price' => 2000, 'tipe_pajak' => 'Eksklusif', 'pajak' => 12];
    $this->post(route('master.products.store'), $base + ['sku' => 'CTX-1', 'coretax_code' => '74A'])->assertSessionHasErrors('coretax_code');
    $this->post(route('master.products.store'), $base + ['sku' => 'CTX-2', 'coretax_code' => '741100'])->assertSessionHasNoErrors();
    expect(\App\Models\Product::where('sku', 'CTX-2')->value('coretax_code'))->toBe('741100');
});

it('Akses: peran tanpa Invoice Penjualan ditolak 403, peran dengan Invoice Penjualan mendapat menu', function () {
    $sales = ctaxUser($this->ctx, 'Sales');
    $this->actingAs($sales)->get(route('penjualan.coretax.index'))->assertForbidden();
    $this->actingAs($sales)->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'all' => 1])->assertForbidden();
    $this->actingAs($sales)->post(route('penjualan.coretax.settings'), ['ongkir_unit_code' => 'UM.0001'])->assertForbidden();

    $admin = ctaxUser($this->ctx, 'Admin');
    $this->actingAs($admin)->get(route('penjualan.coretax.index', $this->filter))->assertOk()->assertSee('Ekspor Faktur Pajak')->assertSee('INV/UJI/0001');
    expect(Access::allows('penjualan.coretax.download', $admin))->toBeTrue();
});

it('invoice PPN 0% (fasilitas) ikut diekspor: kode transaksi per alasan, 07/08 wajib keterangan & cap fasilitas, PPN baris dari tarif SO', function () {
    [$soPpn] = stkSaleOrder($this->ctx, 2, [], ['tax' => 12, 'tipe_pajak' => 'Eksklusif']);
    $kb = ctaxInvoice($this->ctx, 'INV/UJI/0004', $soPpn, 'None', [
        ['quantity' => 2, 'price' => 60000, 'subtotal' => 120000, 'tax_amount' => 0, 'tax_rate' => 0, 'total' => 120000],
    ], ['ppn_rate' => 0, 'ppn_exempt_reason' => 'Kawasan Berikat']);
    $bumn = ctaxInvoice($this->ctx, 'INV/UJI/0005', $soPpn, 'None', [
        ['quantity' => 1, 'price' => 120000, 'subtotal' => 120000, 'tax_amount' => 0, 'tax_rate' => 0, 'total' => 120000],
    ], ['ppn_rate' => 0, 'ppn_exempt_reason' => 'BUMN']);
    $export = app(CoretaxFakturExport::class);

    // Kawasan Berikat (07) diblokir sampai Keterangan Tambahan & Cap Fasilitas diisi; BUMN (03) langsung siap
    expect(collect($export->build($kb->fresh())['reasons'])->pluck('text')->implode(' '))->toContain('Keterangan Tambahan / Cap Fasilitas')
        ->and($export->build($bumn->fresh())['faktur']['kode_transaksi'])->toBe('03');

    $this->actingAs($this->owner)->get(route('penjualan.coretax.index', $this->filter))->assertOk()->assertSee('INV/UJI/0004')->assertSee('Kode PPN 0%');
    $this->post(route('penjualan.coretax.facility'), ['facility' => [0 => ['kode_transaksi' => '07', 'keterangan' => '', 'cap' => 'xx']]])
        ->assertSessionHasErrors(['facility.0.keterangan', 'facility.0.cap']);
    $this->post(route('penjualan.coretax.facility'), ['facility' => [
        0 => ['kode_transaksi' => '07', 'keterangan' => 'td.00501', 'cap' => 'TD.01101'],
        1 => ['kode_transaksi' => '03'], 2 => ['kode_transaksi' => '02'], 3 => ['kode_transaksi' => ''],
    ]])->assertSessionHasNoErrors();

    $res = $this->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'ids' => [$kb->id, $bumn->id]])->assertOk();
    [$f, $d] = ctaxSheet($res->baseResponse->getFile()->getPathname());
    expect($f->getCell('D4')->getValue())->toBe('07')
        ->and($f->getCell('E4')->getValue())->toBe('TD.00501')
        ->and($f->getCell('H4')->getValue())->toBe('TD.01101')
        ->and($f->getCell('D5')->getValue())->toBe('03')
        ->and($f->getCell('E5')->getValue())->toBeNull()
        ->and($f->getCell('H5')->getValue())->toBeNull()
        ->and((float) $d->getCell('I2')->getValue())->toBe(120000.0)
        ->and((float) $d->getCell('J2')->getValue())->toBe(110000.0)     // 11/12 DPP
        ->and((float) $d->getCell('K2')->getValue())->toBe(12.0)
        ->and((float) $d->getCell('L2')->getValue())->toBe(13200.0);     // 12% × DPP Nilai Lain, tidak ditagih di invoice
    expect((float) $kb->fresh()->tax)->toBe(0.0);

    // Lainnya tanpa kode transaksi: diblokir dengan solusi
    $lain = ctaxInvoice($this->ctx, 'INV/UJI/0006', $soPpn, 'None', [
        ['quantity' => 1, 'price' => 1000, 'subtotal' => 1000, 'tax_amount' => 0, 'tax_rate' => 0, 'total' => 1000],
    ], ['ppn_rate' => 0, 'ppn_exempt_reason' => 'Lainnya: SKB 123']);
    expect(collect($export->build($lain->fresh())['reasons'])->pluck('text')->implode(' '))->toContain('Kode transaksi Coretax untuk PPN 0% "Lainnya" belum diatur');
});

it('faktur bertarif 11% diekspor dengan kode transaksi 04 (tarif 12% x DPP Nilai Lain 11/12), sama seperti V1', function () {
    $d = ctaxInvoice($this->ctx, 'INV/UJI/0011', $this->so, 'Eksklusif', [
        ['quantity' => 1, 'price' => 100000, 'subtotal' => 100000, 'tax_amount' => 11000, 'total' => 111000, 'tax_rate' => 11],
    ], ['ppn_rate' => 11]);

    $res = $this->actingAs($this->owner)->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'ids' => [$d->id]]);
    $res->assertOk();
    [$f, $det] = ctaxSheet($res->baseResponse->getFile()->getPathname());

    expect($f->getCell('D4')->getValue())->toBe('04')
        ->and($det->getCell('I2')->getValue())->toBe(100000)   // DPP
        ->and($det->getCell('J2')->getValue())->toBe(91667)    // DPP Nilai Lain 11/12
        ->and($det->getCell('K2')->getValue())->toBe(12)       // tarif
        ->and($det->getCell('L2')->getValue())->toBe(11000);   // PPN sama dengan faktur
});

it('customer PRI (perorangan) diekspor dengan NIK: kolom NPWP 0000, Jenis ID National ID; PKP tetap TIN', function () {
    $this->ctx['customer']->update(['tipe' => 'PRI', 'nik_npwp' => '5206024107661249']);

    $res = $this->actingAs($this->owner)->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'ids' => [$this->a->id]]);
    $res->assertOk();
    [$f] = ctaxSheet($res->baseResponse->getFile()->getPathname());

    expect($f->getCell('J4')->getValue())->toBe('0000000000000000')
        ->and($f->getCell('K4')->getValue())->toBe('National ID')
        ->and($f->getCell('L4')->getValue())->toBe('IDN')
        ->and($f->getCell('M4')->getValue())->toBe('5206024107661249')
        ->and($f->getCell('Q4')->getValue())->toBe('5206024107661249000000');

    // NIK perorangan harus 16 digit (tidak ditambah 0 seperti NPWP 15 digit).
    $this->ctx['customer']->update(['nik_npwp' => '520602410766124']);
    $this->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'ids' => [$this->a->id]])
        ->assertRedirect()->assertSessionHas('error', fn ($m) => str_contains($m, 'NIK customer perorangan'));
});

it('ekspor faktur mewarisi kode Coretax kategori bila produk masih 000000 atau kosong', function () {
    $cat = ProductCategory::findOrFail($this->ctx['product']->product_category_id);
    $cat->update(['coretax_code' => '741100']);
    DB::table('products')->where('id', $this->ctx['product']->id)->update(['coretax_code' => '000000']);

    $res = $this->actingAs($this->owner)->post(route('penjualan.coretax.download'), $this->filter + [
        'mode' => 'multi',
        'ids' => [$this->a->id],
    ]);
    $res->assertOk();
    [, $d] = ctaxSheet($res->baseResponse->getFile()->getPathname());

    expect($d->getCell('C2')->getValue())->toBe('741100')
        ->and($d->getCell('C2')->getDataType())->toBe('s');
});

it('DPP yang tidak habis dibagi qty tetap sama persis di Coretax (kasus INV-20261214-0056 & 0007, selisih Rp 1)', function () {
    $d = ctaxInvoice($this->ctx, 'INV/UJI/0056', $this->so, 'Eksklusif', [
        ['quantity' => 100, 'price' => 92666.66, 'subtotal' => 9266666, 'tax_amount' => 1019334, 'total' => 10286000, 'tax_rate' => 11],
        ['quantity' => 7, 'price' => 2858676.57, 'subtotal' => 20010736, 'tax_amount' => 2201182, 'total' => 22211918, 'tax_rate' => 11],
    ], ['ppn_rate' => 11]);

    $res = $this->actingAs($this->owner)->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'ids' => [$d->id]]);
    $res->assertOk();
    [, $det] = ctaxSheet($res->baseResponse->getFile()->getPathname());

    foreach ([2 => 9266666.0, 3 => 20010736.0] as $r => $dpp) {
        $price = (float) $det->getCell("F{$r}")->getValue();
        expect(round($price, 2))->toBe($price)
            ->and(round($price * (float) $det->getCell("G{$r}")->getValue() - (float) $det->getCell("H{$r}")->getValue(), 2))->toBe($dpp)
            ->and((float) $det->getCell("I{$r}")->getValue())->toBe($dpp);
    }
    expect((float) $det->getCell('L2')->getValue())->toBe(1019334.0)
        ->and((float) $det->getCell('L3')->getValue())->toBe(2201182.0);
});

it('diskon baris masuk kolom Total Diskon; Harga Satuan sebelum diskon (kasus INV-20261217-0066, diskon 10%)', function () {
    $d = ctaxInvoice($this->ctx, 'INV/UJI/0066', $this->so, 'Inklusif', [
        ['quantity' => 1, 'price' => 62168, 'discount' => 10, 'subtotal' => 50406.49, 'tax_amount' => 5544.72, 'total' => 55951.21],
        ['quantity' => 6, 'price' => 9495, 'discount' => 10, 'subtotal' => 46191.87, 'tax_amount' => 5081.16, 'total' => 51273.03],
        ['quantity' => 16, 'price' => 8779, 'discount' => 10, 'subtotal' => 113889.74, 'tax_amount' => 12527.88, 'total' => 126417.62],
    ]);

    $res = $this->actingAs($this->owner)->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'ids' => [$d->id]]);
    $res->assertOk();
    [, $det] = ctaxSheet($res->baseResponse->getFile()->getPathname());

    // Sama dengan yang diisi manual di Coretax: Harga Satuan, Potongan Harga, DPP
    foreach ([2 => [56007.21, 5600.72, 50406.49], 3 => [8554.05, 5132.43, 46191.87], 4 => [7909.01, 12654.42, 113889.74]] as $r => [$price, $disc, $dpp]) {
        expect((float) $det->getCell("F{$r}")->getValue())->toBe($price)
            ->and((float) $det->getCell("H{$r}")->getValue())->toBe($disc)
            ->and((float) $det->getCell("I{$r}")->getValue())->toBe($dpp)
            ->and(round($price * (float) $det->getCell("G{$r}")->getValue() - $disc, 2))->toBe($dpp);
    }
});

it('pengecualian customer/marketplace: default SHOPEE/TOKOPEDIA/TOKPED menyembunyikan varian nama, NULL-safe, blokir unduh paksa, dan akuntansi utuh', function () {
    $makeCustInv = function (string $invNum, string $custName, ?string $perusahaan = null, string $code = '', ?string $invCustomerName = null) {
        $cust = Customer::factory()->create([
            'cabang_id' => $this->ctx['cabang']->id,
            'name' => $custName,
            'perusahaan' => $perusahaan ?? '',
            'code' => $code !== '' ? $code : null,
            'tipe' => 'PKP',
            'nik_npwp' => '1234567890123456',
            'address' => 'Jl. Marketplace No. 1',
            'email' => 'mp@contoh.test',
        ]);
        [$so] = stkSaleOrder($this->ctx, 5, ['customer_id' => $cust->id]);

        return ctaxInvoice($this->ctx, $invNum, $so, 'Eksklusif', [
            ['quantity' => 1, 'price' => 100000, 'subtotal' => 100000, 'tax_amount' => 11000, 'total' => 111000, 'tax_rate' => 11],
        ], ['ppn_rate' => 11, 'customer_name' => $invCustomerName]);
    };

    $shopee = $makeCustInv('INV/MP/SHP-1', 'SHOPEE', null, 'OL002', 'SHOPEE - SHOPEE');
    $shopeeIntl = $makeCustInv('INV/MP/SHP-2', 'PT Umum', null, 'CUST99', 'Shopee International Platfo');
    $tokped = $makeCustInv('INV/MP/TKP-1', 'ONLINE_TOKPED', null, 'CUSTOL_T', null);
    $tokopedia = $makeCustInv('INV/MP/TKP-2', 'TOKOPEDIA', 'TOKOPEDIA', 'OL001', 'TOKOPEDIA');
    // NULL-safety: customer_name NULL & tanpa sale_order_id tidak boleh terbuang
    $nullNameInv = ctaxInvoice($this->ctx, 'INV/NULL/001', $this->so, 'Eksklusif', [
        ['quantity' => 1, 'price' => 50000, 'subtotal' => 50000, 'tax_amount' => 5500, 'total' => 55500, 'tax_rate' => 11],
    ], ['ppn_rate' => 11, 'customer_name' => null]);

    $journalsBefore = JournalEntry::withoutGlobalScopes()->count();
    $mpBefore = DB::table('invoices')->whereIn('id', [$shopee->id, $shopeeIntl->id, $tokped->id, $tokopedia->id])->get(['id', 'total', 'tax', 'status']);

    // Default (belum pernah disimpan): SHOPEE, TOKOPEDIA, TOKPED otomatis dikecualikan
    expect(CoretaxFakturExport::excludedCustomers())->toBe(['SHOPEE', 'TOKOPEDIA', 'TOKPED']);

    $this->actingAs($this->owner)
        ->get(route('penjualan.coretax.index', $this->filter))
        ->assertOk()
        ->assertSee('INV/UJI/0001')
        ->assertSee('INV/NULL/001')
        ->assertSee('4 invoice disembunyikan')
        ->assertDontSee('INV/MP/SHP-1')
        ->assertDontSee('INV/MP/SHP-2')
        ->assertDontSee('INV/MP/TKP-1')
        ->assertDontSee('INV/MP/TKP-2');

    // Unduh paksa ID Shopee/Tokopedia saat pengecualian aktif ditolak server-side
    $this->post(route('penjualan.coretax.download'), $this->filter + [
        'mode' => 'multi',
        'ids' => [$shopee->id, $tokped->id],
    ])->assertRedirect()->assertSessionHas('error', fn ($m) => str_contains($m, 'tidak ditemukan pada filter'));

    // Unduh "semua yang siap" hanya mengekspor faktur non-marketplace (A, B, C, NULL/001 = 4 faktur)
    AppSetting::set(CoretaxFakturExport::ONGKIR_UNIT_SETTING, 'UM.0030');
    $resAll = $this->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'all' => 1])->assertOk();
    [$fSheet] = ctaxSheet($resAll->baseResponse->getFile()->getPathname());
    $refs = [];
    for ($r = 4; $r <= 10; $r++) {
        $val = $fSheet->getCell("G{$r}")->getValue();
        if ($val !== null && $val !== '') {
            $refs[] = $val;
        }
    }
    expect($refs)->toContain('INV/UJI/0001', 'INV/UJI/0002', 'INV/UJI/0003', 'INV/NULL/001')
        ->and($refs)->not->toContain('INV/MP/SHP-1', 'INV/MP/SHP-2', 'INV/MP/TKP-1', 'INV/MP/TKP-2');

    // Override: tampilkan_dikecualikan=1 memunculkan kembali & mengizinkan unduh bila memang dibutuhkan
    $this->get(route('penjualan.coretax.index', $this->filter + ['tampilkan_dikecualikan' => 1]))
        ->assertOk()
        ->assertSee('INV/MP/SHP-1')
        ->assertSee('INV/MP/TKP-1');
    $resOverride = $this->post(route('penjualan.coretax.download'), $this->filter + [
        'mode' => 'multi',
        'tampilkan_dikecualikan' => 1,
        'ids' => [$shopee->id],
    ])->assertOk();
    [$fOv] = ctaxSheet($resOverride->baseResponse->getFile()->getPathname());
    expect($fOv->getCell('G4')->getValue())->toBe('INV/MP/SHP-1');

    // Akuntansi & nilai invoice marketplace tetap utuh
    expect(JournalEntry::withoutGlobalScopes()->count())->toBe($journalsBefore)
        ->and(DB::table('invoices')->whereIn('id', [$shopee->id, $shopeeIntl->id, $tokped->id, $tokopedia->id])->get(['id', 'total', 'tax', 'status'])->toArray())
        ->toEqual($mpBefore->toArray());
});

it('pengecualian customer/marketplace: validasi input, normalisasi, kosongkan daftar, dan kontrol akses 403', function () {
    $sales = ctaxUser($this->ctx, 'Sales');
    $this->actingAs($sales)
        ->post(route('penjualan.coretax.exclusions'), ['excluded_customers' => 'SHOPEE'])
        ->assertForbidden();

    $this->actingAs($this->owner);

    // Tolak kata kunci < 3 karakter
    $this->post(route('penjualan.coretax.exclusions'), ['excluded_customers' => "PT\nSHOPEE"])
        ->assertSessionHasErrors('excluded_customers');

    // Tolak karakter wildcard SQL
    $this->post(route('penjualan.coretax.exclusions'), ['excluded_customers' => 'SH%PEE'])
        ->assertSessionHasErrors('excluded_customers');
    $this->post(route('penjualan.coretax.exclusions'), ['excluded_customers' => 'TOK_PED'])
        ->assertSessionHasErrors('excluded_customers');

    // Normalisasi lowercase, duplikat, campuran baris/koma
    $this->post(route('penjualan.coretax.exclusions'), ['excluded_customers' => "shopee, tiktok shop\nSHOPEE; lazada\n  "])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');
    expect(CoretaxFakturExport::excludedCustomers())->toBe(['SHOPEE', 'TIKTOK SHOP', 'LAZADA']);

    // Kosongkan daftar → [] (TIDAK kembali ke default!)
    $this->post(route('penjualan.coretax.exclusions'), ['excluded_customers' => '   '])
        ->assertSessionHasNoErrors();
    expect(CoretaxFakturExport::excludedCustomers())->toBe([]);
});

/** Nota Kredit retur terbit atas baris invoice: [index baris => [qty, dpp, ppn]]. */
function ctaxReturn(Invoice $inv, array $lines, array $extra = []): \App\Models\CreditNote
{
    $items = $inv->invoiceItem()->orderBy('id')->get();
    $dpp = array_sum(array_column($lines, 1));
    $ppn = array_sum(array_column($lines, 2));
    $fee = $extra['other_fee_amount'] ?? 0;
    $cn = \App\Models\CreditNote::withoutEvents(fn () => \App\Models\CreditNote::forceCreate(array_merge([
        'credit_note_number' => 'CN-UJI-' . uniqid(), 'invoice_id' => $inv->id, 'customer_id' => $inv->saleOrder->customer_id, 'cabang_id' => $inv->cabang_id,
        'type' => \App\Models\CreditNote::TYPE_RETURN, 'status' => \App\Models\CreditNote::STATUS_ISSUED, 'credit_date' => '2026-11-30', 'issued_at' => '2026-11-30 15:00:00',
        'reason' => 'Retur uji', 'subtotal' => $dpp, 'tax_amount' => $ppn, 'other_fee_amount' => $fee, 'total' => $dpp + $ppn + $fee,
        'net_sales' => true, 'replacement_number' => $inv->invoice_number . '-01',
    ], $extra)));
    foreach ($lines as $i => [$qty, $d, $t]) {
        $cn->items()->create(['invoice_item_id' => $items[$i]->id, 'product_id' => $items[$i]->product_id, 'description' => 'Uji', 'quantity' => $qty,
            'unit_price' => $d / $qty, 'subtotal' => $d, 'tax_amount' => $t, 'total' => $d + $t]);
    }

    return $cn;
}

function ctaxDetail($test, Invoice $inv): array
{
    $res = $test->actingAs($test->owner)->post(route('penjualan.coretax.download'), $test->filter + ['mode' => 'multi', 'ids' => [$inv->id]])->assertOk();
    [, $det] = ctaxSheet($res->baseResponse->getFile()->getPathname());
    $rows = [];
    for ($r = 2; $det->getCell("A{$r}")->getValue() !== 'END'; $r++) {
        $rows[] = ['qty' => (float) $det->getCell("G{$r}")->getValue(), 'dpp' => (float) $det->getCell("I{$r}")->getValue(), 'ppn' => (float) $det->getCell("L{$r}")->getValue()];
    }

    return $rows;
}

it('retur sebulan sebelum Faktur Pajak terbit: ekspor memakai nilai netto (kasus INV-20261229-0018)', function () {
    $inv = ctaxInvoice($this->ctx, 'INV/UJI/0018', $this->so, 'Inklusif', [
        ['quantity' => 34, 'price' => 70500, 'subtotal' => 2159459, 'tax_amount' => 237541, 'total' => 2397000],
        ['quantity' => 3, 'price' => 70500, 'subtotal' => 190541, 'tax_amount' => 20959, 'total' => 211500],
    ]);
    $cn = ctaxReturn($inv, [1 => [3, 190541, 20959]]);

    $html = $this->actingAs($this->owner)->get(route('penjualan.coretax.index', $this->filter))->assertOk()
        ->assertSee('Nilai setelah retur (' . $cn->credit_note_number . ').')->assertSee('Rp 2.159.459')->assertSee('Rp 237.541')->assertDontSee('Rp 2.350.000')->assertDontSee('Pernah diekspor sebelum retur');
    if ($dump = getenv('DUMP_HTML')) {
        DB::table('invoices')->where('id', $inv->id)->update(['coretax_exported_at' => '2026-11-30 10:00:00']);
        file_put_contents("$dump/c.html", $this->get(route('penjualan.coretax.index', $this->filter))->getContent());
    }
    expect(ctaxDetail($this, $inv))->toBe([['qty' => 34.0, 'dpp' => 2159459.0, 'ppn' => 237541.0]]);

    // Nilai faktur sendiri tidak berubah
    expect((float) $inv->fresh()->tax)->toBe(258500.0);
});

it('retur sebagian qty dan ongkir ikut dikurangi di ekspor', function () {
    ctaxReturn($this->b, [0 => [2, 310000, 34100]], ['other_fee_amount' => 55500]);
    expect(ctaxDetail($this, $this->b))->toBe([['qty' => 4.0, 'dpp' => 620000.0, 'ppn' => 68200.0]]);
});

it('nomor Faktur Pajak sudah diisi, retur beda bulan, atau Nota Kredit draf/void: ekspor tetap nilai asal', function (array $invoice, array $note) {
    ctaxReturn($this->a, [1 => [3, 100000, 11000]], $note);
    if ($invoice) {
        DB::table('invoices')->where('id', $this->a->id)->update($invoice);
    }
    expect(array_sum(array_column(ctaxDetail($this, $this->a), 'dpp')))->toBe(1386486.0);
})->with([
    'FP terbit' => [['tax_invoice_number' => '04002600000000001'], []],
    'beda bulan' => [[], ['net_sales' => false, 'replacement_number' => null]],
    'draf' => [[], ['status' => 'draft']],
    'void' => [[], ['status' => 'void']],
]);

it('semua barang diretur: faktur diblokir dengan alasan; pernah diekspor sebelum retur: ada peringatan', function () {
    DB::table('invoices')->where('id', $this->a->id)->update(['coretax_exported_at' => '2026-11-30 10:00:00']);
    ctaxReturn($this->a, [1 => [3, 100000, 11000]]);
    ctaxReturn($this->c, [0 => [1, 100000, 11000]]);
    $this->actingAs($this->owner)->get(route('penjualan.coretax.index', $this->filter))->assertOk()
        ->assertSee('Pernah diekspor sebelum retur')->assertSee('Semua barang di faktur ini sudah diretur.');
});

/** Retur Penjualan (customer_returns) dengan opsi jurnal reversal 'Sales Return' untuk uji Coretax. */
function ctaxCustomerReturn(array $ctx, Invoice $inv, array $items, array $extra = [], bool $withSalesReturnJournal = true): \App\Models\CustomerReturn
{
    $invItems = $inv->invoiceItem()->orderBy('id')->get();
    $cr = \App\Models\CustomerReturn::withoutEvents(fn () => \App\Models\CustomerReturn::forceCreate(array_merge([
        'return_number' => 'CR-UJI-' . uniqid(),
        'invoice_id' => $inv->id,
        'customer_id' => $inv->saleOrder->customer_id,
        'cabang_id' => $inv->cabang_id,
        'warehouse_id' => $ctx['warehouse']->id,
        'return_date' => '2026-11-30',
        'reason' => 'Ganti ketebalan 0.51mm',
        'status' => \App\Models\CustomerReturn::STATUS_COMPLETED,
        'stock_restored_at' => '2026-11-30 14:38:10',
        'completed_at' => '2026-11-30 14:38:10',
    ], $extra)));
    foreach ($items as [$itemIdx, $qty, $decision]) {
        $line = $invItems[$itemIdx];
        \App\Models\CustomerReturnItem::withoutEvents(fn () => \App\Models\CustomerReturnItem::create([
            'customer_return_id' => $cr->id,
            'product_id' => $line->product_id,
            'invoice_item_id' => $line->id,
            'quantity' => $qty,
            'problem_description' => 'Retur uji',
            'qc_result' => \App\Models\CustomerReturnItem::QC_RESULT_PASS,
            'decision' => $decision,
        ]));
    }
    if ($withSalesReturnJournal) {
        $coa = \App\Models\ChartOfAccount::query()->firstOrCreate(
            ['code' => '4120.10'],
            ['name' => 'RETUR PENJUALAN BARANG DAGANGAN', 'type' => 'Revenue']
        );
        JournalEntry::withoutEvents(fn () => JournalEntry::create([
            'coa_id' => $coa->id,
            'date' => $cr->completed_at ?? $cr->return_date,
            'reference' => $cr->return_number,
            'description' => "Customer Return: {$cr->return_number} - Sales Return (DPP)",
            'debit' => 1000,
            'credit' => 0,
            'journal_type' => 'customer_return',
            'source_type' => \App\Models\CustomerReturn::class,
            'source_id' => $cr->id,
            'cabang_id' => $cr->cabang_id,
        ]));
    }

    return $cr;
}

it('CTX-R01: retur penggantian (replace) sebulan dengan jurnal Sales Return otomatis nett di Coretax (kasus INV-20261217-0022 / CR-2026-0016)', function () {
    $inv = ctaxInvoice($this->ctx, 'INV-20261217-0022', $this->so, 'Inklusif', [
        ['quantity' => 200, 'price' => 688, 'discount' => 7, 'gross_amount' => 137600, 'discount_amount' => 9632, 'subtotal' => 115286, 'tax_rate' => 11, 'tax_amount' => 12682, 'total' => 127968],
        ['quantity' => 4, 'price' => 8779, 'discount' => 10, 'gross_amount' => 35116, 'discount_amount' => 3512, 'subtotal' => 28472, 'tax_rate' => 11, 'tax_amount' => 3132, 'total' => 31604],
        ['quantity' => 4, 'price' => 6988, 'discount' => 10, 'gross_amount' => 27952, 'discount_amount' => 2795, 'subtotal' => 22664, 'tax_rate' => 11, 'tax_amount' => 2493, 'total' => 25157],
    ], ['ppn_rate' => 11]);
    $cr = ctaxCustomerReturn($this->ctx, $inv, [[0, 104, \App\Models\CustomerReturnItem::DECISION_REPLACE]], [
        'return_number' => 'CR-2026-0016',
    ], true);

    $this->actingAs($this->owner)->get(route('penjualan.coretax.index', $this->filter))->assertOk()
        ->assertSee('Nilai setelah retur (CR-2026-0016).')
        ->assertSee('Rp 106.473')
        ->assertSee('Rp 11.712')
        ->assertDontSee('Rp 166.422');

    $res = $this->post(route('penjualan.coretax.download'), $this->filter + ['mode' => 'multi', 'ids' => [$inv->id]])->assertOk();
    [, $det] = ctaxSheet($res->baseResponse->getFile()->getPathname());

    expect((float) $det->getCell('G2')->getValue())->toBe(96.0)
        ->and((float) $det->getCell('I2')->getValue())->toBe(55337.0)
        ->and((float) $det->getCell('J2')->getValue())->toBe(50726.0)
        ->and((float) $det->getCell('L2')->getValue())->toBe(6087.0)
        ->and((float) $det->getCell('I3')->getValue())->toBe(28472.0)
        ->and((float) $det->getCell('I4')->getValue())->toBe(22664.0);

    // Total nett dan rumus Coretax tetap eksak
    $sumDpp = 0.0;
    $sumPpn = 0.0;
    for ($r = 2; $r <= 4; $r++) {
        $price = (float) $det->getCell("F{$r}")->getValue();
        $qty = (float) $det->getCell("G{$r}")->getValue();
        $disc = (float) $det->getCell("H{$r}")->getValue();
        $dpp = (float) $det->getCell("I{$r}")->getValue();
        expect(round($price * $qty - $disc, 2))->toBe($dpp);
        $sumDpp += $dpp;
        $sumPpn += (float) $det->getCell("L{$r}")->getValue();
    }
    expect($sumDpp)->toBe(106473.0)
        ->and($sumPpn)->toBe(11712.0)
        ->and($sumDpp + $sumPpn)->toBe(118185.0)
        ->and((float) $inv->fresh()->subtotal)->toBe(166422.0)
        ->and((float) $inv->fresh()->tax)->toBe(18307.0);
    expect($cr->fresh()->status)->toBe(\App\Models\CustomerReturn::STATUS_COMPLETED);
});

it('CTX-R02 & CTX-R03: CustomerReturn tanpa jurnal Sales Return atau berkeputusan repair/reject tidak memotong ekspor', function () {
    // Pola CR-2026-0007: completed replace tapi tanpa jurnal Sales Return
    ctaxCustomerReturn($this->ctx, $this->a, [[1, 3, \App\Models\CustomerReturnItem::DECISION_REPLACE]], [], false);
    expect(array_sum(array_column(ctaxDetail($this, $this->a), 'dpp')))->toBe(1386486.0);

    // Keputusan repair dan reject walau ada jurnal tidak ikut memotong
    ctaxCustomerReturn($this->ctx, $this->c, [[0, 1, \App\Models\CustomerReturnItem::DECISION_REPAIR]], [], true);
    ctaxCustomerReturn($this->ctx, $this->c, [[0, 1, \App\Models\CustomerReturnItem::DECISION_REJECT]], [], true);
    expect(array_sum(array_column(ctaxDetail($this, $this->c), 'dpp')))->toBe(100000.0);
});

it('CTX-R04: anti double-counting ketika CustomerReturn (credit) sudah punya CreditNote issued net_sales', function () {
    $cr = ctaxCustomerReturn($this->ctx, $this->a, [[1, 1, \App\Models\CustomerReturnItem::DECISION_CREDIT]], [], true);
    ctaxReturn($this->a, [1 => [1, 33333, 3667]], ['customer_return_id' => $cr->id]);

    $rows = ctaxDetail($this, $this->a);
    // Hanya dipotong 1x (qty 3 -> 2), bukan 2x (qty 3 -> 1)
    expect($rows[1]['qty'])->toBe(2.0)
        ->and($rows[1]['dpp'])->toBe(66667.0)
        ->and($rows[1]['ppn'])->toBe(7333.0);
});

it('CTX-R05: CustomerReturn dengan FP sudah terbit atau beda bulan tetap memakai nilai asal invoice', function (array $invUpdate, array $crExtra) {
    if ($invUpdate) {
        DB::table('invoices')->where('id', $this->a->id)->update($invUpdate);
    }
    ctaxCustomerReturn($this->ctx, $this->a, [[1, 3, \App\Models\CustomerReturnItem::DECISION_REPLACE]], $crExtra, true);
    expect(array_sum(array_column(ctaxDetail($this, $this->a), 'dpp')))->toBe(1386486.0);
})->with([
    'FP sudah terbit' => [['tax_invoice_number' => '04002600000000099'], []],
    'beda bulan' => [[], ['return_date' => '2026-12-05', 'completed_at' => '2026-12-05 10:00:00']],
]);

it('CTX-R06 & CTX-R07: retur penuh via CustomerReturn diblokir; pernah diekspor sebelum retur menampilkan peringatan', function () {
    DB::table('invoices')->where('id', $this->a->id)->update(['coretax_exported_at' => '2026-11-30 10:00:00']);
    ctaxCustomerReturn($this->ctx, $this->a, [[1, 3, \App\Models\CustomerReturnItem::DECISION_REPLACE]], ['return_number' => 'CR-WARN-01'], true);
    ctaxCustomerReturn($this->ctx, $this->c, [[0, 1, \App\Models\CustomerReturnItem::DECISION_REPLACE]], ['return_number' => 'CR-FULL-01'], true);

    $this->actingAs($this->owner)->get(route('penjualan.coretax.index', $this->filter))->assertOk()
        ->assertSee('Nilai setelah retur (CR-WARN-01).')
        ->assertSee('Pernah diekspor sebelum retur')
        ->assertSee('Nilai setelah retur (CR-FULL-01).')
        ->assertSee('Semua barang di faktur ini sudah diretur.');
});

it('CTX-R08: kombinasi CustomerReturn (item 0) dan CreditNote net_sales (item 1) terpisah di 1 invoice keduanya dipotong bersih', function () {
    ctaxCustomerReturn($this->ctx, $this->a, [[0, 1, \App\Models\CustomerReturnItem::DECISION_REPLACE]], ['return_number' => 'CR-COMB-01'], true);
    $cn = ctaxReturn($this->a, [1 => [1, 33333, 3667]], ['credit_note_number' => 'CN-COMB-01']);

    $rows = ctaxDetail($this, $this->a);
    expect($rows[0]['qty'])->toBe(2.0)
        ->and($rows[0]['dpp'])->toBe(857657.0)
        ->and($rows[0]['ppn'])->toBe(94343.0)
        ->and($rows[1]['qty'])->toBe(2.0)
        ->and($rows[1]['dpp'])->toBe(66667.0)
        ->and($rows[1]['ppn'])->toBe(7333.0);

    $this->actingAs($this->owner)->get(route('penjualan.coretax.index', $this->filter))->assertOk()
        ->assertSee('CR-COMB-01')
        ->assertSee('CN-COMB-01');
});
