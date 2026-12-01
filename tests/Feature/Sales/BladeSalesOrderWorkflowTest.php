<?php

namespace Tests\Feature\Sales;

use App\Models\Cabang;
use App\Models\Customer;
use App\Models\Currency;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Rak;
use App\Models\SaleOrder;
use App\Models\SaleOrderItem;
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BladeSalesOrderWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Cabang $cabang;
    protected Customer $customer;
    protected Product $product1;
    protected Product $product2;
    protected Warehouse $warehouse1;
    protected Warehouse $warehouse2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cabang = Cabang::first() ?? Cabang::create([
            'kode' => 'CBG-TEST',
            'nama' => 'Cabang Test',
            'status' => true,
        ]);

        $role = Role::firstOrCreate(['name' => 'Sales Manager']);
        $permissions = [
            'view any sales order',
            'view sales order',
            'create sales order',
            'update sales order',
            'response sales order',
        ];
        foreach ($permissions as $p) {
            $perm = Permission::firstOrCreate(['name' => $p]);
            $role->givePermissionTo($perm);
        }

        $this->user = User::first() ?? User::factory()->create([
            'cabang_id' => $this->cabang->id,
            'manage_type' => ['all'],
        ]);
        $this->user->assignRole($role);

        $category = ProductCategory::first() ?? ProductCategory::create(['name' => 'Umum', 'kode' => 'CAT-01']);
        $supplier = Supplier::first() ?? Supplier::factory()->create(['cabang_id' => $this->cabang->id]);
        $uom = UnitOfMeasure::first() ?? UnitOfMeasure::create(['name' => 'Pieces', 'abbreviation' => 'PCS']);

        $this->customer = Customer::where('code', 'CUST-DTM')->first() ?? Customer::factory()->create([
            'code' => 'CUST-DTM',
            'name' => 'DAYA TEKNIK MEDIKA',
            'cabang_id' => $this->cabang->id,
            'kredit_limit' => 50000000,
            'tipe_pembayaran' => 'Kredit',
        ]);

        $this->warehouse1 = Warehouse::where('name', 'KENARI 11 LT 4')->first() ?? Warehouse::factory()->create([
            'name' => 'KENARI 11 LT 4',
            'kode' => 'WH-01',
            'cabang_id' => $this->cabang->id,
            'location' => 'Lt 4',
        ]);
        $this->warehouse2 = Warehouse::where('name', 'DUTA-K01.2')->first() ?? Warehouse::factory()->create([
            'name' => 'DUTA-K01.2',
            'kode' => 'WH-02',
            'cabang_id' => $this->cabang->id,
            'location' => 'K01.2',
        ]);

        $this->product1 = Product::where('sku', 'ETBG000016')->first() ?? Product::create([
            'sku' => 'ETBG000016',
            'name' => "COPPER ELBO 5/8''",
            'sell_price' => 7000,
            'cost_price' => 5000,
            'harga_batas' => 5667,
            'product_category_id' => $category->id,
            'supplier_id' => $supplier->id,
            'uom_id' => $uom->id,
            'is_active' => true,
            'cabang_id' => $this->cabang->id,
            'kode_merk' => 'MRK-01',
            'tipe_pajak' => 'Non Pajak',
            'pajak' => 0,
            'biaya' => 0,
            'item_value' => 5000,
            'jumlah_kelipatan_gudang_besar' => 1,
            'jumlah_jual_kategori_banyak' => 1,
        ]);
    }

    public function test_user_can_view_sales_order_list()
    {
        $response = $this->actingAs($this->user)->get(route('penjualan.so.index'));

        $response->assertStatus(200);
        $response->assertSee('Pesanan Penjualan');
        $response->assertSee('Perlu tindakan');
        $response->assertSee('Buat SO');
    }

    public function test_user_can_view_create_sales_order_form()
    {
        $response = $this->actingAs($this->user)->get(route('penjualan.so.create'));

        $response->assertStatus(200);
        $response->assertSee('Buat Pesanan Penjualan');
        $response->assertSee('Customer & Pengiriman', false);
        $response->assertSee('Barang');
        $response->assertSee('Simpan & Ajukan Approve', false);
        // Ongkir diinput di Sales Invoice, bukan di SO (Ko Handy 29 Nov 2026)
        $response->assertDontSee('name="shipping_cost"', false);
        $response->assertDontSee('summaryOngkir', false);
    }

    public function test_user_can_store_sales_order_as_draft()
    {
        $currency = Currency::where('code', 'IDR')->first() ?? Currency::create([
            'code' => 'IDR',
            'name' => 'Rupiah',
            'symbol' => 'Rp',
            'to_rupiah' => 1,
        ]);

        $payload = [
            'customer_id' => $this->customer->id,
            'cabang_id' => $this->cabang->id,
            'order_date' => now()->format('Y-m-d'),
            'tipe_pengiriman' => 'Kirim Langsung',
            'currency_id' => $currency->id,
            'shipping_cost' => 10000,
            'customer_po_number' => ' PO/CTM/XI/2026/118 ',
            'action' => 'draft',
            'items' => [
                [
                    'product_id' => $this->product1->id,
                    'quantity' => 5,
                    'unit_price' => 7000,
                    'discount' => 0,
                    'tax_type' => 'None',
                ],
            ],
        ];

        $response = $this->actingAs($this->user)->post(route('penjualan.so.store'), $payload);

        $response->assertRedirect();
        $this->assertDatabaseHas('sale_orders', [
            'customer_id' => $this->customer->id,
            'status' => 'draft',
            'shipping_cost' => 10000,
            'customer_po_number' => 'PO/CTM/XI/2026/118',
        ]);
    }

    /** SO approved dengan satu item; dibuat bila belum ada, agar tes tidak bergantung pada data sisa/dev. */
    protected function ensureApprovedSalesOrder(): SaleOrder
    {
        $so = SaleOrder::where('status', 'approved')->first();
        if ($so) {
            return $so;
        }

        $currency = Currency::where('code', 'IDR')->first() ?? Currency::create([
            'code' => 'IDR',
            'name' => 'Rupiah',
            'symbol' => 'Rp',
            'to_rupiah' => 1,
        ]);
        $so = SaleOrder::create([
            'so_number' => 'SO-TEST-APPROVED-' . uniqid(),
            'customer_id' => $this->customer->id,
            'cabang_id' => $this->cabang->id,
            'order_date' => now()->format('Y-m-d'),
            'status' => 'approved',
            'payment_type' => 'Kredit',
            'currency_id' => $currency->id,
            'created_by' => $this->user->id,
            'subtotal' => 35000,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'total_amount' => 35000,
        ]);
        SaleOrderItem::create([
            'sale_order_id' => $so->id,
            'product_id' => $this->product1->id,
            'quantity' => 5,
            'unit_price' => 7000,
            'discount' => 0,
            'tax_type' => 'None',
        ]);

        return $so;
    }

    public function test_user_can_view_sales_order_detail()
    {
        $so = $this->ensureApprovedSalesOrder();

        $response = $this->actingAs($this->user)->get(route('penjualan.so.show', $so->id));

        $response->assertStatus(200);
        $response->assertSee($so->so_number);
        $response->assertSee('SO dibuat');
        $response->assertSee('Barang yang Dipesan');
    }

    public function test_user_can_view_do_create_page()
    {
        $so = $this->ensureApprovedSalesOrder();

        $response = $this->actingAs($this->user)->get(route('penjualan.do.create', ['so_id' => $so->id]));

        $response->assertStatus(200);
        $response->assertSee('Buat Perintah Kirim');
        $response->assertSee($so->so_number);
    }

    public function test_create_form_does_not_ship_customer_master_in_page_payload()
    {
        Customer::factory()->create(['name' => 'PT Tidak Boleh Muncul Di Payload', 'cabang_id' => $this->cabang->id]);

        $response = $this->actingAs($this->user)->get(route('penjualan.so.create'));

        $response->assertOk();
        $response->assertDontSee('PT Tidak Boleh Muncul Di Payload');
        $response->assertSee('penjualan\/customers\/search', false); // URL ada di config komponen (JSON meng-escape garis miring)
    }

    public function test_create_form_prefills_only_the_old_customer()
    {
        $other = Customer::factory()->create(['name' => 'PT Customer Lama Terpilih', 'cabang_id' => $this->cabang->id]);

        $response = $this->actingAs($this->user)->withSession(['_old_input' => ['customer_id' => $other->id]])
            ->get(route('penjualan.so.create'));

        $response->assertSee('PT Customer Lama Terpilih');
        $response->assertDontSee('DAYA TEKNIK MEDIKA');
    }

    public function test_customer_search_returns_option_and_credit_data()
    {
        $this->customer->update(['kredit_limit' => 12345678, 'tempo_kredit' => 30]);

        $json = $this->actingAs($this->user)->getJson(route('penjualan.customers.search', ['q' => 'daya teknik']))
            ->assertOk()->json();

        $row = collect($json['results'])->firstWhere('id', $this->customer->id);
        $this->assertNotNull($row);
        $this->assertSame('DAYA TEKNIK MEDIKA (CUST-DTM)', $row['label']);
        $this->assertEquals(12345678.0, $row['data']['limit']);
        $this->assertSame(30, $row['data']['tempo']);
        $this->assertArrayHasKey('deposit', $row['data']);

        $byCode = $this->actingAs($this->user)->getJson(route('penjualan.customers.search', ['q' => 'CUST-DTM']))->json('results');
        $this->assertContains($this->customer->id, collect($byCode)->pluck('id')->all());
    }

    public function test_customer_search_rejects_short_query_and_hides_merged_customers()
    {
        $this->actingAs($this->user)->getJson(route('penjualan.customers.search', ['q' => 'a']))->assertStatus(422);

        $merged = Customer::factory()->create(['name' => 'PT Sudah Digabung Xyz', 'cabang_id' => $this->cabang->id, 'merged_into' => $this->customer->id]);

        $ids = collect($this->actingAs($this->user)->getJson(route('penjualan.customers.search', ['q' => 'Sudah Digabung']))->json('results'))->pluck('id');
        $this->assertNotContains($merged->id, $ids->all());
    }

    public function test_sales_report_does_not_ship_customer_master_but_keeps_filtered_customer(): void
    {
        $other = Customer::factory()->create(['name' => 'PT Filter Laporan Penjualan', 'cabang_id' => $this->cabang->id]);

        $plain = $this->actingAs($this->user)->get(route('penjualan.laporan.index'));
        $plain->assertOk()->assertDontSee('PT Filter Laporan Penjualan')->assertSee('penjualan\/customers\/search', false);

        $this->actingAs($this->user)->get(route('penjualan.laporan.index', ['customer_id' => $other->id]))
            ->assertOk()->assertSee('PT Filter Laporan Penjualan');
    }
}
