<?php

namespace Tests\Unit;

use App\Models\PurchaseOrderItem;
use App\Services\PurchaseInvoiceAccountingService;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class PurchaseInvoiceNonTaxResolutionTest extends TestCase
{
    private function invokeProtected(PurchaseInvoiceAccountingService $service, string $method, array $args): mixed
    {
        $ref = new ReflectionMethod($service, $method);
        $ref->setAccessible(true);

        return $ref->invokeArgs($service, $args);
    }

    public function test_non_tax_po_item_with_stale_tax_rate_resolves_to_zero_ppn(): void
    {
        $service = new PurchaseInvoiceAccountingService();

        $poItem = new PurchaseOrderItem([
            'product_id' => 1347,
            'unit_price' => 5400,
            'discount' => 0,
            'tax' => 11.00,
            'tipe_pajak' => 'none',
        ]);
        $poItem->setRelation('product', null);

        $receiptItem = (object) [
            'product_id' => 1347,
            'product' => null,
        ];

        $line = $this->invokeProtected($service, 'buildReceiptBackedInvoiceItem', [$receiptItem, $poItem, 4.0]);

        $this->assertSame(0.0, $line['tax_rate']);
        $this->assertSame(0.0, $line['tax_amount']);
        $this->assertSame(21600.0, $line['subtotal']);
        $this->assertSame(21600.0, $line['total']);
    }

    public function test_apply_tax_lines_ignores_stale_rate_when_tipe_pajak_is_non_pajak(): void
    {
        $service = new PurchaseInvoiceAccountingService();

        $items = [[
            'product_id' => 1347,
            'quantity' => 4,
            'price' => 5400,
            'subtotal' => 21600,
            'total' => 21600,
            'tax_rate' => 11,
            'tax_amount' => 2376,
        ]];

        $sourceLines = new Collection([[
            'product_id' => 1347,
            'quantity' => 4.0,
            'tax_rate' => 11.0,
            'tipe_pajak' => 'Non Pajak',
        ]]);

        $summary = $this->invokeProtected($service, 'applyTaxLinesToItems', [$items, $sourceLines, null, 21600.0]);

        $this->assertSame(0.0, $summary['tax_amount']);
        $this->assertSame(0.0, $summary['effective_rate']);
        $this->assertTrue($summary['all_non_tax']);
        $this->assertSame(0.0, $summary['items'][0]['tax_rate']);
        $this->assertSame(0.0, $summary['items'][0]['tax_amount']);
    }

    public function test_inclusive_po_item_keeps_ppn_calculation_unchanged(): void
    {
        $service = new PurchaseInvoiceAccountingService();

        $poItem = new PurchaseOrderItem([
            'product_id' => 16713,
            'unit_price' => 790000,
            'discount' => 0,
            'tax' => 11.00,
            'tipe_pajak' => 'inklusif',
        ]);
        $poItem->setRelation('product', null);

        $receiptItem = (object) [
            'product_id' => 16713,
            'product' => null,
        ];

        $line = $this->invokeProtected($service, 'buildReceiptBackedInvoiceItem', [$receiptItem, $poItem, 50.0]);

        $this->assertSame(11.0, $line['tax_rate']);
        $this->assertSame(35585585.59, $line['subtotal']);
        $this->assertSame(3914414.41, $line['tax_amount']);
        $this->assertSame(39500000.0, round($line['subtotal'] + $line['tax_amount'], 2));
    }
}
