<?php

namespace Tests\Feature\Purchasing;

use App\Models\AccountPayable;
use App\Models\Cabang;
use App\Models\ChartOfAccount;
use App\Models\Currency;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderCurrency;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\VendorPayment;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Verifikasi residual risk docs/HANDOFF.md #28 di sisi Pembelian:
 * Saat user tanpa cabang (cabang_id = null) dan cabangs.id = 1 tidak ada di DB (seperti production setelah migrasi 2belas),
 * PO, GRN, Observer Retur Otomatis, Purchase Return, dan Vendor Payment tidak boleh crash akibat fallback `?? 1`.
 */
class PurchaseCabangInheritanceTest extends TestCase
{
    use RefreshDatabase;

    protected Cabang $cabangDua;
    protected User $userTanpaCabang;
    protected Supplier $supplier;
    protected Warehouse $warehouse;
    protected Product $product;
    protected Currency $currency;
    protected ChartOfAccount $cashCoa;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            ['1111', 'Kas', 'Asset'],
            ['1140.10', 'Persediaan Barang', 'Asset'],
            ['2100.20', 'Biaya Pembelian Belum Ditagih', 'Liability'],
            ['2110', 'Hutang Dagang', 'Liability'],
        ] as [$code, $name, $type]) {
            ChartOfAccount::firstOrCreate(['code' => $code], [
                'name' => $name,
                'type' => $type,
                'is_active' => true,
            ]);
        }
        $this->cashCoa = ChartOfAccount::where('code', '1111')->firstOrFail();

        // Pastikan ID 1 tidak ada (hanya cabang kedua ber-ID > 1 yang tersedia).
        $cabangSatu = Cabang::create([
            'kode' => 'CBG-SATU',
            'nama' => 'Cabang Satu Dihapus',
            'alamat' => 'Jl. Lama',
            'status' => true,
        ]);
        $this->cabangDua = Cabang::create([
            'kode' => 'CBG-DUA',
            'nama' => 'Cabang Dua Aktif',
            'alamat' => 'Jl. Aktif No. 2',
            'status' => true,
        ]);
        $cabangSatu->forceDelete();

        Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);

        $this->userTanpaCabang = User::factory()->create([
            'cabang_id' => null,
            'manage_type' => ['all'],
        ]);
        $this->userTanpaCabang->assignRole('Super Admin');

        $this->warehouse = Warehouse::create([
            'kode' => 'GDG-DUA',
            'name' => 'Gudang Cabang Dua',
            'location' => 'Jakarta',
            'cabang_id' => $this->cabangDua->id,
            'status' => 1,
        ]);

        $this->supplier = Supplier::factory()->create([
            'code' => 'SUP-DUA-01',
            'perusahaan' => 'PT Supplier Cabang Dua',
            'cabang_id' => $this->cabangDua->id,
        ]);

        $category = ProductCategory::firstOrCreate(['kode' => 'CAT-01'], ['name' => 'Umum']);
        $uom = UnitOfMeasure::firstOrCreate(['abbreviation' => 'pcs'], ['name' => 'Pcs']);
        $this->currency = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);

        $this->product = Product::create([
            'sku' => 'PRD-PUR-CAB2',
            'name' => 'Produk Pembelian Cabang Dua',
            'sell_price' => 150000,
            'cost_price' => 100000,
            'product_category_id' => $category->id,
            'uom_id' => $uom->id,
            'is_active' => true,
            'cabang_id' => $this->cabangDua->id,
            'kode_merk' => 'TST',
            'tipe_pajak' => 'Non Pajak',
            'pajak' => 0,
            'biaya' => 0,
            'item_value' => 100000,
            'jumlah_kelipatan_gudang_besar' => 1,
            'jumlah_jual_kategori_banyak' => 1,
        ]);

        InventoryStock::updateOrCreate(
            ['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'rak_id' => null],
            ['qty_available' => 10, 'qty_reserved' => 0]
        );
    }

    public function test_purchase_order_and_receipt_and_return_and_payment_inherit_valid_cabang_without_id_1(): void
    {
        // 1. PO store oleh user tanpa cabang ketika cabang_id dikosongkan memakai cabang aktif yang ada (bukan ?? 1)
        $this->actingAs($this->userTanpaCabang)
            ->post(route('pembelian.po.store'), [
                'supplier_id' => $this->supplier->id,
                'warehouse_id' => $this->warehouse->id,
                'order_date' => now()->format('Y-m-d'),
                'action' => 'save_and_approve',
                'items' => [[
                    'product_id' => $this->product->id,
                    'quantity' => 5,
                    'unit_price' => 100000,
                    'discount' => 0,
                    'tax' => 0,
                    'tipe_pajak' => 'none',
                    'currency_id' => $this->currency->id,
                ]],
            ])
            ->assertSessionHasNoErrors();

        $po = PurchaseOrder::latest('id')->first();
        $this->assertNotNull($po);
        $this->assertSame($this->cabangDua->id, (int) $po->cabang_id);

        $poItem = $po->purchaseOrderItem()->firstOrFail();

        // 2. GRN store oleh user tanpa cabang mewarisi cabang_id milik PO (cabangDua) tanpa ?? 1
        $this->actingAs($this->userTanpaCabang)
            ->post(route('gudang.penerimaan.store'), [
                'purchase_order_id' => $po->id,
                'receipt_date' => now()->format('Y-m-d'),
                'action' => 'save_and_confirm',
                'items' => [[
                    'purchase_order_item_id' => $poItem->id,
                    'product_id' => $this->product->id,
                    'warehouse_id' => $this->warehouse->id,
                    'qty_received' => 5,
                    'qty_accepted' => 5,
                    'qty_rejected' => 0,
                ]],
            ])
            ->assertSessionHasNoErrors();

        $receipt = PurchaseReceipt::latest('id')->first();
        $this->assertNotNull($receipt);
        $this->assertSame($this->cabangDua->id, (int) $receipt->cabang_id);

        $receiptItem = $receipt->purchaseReceiptItem()->firstOrFail();

        // 3. PurchaseReturnController::store mewarisi cabang dari GRN saat user tanpa cabang & cabang_id tidak dikirim
        $this->actingAs($this->userTanpaCabang)
            ->post(route('pembelian.returns.store'), [
                'supplier_id' => $this->supplier->id,
                'purchase_receipt_id' => $receipt->id,
                'return_date' => now()->format('Y-m-d'),
                'action' => 'save_draft',
                'items' => [[
                    'purchase_receipt_item_id' => $receiptItem->id,
                    'product_id' => $this->product->id,
                    'qty_returned' => 1,
                    'unit_price' => 100000,
                    'reason' => 'Cacat kemasan',
                ]],
            ])
            ->assertSessionHasNoErrors();

        $returnDoc = PurchaseReturn::latest('id')->first();
        $this->assertNotNull($returnDoc);
        $this->assertSame($this->cabangDua->id, (int) $returnDoc->cabang_id);

        // 4. VendorPaymentController::store mewarisi cabang dari Invoice saat user tanpa cabang
        $invoice = Invoice::create([
            'invoice_number' => 'PINV-CAB2-' . uniqid(),
            'from_model_type' => PurchaseOrder::class,
            'from_model_id' => $po->id,
            'purchase_order_ids' => [$po->id],
            'purchase_receipts' => [$receipt->id],
            'supplier_id' => $this->supplier->id,
            'supplier_name' => $this->supplier->perusahaan,
            'invoice_date' => now(),
            'due_date' => now()->addDays(30),
            'cabang_id' => $this->cabangDua->id,
            'currency_id' => $this->currency->id,
            'exchange_rate' => 1,
            'subtotal' => 500000,
            'dpp' => 500000,
            'tax' => 0,
            'total' => 500000,
            'status' => Invoice::STATUS_SENT,
        ]);
        AccountPayable::create([
            'invoice_id' => $invoice->id,
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabangDua->id,
            'total' => 500000,
            'paid' => 0,
            'remaining' => 500000,
            'status' => 'Belum Lunas',
        ]);

        $this->actingAs($this->userTanpaCabang)
            ->post(route('pembelian.payments.store'), [
                'supplier_id' => $this->supplier->id,
                'payment_date' => now()->format('Y-m-d'),
                'payment_method' => 'Cash',
                'coa_id' => $this->cashCoa->id,
                'selected_invoices' => [$invoice->id],
                'allocations' => [$invoice->id => 100000],
                'action' => 'save_draft',
            ])
            ->assertSessionHasNoErrors();

        $payment = VendorPayment::latest('id')->first();
        $this->assertNotNull($payment);
        $this->assertSame($this->cabangDua->id, (int) $payment->cabang_id);
    }

    public function test_observer_auto_return_and_missing_cabang_guard_do_not_crash_with_id_1(): void
    {
        // Observer berjalan di CLI/job (Auth::user() === null) dan cabangs.id = 1 tidak ada
        Auth::logout();

        $po = PurchaseOrder::create([
            'po_number' => 'PO-OBS-CAB2-' . uniqid(),
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'order_date' => now(),
            'status' => 'approved',
            'cabang_id' => $this->cabangDua->id,
            'currency_id' => $this->currency->id,
            'total_amount' => 200000,
        ]);
        PurchaseOrderCurrency::create([
            'purchase_order_id' => $po->id,
            'currency_id' => $this->currency->id,
            'nominal' => 1,
        ]);
        $poItem = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'product_id' => $this->product->id,
            'quantity' => 2,
            'unit_price' => 100000,
            'currency_id' => $this->currency->id,
        ]);
        $receipt = PurchaseReceipt::create([
            'receipt_number' => 'GRN-OBS-CAB2-' . uniqid(),
            'purchase_order_id' => $po->id,
            'receipt_date' => now(),
            'received_by' => $this->userTanpaCabang->id,
            'status' => 'draft',
            'cabang_id' => null,
            'currency_id' => $this->currency->id,
        ]);

        PurchaseReceiptItem::create([
            'purchase_receipt_id' => $receipt->id,
            'purchase_order_item_id' => $poItem->id,
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'qty_received' => 2,
            'qty_accepted' => 1,
            'qty_rejected' => 1,
            'reason_rejected' => 'Rusak saat kirim',
            'status' => 'pending',
        ]);

        $autoReturn = PurchaseReturn::where('purchase_receipt_id', $receipt->id)->first();
        $this->assertNotNull($autoReturn);
        $this->assertSame($this->cabangDua->id, (int) $autoReturn->cabang_id);

        // Kontrol negatif: GRN store tanpa cabang di PO/item/produk, payload, dan user ditolak bersih (bukan FK 23000)
        $prodTanpaCabang = Product::create([
            'sku' => 'PRD-NOCAB-PUR',
            'name' => 'Produk Tanpa Cabang',
            'sell_price' => 150000,
            'cost_price' => 100000,
            'product_category_id' => $this->product->product_category_id,
            'uom_id' => $this->product->uom_id,
            'is_active' => true,
            'cabang_id' => null,
            'kode_merk' => 'TST',
            'tipe_pajak' => 'Non Pajak',
            'pajak' => 0,
            'biaya' => 0,
            'item_value' => 100000,
            'jumlah_kelipatan_gudang_besar' => 1,
            'jumlah_jual_kategori_banyak' => 1,
        ]);
        $poTanpaCabang = PurchaseOrder::create([
            'po_number' => 'PO-NOCAB-' . uniqid(),
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'order_date' => now(),
            'status' => 'approved',
            'cabang_id' => null,
            'currency_id' => $this->currency->id,
            'total_amount' => 100000,
        ]);
        $poItemTanpaCabang = PurchaseOrderItem::create([
            'purchase_order_id' => $poTanpaCabang->id,
            'product_id' => $prodTanpaCabang->id,
            'quantity' => 1,
            'unit_price' => 100000,
            'currency_id' => $this->currency->id,
        ]);

        $countBefore = PurchaseReceipt::count();
        $this->actingAs($this->userTanpaCabang)
            ->from(route('gudang.penerimaan.create'))
            ->post(route('gudang.penerimaan.store'), [
                'purchase_order_id' => $poTanpaCabang->id,
                'receipt_date' => now()->format('Y-m-d'),
                'action' => 'save_draft',
                'items' => [[
                    'purchase_order_item_id' => $poItemTanpaCabang->id,
                    'product_id' => $prodTanpaCabang->id,
                    'warehouse_id' => $this->warehouse->id,
                    'qty_received' => 1,
                    'qty_accepted' => 1,
                    'qty_rejected' => 0,
                ]],
            ])
            ->assertRedirect(route('gudang.penerimaan.create'))
            ->assertSessionHasErrors('cabang_id');

        $this->assertSame($countBefore, PurchaseReceipt::count());
    }
}
