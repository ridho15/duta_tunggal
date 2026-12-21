<?php

namespace App\Models;

use App\Models\Scopes\CabangScope;
use App\Traits\LogsGlobalActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SuratJalan extends Model
{
    use SoftDeletes, HasFactory,LogsGlobalActivity;

    /**
     * Siklus hidup (kolom `status` bertipe tinyint):
     *  0 Draft      : belum terbit, masih boleh diubah/dihapus (data lama / hasil impor)
     *  1 Terbit     : dokumen resmi — TERKUNCI. Hanya unggahan dokumen bertanda tangan dan pembatalan yang diizinkan
     *  2 Dibatalkan : tidak berlaku lagi; DO-nya dapat dibuatkan Surat Jalan baru
     */
    public const STATUS_DRAFT = 0;
    public const STATUS_ISSUED = 1;
    public const STATUS_CANCELLED = 2;

    /** Belum dibatalkan: masih "memegang" Delivery Order-nya. */
    public const ACTIVE_STATUSES = [self::STATUS_DRAFT, self::STATUS_ISSUED];

    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Draft',
        self::STATUS_ISSUED => 'Terbit',
        self::STATUS_CANCELLED => 'Dibatalkan',
    ];

    public const STATUS_COLORS = [
        self::STATUS_DRAFT => 'gray',
        self::STATUS_ISSUED => 'success',
        self::STATUS_CANCELLED => 'danger',
    ];

    /** Jadwal berstatus ini masih memakai Surat Jalan; Surat Jalan tidak boleh dibatalkan selama tertaut. */
    public const BLOCKING_SCHEDULE_STATUSES = ['pending', 'on_the_way', 'partial_delivered', 'delivered'];

    protected $table = 'surat_jalans';
    protected $fillable = [
        'sj_number',
        'issued_at',
        'delivery_date',
        'package_count',
        'package_note',
        'ship_to_address',
        'ship_to_recipient',
        'ship_to_phone',
        'signed_by',
        'status',
        'created_by',
        'document_path',
        'cabang_id',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
        'delivery_date' => 'date',
        'package_count' => 'integer',
        'cancelled_at' => 'datetime',
        'status' => 'integer',
    ];

    /**
     * Tanggal kirim efektif (Ko Handy 10 Nov 2026): tanggal jadwal pengiriman; bila tidak diisi = tanggal SJ dibuat.
     * Stok baru terpotong (DO berangkat) pada tanggal ini.
     */
    public function effectiveDeliveryDate(): \Carbon\CarbonInterface
    {
        return ($this->delivery_date ?? $this->issued_at ?? now())->copy()->startOfDay();
    }

    /** Barang SJ ini sudah boleh/sudah berangkat (tanggal kirim ≤ hari ini). */
    public function isDeliveryDue(?\Carbon\CarbonInterface $today = null): bool
    {
        return $this->effectiveDeliveryDate()->lte(($today ?? now())->copy()->startOfDay());
    }

    public static function statusLabel(int|string|null $status): string
    {
        return self::STATUS_LABELS[(int) $status] ?? '-';
    }

    public static function statusColor(int|string|null $status): string
    {
        return self::STATUS_COLORS[(int) $status] ?? 'gray';
    }

    public function getStatusLabelAttribute(): string
    {
        return self::statusLabel($this->status);
    }

    public function getStatusColorAttribute(): string
    {
        return self::statusColor($this->status);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isIssued(): bool
    {
        return $this->status === self::STATUS_ISSUED;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /** Hanya Draft yang boleh diubah/dihapus; yang terbit dikoreksi lewat Batalkan + terbitkan ulang. */
    public function isEditable(): bool
    {
        return $this->isDraft();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn($query->getModel()->getTable() . '.status', self::ACTIVE_STATUSES);
    }

    /**
     * Jadwal pengiriman yang masih memakai Surat Jalan ini (menahan pembatalan).
     */
    public function blockingDeliverySchedules(): Collection
    {
        $scheduleIds = DB::table('delivery_schedule_surat_jalans')
            ->where('surat_jalan_id', $this->id)
            ->pluck('delivery_schedule_id');

        return DeliverySchedule::withoutGlobalScope(CabangScope::class)
            ->whereIn('id', $scheduleIds)
            ->whereIn('status', self::BLOCKING_SCHEDULE_STATUSES)
            ->orderBy('schedule_number')
            ->get();
    }

    public function deliveryOrder()
    {
        return $this->belongsToMany(DeliveryOrder::class, 'surat_jalan_delivery_orders', 'surat_jalan_id', 'delivery_order_id');
    }

    public function deliverySchedules()
    {
        return $this->belongsToMany(
            DeliverySchedule::class,
            'delivery_schedule_surat_jalans',
            'surat_jalan_id',
            'delivery_schedule_id'
        )->withTimestamps();
    }

    /**
     * Jadwal yang menentukan driver/kendaraan pada dokumen: jadwal terbaru yang masih aktif;
     * bila semua jadwal gagal/dibatalkan, jadwal terbaru apa pun. Memakai relasi yang sudah
     * dimuat (eager load) bila ada supaya daftar tidak N+1.
     */
    public function primaryDeliverySchedule(): ?DeliverySchedule
    {
        $schedules = $this->relationLoaded('deliverySchedules')
            ? $this->deliverySchedules
            : $this->deliverySchedules()->with(['driver', 'vehicle'])->get();

        if ($schedules->isEmpty()) {
            return null;
        }

        $ordered = $schedules->sortBy([['scheduled_date', 'desc'], ['id', 'desc']])->values();
        $active = $ordered->first(fn (DeliverySchedule $schedule) => in_array($schedule->status, self::BLOCKING_SCHEDULE_STATUSES, true));

        return $active ?? $ordered->first();
    }

    public function getSenderDisplayNameAttribute(): string
    {
        $deliverySchedule = $this->primaryDeliverySchedule();

        if (! $deliverySchedule) {
            return '-';
        }

        return $deliverySchedule->senderName();
    }

    public function getShippingMethodLabelAttribute(): string
    {
        $deliverySchedule = $this->primaryDeliverySchedule();

        if (! $deliverySchedule) {
            return '-';
        }

        return $deliverySchedule->delivery_method_label;
    }

    public function signedBy()
    {
        return $this->belongsTo(User::class, 'signed_by')->withDefault();
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by')->withDefault();
    }

    public function cancelledBy()
    {
        return $this->belongsTo(User::class, 'cancelled_by')->withDefault();
    }

    public function cabang()
    {
        return $this->belongsTo(Cabang::class, 'cabang_id')->withDefault();
    }

    public function getCustomerIdAttribute(): ?int
    {
        return $this->deliveryOrder->flatMap->salesOrders->pluck('customer_id')->first()
            ?? $this->customers()->value('customers.id');
    }

    // Helper method to get customers through delivery orders and sales orders
    public function customers()
    {
        return $this->hasManyThrough(
            Customer::class,
            SaleOrder::class,
            'id', // Foreign key on sale_orders table
            'id', // Foreign key on customers table
            'id', // Local key on surat_jalans table
            'customer_id' // Local key on sale_orders table
        )->join('delivery_sales_orders', 'sale_orders.id', '=', 'delivery_sales_orders.sales_order_id')
         ->join('surat_jalan_delivery_orders', 'delivery_sales_orders.delivery_order_id', '=', 'surat_jalan_delivery_orders.delivery_order_id')
         ->where('surat_jalan_delivery_orders.surat_jalan_id', $this->id ?? 0);
    }

    public function invoices()
    {
        return Invoice::where(function ($q) {
            $q->where(function ($inner) {
                $inner->where('from_model_type', self::class)
                      ->where('from_model_id', $this->id);
            })->orWhereJsonContains('surat_jalan_ids', (int) $this->id)
              ->orWhereJsonContains('surat_jalan_ids', (string) $this->id);
        })->whereNotIn('status', [Invoice::STATUS_CANCELLED, 'canceled']);
    }

    public function isInvoiced(): bool
    {
        return Invoice::where(function ($q) {
            $q->where(function ($inner) {
                $inner->where('from_model_type', self::class)
                      ->where('from_model_id', $this->id);
            })->orWhereJsonContains('surat_jalan_ids', (int) $this->id)
              ->orWhereJsonContains('surat_jalan_ids', (string) $this->id);
        })->where(function ($q) {
            // Faktur aktif, atau faktur yang dibatalkan karena retur penjualan penuh (punya CustomerReturn aktif/selesai):
            // Surat Jalan tetap dianggap sudah difakturkan agar tidak terfaktur ganda pasca-retur.
            $q->whereNotIn('status', [Invoice::STATUS_CANCELLED, 'canceled'])
              ->orWhereExists(function ($sub) {
                  $sub->selectRaw('1')
                      ->from('customer_returns')
                      ->whereColumn('customer_returns.invoice_id', 'invoices.id')
                      ->whereNull('customer_returns.deleted_at')
                      ->where('customer_returns.status', '!=', 'rejected');
              });
        })->exists();
    }

    /**
     * SJ yang sudah / belum punya faktur penjualan aktif (aturan sama dengan isInvoiced(): faktur batal karena retur penuh tetap dihitung).
     * Kontrol "barang terkirim belum ditagih" (Ko Handy 19 Des 2026).
     */
    public function scopeInvoiced($query, bool $invoiced = true)
    {
        // Tanpa subquery berkorelasi JSON_CONTAINS (berat di data produksi, 21 Des 2026): ID dibaca sekali dari tabel invoices.
        $ids = self::invoicedIds();

        return $invoiced
            ? $query->whereIntegerInRaw('surat_jalans.id', $ids)
            : $query->whereIntegerNotInRaw('surat_jalans.id', $ids);
    }

    /** ID Surat Jalan yang punya faktur aktif (atau faktur batal karena retur), dari from_model atau surat_jalan_ids. */
    public static function invoicedIds(): array
    {
        $ids = [];
        \Illuminate\Support\Facades\DB::table('invoices')
            ->whereNull('invoices.deleted_at')
            ->where(fn ($q) => $q->where('invoices.from_model_type', self::class)->orWhereNotNull('invoices.surat_jalan_ids'))
            ->where(function ($active) {
                $active->whereNotIn('invoices.status', [Invoice::STATUS_CANCELLED, 'canceled'])
                    ->orWhereExists(function ($ret) {
                        $ret->selectRaw('1')->from('customer_returns')
                            ->whereColumn('customer_returns.invoice_id', 'invoices.id')
                            ->whereNull('customer_returns.deleted_at')
                            ->where('customer_returns.status', '!=', 'rejected');
                    });
            })
            ->select(['invoices.id', 'invoices.from_model_type', 'invoices.from_model_id', 'invoices.surat_jalan_ids'])
            ->orderBy('invoices.id')
            ->chunk(2000, function ($rows) use (&$ids) {
                foreach ($rows as $r) {
                    if ($r->from_model_type === self::class && $r->from_model_id) {
                        $ids[(int) $r->from_model_id] = true;
                    }
                    foreach ((array) json_decode((string) $r->surat_jalan_ids, true) as $sjId) {
                        if (is_numeric($sjId)) {
                            $ids[(int) $sjId] = true;
                        }
                    }
                }
            });

        return array_keys($ids);
    }

    /** Nomor faktur aktif untuk export; "Tidak ada nomor" bila belum ditagih. */
    public function invoiceNumbersLabel(): string
    {
        $numbers = $this->invoices()->pluck('invoice_number')->filter()->unique()->implode(', ');

        return $numbers !== '' ? $numbers : 'Tidak ada nomor';
    }
}
