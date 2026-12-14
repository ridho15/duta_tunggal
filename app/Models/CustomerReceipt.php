<?php

namespace App\Models;

use App\Models\Scopes\CabangScope;
use App\Traits\LogsGlobalActivity;
use App\Traits\CascadesJournalEntries;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CustomerReceipt extends Model
{
    use SoftDeletes, HasFactory, LogsGlobalActivity, \App\Models\Concerns\SignsOnCreate;
    use CascadesJournalEntries {
        deleteCascadedJournalEntries as private cascadeDeleteJournalEntries;
    }
    protected $table = 'customer_receipts';
    public const GIRO_PENDING = 'pending';

    public const GIRO_CLEARED = 'cleared';

    public const GIRO_BOUNCED = 'bounced';

    protected $fillable = [
        'giro_status',
        'giro_due_date',
        'giro_bank_coa_id',
        'giro_settled_date',
        'giro_settled_by',
        'giro_bounce_fee',
        'invoice_id',
        'customer_id',
        'selected_invoices',
        'invoice_receipts',
        'payment_date',
        'ntpn',
        'total_payment',
        'total_payment_idr',
        'overpayment_amount',
        'deposit_id',
        'notes',
        'diskon',
        'payment_adjustment',
        'payment_method',
        'payment_reference',
        'bank_name',
        'proof_path',
        'coa_id',
        'status', // 'Draft','Partial','Paid'
        'created_by',
        'cabang_id',
        'currency_id',
        'exchange_rate',
    ];

    protected $casts = [
        'selected_invoices' => 'json',
        'invoice_receipts' => 'json',
        'total_payment' => 'float',
        'total_payment_idr' => 'float',
        'overpayment_amount' => 'float',
        'exchange_rate' => 'float',
        'giro_due_date' => 'date',
        'giro_settled_date' => 'date',
    ];

    public function giroBankCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'giro_bank_coa_id');
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class, 'invoice_id')->withDefault();
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id')->withDefault();
    }

    public function customerReceiptItem()
    {
        return $this->hasMany(CustomerReceiptItem::class, 'customer_receipt_id');
    }

    /** Deposit Customer yang mencatat kelebihan bayar penerimaan ini (bila ada). */
    public function deposit()
    {
        return $this->belongsTo(Deposit::class, 'deposit_id')->withDefault();
    }

    public function coa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'coa_id')->withDefault();
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class, 'currency_id')->withDefault();
    }

    public function journalEntries()
    {
        return $this->morphMany(JournalEntry::class, 'source');
    }
    
    /**
     * Voucher Penerimaan Kas/Bank: wajib centang "Cetak Voucher Penerimaan"; pencatat mencetak voucher miliknya,
     * Finance Manager / Owner / Super Admin boleh semua (keputusan Ko Handy 27 Nov 2026).
     */
    public function canPrintVoucher(?User $user): bool
    {
        return \App\Support\Access::canPrintReceiptVoucher($user, $this->created_by);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by')->withDefault();
    }
    
    /**
     * Recalculate total_payment from CustomerReceiptItems
     */
    public function recalculateTotalPayment()
    {
        $total = $this->customerReceiptItem()->sum('amount');
        $this->update(['total_payment' => $total]);
        return $total;
    }
    
    /**
     * Get calculated total from CustomerReceiptItems
     */
    public function getCalculatedTotalAttribute()
    {
        return $this->customerReceiptItem()->sum('amount');
    }

    protected static function booted()
    {
        static::addGlobalScope(new CabangScope);

        static::deleting(fn (CustomerReceipt $receipt) => $receipt->ensureDeletable());
    }

    private function ensureDeletable(): void
    {
        if (in_array(strtolower((string) $this->status), ['partial', 'paid'], true) || $this->journalEntries()->exists()) {
            throw new \Exception('Penerimaan customer yang sudah diproses atau memiliki jurnal tidak dapat dihapus. Gunakan fitur Batalkan Penerimaan untuk melakukan pembalikan resmi.');
        }
    }

    /**
     * Listener cascade jurnal (trait) jalan SEBELUM penjaga hapus di booted(); tanpa cek di sini jurnal sudah
     * terhapus lunak lalu penghapusan penerimaan ditolak — penerimaan tetap ada tetapi jurnalnya hilang.
     */
    protected function deleteCascadedJournalEntries(bool $forceDelete = false): void
    {
        if (! $forceDelete) {
            $this->ensureDeletable();
        }

        $this->cascadeDeleteJournalEntries($forceDelete);
    }

    public function cabang()
    {
        return $this->belongsTo(Cabang::class, 'cabang_id')->withDefault();
    }
}
