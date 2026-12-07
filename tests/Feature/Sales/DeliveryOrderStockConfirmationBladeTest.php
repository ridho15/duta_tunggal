<?php

/**
 * Prioritas 03 Nov 2026 butir 1: alur DO tidak lagi mentok di "Menunggu Konfirmasi Stok".
 * Konfirmasi stok (Blade) → Siap dicek → cek checker → Surat Jalan → Kirim, plus Checker Edit Qty.
 */

use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderLog;
use App\Models\SuratJalan;
use App\Models\User;
use App\Models\WarehouseConfirmation;
use App\Services\DeliveryOrderService;
use App\Services\SuratJalanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/** DO menunggu konfirmasi stok lengkap dengan WC-nya (seperti hasil DeliveryOrderController::store). */
function cnfWaitingDo(float $stock = 30, float $qty = 12): array
{
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], $stock);
    [$so, $item] = stkSaleOrder($ctx, 20);
    $do = stkDeliveryOrder($ctx, $so, $item, $qty);
    app(DeliveryOrderService::class)->createWarehouseConfirmationsForDeliveryOrder($do);

    $checker = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $checker->assignRole(Role::firstOrCreate(['name' => 'Checker', 'guard_name' => 'web']));

    return [$ctx, $do, $checker];
}

it('Konfirmasi Stok memindahkan DO ke approved dan DO muncul di antrean Gudang', function () {
    [$ctx, $do, $checker] = cnfWaitingDo();

    $this->actingAs($checker)->get(route('gudang.kiriman.index', ['warehouse_id' => $ctx['warehouse']->id]))
        ->assertOk()
        ->assertSee($do->do_number)
        ->assertSee('Konfirmasi stok');   // default tab = antrean yang berisi pekerjaan

    $this->actingAs($checker)->post(route('penjualan.do.confirmStock', $do->id))
        ->assertRedirect()->assertSessionHas('success');

    expect($do->fresh()->status)->toBe('approved')
        ->and(WarehouseConfirmation::where('confirmable_id', $do->id)->where('status', '!=', 'confirmed')->count())->toBe(0)
        ->and(DeliveryOrderLog::where('delivery_order_id', $do->id)->where('action', 'stock_confirmed')->count())->toBe(1);

    $this->get(route('gudang.kiriman.index', ['warehouse_id' => $ctx['warehouse']->id]))->assertSee('Mulai cek');
});

it('Konfirmasi Stok pada DO yang bukan menunggu ditolak dengan pesan, status tidak berubah', function () {
    [, $do, $checker] = cnfWaitingDo();
    $do->update(['status' => 'approved']);

    $this->actingAs($checker)->post(route('penjualan.do.confirmStock', $do->id))->assertSessionHas('error');
    expect($do->fresh()->status)->toBe('approved');
});

it('WC ditolak: konfirmasi stok dibatalkan seluruhnya (rollback) dengan pesan jelas', function () {
    [, $do, $checker] = cnfWaitingDo();
    WarehouseConfirmation::where('confirmable_id', $do->id)->update(['status' => 'rejected']);

    $this->actingAs($checker)->post(route('penjualan.do.confirmStock', $do->id))->assertSessionHas('error');
    expect($do->fresh()->status)->not->toBe('approved');
});

it('pengguna tanpa peran gudang tidak boleh konfirmasi stok maupun mengirim (403)', function () {
    [$ctx, $do] = cnfWaitingDo();
    $outsider = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);

    $this->actingAs($outsider)->post(route('penjualan.do.confirmStock', $do->id))->assertForbidden();
    $this->actingAs($outsider)->post(route('penjualan.do.send', $do->id))->assertForbidden();
    expect($do->fresh()->status)->toBe('request_stock');
});

it('user dengan centang Konfirmasi Stok DO (tanpa izin lama) bisa konfirmasi stok dari Siapkan & Kirim', function () {
    [$ctx, $do] = cnfWaitingDo();
    $role = Role::firstOrCreate(['name' => 'Gudang Cabang', 'guard_name' => 'web']);
    \App\Support\AccessManager::saveRoleKeys($role, ['gudang.kiriman.view', 'gudang.kiriman.confirm']);
    $role->revokePermissionTo('response delivery order');   // seperti peran yang centangnya disimpan sebelum izin lama dipetakan
    $gudang = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $gudang->assignRole($role);
    \App\Support\Access::flush();
    expect($gudang->fresh()->can('response delivery order'))->toBeFalse();

    $this->actingAs($gudang->fresh())->post(route('penjualan.do.confirmStock', $do->id))->assertRedirect()->assertSessionHas('success');
    expect($do->fresh()->status)->toBe('approved');
});

it('halaman checker menolak DO yang belum dikonfirmasi stoknya, dan submitCheck tidak melompati konfirmasi', function () {
    [$ctx, $do, $checker] = cnfWaitingDo();
    $itemId = $do->deliveryOrderItem()->value('id');

    $this->actingAs($checker)->get(route('gudang.kiriman.check', $do->id))->assertRedirect();
    $this->post(route('gudang.kiriman.submitCheck', $do->id), ['checked_items' => [(string) $itemId]])->assertSessionHas('error');
    expect($do->fresh()->status)->toBe('request_stock');
});

it('barang belum tercentang sebelum dicek, walau item DO berstatus confirmed', function () {
    [, $do, $checker] = cnfWaitingDo();
    app(DeliveryOrderService::class)->confirmStock($do);
    $do->deliveryOrderItem()->update(['status' => 'confirmed']);

    $html = $this->actingAs($checker)->get(route('gudang.kiriman.check', $do->id))
        ->assertOk()->assertSee('Ubah qty')->getContent();

    expect($html)->not->toMatch('/name="checked_items\[\]"\s+value="\d+"\s+checked/');

    // setelah dicek sungguhan, kotak itu tercentang
    $this->post(route('gudang.kiriman.submitCheck', $do->id), ['checked_items' => [(string) $do->deliveryOrderItem()->value('id')]]);
    expect($this->get(route('gudang.kiriman.check', $do->id))->getContent())->toMatch('/name="checked_items\[\]"\s+value="\d+"\s+checked/');
});

it('DO yang sudah dicek checker (confirmed) bisa dibuatkan Surat Jalan; request_stock ditolak', function () {
    [, $do] = cnfWaitingDo();
    $service = app(SuratJalanService::class);

    expect(fn () => $service->assertDeliveryOrdersUsable(collect([$do->fresh()])))->toThrow(ValidationException::class);

    $do->update(['status' => 'confirmed']);
    $service->assertDeliveryOrdersUsable(collect([$do->fresh()]));
    expect(true)->toBeTrue();
});

it('Kirim di halaman DO: butuh SJ terbit, lalu DO berstatus sent dan stok keluar', function () {
    [$ctx, $do, $checker] = cnfWaitingDo(stock: 30, qty: 12);
    app(DeliveryOrderService::class)->confirmStock($do);

    // tanpa SJ: ditolak (require_surat_jalan default true)
    $this->actingAs($checker)->post(route('penjualan.do.send', $do->id))->assertSessionHas('error');
    expect($do->fresh()->status)->toBe('approved');

    stkSchedule($ctx, $do);
    $this->actingAs($checker)->get(route('penjualan.do.show', $do->id))->assertSee('Kirim');
    $this->post(route('penjualan.do.send', $do->id))->assertSessionHas('success');

    expect($do->fresh()->status)->toBe('sent')
        ->and(DeliveryOrderLog::where('delivery_order_id', $do->id)->where('status', 'sent')->count())->toBe(1);
});

it('Checker Edit Qty: boleh turun + tercatat di log; naik ditolak; DO dengan SJ aktif ditolak', function () {
    [$ctx, $do, $checker] = cnfWaitingDo(stock: 30, qty: 12);
    app(DeliveryOrderService::class)->confirmStock($do);
    $itemId = $do->deliveryOrderItem()->value('id');

    // naik → ditolak
    $this->actingAs($checker)->post(route('gudang.kiriman.editQty', $do->id), ['quantities' => [$itemId => 15], 'notes' => 'uji'])
        ->assertSessionHas('error');
    expect((float) $do->deliveryOrderItem()->value('quantity'))->toBe(12.0);

    // tanpa alasan → validasi
    $this->post(route('gudang.kiriman.editQty', $do->id), ['quantities' => [$itemId => 8]])->assertSessionHasErrors('notes');

    // turun → tersimpan + log
    $this->post(route('gudang.kiriman.editQty', $do->id), ['quantities' => [$itemId => 8], 'notes' => 'Rak tinggal 8'])
        ->assertSessionHas('success');
    expect((float) $do->deliveryOrderItem()->value('quantity'))->toBe(8.0)
        ->and((float) $do->deliveryOrderItem()->first()->warehouseSources()->sum('quantity'))->toBe(8.0)   // sumber gudang ikut turun
        ->and(DeliveryOrderLog::where('delivery_order_id', $do->id)->where('action', 'quantity_updated_by_checker')->where('new_value', '8')->exists())->toBeTrue();

    // semua nol → ditolak
    $this->post(route('gudang.kiriman.editQty', $do->id), ['quantities' => [$itemId => 0], 'notes' => 'nol'])->assertSessionHas('error');
    expect((float) $do->deliveryOrderItem()->value('quantity'))->toBe(8.0);

    // SJ aktif → ditolak
    stkSchedule($ctx, $do);
    $this->post(route('gudang.kiriman.editQty', $do->id), ['quantities' => [$itemId => 5], 'notes' => 'telat'])->assertSessionHas('error');
    expect((float) $do->deliveryOrderItem()->value('quantity'))->toBe(8.0);
});

it('SJ gagal terbit karena COA produk kosong: pesan validasi (bukan 500), SJ tidak terbentuk, DO tetap', function () {
    [$ctx, $do, $checker] = cnfWaitingDo();
    app(DeliveryOrderService::class)->confirmStock($do);
    $do->update(['status' => 'confirmed']);

    // produk tanpa COA sendiri DAN akun bawaan pengaturan tidak ada
    $ctx['product']->forceFill(['inventory_coa_id' => null, 'goods_delivery_coa_id' => null])->save();
    \App\Models\ChartOfAccount::whereIn('code', ['1140.10', '1140.20'])->delete();
    $sjBefore = SuratJalan::count();

    $response = $this->actingAs($checker)->post(route('penjualan.sj.store'), [
        'delivery_order_ids' => [$do->id], 'issued_at' => now()->toDateString(), 'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE',
    ]);

    $response->assertSessionHasErrors('delivery_order_ids');
    expect(session('errors')->first('delivery_order_ids'))->toContain('Akun COA untuk produk')->toContain('1140.10')->toContain('1140.20')->not->toContain('u2713')
        ->and(SuratJalan::count())->toBe($sjBefore)
        ->and($do->fresh()->status)->toBe('confirmed');
});

it('DO yang dipecah ke 2 gudang: tiap DO bernomor dengan kode gudangnya sendiri (bukan kode gudang pertama + akhiran)', function () {
    $ctx = stkContext();
    $second = stkWarehouse($ctx, 'Gudang Kedua');
    stkSetStock($ctx['product'], $ctx['warehouse'], 30);
    stkSetStock($ctx['product'], $second, 30);
    [$so, $item] = stkSaleOrder($ctx, 10);

    $this->actingAs($ctx['user'])->post(route('penjualan.do.store'), [
        'sale_order_id' => $so->id,
        'items' => [['item_id' => $item->id, 'product_id' => $item->product_id, 'warehouses' => [$ctx['warehouse']->id => 6, $second->id => 4]]],
    ])->assertSessionHasNoErrors();

    $numbers = DeliveryOrder::whereHas('salesOrders', fn ($q) => $q->where('sale_orders.id', $so->id))->orderBy('warehouse_id')->pluck('do_number', 'warehouse_id');

    expect($numbers)->toHaveCount(2)
        ->and($numbers[$ctx['warehouse']->id])->toMatch('/^DO-'.preg_quote($ctx['warehouse']->kode, '/').'-\d{8}-\d{2}$/')
        ->and($numbers[$second->id])->toMatch('/^DO-'.preg_quote($second->kode, '/').'-\d{8}-\d{2}$/')
        ->and($numbers->unique())->toHaveCount(2);
});

it('bug 4 Des 2026: salinan Warehouse Staff yang dicentang Konfirmasi Stok DO benar-benar bisa konfirmasi (bukan 403)', function () {
    [$ctx, $do] = cnfWaitingDo();
    $role = Role::firstOrCreate(['name' => 'Warehouse Staff Uji', 'guard_name' => 'web']);
    $role->forceFill(['base_role' => 'Warehouse Staff'])->save();
    \App\Support\AccessManager::saveRoleKeys($role, ['gudang.kiriman.view', 'gudang.kiriman.confirm', 'penjualan.do.view']);
    $staff = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $staff->assignRole($role);

    $this->actingAs($staff)->post(route('penjualan.do.confirmStock', $do->id))->assertRedirect()->assertSessionHas('success');
    expect($do->fresh()->status)->toBe('approved');
});

it('migrasi perbaikan: peran gudang diberi izin, peran non-gudang dicabut centangnya, peran yang sudah bisa tetap', function () {
    $make = function (string $name, array $keys) {
        $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        \App\Support\AccessManager::saveRoleKeys($role, $keys);
        // kondisi sebelum perbaikan: centang tersimpan tanpa izin lama
        $role->revokePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('response delivery order'));

        return $role;
    };
    $keys = ['gudang.kiriman.view', 'gudang.kiriman.confirm', 'penjualan.do.view', 'penjualan.do.send'];
    $gudang = $make('Warehouse Staff', $keys);
    $sales = $make('Sales', $keys);
    $admin = $make('Admin', $keys);

    (require database_path('migrations/2026_12_04_100001_fix_do_confirm_stock_access.php'))->up();

    expect($gudang->fresh()->hasPermissionTo('response delivery order'))->toBeTrue()
        ->and(\App\Support\AccessManager::roleKeys($gudang->fresh()))->toContain('gudang.kiriman.confirm')
        ->and($sales->fresh()->hasPermissionTo('response delivery order'))->toBeFalse()
        ->and(\App\Support\AccessManager::roleKeys($sales->fresh()))->not->toContain('gudang.kiriman.confirm')->not->toContain('penjualan.do.send')
        ->and(\App\Support\AccessManager::roleKeys($sales->fresh()))->toContain('gudang.kiriman.view')
        ->and(\App\Support\AccessManager::roleKeys($admin->fresh()))->toContain('gudang.kiriman.confirm');
});

it('feedback tester #9: SO campuran (1 barang ada stok, 1 tanpa stok) tetap bisa dibuatkan DO untuk barang yang ada stoknya', function () {
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 30);
    $kosong = stkProduct($ctx);
    [$so, $item] = stkSaleOrder($ctx, 10);
    $itemKosong = \App\Models\SaleOrderItem::create(['sale_order_id' => $so->id, 'product_id' => $kosong->id, 'quantity' => 5, 'delivered_quantity' => 0,
        'unit_price' => 10000, 'discount' => 0, 'tax' => 0, 'tipe_pajak' => 'none', 'currency_id' => $ctx['idr']->id, 'warehouse_id' => $ctx['warehouse']->id]);

    $this->actingAs($ctx['user'])->get(route('penjualan.do.create', ['so_id' => $so->id]))->assertOk()
        ->assertSee('Tidak ada stok bebas di gudang cabang ini.');

    // form halaman: barang tanpa stok tidak punya kolom gudang sama sekali
    $this->post(route('penjualan.do.store'), [
        'sale_order_id' => $so->id,
        'items' => [
            ['item_id' => $item->id, 'product_id' => $item->product_id, 'warehouses' => [$ctx['warehouse']->id => 10]],
            ['item_id' => $itemKosong->id, 'product_id' => $kosong->id],
        ],
    ])->assertSessionHasNoErrors()->assertSessionHas('success');

    $do = DeliveryOrder::whereHas('salesOrders', fn ($q) => $q->where('sale_orders.id', $so->id))->firstOrFail();
    expect($do->deliveryOrderItem()->pluck('quantity', 'sale_order_item_id')->map(fn ($q) => (float) $q)->all())->toBe([$item->id => 10.0]);
});

it('feedback #sales: peran Sales (akses bawaan) bisa membuat SJ dari DO yang sudah dicek, lalu membuka SJ-nya', function () {
    [$ctx, $do] = cnfWaitingDo();
    app(DeliveryOrderService::class)->confirmStock($do);
    $do->update(['status' => 'confirmed']);
    $role = Role::firstOrCreate(['name' => 'Sales Umum Uji', 'guard_name' => 'web']);
    $role->forceFill(['base_role' => 'Sales'])->save();
    \App\Support\AccessManager::saveRoleKeys($role, \App\Support\AccessDefaults::keysFor(Role::firstOrCreate(['name' => 'Sales', 'guard_name' => 'web'])));
    $sales = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $sales->assignRole($role);

    $this->actingAs($sales)->get(route('penjualan.sj.create'))->assertOk()->assertSee($do->do_number);
    $res = $this->post(route('penjualan.sj.store'), [
        'delivery_order_ids' => [$do->id], 'issued_at' => now()->toDateString(), 'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE',
    ]);
    $res->assertSessionHasNoErrors()->assertRedirect();
    $this->get($res->headers->get('Location'))->assertOk();
});

it('feedback #sales: tombol Buat Surat Jalan di halaman SO ke form Buat SJ (bukan daftar SJ) dan baru muncul setelah DO dicek', function () {
    [$ctx, $do] = cnfWaitingDo();
    $role = Role::firstOrCreate(['name' => 'Sales Umum Uji', 'guard_name' => 'web']);
    $role->forceFill(['base_role' => 'Sales'])->save();
    \App\Support\AccessManager::saveRoleKeys($role, \App\Support\AccessDefaults::keysFor(Role::firstOrCreate(['name' => 'Sales', 'guard_name' => 'web'])));
    $sales = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $sales->assignRole($role);
    $so = $do->salesOrders()->first();
    \App\Models\SaleOrderItem::where('sale_order_id', $so->id)->update(['quantity' => 12]);   // sisa SO habis: langkah berikutnya = SJ

    $this->actingAs($sales)->get(route('penjualan.so.show', $so))->assertOk()
        ->assertSee('Tombol Buat Surat Jalan muncul setelah DO dicek')
        ->assertDontSee(route('penjualan.sj.index').'"', false);

    app(DeliveryOrderService::class)->confirmStock($do);
    $do->update(['status' => 'confirmed']);
    $this->get(route('penjualan.so.show', $so))->assertOk()
        ->assertSee(e(route('penjualan.sj.create', ['so_id' => $so->id, 'do_id' => $do->id])), false);
});

it('bug Sales Umum: centang Siapkan & Kirim (Lihat + Cek) yang disimpan Owner benar-benar berfungsi untuk peran non-gudang', function () {
    [$ctx, $do] = cnfWaitingDo();
    app(DeliveryOrderService::class)->confirmStock($do);
    $role = Role::firstOrCreate(['name' => 'Sales Umum Uji', 'guard_name' => 'web']);
    $role->forceFill(['base_role' => 'Sales'])->save();
    $sales = User::factory()->create(['cabang_id' => $ctx['cabang']->id, 'manage_type' => 'all']);
    $sales->assignRole($role);

    \App\Support\AccessManager::saveRoleKeys($role, ['penjualan.do.view', 'penjualan.so.view']);
    $this->actingAs($sales)->get(route('gudang.kiriman.check', $do->id))->assertForbidden();

    \App\Support\AccessManager::saveRoleKeys($role, ['penjualan.do.view', 'penjualan.so.view', 'gudang.kiriman.view', 'gudang.kiriman.process']);
    \App\Support\Access::flush();
    $this->actingAs($sales->fresh())->get(route('gudang.kiriman.index'))->assertOk();
    $this->get(route('gudang.kiriman.check', $do->id))->assertOk();
});

it('migrasi Siapkan & Kirim: peran non-gudang yang tercentang tapi dulu tidak bisa dicabut, peran gudang tetap', function () {
    $make = function (string $name, ?string $base) {
        $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        $role->forceFill(['base_role' => $base])->save();
        \App\Support\AccessManager::saveRoleKeys($role, ['penjualan.do.view', 'gudang.kiriman.view', 'gudang.kiriman.process']);

        return $role;
    };
    $sales = $make('Sales Mig Uji', 'Sales');
    $staff = $make('Staff Gudang Mig Uji', 'Warehouse Staff');

    (require database_path('migrations/2026_12_04_140001_fix_kiriman_checklist_access.php'))->up();

    expect(\App\Support\AccessManager::roleKeys($sales->fresh()))->toBe(['penjualan.do.view'])
        ->and(\App\Support\AccessManager::roleKeys($staff->fresh()))->toContain('gudang.kiriman.process');
});
