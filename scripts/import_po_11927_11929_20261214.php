<?php

/**
 * Import PO #11927 (PO20261212-QBJA) dan PO #11929 (PO20261212-MBUY) dari V1 ke V2.
 * Mode default: --dry-run (tanpa mutasi DB). Gunakan --execute untuk menyimpan.
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\HelperController;
use App\Models\Currency;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderCurrency;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\PurchaseOrderService;
use Illuminate\Support\Facades\DB;

$execute = in_array('--execute', $argv ?? [], true);
$dryRun = !$execute;

echo "=============================================================\n";
echo "IMPORT PO 11927 & PO 11929 | MODE: " . ($dryRun ? 'DRY-RUN' : 'EXECUTE') . "\n";
echo "=============================================================\n";

$idr = Currency::where('code', 'IDR')->first();
if (!$idr) {
    fwrite(STDERR, "FATAL: Currency IDR tidak ditemukan.\n");
    exit(1);
}

$specs = [
    [
        'v1_id' => 11927,
        'v1_ref' => 'PO20261212-QBJA',
        'order_date' => '2026-12-12',
        'supplier_code' => 'I015',
        'warehouse_kode' => 'DUTA-K12',
        'tempo_hutang' => 60,
        'expected_total' => 36807168.00,
        'note' => 'Sinkron V1 PO #11927 (PO20261212-QBJA)',
        'items' => [
            ['sku' => 'ptbb028100', 'qty' => 24, 'unit_price' => 1533632.00, 'tax' => 12.00, 'tipe_pajak' => 'inklusif'],
        ],
    ],
    [
        'v1_id' => 11929,
        'v1_ref' => 'PO20261212-MBUY',
        'order_date' => '2026-12-12',
        'supplier_code' => 'R014',
        'warehouse_kode' => 'DUTA-K01.2',
        'tempo_hutang' => 1,
        'expected_total' => 8314000.00,
        'note' => 'Sinkron V1 PO #11929 (PO20261212-MBUY)',
        'items' => [
            ['sku' => 'etbg000080', 'qty' => 8, 'unit_price' => 621000.00, 'tax' => 12.00, 'tipe_pajak' => 'inklusif'],
            ['sku' => 'redt054035', 'qty' => 8, 'unit_price' => 157000.00, 'tax' => 12.00, 'tipe_pajak' => 'inklusif'],
            ['sku' => 'redt080067', 'qty' => 5, 'unit_price' => 418000.00, 'tax' => 12.00, 'tipe_pajak' => 'inklusif'],
        ],
    ],
];

$poService = app(PurchaseOrderService::class);
$hasError = false;

foreach ($specs as $spec) {
    $existing = PurchaseOrder::withoutGlobalScopes()
        ->where(function ($q) use ($spec) {
            $q->where('legacy_reference_number', $spec['v1_ref'])
              ->orWhere('legacy_legacy_id', $spec['v1_id']);
        })
        ->first();

    if ($existing) {
        echo "[SKIP] V1 #{$spec['v1_id']} ({$spec['v1_ref']}) sudah ada: {$existing->po_number} (id={$existing->id}, status={$existing->status}, total={$existing->total_amount})\n";
        continue;
    }

    $supplier = Supplier::where('code', $spec['supplier_code'])->first();
    $warehouse = Warehouse::where('cabang_id', 2)->where('kode', $spec['warehouse_kode'])->first();

    if (!$supplier || !$warehouse) {
        echo "[BLOCKED] V1 #{$spec['v1_id']} supplier/warehouse tidak ditemukan (sup={$spec['supplier_code']}, wh={$spec['warehouse_kode']})\n";
        $hasError = true;
        continue;
    }

    $resolvedItems = [];
    $calcTotal = 0.0;
    foreach ($spec['items'] as $itemSpec) {
        $product = Product::whereRaw('LOWER(sku) = ?', [strtolower($itemSpec['sku'])])->first();
        if (!$product) {
            echo "[BLOCKED] SKU {$itemSpec['sku']} tidak ditemukan.\n";
            $hasError = true;
            continue 2;
        }
        $sub = (float) HelperController::hitungSubtotal(
            (float) $itemSpec['qty'],
            (float) $itemSpec['unit_price'],
            0.0,
            (float) $itemSpec['tax'],
            $itemSpec['tipe_pajak']
        );
        $calcTotal += $sub;
        $resolvedItems[] = $itemSpec + ['product' => $product, 'subtotal' => $sub];
    }

    if (abs($calcTotal - $spec['expected_total']) > 0.01) {
        echo "[BLOCKED] Total hitung {$calcTotal} != expected {$spec['expected_total']}\n";
        $hasError = true;
        continue;
    }

    if ($dryRun) {
        echo "[READY] V1 #{$spec['v1_id']} ({$spec['v1_ref']}) -> Sup=[{$supplier->id}]{$supplier->perusahaan}, WH=[{$warehouse->id}]{$warehouse->kode}, tgl={$spec['order_date']}, items=" . count($resolvedItems) . ", total=" . number_format($calcTotal, 2, ',', '.') . "\n";
        continue;
    }

    $po = DB::transaction(function () use ($spec, $supplier, $warehouse, $idr, $resolvedItems, $poService) {
        $poNumber = HelperController::generatePoNumber();
        while (PurchaseOrder::withoutGlobalScopes()->where('po_number', $poNumber)->exists()) {
            $poNumber = HelperController::generatePoNumber();
        }

        $poRecord = new PurchaseOrder();
        $poRecord->fill([
            'supplier_id' => $supplier->id,
            'cabang_id' => 2,
            'warehouse_id' => $warehouse->id,
            'po_number' => $poNumber,
            'order_date' => $spec['order_date'],
            'expected_date' => $spec['order_date'],
            'top_type' => 'cod',
            'tempo_hutang' => $spec['tempo_hutang'],
            'is_import' => false,
            'is_asset' => false,
            'note' => $spec['note'],
            'status' => 'approved',
            'created_by' => 1,
            'total_amount' => 0,
            'date_approved' => $spec['order_date'],
            'approved_by' => 1,
        ]);
        $poRecord->legacy_source_name = 'duabelas';
        $poRecord->legacy_legacy_id = $spec['v1_id'];
        $poRecord->legacy_reference_number = $spec['v1_ref'];
        $poRecord->save();

        foreach ($resolvedItems as $ri) {
            PurchaseOrderItem::create([
                'purchase_order_id' => $poRecord->id,
                'product_id' => $ri['product']->id,
                'quantity' => $ri['qty'],
                'unit_price' => $ri['unit_price'],
                'original_unit_price' => $ri['unit_price'],
                'discount' => 0,
                'tax' => $ri['tax'],
                'tipe_pajak' => $ri['tipe_pajak'],
                'currency_id' => $idr->id,
            ]);
        }

        PurchaseOrderCurrency::create([
            'purchase_order_id' => $poRecord->id,
            'currency_id' => $idr->id,
            'nominal' => 1.0,
        ]);

        $poService->updateTotalAmount($poRecord);
        $poRecord->refresh();

        return $poRecord;
    });

    echo "[CREATED] V1 #{$spec['v1_id']} ({$spec['v1_ref']}) -> V2 {$po->po_number} (id={$po->id}, status={$po->status}, total={$po->total_amount})\n";
}

exit($hasError ? 1 : 0);
