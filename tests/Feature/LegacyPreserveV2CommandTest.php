<?php

use App\Models\Cabang;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SaleOrder;
use App\Models\StockMovement;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('menolak bersihkan cabang ketika ada transaksi non-legacy tanpa --pertahankan-v2 dan mempertahankannya saat --pertahankan-v2 dipakai', function () {
    $user = User::factory()->create();
    $cabang = Cabang::create(['kode' => 'DUTA', 'nama' => 'PT DUTA TUNGGAL', 'alamat' => '-']);
    $otherCabang = Cabang::create(['kode' => 'DTM', 'nama' => 'DAYA TEKNIK MEDIKA', 'alamat' => '-']);

    $whDuta = Warehouse::create(['kode' => 'DUTA-K12', 'name' => 'GUDANG DUTA-K12', 'cabang_id' => $cabang->id, 'location' => '-', 'status' => 1]);
    $whOther = Warehouse::create(['kode' => 'DTM', 'name' => 'DTM', 'cabang_id' => $otherCabang->id, 'location' => '-', 'status' => 1]);

    $cat = ProductCategory::create(['name' => 'Cat', 'kode' => 'CAT-1', 'kenaikan_harga' => 0]);
    $uom = UnitOfMeasure::create(['name' => 'PCS', 'abbreviation' => 'PCS']);
    $prod = Product::create([
        'sku' => 'SKU-TEST-1',
        'name' => 'Produk Tes',
        'product_category_id' => $cat->id,
        'uom_id' => $uom->id,
        'kode_merk' => '-',
        'cost_price' => 1000,
        'sell_price' => 1500,
    ]);
    $cust = Customer::create([
        'code' => 'CUST-1',
        'name' => 'Cust Tes',
        'address' => '-',
        'phone' => '-',
        'email' => '',
        'perusahaan' => 'Cust Tes',
        'tipe' => 'PRI',
        'fax' => '',
        'isSpecial' => 0,
        'tempo_kredit' => 0,
        'kredit_limit' => 0,
        'tipe_pembayaran' => 'Bebas',
        'nik_npwp' => '',
        'keterangan' => '',
        'telephone' => '-',
    ]);

    // Data V1 lama (inventory_cab) di DUTA dan di DTM
    SaleOrder::create([
        'so_number' => 'LEGACY-SO-CAB-00000001',
        'customer_id' => $cust->id,
        'cabang_id' => $cabang->id,
        'order_date' => now()->toDateString(),
        'status' => 'completed',
        'subtotal' => 1000,
        'total_amount' => 1000,
        'tipe_pengiriman' => 'Kirim Langsung',
        'legacy_source_name' => 'inventory_cab',
        'legacy_legacy_id' => 1,
    ]);
    $otherSo = SaleOrder::create([
        'so_number' => 'LEGACY-SO-CAB-00000002',
        'customer_id' => $cust->id,
        'cabang_id' => $otherCabang->id,
        'order_date' => now()->toDateString(),
        'status' => 'completed',
        'subtotal' => 1000,
        'total_amount' => 1000,
        'tipe_pengiriman' => 'Kirim Langsung',
        'legacy_source_name' => 'inventory_cab',
        'legacy_legacy_id' => 2,
    ]);

    // Data live V2 hari ini di DUTA
    $liveSo = SaleOrder::create([
        'so_number' => 'SO-00001',
        'customer_id' => $cust->id,
        'cabang_id' => $cabang->id,
        'order_date' => now()->toDateString(),
        'status' => 'approved',
        'subtotal' => 2000,
        'total_amount' => 2000,
        'tipe_pengiriman' => 'Kirim Langsung',
    ]);

    DB::table('stock_movements')->insert([
        [
            'product_id' => $prod->id,
            'warehouse_id' => $whDuta->id,
            'type' => 'adjustment_in',
            'quantity' => 50,
            'value' => 50000,
            'date' => now(),
            'notes' => 'Opening lama',
            'meta' => json_encode(['skip_stock_update' => true, 'legacy_opening' => 'inventory_cab']),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'product_id' => $prod->id,
            'warehouse_id' => $whDuta->id,
            'type' => 'adjustment_in',
            'quantity' => 22,
            'value' => 22000,
            'date' => now(),
            'notes' => 'Live ADJ hari ini',
            'meta' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    DB::table('inventory_stocks')->where('product_id', $prod->id)->where('warehouse_id', $whDuta->id)->update(['qty_available' => 72, 'qty_reserved' => 3]);
    DB::table('inventory_stocks')->where('product_id', $prod->id)->where('warehouse_id', $whOther->id)->update(['qty_available' => 10, 'qty_reserved' => 0]);

    // Produk kedua tanpa V2 movement/reservasi harus terhapus dari inventory_stocks DUTA
    $prodOnlyLegacy = Product::create([
        'sku' => 'SKU-TEST-OLD',
        'name' => 'Produk Lama',
        'product_category_id' => $cat->id,
        'uom_id' => $uom->id,
        'kode_merk' => '-',
        'cost_price' => 1000,
        'sell_price' => 1500,
    ]);
    DB::table('inventory_stocks')->where('product_id', $prodOnlyLegacy->id)->where('warehouse_id', $whDuta->id)->update(['qty_available' => 5, 'qty_reserved' => 0]);

    DB::table('stock_reservations')->insert([
        'sale_order_id' => $liveSo->id,
        'product_id' => $prod->id,
        'warehouse_id' => $whDuta->id,
        'quantity' => 3,
        'created_by' => $user->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // 1. Tanpa --pertahankan-v2 harus gagal
    $this->artisan('legacy:bersihkan-cabang-v1 DUTA --execute')
        ->assertFailed();

    // 2. Dengan --pertahankan-v2 hanya menghapus data V1 lama DUTA; data live V2 & DTM utuh
    $this->artisan('legacy:bersihkan-cabang-v1 DUTA --pertahankan-v2 --execute')
        ->assertSuccessful();

    expect(DB::table('sale_orders')->where('legacy_source_name', 'inventory_cab')->where('cabang_id', $cabang->id)->count())->toBe(0)
        ->and(DB::table('sale_orders')->where('id', $liveSo->id)->exists())->toBeTrue()
        ->and(DB::table('sale_orders')->where('id', $otherSo->id)->exists())->toBeTrue()
        ->and(DB::table('stock_movements')->where('warehouse_id', $whDuta->id)->where('meta->legacy_opening', 'inventory_cab')->count())->toBe(0)
        ->and(DB::table('stock_movements')->where('warehouse_id', $whDuta->id)->whereNull('meta->legacy_opening')->count())->toBe(1)
        ->and(DB::table('stock_reservations')->where('warehouse_id', $whDuta->id)->count())->toBe(1)
        ->and((float) DB::table('inventory_stocks')->where('product_id', $prod->id)->where('warehouse_id', $whDuta->id)->value('qty_reserved'))->toBe(3.0)
        ->and((float) DB::table('inventory_stocks')->where('product_id', $prod->id)->where('warehouse_id', $whDuta->id)->value('qty_available'))->toBe(72.0)
        ->and(DB::table('inventory_stocks')->where('product_id', $prodOnlyLegacy->id)->where('warehouse_id', $whDuta->id)->exists())->toBeFalse()
        ->and((float) DB::table('inventory_stocks')->where('product_id', $prod->id)->where('warehouse_id', $whOther->id)->value('qty_available'))->toBe(10.0);
});
