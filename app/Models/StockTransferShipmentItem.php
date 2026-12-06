<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockTransferShipmentItem extends Model
{
    use \App\Traits\LogsGlobalActivity;

    protected $fillable = [
        'stock_transfer_shipment_id', 'stock_transfer_item_id', 'quantity', 'received_quantity',
        'shortage_resolution', 'shortage_resolved_at', 'shortage_resolved_by', 'shortage_note',
    ];

    protected $casts = ['quantity' => 'float', 'received_quantity' => 'float', 'shortage_resolved_at' => 'datetime'];

    /** Qty kurang saat diterima (0 bila diterima penuh / belum diterima). */
    public function shortageQty(): float
    {
        return $this->received_quantity === null ? 0.0 : max(0.0, round($this->quantity - $this->received_quantity, 2));
    }

    /** Kekurangan yang masih di gudang transit menunggu keputusan. */
    public function hasPendingShortage(): bool
    {
        return $this->shortageQty() > 0.0001 && $this->shortage_resolution === null;
    }

    public function resolver()
    {
        return $this->belongsTo(User::class, 'shortage_resolved_by');
    }

    public function shipment()
    {
        return $this->belongsTo(StockTransferShipment::class, 'stock_transfer_shipment_id');
    }

    public function transferItem()
    {
        return $this->belongsTo(StockTransferItem::class, 'stock_transfer_item_id')->withTrashed();
    }
}
