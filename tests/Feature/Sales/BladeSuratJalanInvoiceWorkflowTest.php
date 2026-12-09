<?php

namespace Tests\Feature\Sales;

use App\Models\Cabang;
use App\Models\ChartOfAccount;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\Driver;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Rak;
use App\Models\SaleOrder;
use App\Models\SaleOrderItem;
use App\Models\SuratJalan;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Warehouse;
use Spatie\Permission\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BladeSuratJalanInvoiceWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Cabang $cabang;
    protected Customer $customer;
    protected Product $product;
    protected Warehouse $warehouse;
    protected Rak $rak;
    protected Driver $driver;
    protected Vehicle $vehicle;
    protected Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();

        // InvoiceObserver menolak invoice tanpa akun Piutang Dagang & Penjualan
        foreach ([['1120', 'Piutang Dagang', 'Asset'], ['4000', 'Penjualan', 'Revenue']] as [$code, $name, $type]) {
            ChartOfAccount::firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_active' => true, 'opening_balance' => 0]);
        }

        $this->cabang = Cabang::withoutGlobalScopes()->first() ?? Cabang::create([
            'kode' => 'CBG-TEST',
            'nama' => 'Cabang Test',
            'status' => true,
        ]);

        $role = Role::firstOrCreate(['name' => 'Super Admin']);

        $this->user = User::withoutGlobalScopes()->first() ?? User::factory()->create([
            'cabang_id' => $this->cabang->id,
            'manage_type' => ['all'],
        ]);
        if (! $this->user->hasRole('Super Admin')) {
            $this->user->assignRole($role);
        }

        $this->warehouse = Warehouse::withoutGlobalScopes()->where('cabang_id', $this->cabang->id)->first()
            ?? Warehouse::withoutGlobalScopes()->first()
            ?? Warehouse::create([
                'name' => 'Gudang Utama Test',
                'kode' => 'GDG-TEST',
                'location' => 'Jakarta',
                'cabang_id' => $this->cabang->id,
                'status' => true,
            ]);

        $this->rak = Rak::withoutGlobalScopes()->where('warehouse_id', $this->warehouse->id)->first()
            ?? Rak::withoutGlobalScopes()->first()
            ?? Rak::create([
                'warehouse_id' => $this->warehouse->id,
                'name' => 'A-01',
                'code' => 'RAK-A-01',
            ]);

        $category = ProductCategory::withoutGlobalScopes()->first() ?? ProductCategory::create(['name' => 'General', 'kode' => 'GEN']);
        $uom = UnitOfMeasure::withoutGlobalScopes()->first() ?? UnitOfMeasure::create(['name' => 'PCS', 'abbreviation' => 'PCS']);

        $this->product = Product::withoutGlobalScopes()->where('cabang_id', $this->cabang->id)->first()
            ?? Product::withoutGlobalScopes()->first()
            ?? Product::create([
                'sku' => 'TEST-PROD-01',
                'name' => 'Test Product Fase 3',
                'sell_price' => 50000,
                'cost_price' => 30000,
                'product_category_id' => $category->id,
                'uom_id' => $uom->id,
                'is_active' => true,
                'cabang_id' => $this->cabang->id,
                'kode_merk' => 'MRK-TEST',
                'tipe_pajak' => 'Non Pajak',
                'pajak' => 0,
                'biaya' => 0,
                'item_value' => 30000,
                'jumlah_kelipatan_gudang_besar' => 1,
                'jumlah_jual_kategori_banyak' => 1,
            ]);

        $invCoa = ChartOfAccount::firstOrCreate(['code' => '1140.10'], [
            'name' => 'Persediaan Barang Dagangan',
            'type' => 'Asset',
            'is_active' => true,
        ]);
        $transitCoa = ChartOfAccount::firstOrCreate(['code' => '1140.20'], [
            'name' => 'Barang Terkirim',
            'type' => 'Asset',
            'is_active' => true,
        ]);
        $salesCoa = ChartOfAccount::firstOrCreate(['code' => '4100.10'], [
            'name' => 'Penjualan Produk',
            'type' => 'Revenue',
            'is_active' => true,
        ]);
        $cogsCoa = ChartOfAccount::firstOrCreate(['code' => '5100.10'], [
            'name' => 'HPP Barang Dagangan',
            'type' => 'Expense',
            'is_active' => true,
        ]);

        $this->currency = Currency::firstOrCreate(
            ['code' => 'IDR'],
            ['name' => 'Rupiah', 'symbol' => 'Rp', 'is_default' => true, 'exchange_rate' => 1]
        );

        $this->product->update([
            'inventory_coa_id' => $invCoa->id,
            'goods_delivery_coa_id' => $transitCoa->id,
            'sales_coa_id' => $salesCoa->id,
            'cogs_coa_id' => $cogsCoa->id,
        ]);

        InventoryStock::updateOrCreate(
            ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'rak_id' => null],
            ['qty_available' => 1000, 'qty_reserved' => 0]
        );
        InventoryStock::updateOrCreate(
            ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'rak_id' => $this->rak->id],
            ['qty_available' => 1000, 'qty_reserved' => 0]
        );

        $this->customer = Customer::withoutGlobalScopes()->where('cabang_id', $this->cabang->id)->first()
            ?? Customer::withoutGlobalScopes()->first()
            ?? Customer::create([
                'name' => 'PT Mitra Sejahtera Test',
                'perusahaan' => 'PT Mitra Sejahtera Test',
                'code' => 'CUST-TEST-01',
                'email' => 'testcustfase3@example.com',
                'phone' => '081299990001',
                'telephone' => '021-99990001',
                'fax' => '-',
                'address' => 'Jl. Industri No. 99 Jakarta',
                'tipe' => 'PKP',
                'tipe_pembayaran' => 'Kredit',
                'tempo_kredit' => 30,
                'kredit_limit' => 100000000,
                'isSpecial' => 0,
                'nik_npwp' => '01.234.567.8-901.000',
                'keterangan' => 'Customer test',
                'cabang_id' => $this->cabang->id,
            ]);

        $this->driver = Driver::withoutGlobalScopes()->first() ?? Driver::create([
            'name' => 'Driver UAT',
            'phone' => '0812340001',
            'cabang_id' => $this->cabang->id,
        ]);

        $this->vehicle = Vehicle::withoutGlobalScopes()->first() ?? Vehicle::create([
            'plate' => 'B 1111 UAT',
            'type' => 'Van GranMax',
            'capacity' => 1000,
            'cabang_id' => $this->cabang->id,
        ]);
    }

    public function test_surat_jalan_index_page_and_tabs(): void
    {
        $response = $this->actingAs($this->user)->get(route('penjualan.sj.index'));
        $response->assertStatus(200);
        $response->assertSee('Surat Jalan');
        $response->assertSee('Semua');
        $response->assertSee('Terbit');
        $response->assertSee('Dibatalkan');

        // Test tab terbit & search query
        $resTab = $this->actingAs($this->user)->get(route('penjualan.sj.index', ['tab' => 'terbit']));
        $resTab->assertStatus(200);

        $resSearch = $this->actingAs($this->user)->get(route('penjualan.sj.index', ['q' => 'SJ']));
        $resSearch->assertStatus(200);
    }

    public function test_surat_jalan_create_page(): void
    {
        $response = $this->actingAs($this->user)->get(route('penjualan.sj.create'));
        $response->assertStatus(200);
        $response->assertSee('Surat Jalan');
        $response->assertSee('Terbitkan Surat Jalan');
    }

    public function test_can_create_surat_jalan_and_dispatch(): void
    {
        // Setup SO
        $so = SaleOrder::create([
            'so_number' => 'SO-TEST-SJ-' . uniqid(),
            'customer_id' => $this->customer->id,
            'cabang_id' => $this->cabang->id,
            'order_date' => now(),
            'status' => 'approved',
            'approve_at' => now(),
            'approve_by' => $this->user->id,
            'created_by' => $this->user->id,
            'total_amount' => 100000,
        ]);

        $soItem = SaleOrderItem::create([
            'sale_order_id' => $so->id,
            'product_id' => $this->product->id,
            'quantity' => 2,
            'delivered_quantity' => 0,
            'unit_price' => 50000,
        ]);

        // Setup DO approved
        $do = DeliveryOrder::create([
            'do_number' => 'DO-TEST-SJ-' . uniqid(),
            'delivery_date' => now(),
            'warehouse_id' => $this->warehouse->id,
            'cabang_id' => $this->cabang->id,
            'status' => 'approved',
            'created_by' => $this->user->id,
        ]);
        $do->salesOrders()->sync([$so->id]);

        DeliveryOrderItem::create([
            'delivery_order_id' => $do->id,
            'product_id' => $this->product->id,
            'quantity' => 2,
            'sale_order_item_id' => $soItem->id,
        ]);

        // Post create SJ
        $payload = [
            'delivery_order_ids' => [$do->id],
            'issued_at' => now()->format('Y-m-d H:i:s'),
            'delivery_method' => 'internal',
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
            'cabang_id' => $this->cabang->id,
            'package_count' => 4,
            'package_note' => '2 Bundel, 2 Dus',
        ];
        $so->update(['customer_po_number' => 'PO/CTM/XI/2026/118']);

        $response = $this->actingAs($this->user)->post(route('penjualan.sj.store'), $payload);
        $response->assertStatus(302);
        $response->assertSessionHasNoErrors();

        $sj = SuratJalan::where('sj_number', 'not like', 'SJ-CANCEL%')->latest('id')->first();
        $this->assertNotNull($sj);
        $this->assertEquals(SuratJalan::STATUS_ISSUED, $sj->status);
        $response->assertRedirect(route('penjualan.sj.show', $sj));

        // Delivery Order status updated
        $do->refresh();
        $this->assertEquals('received', $do->status);

        // Format cetak Ko Handy: PO customer (dari SO) & jumlah paket (dari SJ) tercetak
        $this->assertSame(4, $sj->package_count);
        $doc = app(\App\Services\SuratJalanDocumentBuilder::class)->build($sj->fresh());
        $html = view('pdf.surat-jalan', ['doc' => $doc])->render();
        $this->assertStringContainsString('PO/CTM/XI/2026/118', $html);
        $this->assertStringContainsString('4 Koli', preg_replace('/\s+/', ' ', strip_tags($html)));
        $this->assertStringContainsString('2 Bundel, 2 Dus', $html);
        $this->actingAs($this->user)->get(route('penjualan.sj.show', $sj))->assertOk()->assertSee('4 Koli (2 Bundel, 2 Dus)');
    }

    public function test_user_tanpa_cabang_bisa_terbitkan_sj_cabang_ikut_do(): void
    {
        // Laporan 9 Des: Super Admin tanpa cabang → form mengirim cabang_id=1 yang tidak ada → "Pilihan cabang tidak valid".
        $admin = User::factory()->create(['cabang_id' => null, 'manage_type' => ['all']]);
        $admin->assignRole('Super Admin');
        $so = SaleOrder::create([
            'so_number' => 'SO-TEST-SJC-'.uniqid(), 'customer_id' => $this->customer->id, 'cabang_id' => $this->cabang->id,
            'order_date' => now(), 'status' => 'approved', 'approve_at' => now(), 'approve_by' => $this->user->id,
            'created_by' => $this->user->id, 'total_amount' => 100000,
        ]);
        $soItem = SaleOrderItem::create(['sale_order_id' => $so->id, 'product_id' => $this->product->id, 'quantity' => 2, 'delivered_quantity' => 0, 'unit_price' => 50000]);
        $do = DeliveryOrder::create([
            'do_number' => 'DO-TEST-SJC-'.uniqid(), 'delivery_date' => now(), 'warehouse_id' => $this->warehouse->id,
            'cabang_id' => $this->cabang->id, 'status' => 'approved', 'created_by' => $this->user->id,
        ]);
        $do->salesOrders()->sync([$so->id]);
        DeliveryOrderItem::create(['delivery_order_id' => $do->id, 'product_id' => $this->product->id, 'quantity' => 2, 'sale_order_item_id' => $soItem->id]);

        $this->actingAs($admin)->get(route('penjualan.sj.create'))->assertOk()->assertDontSee('name="cabang_id"', false);

        $this->actingAs($admin)->post(route('penjualan.sj.store'), [
            'delivery_order_ids' => [$do->id], 'issued_at' => now()->format('Y-m-d H:i:s'), 'delivery_method' => 'internal',
            'driver_id' => $this->driver->id, 'vehicle_id' => $this->vehicle->id,
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $sj = SuratJalan::whereHas('deliveryOrder', fn ($q) => $q->whereKey($do->id))->first();
        $this->assertNotNull($sj);
        $this->assertSame((int) $this->cabang->id, (int) $sj->cabang_id);
    }

    public function test_stok_gudang_kurang_saat_terbit_surat_jalan_tampil_sebagai_pesan_bukan_error_500(): void
    {
        $so = SaleOrder::create([
            'so_number' => 'SO-TEST-SJ-' . uniqid(), 'customer_id' => $this->customer->id, 'cabang_id' => $this->cabang->id,
            'order_date' => now(), 'status' => 'approved', 'approve_at' => now(), 'approve_by' => $this->user->id,
            'created_by' => $this->user->id, 'total_amount' => 100000,
        ]);
        $soItem = SaleOrderItem::create(['sale_order_id' => $so->id, 'product_id' => $this->product->id, 'quantity' => 2, 'delivered_quantity' => 0, 'unit_price' => 50000]);
        $do = DeliveryOrder::create([
            'do_number' => 'DO-TEST-SJ-' . uniqid(), 'delivery_date' => now(), 'warehouse_id' => $this->warehouse->id,
            'cabang_id' => $this->cabang->id, 'status' => 'approved', 'created_by' => $this->user->id,
        ]);
        $do->salesOrders()->sync([$so->id]);
        DeliveryOrderItem::create(['delivery_order_id' => $do->id, 'product_id' => $this->product->id, 'quantity' => 2, 'sale_order_item_id' => $soItem->id]);
        // Kasus DO-DUTA-S02-20261207-01: DO sudah dibuat, tetapi stok fisik gudangnya di V2 nol saat Surat Jalan diterbitkan.
        InventoryStock::where('product_id', $this->product->id)->where('warehouse_id', $this->warehouse->id)->update(['qty_available' => 0, 'qty_reserved' => 0]);
        $before = SuratJalan::count();

        $this->actingAs($this->user)->from(route('penjualan.sj.create'))->post(route('penjualan.sj.store'), [
            'delivery_order_ids' => [$do->id], 'issued_at' => now()->format('Y-m-d H:i:s'), 'delivery_method' => 'internal',
            'driver_id' => $this->driver->id, 'vehicle_id' => $this->vehicle->id, 'cabang_id' => $this->cabang->id,
        ])->assertRedirect(route('penjualan.sj.create'))->assertSessionHasErrors('delivery_order_ids');

        $this->assertStringContainsString('stok fisik tidak cukup', session('errors')->first('delivery_order_ids'));

        $this->assertSame($before, SuratJalan::count());
        $this->assertSame('approved', $do->fresh()->status);
    }

    public function test_surat_jalan_show_and_pdf_download(): void
    {
        $sj = SuratJalan::first() ?? SuratJalan::create([
            'sj_number' => 'SJ-TEST-PDF-' . uniqid(),
            'issued_at' => now(),
            'status' => SuratJalan::STATUS_ISSUED,
            'signed_by' => $this->user->id,
            'created_by' => $this->user->id,
            'cabang_id' => $this->cabang->id,
        ]);

        $resShow = $this->actingAs($this->user)->get(route('penjualan.sj.show', $sj));
        $resShow->assertStatus(200);
        $resShow->assertSee($sj->sj_number);

        $resPdf = $this->actingAs($this->user)->get(route('penjualan.sj.pdf', $sj));
        $resPdf->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $resPdf->headers->get('Content-Type'));
    }

    public function test_surat_jalan_cancel_workflow(): void
    {
        $sj = SuratJalan::create([
            'sj_number' => 'SJ-CANCEL-' . uniqid(),
            'issued_at' => now(),
            'status' => SuratJalan::STATUS_ISSUED,
            'signed_by' => $this->user->id,
            'created_by' => $this->user->id,
            'cabang_id' => $this->cabang->id,
        ]);

        $response = $this->actingAs($this->user)->post(route('penjualan.sj.cancel', $sj), [
            'cancel_reason' => 'Salah input tujuan kirim',
        ]);

        $response->assertSessionHasNoErrors();
        $sj->refresh();
        $this->assertEquals(SuratJalan::STATUS_CANCELLED, $sj->status);
        $this->assertEquals('Salah input tujuan kirim', $sj->cancel_reason);
    }

    public function test_gudang_kiriman_index_and_picking_list(): void
    {
        $resIndex = $this->actingAs($this->user)->get(route('gudang.kiriman.index'));
        $resIndex->assertStatus(200);
        $resIndex->assertSee('Siapkan & Kirim');
        $resIndex->assertSee('Cetak picking list');

        $resPick = $this->actingAs($this->user)->get(route('gudang.kiriman.pickingList'));
        $resPick->assertStatus(200);
        $resPick->assertSee('PICKING LIST GUDANG');
    }

    public function test_gudang_kiriman_checker_and_retur_screens(): void
    {
        // Setup SO & DO approved
        $so = SaleOrder::create([
            'so_number' => 'SO-TEST-CHK-' . uniqid(),
            'customer_id' => $this->customer->id,
            'cabang_id' => $this->cabang->id,
            'order_date' => now(),
            'status' => 'approved',
            'approve_at' => now(),
            'approve_by' => $this->user->id,
            'created_by' => $this->user->id,
            'total_amount' => 50000,
        ]);

        $do = DeliveryOrder::create([
            'do_number' => 'DO-TEST-CHK-' . uniqid(),
            'delivery_date' => now(),
            'warehouse_id' => $this->warehouse->id,
            'cabang_id' => $this->cabang->id,
            'status' => 'approved',
            'created_by' => $this->user->id,
        ]);
        $do->salesOrders()->sync([$so->id]);

        $resCheck = $this->actingAs($this->user)->get(route('gudang.kiriman.check', $do));
        $resCheck->assertStatus(200);
        $resCheck->assertSee($do->do_number);
        $resCheck->assertSee('Ada kurang / rusak');

        // Check retur screen
        $resRetur = $this->actingAs($this->user)->get(route('gudang.kiriman.retur', $do));
        $resRetur->assertStatus(200);
        $resRetur->assertSee($do->do_number);
        $resRetur->assertSee('Catat barang kurang / rusak');
    }

    public function test_sales_invoice_index_page_and_kpis(): void
    {
        $response = $this->actingAs($this->user)->get(route('penjualan.invoices.index'));
        $response->assertStatus(200);
        $response->assertSee('Invoice Penjualan');
        $response->assertSee('Piutang Belum Dibayar');
        $response->assertSee('Menunggu Pembayaran');
        $response->assertSee('Jatuh Tempo');

        // Tab filters
        $resTab1 = $this->actingAs($this->user)->get(route('penjualan.invoices.index', ['tab' => 'unpaid']));
        $resTab1->assertStatus(200);

        $resTab2 = $this->actingAs($this->user)->get(route('penjualan.invoices.index', ['tab' => 'paid']));
        $resTab2->assertStatus(200);
    }

    public function test_sales_invoice_create_and_store_workflow(): void
    {
        // 1. Setup SO & DO & SJ issued
        $so = SaleOrder::create([
            'so_number' => 'SO-TEST-INV-' . uniqid(),
            'customer_id' => $this->customer->id,
            'cabang_id' => $this->cabang->id,
            'order_date' => now(),
            'status' => 'approved',
            'approve_at' => now(),
            'approve_by' => $this->user->id,
            'created_by' => $this->user->id,
            'total_amount' => 100000,
        ]);

        $soItem = SaleOrderItem::create([
            'sale_order_id' => $so->id,
            'product_id' => $this->product->id,
            'quantity' => 2,
            'delivered_quantity' => 0,
            'unit_price' => 50000,
        ]);

        $do = DeliveryOrder::create([
            'do_number' => 'DO-TEST-INV-' . uniqid(),
            'delivery_date' => now(),
            'warehouse_id' => $this->warehouse->id,
            'cabang_id' => $this->cabang->id,
            'status' => 'received',
            'created_by' => $this->user->id,
        ]);
        $do->salesOrders()->sync([$so->id]);

        DeliveryOrderItem::create([
            'delivery_order_id' => $do->id,
            'product_id' => $this->product->id,
            'quantity' => 2,
            'sale_order_item_id' => $soItem->id,
        ]);

        $sj = (new SuratJalan())->forceFill([
            'id' => max((int) SaleOrder::max('id'), (int) SuratJalan::max('id')) + 500,
            'sj_number' => 'SJ-TEST-INV-' . uniqid(),
            'issued_at' => now(),
            'status' => SuratJalan::STATUS_ISSUED,
            'signed_by' => $this->user->id,
            'created_by' => $this->user->id,
            'cabang_id' => $this->cabang->id,
        ]);
        $sj->save();
        $sj->deliveryOrder()->sync([$do->id]);

        $resCreate = $this->actingAs($this->user)->get(route('penjualan.invoices.create', ['so_id' => $so->id]));
        $resCreate->assertStatus(200);
        $resCreate->assertSee('Buat Faktur Penjualan');

        $payload = [
            'surat_jalan_ids' => [$sj->id],
            'invoice_date' => now()->format('Y-m-d'),
            'due_date' => now()->addDays(30)->format('Y-m-d'),
            'cabang_id' => $this->cabang->id,
            'other_fee' => 15000,
        ];

        $response = $this->actingAs($this->user)->post(route('penjualan.invoices.store'), $payload);
        $response->assertSessionHasNoErrors();

        $inv = Invoice::latest('id')->first();
        $this->assertNotNull($inv);
        $response->assertRedirect(route('penjualan.invoices.show', $inv));

        // Faktur dari SJ: from_model_id = id SJ, jangan dibaca sebagai id SO. Pasang SO pengecoh ber-id sama dengan SJ.
        (new SaleOrder())->forceFill([
            'id' => $sj->id, 'so_number' => 'SO-DECOY-' . uniqid(), 'customer_id' => $this->customer->id,
            'cabang_id' => $this->cabang->id, 'order_date' => now(), 'status' => 'approved', 'created_by' => $this->user->id, 'total_amount' => 0,
        ])->save();
        $decoy = SaleOrder::findOrFail($sj->id);
        $this->actingAs($this->user)->get(route('penjualan.invoices.show', $inv))->assertOk()
            ->assertSee($so->so_number)->assertDontSee($decoy->so_number);
    }

    /** Ko Handy 29 Nov 2026: ongkir diinput di faktur, masuk DPP + PPN, dicatat ke akun penjualan barang (bukan beban). */
    public function test_ongkir_faktur_masuk_dpp_ppn_dan_akun_penjualan(): void
    {
        ChartOfAccount::firstOrCreate(['code' => '2120.06'], ['name' => 'PPN Keluaran', 'type' => 'Liability', 'is_active' => true]);
        $so = SaleOrder::create([
            'so_number' => 'SO-TEST-ONGKIR-' . uniqid(), 'customer_id' => $this->customer->id, 'cabang_id' => $this->cabang->id,
            'order_date' => now(), 'status' => 'approved', 'approve_at' => now(), 'approve_by' => $this->user->id,
            'created_by' => $this->user->id, 'total_amount' => 100000, 'shipping_cost' => 99000,
        ]);
        $soItem = SaleOrderItem::create([
            'sale_order_id' => $so->id, 'product_id' => $this->product->id, 'quantity' => 2, 'delivered_quantity' => 0,
            'unit_price' => 50000, 'tax' => 12, 'tipe_pajak' => 'Eksklusif',
        ]);
        $do = DeliveryOrder::create([
            'do_number' => 'DO-TEST-ONGKIR-' . uniqid(), 'delivery_date' => now(), 'warehouse_id' => $this->warehouse->id,
            'cabang_id' => $this->cabang->id, 'status' => 'received', 'created_by' => $this->user->id,
        ]);
        $do->salesOrders()->sync([$so->id]);
        DeliveryOrderItem::create(['delivery_order_id' => $do->id, 'product_id' => $this->product->id, 'quantity' => 2, 'sale_order_item_id' => $soItem->id]);
        $sj = SuratJalan::create([
            'sj_number' => 'SJ-TEST-ONGKIR-' . uniqid(), 'issued_at' => now(), 'status' => SuratJalan::STATUS_ISSUED,
            'signed_by' => $this->user->id, 'created_by' => $this->user->id, 'cabang_id' => $this->cabang->id,
        ]);
        $sj->deliveryOrder()->sync([$do->id]);

        $this->actingAs($this->user)->post(route('penjualan.invoices.store'), [
            'surat_jalan_ids' => [$sj->id], 'invoice_date' => now()->format('Y-m-d'), 'due_date' => now()->addDays(30)->format('Y-m-d'),
            'cabang_id' => $this->cabang->id, 'other_fee' => 20000,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $inv = Invoice::latest('id')->first();
        // DPP = barang 100.000 + ongkir 20.000 (ongkir SO 99.000 diabaikan: diinput di faktur)
        // PPN 12% × DPP Nilai Lain: barang 11.000 + ongkir 2.200
        $this->assertEqualsWithDelta(100000, (float) $inv->subtotal, 0.01);
        $this->assertEqualsWithDelta(120000, (float) $inv->dpp, 0.01);
        $this->assertEqualsWithDelta(20000, (float) $inv->shipping_dpp, 0.01);
        $this->assertEqualsWithDelta(2200, (float) $inv->shipping_tax, 0.01);
        $this->assertEqualsWithDelta(13200, (float) $inv->tax, 0.01);
        $this->assertEqualsWithDelta(133200, (float) $inv->total, 0.01);
        $this->assertSame(0, $inv->other_fee_total);
        $this->assertSame($so->id, (int) $inv->sale_order_id, 'faktur dari Surat Jalan tertaut ke SO-nya (untuk laporan penjualan)');

        $lines = \App\Models\JournalEntry::where('source_type', Invoice::class)->where('source_id', $inv->id)->where('journal_type', 'sales')->with('coa')->get();
        $by = fn (string $code, string $side) => (float) $lines->filter(fn ($l) => $l->coa?->code === $code)->sum($side);
        $this->assertEqualsWithDelta(120000, $by('4100.10', 'credit'), 0.01, 'ongkir ke akun penjualan barang');
        $this->assertEqualsWithDelta(13200, $by('2120.06', 'credit'), 0.01);
        $this->assertEqualsWithDelta(133200, $by('1120', 'debit'), 0.01, 'piutang = total faktur');
        $this->assertEqualsWithDelta((float) $lines->sum('debit'), (float) $lines->sum('credit'), 0.01);
        $this->assertFalse($lines->contains(fn ($l) => str_contains((string) $l->description, 'Biaya Pengiriman')));

        $this->actingAs($this->user)->get(route('penjualan.invoices.show', $inv))->assertOk()->assertSee('termasuk Ongkos Kirim');
        $this->actingAs($this->user)->get(route('penjualan.invoices.pdf', $inv))->assertOk();
        $html = view('pdf.sale-order-invoice', ['invoice' => $inv->fresh(['invoiceItem.product'])])->render();
        $this->assertStringContainsString('Ongkos Kirim', $html);
    }

    public function test_sales_invoice_show_and_pdf_download(): void
    {
        $so = SaleOrder::create([
            'so_number' => 'SO-TEST-PDF-' . uniqid(),
            'customer_id' => $this->customer->id,
            'cabang_id' => $this->cabang->id,
            'order_date' => now(),
            'status' => 'approved',
            'approve_at' => now(),
            'approve_by' => $this->user->id,
            'created_by' => $this->user->id,
            'total_amount' => 100000,
        ]);

        $inv = Invoice::first() ?? Invoice::create([
            'invoice_number' => 'INV-TEST-PDF-' . uniqid(),
            'from_model_type' => SaleOrder::class,
            'from_model_id' => $so->id,
            'currency_id' => $this->currency->id,
            'exchange_rate' => 1,
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'cabang_id' => $this->cabang->id,
            'customer_name' => $this->customer->name,
            'subtotal' => 100000,
            'dpp' => 100000,
            'tax' => 0,
            'total' => 100000,
            'status' => Invoice::STATUS_SENT,
        ]);

        $resShow = $this->actingAs($this->user)->get(route('penjualan.invoices.show', $inv));
        $resShow->assertStatus(200);
        $resShow->assertSee($inv->invoice_number);

        $resPdf = $this->actingAs($this->user)->get(route('penjualan.invoices.pdf', $inv));
        $resPdf->assertStatus(200);
        $this->assertStringContainsString('application/pdf', $resPdf->headers->get('Content-Type'));
    }

    /** Buat SJ terbit (belum difaktur) untuk satu customer; kembalikan [SO, SJ]. */
    private function issuedSjForCustomer(Customer $customer): array
    {
        $so = SaleOrder::create([
            'so_number' => 'SO-FLT-' . uniqid(), 'customer_id' => $customer->id, 'cabang_id' => $this->cabang->id,
            'order_date' => now(), 'status' => 'approved', 'created_by' => $this->user->id, 'total_amount' => 100000,
        ]);
        $soItem = SaleOrderItem::create(['sale_order_id' => $so->id, 'product_id' => $this->product->id, 'quantity' => 2, 'delivered_quantity' => 0, 'unit_price' => 50000]);
        $do = DeliveryOrder::create([
            'do_number' => 'DO-FLT-' . uniqid(), 'delivery_date' => now(), 'warehouse_id' => $this->warehouse->id,
            'cabang_id' => $this->cabang->id, 'status' => 'received', 'created_by' => $this->user->id,
        ]);
        $do->salesOrders()->sync([$so->id]);
        DeliveryOrderItem::create(['delivery_order_id' => $do->id, 'product_id' => $this->product->id, 'quantity' => 2, 'sale_order_item_id' => $soItem->id]);
        $sj = SuratJalan::create([
            'sj_number' => 'SJ-FLT-' . uniqid(), 'issued_at' => now(), 'status' => SuratJalan::STATUS_ISSUED,
            'signed_by' => $this->user->id, 'created_by' => $this->user->id, 'cabang_id' => $this->cabang->id,
        ]);
        $sj->deliveryOrder()->sync([$do->id]);

        return [$so, $sj];
    }

    /** Ko Handy 10 Nov: Sales Invoicing dapat difilter Nama Konsumen; saat dipilih, hanya SJ konsumen itu yang tampil. */
    public function test_sales_invoice_create_filter_by_customer(): void
    {
        $customerB = Customer::create([
            'name' => 'PT Konsumen Kedua Filter', 'perusahaan' => 'PT Konsumen Kedua Filter', 'code' => 'CUST-FLT-02',
            'email' => 'filter2@example.com', 'phone' => '081200000002', 'telephone' => '021-00000002', 'fax' => '-', 'address' => 'Jl. Filter No. 2', 'nik_npwp' => '02', 'keterangan' => '-', 'isSpecial' => 0,
            'tipe' => 'PKP', 'tipe_pembayaran' => 'Kredit', 'cabang_id' => $this->cabang->id,
        ]);

        [$soA, $sjA] = $this->issuedSjForCustomer($this->customer);
        [$soB, $sjB] = $this->issuedSjForCustomer($customerB);

        // Tanpa filter: kedua SJ tampil, dan kedua nama konsumen ada di dropdown filter.
        $all = $this->actingAs($this->user)->get(route('penjualan.invoices.create'))->assertStatus(200);
        $all->assertSee($sjA->sj_number)->assertSee($sjB->sj_number)
            ->assertSee($this->customer->name)->assertSee($customerB->name);

        // Filter konsumen B: hanya SJ milik B yang tampil.
        $filtered = $this->actingAs($this->user)->get(route('penjualan.invoices.create', ['customer_id' => $customerB->id]))->assertStatus(200);
        $filtered->assertSee($sjB->sj_number)->assertDontSee($sjA->sj_number);
    }

    public function test_user_tanpa_cabang_bisa_terbitkan_invoice_cabang_ikut_sj(): void
    {
        ChartOfAccount::firstOrCreate(['code' => '2120.06'], ['name' => 'PPN Keluaran', 'type' => 'Liability', 'is_active' => true]);

        $cabangLain = Cabang::create([
            'kode' => 'CBG-INV-LAIN',
            'nama' => 'Cabang Invoice Lain',
            'alamat' => 'Jl. Cabang Lain No. 2',
            'status' => true,
        ]);
        $gudangLain = Warehouse::create([
            'name' => 'Gudang Invoice Lain',
            'kode' => 'GDG-INV-LAIN',
            'location' => 'Surabaya',
            'cabang_id' => $cabangLain->id,
            'status' => true,
        ]);
        InventoryStock::updateOrCreate(
            ['product_id' => $this->product->id, 'warehouse_id' => $gudangLain->id, 'rak_id' => null],
            ['qty_available' => 100, 'qty_reserved' => 0]
        );

        $so = SaleOrder::create([
            'so_number' => 'SO-NOCAB-INV-' . uniqid(),
            'customer_id' => $this->customer->id,
            'cabang_id' => $cabangLain->id,
            'order_date' => now(),
            'status' => 'approved',
            'approve_at' => now(),
            'approve_by' => $this->user->id,
            'created_by' => $this->user->id,
            'total_amount' => 100000,
        ]);
        $soItem = SaleOrderItem::create([
            'sale_order_id' => $so->id,
            'product_id' => $this->product->id,
            'quantity' => 2,
            'delivered_quantity' => 0,
            'unit_price' => 50000,
        ]);
        $do = DeliveryOrder::create([
            'do_number' => 'DO-NOCAB-INV-' . uniqid(),
            'delivery_date' => now(),
            'warehouse_id' => $gudangLain->id,
            'cabang_id' => $cabangLain->id,
            'status' => 'received',
            'created_by' => $this->user->id,
        ]);
        $do->salesOrders()->sync([$so->id]);
        DeliveryOrderItem::create([
            'delivery_order_id' => $do->id,
            'product_id' => $this->product->id,
            'quantity' => 2,
            'sale_order_item_id' => $soItem->id,
        ]);
        $sj = SuratJalan::create([
            'sj_number' => 'SJ-NOCAB-INV-' . uniqid(),
            'issued_at' => now(),
            'status' => SuratJalan::STATUS_ISSUED,
            'signed_by' => $this->user->id,
            'created_by' => $this->user->id,
            'cabang_id' => $cabangLain->id,
        ]);
        $sj->deliveryOrder()->sync([$do->id]);

        $userTanpaCabang = User::factory()->create([
            'cabang_id' => null,
            'manage_type' => ['all'],
        ]);
        $userTanpaCabang->assignRole('Super Admin');

        // Form create tidak mengirim <input type="hidden" name="cabang_id">
        $this->actingAs($userTanpaCabang)
            ->get(route('penjualan.invoices.create', ['so_id' => $so->id]))
            ->assertOk()
            ->assertDontSee('name="cabang_id"');

        // Store tanpa cabang_id di payload mewarisi cabang_id milik Surat Jalan (bukan ?? 1)
        $res = $this->actingAs($userTanpaCabang)->post(route('penjualan.invoices.store'), [
            'surat_jalan_ids' => [$sj->id],
            'invoice_date' => now()->format('Y-m-d'),
            'due_date' => now()->addDays(30)->format('Y-m-d'),
        ]);
        $res->assertSessionHasNoErrors();

        $inv = Invoice::latest('id')->first();
        $this->assertNotNull($inv);
        $this->assertSame((int) $cabangLain->id, (int) $inv->cabang_id);
        $this->assertSame((int) $cabangLain->id, (int) $inv->accountReceivable?->cabang_id);

        // Kontrol negatif: bila SJ dan user sama-sama tidak punya cabang_id, tolak bersih dengan pesan validasi (bukan 500)
        $sjTanpaCabang = SuratJalan::create([
            'sj_number' => 'SJ-ORPHAN-CAB-' . uniqid(),
            'issued_at' => now(),
            'status' => SuratJalan::STATUS_ISSUED,
            'signed_by' => $this->user->id,
            'created_by' => $this->user->id,
            'cabang_id' => null,
        ]);
        $sjTanpaCabang->deliveryOrder()->sync([$do->id]);
        $countBefore = Invoice::count();

        $this->actingAs($userTanpaCabang)
            ->from(route('penjualan.invoices.create'))
            ->post(route('penjualan.invoices.store'), [
                'surat_jalan_ids' => [$sjTanpaCabang->id],
                'invoice_date' => now()->format('Y-m-d'),
                'due_date' => now()->addDays(30)->format('Y-m-d'),
            ])
            ->assertRedirect(route('penjualan.invoices.create'))
            ->assertSessionHasErrors('surat_jalan_ids');

        $this->assertStringContainsString('Cabang faktur tidak bisa ditentukan', session('errors')->first('surat_jalan_ids'));

        $this->assertSame($countBefore, Invoice::count());
    }
}
