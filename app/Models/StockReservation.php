<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class StockReservation extends Model
{
    use \App\Traits\LogsGlobalActivity;

    use HasFactory;
    protected $fillable = [
        'sale_order_id',
        'sale_order_item_id',
        'material_issue_id',
        'product_id',
        'quantity',
        'warehouse_id',
        'rak_id',
        'delivery_order_id',
        'stock_transfer_item_id', // cadangan stok asal mutasi yang sudah disetujui, belum dikirim
    ];

    public function saleOrder()
    {
        return $this->belongsTo(SaleOrder::class);
    }

    public function saleOrderItem()
    {
        return $this->belongsTo(SaleOrderItem::class);
    }

    public function materialIssue()
    {
        return $this->belongsTo(\App\Models\MaterialIssue::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function rak()
    {
        return $this->belongsTo(Rak::class);
    }

    public function deliveryOrder()
    {
        return $this->belongsTo(DeliveryOrder::class);
    }
}
