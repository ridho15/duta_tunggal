<?php

namespace App\Models;

use App\Models\Scopes\CabangScope;
use App\Traits\LogsGlobalActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class Customer extends Model
{
    use SoftDeletes, HasFactory, LogsGlobalActivity;
    protected $table = 'customers';

    public const PESAN_SATU_TIPE = 'Customer hanya boleh satu tipe harga. Solusi: pilih Tipe 2 atau Tipe 3, jangan keduanya.';

    protected $fillable = [
        'name',
        'code',
        'address',
        'telephone',
        'phone',
        'email',
        'perusahaan',
        'tipe', // PKP, PRI,
        'fax',
        'isSpecial', // ya / tidak
        'is_tipe_2', // harga khusus Tipe 2: diskon kategori produk
        'is_tipe_3', // harga khusus Tipe 3: sama, dengan diskon kategori sendiri
        'tempo_kredit', // harian
        'kredit_limit', // Rp
        'tipe_pembayaran', //'Bebas','COD (Bayar Lunas)','Kredit'
        'nik_npwp', // NIK / NPWP, -> string karena bisa mengandung karakter selain angka
        'keterangan',
        'cabang_id',
        'legacy_code', // kode lama sebelum penomoran CUST-00001 (T4.2)
        'merged_into', // id customer survivor bila customer ini sudah digabung (T4.3)
    ];

    /** Tempo (hari) yang dipakai transaksi: Tempo Kredit master, atau 30 hari bila belum diisi. */
    public function tempoBerlaku(): int
    {
        return (int) $this->tempo_kredit > 0 ? (int) $this->tempo_kredit : \App\Services\SalesOrderService::DEFAULT_TEMPO_PEMBAYARAN;
    }

    /** Tipe harga khusus customer: 2, 3, atau null (harga biasa). */
    public function tipeHarga(): ?int
    {
        return $this->is_tipe_2 ? 2 : ($this->is_tipe_3 ? 3 : null);
    }

    protected static function booted()
    {
        // Satu customer hanya satu tipe harga; juga menjaga impor Excel yang tidak lewat form.
        static::saving(function ($model) {
            if ($model->is_tipe_2 && $model->is_tipe_3) {
                throw \Illuminate\Validation\ValidationException::withMessages(['is_tipe_3' => self::PESAN_SATU_TIPE]);
            }
        });

        // Removed CabangScope - customers are global entities that can buy from multiple branches
        // static::addGlobalScope(new CabangScope);

        // Ensure cabang_id and non-nullable string fields have safe defaults
        static::creating(function ($model) {
            if ($model->telephone === null) {
                $model->telephone = '';
            }
            if ($model->fax === null) {
                $model->fax = '';
            }
            if ($model->email === null) {
                $model->email = '';
            }
            if (empty($model->cabang_id)) {
                $model->cabang_id = Auth::user()?->cabang_id
                    ?? \App\Models\Cabang::first()?->id
                    ?? \App\Models\Cabang::create([
                        'kode' => 'CBG-' . uniqid(),
                        'nama' => 'Cabang Default',
                        'alamat' => 'Auto-created',
                        'telepon' => '0000000000',
                        'status' => true,
                    ])->id;
            }
        });
    }

    public function sales()
    {
        return $this->hasMany(SaleOrder::class, 'customer_id');
    }

    public function scopeFilter($query, $search)
    {
        if ($search) {
            return $query->where(function ($query) use ($search) {
                $query->where('name', 'LIKE', '%' . $search . '%')
                    ->orWhere('address', 'LIKE', '%' . $search . '%')
                    ->orWhere('phone', 'LIKE', '%' . $search . '%')
                    ->orWhere('email', 'LIKE', '%' . $search . '%');
            });
        }
        return $query;
    }

    public function deposit()
    {
        return $this->morphOne(Deposit::class, 'from_model')->withDefault();
    }

    /** Saldo titip customer = Σ sisa semua deposit aktif (tiap setoran / kelebihan bayar adalah baris deposit sendiri). */
    public function depositBalance(): float
    {
        return (float) Deposit::query()->where('from_model_type', self::class)->where('from_model_id', $this->id)
            ->where('status', 'active')->sum('remaining_amount');
    }

    public function depositLog()
    {
        return $this->morphMany(DepositLog::class, 'reference');
    }

    public function accountReceivables()
    {
        return $this->hasMany(AccountReceivable::class, 'customer_id');
    }

    public function invoices()
    {
        return $this->hasManyThrough(
            Invoice::class,
            SaleOrder::class,
            'customer_id', // Foreign key on sale_orders table
            'from_model_id', // Foreign key on invoices table
            'id', // Local key on customers table
            'id' // Local key on sale_orders table
        )->where('invoices.from_model_type', 'App\Models\SaleOrder');
    }

    /**
     * All sales invoices for this customer, regardless of source model type.
     * Includes invoices sourced from SaleOrder AND from DeliveryOrder.
     * Use this for accurate outstanding AR balance calculations.
     */
    public function allInvoices()
    {
        $customerId = $this->id;
        return Invoice::query()
            ->where(function ($q) use ($customerId) {
                // Invoices sourced directly from a SaleOrder
                $q->where('from_model_type', 'App\Models\SaleOrder')
                  ->whereIn('from_model_id', function ($sub) use ($customerId) {
                      $sub->select('id')->from('sale_orders')
                          ->where('customer_id', $customerId)
                          ->whereNull('deleted_at');
                  });
            })
            ->orWhere(function ($q) use ($customerId) {
                // Invoices sourced from a DeliveryOrder linked to this customer's SaleOrders
                $q->where('from_model_type', 'App\Models\DeliveryOrder')
                  ->whereIn('from_model_id', function ($sub) use ($customerId) {
                      $sub->select('delivery_orders.id')
                          ->from('delivery_orders')
                          ->join('delivery_sales_orders', 'delivery_orders.id', '=', 'delivery_sales_orders.delivery_order_id')
                          ->join('sale_orders', 'sale_orders.id', '=', 'delivery_sales_orders.sale_order_id')
                          ->where('sale_orders.customer_id', $customerId)
                          ->whereNull('sale_orders.deleted_at')
                          ->whereNull('delivery_orders.deleted_at');
                  });
            });
    }

    public function cabang()
    {
        return $this->belongsTo(Cabang::class, 'cabang_id')->withDefault();
    }

    /**
     * Mengembalikan kode customer yang aman untuk ditampilkan ke antarmuka.
     * Jika kode berisi nomor NIK (15-18 digit angka), otomatis digantikan format CUST-XXXX.
     */
    public function getDisplayCode(): string
    {
        $code = trim((string) $this->code);
        if ($code === '' || preg_match('/^[0-9]{15,18}$/', $code)) {
            return 'CUST-' . str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
        }
        return $code;
    }

    /**
     * Mengembalikan label tampilan customer tanpa mengekspos NIK.
     */
    public function getDisplayName(): string
    {
        $code = $this->getDisplayCode();
        $label = $code ? "({$code}) {$this->name}" : $this->name;
        if (!empty($this->perusahaan) && strcasecmp(trim($this->perusahaan), trim($this->name)) !== 0) {
            $label .= " - {$this->perusahaan}";
        }
        return $label;
    }

    /**
     * Cek apakah customer memiliki transaksi aktif atau saldo piutang/deposit yang memblokir penghapusan.
     *
     * @return array<int, string>
     */
    public function getDeletionBlockers(): array
    {
        $blockers = [];

        // 1. Pesanan penjualan aktif
        if ($this->sales()->whereIn('status', ['draft', 'approved', 'process', 'partially_delivered'])->exists()) {
            $blockers[] = 'masih memiliki pesanan penjualan (Sales Order) yang aktif';
        }

        // 2. Piutang belum lunas
        if ($this->accountReceivables()->where('status', 'Belum Lunas')->where('remaining', '>', 0)->exists()) {
            $blockers[] = 'masih memiliki tagihan piutang usaha yang belum lunas';
        }

        // 3. Saldo deposit aktif
        if ($this->depositBalance() > 0) {
            $blockers[] = 'masih memiliki saldo deposit aktif';
        }

        return $blockers;
    }
}
