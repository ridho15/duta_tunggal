<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerMerge extends Model
{
    protected $fillable = ['survivor_id', 'merged_id', 'moved', 'before', 'reason', 'merged_by', 'reverted_at', 'reverted_by', 'revert_reason'];

    protected $casts = ['moved' => 'array', 'before' => 'array', 'reverted_at' => 'datetime'];

    public function survivor(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'survivor_id')->withTrashed();
    }

    public function merged(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'merged_id')->withTrashed();
    }

    public function mergedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merged_by');
    }

    public function revertedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reverted_by');
    }
}
