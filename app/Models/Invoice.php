<?php

namespace App\Models;

use App\Helpers\MoneyHelper;
use App\Models\Scopes\CabangScope;
use App\Services\TaxService;
use App\Traits\LogsGlobalActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use HasFactory, LogsGlobalActivity, SoftDeletes;

    // Status constants
    const STATUS_DRAFT = 'draft';

    const STATUS_SENT = 'sent';

    const STATUS_PAID = 'paid';

    const STATUS_PARTIALLY_PAID = 'partially_paid';

    const STATUS_OVERDUE = 'overdue';

    const STATUS_CANCELLED = 'cancelled';

    // Status labels
    const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_SENT => 'Menunggu Pembayaran',
        self::STATUS_PAID => 'Lunas',
        self::STATUS_PARTIALLY_PAID => 'Dibayar Sebagian',
        self::STATUS_OVERDUE => 'Terlambat',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    protected $table = 'invoices';

    protected $fillable = [
        'invoice_number',
        'supplier_invoice_number',
        'tax_invoice_number',
        'from_model_type',
        'from_model_id',
        'currency_id',
        'exchange_rate',
        'invoice_date',
        'subtotal',
        'tax',
        'pph22_amount',
        'bea_masuk_amount',
        'other_fee',
        'shipping_dpp',
        'sale_order_id',
        'shipping_tax',
        'total',
        'price_variance_amount',
        'tax_adjustment', // DPP/PPN disamakan dengan Faktur Pajak supplier (PurchaseInvoiceTaxAdjustment)
        'due_date',
        'status', // draft, sent, paid, partially_paid, overdue, cancelled
        'ppn_rate',
        'tipe_pajak',
        'ppn_exempt_reason', // alasan PPN 0% (invoice penjualan customer bebas PPN)
        'dpp', // Dasar penggunaan pajak,
        'dpp_nilai_lain', // 11/12 × DPP untuk Faktur Pajak (PMK 131/2024)
        'customer_name',
        'customer_phone',
        'supplier_id',
        'supplier_name',
        'supplier_phone',
        'delivery_orders',
        'surat_jalan_ids',
        'purchase_receipts',
        'purchase_order_ids', // Task 14: multiple POs per invoice
        'accounts_payable_coa_id',
        'ppn_masukan_coa_id',
        'inventory_coa_id',
        'expense_coa_id',
        'revenue_coa_id',
        'ar_coa_id',
        'ppn_keluaran_coa_id',
        'biaya_pengiriman_coa_id',
        'cabang_id',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
    ];

    protected $casts = [
        'delivery_orders' => 'array',
        'surat_jalan_ids' => 'array',
        'cancelled_at' => 'datetime',
        'purchase_receipts' => 'array',
        'tax_adjustment' => 'array',
        'purchase_order_ids' => 'array', // Task 14: multiple POs per invoice
        'currency_id' => 'integer',
        'exchange_rate' => 'decimal:8',
        'pph22_amount' => 'float',
        'bea_masuk_amount' => 'float',
        'shipping_dpp' => 'float',
        'shipping_tax' => 'float',
    ];

    public function getStatusAttribute($value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match (strtolower(trim((string) $value))) {
            self::STATUS_DRAFT => self::STATUS_DRAFT,
            self::STATUS_SENT => self::STATUS_SENT,
            self::STATUS_PAID => self::STATUS_PAID,
            self::STATUS_PARTIALLY_PAID => self::STATUS_PARTIALLY_PAID,
            self::STATUS_OVERDUE => self::STATUS_OVERDUE,
            self::STATUS_CANCELLED, 'canceled' => self::STATUS_CANCELLED,
            default => $value,
        };
    }

    public function setStatusAttribute(mixed $value): void
    {
        if ($value === null || $value === '') {
            $this->attributes['status'] = null;

            return;
        }

        $normalized = strtolower(trim((string) $value));

        $this->attributes['status'] = match ($normalized) {
            self::STATUS_DRAFT,
            self::STATUS_SENT,
            self::STATUS_PAID,
            self::STATUS_PARTIALLY_PAID,
            self::STATUS_OVERDUE,
            self::STATUS_CANCELLED => $normalized,
            'canceled' => self::STATUS_CANCELLED,
            default => $value,
        };
    }

    public function cancelledBy()
    {
        return $this->belongsTo(User::class, 'cancelled_by')->withDefault();
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function getInvoiceDateAttribute($value): ?\Illuminate\Support\Carbon
    {
        if (! $value || trim((string) $value) === '' || trim((string) $value) === '-') {
            return null;
        }

        try {
            return \Illuminate\Support\Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function setInvoiceDateAttribute(mixed $value): void
    {
        if (! $value || (is_string($value) && (trim($value) === '' || trim($value) === '-'))) {
            $this->attributes['invoice_date'] = null;

            return;
        }

        $this->attributes['invoice_date'] = $value;
    }

    public function getDueDateAttribute($value): ?\Illuminate\Support\Carbon
    {
        if (! $value || trim((string) $value) === '' || trim((string) $value) === '-') {
            return null;
        }

        try {
            return \Illuminate\Support\Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function setDueDateAttribute(mixed $value): void
    {
        if (! $value || (is_string($value) && (trim($value) === '' || trim($value) === '-'))) {
            $this->attributes['due_date'] = null;

            return;
        }

        $this->attributes['due_date'] = $value;
    }

    protected function normalizeMoneyAttribute(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (float) MoneyHelper::safeParse($value);
    }

    public function setSubtotalAttribute(mixed $value): void
    {
        $this->attributes['subtotal'] = $this->normalizeMoneyAttribute($value) ?? 0.0;
    }

    public function setTotalAttribute(mixed $value): void
    {
        $this->attributes['total'] = $this->normalizeMoneyAttribute($value) ?? 0.0;
    }

    public function setDppAttribute(mixed $value): void
    {
        $this->attributes['dpp'] = $this->normalizeMoneyAttribute($value);
    }

    public function setTaxAttribute(mixed $value): void
    {
        $this->attributes['tax'] = $this->normalizeMoneyAttribute($value) ?? 0.0;
    }

    public function setPph22AmountAttribute(mixed $value): void
    {
        $this->attributes['pph22_amount'] = $this->normalizeMoneyAttribute($value) ?? 0.0;
    }

    public function setBeaMasukAmountAttribute(mixed $value): void
    {
        $this->attributes['bea_masuk_amount'] = $this->normalizeMoneyAttribute($value) ?? 0.0;
    }

    public function setCurrencyIdAttribute(mixed $value): void
    {
        $this->attributes['currency_id'] = is_numeric($value) ? (int) $value : null;
    }

    public function setExchangeRateAttribute(mixed $value): void
    {
        $this->attributes['exchange_rate'] = $this->normalizeMoneyAttribute($value) ?? 1.0;
    }

    public function setPpnRateAttribute(mixed $value): void
    {
        $this->attributes['ppn_rate'] = $this->normalizeMoneyAttribute($value) ?? 0.0;
    }

    /**
     * Ensure other_fee always returns an array even when stored as integer 0 or null in DB.
     */
    public function getOtherFeeAttribute($value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Encode other_fee as JSON before saving.
     */
    public function setOtherFeeAttribute($value): void
    {
        if (is_array($value)) {
            $this->attributes['other_fee'] = json_encode($value);
        } elseif (is_numeric($value) && (float) $value > 0) {
            $this->attributes['other_fee'] = json_encode([
                ['name' => 'Biaya Lain / Ongkos Kirim', 'amount' => (float) $value],
            ]);
        } else {
            $this->attributes['other_fee'] = json_encode([]);
        }
    }

    protected static function boot()
    {
        parent::boot();

        // BUG FIX: InvoiceObserver is already registered via AppServiceProvider.
        // Double-registering it here caused all observer methods (created, updated, etc.)
        // to fire twice, resulting in duplicate AccountReceivable/AccountPayable records
        // and doubled journal entries on every invoice event.
        // DO NOT add static::observe(InvoiceObserver::class) here.

        // Auto-populate dpp from subtotal when not explicitly provided.
        // Prevents null dpp on programmatically created invoices (old records, seeder, API, etc.).
        static::creating(function (Invoice $invoice): void {
            if ($invoice->dpp === null) {
                $invoice->dpp = $invoice->subtotal ?? 0;
            }
            // Satu jalur faktur → SO untuk laporan (faktur Blade disimpan dengan sumber Surat Jalan)
            if ($invoice->sale_order_id === null) {
                $invoice->sale_order_id = $invoice->resolveSaleOrderId();
            }
        });
    }

    /** Ongkir faktur baru (masuk DPP + PPN, akun penjualan). Faktur lama: 0, ongkir ada di other_fee. */
    public function hasShippingInDpp(): bool
    {
        return (float) ($this->shipping_dpp ?? 0) > 0;
    }

    /** Σ biaya lain; bilangan bulat tetap int (perilaku lama), pecahan (mis. biaya USD 12,50) tidak lagi terpotong. */
    public function getOtherFeeTotalAttribute(): int|float
    {
        $fees = $this->other_fee;
        if (! $fees) {
            return 0;
        }
        $sum = 0.0;
        foreach ((array) $fees as $fee) {
            $sum += is_array($fee) ? (float) ($fee['amount'] ?? 0) : (float) $fee;
        }
        $sum = round($sum, 2);

        return floor($sum) == $sum ? (int) $sum : $sum;
    }

    /** Biaya lain per baris untuk tampilan: nama, nominal, masuk HPP (null = faktur lama tanpa tanda = beban). */
    public function otherFeeLines(): array
    {
        return collect((array) $this->other_fee)->filter(fn ($f) => is_array($f) && (float) ($f['amount'] ?? 0) > 0)
            ->map(fn ($f) => ['name' => (string) ($f['name'] ?? 'Biaya lain'), 'amount' => (float) $f['amount'],
                'masuk_hpp' => array_key_exists('masuk_hpp', $f) ? filter_var($f['masuk_hpp'], FILTER_VALIDATE_BOOLEAN) : null])
            ->values()->all();
    }

    public function getTaxTypeDisplayAttribute(): string
    {
        return TaxService::normalizeType($this->tipe_pajak ?? null);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class, 'currency_id')->withDefault();
    }

    public function getDisplayCurrencyAttribute(): ?Currency
    {
        if ($this->currency?->exists) {
            return $this->currency;
        }

        if ($this->fromModel && method_exists($this->fromModel, 'currency')) {
            // Sudah dimuat sekaligus (laporan): tanpa kueri per faktur; relasi kosong (withDefault) = tidak ada
            if ($this->fromModel->relationLoaded('currency')) {
                return $this->fromModel->currency?->exists ? $this->fromModel->currency : null;
            }

            return $this->fromModel->currency()->first();
        }

        return $this->fromModel?->currency ?? null;
    }

    public function getDisplayCurrencyIdAttribute(): ?int
    {
        return is_numeric($this->currency_id ?? null)
            ? (int) $this->currency_id
            : (is_numeric($this->fromModel?->currency_id ?? null) ? (int) $this->fromModel->currency_id : null);
    }

    public function getEffectivePpnRateAttribute(): float
    {
        $ppnRate = (float) ($this->ppn_rate ?? 0);

        if ($ppnRate > 0) {
            return $ppnRate;
        }

        $legacyTaxRate = (float) ($this->tax ?? 0);

        return $legacyTaxRate > 0 ? $legacyTaxRate : 0.0;
    }

    /** Prefiks nomor dokumen hasil migrasi V1 (mendukung T178-, KNR-, NPL-, MDL-, dan format lama LEGACY-). */
    public static function migratedNumberPrefixes(): array
    {
        return array_values(array_unique([
            (string) config('legacy.v1.doc_prefix', 'T178-'),
            'T178-',
            'KNR-',
            'NPL-',
            'MDL-',
            'LEGACY-',
        ]));
    }

    public static function isMigratedNumber(?string $number): bool
    {
        $number = (string) $number;
        foreach (self::migratedNumberPrefixes() as $prefix) {
            if ($prefix !== '' && str_starts_with($number, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Computed PPN amount (nominal PPN in IDR) = DPP × ppn_rate / 100
     */
    public function getPpnAmountAttribute(): float
    {
        // Invoice migrasi V1: PPN apa adanya dari V1 (aturan pajak V1 berbeda), tersimpan per item.
        if (self::isMigratedNumber($this->invoice_number)) {
            return round((float) $this->invoiceItem()->sum('tax_amount'), 2);
        }

        $dpp = (float) ($this->subtotal ?? $this->dpp ?? 0);
        $rate = $this->effective_ppn_rate;

        return $rate > 0 ? round($dpp * $rate / 100, 2) : 0.0;
    }

    public function invoiceItem()
    {
        return $this->hasMany(InvoiceItem::class, 'invoice_id');
    }

    /** Jenis sumber faktur penjualan (bukan pembelian / landed cost). */
    public const SALES_SOURCE_TYPES = [SaleOrder::class, SuratJalan::class, DeliveryOrder::class];

    /** Faktur penjualan: dari SO, Surat Jalan (layar Blade) atau DO. */
    public function scopeSales($query)
    {
        return $query->where(fn ($q) => $q->whereIn($q->qualifyColumn('from_model_type'), self::SALES_SOURCE_TYPES)
            ->orWhereNotNull($q->qualifyColumn('surat_jalan_ids')));
    }

    public function saleOrder()
    {
        return $this->belongsTo(SaleOrder::class)->withoutGlobalScopes();
    }

    /**
     * Ekspresi SQL "SO asal faktur" yang juga mencakup baris lama / sisipan langsung tanpa sale_order_id
     * (faktur bersumber SO memakai from_model_id).
     */
    public static function saleOrderIdSql(string $table = 'invoices'): string
    {
        $type = str_replace('\\', '\\\\', SaleOrder::class);

        return "COALESCE({$table}.sale_order_id, CASE WHEN {$table}.from_model_type = '{$type}' THEN {$table}.from_model_id END)";
    }

    /** SO asal faktur (model), dengan cadangan sumber SO langsung. */
    public function originSaleOrder(): ?SaleOrder
    {
        if ($this->sale_order_id) {
            return $this->saleOrder;
        }

        return $this->from_model_type === SaleOrder::class ? SaleOrder::withoutGlobalScopes()->find($this->from_model_id) : null;
    }

    /** SO asal faktur penjualan: langsung, lewat Surat Jalan → DO → SO, atau DO → SO. */
    public function resolveSaleOrderId(): ?int
    {
        $type = $this->from_model_type;
        if ($type === SaleOrder::class) {
            return $this->from_model_id ? (int) $this->from_model_id : null;
        }
        $sjId = $type === SuratJalan::class ? $this->from_model_id : (((array) ($this->surat_jalan_ids ?? []))[0] ?? null);
        if ($sjId) {
            $so = \Illuminate\Support\Facades\DB::table('surat_jalan_delivery_orders as sjdo')
                ->join('delivery_sales_orders as dso', 'dso.delivery_order_id', '=', 'sjdo.delivery_order_id')
                ->where('sjdo.surat_jalan_id', $sjId)->min('dso.sales_order_id');

            return $so ? (int) $so : null;
        }
        if ($type === DeliveryOrder::class && $this->from_model_id) {
            $so = \Illuminate\Support\Facades\DB::table('delivery_sales_orders')->where('delivery_order_id', $this->from_model_id)->min('sales_order_id');

            return $so ? (int) $so : null;
        }

        return null;
    }

    public function fromModel()
    {
        return $this->morphTo(__FUNCTION__, 'from_model_type', 'from_model_id')->withDefault();
    }

    public function accountPayable()
    {
        return $this->hasOne(AccountPayable::class, 'invoice_id')->withDefault();
    }

    public function accountReceivable()
    {
        return $this->hasOne(AccountReceivable::class, 'invoice_id')->withDefault();
    }

    public function creditNotes()
    {
        return $this->hasMany(CreditNote::class, 'invoice_id');
    }

    public function customerReturns()
    {
        return $this->hasMany(CustomerReturn::class, 'invoice_id');
    }

    /** Cache per-instance agar pemanggilan returnTotalAmount() + netTotalAmount() saat export tidak mengulang query. */
    private ?float $cachedReturnTotal = null;

    /**
     * Total pengurang retur (CreditNote issued + CustomerReturn approved/completed berjurnal '%Sales Return%',
     * tanpa double-counting). Dipakai kolom extra `nilai_retur` di DataTransfer (read-only).
     */
    public function returnTotalAmount(): float
    {
        if ($this->cachedReturnTotal !== null) {
            return $this->cachedReturnTotal;
        }

        $total = 0.0;
        $issuedCnReturnIds = [];

        if (\Illuminate\Support\Facades\Schema::hasTable('credit_notes')) {
            $issuedNotes = $this->creditNotes()
                ->where('status', CreditNote::STATUS_ISSUED)
                ->get(['id', 'total', 'customer_return_id']);
            $total += (float) $issuedNotes->sum('total');
            $issuedCnReturnIds = $issuedNotes
                ->pluck('customer_return_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('customer_returns')) {
            $invItems = $this->relationLoaded('invoiceItem')
                ? $this->invoiceItem->keyBy('id')
                : $this->invoiceItem()->get()->keyBy('id');
            $dec = \App\Services\SalesInvoiceLineBuilder::invoiceDecimals();

            $crs = $this->customerReturns()
                ->whereIn('status', [CustomerReturn::STATUS_APPROVED, CustomerReturn::STATUS_COMPLETED])
                ->with('customerReturnItems')
                ->withExists(['journalEntries as has_sales_return_journal' => fn ($j) => $j->where('description', 'like', '%Sales Return%')])
                ->get();

            foreach ($crs as $cr) {
                if (! $cr->has_sales_return_journal) {
                    continue;
                }
                $crHasIssuedCn = in_array((int) $cr->id, $issuedCnReturnIds, true);
                foreach ($cr->customerReturnItems as $ri) {
                    if (! $ri->invoice_item_id) {
                        continue;
                    }
                    if (in_array($ri->decision, [CustomerReturnItem::DECISION_REPAIR, CustomerReturnItem::DECISION_REJECT], true)) {
                        continue;
                    }
                    if ($ri->decision === CustomerReturnItem::DECISION_CREDIT && $crHasIssuedCn) {
                        continue;
                    }
                    $invItem = $invItems->get((int) $ri->invoice_item_id);
                    if (! $invItem) {
                        continue;
                    }
                    $retQty = (float) $ri->quantity;
                    if ($retQty <= 0) {
                        continue;
                    }
                    $invQty = max(0.0001, (float) $invItem->quantity);
                    $dpp = round($retQty * ((float) $invItem->subtotal / $invQty), $dec);
                    $tax = round($retQty * ((float) $invItem->tax_amount / $invQty), $dec);
                    $total += round($dpp + $tax, 2);
                }
            }
        }

        return $this->cachedReturnTotal = round($total, 2);
    }

    /** Total tagihan bersih setelah retur (`total - nilai_retur`, minimal 0). Kolom extra `total_bersih` di DataTransfer. */
    public function netTotalAmount(): float
    {
        return max(0.0, round((float) $this->total - $this->returnTotalAmount(), 2));
    }

    public function journalEntries()
    {
        return $this->morphMany(JournalEntry::class, 'source');
    }

    // Accessor to get customer data from related model
    public function getCustomerAttribute()
    {
        if ($this->fromModel) {
            if (method_exists($this->fromModel, 'customer')) {
                return $this->fromModel->customer()->first();
            } elseif (method_exists($this->fromModel, 'supplier')) {
                return $this->fromModel->supplier()->first();
            } elseif ($this->fromModel instanceof \App\Models\DeliveryOrder) {
                // For DeliveryOrder, get customer from related sales orders
                return $this->fromModel->salesOrders()->first()?->customer;
            } elseif ($this->fromModel instanceof \App\Models\SuratJalan) {
                // For SuratJalan, get customer from related delivery orders and sales orders
                return $this->fromModel->deliveryOrder->first()?->salesOrders()->first()?->customer;
            }
        }

        // Fallback via surat_jalan_ids
        if (! empty($this->surat_jalan_ids)) {
            $firstSj = \App\Models\SuratJalan::with('deliveryOrder.salesOrders.customer')->find($this->surat_jalan_ids[0] ?? null);
            if ($firstSj) {
                return $firstSj->deliveryOrder->first()?->salesOrders->first()?->customer;
            }
        }

        return null;
    }

    public function getSuratJalansAttribute()
    {
        $ids = $this->surat_jalan_ids ?? [];
        if (empty($ids) && $this->from_model_type === \App\Models\SuratJalan::class && $this->from_model_id) {
            $ids = [$this->from_model_id];
        }

        if (empty($ids)) {
            return collect();
        }

        return \App\Models\SuratJalan::whereIn('id', (array) $ids)->get();
    }

    public function suratJalans()
    {
        return $this->getSuratJalansAttribute();
    }

    public function getSuratJalansDisplayAttribute(): string
    {
        $sjs = $this->suratJalans();
        if ($sjs->isNotEmpty()) {
            return $sjs->pluck('sj_number')->implode(', ');
        }

        return '-';
    }

    public function getCustomerNameDisplayAttribute()
    {
        // First check if customer_name is filled manually
        if (! empty($this->customer_name)) {
            return $this->customer_name;
        }

        // Otherwise get from relationship
        $customer = $this->customer;

        return $customer ? $customer->name : '';
    }

    public function getCustomerPhoneDisplayAttribute()
    {
        // First check if customer_phone is filled manually
        if (! empty($this->customer_phone)) {
            return $this->customer_phone;
        }

        // Otherwise get from relationship
        $customer = $this->customer;

        return $customer ? $customer->phone : '';
    }

    public function getStatusLabelAttribute()
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getDeliveryOrdersDisplayAttribute()
    {
        if (is_array($this->delivery_orders) && ! empty($this->delivery_orders)) {
            $doNumbers = \App\Models\DeliveryOrder::whereIn('id', $this->delivery_orders)
                ->pluck('do_number')
                ->join(', ');

            return $doNumbers ?: 'Has '.count($this->delivery_orders).' delivery order(s)';
        }

        return 'None';
    }

    public static function getStatusOptions()
    {
        return self::STATUS_LABELS;
    }

    protected static function booted()
    {
        static::addGlobalScope(new CabangScope);

        static::deleting(function ($invoice) {
            if ($invoice->isForceDeleting()) {
                $invoice->invoiceItem()->forceDelete();
            } else {
                $invoice->invoiceItem()->delete();
            }
        });

        static::restoring(function ($invoice) {
            $invoice->invoiceItem()->withTrashed()->restore();
        });
    }

    // Relationships
    public function accountsPayableCoa()
    {
        return $this->belongsTo(\App\Models\ChartOfAccount::class, 'accounts_payable_coa_id');
    }

    public function ppnMasukanCoa()
    {
        return $this->belongsTo(\App\Models\ChartOfAccount::class, 'ppn_masukan_coa_id');
    }

    public function inventoryCoa()
    {
        return $this->belongsTo(\App\Models\ChartOfAccount::class, 'inventory_coa_id');
    }

    public function expenseCoa()
    {
        return $this->belongsTo(\App\Models\ChartOfAccount::class, 'expense_coa_id');
    }

    public function revenueCoa()
    {
        return $this->belongsTo(\App\Models\ChartOfAccount::class, 'revenue_coa_id');
    }

    public function arCoa()
    {
        return $this->belongsTo(\App\Models\ChartOfAccount::class, 'ar_coa_id');
    }

    public function ppnKeluaranCoa()
    {
        return $this->belongsTo(\App\Models\ChartOfAccount::class, 'ppn_keluaran_coa_id');
    }

    public function biayaPengirimanCoa()
    {
        return $this->belongsTo(\App\Models\ChartOfAccount::class, 'biaya_pengiriman_coa_id');
    }

    public function cabang()
    {
        return $this->belongsTo(\App\Models\Cabang::class, 'cabang_id')->withDefault();
    }

    public function supplier()
    {
        return $this->belongsTo(\App\Models\Supplier::class, 'supplier_id');
    }

    /**
     * Check if the invoice is overdue (past due date and still has outstanding balance).
     */
    public function isOverdue(): bool
    {
        if (in_array(strtolower((string) $this->status), [self::STATUS_DRAFT, self::STATUS_PAID, 'cancelled', 'canceled'], true)) {
            return false;
        }

        if (! $this->due_date) {
            return false;
        }

        $dueDate = $this->due_date instanceof \Carbon\Carbon
            ? $this->due_date->copy()->startOfDay()
            : \Illuminate\Support\Carbon::parse($this->due_date)->startOfDay();

        if ($dueDate->isPast() && ! $dueDate->isToday()) {
            return $this->getRemainingAmount() > 0.01;
        }

        return false;
    }

    /**
     * Calculate remaining payable / receivable balance for this invoice.
     */
    public function getRemainingAmount(): float
    {
        if ($this->relationLoaded('accountPayable') && $this->accountPayable && $this->accountPayable->exists) {
            return (float) $this->accountPayable->remaining;
        }

        if ($this->relationLoaded('accountReceivable') && $this->accountReceivable && $this->accountReceivable->exists) {
            return (float) $this->accountReceivable->remaining;
        }

        $ap = $this->accountPayable;
        if ($ap && $ap->exists) {
            return (float) $ap->remaining;
        }

        $ar = $this->accountReceivable;
        if ($ar && $ar->exists) {
            return (float) $ar->remaining;
        }

        return (float) ($this->total ?? 0);
    }

    /** Invoice yang dapat dibayar oleh penerimaan customer ini (AR aktif, atau tertaut ke SO/Surat Jalan customer), masih bersisa. */
    public function scopeInvoiceableForCustomer($query, int $customerId, array $includeInvoiceIds = [])
    {
        return $query
            ->where(function ($query) use ($customerId) {
                // Invoices with active Account Receivable for this customer
                $query->whereExists(function ($sub) use ($customerId) {
                    $sub->selectRaw('1')
                        ->from('account_receivables')
                        ->whereColumn('account_receivables.invoice_id', 'invoices.id')
                        ->where('account_receivables.customer_id', $customerId)
                        ->whereNull('account_receivables.deleted_at');
                })
                // OR legacy invoices linked to SaleOrder directly
                    ->orWhere(function ($soQuery) use ($customerId) {
                        $soQuery->where('invoices.from_model_type', SaleOrder::class)
                            ->whereExists(function ($sub) use ($customerId) {
                                $sub->selectRaw('1')
                                    ->from('sale_orders')
                                    ->whereColumn('sale_orders.id', 'invoices.from_model_id')
                                    ->where('sale_orders.customer_id', $customerId)
                                    ->whereNull('sale_orders.deleted_at');
                            });
                    })
                // OR invoices linked to SuratJalan whose delivery order belongs to this customer
                    ->orWhere(function ($sjQuery) use ($customerId) {
                        $sjQuery->where('invoices.from_model_type', \App\Models\SuratJalan::class)
                            ->whereExists(function ($sub) use ($customerId) {
                                $sub->selectRaw('1')
                                    ->from('surat_jalans')
                                    ->join('surat_jalan_delivery_orders', 'surat_jalans.id', '=', 'surat_jalan_delivery_orders.surat_jalan_id')
                                    ->join('delivery_sales_orders', 'surat_jalan_delivery_orders.delivery_order_id', '=', 'delivery_sales_orders.delivery_order_id')
                                    ->join('sale_orders', 'delivery_sales_orders.sales_order_id', '=', 'sale_orders.id')
                                    ->whereColumn('surat_jalans.id', 'invoices.from_model_id')
                                    ->where('sale_orders.customer_id', $customerId)
                                    ->whereNull('sale_orders.deleted_at');
                            });
                    });
            })
            ->where(function ($query) use ($includeInvoiceIds) {
                $query->whereExists(function ($sub) {
                    $sub->selectRaw('1')
                        ->from('account_receivables')
                        ->whereColumn('account_receivables.invoice_id', 'invoices.id')
                        ->where('account_receivables.remaining', '>', 1.00)
                        ->whereNull('account_receivables.deleted_at');
                });

                if ($includeInvoiceIds !== []) {
                    $query->orWhereIn('invoices.id', $includeInvoiceIds);
                }
            })
            ->select('invoices.*') // Select only invoice columns to avoid conflicts
            ->distinct(); // Ensure no duplicates
    }
}
