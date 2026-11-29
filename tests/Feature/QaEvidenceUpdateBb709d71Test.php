<?php

namespace Tests\Feature;

use App\Models\Cabang;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SaleOrder;
use App\Models\User;
use App\Support\Access;
use App\Support\AccessDefaults;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class QaEvidenceUpdateBb709d71Test extends TestCase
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

    public function test_form_so_tidak_memiliki_kolom_ongkir_dan_so_lama_tetap_aman(): void
    {
        $this->actingAs($this->owner);

        // 1. Form create SO tidak menampilkan kolom Ongkos Kirim / shippingCostDisplay
        $resCreate = $this->get(route('penjualan.so.create'))->assertOk();
        $resCreate->assertDontSee('shippingCostDisplay', false);
        $resCreate->assertDontSee('summaryOngkir', false);
        $resCreate->assertDontSee('Ongkos Kirim', false);

        // 2. SO baru dengan shipping_cost = 0 tidak menampilkan baris Ongkos kirim di show
        $customer = Customer::first() ?? Customer::factory()->create(['cabang_id' => $this->cabang->id]);
        $currency = Currency::firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah', 'symbol' => 'Rp', 'to_rupiah' => 1]);
        $soBaru = SaleOrder::withoutEvents(fn () => SaleOrder::factory()->create([
            'customer_id' => $customer->id,
            'cabang_id' => $this->cabang->id,
            'currency_id' => $currency->id,
            'shipping_cost' => 0,
            'total_amount' => 100000,
        ]));

        $this->get(route('penjualan.so.show', $soBaru))
            ->assertOk()
            ->assertDontSee('Ongkos kirim (SO lama)');

        // 3. SO lama dengan shipping_cost > 0 tetap menampilkan 'Ongkos kirim (SO lama)'
        $soLama = SaleOrder::withoutEvents(fn () => SaleOrder::factory()->create([
            'customer_id' => $customer->id,
            'cabang_id' => $this->cabang->id,
            'currency_id' => $currency->id,
            'shipping_cost' => 50000,
            'total_amount' => 100000,
        ]));

        $this->get(route('penjualan.so.show', $soLama))
            ->assertOk()
            ->assertSee('Ongkos kirim (SO lama)');
    }
}
