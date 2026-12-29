<?php

namespace App\Models;

use App\Models\InventoryStock;
use App\Models\Scopes\CabangScope;
use App\Traits\LogsGlobalActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class SaleOrder extends Model
{
    use SoftDeletes, HasFactory, LogsGlobalActivity;

    /**
     * SO yang boleh dibuatkan Delivery Order (selama masih ada sisa kuantitas).
     */
    public const DELIVERABLE_STATUSES = ['approved', 'confirmed', 'partially_delivered'];

    /**
     * Status SO yang dikelola otomatis dari progres pengiriman (SaleOrderStatusSynchronizer).
     */
    /**
     * Status yang diturunkan otomatis dari progres pengiriman. Ko Handy 21 Nov 2026: semua barang terkirim -> "Diterima"
     * (received); transaksi baru "Selesai" (completed) saat sales menekan tombol Selesai, dan tidak dimundurkan otomatis.
     */
    public const DELIVERY_MANAGED_STATUSES = ['approved', 'confirmed', 'partially_delivered', 'received'];

    /**
     * SO yang invoice-nya boleh muncul di penerimaan customer. Invoice diterbitkan PER DO,
     * jadi SO yang baru terkirim sebagian (partially_delivered) harus ikut.
     */
    public const INVOICEABLE_STATUSES = ['confirmed', 'received', 'completed', 'partially_delivered'];

    /**
     * SO yang masih berjalan (sudah disetujui tetapi belum selesai) — dasar widget "SO Belum Selesai".
     * Draft / menunggu persetujuan belum berjalan; completed / closed / reject / canceled sudah berakhir.
     */
    public const OUTSTANDING_STATUSES = ['approved', 'confirmed', 'partial_confirmed', 'partially_delivered', 'request_close'];

    public const STATUS_LABELS = [
        'draft' => 'Draft',
        // Label tampil mengikuti Spesifikasi UI/UX 7.2
        'request_approve' => 'Menunggu approve kasir',
        'approved' => 'Siap dibuatkan DO',
        'confirmed' => 'Dikonfirmasi',
        'partial_confirmed' => 'Dikonfirmasi Sebagian',
        'partially_delivered' => 'Dikirim Sebagian',
        'completed' => 'Selesai',
        'received' => 'Diterima',
        'request_close' => 'Minta Ditutup',
        'closed' => 'Ditutup',
        'reject' => 'Ditolak',
        'canceled' => 'Dibatalkan',
    ];

    public const STATUS_COLORS = [
        'draft' => 'gray',
        'request_approve' => 'primary',
        'approved' => 'success',
        'confirmed' => 'success',
        'partial_confirmed' => 'warning',
        'partially_delivered' => 'warning',
        'completed' => 'success',
        'received' => 'primary',
        'request_close' => 'warning',
        'closed' => 'danger',
        'reject' => 'danger',
        'canceled' => 'danger',
    ];

    public static function statusLabel(?string $status): string
    {
        return self::STATUS_LABELS[$status ?? ''] ?? ($status ? ucfirst(str_replace('_', ' ', $status)) : '-');
    }

    public static function statusColor(?string $status): string
    {
        return self::STATUS_COLORS[$status ?? ''] ?? 'gray';
    }

    /**
     * SO yang masih bisa dikirim: status layak + masih ada item dengan sisa kuantitas yang
     * belum terikat ke DO manapun (terkirim ATAU sedang diproses).
     *
     * @param  array<int,int>  $alwaysIncludeIds  SO yang tetap ditampilkan (mis. sudah terhubung ke DO yang sedang diedit)
     */
    public function scopeDeliverable(Builder $query, array $alwaysIncludeIds = []): Builder
    {
        return $query->where(function (Builder $outer) use ($alwaysIncludeIds) {
            $outer->where(function (Builder $main) {
                $table = $main->getModel()->getTable();
                $main->whereIn($table . '.status', self::DELIVERABLE_STATUSES)
                    ->where(function ($q) use ($table) {
                        $q->whereDoesntHave('customer', function (Builder $c) {
                            $c->where('tipe_pembayaran', 'like', '%COD%');
                        })
                        ->orWhereNotNull($table . '.cashier_approved_at');
                    })
                    ->whereHas('saleOrderItem', function (Builder $items) {
                        $items->whereRaw(\App\Services\SaleOrderDeliveryProgress::availableQuantitySql('sale_order_items') . ' > 0');
                    });
            });

            if ($alwaysIncludeIds !== []) {
                $outer->orWhereIn($outer->getModel()->getTable() . '.id', $alwaysIncludeIds);
            }
        });
    }
    protected $table = 'sale_orders';
    protected $casts = [
        'order_date' => 'datetime',
        'delivery_date' => 'datetime',
        'request_approve_at' => 'datetime',
        'request_close_at' => 'datetime',
        'approve_at' => 'datetime',
        'close_at' => 'datetime',
        'completed_at' => 'datetime',
        'reject_at' => 'datetime',
        'warehouse_confirmed_at' => 'datetime',
        'exchange_rate' => 'decimal:8',
        'shipping_cost' => 'decimal:2',
        'is_backorder' => 'boolean',
        'backorder_approved_at' => 'datetime',
        'cashier_approved_at' => 'datetime',
    ];
    protected $fillable = [
        'customer_id',
        'quotation_id',
        'so_number',
        'order_date',
        'status', // draft, request_approve, request_close, approved, closed, completed, confirmed, received, canceled, 'reject
        'delivery_date',
        'total_amount',
        'shipping_cost', // ongkos kirim (di luar total_amount barang)
        'request_approve_by',
        'request_approve_at',
        'request_close_by',
        'request_close_at',
        'approve_by',
        'approve_at',
        'auto_approved_reason',
        'close_by',
        'close_at',
        'completed_at',
        'shipped_to',
        'shipping_recipient_name',
        'shipping_recipient_phone',
        'customer_po_number',
        'reject_by',
        'reject_at',
        'reason_close',
        'tipe_pengiriman', // Ambil Sendiri, Kirim Langsung
        'tempo_pembayaran',
        'currency_id',
        'exchange_rate',
        'created_by',
        'warehouse_confirmed_at',
        'cabang_id',
        'notes',
        'is_backorder',
        'backorder_reason',
        'backorder_approved_by',
        'backorder_approved_at',
        'cashier_approved_by',
        'cashier_approved_at',
        'cashier_note',
    ];

    public function cashierApprovedBy()
    {
        return $this->belongsTo(User::class, 'cashier_approved_by')->withDefault();
    }

    public function setShippingCostAttribute($value): void
    {
        $this->attributes['shipping_cost'] = ($value === null || $value === '') ? 0 : $value;
    }

    /** Total yang harus dibayar customer: nilai barang (total_amount) + ongkos kirim. Dipakai cek limit kredit & verifikasi kasir. */
    public function grandTotal(): float
    {
        return round((float) $this->total_amount + (float) $this->shipping_cost, 2);
    }

    /**
     * Pelanggaran batas harga master produk pada item SO ini (harga efektif setelah diskon di bawah batas).
     * Dipakai saat persetujuan: harga yang tidak sesuai batas tidak boleh disetujui Kasir (perlu atasan).
     *
     * @return array<int, string> pesan per item yang melanggar
     */
    public function priceLimitViolations(): array
    {
        $this->loadMissing(['saleOrderItem.product.productCategory', 'customer']);
        $messages = [];
        // Harga yang sudah disetujui lewat Penawaran (asal SO ini) bukan pelanggaran: penawaran adalah jalur persetujuannya
        $approvedQuotePrices = Quotation::approvedEffectivePrices($this->quotation_id, true);

        foreach ($this->saleOrderItem as $item) {
            if (! $item->product) {
                continue;
            }
            $unitPrice = (float) \App\Helpers\MoneyHelper::parseHighPrecision($item->unit_price ?? 0);
            $discount = (float) ($item->discount ?? 0);
            $message = \App\Support\ProductPriceLimitation::validatePrice($item->product, $unitPrice, $discount, $this->customer);
            $approvedFloor = $approvedQuotePrices[(int) $item->product_id] ?? null;
            if ($message && $approvedFloor !== null && $unitPrice * (1 - max(0.0, min(100.0, $discount)) / 100) + 0.005 >= $approvedFloor) {
                $message = null;
            }
            if ($message) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    public function isCod(): bool
    {
        $tipe = (string) ($this->customer?->tipe_pembayaran ?? '');
        return str_contains(strtoupper($tipe), 'COD');
    }

    public function isCashierApproved(): bool
    {
        return ! is_null($this->cashier_approved_at);
    }

    public function canCreateDeliveryOrder(): bool
    {
        if ($this->isCod() && ! $this->isCashierApproved()) {
            return false;
        }
        return in_array($this->status, self::DELIVERABLE_STATUSES);
    }

    public function recipientName(): string
    {
        return filled($this->shipping_recipient_name)
            ? (string) $this->shipping_recipient_name
            : (string) ($this->customer?->name ?: $this->customer?->perusahaan ?: '-');
    }

    public function recipientPhone(): ?string
    {
        return filled($this->shipping_recipient_phone)
            ? (string) $this->shipping_recipient_phone
            : ($this->customer?->telephone ?: $this->customer?->phone);
    }

    public function shippingAddress(): ?string
    {
        return filled($this->shipped_to)
            ? (string) $this->shipped_to
            : ($this->customer?->address);
    }


    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id')->withDefault();
    }

    /**
     * Tempo (hari) untuk faktur: tempo khusus yang disetujui lewat Penawaran, selain itu Master Customer saat ini
     * (Ko Handy 29 Des 2026: SO langsung selalu mengikuti master).
     */
    public function tempoBerlaku(): int
    {
        return \App\Services\SalesOrderService::tempoFor($this->customer, $this->quotation_id ? $this->quotation : null);
    }

    public function quotation()
    {
        return $this->belongsTo(Quotation::class, 'quotation_id')->withDefault();
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class, 'currency_id')->withDefault();
    }

    public function saleOrderItem()
    {
        return $this->hasMany(SaleOrderItem::class, 'sale_order_id');
    }

    /**
     * Alias for saleOrderItem() to support legacy/consumers expecting ->items
     */
    public function items()
    {
        return $this->saleOrderItem();
    }

    public function requestApproveBy()
    {
        return $this->belongsTo(User::class, 'request_approve_by')->withDefault();
    }

    public function requestCloseBy()
    {
        return $this->belongsTo(User::class, 'request_close_by')->withDefault();
    }

    public function approveBy()
    {
        return $this->belongsTo(User::class, 'approve_by')->withDefault();
    }

    public function closeBy()
    {
        return $this->belongsTo(User::class, 'close_by')->withDefault();
    }

    public function rejectBy()
    {
        return $this->belongsTo(User::class, 'reject_by')->withDefault();
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by')->withDefault();
    }

    public function deliveryOrder()
    {
        return $this->belongsToMany(DeliveryOrder::class, 'delivery_sales_orders', 'sales_order_id', 'delivery_order_id');
    }

    public function deliverySalesOrder()
    {
        return $this->hasMany(DeliverySalesOrder::class, 'sales_order_id');
    }

    /**
     * Warehouse confirmations linked to this SO via polymorphic relationship.
     * Previously hasOne('sale_order_id') — now morphMany so multiple WCs per SO are supported.
     */
    public function warehouseConfirmations()
    {
        return $this->morphMany(WarehouseConfirmation::class, 'confirmable');
    }

    /** Alias for backward-compatible single-record access. */
    public function warehouseConfirmation()
    {
        return $this->morphOne(WarehouseConfirmation::class, 'confirmable')->latestOfMany();
    }

    public function purchaseOrder()
    {
        return $this->morphMany(PurchaseOrder::class, 'refer_model');
    }

    public function depositLog()
    {
        return $this->morphMany(DepositLog::class, 'reference');
    }

    /**
     * Inverse relation to invoices created from this Sale Order.
     * Filament resources expect a `salesInvoices` relation for eager-loading.
     */
    public function salesInvoices()
    {
        // Use the same polymorphic column names as Invoice::fromModel()
        // Invoice::fromModel() uses ('from_model_type', 'from_model_id') explicitly,
        // so provide those here to avoid Laravel looking for `fromModel_id`.
        return $this->morphMany(\App\Models\Invoice::class, 'fromModel', 'from_model_type', 'from_model_id');
    }

    /**
     * Ada item dengan stok kurang? Memakai StockAvailability (sadar reservasi milik SO ini dan kebijakan cabang, D3).
     */
    public function hasInsufficientStock()
    {
        return app(\App\Services\StockAvailability::class)->check($this)['has_shortage'];
    }

    /**
     * Item dengan stok kurang: [['item', 'available', 'needed', 'shortage'], …]
     */
    public function getInsufficientStockItems()
    {
        return array_map(fn (array $row) => [
            'item' => $row['item'],
            'available' => $row['available'],
            'needed' => $row['needed'],
            'shortage' => $row['shortage'],
        ], app(\App\Services\StockAvailability::class)->check($this)['shortage_items']);
    }

    protected static function booted()
    {
        static::addGlobalScope(new CabangScope());

        static::deleting(function ($saleOrder) {
            if ($saleOrder->isForceDeleting()) {
                $saleOrder->saleOrderItem()->forceDelete();
                $saleOrder->deliverySalesOrder()->forceDelete();
                // Use query builder (with parens) — safe even when no record exists
                $saleOrder->warehouseConfirmations()->forceDelete();
                $saleOrder->purchaseOrder()->forceDelete();
                $saleOrder->depositLog()->forceDelete();
            } else {
                $saleOrder->saleOrderItem()->delete();
                $saleOrder->deliverySalesOrder()->delete();
                $saleOrder->warehouseConfirmations()->delete();
                $saleOrder->purchaseOrder()->delete();
                $saleOrder->depositLog()->delete();
            }
        });

        static::restoring(function ($saleOrder) {
            $saleOrder->saleOrderItem()->withTrashed()->restore();
            $saleOrder->deliverySalesOrder()->withTrashed()->restore();
            $saleOrder->warehouseConfirmations()->withTrashed()->restore();
            $saleOrder->purchaseOrder()->withTrashed()->restore();
            $saleOrder->depositLog()->withTrashed()->restore();
        });
    }

    public function journalEntries()
    {
        return $this->morphMany(JournalEntry::class, 'source');
    }

    public function cabang()
    {
        return $this->belongsTo(Cabang::class, 'cabang_id')->withDefault();
    }
}
