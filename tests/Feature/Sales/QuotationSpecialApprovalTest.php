<?php

/**
 * Lima5C 29 Des 2026: peran buatan Owner yang dicentang sebagai penyetuju tidak mendapat tombol Setujui, karena centang memberi
 * izin "response quotation" sedangkan Policy memeriksa "approve quotation". Sekalian: tempo di luar Master Customer = perlu approval khusus.
 */

use App\Models\ApprovalOverride;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use App\Services\QuotationAutoApproval;
use App\Services\SalesOrderService;
use App\Support\Access;
use App\Support\AccessManager;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->ctx = stkContext();
    $this->ctx['customer']->update(['tempo_kredit' => 14]);
    $this->ctx['product']->update(['sell_price' => 80000, 'cost_price' => 10000, 'harga_batas' => 64000]);
    foreach (['approve quotation', 'reject quotation', 'request-approve quotation'] as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    }
});

function spcUser(array $ctx, string $role, array $keys): User
{
    $r = Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    AccessManager::saveRoleKeys($r, $keys);
    $u = User::factory()->create(['cabang_id' => $ctx['cabang']->id]);
    $u->assignRole($r);
    Access::flush();

    return $u;
}

function spcQuotation(array $ctx, float $price = 80000, int $tempo = 14): Quotation
{
    $q = Quotation::create(['quotation_number' => 'QO-SPC-' . uniqid(), 'customer_id' => $ctx['customer']->id, 'cabang_id' => $ctx['cabang']->id, 'date' => now(),
        'valid_until' => now()->addDays(30), 'currency_id' => $ctx['idr']->id, 'exchange_rate' => 1, 'status' => 'request_approve', 'tempo_pembayaran' => $tempo, 'created_by' => $ctx['user']->id]);
    QuotationItem::create(['quotation_id' => $q->id, 'product_id' => $ctx['product']->id, 'quantity' => 1, 'unit_price' => $price]);

    return $q;
}

const SPC_VIEW = ['penjualan.quotations.view'];

it('peran buatan Owner: centang penyetuju khusus memunculkan tombol dan bisa menyetujui harga di bawah batas', function (array $keys, bool $rules) {
    config(['sales.controls.approval_rules' => $rules]);
    $u = spcUser($this->ctx, 'GENERAL AFFAIR XXX', [...SPC_VIEW, ...$keys]);
    $q = spcQuotation($this->ctx, 50000);

    $this->actingAs($u)->get(route('penjualan.quotations.show', $q))->assertOk()->assertSee('Setujui (Approve)')->assertSee('<span>Tolak</span>', false);
    $this->post(route('penjualan.quotations.approve', $q))->assertSessionHasNoErrors()->assertRedirect();
    expect($q->fresh()->status)->toBe('approve');
})->with([
    'dua centang' => [['penjualan.quotations.approve', 'penjualan.quotations.approve-below-floor']],
    'hanya centang khusus' => [['penjualan.quotations.approve-below-floor']],
])->with(['aturan nominal mati' => false, 'aturan nominal hidup' => true]);

it('centang tersimpan sebelum perbaikan (tanpa izin teknis) tetap berlaku tanpa simpan ulang', function () {
    $u = spcUser($this->ctx, 'GENERAL AFFAIR XXX', [...SPC_VIEW, 'penjualan.quotations.approve', 'penjualan.quotations.approve-below-floor']);
    $u->roles->first()->revokePermissionTo(['approve quotation', 'reject quotation']);
    Access::flush();

    $this->actingAs($u->fresh())->get(route('penjualan.quotations.show', spcQuotation($this->ctx, 50000)))->assertOk()->assertSee('Setujui (Approve)');
});

it('hanya Approve / Tolak: harga dan tempo normal boleh, di bawah batas atau tempo berbeda tidak; tanpa centang tidak ada tombol', function () {
    $u = spcUser($this->ctx, 'Penyetuju Biasa', [...SPC_VIEW, 'penjualan.quotations.approve']);
    $this->actingAs($u);
    $this->get(route('penjualan.quotations.show', spcQuotation($this->ctx)))->assertSee('Setujui (Approve)');
    $this->get(route('penjualan.quotations.show', spcQuotation($this->ctx, 50000)))->assertDontSee('Setujui (Approve)');
    $longer = spcQuotation($this->ctx, 80000, 60);
    $this->get(route('penjualan.quotations.show', $longer))->assertDontSee('Setujui (Approve)')->assertSee('Berbeda dari Master Customer (14 hari)');
    $this->post(route('penjualan.quotations.approve', $longer))->assertForbidden();

    $this->actingAs(spcUser($this->ctx, 'Pelihat', SPC_VIEW))->get(route('penjualan.quotations.show', spcQuotation($this->ctx)))->assertOk()->assertDontSee('Setujui (Approve)');
});

it('tempo berbeda dari master (lebih lama atau salah ketik) tidak disetujui otomatis; yang sama tetap otomatis', function () {
    $auto = app(QuotationAutoApproval::class);
    expect($auto->reasonFor(spcQuotation($this->ctx)))->not->toBeNull()
        ->and($auto->reasonFor(spcQuotation($this->ctx, 80000, 60)))->toBeNull()
        ->and($auto->reasonFor(spcQuotation($this->ctx, 80000, 1)))->toBeNull();
});

it('tempo khusus yang disetujui tercatat di Laporan Bypass dan dipakai SO; SO lain mengikuti master terbaru', function () {
    $u = spcUser($this->ctx, 'GENERAL AFFAIR XXX', [...SPC_VIEW, 'penjualan.quotations.approve-below-floor']);
    $q = spcQuotation($this->ctx, 80000, 60);
    $this->actingAs($u)->post(route('penjualan.quotations.approve', $q))->assertSessionHasNoErrors();

    $q->refresh();
    expect($q->tempo_khusus)->toBeTrue()
        ->and(ApprovalOverride::where('document_id', $q->id)->get()->pluck('context.kind')->all())->toBe(['custom_tempo'])
        ->and(SalesOrderService::tempoFor($this->ctx['customer']->fresh(), $q))->toBe(60);

    [$so] = stkSaleOrder($this->ctx, 1);
    $this->ctx['customer']->update(['tempo_kredit' => 21]);
    expect($so->fresh()->tempoBerlaku())->toBe(21);
});
