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
use App\Models\Supplier;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\VendorPayment;
use App\Models\VendorPaymentDetail;
use App\Models\Warehouse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BladeVendorPaymentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Cabang $cabang;
    protected Supplier $supplier;
    protected Warehouse $warehouse;
    protected Product $product;
    protected Currency $currency;
    protected ChartOfAccount $cashBankCoa;
    protected ChartOfAccount $apCoa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cabang = Cabang::withoutGlobalScopes()->first() ?? Cabang::create([
            'kode' => 'CBG-TEST-VP',
            'nama' => 'Cabang Test VP',
            'alamat' => 'Jl. Test No. 1',
            'status' => true,
        ]);

        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $perms = [
            'view any vendor payment',
            'view vendor payment',
            'create vendor payment',
            'update vendor payment',
            'delete vendor payment',
            'view any invoice',
            'view invoice',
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
            'code' => 'SUP-VP-01',
            'perusahaan' => 'PT Baja Perkasa Mandiri',
            'nama_bank' => 'BCA',
            'nomor_rekening' => '8880192837',
            'tempo_hutang' => 30,
            'cabang_id' => $this->cabang->id,
        ]);

        $this->warehouse = Warehouse::where('status', 1)->first() ?? Warehouse::factory()->create([
            'kode' => 'GDG-VP-01',
            'name' => 'Gudang Utama Test',
            'cabang_id' => $this->cabang->id,
            'status' => 1,
        ]);

        $this->currency = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Indonesian Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);

        $uom = UnitOfMeasure::first() ?? UnitOfMeasure::factory()->create(['name' => 'Pcs', 'abbreviation' => 'pcs']);

        $this->apCoa = ChartOfAccount::firstOrCreate([
            'code' => config('coa.accounts_payable', '21100'),
        ], [
            'name' => 'Hutang Usaha',
            'type' => 'Liability',
            'is_active' => true,
        ]);

        $this->cashBankCoa = ChartOfAccount::firstOrCreate([
            'code' => '11120.001',
        ], [
            'name' => 'Bank BCA Operasional',
            'type' => 'Asset',
            'is_cash_bank' => true,
            'is_active' => true,
        ]);

        $invCoa = ChartOfAccount::firstOrCreate([
            'code' => config('coa.inventory', '11300'),
        ], [
            'name' => 'Persediaan Barang',
            'type' => 'Asset',
            'is_active' => true,
        ]);

        $this->product = Product::first() ?? Product::factory()->create([
            'name' => 'Pipa Baja Seamless 2 Inch',
            'uom_id' => $uom->id,
            'inventory_coa_id' => $invCoa->id,
        ]);
    }

    protected function createPostedInvoice(float $total = 500000): Invoice
    {
        $po = PurchaseOrder::create([
            'po_number' => 'PO-TEST-' . uniqid(),
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'warehouse_id' => $this->warehouse->id,
            'status' => 'approved',
            'order_date' => now()->toDateString(),
            'subtotal' => $total,
            'total_amount' => $total,
        ]);

        $invoice = Invoice::create([
            'invoice_number' => 'INV-TEST-' . uniqid(),
            'supplier_invoice_number' => 'VEND-INV-' . rand(1000, 9999),
            'supplier_id' => $this->supplier->id,
            'from_model_type' => PurchaseOrder::class,
            'from_model_id' => $po->id,
            'cabang_id' => $this->cabang->id,
            'currency_id' => $this->currency->id,
            'exchange_rate' => 1,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(30)->toDateString(),
            'subtotal' => $total,
            'total' => $total,
            'status' => Invoice::STATUS_SENT, // Belum Lunas
        ]);

        AccountPayable::create([
            'invoice_id' => $invoice->id,
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'currency_id' => $this->currency->id,
            'exchange_rate' => 1,
            'total' => $total,
            'paid' => 0,
            'remaining' => $total,
            'status' => 'belum lunas',
        ]);

        return $invoice;
    }

    public function test_payment_index_page_loads_and_displays_kpis(): void
    {
        $response = $this->actingAs($this->user)->get(route('pembelian.payments.index'));

        $response->assertStatus(200);
        $response->assertSee('Pembayaran Hutang Vendor');
        $response->assertSee('Catat Pembayaran Baru');
        $response->assertSee('Total Pembayaran (Aktif)');
        $response->assertSee('Dibayar Bulan Ini');
        $response->assertSee('Total Sisa Hutang (AP)');
    }

    public function test_settled_installment_and_foreign_currency_are_labelled(): void
    {
        $usd = Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'to_rupiah' => 16000]);
        $invoice = $this->createPostedInvoice(1000);
        $invoice->update(['currency_id' => $usd->id, 'exchange_rate' => 16000, 'status' => 'paid']);
        $invoice->accountPayable()->update(['total' => 16000000, 'paid' => 16000000, 'remaining' => 0]);

        // Cicilan pertama (status kumulatif "partial"); sisa faktur dibayar voucher lain.
        $payment = VendorPayment::create([
            'payment_number' => 'LEGACY-VP-TEST-0065',
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'coa_id' => $this->cashBankCoa->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Transfer',
            'currency_id' => $usd->id,
            'exchange_rate' => 16000,
            'total_payment' => 600,
            'total_payment_idr' => 9600000,
            'status' => 'partial',
        ]);
        VendorPaymentDetail::create([
            'vendor_payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'currency_id' => $usd->id,
            'exchange_rate' => 16000,
            'method' => 'Transfer',
            'amount' => 600,
            'amount_idr' => 9600000,
            'coa_id' => $this->cashBankCoa->id,
            'payment_date' => now()->toDateString(),
        ]);

        // Sisa USD 400 dilunasi voucher lain (di V1), faktur kini lunas.
        \Illuminate\Support\Facades\DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'paid']);

        $this->actingAs($this->user)->get(route('pembelian.payments.show', $payment))
            ->assertOk()
            ->assertSee('Cicilan · faktur sudah lunas')
            ->assertSee('Sisa faktur dilunasi lewat pembayaran lain')
            ->assertSee('USD 600,00')
            ->assertSee('USD 1.000,00')
            ->assertSee('9.600.000')
            ->assertDontSee('Menunggu pelunasan penuh');

        $this->actingAs($this->user)->get(route('pembelian.payments.index'))
            ->assertOk()
            ->assertSee('Cicilan · faktur lunas')
            ->assertSee('USD 600,00');

        // Voucher cicilan yang fakturnya sudah lunas pindah ke tab Lunas (Ko Handy 20 Des 2026)
        $this->get(route('pembelian.payments.index', ['tab' => 'paid']))->assertOk()->assertSee('LEGACY-VP-TEST-0065');
        $this->get(route('pembelian.payments.index', ['tab' => 'partial']))->assertOk()->assertDontSee('LEGACY-VP-TEST-0065');

        // Faktur belum lunas: label "Sebagian" tetap.
        \Illuminate\Support\Facades\DB::table('invoices')->where('id', $invoice->id)->update(['status' => 'partially_paid']);
        $this->actingAs($this->user)->get(route('pembelian.payments.show', $payment))
            ->assertOk()
            ->assertDontSee('Cicilan · faktur sudah lunas')
            ->assertSee('Menunggu pelunasan penuh');
        $this->get(route('pembelian.payments.index', ['tab' => 'partial']))->assertOk()->assertSee('LEGACY-VP-TEST-0065');
        $this->get(route('pembelian.payments.index', ['tab' => 'paid']))->assertOk()->assertDontSee('LEGACY-VP-TEST-0065');

        $this->actingAs($this->user)->get(route('pembelian.payments.pdf', $payment))->assertOk();
    }

    public function test_payment_create_page_loads_with_suppliers_and_accounts(): void
    {
        $response = $this->actingAs($this->user)->get(route('pembelian.payments.create'));

        $response->assertStatus(200);
        $response->assertSee('Catat Pembayaran Hutang Vendor');
        $response->assertSee($this->supplier->perusahaan);
        $response->assertSee('Akun Kas / Bank Pengeluar');
    }

    public function test_ajax_supplier_invoices_endpoint_returns_json(): void
    {
        $invoice = $this->createPostedInvoice(750000);

        $response = $this->actingAs($this->user)->getJson(route('pembelian.payments.supplier-invoices', $this->supplier->id));

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'supplier' => ['id', 'code', 'perusahaan', 'target_bank_account'],
            'invoices' => [
                '*' => ['id', 'invoice_number', 'total', 'remaining'],
            ],
        ]);
        $response->assertJsonFragment([
            'id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
        ]);
    }

    public function test_validation_blocks_empty_invoice_selection_or_zero_payment(): void
    {
        $response = $this->actingAs($this->user)->post(route('pembelian.payments.store'), [
            'supplier_id' => $this->supplier->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer',
            'coa_id' => $this->cashBankCoa->id,
            'selected_invoices' => [],
            'allocations' => [],
        ]);

        $response->assertSessionHasErrors(['selected_invoices']);
    }

    public function test_validation_blocks_allocation_exceeding_remaining_ap(): void
    {
        $invoice = $this->createPostedInvoice(500000);

        $response = $this->actingAs($this->user)->post(route('pembelian.payments.store'), [
            'supplier_id' => $this->supplier->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer',
            'coa_id' => $this->cashBankCoa->id,
            'selected_invoices' => [$invoice->id],
            'allocations' => [
                $invoice->id => 9999999, // melebihi 500.000
            ],
        ]);

        $response->assertSessionHasErrors(["allocations.{$invoice->id}"]);
    }

    public function test_can_create_draft_vendor_payment_without_affecting_ap_or_gl(): void
    {
        $invoice = $this->createPostedInvoice(400000);
        $refNum = 'REF-DRAFT-' . uniqid();

        $response = $this->actingAs($this->user)->post(route('pembelian.payments.store'), [
            'action' => 'save_draft',
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer',
            'coa_id' => $this->cashBankCoa->id,
            'target_bank_account' => 'BCA - 1234567890',
            'transfer_reference_number' => $refNum,
            'selected_invoices' => [$invoice->id],
            'allocations' => [
                $invoice->id => 400000,
            ],
            'notes' => 'Pembayaran draft pengadaan baja',
        ]);

        $response->assertRedirect();

        $payment = VendorPayment::where('transfer_reference_number', $refNum)->first();
        $this->assertNotNull($payment);
        $this->assertEquals(VendorPayment::STATUS_DRAFT, $payment->status);
        $this->assertEquals(400000, (float)$payment->total_payment);

        // Pastikan AP belum terpotong karena draft
        $ap = AccountPayable::where('invoice_id', $invoice->id)->first();
        $this->assertEquals(400000, (float)$ap->remaining);

        // Pastikan belum ada jurnal GL
        $this->assertFalse($payment->journalEntries()->exists());
    }

    public function test_can_create_and_directly_post_vendor_payment_with_gl_and_ap(): void
    {
        $invoice = $this->createPostedInvoice(600000);
        $refNum = 'REF-POSTED-' . uniqid();

        $response = $this->actingAs($this->user)->post(route('pembelian.payments.store'), [
            'action' => 'save_and_post',
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer',
            'coa_id' => $this->cashBankCoa->id,
            'target_bank_account' => 'BCA - 1234567890',
            'transfer_reference_number' => $refNum,
            'selected_invoices' => [$invoice->id],
            'allocations' => [
                $invoice->id => 600000,
            ],
        ]);

        $response->assertRedirect();

        $payment = VendorPayment::where('transfer_reference_number', $refNum)->first();
        $this->assertNotNull($payment);
        $this->assertEquals(VendorPayment::STATUS_PAID, $payment->status);

        // Cek AP terpotong lunas
        $ap = AccountPayable::where('invoice_id', $invoice->id)->first();
        $this->assertEquals(0, (float)$ap->remaining);
        $this->assertEquals(600000, (float)$ap->paid);
        $this->assertContains(strtolower((string)$ap->status), ['paid', 'lunas']);

        // Cek Invoice status menjadi paid
        $invoice->refresh();
        $this->assertEquals(Invoice::STATUS_PAID, $invoice->status);

        // Cek Jurnal GL terbentuk: Debit Hutang Dagang, Kredit Kas/Bank
        $this->assertTrue($payment->journalEntries()->exists());
        $debitTotal = (float) $payment->journalEntries()->sum('debit');
        $creditTotal = (float) $payment->journalEntries()->sum('credit');
        $this->assertEquals(600000, $debitTotal);
        $this->assertEquals(600000, $creditTotal);
    }

    /** Ko Handy 29 Nov 2026: hutang = biaya + PPN; PPh 23 dipotong saat bayar → Kas keluar neto, Utang PPh 23, hutang lunas penuh. */
    public function test_pph23_dipotong_saat_bayar_kas_neto_hutang_lunas_penuh(): void
    {
        $pph23Coa = ChartOfAccount::firstOrCreate(['code' => '2120.02'], ['name' => 'Hutang PPh 23', 'type' => 'Liability', 'is_active' => true]);
        $invoice = $this->createPostedInvoice(1110000);   // biaya jasa 1.000.000 + PPN 110.000
        $ref = 'REF-PPH23-' . uniqid();
        $payload = [
            'action' => 'save_and_post', 'supplier_id' => $this->supplier->id, 'cabang_id' => $this->cabang->id,
            'payment_date' => now()->toDateString(), 'payment_method' => 'Bank Transfer', 'coa_id' => $this->cashBankCoa->id,
            'transfer_reference_number' => $ref, 'selected_invoices' => [$invoice->id],
            'allocations' => [$invoice->id => 1110000], 'pph23' => [$invoice->id => 20000],   // 2% × 1.000.000
        ];

        // PPh 23 tidak boleh ≥ nominal, dan tidak dengan Deposit
        $this->actingAs($this->user)->post(route('pembelian.payments.store'), array_merge($payload, ['pph23' => [$invoice->id => 1110000]]))
            ->assertSessionHas('error');
        $this->assertNull(VendorPayment::where('transfer_reference_number', $ref)->first());

        $this->actingAs($this->user)->post(route('pembelian.payments.store'), $payload)->assertRedirect()->assertSessionMissing('error');
        $payment = VendorPayment::where('transfer_reference_number', $ref)->firstOrFail();
        $this->assertEquals(VendorPayment::STATUS_PAID, $payment->status);
        $this->assertEqualsWithDelta(20000, (float) $payment->pph23_total, 0.01);

        $ap = AccountPayable::where('invoice_id', $invoice->id)->first();
        $this->assertEqualsWithDelta(0, (float) $ap->remaining, 0.01, 'hutang lunas penuh');

        $je = $payment->journalEntries()->get();
        $this->assertEqualsWithDelta(1110000, (float) $je->where('coa_id', $this->apCoa->id)->sum('debit'), 0.01);
        $this->assertEqualsWithDelta(1090000, (float) $je->where('coa_id', $this->cashBankCoa->id)->sum('credit'), 0.01, 'kas keluar neto');
        $this->assertEqualsWithDelta(20000, (float) $je->where('coa_id', $pph23Coa->id)->sum('credit'), 0.01);
        $this->assertEqualsWithDelta((float) $je->sum('debit'), (float) $je->sum('credit'), 0.01);

        $this->actingAs($this->user)->get(route('pembelian.payments.show', $payment))->assertOk()->assertSee('PPh 23 dipotong');
        $this->actingAs($this->user)->get(route('pembelian.payments.pdf', $payment))->assertOk();
    }

    public function test_partial_payment_updates_invoice_status_to_partially_paid(): void
    {
        $invoice = $this->createPostedInvoice(1000000);
        $refNum = 'REF-PARTIAL-' . uniqid();

        $response = $this->actingAs($this->user)->post(route('pembelian.payments.store'), [
            'action' => 'save_and_post',
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer',
            'coa_id' => $this->cashBankCoa->id,
            'transfer_reference_number' => $refNum,
            'selected_invoices' => [$invoice->id],
            'allocations' => [
                $invoice->id => 400000, // Cicil 400.000 dari 1.000.000
            ],
        ]);

        $response->assertRedirect();

        $payment = VendorPayment::where('transfer_reference_number', $refNum)->first();
        $this->assertEquals(VendorPayment::STATUS_PARTIAL, $payment->status);

        // Cek AP sisa 600.000
        $ap = AccountPayable::where('invoice_id', $invoice->id)->first();
        $this->assertEquals(600000, (float)$ap->remaining);
        $this->assertEquals(400000, (float)$ap->paid);

        // Cek Invoice status partially_paid
        $invoice->refresh();
        $this->assertEquals(Invoice::STATUS_PARTIALLY_PAID, $invoice->status);
    }

    public function test_can_post_draft_vendor_payment(): void
    {
        $invoice = $this->createPostedInvoice(300000);

        $payment = VendorPayment::create([
            'payment_number' => VendorPayment::generatePaymentNumber(),
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Cash',
            'coa_id' => $this->cashBankCoa->id,
            'selected_invoices' => [$invoice->id],
            'invoice_receipts' => [$invoice->id => 300000],
            'total_payment' => 300000,
            'status' => VendorPayment::STATUS_DRAFT,
        ]);

        VendorPaymentDetail::create([
            'vendor_payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'method' => 'Cash',
            'amount' => 300000,
            'amount_idr' => 300000,
            'coa_id' => $this->cashBankCoa->id,
            'payment_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($this->user)->post(route('pembelian.payments.post', $payment->id));

        $response->assertRedirect();

        $payment->refresh();
        $this->assertEquals(VendorPayment::STATUS_PAID, $payment->status);

        $ap = AccountPayable::where('invoice_id', $invoice->id)->first();
        $this->assertEquals(0, (float)$ap->remaining);
    }

    public function test_show_page_renders_stepper_and_tabs(): void
    {
        $invoice = $this->createPostedInvoice(250000);
        $paymentNumber = 'VP-SHOW-' . uniqid();

        $payment = VendorPayment::create([
            'payment_number' => $paymentNumber,
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer',
            'coa_id' => $this->cashBankCoa->id,
            'selected_invoices' => [$invoice->id],
            'invoice_receipts' => [$invoice->id => 250000],
            'total_payment' => 250000,
            'status' => VendorPayment::STATUS_PAID,
        ]);

        VendorPaymentDetail::create([
            'vendor_payment_id' => $payment->id,
            'invoice_id' => $invoice->id,
            'method' => 'Bank Transfer',
            'amount' => 250000,
            'amount_idr' => 250000,
            'coa_id' => $this->cashBankCoa->id,
            'payment_date' => now()->toDateString(),
        ]);

        $response = $this->actingAs($this->user)->get(route('pembelian.payments.show', $payment->id));

        $response->assertStatus(200);
        $response->assertSee($paymentNumber);
        $response->assertSee('1. Draft Dibuat');
        $response->assertSee('2. Posting Buku Besar');
        $response->assertSee('Faktur yang Dilunasi');
    }

    public function test_draft_payment_can_be_edited_and_deleted(): void
    {
        $invoice = $this->createPostedInvoice(200000);
        $paymentNumber = 'VP-EDIT-' . uniqid();

        $payment = VendorPayment::create([
            'payment_number' => $paymentNumber,
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Cash',
            'coa_id' => $this->cashBankCoa->id,
            'selected_invoices' => [$invoice->id],
            'invoice_receipts' => [$invoice->id => 200000],
            'total_payment' => 200000,
            'status' => VendorPayment::STATUS_DRAFT,
        ]);

        // Edit page loads
        $response = $this->actingAs($this->user)->get(route('pembelian.payments.edit', $payment->id));
        $response->assertStatus(200);

        // Delete draft payment
        $delResponse = $this->actingAs($this->user)->delete(route('pembelian.payments.destroy', $payment->id));
        $delResponse->assertRedirect(route('pembelian.payments.index'));

        $this->assertSoftDeleted('vendor_payments', ['id' => $payment->id]);
    }

    public function test_posted_payment_cannot_be_deleted_directly(): void
    {
        $invoice = $this->createPostedInvoice(350000);
        $paymentNumber = 'VP-NODEL-' . uniqid();

        $payment = VendorPayment::create([
            'payment_number' => $paymentNumber,
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer',
            'coa_id' => $this->cashBankCoa->id,
            'selected_invoices' => [$invoice->id],
            'invoice_receipts' => [$invoice->id => 350000],
            'total_payment' => 350000,
            'status' => VendorPayment::STATUS_PAID,
        ]);

        $response = $this->actingAs($this->user)->delete(route('pembelian.payments.destroy', $payment->id));

        $response->assertSessionHas('error');
        $this->assertDatabaseHas('vendor_payments', ['id' => $payment->id, 'deleted_at' => null]);
    }

    public function test_can_cancel_posted_payment_with_ap_and_gl_reversal(): void
    {
        $invoice = $this->createPostedInvoice(500000);
        $cancelRef = 'REF-CANCEL-' . uniqid();

        $this->actingAs($this->user)->post(route('pembelian.payments.store'), [
            'action' => 'save_and_post',
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer',
            'coa_id' => $this->cashBankCoa->id,
            'transfer_reference_number' => $cancelRef,
            'selected_invoices' => [$invoice->id],
            'allocations' => [
                $invoice->id => 500000,
            ],
        ]);

        $payment = VendorPayment::where('transfer_reference_number', $cancelRef)->first();
        $this->assertEquals(VendorPayment::STATUS_PAID, $payment->status);

        // Cancel payment
        $response = $this->actingAs($this->user)->post(route('pembelian.payments.cancel', $payment->id), [
            'cancel_reason' => 'Salah rekening tujuan transfer vendor',
        ]);

        $response->assertRedirect();

        $payment->refresh();
        $this->assertEquals(VendorPayment::STATUS_CANCELLED, $payment->status);

        // AP saldo harus kembali ke 500.000 (belum lunas)
        $ap = AccountPayable::where('invoice_id', $invoice->id)->first();
        $this->assertEquals(500000, (float)$ap->remaining);
        $this->assertEquals(0, (float)$ap->paid);

        // Jurnal GL tidak dihapus (jejak audit), melainkan dibalik: saldo bersih nol & tidak ada baris terhapus.
        $lines = $payment->journalEntries()->get();
        $this->assertTrue($lines->where('is_reversal', true)->isNotEmpty());
        $this->assertEquals(0.0, round((float) $lines->sum('debit') - (float) $lines->sum('credit'), 2));
        foreach ($lines->groupBy('coa_id') as $coaLines) {
            $this->assertEquals(0.0, round((float) $coaLines->sum('debit') - (float) $coaLines->sum('credit'), 2));
        }
        $this->assertSame(0, \App\Models\JournalEntry::onlyTrashed()->where('source_type', VendorPayment::class)->where('source_id', $payment->id)->count());
    }

    public function test_stream_vendor_payment_pdf(): void
    {
        $invoice = $this->createPostedInvoice(150000);
        $paymentNumber = 'VP-PDF-' . uniqid();

        $payment = VendorPayment::create([
            'payment_number' => $paymentNumber,
            'supplier_id' => $this->supplier->id,
            'cabang_id' => $this->cabang->id,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'Bank Transfer',
            'coa_id' => $this->cashBankCoa->id,
            'selected_invoices' => [$invoice->id],
            'invoice_receipts' => [$invoice->id => 150000],
            'total_payment' => 150000,
            'status' => VendorPayment::STATUS_PAID,
        ]);

        $response = $this->actingAs($this->user)->get(route('pembelian.payments.pdf', $payment->id));

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'application/pdf');

        \App\Models\CashBankAccount::create(['name' => 'Rek Operasional', 'bank_name' => 'BCA', 'account_number' => '7770001112', 'coa_id' => $this->cashBankCoa->id]);
        $html = view('pembelian.payment.pdf', ['payment' => $payment->fresh(), 'company' => app(\App\Services\DocumentPrintBuilder::class)->company(null, false)])->render();
        $this->assertStringContainsString('Rekening Kita', $html);
        $this->assertStringContainsString('BCA 7770001112', $html);
        $this->assertStringContainsString('Tanggal Dana Dikirim', $html);
    }
}
