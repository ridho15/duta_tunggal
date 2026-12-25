<?php

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\ApprovalRule;
use App\Models\Cabang;
use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\Invoice;
use App\Models\OrderRequest;
use App\Models\OrderRequestItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\SaleOrder;
use App\Models\SaleOrderItem;
use App\Models\Supplier;
use App\Models\SuratJalan;
use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Services\Dashboard\ExecutiveDashboardService;
use App\Services\Dashboard\PendingApprovalService;
use App\Services\Dashboard\TaskListService;
use App\Support\Access;
use App\Support\MenuAccess;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function perfDashUser(string $role, ?int $cabangId = null): User
{
    Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    $u = User::factory()->create(['cabang_id' => $cabangId, 'manage_type' => ['all']]);
    $u->assignRole($role);
    Access::flush();
    MenuAccess::flush();

    return $u;
}

it('menghitung surat jalan belum ditagih dengan scopeInvoiced dalam O(1) query dan semantik identik isInvoiced', function () {
    $cabang = Cabang::factory()->create();
    $owner = perfDashUser('Owner', $cabang->id);
    $customer = Customer::factory()->create(['cabang_id' => $cabang->id]);

    $makeSj = fn (int $status) => SuratJalan::factory()->create([
        'status' => $status,
        'cabang_id' => $cabang->id,
        'signed_by' => $owner->id,
        'created_by' => $owner->id,
    ]);

    // Draft tidak ikut dihitung
    $makeSj(SuratJalan::STATUS_DRAFT);

    // 1. Terbit + invoice langsung (aktif) -> sudah tertagih
    $sjDirect = $makeSj(SuratJalan::STATUS_ISSUED);
    Invoice::withoutEvents(fn () => Invoice::factory()->create([
        'cabang_id' => $cabang->id,
        'from_model_type' => SuratJalan::class,
        'from_model_id' => $sjDirect->id,
        'status' => 'unpaid',
    ]));

    // 2. Terbit + invoice lewat surat_jalan_ids (aktif) -> sudah tertagih
    $sjJson = $makeSj(SuratJalan::STATUS_ISSUED);
    Invoice::withoutEvents(fn () => Invoice::factory()->create([
        'cabang_id' => $cabang->id,
        'from_model_type' => SaleOrder::class,
        'from_model_id' => 1,
        'surat_jalan_ids' => [$sjJson->id],
        'status' => 'unpaid',
    ]));

    // 3. Terbit + invoice batal karena retur aktif -> tetap dianggap sudah tertagih
    $sjReturned = $makeSj(SuratJalan::STATUS_ISSUED);
    $invReturned = Invoice::withoutEvents(fn () => Invoice::factory()->create([
        'cabang_id' => $cabang->id,
        'from_model_type' => SuratJalan::class,
        'from_model_id' => $sjReturned->id,
        'status' => Invoice::STATUS_CANCELLED,
    ]));
    CustomerReturn::create([
        'return_number' => 'CR-2026-9001',
        'invoice_id' => $invReturned->id,
        'customer_id' => $customer->id,
        'cabang_id' => $cabang->id,
        'return_date' => now(),
        'reason' => 'Retur penuh',
        'status' => 'approved',
    ]);

    // 4. Terbit + invoice batal tanpa retur -> BELUM tertagih (1)
    $sjCancelledInv = $makeSj(SuratJalan::STATUS_ISSUED);
    Invoice::withoutEvents(fn () => Invoice::factory()->create([
        'cabang_id' => $cabang->id,
        'from_model_type' => SuratJalan::class,
        'from_model_id' => $sjCancelledInv->id,
        'status' => 'canceled',
    ]));

    // 5..8. 4 SJ terbit tanpa invoice sama sekali -> BELUM tertagih (+4 = 5 total)
    for ($i = 0; $i < 4; $i++) {
        $makeSj(SuratJalan::STATUS_ISSUED);
    }

    $taskService = app(TaskListService::class);
    $countsFn = \Closure::bind(fn (?array $ids, Carbon $today) => $this->counts($ids, $today), $taskService, TaskListService::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $counts = $countsFn(null, Carbon::today());
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($counts['sj_unbilled'])->toBe(5)
        ->and(count($queries))->toBeLessThanOrEqual(12);

    $sqlBlob = strtolower(implode("\n", array_column($queries, 'query')));
    expect($sqlBlob)->not->toContain('json_contains(')
        ->and($sqlBlob)->not->toContain('date(`due_date`)');
});

it('menggabungkan agregasi piutang dan hutang di ExecutiveDashboardService dengan boundary tanggal tepat', function () {
    $cabang = Cabang::factory()->create();
    $owner = perfDashUser('Owner', $cabang->id);
    $custA = Customer::factory()->create(['cabang_id' => $cabang->id]);
    $custB = Customer::factory()->create(['cabang_id' => $cabang->id]);
    $supA = Supplier::factory()->create();
    $supB = Supplier::factory()->create();
    $today = Carbon::today();

    $makeAr = function (Customer $cust, ?Carbon $dueDate, float $remaining, bool $softDeleteInv = false) use ($cabang) {
        $inv = Invoice::withoutEvents(fn () => Invoice::factory()->create([
            'cabang_id' => $cabang->id,
            'from_model_type' => SaleOrder::class,
            'from_model_id' => 1,
            'due_date' => ($dueDate ?? Carbon::today())->toDateString(),
            'total' => $remaining,
            'status' => 'unpaid',
        ]));
        if ($softDeleteInv) {
            $inv->delete();
        }
        AccountReceivable::create([
            'invoice_id' => $inv->id,
            'customer_id' => $cust->id,
            'cabang_id' => $cabang->id,
            'total' => $remaining,
            'paid' => 0,
            'remaining' => $remaining,
            'status' => 'Belum Lunas',
        ]);
    };

    // AR1: lewat 31 hari (100k, masuk overdue_over_30)
    $makeAr($custA, $today->copy()->subDays(31), 100_000);
    // AR2: lewat tepat 30 hari (200k, masuk overdue tapi TIDAK masuk overdue_over_30 karena batas < subDays(30))
    $makeAr($custB, $today->copy()->subDays(30), 200_000);
    // AR3: jatuh tempo hari ini (400k, total saja)
    $makeAr($custA, $today->copy(), 400_000);
    // AR4: invoice sudah soft-delete (50k, tetap masuk total, tidak masuk overdue)
    $makeAr($custA, $today->copy()->subDays(10), 50_000, true);

    $makeAp = function (Supplier $sup, Carbon $dueDate, float $remaining) use ($cabang) {
        $inv = Invoice::withoutEvents(fn () => Invoice::factory()->create([
            'cabang_id' => $cabang->id,
            'supplier_id' => $sup->id,
            'due_date' => $dueDate->toDateString(),
            'total' => $remaining,
            'status' => 'unpaid',
        ]));
        AccountPayable::create([
            'invoice_id' => $inv->id,
            'supplier_id' => $sup->id,
            'cabang_id' => $cabang->id,
            'total' => $remaining,
            'paid' => 0,
            'remaining' => $remaining,
            'currency_id' => null,
            'exchange_rate' => 1,
            'total_original' => $remaining,
            'paid_original' => 0,
            'remaining_original' => $remaining,
            'status' => 'Belum Lunas',
        ]);
    };

    // AP1: lewat 2 hari (300k -> overdue & due_soon)
    $makeAp($supA, $today->copy()->subDays(2), 300_000);
    // AP2: jatuh tempo tepat 7 hari ke depan (500k -> due_soon, bukan overdue)
    $makeAp($supB, $today->copy()->addDays(7), 500_000);
    // AP3: jatuh tempo 8 hari ke depan (700k -> total saja)
    $makeAp($supB, $today->copy()->addDays(8), 700_000);

    $exec = app(ExecutiveDashboardService::class);
    $moneyFn = \Closure::bind(fn (?int $cId, Carbon $d) => $this->money($cId, $d), $exec, ExecutiveDashboardService::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $money = $moneyFn(null, $today);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($money['receivable']['total'])->toBe(750_000.0)
        ->and($money['receivable']['overdue'])->toBe(300_000.0)
        ->and($money['receivable']['overdue_count'])->toBe(2)
        ->and($money['receivable']['overdue_customers'])->toBe(2)
        ->and($money['receivable']['overdue_over_30'])->toBe(100_000.0)
        ->and($money['receivable']['oldest_overdue_days'])->toBe(31)
        ->and($money['payable']['total'])->toBe(1_500_000.0)
        ->and($money['payable']['due_soon'])->toBe(800_000.0)
        ->and($money['payable']['due_soon_suppliers'])->toBe(2)
        ->and($money['payable']['overdue'])->toBe(300_000.0)
        ->and($money['payable']['overdue_count'])->toBe(1)
        ->and($money['payable']['overdue_suppliers'])->toBe(1)
        ->and(count($queries))->toBeLessThanOrEqual(5);

    $sqlBlob = strtolower(implode("\n", array_column($queries, 'query')));
    expect($sqlBlob)->not->toContain('date(`due_date`)');
});

it('PendingApprovalService tidak melakukan N+1 atau FOR UPDATE saat banyak SO dan OR menunggu persetujuan', function () {
    $cabang = Cabang::factory()->create();
    $staff = perfDashUser('Sales', $cabang->id);
    $owner = perfDashUser('Owner', $cabang->id);

    ApprovalRule::create([
        'document_type' => ApprovalRule::TYPE_SALE_ORDER,
        'label' => 'SO Kecil',
        'above_amount' => null,
        'up_to_amount' => 10_000_000,
        'roles' => ['Owner', 'Super Admin', 'Kasir'],
        'approver_label' => 'Owner / Kasir',
        'is_active' => true,
    ]);

    $cat = ProductCategory::factory()->create();
    $uom = UnitOfMeasure::factory()->create();
    $product = Product::factory()->create([
        'product_category_id' => $cat->id,
        'uom_id' => $uom->id,
        'sell_price' => 100_000,
        'cost_price' => 60_000,
    ]);

    $creditCustomer = Customer::factory()->create([
        'cabang_id' => $cabang->id,
        'tipe_pembayaran' => 'Kredit',
        'kredit_limit' => 50_000_000,
    ]);

    for ($i = 1; $i <= 15; $i++) {
        $so = SaleOrder::factory()->create([
            'customer_id' => $creditCustomer->id,
            'cabang_id' => $cabang->id,
            'so_number' => sprintf('SO-PERF-%04d', $i),
            'status' => 'request_approve',
            'total_amount' => 1_000_000,
            'shipping_cost' => 0,
            'created_by' => $staff->id,
            'created_at' => now()->subDays($i),
        ]);
        SaleOrderItem::create([
            'sale_order_id' => $so->id,
            'product_id' => $product->id,
            'quantity' => 10,
            'unit_price' => 100_000,
            'discount' => 0,
            'subtotal' => 1_000_000,
        ]);
    }

    for ($j = 1; $j <= 8; $j++) {
        $or = OrderRequest::factory()->create([
            'status' => 'request_approve',
            'created_by' => $staff->id,
        ]);
        OrderRequestItem::withoutEvents(fn () => OrderRequestItem::factory()->create([
            'order_request_id' => $or->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'unit_price' => 50_000,
            'subtotal' => 100_000,
        ]));
    }

    $service = app(PendingApprovalService::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $res = $service->forUser($owner, null);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $soGroup = collect($res['groups'])->firstWhere('key', 'so');
    $orGroup = collect($res['groups'])->firstWhere('key', 'or');

    expect($soGroup)->not->toBeNull()
        ->and($soGroup['count'])->toBe(15)
        ->and(count($soGroup['rows']))->toBe(5)
        ->and($soGroup['rows'][0]['note'])->not->toBeNull()
        ->and($orGroup)->not->toBeNull()
        ->and($orGroup['count'])->toBe(8)
        ->and((float) $orGroup['total'])->toBe(800_000.0);

    $sqlList = array_map(fn ($q) => strtolower($q['query']), $queries);
    $sqlBlob = implode("\n", $sqlList);

    $approvalRuleQueries = collect($sqlList)->filter(fn ($q) => str_contains($q, 'from `approval_rules`'))->count();
    $orItemQueries = collect($sqlList)->filter(fn ($q) => str_contains($q, 'from `order_request_items`'))->count();

    expect($sqlBlob)->not->toContain('for update')
        ->and($approvalRuleQueries)->toBeLessThanOrEqual(2)
        ->and($orItemQueries)->toBeLessThanOrEqual(1);
});
