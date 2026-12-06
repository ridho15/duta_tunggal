<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Serapan satu REF ke satu baris barang invoice pembelian (averaging). */
class PurchaseCostAllocation extends Model
{
    use \App\Traits\LogsGlobalActivity;

    protected $fillable = [
        'purchase_cost_id', 'invoice_item_id', 'product_id', 'qty', 'unit_idr', 'goods_value_idr', 'share_pct', 'absorbed_idr',
        'per_unit_idr', 'stock_qty', 'stock_idr', 'sold_idr', 'cost_before', 'cost_after',
    ];

    protected $casts = [
        'qty' => 'float', 'unit_idr' => 'float', 'goods_value_idr' => 'float', 'share_pct' => 'float', 'absorbed_idr' => 'float',
        'per_unit_idr' => 'float', 'stock_qty' => 'float', 'stock_idr' => 'float', 'sold_idr' => 'float', 'cost_before' => 'float', 'cost_after' => 'float',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    public function purchaseCost(): BelongsTo
    {
        return $this->belongsTo(PurchaseCost::class);
    }
}
