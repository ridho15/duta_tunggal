<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Tagihan Biaya Vendor (landed cost v2, Step 3): hutang ke vendor pihak ke-3 dari 1..n REF + PPN. */
class PurchaseCostBill extends Model
{
    use \App\Traits\LogsGlobalActivity;

    public const STATUS_POSTED = 'posted';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'number', 'supplier_id', 'cabang_id', 'bill_date', 'due_date', 'supplier_ref', 'tax_invoice_number', 'subtotal', 'ppn_amount', 'total',
        'status', 'invoice_id', 'notes', 'created_by', 'cancelled_by', 'cancelled_at', 'cancel_reason',
    ];

    protected $casts = [
        'bill_date' => 'date', 'due_date' => 'date', 'cancelled_at' => 'datetime',
        'subtotal' => 'float', 'ppn_amount' => 'float', 'total' => 'float',
    ];

    public function costs(): HasMany
    {
        return $this->hasMany(PurchaseCost::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withoutGlobalScopes();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withoutGlobalScopes();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function journalEntries(): MorphMany
    {
        return $this->morphMany(JournalEntry::class, 'source');
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /** Sudah ada pembayaran (sebagian / lunas) di Pembayaran Hutang. */
    public function paidAmount(): float
    {
        return (float) ($this->invoice?->accountPayable?->paid ?? 0);
    }

    public function statusLabel(): string
    {
        if ($this->isCancelled()) {
            return 'Dibatalkan';
        }
        $ap = $this->invoice?->accountPayable;
        if ($ap && (float) $ap->remaining <= 0.01) {
            return 'Lunas';
        }

        return $this->paidAmount() > 0.01 ? 'Dibayar sebagian' : 'Belum dibayar';
    }
}
