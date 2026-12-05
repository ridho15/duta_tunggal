<?php

/**
 * Invoice penjualan PPN 0% (Ko Handy 5 Des 2026): customer berfasilitas bebas PPN (kawasan berikat, BUMN, bendahara negara).
 * Hanya Owner / Super Admin / Accounting / Finance Manager (+ duplikatnya). DPP tetap, PPN tidak ditagih, alasan wajib.
 */

use App\Models\ChartOfAccount;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SuratJalan;
use App\Models\User;
use App\Support\AccessManager;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

function ppxSetup($test): array
{
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    ChartOfAccount::firstOrCreate(['code' => '2120.06'], ['name' => 'PPN Keluaran', 'type' => 'Liability', 'is_active' => true]);
    stkSetStock($ctx['product'], $ctx['warehouse'], 30);
    [$so, $soItem] = stkSaleOrder($ctx, 10, [], ['tax' => 11, 'tipe_pajak' => 'Eksklusif']);   // DPP 100.000, PPN 11.000
    $do = stkDeliveryOrder($ctx, $so, $soItem, 10, 'approved');
    $test->actingAs($ctx['user'])->post(route('penjualan.sj.store'), [
        'delivery_order_ids' => [$do->id], 'issued_at' => now()->toDateString(),
        'delivery_method' => 'ekspedisi', 'expedition_name' => 'JNE Uji', 'cabang_id' => $ctx['cabang']->id,
    ])->assertSessionHasNoErrors();
    $ctx['sj'] = SuratJalan::latest('id')->firstOrFail();

    return $ctx;
}

function ppxPpnCredit(Invoice $inv): float
{
    return (float) JournalEntry::withoutGlobalScopes()->join('chart_of_accounts as c', 'c.id', '=', 'journal_entries.coa_id')
        ->where('journal_entries.source_type', Invoice::class)->where('journal_entries.source_id', $inv->id)
        ->where('c.code', '2120.06')->sum(DB::raw('journal_entries.credit'));
}

function ppxPayload(array $ctx, array $extra = []): array
{
    return array_merge([
        'surat_jalan_ids' => [$ctx['sj']->id], 'invoice_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(), 'cabang_id' => $ctx['cabang']->id,
    ], $extra);
}

function ppxRoleUser(array $ctx, string $name, ?string $base = null): User
{
    $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    if ($base) {
        $role->forceFill(['base_role' => $base])->save();
    }
    AccessManager::saveRoleKeys($role, ['penjualan.invoices.view', 'penjualan.invoices.create', 'penjualan.invoices.ppn']);
    $user = User::factory()->create(['cabang_id' => $ctx['cabang']->id]);
    $user->assignRole($role);

    return $user;
}

it('PPN 0%: DPP tetap, PPN 0, total = DPP, alasan tersimpan, tanpa jurnal PPN Keluaran', function () {
    $ctx = ppxSetup($this);
    $this->post(route('penjualan.invoices.store'), ppxPayload($ctx, ['ppn_mode' => 'zero', 'ppn_exempt_reason' => 'Kawasan Berikat']))
        ->assertSessionHasNoErrors();

    $inv = Invoice::latest('id')->firstOrFail();
    expect((float) $inv->dpp)->toBe(100000.0)
        ->and((float) $inv->tax)->toBe(0.0)
        ->and((float) $inv->total)->toBe(100000.0)
        ->and((float) $inv->ppn_rate)->toBe(0.0)
        ->and((float) $inv->dpp_nilai_lain)->toBe(0.0)
        ->and($inv->ppn_exempt_reason)->toBe('Kawasan Berikat')
        ->and((float) $inv->invoiceItem->sum('tax_amount'))->toBe(0.0);

    expect(ppxPpnCredit($inv))->toBe(0.0);

    $this->get(route('penjualan.invoices.show', $inv))->assertOk()->assertSee('PPN 0%: Kawasan Berikat');
});

it('tanpa pilihan PPN: tetap sesuai SO (PPN 11.000)', function () {
    $ctx = ppxSetup($this);
    $this->post(route('penjualan.invoices.store'), ppxPayload($ctx))->assertSessionHasNoErrors();

    $inv = Invoice::latest('id')->firstOrFail();
    expect((float) $inv->tax)->toBe(11000.0)->and((float) $inv->total)->toBe(111000.0)->and($inv->ppn_exempt_reason)->toBeNull()
        ->and(ppxPpnCredit($inv))->toBe(11000.0);
});

it('PPN 0% tanpa alasan, atau Lainnya tanpa keterangan, ditolak dengan solusi', function () {
    $ctx = ppxSetup($this);
    $this->post(route('penjualan.invoices.store'), ppxPayload($ctx, ['ppn_mode' => 'zero']))
        ->assertSessionHasErrors(['ppn_exempt_reason' => 'Alasan PPN 0% belum dipilih. Solusi: pilih Kawasan Berikat, BUMN, Bendahara Negara, atau Lainnya.']);
    $this->post(route('penjualan.invoices.store'), ppxPayload($ctx, ['ppn_mode' => 'zero', 'ppn_exempt_reason' => 'Lainnya']))
        ->assertSessionHasErrors('ppn_exempt_note');
    expect(Invoice::count())->toBe(0);

    $this->post(route('penjualan.invoices.store'), ppxPayload($ctx, ['ppn_mode' => 'zero', 'ppn_exempt_reason' => 'Lainnya', 'ppn_exempt_note' => 'SKB PPN No. 12']))
        ->assertSessionHasNoErrors();
    expect(Invoice::latest('id')->first()->ppn_exempt_reason)->toBe('Lainnya: SKB PPN No. 12');
});

it('hanya Accounting / Finance Manager (+ duplikat) bisa PPN 0%; Sales ditolak 403, pilihan tidak tampil, centang tidak bisa diberikan', function () {
    $ctx = ppxSetup($this);

    $sales = ppxRoleUser($ctx, 'Sales');
    expect(AccessManager::roleKeys(Role::findByName('Sales')))->not->toContain('penjualan.invoices.ppn');
    $this->actingAs($sales)->get(route('penjualan.invoices.create'))->assertOk()->assertDontSee('0% (customer bebas PPN)');
    $this->post(route('penjualan.invoices.store'), ppxPayload($ctx, ['ppn_mode' => 'zero', 'ppn_exempt_reason' => 'BUMN']))->assertForbidden();
    expect(Invoice::count())->toBe(0);

    $akuntan = ppxRoleUser($ctx, 'Akuntan 2', 'Accounting');
    $this->actingAs($akuntan)->get(route('penjualan.invoices.create'))->assertOk()->assertSee('0% (customer bebas PPN)');
    $this->post(route('penjualan.invoices.store'), ppxPayload($ctx, ['ppn_mode' => 'zero', 'ppn_exempt_reason' => 'BUMN']))
        ->assertSessionHasNoErrors();
    expect((float) Invoice::latest('id')->first()->tax)->toBe(0.0);
});

it('Finance Manager tanpa centang PPN 0% tidak bisa memilihnya', function () {
    $ctx = ppxSetup($this);
    $role = Role::firstOrCreate(['name' => 'Finance Manager', 'guard_name' => 'web']);
    AccessManager::saveRoleKeys($role, ['penjualan.invoices.view', 'penjualan.invoices.create']);
    $fm = User::factory()->create(['cabang_id' => $ctx['cabang']->id]);
    $fm->assignRole($role);

    $this->actingAs($fm)->post(route('penjualan.invoices.store'), ppxPayload($ctx, ['ppn_mode' => 'zero', 'ppn_exempt_reason' => 'BUMN']))
        ->assertForbidden();
});

it('Admin Keuangan juga bisa PPN 0% (Ko Handy 5 Des 2026)', function () {
    $ctx = ppxSetup($this);
    $adm = ppxRoleUser($ctx, 'Admin Keuangan');
    expect(AccessManager::roleKeys(Role::findByName('Admin Keuangan')))->toContain('penjualan.invoices.ppn');
    $this->actingAs($adm)->post(route('penjualan.invoices.store'), ppxPayload($ctx, ['ppn_mode' => 'zero', 'ppn_exempt_reason' => 'Bendahara Negara']))
        ->assertSessionHasNoErrors();
    expect(Invoice::latest('id')->first()->ppn_exempt_reason)->toBe('Bendahara Negara');
});
