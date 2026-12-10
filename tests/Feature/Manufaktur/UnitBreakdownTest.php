<?php

use App\Models\ChartOfAccount;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\UnitBreakdown;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\MenuAccess;
use Spatie\Permission\Models\Role;

function psUser(string $role = 'Admin Inventory'): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    MenuAccess::flush();
    $user = User::factory()->create(['manage_type' => ['all']]);
    $user->assignRole($role);

    return $user;
}

/** Gudang, beras karung (HPP 1.000.000, stok 5) dan beras 1 kg (stok 0), masing-masing akun persediaan sendiri. */
function psSetup(bool $sameCoa = false): array
{
    $warehouse = Warehouse::factory()->create(['status' => 1]);
    $coaKarung = ChartOfAccount::firstOrCreate(['code' => '1140.91'], ['name' => 'Persediaan Karung', 'type' => 'Asset']);
    $coaBungkus = $sameCoa ? $coaKarung : ChartOfAccount::firstOrCreate(['code' => '1140.92'], ['name' => 'Persediaan Bungkus', 'type' => 'Asset']);
    $karung = Product::factory()->create(['name' => 'Beras Karung 100kg', 'cost_price' => 1000000, 'inventory_coa_id' => $coaKarung->id]);
    $bungkus = Product::factory()->create(['name' => 'Beras 1kg', 'cost_price' => 0, 'inventory_coa_id' => $coaBungkus->id]);
    InventoryStock::updateOrCreate(['product_id' => $karung->id, 'warehouse_id' => $warehouse->id, 'rak_id' => null], ['qty_available' => 5, 'qty_reserved' => 0, 'qty_min' => 0]);
    InventoryStock::where('product_id', $bungkus->id)->delete();
    $kas = ChartOfAccount::firstOrCreate(['code' => '1111.91'], ['name' => 'Kas Uji Produksi', 'type' => 'Asset']);
    $kas->forceFill(['is_active' => true])->save();

    return [$warehouse, $karung, $bungkus, $kas];
}

function psPayload($warehouse, $from, $to, array $override = []): array
{
    return array_merge([
        'date' => '2026-12-10', 'warehouse_id' => $warehouse->id,
        'from_product_id' => $from->id, 'from_qty' => 1, 'to_product_id' => $to->id, 'to_qty' => 100,
        'notes' => 'Repack untuk toko',
    ], $override);
}

it('memecah 1 karung jadi 100 bungkus: stok pindah, HPP hasil = nilai asal / qty hasil, jurnal antar akun persediaan', function () {
    [$warehouse, $karung, $bungkus] = psSetup();

    $this->actingAs(psUser())->post(route('manufaktur.pecah-satuan.store'), psPayload($warehouse, $karung, $bungkus))
        ->assertRedirect()->assertSessionHasNoErrors();

    $b = UnitBreakdown::firstOrFail();
    expect((float) InventoryStock::where('product_id', $karung->id)->where('warehouse_id', $warehouse->id)->sum('qty_available'))->toBe(4.0)
        ->and((float) InventoryStock::where('product_id', $bungkus->id)->where('warehouse_id', $warehouse->id)->sum('qty_available'))->toBe(100.0)
        ->and((float) $bungkus->fresh()->cost_price)->toBe(10000.0)
        ->and($b->breakdown_number)->toStartWith('PS-20261210-')
        ->and($b->notes)->toBe('Repack untuk toko')
        ->and(StockMovement::where('from_model_type', UnitBreakdown::class)->pluck('type')->sort()->values()->all())->toBe(['manufacture_in', 'manufacture_out']);

    $je = JournalEntry::where('source_type', UnitBreakdown::class)->get();
    expect($je)->toHaveCount(2)
        ->and((float) $je->sum('debit'))->toBe(1000000.0)
        ->and((float) $je->sum('credit'))->toBe(1000000.0);
});

it('biaya produksi per unit hasil menambah HPP dan dijurnal Dr persediaan / Cr Kas', function () {
    [$warehouse, $karung, $bungkus, $kas] = psSetup(sameCoa: true);

    $this->actingAs(psUser())->post(route('manufaktur.pecah-satuan.store'), psPayload($warehouse, $karung, $bungkus, [
        'cost_mode' => 'per_unit', 'cost_input' => 100, 'cost_coa_id' => $kas->id,
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $b = UnitBreakdown::firstOrFail();
    expect($b->production_cost)->toBe(10000.0)
        ->and((float) $bungkus->fresh()->cost_price)->toBe(10100.0);

    // Akun persediaan sama: hanya jurnal biaya (Rp 100 x 100 bungkus).
    $je = JournalEntry::where('source_type', UnitBreakdown::class)->get();
    expect($je)->toHaveCount(2)
        ->and((float) $je->firstWhere('coa_id', $kas->id)->credit)->toBe(10000.0)
        ->and((float) $je->where('coa_id', '!=', $kas->id)->sum('debit'))->toBe(10000.0);
});

it('biaya produksi total dipakai apa adanya', function () {
    [$warehouse, $karung, $bungkus, $kas] = psSetup(sameCoa: true);

    $this->actingAs(psUser())->post(route('manufaktur.pecah-satuan.store'), psPayload($warehouse, $karung, $bungkus, [
        'cost_mode' => 'total', 'cost_input' => 100000, 'cost_coa_id' => $kas->id,
    ]))->assertSessionHasNoErrors();

    expect(UnitBreakdown::firstOrFail()->production_cost)->toBe(100000.0)
        ->and((float) $bungkus->fresh()->cost_price)->toBe(11000.0);
});

it('menolak stok kurang, barang sama, dan biaya tanpa akun Kas/Bank tanpa mengubah stok', function () {
    [$warehouse, $karung, $bungkus] = psSetup();
    $user = psUser();

    $this->actingAs($user)->post(route('manufaktur.pecah-satuan.store'), psPayload($warehouse, $karung, $bungkus, ['from_qty' => 6]))
        ->assertSessionHasErrors('from_qty');
    $this->actingAs($user)->post(route('manufaktur.pecah-satuan.store'), psPayload($warehouse, $karung, $karung))
        ->assertSessionHasErrors('to_product_id');
    $this->actingAs($user)->post(route('manufaktur.pecah-satuan.store'), psPayload($warehouse, $karung, $bungkus, ['cost_mode' => 'total', 'cost_input' => 5000]))
        ->assertSessionHasErrors('cost_coa_id');

    expect(UnitBreakdown::count())->toBe(0)
        ->and((float) InventoryStock::where('product_id', $karung->id)->sum('qty_available'))->toBe(5.0);
});

it('halaman daftar, form, dan detail terbuka; Kasir ditolak', function () {
    [$warehouse, $karung, $bungkus] = psSetup();
    $user = psUser();
    $this->actingAs($user)->post(route('manufaktur.pecah-satuan.store'), psPayload($warehouse, $karung, $bungkus));
    $b = UnitBreakdown::firstOrFail();

    $this->actingAs($user)->get(route('manufaktur.pecah-satuan.index'))->assertOk()->assertSee($b->breakdown_number);
    $this->actingAs($user)->get(route('manufaktur.pecah-satuan.create'))->assertOk()->assertSee('Biaya produksi');
    $this->actingAs($user)->get(route('manufaktur.pecah-satuan.show', $b))->assertOk()->assertSee('Beras 1kg')->assertSee('Repack untuk toko');

    $this->actingAs(psUser('Kasir'))->get(route('manufaktur.pecah-satuan.index'))->assertForbidden();
});
