<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Biaya pembelian (landed cost v2) pada Invoice Pembelian: 1 baris = 1 REF.
 * source supplier = biaya dari supplier barang (Step 1, ikut hutang invoice itu); third_party = biaya pihak ke-3 (Step 2),
 * ditagih vendor lewat PurchaseCostBill (Step 3). Lihat App\Services\PurchaseCostService.
 */
class PurchaseCost extends Model
{
    use \App\Traits\LogsGlobalActivity;

    public const SOURCE_SUPPLIER = 'supplier';

    public const SOURCE_THIRD_PARTY = 'third_party';

    public const STATUS_POSTED = 'posted';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'number', 'invoice_id', 'source', 'description', 'currency_id', 'exchange_rate', 'amount', 'amount_idr', 'masuk_hpp',
        'expense_coa_id', 'cost_date', 'status', 'purchase_cost_bill_id', 'cabang_id', 'created_by', 'cancelled_by', 'cancelled_at', 'cancel_reason',
    ];

    protected $casts = [
        'cost_date' => 'date', 'cancelled_at' => 'datetime', 'masuk_hpp' => 'boolean',
        'exchange_rate' => 'float', 'amount' => 'float', 'amount_idr' => 'float',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withoutGlobalScopes();
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(PurchaseCostBill::class, 'purchase_cost_bill_id');
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function expenseCoa(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'expense_coa_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PurchaseCostAllocation::class);
    }

    public function journalEntries(): MorphMany
    {
        return $this->morphMany(JournalEntry::class, 'source');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    public function isThirdParty(): bool
    {
        return $this->source === self::SOURCE_THIRD_PARTY;
    }

    public function isBilled(): bool
    {
        return $this->purchase_cost_bill_id !== null;
    }

    public function scopeActive($query)
    {
        return $query->where('status', self::STATUS_POSTED);
    }

    /** REF pihak ke-3 aktif yang belum masuk tagihan vendor. */
    public function scopeUnbilled($query)
    {
        return $query->active()->where('source', self::SOURCE_THIRD_PARTY)->whereNull('purchase_cost_bill_id');
    }
}
