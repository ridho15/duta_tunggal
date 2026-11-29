<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Biaya Landed Cost per Penerimaan Barang (GR). Lihat LandedCostService. */
class LandedCost extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_LABELS = [self::STATUS_DRAFT => 'Draf', self::STATUS_POSTED => 'Diposting', self::STATUS_CANCELLED => 'Dibatalkan'];

    protected $fillable = [
        'number', 'purchase_receipt_id', 'supplier_id', 'cabang_id', 'cost_date', 'due_date', 'supplier_ref', 'tax_invoice_number',
        'currency_id', 'exchange_rate', 'status', 'subtotal', 'ppn_total', 'total', 'total_idr', 'hpp_total_idr', 'invoice_id', 'notes',
        'created_by', 'posted_by', 'posted_at', 'cancelled_by', 'cancelled_at', 'cancel_reason',
    ];

    protected $casts = [
        'cost_date' => 'date', 'due_date' => 'date', 'posted_at' => 'datetime', 'cancelled_at' => 'datetime',
        'exchange_rate' => 'float', 'subtotal' => 'float', 'ppn_total' => 'float', 'total' => 'float', 'total_idr' => 'float', 'hpp_total_idr' => 'float',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(LandedCostLine::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(LandedCostAllocation::class);
    }

    public function purchaseReceipt(): BelongsTo
    {
        return $this->belongsTo(PurchaseReceipt::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function cabang(): BelongsTo
    {
        return $this->belongsTo(Cabang::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function journalEntries(): MorphMany
    {
        return $this->morphMany(JournalEntry::class, 'source');
    }

    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }
}
