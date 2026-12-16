<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pecah Satuan / ecer: barang asal (mis. 1 Dus) di gudang asal dipecah menjadi barang hasil (mis. 12 Pcs) di gudang tujuan (satu cabang, boleh sama). */
class UnitBreakdown extends Model
{
    protected $fillable = [
        'breakdown_number', 'date', 'warehouse_id', 'to_warehouse_id', 'from_product_id', 'from_rak_id', 'from_qty',
        'to_product_id', 'to_rak_id', 'to_qty', 'value', 'cost_mode', 'cost_input', 'production_cost', 'cost_coa_id', 'notes', 'created_by',
    ];

    protected $casts = ['date' => 'date', 'from_qty' => 'float', 'to_qty' => 'float', 'value' => 'float', 'cost_input' => 'float', 'production_cost' => 'float'];

    public const COST_MODES = ['per_unit' => 'Per unit hasil', 'total' => 'Total sekali proses'];

    /** Nilai total barang hasil = nilai barang asal + biaya produksi. */
    public function totalValue(): float
    {
        return round($this->value + $this->production_cost, 2);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class)->withDefault();
    }

    /** Gudang barang hasil; transaksi sebelum kolom ini ada memakai gudang asal. */
    public function toWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id')->withDefault(fn ($w, $b) => $b->warehouse);
    }

    public function fromProduct()
    {
        return $this->belongsTo(Product::class, 'from_product_id')->withDefault();
    }

    public function toProduct()
    {
        return $this->belongsTo(Product::class, 'to_product_id')->withDefault();
    }

    public function fromRak()
    {
        return $this->belongsTo(Rak::class, 'from_rak_id')->withDefault();
    }

    public function toRak()
    {
        return $this->belongsTo(Rak::class, 'to_rak_id')->withDefault();
    }

    public function costCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'cost_coa_id')->withDefault();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by')->withDefault();
    }

    public function stockMovements()
    {
        return $this->morphMany(StockMovement::class, 'fromModel', 'from_model_type', 'from_model_id');
    }

    public function journalEntries()
    {
        return $this->morphMany(JournalEntry::class, 'source', 'source_type', 'source_id');
    }
}
