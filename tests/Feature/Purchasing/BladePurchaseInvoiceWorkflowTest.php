<?php

namespace Tests\Feature\Purchasing;

use App\Models\AccountPayable;
use App\Models\Cabang;
use App\Models\ChartOfAccount;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BladePurchaseInvoiceWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Cabang $cabang;
    protected Supplier $supplier;
    protected Warehouse $warehouse;
    protected Product $product;
    protected Currency $currency;
    protected PurchaseOrder $purchaseOrder;
    protected PurchaseReceipt $purchaseReceipt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cabang = Cabang::withoutGlobalScopes()->first() ?? Cabang::create([
            'kode' => 'CBG-TEST',
            'nama' => 'Cabang Test',
            'alamat' => 'Jl. Test No. 1',
            'status' => true,
        ]);

        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $perms = [
            'view any invoice',
            'view invoice',
            'create invoice',
            'update invoice',
            'delete invoice',
        ];
        foreach ($perms as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        $role->givePermissionTo($perms);

        $this->user = User::withoutGlobalScopes()->first() ?? User::factory()->create([
            'cabang_id' => $this->cabang->id,
            'manage_type' => ['all'],
        ]);
        if (!$this->user->hasRole('Super Admin')) {
            $this->user->assignRole('Super Admin');
        }

        $this->supplier = Supplier::first() ?? Supplier::factory()->create([
            'code' => 'SUP-INV-01',
            'perusahaan' => 'PT Sumber Logam Abadi',
            'tempo_hutang' => 30,
            'cabang_id' => $this->cabang->id,
        ]);

        $this->warehouse = Warehouse::where('status', 1)->first() ?? Warehouse::factory()->create([
            'kode' => 'GDG-INV-01',
            'name' => 'Gudang Pusat Penerimaan',
            'cabang_id' => $this->cabang->id,
            'status' => 1,
        ]);

        $this->currency = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Indonesian Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);

        $uom = UnitOfMeasure::first() ?? UnitOfMeasure::factory()->create(['name' => 'Pcs', 'abbreviation' => 'pcs']);

        $invCoa = ChartOfAccount::firstOrCreate([
            'code' => config('coa.inventory', '11300'),
        ], [
            'name' => 'Persediaan Barang',
            'type' => 'Asset',
            'is_active' => true,
        ]);

        $apCoa = ChartOfAccount::firstOrCreate([
            'code' => config('coa.accounts_payable', '21100'),
        ], [
            'name' => 'Hutang Dagang',
            'type' => 'Liability',
            'is_active' => true,
        ]);

        $unbilledCoa = ChartOfAccount::firstOrCreate([
            'code' => config('coa.unbilled_purchase', '21199'),
        ], [
            'name' => 'Pembelian Belum Tertagih',
            'type' => 'Liability',
            'is_active' => true,
        ]);

        $ppnMasukanCoa = ChartOfAccount::firstOrCreate([
            'code' => config('coa.ppn_masukan', '11800'),
        ], [
            'name' => 'PPN Masukan',
            'type' => 'Asset',
            'is_active' => true,
        ]);

        $this->product = Product::first() ?? Product::factory()->create([
            'name' => 'Plat Baja 5mm',
            'sku' => 'PB-5MM-TEST',
            'uom_id' => $uom->id,
            'cabang_id' => $this->cabang->id,
            'inventory_coa_id' => $invCoa->id,
            'unbilled_purchase_coa_id' => $unbilledCoa->id,
        ]);

        // Buat Purchase Order disetujui
        $uniqueNum = uniqid();
        $this->purchaseOrder = PurchaseOrder::create([
            'po_number' => 'PO-INV-' . $uniqueNum,
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'order_date' => now()->subDays(5),
            'status' => 'approved',
            'subtotal' => 200000,
            'tax_amount' => 22000,
            'total_amount' => 222000,
            'currency_id' => $this->currency->id,
            'exchange_rate' => 1,
        ]);

        $poItem = PurchaseOrderItem::create([
            'purchase_order_id' => $this->purchaseOrder->id,
            'product_id' => $this->product->id,
            'quantity' => 10,
            'unit_price' => 20000,
            'subtotal' => 200000,
            'tax' => 11,
            'total' => 222000,
        ]);

        // Buat Goods Receipt (GRN) completed
        $this->purchaseReceipt = PurchaseReceipt::create([
            'receipt_number' => 'GRN-INV-' . $uniqueNum,
            'purchase_order_id' => $this->purchaseOrder->id,
            'warehouse_id' => $this->warehouse->id,
            'cabang_id' => $this->cabang->id,
            'received_by' => $this->user->id,
            'currency_id' => $this->currency->id,
            'receipt_date' => now()->subDays(2),
            'status' => 'completed',
        ]);

        PurchaseReceiptItem::create([
            'purchase_receipt_id' => $this->purchaseReceipt->id,
            'purchase_order_item_id' => $poItem->id,
            'product_id' => $this->product->id,
            'qty_received' => 10,
            'qty_accepted' => 10,
            'qty_rejected' => 0,
            'warehouse_id' => $this->warehouse->id,
        ]);
    }

    public function test_invoice_index_page_loads_and_displays_kpis(): void
    {
        $response = $this->actingAs($this->user)->get(route('pembelian.invoices.index'));

        $response->assertOk();
        $response->assertViewIs('pembelian.invoice.index');
        $response->assertSee('Faktur Pembelian');
        $response->assertSee('Total Tagihan');
        $response->assertSee('Belum Dibayar');
        $response->assertSee('Jatuh Tempo');
    }

    /** Ko Handy 17 Des 2026: kartu memakai sisa hutang Rupiah (valas dikurs, dibayar sebagian dikurangi); valas tampil kode mata uang. */
    public function test_kpi_cards_use_rupiah_remaining_and_foreign_currency_is_labelled(): void
    {
        $usd = Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'to_rupiah' => 18000]);
        $make = function (array $attrs, float $apTotal, float $apRemaining) {
            $inv = Invoice::create(array_merge([
                'invoice_number' => 'PINV-KPI-' . uniqid(), 'supplier_id' => $this->supplier->id, 'cabang_id' => $this->cabang->id,
                'from_model_type' => PurchaseOrder::class, 'from_model_id' => $this->purchaseOrder->id,
                'invoice_date' => now()->subDays(40), 'status' => Invoice::STATUS_SENT,
            ], $attrs));
            AccountPayable::updateOrCreate(['invoice_id' => $inv->id], [
                'supplier_id' => $this->supplier->id, 'total' => $apTotal, 'paid' => $apTotal - $apRemaining, 'remaining' => $apRemaining,
                'status' => 'Belum Lunas', 'cabang_id' => $this->cabang->id,
            ]);

            return $inv;
        };
        // Valas: USD 8.257 = Rp 151.089.586, lewat jatuh tempo
        $make(['currency_id' => $usd->id, 'exchange_rate' => 18298, 'subtotal' => 8257, 'total' => 8257, 'due_date' => now()->subDays(5)], 151089586, 151089586);
        // Rupiah dibayar sebagian: total 1.000.000, sisa 400.000, belum jatuh tempo
        $make(['subtotal' => 1000000, 'total' => 1000000, 'due_date' => now()->addDays(10), 'status' => Invoice::STATUS_PARTIALLY_PAID], 1000000, 400000);

        $response = $this->actingAs($this->user)->get(route('pembelian.invoices.index'));
        $response->assertOk();
        $kpi = $response->viewData('kpi');
        $this->assertEqualsWithDelta(151489586, $kpi['unpaid_amount'], 1);     // sisa, bukan total; USD dalam Rupiah
        $this->assertEqualsWithDelta(151089586, $kpi['overdue_amount'], 1);
        $this->assertGreaterThanOrEqual(152089586, $kpi['total_amount']);
        $response->assertSee('USD 8.257,00');
        $response->assertSee('Rp 151.089.586');

        // Filter tanggal ikut ke kartu: periode besok tidak ada faktur
        $empty = $this->actingAs($this->user)->get(route('pembelian.invoices.index', ['date_from' => now()->addDay()->toDateString()]));
        $this->assertEquals(0, $empty->viewData('kpi')['overdue_count']);
        $empty->assertSee('Tanggal faktur');
    }

    public function test_invoice_create_page_loads_with_suppliers(): void
    {
        $response = $this->actingAs($this->user)->get(route('pembelian.invoices.create'));

        $response->assertOk();
        $response->assertViewIs('pembelian.invoice.create');
        $response->assertSee('Buat Faktur Baru');
        $response->assertSee('Pemasok');
    }

    public function test_ajax_available_receipts_endpoint_returns_json(): void
    {
        $response = $this->actingAs($this->user)->getJson(
            route('pembelian.invoices.available-receipts', $this->supplier)
        );

        $response->assertOk();
        $response->assertJson([
            'success' => true,
        ]);
        $response->assertJsonFragment([
            'receipt_number' => $this->purchaseReceipt->receipt_number,
        ]);
    }

    public function test_ajax_receipt_details_endpoint_returns_json(): void
    {
        $response = $this->actingAs($this->user)->getJson(
            route('pembelian.invoices.receipt-details', ['receipt_ids' => [$this->purchaseReceipt->id]])
        );

        $response->assertOk();
        $response->assertJson([
            'success' => true,
        ]);
    }

    public function test_validation_blocks_empty_receipts(): void
    {
        $response = $this->actingAs($this->user)->post(route('pembelian.invoices.store'), [
            'supplier_id' => $this->supplier->id,
            'purchase_receipts' => [],
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
        ]);

        $response->assertSessionHasErrors(['purchase_receipts']);
    }

    public function test_can_create_draft_purchase_invoice(): void
    {
        $response = $this->actingAs($this->user)->post(route('pembelian.invoices.store'), [
            'supplier_id' => $this->supplier->id,
            'purchase_receipts' => [$this->purchaseReceipt->id],
            'supplier_invoice_number' => 'INV-SUP-TEST-DRAFT',
            'tax_invoice_number' => '010.000-26.99990001',
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
            'action' => 'save_draft',
            'other_fee' => 10000,
        ]);

        $response->assertRedirect();
        $invoice = Invoice::where('supplier_invoice_number', 'INV-SUP-TEST-DRAFT')->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(Invoice::STATUS_DRAFT, $invoice->status);
        $this->assertEquals(10, $invoice->invoiceItem->first()->quantity);
        $this->assertCount(1, $invoice->invoiceItem);
    }

    public function test_can_create_and_directly_post_purchase_invoice_with_gl_and_ap(): void
    {
        // Buat GRN baru agar tidak konflik dengan receipt yang sudah tertagih
        $uniqueNum = uniqid();
        $po = PurchaseOrder::create([
            'po_number' => 'PO-POST-' . $uniqueNum,
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'order_date' => now(),
            'status' => 'approved',
            'subtotal' => 100000,
            'total_amount' => 111000,
            'currency_id' => $this->currency->id,
            'exchange_rate' => 1,
        ]);
        $poItem = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'product_id' => $this->product->id,
            'quantity' => 5,
            'unit_price' => 20000,
            'subtotal' => 100000,
            'tax' => 11,
            'total' => 111000,
        ]);
        $rcp = PurchaseReceipt::create([
            'receipt_number' => 'GRN-POST-' . $uniqueNum,
            'purchase_order_id' => $po->id,
            'warehouse_id' => $this->warehouse->id,
            'cabang_id' => $this->cabang->id,
            'received_by' => $this->user->id,
            'currency_id' => $this->currency->id,
            'receipt_date' => now(),
            'status' => 'completed',
        ]);
        PurchaseReceiptItem::create([
            'purchase_receipt_id' => $rcp->id,
            'purchase_order_item_id' => $poItem->id,
            'product_id' => $this->product->id,
            'qty_received' => 5,
            'qty_accepted' => 5,
            'qty_rejected' => 0,
            'warehouse_id' => $this->warehouse->id,
        ]);

        $response = $this->actingAs($this->user)->post(route('pembelian.invoices.store'), [
            'supplier_id' => $this->supplier->id,
            'purchase_receipts' => [$rcp->id],
            'supplier_invoice_number' => 'INV-SUP-POST-' . $uniqueNum,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
            'action' => 'save_and_post',
            'other_fee' => 0,
        ]);

        $response->assertRedirect();
        $invoice = Invoice::where('supplier_invoice_number', 'INV-SUP-POST-' . $uniqueNum)->first();
        $this->assertNotNull($invoice);
        $this->assertEquals(Invoice::STATUS_SENT, $invoice->status);

        // Assert Account Payable created
        $ap = AccountPayable::where('invoice_id', $invoice->id)->first();
        $this->assertNotNull($ap);
        $this->assertEquals((float)$invoice->total, (float)$ap->total);

        // Assert Journal Entry created
        $journal = JournalEntry::where('source_type', Invoice::class)->where('source_id', $invoice->id)->first();
        $this->assertNotNull($journal);
    }

    public function test_can_post_draft_purchase_invoice(): void
    {
        $uniqueNum = uniqid();
        $invoice = Invoice::create([
            'invoice_number' => 'PINV-DRAFT-' . $uniqueNum,
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'from_model_type' => PurchaseOrder::class,
            'from_model_id' => $this->purchaseOrder->id,
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'subtotal' => 50000,
            'total' => 50000,
            'status' => Invoice::STATUS_DRAFT,
        ]);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'product_id' => $this->product->id,
            'quantity' => 2,
            'price' => 25000,
            'subtotal' => 50000,
            'total' => 50000,
        ]);

        $response = $this->actingAs($this->user)->post(route('pembelian.invoices.post', $invoice));

        $response->assertRedirect();
        $invoice->refresh();
        $this->assertEquals(Invoice::STATUS_SENT, $invoice->status);
    }

    public function test_show_page_renders_stepper_and_3_way_matching(): void
    {
        $invoice = Invoice::create([
            'invoice_number' => 'PINV-SHOW-' . uniqid(),
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'from_model_type' => PurchaseOrder::class,
            'from_model_id' => $this->purchaseOrder->id,
            'purchase_order_ids' => [$this->purchaseOrder->id],
            'purchase_receipts' => [$this->purchaseReceipt->id],
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'subtotal' => 100000,
            'total' => 100000,
            'status' => Invoice::STATUS_SENT,
        ]);

        $response = $this->actingAs($this->user)->get(route('pembelian.invoices.show', $invoice));

        $response->assertOk();
        $response->assertViewIs('pembelian.invoice.show');
        $response->assertSee($invoice->invoice_number);
        $response->assertSee('Pemeriksaan 3-Way Matching');
        $response->assertSee('Rincian Barang');
    }

    public function test_draft_invoice_can_be_edited_and_deleted(): void
    {
        $invoice = Invoice::create([
            'invoice_number' => 'PINV-EDIT-' . uniqid(),
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'from_model_type' => PurchaseOrder::class,
            'from_model_id' => $this->purchaseOrder->id,
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'subtotal' => 50000,
            'total' => 50000,
            'status' => Invoice::STATUS_DRAFT,
        ]);

        // Edit page loads
        $response = $this->actingAs($this->user)->get(route('pembelian.invoices.edit', $invoice));
        $response->assertOk();

        // Update works
        $response = $this->actingAs($this->user)->put(route('pembelian.invoices.update', $invoice), [
            'supplier_invoice_number' => 'INV-SUP-UPDATED',
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(45)->toDateString(),
        ]);
        $response->assertRedirect();
        $invoice->refresh();
        $this->assertEquals('INV-SUP-UPDATED', $invoice->supplier_invoice_number);

        // Delete works
        $deleteResponse = $this->actingAs($this->user)->delete(route('pembelian.invoices.destroy', $invoice));
        $deleteResponse->assertRedirect(route('pembelian.invoices.index'));
        $this->assertSoftDeleted('invoices', ['id' => $invoice->id]);
    }

    public function test_posted_invoice_cannot_be_deleted(): void
    {
        $invoice = Invoice::create([
            'invoice_number' => 'PINV-LOCK-' . uniqid(),
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'from_model_type' => PurchaseOrder::class,
            'from_model_id' => $this->purchaseOrder->id,
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'subtotal' => 50000,
            'total' => 50000,
            'status' => Invoice::STATUS_SENT,
        ]);

        $response = $this->actingAs($this->user)->delete(route('pembelian.invoices.destroy', $invoice));
        $response->assertSessionHas('error');
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'deleted_at' => null]);
    }

    public function test_can_cancel_posted_invoice_with_reverse_journals(): void
    {
        $uniqueNum = uniqid();
        $invoice = Invoice::create([
            'invoice_number' => 'PINV-CNC-' . $uniqueNum,
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'from_model_type' => PurchaseOrder::class,
            'from_model_id' => $this->purchaseOrder->id,
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'subtotal' => 50000,
            'total' => 50000,
            'status' => Invoice::STATUS_SENT,
        ]);

        AccountPayable::create([
            'invoice_id' => $invoice->id,
            'supplier_id' => $this->supplier->id,
            'total' => 50000,
            'remaining' => 50000,
            'due_date' => now()->addDays(30),
            'status' => 'unpaid',
            'cabang_id' => $this->cabang->id,
        ]);

        $response = $this->actingAs($this->user)->post(route('pembelian.invoices.cancel', $invoice), [
            'cancel_reason' => 'Kesalahan penagihan dari supplier.',
        ]);

        $response->assertRedirect();
        $invoice->refresh();
        $this->assertEquals(Invoice::STATUS_CANCELLED, $invoice->status);
        $this->assertEquals('Kesalahan penagihan dari supplier.', $invoice->cancel_reason);
    }

    public function test_stream_purchase_invoice_pdf(): void
    {
        $invoice = Invoice::create([
            'invoice_number' => 'PINV-PDF-' . uniqid(),
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'from_model_type' => PurchaseOrder::class,
            'from_model_id' => $this->purchaseOrder->id,
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'subtotal' => 50000,
            'total' => 50000,
            'status' => Invoice::STATUS_SENT,
        ]);

        $response = $this->actingAs($this->user)->get(route('pembelian.invoices.pdf', $invoice));

        $response->assertOk();
        $this->assertEquals('application/pdf', $response->headers->get('Content-Type'));
    }

    /** Kasus Hailiang (18 Des 2026): PO impor dengan 2 baris purchase_order_currencies (USD + IDR) namun semua item USD & harga 3 desimal harus bisa tarik GRN dan tersimpan akurat. */
    public function test_import_grn_with_redundant_idr_po_currency_row_and_three_decimal_usd_price(): void
    {
        $usd = Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'to_rupiah' => 18407]);
        ChartOfAccount::firstOrCreate(['code' => config('coa.unbilled_import', '2100.20')], [
            'name' => 'Pembelian Import Belum Tertagih', 'type' => 'Liability', 'is_active' => true,
        ]);

        $importPo = PurchaseOrder::create([
            'po_number' => 'PO-IMP-' . uniqid(),
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'order_date' => now()->subDays(3),
            'status' => 'completed',
            'is_import' => true,
            'total_amount' => 2752.50,
        ]);
        \App\Models\PurchaseOrderCurrency::create(['purchase_order_id' => $importPo->id, 'currency_id' => $usd->id, 'nominal' => 18407]);
        \App\Models\PurchaseOrderCurrency::create(['purchase_order_id' => $importPo->id, 'currency_id' => $this->currency->id, 'nominal' => 1]);

        $poItem = PurchaseOrderItem::create([
            'purchase_order_id' => $importPo->id,
            'product_id' => $this->product->id,
            'currency_id' => $usd->id,
            'quantity' => 500,
            'unit_price' => 5.505,
            'subtotal' => 2752.50,
            'tax' => 0,
            'total' => 2752.50,
        ]);

        $importGrn = PurchaseReceipt::create([
            'receipt_number' => 'GRN-IMP-' . uniqid(),
            'purchase_order_id' => $importPo->id,
            'warehouse_id' => $this->warehouse->id,
            'cabang_id' => $this->cabang->id,
            'received_by' => $this->user->id,
            'currency_id' => $usd->id,
            'receipt_date' => now()->subDay(),
            'status' => 'completed',
        ]);
        PurchaseReceiptItem::create([
            'purchase_receipt_id' => $importGrn->id,
            'purchase_order_item_id' => $poItem->id,
            'product_id' => $this->product->id,
            'qty_received' => 500,
            'qty_accepted' => 500,
            'qty_rejected' => 0,
            'warehouse_id' => $this->warehouse->id,
        ]);

        // 1. Endpoint tarik GRN harus sukses 200 dengan 1 item & kurs USD
        $res = $this->actingAs($this->user)->getJson(route('pembelian.invoices.receipt-details', ['receipt_ids' => [$importGrn->id]]));
        $res->assertOk()->assertJsonPath('success', true);
        $data = $res->json('data');
        $this->assertCount(1, $data['invoice_items']);
        $this->assertEquals($usd->id, $data['currency_id']);
        $this->assertEquals('USD', $data['currency_code']);
        $this->assertEqualsWithDelta(18407.0, (float) $data['exchange_rate'], 0.01);
        $this->assertEqualsWithDelta(5.505, (float) $data['invoice_items'][0]['price'], 0.0001);

        // 2. Simpan & terbitkan dengan harga string 3 desimal "5.505" tidak boleh terkorupsi menjadi 5505
        $storeRes = $this->actingAs($this->user)->post(route('pembelian.invoices.store'), [
            'supplier_id' => $this->supplier->id,
            'purchase_receipts' => [$importGrn->id],
            'supplier_invoice_number' => 'INV-IMP-5505',
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(1)->toDateString(),
            'action' => 'save_and_post',
            'items' => [[
                'product_id' => $this->product->id,
                'quantity' => '500',
                'po_price' => '5.505',
                'price' => '5.505',
                'tax_rate' => '0',
            ]],
        ]);
        $storeRes->assertRedirect();

        $invoice = Invoice::where('supplier_invoice_number', 'INV-IMP-5505')->firstOrFail();
        $this->assertEquals($usd->id, (int) $invoice->currency_id);
        $this->assertEqualsWithDelta(18407.0, (float) $invoice->exchange_rate, 0.01);
        $this->assertEqualsWithDelta(2752.50, (float) $invoice->total, 0.01);
        $itemRow = $invoice->invoiceItem()->firstOrFail();
        // Subtotal & total dihitung pada presisi penuh (500 * 5.505 = 2752.50, bukan 500 * 5505 = 2.752.500)
        $this->assertEqualsWithDelta(2752.50, (float) $itemRow->subtotal, 0.01);
        $this->assertEqualsWithDelta(2752.50, (float) $itemRow->total, 0.01);

        $ap = AccountPayable::where('invoice_id', $invoice->id)->firstOrFail();
        $this->assertEqualsWithDelta(2752.50 * 18407.0, (float) $ap->total, 1.0);
    }

    /** Kontrol negatif: PO yang benar-benar berisi 2 item dengan mata uang berbeda (USD dan IDR) tetap harus ditolak 422. */
    public function test_truly_mixed_currency_items_po_remains_rejected(): void
    {
        $usd = Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'to_rupiah' => 18407]);
        $otherProduct = Product::factory()->create(['cabang_id' => $this->cabang->id, 'sku' => 'MIX-' . uniqid()]);

        $mixedPo = PurchaseOrder::create([
            'po_number' => 'PO-MIX-' . uniqid(),
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'order_date' => now()->subDays(2),
            'status' => 'completed',
            'total_amount' => 100000,
        ]);
        \App\Models\PurchaseOrderCurrency::create(['purchase_order_id' => $mixedPo->id, 'currency_id' => $usd->id, 'nominal' => 18407]);
        \App\Models\PurchaseOrderCurrency::create(['purchase_order_id' => $mixedPo->id, 'currency_id' => $this->currency->id, 'nominal' => 1]);

        $itemUsd = PurchaseOrderItem::create([
            'purchase_order_id' => $mixedPo->id, 'product_id' => $this->product->id, 'currency_id' => $usd->id,
            'quantity' => 1, 'unit_price' => 10, 'subtotal' => 10, 'tax' => 0, 'total' => 10,
        ]);
        $itemIdr = PurchaseOrderItem::create([
            'purchase_order_id' => $mixedPo->id, 'product_id' => $otherProduct->id, 'currency_id' => $this->currency->id,
            'quantity' => 1, 'unit_price' => 50000, 'subtotal' => 50000, 'tax' => 0, 'total' => 50000,
        ]);

        $grn = PurchaseReceipt::create([
            'receipt_number' => 'GRN-MIX-' . uniqid(),
            'purchase_order_id' => $mixedPo->id, 'warehouse_id' => $this->warehouse->id, 'cabang_id' => $this->cabang->id,
            'received_by' => $this->user->id, 'currency_id' => $usd->id, 'receipt_date' => now()->subDay(), 'status' => 'completed',
        ]);
        PurchaseReceiptItem::create([
            'purchase_receipt_id' => $grn->id, 'purchase_order_item_id' => $itemUsd->id, 'product_id' => $this->product->id,
            'qty_received' => 1, 'qty_accepted' => 1, 'qty_rejected' => 0, 'warehouse_id' => $this->warehouse->id,
        ]);
        PurchaseReceiptItem::create([
            'purchase_receipt_id' => $grn->id, 'purchase_order_item_id' => $itemIdr->id, 'product_id' => $otherProduct->id,
            'qty_received' => 1, 'qty_accepted' => 1, 'qty_rejected' => 0, 'warehouse_id' => $this->warehouse->id,
        ]);

        $res = $this->actingAs($this->user)->getJson(route('pembelian.invoices.receipt-details', ['receipt_ids' => [$grn->id]]));
        $res->assertStatus(422)->assertJsonPath('success', false);
    }
}
