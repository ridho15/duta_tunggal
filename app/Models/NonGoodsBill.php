<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Tagihan Non-Barang: pembelian non-barang dagang secara tempo (ATK, servis, renovasi) atau saldo awal hutang
 * non-barang per vendor. Hutangnya Invoice + AccountPayable, dibayar di Pembayaran Hutang.
 */
class NonGoodsBill extends Model
{
    use \App\Traits\LogsGlobalActivity;

    public const STATUS_POSTED = 'posted';

    public const STATUS_CANCELLED = 'cancelled';

    public const KIND_BILL = 'bill';

    public const KIND_OPENING = 'opening';

    protected $fillable = [
        'number', 'kind', 'supplier_id', 'cabang_id', 'bill_date', 'due_date', 'supplier_ref', 'tax_invoice_number',
        'subtotal', 'ppn_amount', 'total', 'status', 'invoice_id', 'ap_coa_id', 'notes', 'created_by',
        'cancelled_by', 'cancelled_at', 'cancel_reason',
    ];

    protected $casts = [
        'bill_date' => 'date', 'due_date' => 'date', 'cancelled_at' => 'datetime',
        'subtotal' => 'float', 'ppn_amount' => 'float', 'total' => 'float',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(NonGoodsBillItem::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withoutGlobalScopes();
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withoutGlobalScopes();
    }

    public function apCoa(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'ap_coa_id');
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

    public function isOpening(): bool
    {
        return $this->kind === self::KIND_OPENING;
    }

    public function kindLabel(): string
    {
        return $this->isOpening() ? 'Saldo awal' : 'Tagihan';
    }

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

    /**
     * Akun hutang yang didebit saat faktur ini dibayar di Pembayaran Hutang. Null = Hutang Dagang (bawaan).
     */
    public static function apCoaIdForInvoice(?Invoice $invoice): ?int
    {
        if (! $invoice || $invoice->from_model_type !== self::class) {
            return null;
        }

        $id = self::query()->whereKey($invoice->from_model_id)->value('ap_coa_id');

        return $id ? (int) $id : null;
    }
}
