<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandedCostAllocation extends Model
{
    protected $fillable = [
        'landed_cost_id', 'purchase_receipt_item_id', 'product_id', 'qty', 'goods_value_idr', 'share_pct', 'absorbed_idr',
        'per_unit_idr', 'stock_qty', 'stock_idr', 'sold_idr', 'cost_before', 'cost_after',
    ];

    protected $casts = [
        'qty' => 'float', 'goods_value_idr' => 'float', 'share_pct' => 'float', 'absorbed_idr' => 'float', 'per_unit_idr' => 'float',
        'stock_qty' => 'float', 'stock_idr' => 'float', 'sold_idr' => 'float', 'cost_before' => 'float', 'cost_after' => 'float',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
