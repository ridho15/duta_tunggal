<?php

/**
 * Lima5C 30 Des 2026: draf Nota Kredit tidak bisa diterbitkan peran yang sudah dicentang (403 dari pemeriksaan izin lama).
 * Pembuat draf: Kasir; penyetuju: Sales Manager, Finance Manager, Owner/Super Admin, atau peran yang dicentang "Setujui & Terbitkan".
 */

use App\Models\CreditNote;
use App\Models\User;
use App\Services\CreditNoteService;
use App\Support\Access;
use App\Support\AccessDefaults;
use App\Support\AccessManager;
use Spatie\Permission\Models\Role;

const CN_ACC_VIEW = ['penjualan.credit-notes.view'];

beforeEach(fn () => config(['sales.controls.credit_notes' => true]));

function cnAccUser(array $ctx, string $role, ?array $keys = null): User
{
    $r = Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    $keys === null ? AccessDefaults::installFor($r) : AccessManager::saveRoleKeys($r, $keys);
    $u = User::factory()->create(['cabang_id' => $ctx['cabang']->id]);
    $u->assignRole($r);
    Access::flush();

    return $u;
}

function cnAccDraft(array $ctx, User $maker, int $qty = 1): CreditNote
{
    [$invoice, $item] = ctlCreditInvoice($ctx);

    return app(CreditNoteService::class)->draft($invoice, CreditNote::TYPE_RETURN, [$item->id => $qty], 'Barang dikembalikan sebagian', actor: $maker);
}

it('Sales Manager, Finance Manager, dan peran yang ditunjuk bisa menerbitkan draf buatan Kasir', function (string $role, ?array $keys, bool $rules) {
    config(['sales.controls.approval_rules' => $rules]);
    $ctx = stkContext();
    AccessDefaults::ensurePermissions();
    $cn = cnAccDraft($ctx, cnAccUser($ctx, 'Kasir'));

    $this->actingAs(cnAccUser($ctx, $role, $keys))->get(route('penjualan.credit-notes.show', $cn))->assertOk()->assertSee('showIssueModal = true', false);
    $this->post(route('penjualan.credit-notes.issue', $cn), ['excess_settlement' => 'deposit'])->assertSessionHasNoErrors()->assertRedirect();
    expect($cn->fresh()->status)->toBe('issued');
})->with([
    'Sales Manager' => ['Sales Manager', null],
    'Finance Manager' => ['Finance Manager', null],
    'peran ditunjuk' => ['GENERAL AFFAIR XXX', [...CN_ACC_VIEW, 'penjualan.credit-notes.approve']],
])->with(['aturan nominal mati' => false, 'aturan nominal hidup' => true]);

it('Kasir bisa membuat draf, tetapi tidak menerbitkan; tombol diganti keterangan', function () {
    $ctx = stkContext();
    AccessDefaults::ensurePermissions();
    $kasir = cnAccUser($ctx, 'Kasir');
    $cn = cnAccDraft($ctx, $kasir);

    $this->actingAs($kasir)->get(route('penjualan.credit-notes.create'))->assertOk();
    $this->get(route('penjualan.credit-notes.show', $cn))->assertOk()->assertDontSee('showIssueModal = true', false)->assertSee('Menunggu diterbitkan oleh');
    $this->post(route('penjualan.credit-notes.issue', $cn))->assertForbidden();
    expect($cn->fresh()->status)->toBe('draft');
});

it('peran ditunjuk tidak ikut mendapat Void', function () {
    $ctx = stkContext();
    AccessDefaults::ensurePermissions();
    $u = cnAccUser($ctx, 'GENERAL AFFAIR XXX', [...CN_ACC_VIEW, 'penjualan.credit-notes.approve', 'penjualan.credit-notes.void']);
    $cn = cnAccDraft($ctx, $ctx['user']);

    $this->actingAs($u)->post(route('penjualan.credit-notes.void', $cn), ['reason' => 'Salah input nota kredit'])->assertForbidden();
});

it('migrasi: hanya peran penyetuju yang mendapat centang baru, bukan semua pemilik centang lama', function () {
    AccessDefaults::ensurePermissions();
    foreach (['Sales Manager', 'Kasir', 'Finance Lama'] as $name) {
        $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'akses:penjualan.credit-notes.issue', 'guard_name' => 'web']);
        $role->syncPermissions([Access::CONFIGURED, 'akses:penjualan.credit-notes.issue']);
    }
    \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'approve credit note', 'guard_name' => 'web']);
    Role::findByName('Finance Lama')->givePermissionTo('approve credit note');
    $kasir = User::factory()->create();
    \Illuminate\Support\Facades\DB::table('user_access_overrides')->insert(['user_id' => $kasir->id, 'access_key' => 'penjualan.credit-notes.issue', 'allowed' => 1]);

    (require database_path('migrations/2026_12_30_100000_add_credit_note_approve_access.php'))->up();

    $has = fn (string $name) => Role::findByName($name)->permissions()->where('name', 'akses:penjualan.credit-notes.approve')->exists();
    expect([$has('Sales Manager'), $has('Kasir'), $has('Finance Lama')])->toBe([true, false, true])
        ->and(Access::allows('penjualan.credit-notes.approve', $kasir->fresh()))->toBeTrue();
});
