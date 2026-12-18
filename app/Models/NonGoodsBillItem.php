<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NonGoodsBillItem extends Model
{
    protected $fillable = ['non_goods_bill_id', 'coa_id', 'description', 'amount'];

    protected $casts = ['amount' => 'float'];

    public function coa(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'coa_id');
    }
}
