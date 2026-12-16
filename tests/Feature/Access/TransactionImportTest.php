<?php

/**
 * Ko Handy 16 Des 2026: import Excel halaman transaksi membuat dokumen BARU berstatus Draft lewat aksi simpan form.
 */

use App\Models\Quotation;
use App\Models\SaleOrder;
use App\Models\User;
use App\Support\Access;
use App\Support\TransactionImport;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->ctx = stkContext();
    $this->owner = $this->ctx['user'];
    $this->owner->syncRoles([Role::findByName('Owner')]);
    $this->ctx['customer']->update(['code' => 'CUST-IMP']);
    Access::flush();
});

function tiFile(string $page, array $rows): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'ti') . '.xlsx';
    $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $book->getActiveSheet()->fromArray(array_merge([TransactionImport::definition($page)['columns']], $rows));
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);

    return new UploadedFile($path, 'import.xlsx', null, null, true);
}

it('import Penawaran: tiap No. Ref menjadi satu penawaran Draft dengan barangnya', function () {
    $sku = $this->ctx['product']->sku;
    $before = Quotation::count();

    $this->actingAs($this->owner)->post(route('data-transfer.import-doc-store', 'penjualan.quotations'), ['file' => tiFile('penjualan.quotations', [
        ['A', 'CUST-IMP', '16/12/2026', '', 30, 'Jl. Satu', 'catatan A', $sku, 2, 12000, 0, 'Inklusif', '', '', ''],
        ['A', '', '', '', '', '', '', $sku, 3, 12500, 5, '', 'warna merah', '', ''],
        ['B', 'CUST-IMP', '17/12/2026', '', '', '', '', $sku, 1, 15000, 0, 'None', '', '', 'IDR'],
    ])])->assertSessionHas('success');

    expect(Quotation::count())->toBe($before + 2);
    $a = Quotation::where('notes', 'like', '%No. Ref A]%')->first();
    expect($a->status)->toBe(Quotation::STATUS_DRAFT)
        ->and($a->quotationItem()->count())->toBe(2)
        ->and((float) $a->quotationItem()->where('quantity', 3)->value('unit_price'))->toBe(12500.0)
        ->and($a->date->format('Y-m-d'))->toBe('2026-12-16');
    expect(session('import_created'))->toHaveCount(2);
});

it('import SO membuat SO Draft lewat aksi simpan SO', function () {
    $before = SaleOrder::count();

    $this->actingAs($this->owner)->post(route('data-transfer.import-doc-store', 'penjualan.so'), ['file' => tiFile('penjualan.so', [
        ['S1', 'CUST-IMP', '16/12/2026', '', 'Ambil Sendiri', '', 'PO-77', 30, 0, 'Eksklusif', '', $this->ctx['product']->sku, 4, 11000, 0, '', ''],
    ])])->assertSessionHas('success');

    $so = SaleOrder::latest('id')->first();
    expect(SaleOrder::count())->toBe($before + 1)
        ->and($so->status)->toBe('draft')
        ->and($so->tipe_pengiriman)->toBe('Ambil Sendiri')
        ->and($so->customer_po_number)->toBe('PO-77')
        ->and($so->saleOrderItem()->count())->toBe(1);
});

it('satu dokumen salah: seluruh file dibatalkan dan barisnya ditunjukkan', function () {
    $sku = $this->ctx['product']->sku;
    $before = Quotation::count();

    $this->actingAs($this->owner)->post(route('data-transfer.import-doc-store', 'penjualan.quotations'), ['file' => tiFile('penjualan.quotations', [
        ['A', 'CUST-IMP', '16/12/2026', '', '', '', '', $sku, 2, 12000, 0, '', '', '', ''],
        ['B', 'TIDAK-ADA', '31/02/2026', '', '', '', '', 'SKU-ASING', 0, 'abc', 0, 'pajak?', '', '', ''],
    ])])->assertSessionHas('error');

    expect(Quotation::count())->toBe($before);
    $errors = implode(' ', session('import_errors'));
    expect($errors)->toContain('TIDAK-ADA')->toContain('Tanggal')->toContain('SKU-ASING')->toContain('Tipe Pajak');
});

it('harga di bawah batas pada SO ditolak seperti di form, tidak ada SO terbuat', function () {
    $before = SaleOrder::count();

    $this->actingAs($this->owner)->post(route('data-transfer.import-doc-store', 'penjualan.so'), ['file' => tiFile('penjualan.so', [
        ['S1', 'CUST-IMP', '16/12/2026', '', '', '', '', '', '', 'None', '', $this->ctx['product']->sku, 1, 10000, 0, '', ''],
        ['S2', 'CUST-IMP', '16/12/2026', '', '', '', '', '', '', 'None', '', $this->ctx['product']->sku, 1, 1, 0, '', ''],
    ])])->assertSessionHas('error');

    expect(SaleOrder::count())->toBe($before);
    expect(implode(' ', session('import_errors')))->toContain('No. Ref S2');
});

function tiUser(string $roleName, array $keys, array $legacy = []): User
{
    $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
    foreach (array_merge([Access::CONFIGURED], array_map(fn ($k) => Access::PREFIX . $k, $keys), $legacy) as $perm) {
        $role->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
    }
    $user = User::factory()->create(['cabang_id' => test()->ctx['cabang']->id, 'manage_type' => []]);
    $user->assignRole($role);
    Access::flush();

    return $user;
}

it('tanpa centang Import ditolak; tombol import dokumen hanya untuk yang boleh', function () {
    $quote = ['penjualan.quotations.view', 'penjualan.quotations.create'];

    $noImport = tiUser('Sales Tanpa Import', $quote);
    $this->actingAs($noImport)->get(route('data-transfer.import-doc', 'penjualan.quotations'))->assertForbidden();

    $user = tiUser('Sales Dengan Import', array_merge($quote, ['data.transfer.import']), ['view any quotation', 'view quotation', 'create quotation']);
    $this->actingAs($user)->get(route('data-transfer.import-doc', 'penjualan.quotations'))->assertOk()->assertSee('Unduh template');
    $this->actingAs($user)->get(route('penjualan.quotations.index'))->assertOk()->assertSee('Import Excel (dokumen baru)');
    // Tidak boleh membuat SO: import SO ditolak walau centang Import ada.
    $this->actingAs($user)->get(route('data-transfer.import-doc', 'penjualan.so'))->assertForbidden();
});

it('template berisi judul kolom dan satu baris contoh', function () {
    $res = $this->actingAs($this->owner)->get(route('data-transfer.import-doc-template', 'penjualan.so'))->assertOk();
    $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($res->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray();
    expect($rows[0])->toBe(TransactionImport::definition('penjualan.so')['columns'])->and($rows)->toHaveCount(2);
});
