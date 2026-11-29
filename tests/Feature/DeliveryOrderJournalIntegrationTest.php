<?php

use App\Models\Cabang;
use App\Models\Customer;
use App\Models\DeliverySchedule;
use App\Models\DeliveryOrder;
use App\Models\JournalEntry;
use App\Models\SaleOrder;
use App\Models\DeliveryOrderItem;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\ChartOfAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class DeliveryOrderJournalIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Tes lama membuat DO tanpa stok; sejak Tahap 3 stok dipotong saat DO dibuat. Tunda pemotongan (perilaku sebelum Tahap 3).
        \App\Observers\DeliveryOrderObserver::$deferStockDeduction = true;
        $this->beforeApplicationDestroyed(fn () => \App\Observers\DeliveryOrderObserver::$deferStockDeduction = false);

        // Seed cabang data first
        $this->seed(\Database\Seeders\CabangSeeder::class);

        // Create required COAs for journal entries
        ChartOfAccount::create([
            'code' => '1140.10',
            'name' => 'Inventory',
            'type' => 'asset',
            'level' => 3,
            'is_active' => true,
        ]);

        ChartOfAccount::create([
            'code' => '1140.20',
            'name' => 'Cost of Goods Sold',
            'type' => 'expense',
            'level' => 3,
            'is_active' => true,
        ]);

        // Create a warehouse
        Warehouse::create([
            'name' => 'Main Warehouse',
            'code' => 'WH001',
            'kode' => 'WH001',
            'cabang_id' => 1, // Now cabang_id 1 should exist
            'location' => 'Test Location',
            'is_active' => true,
        ]);
    }

    #[Test]
    public function journal_entries_are_created_when_delivery_order_status_becomes_completed()
    {
        // Create required data
        $cabang = Cabang::factory()->create(['kode' => 'CJ' . substr(uniqid(), -6)]);
        $customer = Customer::factory()->create(['cabang_id' => $cabang->id]);
        $warehouse = Warehouse::factory()->create(['cabang_id' => $cabang->id]);

        // Create a product with COAs
        $inventoryCoa = ChartOfAccount::where('code', '1140.10')->first();
        $cogsCoa = ChartOfAccount::where('code', '1140.20')->first();

        $product = Product::factory()->create([
            'inventory_coa_id' => $inventoryCoa->id,
            'goods_delivery_coa_id' => $cogsCoa->id,
        ]);

        // Create a sale order with items
        $saleOrder = SaleOrder::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'confirmed',
        ]);

        // Create sale order item
        $saleOrderItem = \App\Models\SaleOrderItem::factory()->create([
            'sale_order_id' => $saleOrder->id,
            'product_id' => $product->id,
            'quantity' => 10,
            'unit_price' => 100,
        ]);

        // Create delivery order from sale order
        $deliveryOrder = DeliveryOrder::factory()->create([
            'status' => 'approved',
            'warehouse_id' => $warehouse->id,
        ]);

        // Create delivery order item
        DeliveryOrderItem::factory()->create([
            'delivery_order_id' => $deliveryOrder->id,
            'product_id' => $product->id,
            'quantity' => 5,
            'sale_order_item_id' => $saleOrderItem->id,
        ]);

        // Initially no journal entries
        $this->assertEquals(0, JournalEntry::count());

        // Change status to 'completed' - this should create journal entries
        $deliveryOrder->update(['status' => 'completed']);

        // Journal entries should be created
        $this->assertGreaterThan(0, JournalEntry::count());

        // Check that journal entries are linked to the delivery order
        $journalEntries = JournalEntry::where('source_type', DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->get();

        $this->assertGreaterThan(0, $journalEntries->count());

        // Check journal entry details
        foreach ($journalEntries as $entry) {
            $this->assertEquals('sales', $entry->journal_type);
            $this->assertTrue(strpos($entry->description, 'Goods Delivery') !== false);
            $this->assertEquals($deliveryOrder->do_number, $entry->reference);
        }
    }


    #[Test]
    public function starting_delivery_schedule_for_direct_linked_delivery_order_releases_reservations_and_creates_journals_on_completion()
    {
        $cabang = Cabang::factory()->create(['kode' => 'CJ' . substr(uniqid(), -6)]);
        $customer = Customer::factory()->create(['cabang_id' => $cabang->id]);
        $warehouse = Warehouse::factory()->create(['cabang_id' => $cabang->id]);
        $creator = User::factory()->create([
            'cabang_id' => $cabang->id,
            'manage_type' => 'all',
        ]);

        $inventoryCoa = ChartOfAccount::where('code', '1140.10')->first();
        $cogsCoa = ChartOfAccount::where('code', '1140.20')->first();

        $product = Product::factory()->create([
            'inventory_coa_id' => $inventoryCoa->id,
            'goods_delivery_coa_id' => $cogsCoa->id,
            'cost_price' => 25000,
        ]);

        \App\Models\InventoryStock::updateOrCreate([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'rak_id' => null,
        ], [
            'qty_available' => 10,
            'qty_reserved' => 0,
        ]);

        $saleOrder = SaleOrder::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'confirmed',
        ]);

        $saleOrderItem = \App\Models\SaleOrderItem::factory()->create([
            'sale_order_id' => $saleOrder->id,
            'product_id' => $product->id,
            'quantity' => 4,
            'unit_price' => 50000,
        ]);

        $deliveryOrder = DeliveryOrder::factory()->create([
            'status' => 'approved',
            'warehouse_id' => $warehouse->id,
            'cabang_id' => $cabang->id,
        ]);

        DeliveryOrderItem::factory()->create([
            'delivery_order_id' => $deliveryOrder->id,
            'product_id' => $product->id,
            'quantity' => 4,
            'sale_order_item_id' => $saleOrderItem->id,
        ]);

        $schedule = DeliverySchedule::create([
            'schedule_number' => 'SCH-JOURNAL-0001',
            'scheduled_date' => now(),
            'delivery_method' => 'internal',
            'status' => 'pending',
            'created_by' => $creator->id,
            'cabang_id' => $cabang->id,
        ]);

        $schedule->deliveryOrders()->attach($deliveryOrder->id);

        $started = app(\App\Services\DeliveryScheduleService::class)->startRelatedDeliveryOrders($schedule->fresh());

        $this->assertSame(1, $started);
        $this->assertDatabaseHas('delivery_orders', [
            'id' => $deliveryOrder->id,
            'status' => 'sent',
        ]);

        // Sesuai Rekomendasi UAT Poin 8: Jurnal pengiriman dibuat saat barang mulai dikirim (status 'sent')
        $this->assertSame(2, JournalEntry::where('source_type', DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->count());

        $schedule->update(['status' => 'delivered']);

        $this->assertSame('completed', $deliveryOrder->fresh()->status);

        $journalEntries = JournalEntry::where('source_type', DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->get();

        $this->assertCount(2, $journalEntries);
        $this->assertEquals(100000.0, (float) $journalEntries->sum('debit'));
        $this->assertEquals(100000.0, (float) $journalEntries->sum('credit'));
    }

    #[Test]
    public function journal_entries_are_updated_when_delivery_order_quantity_is_changed_after_completed()
    {
        // Create required data
        $cabang = Cabang::factory()->create(['kode' => 'CJ' . substr(uniqid(), -6)]);
        $customer = Customer::factory()->create(['cabang_id' => $cabang->id]);
        $warehouse = Warehouse::factory()->create(['cabang_id' => $cabang->id]);

        // Create a product with COAs
        $inventoryCoa = ChartOfAccount::where('code', '1140.10')->first();
        $cogsCoa = ChartOfAccount::where('code', '1140.20')->first();

        $product = Product::factory()->create([
            'inventory_coa_id' => $inventoryCoa->id,
            'goods_delivery_coa_id' => $cogsCoa->id,
        ]);

        // Create a sale order first
        $saleOrder = SaleOrder::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'confirmed',
        ]);

        // Create sale order item
        $saleOrderItem = \App\Models\SaleOrderItem::factory()->create([
            'sale_order_id' => $saleOrder->id,
            'product_id' => $product->id,
            'quantity' => 5,
            'unit_price' => 10000,
        ]);

        // Create delivery order
        $deliveryOrder = DeliveryOrder::factory()->create([
            'status' => 'approved',
            'warehouse_id' => $warehouse->id,
        ]);

        // Create delivery order item
        $deliveryOrderItem = DeliveryOrderItem::factory()->create([
            'delivery_order_id' => $deliveryOrder->id,
            'product_id' => $product->id,
            'quantity' => 5,
            'sale_order_item_id' => $saleOrderItem->id,
        ]);

        // Change status to 'completed' to create initial journal entries
        $deliveryOrder->update(['status' => 'completed']);

        $initialJournalCount = JournalEntry::count();
        $this->assertGreaterThan(0, $initialJournalCount);

        // Get initial journal entry amounts
        $initialDebitAmount = JournalEntry::where('source_type', DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->where('debit', '>', 0)
            ->sum('debit');

        $initialCreditAmount = JournalEntry::where('source_type', DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->where('credit', '>', 0)
            ->sum('credit');

        // Update quantity - this should update journal entries
        $deliveryOrderItem->update(['quantity' => 3]);

        // Manually trigger the observer since quantity changes on items don't automatically trigger delivery order observer
        $deliveryOrderObserver = app(\App\Observers\DeliveryOrderObserver::class);
        $deliveryOrderObserver->handleQuantityUpdateAfterCompleted($deliveryOrder);

        // Journal entries count should remain the same (entries are updated, not added)
        $this->assertEquals($initialJournalCount, JournalEntry::count());

        // Check that journal entry amounts have been updated
        $updatedDebitAmount = JournalEntry::where('source_type', DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->where('debit', '>', 0)
            ->sum('debit');

        $updatedCreditAmount = JournalEntry::where('source_type', DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->where('credit', '>', 0)
            ->sum('credit');

        // Amounts should be reduced (from 5 items to 3 items)
        $this->assertLessThan($initialDebitAmount, $updatedDebitAmount);
        $this->assertLessThan($initialCreditAmount, $updatedCreditAmount);
    }

    #[Test]
    public function completed_delivery_order_with_journals_cannot_be_deleted_and_journals_stay()
    {
        // Create required data
        $cabang = Cabang::factory()->create(['kode' => 'CJ' . substr(uniqid(), -6)]);
        $customer = Customer::factory()->create(['cabang_id' => $cabang->id]);
        $warehouse = Warehouse::factory()->create(['cabang_id' => $cabang->id]);

        // Create a product with COAs
        $inventoryCoa = ChartOfAccount::where('code', '1140.10')->first();
        $cogsCoa = ChartOfAccount::where('code', '1140.20')->first();

        $product = Product::factory()->create([
            'inventory_coa_id' => $inventoryCoa->id,
            'goods_delivery_coa_id' => $cogsCoa->id,
        ]);

        // Create a sale order first
        $saleOrder = SaleOrder::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'confirmed',
        ]);

        // Create sale order item
        $saleOrderItem = \App\Models\SaleOrderItem::factory()->create([
            'sale_order_id' => $saleOrder->id,
            'product_id' => $product->id,
            'quantity' => 5,
            'unit_price' => 10000,
        ]);

        // Create delivery order
        $deliveryOrder = DeliveryOrder::factory()->create([
            'status' => 'approved',
            'warehouse_id' => $warehouse->id,
        ]);

        // Create delivery order item
        DeliveryOrderItem::factory()->create([
            'delivery_order_id' => $deliveryOrder->id,
            'product_id' => $product->id,
            'quantity' => 5,
            'sale_order_item_id' => $saleOrderItem->id,
        ]);

        // Change status to 'completed' to create journal entries
        $deliveryOrder->update(['status' => 'completed']);

        $doJournalCount = JournalEntry::where('source_type', DeliveryOrder::class)->where('source_id', $deliveryOrder->id)->count();
        $this->assertGreaterThan(0, $doJournalCount);

        // Guard DeliveryOrder::deleting: barang sudah keluar gudang -> DO tidak boleh dihapus. Penolakan harus membatalkan
        // seluruh efek hapus: jurnal DO (yang dihapus trait CascadesJournalEntries lebih dulu) tidak boleh ikut hilang.
        $message = null;
        try {
            $deliveryOrder->delete();
        } catch (\Exception $e) {
            $message = $e->getMessage();
        }
        $this->assertNotNull($message, 'DO berstatus completed seharusnya tidak dapat dihapus.');
        $this->assertStringContainsString('tidak dapat dihapus', $message);

        $this->assertNotSoftDeleted('delivery_orders', ['id' => $deliveryOrder->id]);
        $this->assertSame($doJournalCount, JournalEntry::where('source_type', DeliveryOrder::class)
            ->where('source_id', $deliveryOrder->id)
            ->count());
    }
}