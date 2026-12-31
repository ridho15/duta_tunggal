<?php

/**
 * Export / Import Excel-CSV semua halaman data, khusus Owner / Super Admin (Ko Handy 27 Nov 2026).
 */

use App\Models\Customer;
use App\Models\User;
use App\Support\Access;
use App\Support\DataTransfer;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->ctx = stkContext();
    $this->owner = $this->ctx['user'];
    $this->owner->syncRoles([Role::findByName('Owner')]);
    Access::flush();
});

it('semua dataset bisa diexport Excel & CSV oleh Owner', function () {
    $this->actingAs($this->owner);
    foreach (array_keys(DataTransfer::datasets()) as $page) {
        $res = $this->get(route('data-transfer.export', ['page' => $page, 'format' => 'xlsx']));
        expect($res->getStatusCode())->toBe(200, "export {$page}");
        expect($res->headers->get('content-disposition'))->toContain('.xlsx');
    }
    $this->get(route('data-transfer.export', ['page' => 'master.customers', 'format' => 'csv']))->assertOk();
});

it('selain Owner / Super Admin ditolak export & import, dan tidak melihat panel export', function () {
    $sales = User::factory()->create(['cabang_id' => $this->owner->cabang_id, 'manage_type' => ['all']]);
    $sales->assignRole('Sales');
    Access::flush();

    $this->actingAs($sales)->get(route('data-transfer.export', ['page' => 'penjualan.so']))->assertForbidden();
    $this->get(route('data-transfer.import', ['page' => 'master.customers']))->assertForbidden();
    $this->get(route('penjualan.so.index'))->assertOk()->assertDontSee('Export / Import data');

    $this->actingAs($this->owner)->get(route('penjualan.so.index'))->assertOk()->assertSee('Export / Import data');
});

it('export customer memuat kolom dan nama relasi', function () {
    $c = Customer::factory()->create(['cabang_id' => $this->owner->cabang_id]);
    expect(DataTransfer::headings('master.customers'))->toContain('code', 'cabang_id', 'cabang_nama');
    $row = DataTransfer::row('master.customers', $c->fresh(), DataTransfer::relations('master.customers'));
    expect($row)->toContain($c->code);
});

it('import customer: periksa dulu tanpa menyimpan, lalu proses membuat & memperbarui', function () {
    $existing = Customer::factory()->create(['cabang_id' => $this->owner->cabang_id, 'name' => 'Lama']);
    $cabang = $this->owner->cabang;
    $csv = "code,name,cabang_nama,address,phone,email,perusahaan,tipe,fax,nik_npwp,telephone\n"
        . "{$existing->code},Nama Baru,,,,,,,,,\n"
        . "IMP-001,Customer Import,{$cabang->nama},Jl. A,0811,a@b.test,PT A,PKP,-,123,0811\n";

    $this->actingAs($this->owner)->get(route('data-transfer.import', ['page' => 'master.customers']))->assertOk()->assertSee('Unduh template');
    $this->get(route('data-transfer.import-template', ['page' => 'master.customers']))->assertOk();

    $res = $this->post(route('data-transfer.import-check', ['page' => 'master.customers']), [
        'file' => UploadedFile::fake()->createWithContent('cust.csv', $csv),
    ])->assertOk()->assertSee('Proses import (1 baru, 1 diperbarui)');
    expect(Customer::where('code', 'IMP-001')->exists())->toBeFalse()
        ->and($existing->fresh()->name)->toBe('Lama');

    preg_match('/name="token" value="([^"]+)"/', $res->getContent(), $m);
    $this->post(route('data-transfer.import-store', ['page' => 'master.customers']), ['token' => $m[1]])
        ->assertRedirect(route('master.customers.index'));

    expect($existing->fresh()->name)->toBe('Nama Baru')
        ->and(Customer::where('code', 'IMP-001')->first()?->cabang_id)->toBe($cabang->id);
});

it('import dengan baris bermasalah tidak menyimpan apa pun dan menjelaskan solusinya', function () {
    $csv = "code,name,cabang_nama\nIMP-002,Tanpa Alamat,Cabang Tidak Ada\n,Tanpa Kode,\n";

    $this->actingAs($this->owner)->post(route('data-transfer.import-check', ['page' => 'master.customers']), [
        'file' => UploadedFile::fake()->createWithContent('bad.csv', $csv),
    ])->assertOk()
        ->assertSee('tidak ditemukan')
        ->assertSee('kolom kunci code kosong')
        ->assertDontSee('Proses import');

    expect(Customer::where('code', 'IMP-002')->exists())->toBeFalse();

    $this->post(route('data-transfer.import-store', ['page' => 'master.customers']), ['token' => '../../etc/passwd'])
        ->assertRedirect(route('data-transfer.import', ['page' => 'master.customers']));
});

it('halaman transaksi tidak bisa diimpor', function () {
    $this->actingAs($this->owner)->get(route('data-transfer.import', ['page' => 'penjualan.so']))->assertNotFound();
});

it('export data transaksi & stok diberi keterangan "data per tanggal", data master tidak', function () {
    $at = \Illuminate\Support\Carbon::parse('2026-12-16 14:30');

    expect(\App\Exports\PageDataExport::stampFor('gudang.stok', null, null, $at))
        ->toBe(DataTransfer::label('gudang.stok') . ' - data per 16/12/2026 14:30');
    expect(\App\Exports\PageDataExport::stampFor('penjualan.returns', '2026-12-01', '2026-12-15', $at))
        ->toEndWith('data per 16/12/2026 14:30 - Periode 01/12/2026 s/d 15/12/2026');
    expect(\App\Exports\PageDataExport::stampFor('penjualan.so', null, null, $at))->toEndWith('Semua tanggal');
    expect(\App\Exports\PageDataExport::stampFor('master.customers', null, null, $at))->toBeNull();

    $export = new \App\Exports\PageDataExport('gudang.stok', null, null, 'Stok - data per 16/12/2026 14:30');
    expect($export->headings()[0])->toBe(['Stok - data per 16/12/2026 14:30'])
        ->and($export->headings()[1])->toBe(DataTransfer::headings('gudang.stok'));
    expect((new \App\Exports\PageDataExport('master.customers'))->headings())->toBe(DataTransfer::headings('master.customers'));
});

it('DT-01 & DT-02: export penjualan.invoices memuat extra nilai_retur & total_bersih tanpa mengubah total bruto asli', function () {
    config(['sales.invoice_rounding_decimals' => 0]);
    [$so] = stkSaleOrder($this->ctx, 10);
    $inv = \App\Models\Invoice::withoutEvents(fn () => \App\Models\Invoice::create([
        'invoice_number' => 'INV-DT-0022',
        'from_model_type' => \App\Models\SuratJalan::class,
        'from_model_id' => 777,
        'sale_order_id' => $so->id,
        'customer_name' => $this->ctx['customer']->name,
        'invoice_date' => '2026-12-17',
        'due_date' => '2027-01-16',
        'status' => 'sent',
        'cabang_id' => $this->ctx['cabang']->id,
        'currency_id' => $this->ctx['idr']->id,
        'subtotal' => 166422,
        'dpp' => 166422,
        'tax' => 18307,
        'total' => 184729,
        'tipe_pajak' => 'Inklusif',
        'ppn_rate' => 11,
    ]));
    $item1 = \Illuminate\Support\Facades\DB::table('invoice_items')->insertGetId([
        'invoice_id' => $inv->id, 'product_id' => $this->ctx['product']->id, 'quantity' => 200, 'price' => 688, 'discount' => 7,
        'gross_amount' => 137600, 'discount_amount' => 9632, 'tax_rate' => 11, 'tax_amount' => 12682,
        'subtotal' => 115286, 'total' => 127968, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $cr = \App\Models\CustomerReturn::withoutEvents(fn () => \App\Models\CustomerReturn::forceCreate([
        'return_number' => 'CR-DT-0016',
        'invoice_id' => $inv->id,
        'customer_id' => $this->ctx['customer']->id,
        'cabang_id' => $this->ctx['cabang']->id,
        'warehouse_id' => $this->ctx['warehouse']->id,
        'return_date' => '2026-12-17',
        'reason' => 'Ganti ketebalan',
        'status' => \App\Models\CustomerReturn::STATUS_COMPLETED,
        'stock_restored_at' => '2026-12-17 14:38:10',
        'completed_at' => '2026-12-17 14:38:10',
    ]));
    \App\Models\CustomerReturnItem::withoutEvents(fn () => \App\Models\CustomerReturnItem::create([
        'customer_return_id' => $cr->id,
        'product_id' => $this->ctx['product']->id,
        'invoice_item_id' => $item1,
        'quantity' => 104,
        'problem_description' => 'Ganti ketebalan',
        'qc_result' => \App\Models\CustomerReturnItem::QC_RESULT_PASS,
        'decision' => \App\Models\CustomerReturnItem::DECISION_REPLACE,
    ]));
    $coa = \App\Models\ChartOfAccount::query()->firstOrCreate(
        ['code' => '4120.10'],
        ['name' => 'RETUR PENJUALAN', 'type' => 'Revenue']
    );
    \App\Models\JournalEntry::withoutEvents(fn () => \App\Models\JournalEntry::create([
        'coa_id' => $coa->id, 'date' => '2026-12-17', 'reference' => 'CR-DT-0016',
        'description' => 'Customer Return: CR-DT-0016 - Sales Return (DPP)',
        'debit' => 59949, 'credit' => 0, 'journal_type' => 'customer_return',
        'source_type' => \App\Models\CustomerReturn::class, 'source_id' => $cr->id, 'cabang_id' => $this->ctx['cabang']->id,
    ]));

    $headings = DataTransfer::headings('penjualan.invoices');
    expect($headings)->toContain('total', 'nilai_retur', 'total_bersih');

    $row = DataTransfer::row('penjualan.invoices', $inv->fresh(), DataTransfer::relations('penjualan.invoices'));
    $mapped = array_combine($headings, $row);
    expect((float) $mapped['total'])->toBe(184729.0)
        ->and((float) $mapped['nilai_retur'])->toBe(66544.0)
        ->and((float) $mapped['total_bersih'])->toBe(118185.0);

    // Pastikan export XLSX lewat controller benar-benar memuat kolom & nilai tersebut
    $raw = \Maatwebsite\Excel\Facades\Excel::raw(new \App\Exports\PageDataExport('penjualan.invoices', '2026-12-17', '2026-12-17', \App\Exports\PageDataExport::stampFor('penjualan.invoices', '2026-12-17', '2026-12-17', now())), \Maatwebsite\Excel\Excel::XLSX);
    $tmp = sys_get_temp_dir() . '/dt-inv-qa-' . uniqid() . '.xlsx';
    file_put_contents($tmp, $raw);
    try {
        $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp)->getActiveSheet()->toArray();
        // Baris 0 = stamp "data per tanggal", baris 1 = header kolom, baris 2 = data invoice
        $sheetMap = array_combine($rows[1], $rows[2]);
        expect((float) $sheetMap['total'])->toBe(184729.0)
            ->and((float) $sheetMap['nilai_retur'])->toBe(66544.0)
            ->and((float) $sheetMap['total_bersih'])->toBe(118185.0);
    } finally {
        @unlink($tmp);
    }
});
