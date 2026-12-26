<?php

namespace Tests\Feature\Gudang;

use App\Models\Cabang;
use App\Models\ChartOfAccount;
use App\Models\InventoryStock;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Rak;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Models\Warehouse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BladeStockOpnameWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $authorizedUser;
    protected User $unauthorizedUser;
    protected Cabang $cabang;
    protected Warehouse $warehouse;
    protected ?Rak $rak = null;
    protected ProductCategory $category;
    protected UnitOfMeasure $uom;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cabang = Cabang::withoutGlobalScopes()->first() ?? Cabang::create([
            'kode' => 'CBG-TEST-OPN',
            'nama' => 'Cabang Test Opname',
            'alamat' => 'Jl. Test Opname No. 1',
            'status' => true,
        ]);

        $this->warehouse = Warehouse::withoutGlobalScopes()->where('cabang_id', $this->cabang->id)->first()
            ?? Warehouse::factory()->create([
                'kode' => 'WH-OPN-TEST',
                'name' => 'Gudang Opname Test',
                'cabang_id' => $this->cabang->id,
                'status' => true,
            ]);

        $this->rak = Rak::firstOrCreate(
            ['warehouse_id' => $this->warehouse->id, 'code' => 'RAK-OPN-01'],
            ['name' => 'Rak Utama Opname']
        );

        $this->category = ProductCategory::firstOrCreate(
            ['kode' => 'CAT-OPN'],
            ['name' => 'Kategori Uji Opname', 'kenaikan_harga' => 10]
        );

        $this->uom = UnitOfMeasure::firstOrCreate(
            ['name' => 'Pieces'],
            ['abbreviation' => 'Pcs']
        );

        // Pastikan akun COA persediaan & variance tersedia untuk jurnal
        ChartOfAccount::firstOrCreate(
            ['code' => '1140.01'],
            ['name' => 'Persediaan Barang Dagang Test', 'type' => 'Asset', 'normal_balance' => 'Debit']
        );
        ChartOfAccount::firstOrCreate(
            ['code' => '8000.05'],
            ['name' => 'Selisih Persediaan Test', 'type' => 'Expense', 'normal_balance' => 'Debit']
        );
        ChartOfAccount::firstOrCreate(
            ['code' => '5100.10'],
            ['name' => 'HPP Test', 'type' => 'Expense', 'normal_balance' => 'Debit']
        );

        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $perms = [
            'view any inventory stock',
            'create inventory stock',
            'update inventory stock',
            'delete inventory stock',
            'approve warehouse',
        ];
        foreach ($perms as $p) {
            $perm = Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
            $role->givePermissionTo($perm);
        }

        $this->authorizedUser = User::withoutGlobalScopes()->first() ?? User::factory()->create([
            'username' => 'opn_tester',
            'first_name' => 'Opname',
            'last_name' => 'Tester',
            'email' => 'opn-tester@dutatunggal.co.id',
            'name' => 'Opname Tester',
            'password' => bcrypt('password'),
            'cabang_id' => $this->cabang->id,
        ]);

        if (! $this->authorizedUser->hasRole('Super Admin')) {
            $this->authorizedUser->assignRole($role);
        }

        $this->unauthorizedUser = User::withoutGlobalScopes()
            ->where('id', '!=', $this->authorizedUser->id)
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'Super Admin'))
            ->first() ?? User::factory()->create([
                'username' => 'unauth_user_opn',
                'first_name' => 'Unauth',
                'last_name' => 'Opname',
                'email' => 'unauth-opn@dutatunggal.co.id',
                'name' => 'Unauth Opname User',
                'password' => bcrypt('password'),
                'cabang_id' => $this->cabang->id,
            ]);
    }

    protected function createTestProduct(string $sku, string $name, float $costPrice = 40000): Product
    {
        return Product::firstOrCreate(
            ['sku' => $sku],
            [
                'name' => $name,
                'kode_merk' => 'MRK-OPN',
                'product_category_id' => $this->category->id,
                'uom_id' => $this->uom->id,
                'status' => 1,
                'price_buy' => $costPrice,
                'cost_price' => $costPrice,
                'price_sell' => $costPrice * 1.3,
            ]
        );
    }

    public function test_user_can_access_stock_opname_index_page_and_see_kpi_cards(): void
    {
        $response = $this->actingAs($this->authorizedUser)
            ->get(route('gudang.opname.index'));

        $response->assertOk();
        $response->assertViewIs('gudang.opname.index');
        $response->assertSee('Stock Opname', false);
        $response->assertSee('Total Sesi Opname');
        $response->assertSee('Sedang Dihitung');
        $response->assertSee('Menunggu Approval');
        $response->assertSee('Disetujui', false);
    }

    public function test_user_can_create_stock_opname_draft(): void
    {
        $payload = [
            'opname_number' => 'OPN-TEST-' . uniqid(),
            'opname_date' => now()->format('Y-m-d'),
            'warehouse_id' => $this->warehouse->id,
            'notes' => 'Audit stok uji coba',
            'action' => 'save_draft',
        ];

        $response = $this->actingAs($this->authorizedUser)
            ->post(route('gudang.opname.store'), $payload);

        $response->assertRedirect();

        $opname = StockOpname::where('opname_number', $payload['opname_number'])->first();
        $this->assertNotNull($opname);
        $this->assertEquals('draft', $opname->status);
        $this->assertEquals($this->warehouse->id, $opname->warehouse_id);
    }

    public function test_starting_physical_count_populates_items_from_inventory(): void
    {
        $product = $this->createTestProduct('OPN-SKU-01', 'Barang Opname 1');

        InventoryStock::updateOrCreate(
            ['warehouse_id' => $this->warehouse->id, 'product_id' => $product->id, 'rak_id' => null],
            ['qty_available' => 35, 'qty_reserved' => 0]
        );

        $opname = StockOpname::create([
            'opname_number' => 'OPN-START-' . uniqid(),
            'opname_date' => now()->format('Y-m-d'),
            'warehouse_id' => $this->warehouse->id,
            'status' => 'draft',
            'created_by' => $this->authorizedUser->id,
        ]);

        $response = $this->actingAs($this->authorizedUser)
            ->post(route('gudang.opname.start', $opname));

        $response->assertRedirect(route('gudang.opname.show', $opname));

        $freshOpname = $opname->fresh();
        $this->assertEquals('in_progress', $freshOpname->status);
        $this->assertGreaterThanOrEqual(1, $freshOpname->items->count());

        $item = $freshOpname->items()->where('product_id', $product->id)->first();
        $this->assertNotNull($item);
        $this->assertEquals(35, (float) $item->system_qty);
        $this->assertNull($item->physical_qty);
    }

    public function test_starting_physical_count_on_empty_warehouse_loads_active_products_only(): void
    {
        $activeProduct = Product::create([
            'sku' => 'OPN-EMPTY-ACT-' . uniqid(),
            'name' => 'Produk Aktif Gudang Kosong',
            'kode_merk' => 'MRK-OPN',
            'product_category_id' => $this->category->id,
            'uom_id' => $this->uom->id,
            'is_active' => true,
            'price_buy' => 10000,
            'cost_price' => 12500,
            'price_sell' => 15000,
        ]);

        $inactiveProduct = Product::create([
            'sku' => 'OPN-EMPTY-OFF-' . uniqid(),
            'name' => 'Produk Nonaktif Gudang Kosong',
            'kode_merk' => 'MRK-OPN',
            'product_category_id' => $this->category->id,
            'uom_id' => $this->uom->id,
            'is_active' => false,
            'price_buy' => 10000,
            'cost_price' => 12500,
            'price_sell' => 15000,
        ]);

        // Gudang baru setelah produk sudah ada belum memiliki baris inventory_stocks
        $emptyWarehouse = Warehouse::factory()->create([
            'kode' => 'GDG-OPN-KOSONG-' . uniqid(),
            'name' => 'Gudang Kosong Opname',
            'cabang_id' => $this->cabang->id,
            'status' => 1,
        ]);

        // Pastikan gudang kosong (tanpa baris inventory_stocks agar cabang fallback active() teruji)
        InventoryStock::where('warehouse_id', $emptyWarehouse->id)->delete();

        $this->assertSame(0, InventoryStock::where('warehouse_id', $emptyWarehouse->id)->count());

        $opname = StockOpname::create([
            'opname_number' => 'OPN-EMPTY-' . uniqid(),
            'opname_date' => now()->format('Y-m-d'),
            'warehouse_id' => $emptyWarehouse->id,
            'status' => 'draft',
            'created_by' => $this->authorizedUser->id,
        ]);

        $response = $this->actingAs($this->authorizedUser)
            ->post(route('gudang.opname.start', $opname));

        $response->assertRedirect(route('gudang.opname.show', $opname));
        $response->assertSessionMissing('error');

        $freshOpname = $opname->fresh();
        $this->assertSame('in_progress', $freshOpname->status);

        $activeItem = $freshOpname->items()->where('product_id', $activeProduct->id)->first();
        $this->assertNotNull($activeItem);
        $this->assertEquals(0, (float) $activeItem->system_qty);
        $this->assertEquals(12500, (float) $activeItem->average_cost);
        $this->assertNull($freshOpname->items()->where('product_id', $inactiveProduct->id)->first());
    }

    public function test_user_can_save_physical_counts_and_variance_is_computed(): void
    {
        $product = $this->createTestProduct('OPN-SKU-02', 'Barang Opname 2', 50000);

        InventoryStock::updateOrCreate(
            ['warehouse_id' => $this->warehouse->id, 'product_id' => $product->id, 'rak_id' => null],
            ['qty_available' => 20, 'qty_reserved' => 0]
        );

        $opname = StockOpname::create([
            'opname_number' => 'OPN-SAVE-' . uniqid(),
            'opname_date' => now()->format('Y-m-d'),
            'warehouse_id' => $this->warehouse->id,
            'status' => 'in_progress',
            'created_by' => $this->authorizedUser->id,
        ]);

        $item = StockOpnameItem::create([
            'stock_opname_id' => $opname->id,
            'product_id' => $product->id,
            'system_qty' => 20,
            'physical_qty' => null,
            'unit_cost' => 50000,
            'average_cost' => 50000,
        ]);

        // Simpan hasil hitung fisik = 25 (surplus +5)
        $response = $this->actingAs($this->authorizedUser)
            ->post(route('gudang.opname.save-progress', $opname), [
                'counts' => [$item->id => 25],
                'notes' => [$item->id => 'Ditemukan 5 pcs di kardus cadangan'],
                'action' => 'save',
            ]);

        $response->assertRedirect(route('gudang.opname.show', $opname));

        $freshItem = $item->fresh();
        $this->assertEquals(25, (float) $freshItem->physical_qty);
        $this->assertEquals(5, (float) $freshItem->difference_qty);
        $this->assertEquals(250000, (float) $freshItem->difference_value);
    }

    public function test_completing_physical_count_transitions_to_completed(): void
    {
        $product = $this->createTestProduct('OPN-SKU-03', 'Barang Opname 3');

        $opname = StockOpname::create([
            'opname_number' => 'OPN-COMP-' . uniqid(),
            'opname_date' => now()->format('Y-m-d'),
            'warehouse_id' => $this->warehouse->id,
            'status' => 'in_progress',
            'created_by' => $this->authorizedUser->id,
        ]);

        StockOpnameItem::create([
            'stock_opname_id' => $opname->id,
            'product_id' => $product->id,
            'system_qty' => 15,
            'physical_qty' => 15,
            'unit_cost' => 25000,
            'average_cost' => 25000,
        ]);

        $response = $this->actingAs($this->authorizedUser)
            ->post(route('gudang.opname.complete', $opname));

        $response->assertRedirect(route('gudang.opname.show', $opname));
        $this->assertEquals('completed', $opname->fresh()->status);
    }

    public function test_user_can_recount_from_completed_state(): void
    {
        $opname = StockOpname::create([
            'opname_number' => 'OPN-REC-' . uniqid(),
            'opname_date' => now()->format('Y-m-d'),
            'warehouse_id' => $this->warehouse->id,
            'status' => 'completed',
            'created_by' => $this->authorizedUser->id,
        ]);

        $response = $this->actingAs($this->authorizedUser)
            ->post(route('gudang.opname.recount', $opname));

        $response->assertRedirect(route('gudang.opname.show', $opname));
        $this->assertEquals('in_progress', $opname->fresh()->status);
    }

    public function test_approving_stock_opname_creates_stock_movements_and_journal_entries(): void
    {
        $product = $this->createTestProduct('OPN-SKU-APPROVE-' . uniqid(), 'Barang Opname Approve', 30000);

        // Bersihkan stok terdahulu jika ada
        InventoryStock::where('product_id', $product->id)
            ->where('warehouse_id', $this->warehouse->id)
            ->delete();

        // Stok sistem awal = 10 di rak utama
        InventoryStock::create([
            'warehouse_id' => $this->warehouse->id,
            'product_id' => $product->id,
            'rak_id' => $this->rak->id,
            'qty_available' => 10,
            'qty_reserved' => 0,
        ]);

        $opname = StockOpname::create([
            'opname_number' => 'OPN-APP-' . uniqid(),
            'opname_date' => now()->format('Y-m-d'),
            'warehouse_id' => $this->warehouse->id,
            'status' => 'completed',
            'created_by' => $this->authorizedUser->id,
        ]);

        // Hasil fisik = 14 (+4 surplus)
        StockOpnameItem::create([
            'stock_opname_id' => $opname->id,
            'product_id' => $product->id,
            'rak_id' => $this->rak->id,
            'system_qty' => 10,
            'physical_qty' => 14,
            'difference_qty' => 4,
            'unit_cost' => 30000,
            'average_cost' => 30000,
            'difference_value' => 120000,
        ]);

        $response = $this->actingAs($this->authorizedUser)
            ->post(route('gudang.opname.approve', $opname));

        $response->assertRedirect(route('gudang.opname.show', $opname));

        $freshOpname = $opname->fresh();
        $this->assertEquals('approved', $freshOpname->status);

        // Verifikasi mutasi stok penyesuaian (adjustment_in)
        $movement = StockMovement::where('from_model_type', StockOpname::class)
            ->where('from_model_id', $opname->id)
            ->first();

        $this->assertNotNull($movement);
        $this->assertEquals('adjustment_in', $movement->type);
        $this->assertEquals(4, (float) $movement->quantity);

        // Stok fisik di inventory sekarang 14 (10 + 4 selisih lebih)
        $stock = InventoryStock::where('warehouse_id', $this->warehouse->id)
            ->where('product_id', $product->id)
            ->where('rak_id', $this->rak->id)
            ->first();

        $this->assertNotNull($stock);
        $this->assertEquals(14, (float) $stock->qty_available);

        // Verifikasi JournalEntry dibuat
        $journals = JournalEntry::where('source_type', StockOpname::class)
            ->where('source_id', $opname->id)
            ->get();

        $this->assertGreaterThanOrEqual(2, $journals->count());
        $this->assertEquals($journals->sum('debit'), $journals->sum('credit'));
    }

    public function test_user_can_stream_stock_opname_pdf(): void
    {
        $product = $this->createTestProduct('OPN-SKU-PDF', 'Barang Opname PDF');

        $opname = StockOpname::create([
            'opname_number' => 'OPN-PDF-' . uniqid(),
            'opname_date' => now()->format('Y-m-d'),
            'warehouse_id' => $this->warehouse->id,
            'status' => 'approved',
            'created_by' => $this->authorizedUser->id,
        ]);

        StockOpnameItem::create([
            'stock_opname_id' => $opname->id,
            'product_id' => $product->id,
            'system_qty' => 10,
            'physical_qty' => 10,
            'unit_cost' => 20000,
            'average_cost' => 20000,
        ]);

        $response = $this->actingAs($this->authorizedUser)
            ->get(route('gudang.opname.pdf', $opname));

        $response->assertOk();
        $this->assertEquals('application/pdf', $response->headers->get('content-type'));
    }

    public function test_user_can_export_stock_opname_excel(): void
    {
        $product = $this->createTestProduct('OPN-SKU-XLS', 'Barang Opname XLS');

        $opname = StockOpname::create([
            'opname_number' => 'OPN-XLS-' . uniqid(),
            'opname_date' => now()->format('Y-m-d'),
            'warehouse_id' => $this->warehouse->id,
            'status' => 'approved',
            'created_by' => $this->authorizedUser->id,
        ]);

        StockOpnameItem::create([
            'stock_opname_id' => $opname->id,
            'product_id' => $product->id,
            'system_qty' => 10,
            'physical_qty' => 12,
            'difference_qty' => 2,
            'unit_cost' => 20000,
            'average_cost' => 20000,
            'difference_value' => 40000,
        ]);

        $response = $this->actingAs($this->authorizedUser)
            ->get(route('gudang.opname.excel', $opname));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
    }

    public function test_user_without_permission_cannot_access_stock_opname(): void
    {
        $response = $this->actingAs($this->unauthorizedUser)
            ->get(route('gudang.opname.index'));

        $this->assertContains($response->status(), [403, 302]);
    }

    /** Sesi opname berjalan dengan 2 barang (stok sistem 35 & 12). */
    private function startedOpnameForSheet(): array
    {
        $a = $this->createTestProduct('OPN-XL-01', 'Barang Excel 1');
        $b = $this->createTestProduct('000777', 'Barang Excel 2');
        foreach ([[$a, 35], [$b, 12]] as [$p, $qty]) {
            InventoryStock::updateOrCreate(
                ['warehouse_id' => $this->warehouse->id, 'product_id' => $p->id, 'rak_id' => null],
                ['qty_available' => $qty, 'qty_reserved' => 0]
            );
        }
        $opname = StockOpname::create([
            'opname_number' => 'OPN-XL-' . uniqid(), 'opname_date' => now()->format('Y-m-d'),
            'warehouse_id' => $this->warehouse->id, 'status' => 'draft', 'created_by' => $this->authorizedUser->id,
        ]);
        $this->actingAs($this->authorizedUser)->post(route('gudang.opname.start', $opname));

        return [$opname->fresh(), $opname->items()->where('product_id', $a->id)->first(), $opname->items()->where('product_id', $b->id)->first()];
    }

    private function sheetFile(array $rows): \Illuminate\Http\UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'opn') . '.xlsx';
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $book->getActiveSheet()->fromArray(array_merge([\App\Services\StockOpnameSheet::HEADINGS], $rows));
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);

        return new \Illuminate\Http\UploadedFile($path, 'lembar.xlsx', null, null, true);
    }

    public function test_unggah_lembar_hitung_dari_file_sementara_tanpa_ekstensi(): void
    {
        // 26 Des 2026: di server file unggahan disimpan sementara sebagai /tmp/phpXXXX (tanpa .xlsx), dan unggah ditolak
        // "File tidak bisa dibaca". Tes lama memakai path ber-ekstensi sehingga tidak tertangkap.
        [$opname, $itemA, $itemB] = $this->startedOpnameForSheet();
        $withExt = $this->sheetFile([[$itemA->id, 'OPN-XL-01', 'Barang Excel 1', 'Pcs', '', 30, ''], [$itemB->id, '000777', 'Barang Excel 2', 'Pcs', '', 12, '']])->getRealPath();
        $tmp = tempnam(sys_get_temp_dir(), 'php');
        copy($withExt, $tmp);

        $this->actingAs($this->authorizedUser)
            ->post(route('gudang.opname.upload', $opname), ['file' => new \Illuminate\Http\UploadedFile($tmp, 'Lembar-Hitung.xlsx', null, null, true)])
            ->assertSessionHas('success');

        $this->assertEquals(30.0, (float) $itemA->fresh()->physical_qty);
    }

    public function test_simpan_tabel_lewat_payload_json_tidak_kena_batas_isian_server(): void
    {
        // 26 Des 2026: sesi 2.727 barang ditolak "terlalu banyak untuk disimpan lewat tabel". Form kini mengirim satu isian JSON.
        [$opname, $itemA, $itemB] = $this->startedOpnameForSheet();
        $counts = [$itemA->id => '33', $itemB->id => ''];
        for ($i = 0; $i < 1200; $i++) {
            $counts[900000 + $i] = '';   // id asing diabaikan; meniru sesi besar
        }

        $this->actingAs($this->authorizedUser)->post(route('gudang.opname.save-progress', $opname), [
            'action' => 'save',
            'payload_json' => json_encode(['counts' => $counts, 'notes' => [$itemA->id => 'rak depan']]),
        ])->assertSessionHas('success');

        $this->assertEquals(33.0, (float) $itemA->fresh()->physical_qty);
        $this->assertSame('rak depan', $itemA->fresh()->notes);
        $this->assertNull($itemB->fresh()->physical_qty);

        $this->post(route('gudang.opname.save-progress', $opname), ['action' => 'save', 'payload_json' => '{rusak'])
            ->assertSessionHas('error');
    }

    private function counterUser(bool $withSystemQty): User
    {
        $keys = ['gudang.opname.view', 'gudang.opname.process'];
        if ($withSystemQty) {
            $keys[] = 'gudang.opname.system-qty';
        }
        $role = Role::firstOrCreate(['name' => $withSystemQty ? 'Kepala Gudang Uji' : 'Penghitung Opname Uji', 'guard_name' => 'web']);
        foreach (array_merge([\App\Support\Access::CONFIGURED, 'view any inventory stock', 'create inventory stock', 'update inventory stock'], array_map(fn ($k) => \App\Support\Access::PREFIX . $k, $keys)) as $perm) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }
        $user = User::factory()->create(['cabang_id' => $this->cabang->id, 'manage_type' => ['all']]);
        $user->assignRole($role);
        \App\Support\Access::flush();

        return $user;
    }

    public function test_peran_non_gudang_yang_dicentang_bisa_membuat_sesi_opname(): void
    {
        // Fadhlan (Sales Manager, 21 Des 2026): Stock Opname dicentang Owner tetapi "Sesi Opname Baru" ditolak "Tidak punya akses".
        $role = Role::firstOrCreate(['name' => 'Sales Manager', 'guard_name' => 'web']);
        foreach ([\App\Support\Access::CONFIGURED, \App\Support\Access::PREFIX . 'gudang.opname.view', \App\Support\Access::PREFIX . 'gudang.opname.create'] as $perm) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }
        $user = User::factory()->create(['cabang_id' => $this->cabang->id, 'manage_type' => ['all']]);
        $user->assignRole($role);
        \App\Support\Access::flush();

        $this->actingAs($user)->get(route('gudang.opname.index'))->assertOk();
        $this->get(route('gudang.opname.create'))->assertOk();

        // Tanpa centang Tambah: tetap ditolak
        $role->revokePermissionTo(\App\Support\Access::PREFIX . 'gudang.opname.create');
        \App\Support\Access::flush();
        $this->actingAs($user->fresh())->get(route('gudang.opname.create'))->assertForbidden();
    }

    public function test_stok_sistem_saat_hitung_hanya_untuk_peran_yang_dicentang(): void
    {
        [$opname] = $this->startedOpnameForSheet();
        $sheetHeadings = function (User $user) use ($opname) {
            $download = $this->actingAs($user)->get(route('gudang.opname.sheet', $opname));
            $download->assertOk();

            return \PhpOffice\PhpSpreadsheet\IOFactory::load($download->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray()[0];
        };

        $blind = $this->counterUser(false);
        $this->assertSame(\App\Services\StockOpnameSheet::HEADINGS, $sheetHeadings($blind));

        $allowed = $this->counterUser(true);
        $headings = $sheetHeadings($allowed);
        $this->assertSame(\App\Services\StockOpnameSheet::COL_SYSTEM, $headings[5]);
        $this->assertSame('Hasil Fisik', $headings[6]);
    }

    public function test_lembar_dengan_kolom_stok_sistem_tetap_bisa_diunggah(): void
    {
        [$opname, $itemA] = $this->startedOpnameForSheet();
        $path = tempnam(sys_get_temp_dir(), 'opn') . '.xlsx';
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $book->getActiveSheet()->fromArray([
            array_merge(array_slice(\App\Services\StockOpnameSheet::HEADINGS, 0, 5), [\App\Services\StockOpnameSheet::COL_SYSTEM], array_slice(\App\Services\StockOpnameSheet::HEADINGS, 5)),
            [$itemA->id, 'OPN-XL-01', 'Barang Excel 1', 'Pcs', '', 35, 30, ''],
        ]);
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);

        $this->actingAs($this->counterUser(true))->post(route('gudang.opname.upload', $opname), [
            'file' => new \Illuminate\Http\UploadedFile($path, 'lembar.xlsx', null, null, true),
        ])->assertSessionMissing('error')->assertSessionHas('success');
        $this->assertEquals(30, (float) $itemA->fresh()->physical_qty);
    }

    public function test_opname_sebagian_hanya_menyesuaikan_barang_yang_dihitung(): void
    {
        [$opname, $itemA, $itemB] = $this->startedOpnameForSheet();
        $itemA->update(['physical_qty' => 30]);
        $opname->items()->where('id', '!=', $itemA->id)->update(['physical_qty' => null]);

        // Tanpa centang Opname sebagian: ditolak karena masih ada Hasil Fisik kosong
        $this->actingAs($this->authorizedUser)->post(route('gudang.opname.complete', $opname))->assertSessionHas('error');
        $this->assertSame('in_progress', $opname->fresh()->status);

        $this->post(route('gudang.opname.complete', $opname), ['skip_uncounted' => 1])
            ->assertRedirect(route('gudang.opname.show', $opname));
        $fresh = $opname->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame([$itemA->id], $fresh->items()->pluck('id')->all());
        $this->assertStringContainsString('Opname sebagian', (string) $fresh->notes);
        $this->assertNull(StockOpnameItem::find($itemB->id));
    }

    public function test_opname_sebagian_ditolak_kalau_belum_ada_barang_dihitung(): void
    {
        [$opname] = $this->startedOpnameForSheet();
        $opname->items()->update(['physical_qty' => null]);

        $this->actingAs($this->authorizedUser)->post(route('gudang.opname.complete', $opname), ['skip_uncounted' => 1])
            ->assertSessionHas('error');
        $this->assertSame('in_progress', $opname->fresh()->status);
        $this->assertGreaterThan(0, $opname->items()->count());
    }

    public function test_lembar_hitung_excel_diunduh_tanpa_stok_sistem_lalu_hasil_fisik_diunggah(): void
    {
        [$opname, $itemA, $itemB] = $this->startedOpnameForSheet();

        $download = $this->actingAs($this->counterUser(false))->get(route('gudang.opname.sheet', $opname));
        $download->assertOk();
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($download->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray();
        $this->assertSame(\App\Services\StockOpnameSheet::HEADINGS, $sheet[0]);
        $this->assertNotContains('Stok Sistem', $sheet[0]);   // hitung buta
        $this->assertCount($opname->items()->count() + 1, $sheet);

        // Kode 000777 terbaca Excel sebagai 777: tetap cocok. Baris kosong tidak mengubah isian.
        $response = $this->post(route('gudang.opname.upload', $opname), ['file' => $this->sheetFile([
            [$itemA->id, 'OPN-XL-01', 'Barang Excel 1', 'Pcs', '', 33, 'rusak 2'],
            [$itemB->id, 777, 'Barang Excel 2', 'Pcs', '', '12,5', ''],
        ])]);
        $response->assertRedirect(route('gudang.opname.show', $opname))->assertSessionHas('success');
        $this->assertEquals(33, (float) $itemA->fresh()->physical_qty);
        $this->assertEquals(-2, (float) $itemA->fresh()->difference_qty);
        $this->assertSame('rusak 2', $itemA->fresh()->notes);
        $this->assertEquals(12.5, (float) $itemB->fresh()->physical_qty);
        $this->assertSame('in_progress', $opname->fresh()->status);
    }

    public function test_lembar_hitung_dengan_satu_baris_salah_ditolak_seluruhnya(): void
    {
        [$opname, $itemA, $itemB] = $this->startedOpnameForSheet();

        $this->actingAs($this->authorizedUser)->post(route('gudang.opname.upload', $opname), ['file' => $this->sheetFile([
            [$itemA->id, 'OPN-XL-01', 'Barang Excel 1', 'Pcs', '', 30, ''],
            [$itemB->id, 'OPN-XL-01', 'Barang Excel 2', 'Pcs', '', 5, ''],      // kode digeser ke baris lain
            [999999, 'X', 'Asing', 'Pcs', '', 1, ''],                             // ID bukan milik sesi ini
            [$itemB->id, '000777', 'Barang Excel 2', 'Pcs', '', 'lima', ''],    // bukan angka
        ])])->assertSessionHas('error');

        $this->assertNull($itemA->fresh()->physical_qty);
        $this->assertNull($itemB->fresh()->physical_qty);
        $this->assertStringContainsString('tidak ada angka yang berubah', session('error'));
    }

    public function test_lembar_hitung_hanya_saat_sesi_sedang_dihitung_dan_butuh_akses(): void
    {
        [$opname, $itemA] = $this->startedOpnameForSheet();
        $opname->update(['status' => 'completed']);

        $this->actingAs($this->authorizedUser)->get(route('gudang.opname.sheet', $opname))->assertSessionHas('error');
        $this->post(route('gudang.opname.upload', $opname), ['file' => $this->sheetFile([[$itemA->id, 'OPN-XL-01', '', '', '', 1, '']])])
            ->assertSessionHas('error');
        $this->assertNull($itemA->fresh()->physical_qty);

        $opname->update(['status' => 'in_progress']);
        $denied = $this->actingAs($this->unauthorizedUser)->get(route('gudang.opname.sheet', $opname));
        $this->assertContains($denied->status(), [403, 302]);
    }

    public function test_lembar_hitung_kosong_jadi_nol_dan_barang_baru_lewat_sku_tanpa_rak_masuk_stok_gantung(): void
    {
        [$opname, $itemA, $itemB] = $this->startedOpnameForSheet();
        $baru = $this->createTestProduct('OPN-XL-BARU', 'Barang Ditemukan');
        $baruRak = $this->createTestProduct('OPN-XL-RAK', 'Barang Ditemukan di Rak');

        $this->actingAs($this->authorizedUser)->post(route('gudang.opname.upload', $opname), ['file' => $this->sheetFile([
            [$itemA->id, 'OPN-XL-01', 'Barang Excel 1', 'Pcs', '', 35, ''],
            [$itemB->id, '000777', 'Barang Excel 2', 'Pcs', '', '', ''],                 // kosong = 0
            ['', 'OPN-XL-BARU', '', '', '', 4, ''],                                         // tanpa rak = stok gantung
            ['', 'opn-xl-rak', '', '', $this->rak->name, 2, 'di rak'],
        ])])->assertSessionHas('success');

        $this->assertEquals(0, (float) $itemB->fresh()->physical_qty);
        $this->assertEquals(-12, (float) $itemB->fresh()->difference_qty);
        $hanging = $opname->items()->where('product_id', $baru->id)->first();
        $this->assertNotNull($hanging);
        $this->assertNull($hanging->rak_id);
        $this->assertEquals(0, (float) $hanging->system_qty);
        $this->assertEquals(4, (float) $hanging->difference_qty);
        $this->assertSame($this->rak->id, $opname->items()->where('product_id', $baruRak->id)->value('rak_id'));
        $this->assertStringContainsString('stok gantung', session('success'));

        // Kode yang tidak ada di Master Produk ditolak, tidak ada yang berubah.
        $this->post(route('gudang.opname.upload', $opname), ['file' => $this->sheetFile([
            [$itemA->id, 'OPN-XL-01', '', '', '', 1, ''],
            ['', 'TIDAK-ADA', '', '', '', 3, ''],
        ])])->assertSessionHas('error');
        $this->assertEquals(35, (float) $itemA->fresh()->physical_qty);

        // Setelah disetujui, barang tanpa rak tercatat masuk sebagai stok gantung (rak kosong).
        $this->post(route('gudang.opname.complete', $opname));
        $this->post(route('gudang.opname.approve', $opname))->assertSessionHas('success');
        $this->assertSame('approved', $opname->fresh()->status);
        $move = StockMovement::where('from_model_type', StockOpname::class)->where('from_model_id', $opname->id)
            ->where('product_id', $baru->id)->first();
        $this->assertSame('adjustment_in', $move->type);
        $this->assertNull($move->rak_id);
    }
}
