<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StockOpnameItem extends Model
{
    use \App\Traits\LogsGlobalActivity;

    use HasFactory;

    protected $table = 'stock_opname_items';

    protected $fillable = [
        'stock_opname_id',
        'product_id',
        'rak_id',
        'system_qty',
        'physical_qty',
        'difference_qty',
        'unit_cost',
        'average_cost',
        'difference_value',
        'total_value',
        'notes',
    ];

    protected $casts = [
        'system_qty' => 'float',
        'physical_qty' => 'float',
        'difference_qty' => 'float',
        'unit_cost' => 'float',
        'average_cost' => 'float',
        'difference_value' => 'float',
        'total_value' => 'float',
    ];

    protected static function booted()
    {
        static::saving(function (StockOpnameItem $item) {
            // physical_qty === null means "belum dihitung fisik" — leave the variance columns
            // null too, instead of computing them as if a real count of 0 had been entered.
            if (is_null($item->physical_qty)) {
                $item->difference_qty = null;
                $item->difference_value = null;
                $item->total_value = null;

                return;
            }

            $systemQty = (float) ($item->system_qty ?? 0);
            $physicalQty = (float) $item->physical_qty;
            $item->difference_qty = $physicalQty - $systemQty;

            $unitCost = (float) ($item->unit_cost ?: ($item->average_cost ?: 0));
            $item->difference_value = $item->difference_qty * $unitCost;
            $item->total_value = $physicalQty * $unitCost;
        });
    }

    public function stockOpname()
    {
        return $this->belongsTo(StockOpname::class, 'stock_opname_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id')->withDefault();
    }

    public function rak()
    {
        return $this->belongsTo(Rak::class, 'rak_id');
    }

    /**
     * Calculate average cost based on purchase transactions
     */
    public function calculateAverageCost()
    {
        // Get all purchase receipts for this product before the opname date
        $opnameDate = $this->stockOpname->opname_date ?? now();

        $purchaseItems = \App\Models\PurchaseReceiptItem::where('product_id', $this->product_id)
            ->whereHas('purchaseReceipt', function($query) use ($opnameDate) {
                $query->where('receipt_date', '<=', $opnameDate);
            })
            ->with(['purchaseReceipt', 'purchaseOrderItem'])
            ->orderBy('purchase_receipt_items.created_at', 'asc')
            ->get();

        if ($purchaseItems->isEmpty()) {
            return 0;
        }

        $totalQuantity = 0;
        $totalValue = 0;

        foreach ($purchaseItems as $item) {
            $quantity = $item->qty_received ?? 0;
            $unitPrice = $item->purchaseOrderItem->unit_price ?? 0;

            $totalQuantity += $quantity;
            $totalValue += ($quantity * $unitPrice);
        }

        return $totalQuantity > 0 ? $totalValue / $totalQuantity : 0;
    }

    /**
     * Calculate total value based on physical quantity and average cost
     */
    public function calculateTotalValue()
    {
        // Use stored average_cost if available, otherwise calculate it
        $averageCost = $this->average_cost ?: $this->calculateAverageCost();
        return $this->physical_qty * $averageCost;
    }

    /**
     * Calculate difference value based on variance and average cost
     */
    public function calculateDifferenceValue()
    {
        return $this->difference_qty * $this->average_cost;
    }
}
