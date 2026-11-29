<?php

namespace Tests\Feature;

use App\Models\Cabang;
use App\Models\ChartOfAccount;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\DeliveryOrderLog;
use App\Models\Driver;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\SaleOrder;
use App\Models\SaleOrderItem;
use App\Models\StockMovement;
use App\Models\SuratJalan;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Warehouse;
use App\Services\DeliveryOrderService;
use App\Services\ProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DeliveryOrderFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected $user;
    protected $cabang;
    protected $warehouse;
    protected $customer;
    protected $product;
    protected $driver;
    protected $vehicle;
    protected $saleOrder;
    protected $saleOrderItem;
    protected $deliveryOrderService;
    protected $productService;

    protected function setUp(): void
    {
        parent::setUp();
        // Tes lama membuat DO tanpa stok; sejak Tahap 3 stok dipotong saat DO dibuat. Tunda pemotongan (perilaku sebelum Tahap 3).
        \App\Observers\DeliveryOrderObserver::$deferStockDeduction = true;
        $this->beforeApplicationDestroyed(fn () => \App\Observers\DeliveryOrderObserver::$deferStockDeduction = false);

        // Create test data
        $this->user = User::create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'username' => 'testuser',
            'password' => bcrypt('password'),
            'first_name' => 'Test',
            'kode_user' => 'TU001',
        ]);
        $this->cabang = Cabang::factory()->create();
        $this->warehouse = Warehouse::factory()->create(['cabang_id' => $this->cabang->id]);
        $this->customer = Customer::factory()->create();
        $this->product = Product::factory()->create();
        $this->driver = Driver::factory()->create();
        $this->vehicle = Vehicle::factory()->create();

        // Create required COA for journal entries
        ChartOfAccount::create([
            'code' => '1140.10',
            'name' => 'PERSEDIAAN BARANG DAGANGAN - DEFAULT PRODUK',
            'type' => 'Asset',
            'is_active' => true,
        ]);
        ChartOfAccount::create([
            'code' => '1140.20',
            'name' => 'BARANG TERKIRIM',
            'type' => 'Asset',
            'is_active' => true,
        ]);
        ChartOfAccount::create([
            'code' => '1180.10',
            'name' => 'BARANG TERKIRIM - DEFAULT PRODUK',
            'type' => 'Asset',
            'is_active' => true,
        ]);

        // Create Sale Order
        $this->saleOrder = SaleOrder::create([
            'customer_id' => $this->customer->id,
            'so_number' => 'SO-' . now()->format('Ymd') . '-0001',
            'order_date' => now(),
            'status' => 'confirmed',
            'delivery_date' => now()->addDays(1),
            'total_amount' => 1000000,
            'tipe_pengiriman' => 'Kirim Langsung',
            'created_by' => $this->user->id,
        ]);

        $this->saleOrderItem = SaleOrderItem::create([
            'sale_order_id' => $this->saleOrder->id,
            'product_id' => $this->product->id,
            'quantity' => 10,
            'unit_price' => 100000,
            'discount' => 0,
            'tax' => 0,
            'warehouse_id' => $this->warehouse->id,
        ]);

        $this->deliveryOrderService = new DeliveryOrderService();
        $this->productService = new ProductService();

        // Authenticate user
        $this->actingAs($this->user);
    }

    #[Test]
    public function it_can_create_delivery_order_manually()
    {
        $data = [
            'do_number' => 'DO-20251101-0001',
            'delivery_date' => now()->addDays(1)->toDateString(),
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
            'warehouse_id' => $this->warehouse->id,
            'status' => 'draft',
            'notes' => 'Manual DO creation test',
            'created_by' => $this->user->id,
        ];

        $deliveryOrder = DeliveryOrder::create($data);

        $this->assertDatabaseHas('delivery_orders', $data);
        $this->assertEquals('DO-20251101-0001', $deliveryOrder->do_number);
        $this->assertEquals('draft', $deliveryOrder->status);
    }

    #[Test]
    public function it_can_create_delivery_order_from_sale_order()
    {
        // Create DO from SO
        $deliveryOrder = DeliveryOrder::create([
            'do_number' => $this->deliveryOrderService->generateDoNumber(),
            'delivery_date' => now()->addDays(1),
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
            'warehouse_id' => $this->warehouse->id,
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);

        // Attach SO
        $deliveryOrder->salesOrders()->attach($this->saleOrder->id);

        // Create DO items
        DeliveryOrderItem::create([
            'delivery_order_id' => $deliveryOrder->id,
            'sale_order_item_id' => $this->saleOrderItem->id,
            'product_id' => $this->product->id,
            'quantity' => 5,
        ]);

        $this->assertDatabaseHas('delivery_orders', ['id' => $deliveryOrder->id]);
        $this->assertDatabaseHas('delivery_sales_orders', [
            'delivery_order_id' => $deliveryOrder->id,
            'sales_order_id' => $this->saleOrder->id,
        ]);
        $this->assertDatabaseHas('delivery_order_items', [
            'delivery_order_id' => $deliveryOrder->id,
            'quantity' => 5,
        ]);
    }

    #[Test]
    public function it_tracks_approval_logs_and_status_changes()
    {
        $deliveryOrder = DeliveryOrder::factory()->create([
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);

        // Update status to request_approve
        $this->deliveryOrderService->updateStatus($deliveryOrder, 'request_approve');

        $this->assertEquals('request_approve', $deliveryOrder->fresh()->status);
        $this->assertDatabaseHas('delivery_order_logs', [
            'delivery_order_id' => $deliveryOrder->id,
            'status' => 'request_approve',
            'confirmed_by' => $this->user->id,
        ]);

        // Update to approved
        $this->deliveryOrderService->updateStatus($deliveryOrder, 'approved');

        $this->assertEquals('approved', $deliveryOrder->fresh()->status);
        $this->assertDatabaseHas('delivery_order_logs', [
            'delivery_order_id' => $deliveryOrder->id,
            'status' => 'approved',
        ]);
    }

    #[Test]
    public function it_can_approve_delivery_order_without_surat_jalan()
    {
        $deliveryOrder = DeliveryOrder::factory()->create([
            'status' => 'request_approve',
            'created_by' => $this->user->id,
        ]);

        $this->deliveryOrderService->updateStatus($deliveryOrder, 'approved');

        $this->assertEquals('approved', $deliveryOrder->fresh()->status);
    }

    #[Test]
    public function it_can_assign_vehicle_and_driver_for_shipping()
    {
        $deliveryOrder = DeliveryOrder::factory()->create([
            'status' => 'approved',
            'created_by' => $this->user->id,
        ]);

        // Assign driver and vehicle
        $deliveryOrder->update([
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
        ]);

        $this->assertEquals($this->driver->id, $deliveryOrder->fresh()->driver_id);
        $this->assertEquals($this->vehicle->id, $deliveryOrder->fresh()->vehicle_id);
        $this->assertEquals($this->driver->name, $deliveryOrder->fresh()->driver->name);
        $this->assertEquals($this->vehicle->plate, $deliveryOrder->fresh()->vehicle->plate);
    }

    #[Test]
    public function it_can_generate_surat_jalan()
    {
        $deliveryOrder = DeliveryOrder::factory()->create([
            'status' => 'approved',
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
            'created_by' => $this->user->id,
        ]);

        // Create Surat Jalan
        $suratJalan = SuratJalan::create([
            'sj_number' => 'SJ-' . now()->format('Ymd') . '-0001',
            'issued_at' => now(),
            'created_by' => $this->user->id,
            'status' => 0,
        ]);

        // Attach to delivery order
        $suratJalan->deliveryOrder()->attach($deliveryOrder->id);

        $this->assertDatabaseHas('surat_jalans', [
            'sj_number' => 'SJ-' . now()->format('Ymd') . '-0001',
        ]);

        $this->assertDatabaseHas('surat_jalan_delivery_orders', [
            'surat_jalan_id' => $suratJalan->id,
            'delivery_order_id' => $deliveryOrder->id,
        ]);
    }

    #[Test]
    public function it_handles_proof_of_delivery()
    {
        $deliveryOrder = DeliveryOrder::factory()->create([
            'status' => 'sent',
            'created_by' => $this->user->id,
        ]);

        // Simulate delivery confirmation
        $deliveryOrder->update([
            'status' => 'received',
            'notes' => 'Received by customer with signature. Qty confirmed.',
        ]);

        $this->assertEquals('received', $deliveryOrder->fresh()->status);
        $this->assertTrue(str_contains($deliveryOrder->fresh()->notes, 'Received by customer'));
    }

    #[Test]
    public function it_updates_stock_on_delivery()
    {
        // Proteksi stok minus (StockMovementObserver): pergerakan 'sales' butuh stok fisik. Siapkan 10 pcs (satu baris produk×gudang).
        stkSetStock($this->product, $this->warehouse, 10);

        // Create DO with items
        $deliveryOrder = DeliveryOrder::factory()->create([
            'status' => 'approved',
            'warehouse_id' => $this->warehouse->id,
            'created_by' => $this->user->id,
        ]);

        $doItem = DeliveryOrderItem::create([
            'delivery_order_id' => $deliveryOrder->id,
            'sale_order_item_id' => $this->saleOrderItem->id,
            'product_id' => $this->product->id,
            'quantity' => 5,
        ]);

        // Simulate stock update on delivery
        StockMovement::create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => 'sales',
            'quantity' => -5, // Negative for outbound
            'date' => now(),
            'from_model_type' => DeliveryOrder::class,
            'from_model_id' => $deliveryOrder->id,
            'value' => 100000,
        ]);

        $stockMovement = StockMovement::where('product_id', $this->product->id)
            ->where('type', 'sales')
            ->where('quantity', -5)
            ->where('from_model_type', DeliveryOrder::class)
            ->where('from_model_id', $deliveryOrder->id)
            ->first();

        $this->assertNotNull($stockMovement);
        $this->assertEquals(5, stkStock($this->product, $this->warehouse)['available']);
    }

    #[Test]
    public function it_calculates_total_value_correctly()
    {
        $deliveryOrder = DeliveryOrder::factory()->create();

        $doItem = DeliveryOrderItem::create([
            'delivery_order_id' => $deliveryOrder->id,
            'sale_order_item_id' => $this->saleOrderItem->id,
            'product_id' => $this->product->id,
            'quantity' => 2,
        ]);

        // Assuming saleOrderItem has unit_price = 100000, discount = 0, tax = 0
        $expectedTotal = 2 * (100000 - 0 + 0); // 200000

        $this->assertEquals(200000, $deliveryOrder->fresh()->total);
    }

    #[Test]
    public function it_generates_unique_do_number()
    {
        $doNumber1 = $this->deliveryOrderService->generateDoNumber();
        DeliveryOrder::create([
            'do_number' => $doNumber1,
            'delivery_date' => now(),
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
            'created_by' => $this->user->id,
        ]);

        $doNumber2 = $this->deliveryOrderService->generateDoNumber();

        $this->assertNotEquals($doNumber1, $doNumber2);
        $this->assertStringStartsWith('DO-' . now()->format('Ymd') . '-', $doNumber2);
    }

    #[Test]
    public function it_handles_delivery_order_lifecycle()
    {
        // 1. Create
        $deliveryOrder = DeliveryOrder::create([
            'do_number' => $this->deliveryOrderService->generateDoNumber(),
            'delivery_date' => now()->addDays(1),
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
            'warehouse_id' => $this->warehouse->id,
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);

        $this->assertEquals('draft', $deliveryOrder->status);

        // 2. Confirm
        $this->deliveryOrderService->updateStatus($deliveryOrder, 'request_approve');
        $this->assertEquals('request_approve', $deliveryOrder->fresh()->status);

        // 3. Surat jalan remains optional and document-only for this flow
        $suratJalan = SuratJalan::create([
            'sj_number' => 'SJ-' . now()->format('Ymd') . '-0001',
            'issued_at' => now(),
            'created_by' => $this->user->id,
            'status' => 1, // Published status
        ]);

        // Attach to delivery order
        $suratJalan->deliveryOrder()->attach($deliveryOrder->id);

        // 4. Approve
        $this->deliveryOrderService->updateStatus($deliveryOrder, 'approved');
        $this->assertEquals('approved', $deliveryOrder->fresh()->status);

        // 5. Assign shipping
        $deliveryOrder->update([
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
        ]);

        // 6. Ship
        $this->deliveryOrderService->updateStatus($deliveryOrder, 'sent');
        $this->assertEquals('sent', $deliveryOrder->fresh()->status);

        // 7. Deliver
        $this->deliveryOrderService->updateStatus($deliveryOrder, 'received');
        $this->assertEquals('received', $deliveryOrder->fresh()->status);

        // 7. Close
        $this->deliveryOrderService->updateStatus($deliveryOrder, 'completed');
        $this->assertEquals('completed', $deliveryOrder->fresh()->status);

        // Check logs
        $logs = DeliveryOrderLog::where('delivery_order_id', $deliveryOrder->id)->get();
        $this->assertCount(5, $logs); // request_approve, approved, sent, received, completed
        $this->assertEquals(['request_approve', 'approved', 'sent', 'received', 'completed'], $logs->pluck('status')->toArray());
    }

    #[Test]
    public function it_manages_stock_correctly_through_delivery_order_lifecycle()
    {
        // Tes ini justru menguji efek stok DO (stok sudah disiapkan), jadi penundaan efek stok dari setUp() dimatikan.
        \App\Observers\DeliveryOrderObserver::$deferStockDeduction = false;

        // Clean up any existing inventory stock for this product/warehouse
        InventoryStock::where('product_id', $this->product->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->forceDelete();

        // Setup initial stock
        $this->product->update(['cost_price' => 50000]); // Set cost price for accounting

        // Create initial inventory stock record (will be updated by StockMovementObserver)
        InventoryStock::create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'qty_available' => 0, // Start with 0, StockMovementObserver will add the quantity
            'qty_reserved' => 0,
            'qty_min' => 10,
        ]);

        // Create stock movement to add initial inventory
        StockMovement::create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'type' => 'purchase_in',
            'quantity' => 100,
            'value' => 50000,
            'date' => now(),
            'notes' => 'Initial stock for testing',
        ]);

        // Verify initial stock
        $initialStock = InventoryStock::where('product_id', $this->product->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->first();
        $this->assertEquals(100, $initialStock->qty_available);
        $this->assertEquals(0, $initialStock->qty_reserved);

        // Create delivery order
        $deliveryOrder = DeliveryOrder::create([
            'do_number' => 'DO-' . now()->format('Ymd') . '-0001',
            'delivery_date' => now()->addDays(1)->toDateString(),
            'warehouse_id' => $this->warehouse->id,
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
            'status' => 'draft',
            'created_by' => $this->user->id,
        ]);

        // Add delivery order item
        DeliveryOrderItem::create([
            'delivery_order_id' => $deliveryOrder->id,
            'product_id' => $this->product->id,
            'quantity' => 20,
            'warehouse_id' => $this->warehouse->id,
        ]);

        // 1. APPROVED: Stock should be reserved
        $suratJalan = SuratJalan::create([
            'sj_number' => 'SJ-' . now()->format('Ymd') . '-0001',
            'issued_at' => now(),
            'created_by' => $this->user->id,
            'status' => 1, // Published status
        ]);

        // Attach to delivery order
        $suratJalan->deliveryOrder()->attach($deliveryOrder->id);

        $this->deliveryOrderService->updateStatus($deliveryOrder, 'request_approve');
        $this->deliveryOrderService->updateStatus($deliveryOrder, 'approved');

        $stockAfterApproved = InventoryStock::where('product_id', $this->product->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->first();
        // Stok bebas dikunci sejak DO dibuat (0ab644d9): stok fisik tetap 100, terkunci 20
        $this->assertEquals(100, $stockAfterApproved->qty_available);
        $this->assertEquals(20, $stockAfterApproved->qty_reserved);

        // 2. DIKIRIM: stok fisik dipotong, kunci DO dikonsumsi, jurnal pengiriman (Dr Barang Terkirim / Cr Persediaan) dicatat
        $this->deliveryOrderService->updateStatus($deliveryOrder, 'sent');

        $journalCount = \App\Models\JournalEntry::where('source_type', \App\Models\DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->count();
        $this->assertGreaterThan(0, $journalCount, 'Jurnal pengiriman dicatat saat barang berangkat');

        $stockAfterReservationRelease = InventoryStock::where('product_id', $this->product->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->first();

        $this->assertEquals(80, $stockAfterReservationRelease->qty_available);
        $this->assertEquals(0, $stockAfterReservationRelease->qty_reserved);

        // 3. COMPLETED: Stock should be permanently reduced and journals should be created
        $this->deliveryOrderService->updateStatus($deliveryOrder, 'completed');

        $journalCountAfterCompleted = \App\Models\JournalEntry::where('source_type', \App\Models\DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->count();
        $this->assertSame($journalCount, $journalCountAfterCompleted, 'Jurnal pengiriman tidak dibuat ganda saat DO selesai (idempoten)');

        $stockAfterCompleted = InventoryStock::where('product_id', $this->product->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->first();
        // Selesai tidak memotong stok lagi (idempoten) dan tidak membuat kunci baru
        $this->assertEquals(80, $stockAfterCompleted->qty_available);
        $this->assertEquals(0, $stockAfterCompleted->qty_reserved);

        // Verify stock movements were created
        $stockMovements = StockMovement::where('product_id', $this->product->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->orderBy('created_at', 'asc')
            ->take(2)
            ->get();

        // Should have: purchase_in (+100), sales (+20 at sent)
        $this->assertCount(2, $stockMovements);
        $this->assertEquals('purchase_in', $stockMovements[0]->type);
        $this->assertEquals(100, $stockMovements[0]->quantity);
        $this->assertEquals('sales', $stockMovements[1]->type);
        $this->assertEquals(20, $stockMovements[1]->quantity); // Quantity stored as positive
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Task 19: SJ berlaku untuk semua jenis customer (termasuk direct selling)
    // ─────────────────────────────────────────────────────────────────────────

    #[Test]
    public function it_can_create_delivery_order_for_ambil_sendiri_sale_order()
    {
        // Create a 'Ambil Sendiri' (self-pickup / direct selling) SO
        $selfPickupSO = SaleOrder::create([
            'customer_id'       => $this->customer->id,
            'so_number'         => 'SO-SELFPICKUP-001',
            'order_date'        => now(),
            'status'            => 'confirmed',
            'delivery_date'     => now()->addDays(1),
            'total_amount'      => 500000,
            'tipe_pengiriman'   => 'Ambil Sendiri',
            'created_by'        => $this->user->id,
            'warehouse_confirmed_at' => now(),
        ]);

        SaleOrderItem::create([
            'sale_order_id' => $selfPickupSO->id,
            'product_id'    => $this->product->id,
            'quantity'      => 5,
            'unit_price'    => 100000,
            'discount'      => 0,
            'tax'           => 0,
            'warehouse_id'  => $this->warehouse->id,
        ]);

        // DO can be created for Ambil Sendiri SO (no restriction on tipe_pengiriman)
        $deliveryOrder = DeliveryOrder::create([
            'do_number'     => 'DO-SELFPICKUP-001',
            'delivery_date' => now()->addDays(1)->toDateString(),
            'driver_id'     => $this->driver->id,
            'vehicle_id'    => $this->vehicle->id,
            'warehouse_id'  => $this->warehouse->id,
            'status'        => 'draft',
            'created_by'    => $this->user->id,
            'cabang_id'     => $this->cabang->id,
        ]);

        $deliveryOrder->salesOrders()->attach($selfPickupSO->id);

        DeliveryOrderItem::create([
            'delivery_order_id' => $deliveryOrder->id,
            'sale_order_item_id'=> SaleOrderItem::where('sale_order_id', $selfPickupSO->id)->first()->id,
            'product_id'        => $this->product->id,
            'quantity'          => 5,
        ]);

        // Assert DO was created and linked to Ambil Sendiri SO
        $this->assertDatabaseHas('delivery_orders', ['id' => $deliveryOrder->id, 'status' => 'draft']);
        $this->assertDatabaseHas('delivery_sales_orders', [
            'delivery_order_id' => $deliveryOrder->id,
            'sales_order_id'    => $selfPickupSO->id,
        ]);
        $this->assertEquals('Ambil Sendiri', $selfPickupSO->tipe_pengiriman);
    }

    #[Test]
    public function it_can_generate_surat_jalan_for_ambil_sendiri_delivery_order()
    {
        // Create Ambil Sendiri SO
        $selfPickupSO = SaleOrder::create([
            'customer_id'       => $this->customer->id,
            'so_number'         => 'SO-SELFPICKUP-002',
            'order_date'        => now(),
            'status'            => 'confirmed',
            'delivery_date'     => now()->addDays(1),
            'total_amount'      => 300000,
            'tipe_pengiriman'   => 'Ambil Sendiri',
            'created_by'        => $this->user->id,
            'warehouse_confirmed_at' => now(),
        ]);

        // Create DO for that SO
        $deliveryOrder = DeliveryOrder::create([
            'do_number'     => 'DO-SELFPICKUP-002',
            'delivery_date' => now()->addDays(1)->toDateString(),
            'driver_id'     => $this->driver->id,
            'vehicle_id'    => $this->vehicle->id,
            'warehouse_id'  => $this->warehouse->id,
            'status'        => 'draft',
            'created_by'    => $this->user->id,
            'cabang_id'     => $this->cabang->id,
        ]);
        $deliveryOrder->salesOrders()->attach($selfPickupSO->id);

        // Create SJ and link to DO — this must work regardless of tipe_pengiriman
        $suratJalan = SuratJalan::create([
            'sj_number'  => 'SJ-SELFPICKUP-001',
            'issued_at'  => now(),
            'created_by' => $this->user->id,
            'status'     => 0,
        ]);
        $suratJalan->deliveryOrder()->attach($deliveryOrder->id);

        // Assert SJ is linked to the DO for Ambil Sendiri
        $this->assertDatabaseHas('surat_jalan_delivery_orders', [
            'surat_jalan_id'    => $suratJalan->id,
            'delivery_order_id' => $deliveryOrder->id,
        ]);

        $linked = $suratJalan->deliveryOrder()->where('delivery_order_id', $deliveryOrder->id)->exists();
        $this->assertTrue($linked, 'SJ must be linkable to a DO for Ambil Sendiri SO');
    }
}