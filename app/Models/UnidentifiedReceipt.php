<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Dana masuk yang belum diketahui customernya; dialihkan ke titip dana customer setelah teridentifikasi. */
class UnidentifiedReceipt extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_ASSIGNED = 'assigned';

    protected $fillable = [
        'number', 'cabang_id', 'receipt_date', 'coa_id', 'amount', 'payment_method', 'reference', 'notes',
        'status', 'customer_id', 'deposit_id', 'assigned_date', 'assigned_by', 'created_by',
    ];

    protected $casts = [
        'receipt_date' => 'date',
        'assigned_date' => 'date',
        'amount' => 'decimal:2',
    ];

    public function coa(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'coa_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function deposit(): BelongsTo
    {
        return $this->belongsTo(Deposit::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function journalEntries(): MorphMany
    {
        return $this->morphMany(JournalEntry::class, 'source');
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public static function account(): ?ChartOfAccount
    {
        return ChartOfAccount::query()->where('code', config('coa.unidentified_deposit'))->where('is_active', true)->first();
    }
}
