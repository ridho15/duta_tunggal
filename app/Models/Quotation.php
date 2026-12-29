<?php

namespace App\Models;

use App\Models\Scopes\CabangScope;
use App\Traits\LogsGlobalActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class Quotation extends Model
{
    use SoftDeletes, HasFactory, LogsGlobalActivity;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_REQUEST_APPROVE = 'request_approve';
    public const STATUS_APPROVE = 'approve';
    public const STATUS_REJECT = 'reject';

    /**
     * Status SO yang MELEPAS penawaran sehingga bisa dipakai lagi. Status yang dipakai sistem adalah `reject` (ditolak kasir/atasan)
     * dan `canceled`; ejaan `rejected`/`cancelled` dipertahankan untuk data lama. Dulu hanya ejaan lama yang dicek, sehingga
     * penawaran yang SO-nya ditolak tidak pernah bisa dibuatkan SO lagi.
     */
    public const RELEASED_SALE_ORDER_STATUSES = ['reject', 'rejected', 'canceled', 'cancelled'];
    public const STATUS_EXPIRED = 'expired';

    /**
     * Hanya Draft dan Ditolak yang boleh diubah/dihapus. Quotation yang sedang menunggu
     * persetujuan, sudah disetujui, atau kedaluwarsa TERKUNCI (revisi lewat versi baru).
     */
    public const EDITABLE_STATUSES = [self::STATUS_DRAFT, self::STATUS_REJECT];

    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_REQUEST_APPROVE => 'Menunggu Persetujuan',
        self::STATUS_APPROVE => 'Disetujui',
        self::STATUS_REJECT => 'Ditolak',
        self::STATUS_EXPIRED => 'Kedaluwarsa',
    ];

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? (string) $this->status;
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE_STATUSES, true);
    }

    /**
     * Harga efektif (setelah diskon) terendah per produk dari penawaran yang sudah disetujui: jalur sah untuk harga di bawah batas.
     * $allowExpired: SO yang sudah dibuat dari penawaran itu tetap sah walau penawarannya kemudian lewat masa berlaku.
     *
     * @return array<int, float> product_id => harga efektif yang disetujui
     */
    public static function approvedEffectivePrices($quotationId, bool $allowExpired = false): array
    {
        if (! $quotationId) {
            return [];
        }
        $quotation = static::query()->with('quotationItem')->find($quotationId);
        $statuses = $allowExpired ? [self::STATUS_APPROVE, self::STATUS_EXPIRED] : [self::STATUS_APPROVE];
        if (! $quotation || ! in_array($quotation->status, $statuses, true)) {
            return [];
        }

        $prices = [];
        foreach ($quotation->quotationItem as $qi) {
            $effective = (float) $qi->unit_price * (1 - max(0.0, min(100.0, (float) ($qi->discount ?? 0))) / 100);
            $prices[(int) $qi->product_id] = min($prices[(int) $qi->product_id] ?? INF, $effective);
        }

        return $prices;
    }

    /**
     * Sudah lewat masa berlaku: ditandai expired oleh job harian, ATAU masih "approve" tetapi
     * valid_until sudah lewat (job belum berjalan). valid_until yang jatuh HARI INI masih berlaku.
     */
    public function isExpired(): bool
    {
        if ($this->status === self::STATUS_EXPIRED) {
            return true;
        }

        return $this->status === self::STATUS_APPROVE
            && $this->valid_until !== null
            && $this->valid_until->copy()->startOfDay()->lt(now()->startOfDay());
    }

    /**
     * Alasan quotation TIDAK boleh dijadikan Sales Order (null = boleh).
     */
    public function unusableReasonForSaleOrder(): ?string
    {
        $number = $this->quotation_number;

        if ($this->status === self::STATUS_EXPIRED || $this->isExpired()) {
            $until = $this->valid_until?->format('d/m/Y');

            return "Quotation {$number} sudah kedaluwarsa" . ($until ? " (berlaku sampai {$until})" : '') . '. Buat revisi untuk memperbarui penawaran.';
        }

        if ($this->status !== self::STATUS_APPROVE) {
            return "Quotation {$number} berstatus \"" . (self::STATUS_LABELS[$this->status] ?? $this->status) . '" sehingga belum dapat dijadikan Sales Order.';
        }

        if ($this->superseded_at !== null) {
            return "Quotation {$number} sudah digantikan oleh revisi yang lebih baru. Gunakan versi terbaru.";
        }

        if ($this->saleOrders()->whereNotIn('status', self::RELEASED_SALE_ORDER_STATUSES)->exists()) {
            $soNumbers = $this->saleOrders()->whereNotIn('status', self::RELEASED_SALE_ORDER_STATUSES)->pluck('so_number')->implode(', ');
            return "Quotation {$number} sudah digunakan untuk Sales Order ({$soNumbers}).";
        }

        return null;
    }

    /** Quotation yang boleh dijadikan SO: Approved, belum kedaluwarsa, belum digantikan revisi, belum pernah dibuatkan SO aktif. */
    public function scopeUsable(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_APPROVE)
            ->whereNull('superseded_at')
            ->where(function (Builder $q) {
                $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', now()->toDateString());
            })
            ->whereDoesntHave('saleOrders', function (Builder $q) {
                $q->whereNotIn('status', self::RELEASED_SALE_ORDER_STATUSES);
            });
    }

    /** Approved yang valid_until-nya sudah lewat (kandidat job "quotations:expire"). */
    public function scopeOverdueApproved(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_APPROVE)
            ->whereNotNull('valid_until')
            ->whereDate('valid_until', '<', now()->toDateString());
    }

    public function revisionOf()
    {
        return $this->belongsTo(Quotation::class, 'revision_of_id');
    }

    public function revisions()
    {
        return $this->hasMany(Quotation::class, 'revision_of_id');
    }

    public function saleOrders()
    {
        return $this->hasMany(SaleOrder::class, 'quotation_id');
    }
    protected $table = 'quotations';
    protected $casts = [
        'date' => 'datetime',
        'valid_until' => 'datetime',
        'request_approve_at' => 'datetime',
        'reject_at' => 'datetime',
        'approve_at' => 'datetime',
        'superseded_at' => 'datetime',
        'expired_at' => 'datetime',
        'exchange_rate' => 'decimal:8',
        'tempo_khusus' => 'boolean',
    ];

    protected $fillable = [
        'quotation_number',
        'customer_id',
        'date',
        'valid_until',
        'currency_id',
        'exchange_rate',
        'tempo_pembayaran',
        'tempo_khusus',
        'shipped_to',
        'shipping_recipient_name',
        'shipping_recipient_phone',
        'total_amount',
        'status_payment',
        'po_file_path',
        'notes',
        'status', // 'draft','request_approve','approve','reject','expired'
        'created_by',
        'request_approve_by',
        'request_approve_at',
        'reject_by',
        'reject_at',
        'approve_by',
        'approve_at',
        'auto_approved_reason',
        'cabang_id',
        'revision_of_id',
        'revision_no',
        'superseded_at',
        'expired_at',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id')->withDefault();
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class, 'currency_id')->withDefault();
    }

    public function quotationItem()
    {
        return $this->hasMany(QuotationItem::class, 'quotation_id');
    }

    /**
     * Apakah ada baris penawaran dengan harga efektif (setelah diskon) di bawah harga batas produk.
     * Dipakai leveling approval: penawaran di bawah batas hanya boleh di-approve Owner/Super Admin
     * atau penyetuju yang ditunjuk (permission "approve quotation floor"), bukan Sales Manager biasa.
     * Perhitungan sama dengan tampilan "harga batas" di halaman detail penawaran.
     */
    public function hasBelowFloorPrice(): bool
    {
        $this->loadMissing('customer');
        foreach ($this->quotationItem()->with('product.productCategory')->get() as $item) {
            if (! $item->product) {
                continue;
            }

            $floor = \App\Support\ProductPriceLimitation::getMinimumAllowedPrice($item->product, $this->customer);
            if ($floor <= 0) {
                continue;
            }

            $discount = max(0.0, min(100.0, (float) ($item->discount ?? 0)));
            $effective = (float) $item->unit_price * (1 - $discount / 100);

            if ($effective - $floor < -0.005) {
                return true;
            }
        }

        return false;
    }

    /** Tempo penawaran berbeda dari Tempo Kredit Master Customer: perlu disetujui seperti harga di bawah batas. */
    public function hasCustomTempo(): bool
    {
        $this->loadMissing('customer');

        return $this->tempo_pembayaran !== null && $this->customer?->exists
            && (int) $this->tempo_pembayaran !== $this->customer->tempoBerlaku();
    }

    public function needsSpecialApproval(): bool
    {
        return $this->hasCustomTempo() || $this->hasBelowFloorPrice();
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by')->withDefault();
    }

    public function requestApproveBy()
    {
        return $this->belongsTo(User::class, 'request_approve_by')->withDefault();
    }

    public function rejectBy()
    {
        return $this->belongsTo(User::class, 'reject_by')->withDefault();
    }

    public function approveBy()
    {
        return $this->belongsTo(User::class, 'approve_by')->withDefault();
    }

    public function cabang()
    {
        return $this->belongsTo(Cabang::class, 'cabang_id')->withDefault();
    }

    protected static function booted()
    {
        static::addGlobalScope(new CabangScope);

        // Auto-assign cabang_id when creating so new quotations are branch-scoped
        static::creating(function ($model) {
            if (empty($model->cabang_id)) {
                $model->cabang_id = Auth::user()?->cabang_id;
            }

            // Pembuat selalu tercatat, apa pun jalur pembuatannya (Filament, API/React, seeder, impor).
            if (empty($model->created_by) && Auth::check()) {
                $model->created_by = Auth::id();
            }
        });

        // Revisi yang DISETUJUI menggantikan versi sebelumnya (tidak dapat lagi dijadikan SO).
        static::updated(function (Quotation $quotation) {
            if ($quotation->wasChanged('status')
                && $quotation->status === self::STATUS_APPROVE
                && $quotation->revision_of_id
            ) {
                static::withoutGlobalScopes()
                    ->whereKey($quotation->revision_of_id)
                    ->whereNull('superseded_at')
                    ->update(['superseded_at' => now()]);
            }
        });

        static::deleting(function ($quotation) {
            if ($quotation->isForceDeleting()) {
                $quotation->quotationItem()->forceDelete();
            } else {
                $quotation->quotationItem()->delete();
            }
        });

        static::restoring(function ($quotation) {
            $quotation->quotationItem()->withTrashed()->restore();
        });
    }
}
