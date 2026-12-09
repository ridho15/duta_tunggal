<?php

namespace App\Models;

use App\Traits\LogsGlobalActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkSchedule extends Model
{
    use LogsGlobalActivity;

    protected $fillable = ['role_id', 'enabled', 'use_custom', 'days', 'overtime_date', 'overtime_until', 'overtime_note', 'updated_by'];

    protected $casts = [
        'enabled' => 'boolean',
        'use_custom' => 'boolean',
        'days' => 'array',
        'overtime_date' => 'date',
    ];

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
