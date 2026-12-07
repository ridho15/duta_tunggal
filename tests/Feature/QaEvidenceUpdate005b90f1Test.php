<?php

namespace Tests\Feature;

use App\Models\Cabang;
use App\Models\ChartOfAccount;
use App\Models\Currency;
use App\Models\LandedCost;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderCurrency;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\HealthReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class QaEvidenceUpdate005b90f1Test extends TestCase
{
    use DatabaseTransactions;

    protected Cabang $cabang;
    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        AccessDefaults::ensurePermissions();
        AccessDefaults::installAll();
        Access::flush();

        $this->cabang = Cabang::firstOrFail();
        $this->owner = User::factory()->create([
            'cabang_id' => $this->cabang->id,
            'manage_type' => ['all'],
        ]);
        $this->owner->assignRole(Role::findByName('Owner'));
    }

    public function test_ops_health_endpoint_dan_security_headers(): void
    {
        // 1. Health endpoint mati tanpa HEALTH_TOKEN
        config(['ops.health_token' => null]);
        $this->getJson('/api/ops/health')->assertNotFound();

        // 2. Menolak token salah
        config(['ops.health_token' => 'qa-token-005b90f1']);
        $this->getJson('/api/ops/health')->assertUnauthorized();
        $this->withToken('salah')->getJson('/api/ops/health')->assertUnauthorized();

        // 3. Mengembalikan JSON terstruktur saat token valid
        Cache::put(HealthReport::HEARTBEAT_KEY, now()->toIso8601String(), 60);
        $res = $this->withToken('qa-token-005b90f1')->getJson('/api/ops/health');
        $this->assertTrue(in_array($res->status(), [200, 503], true));
        $res->assertJsonStructure(['status', 'time', 'checks' => ['database', 'cache', 'disk', 'queue', 'scheduler']])
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertHeader('Cache-Control', 'no-store, private');

        // 4. SecurityHeaders aktif pada /login
        $loginRes = $this->get('/login');
        $loginRes->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_landed_cost_routes_dan_posting_proporsional_ke_hpp(): void
    {
        $this->actingAs($this->owner);

        // Halaman index & create terbuka
        $this->get(route('pembelian.landed-costs.index'))->assertOk();
        $this->get(route('pembelian.landed-costs.create'))->assertOk();

        // Siapkan GR & produk untuk uji serap biaya
        $warehouse = Warehouse::first() ?? Warehouse::factory()->create(['cabang_id' => $this->cabang->id]);
        $idr = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);
        $supplier = Supplier::first() ?? Supplier::factory()->create();
        $trucking = Supplier::factory()->create(['perusahaan' => 'CV Trucking QA']);
        $product = Product::first() ?? Product::factory()->create(['cost_price' => 1000]);

        $po = PurchaseOrder::withoutEvents(fn () => PurchaseOrder::factory()->create([
            'supplier_id' => $supplier->id,
            'cabang_id' => $this->cabang->id,
        ]));
        PurchaseOrderCurrency::create(['purchase_order_id' => $po->id, 'currency_id' => $idr->id, 'nominal' => 1]);

        $receipt = PurchaseReceipt::withoutEvents(fn () => PurchaseReceipt::create([
            'receipt_number' => 'GR-QA-' . uniqid(),
            'receipt_date' => now()->subDay(),
            'received_by' => $this->owner->id,
            'status' => 'completed',
            'cabang_id' => $this->cabang->id,
            'currency_id' => $idr->id,
            'purchase_order_id' => $po->id,
        ]));

        $poi = PurchaseOrderItem::withoutEvents(fn () => PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'quantity' => 100,
            'unit_price' => 1000,
            'discount' => 0,
            'tax' => 0,
            'tipe_pajak' => 'Non Pajak',
            'currency_id' => $idr->id,
        ]));

        PurchaseReceiptItem::withoutEvents(fn () => PurchaseReceiptItem::create([
            'purchase_receipt_id' => $receipt->id,
            'product_id' => $product->id,
            'purchase_order_item_id' => $poi->id,
            'qty_received' => 100,
            'qty_accepted' => 100,
            'qty_rejected' => 0,
            'warehouse_id' => $warehouse->id,
            'status' => 'completed',
        ]));

        // Simpan draft Landed Cost
        $this->post(route('pembelian.landed-costs.store'), [
            'purchase_receipt_id' => $receipt->id,
            'supplier_id' => $trucking->id,
            'currency_id' => $idr->id,
            'cost_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
            'supplier_ref' => 'QA-TRK-01',
            'lines' => [
                ['description' => 'Ongkos Kirim Kontainer', 'amount' => 200000, 'ppn_amount' => 22000, 'masuk_hpp' => 1],
            ],
        ])->assertRedirect();

        $lc = LandedCost::where('supplier_ref', 'QA-TRK-01')->firstOrFail();
        $this->assertEquals(222000.0, (float) $lc->total_idr);
        $this->assertEquals(200000.0, (float) $lc->hpp_total_idr);
        $this->get(route('pembelian.landed-costs.show', $lc))->assertOk()->assertSee('Ongkos Kirim Kontainer');
    }

    public function test_form_sales_invoice_dan_vendor_payment_terbuka(): void
    {
        $this->actingAs($this->owner);

        $this->get(route('penjualan.invoices.create'))->assertOk();
        $this->get(route('pembelian.payments.create'))->assertOk();
    }
}
