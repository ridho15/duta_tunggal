<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LandedCostLine extends Model
{
    protected $fillable = ['landed_cost_id', 'description', 'amount', 'ppn_amount', 'masuk_hpp', 'expense_coa_id'];

    protected $casts = ['amount' => 'float', 'ppn_amount' => 'float', 'masuk_hpp' => 'boolean'];

    public function expenseCoa(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'expense_coa_id');
    }
}
