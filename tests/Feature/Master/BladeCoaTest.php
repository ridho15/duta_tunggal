<?php

namespace Tests\Feature\Master;

use App\Models\ChartOfAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BladeCoaTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);
        $this->user = User::factory()->create();
        $this->user->assignRole($role);
    }

    public function test_user_can_view_coa_index_page(): void
    {
        $code = '9999.' . rand(10, 99);
        ChartOfAccount::firstOrCreate(
            ['code' => $code],
            [
                'name' => 'Kas Uji Blade',
                'type' => 'Asset',
                'is_cash_bank' => true,
                'is_active' => true,
            ]
        );

        $response = $this->actingAs($this->user)->get(route('master.coa.index'));

        $response->assertOk();
        $response->assertSee('Bagan Akun');
        $response->assertSee($code);
        $response->assertSee('Kas Uji Blade');
    }

    public function test_user_can_view_create_coa_page(): void
    {
        $response = $this->actingAs($this->user)->get(route('master.coa.create'));

        $response->assertOk();
        $response->assertSee('Tambah Akun Baru');
    }

    public function test_user_can_store_new_coa(): void
    {
        $code = '1112.' . rand(100, 999);
        $payload = [
            'code' => $code,
            'name' => 'Bank Mandiri Uji',
            'type' => 'Asset',
            'is_cash_bank' => 1,
            'is_active' => 1,
            'opening_balance' => 5000000,
            'description' => 'Rekening uji coba',
        ];

        $response = $this->actingAs($this->user)->post(route('master.coa.store'), $payload);

        $response->assertRedirect(route('master.coa.index'));
        $this->assertDatabaseHas('chart_of_accounts', [
            'code' => $code,
            'name' => 'Bank Mandiri Uji',
            'is_cash_bank' => 1,
        ]);
    }

    public function test_user_can_edit_and_update_coa(): void
    {
        $code = '5100.' . rand(100, 999);
        $account = ChartOfAccount::create([
            'code' => $code,
            'name' => 'Beban Uji',
            'type' => 'Expense',
            'is_active' => true,
        ]);

        $editPage = $this->actingAs($this->user)->get(route('master.coa.edit', $account));
        $editPage->assertOk();
        $editPage->assertSee('Beban Uji');

        $updateResponse = $this->actingAs($this->user)->put(route('master.coa.update', $account), [
            'code' => $code,
            'name' => 'Beban Uji Terupdate',
            'type' => 'Expense',
            'is_active' => 1,
        ]);

        $updateResponse->assertRedirect(route('master.coa.index'));
        $this->assertDatabaseHas('chart_of_accounts', [
            'code' => $code,
            'name' => 'Beban Uji Terupdate',
        ]);
    }

    /** Saldo awal 2 desimal (Ko Handy 12 Des 2026): tersimpan utuh dan tampil kembali dengan koma. */
    public function test_opening_balance_keeps_two_decimals(): void
    {
        $code = '5100.' . rand(100, 999);
        $account = ChartOfAccount::create(['code' => $code, 'name' => 'Beban Desimal', 'type' => 'Expense', 'is_active' => true]);

        $this->actingAs($this->user)->put(route('master.coa.update', $account), [
            'code' => $code, 'name' => 'Beban Desimal', 'type' => 'Expense', 'is_active' => 1, 'opening_balance' => '1250000.75',
        ])->assertRedirect(route('master.coa.index'));

        $this->assertSame('1250000.75', number_format((float) $account->fresh()->opening_balance, 2, '.', ''));
        $this->actingAs($this->user)->get(route('master.coa.edit', $account))->assertOk()
            ->assertSee('value="1.250.000,75"', false)->assertSee('inputmode="decimal"', false);
    }

    public function test_coa_with_balance_cannot_be_deactivated(): void
    {
        $code = '5100.' . rand(100, 999);
        $account = ChartOfAccount::create(['code' => $code, 'name' => 'Beban Bersaldo', 'type' => 'Expense', 'is_active' => true]);
        \App\Models\JournalEntry::create([
            'coa_id' => $account->id, 'date' => now()->toDateString(), 'reference' => 'UJI-SALDO', 'description' => 'Uji saldo',
            'debit' => 125000, 'credit' => 0, 'journal_type' => 'manual',
        ]);

        $response = $this->actingAs($this->user)->put(route('master.coa.update', $account), [
            'code' => $code, 'name' => 'Beban Bersaldo', 'type' => 'Expense', 'is_active' => 0,
        ]);

        $response->assertSessionHas('error', fn (string $msg) => str_contains($msg, 'masih bersaldo') && str_contains($msg, 'Solusi'));
        $this->assertTrue((bool) $account->fresh()->is_active);
    }

    public function test_user_can_delete_unused_coa(): void
    {
        $code = '9998.' . rand(100, 999);
        $account = ChartOfAccount::create([
            'code' => $code,
            'name' => 'Akun Dihapus',
            'type' => 'Expense',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->user)->delete(route('master.coa.destroy', $account));

        $response->assertRedirect(route('master.coa.index'));
        $this->assertSoftDeleted('chart_of_accounts', [
            'id' => $account->id,
        ]);
    }
}
