<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\AccountPayable;
use App\Models\ChartOfAccount;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\NonGoodsBill;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Tagihan Non-Barang (Ko Handy 17 Des 2026).
 * - Tagihan: Dr akun biaya/aset per baris + PPN Masukan, Cr Hutang Pihak Ke Tiga (coa.non_goods_payable).
 * - Saldo awal: hutang per vendor tanpa jurnal, karena totalnya sudah ada di saldo awal akun hutang di Bagan Akun.
 * Keduanya membuat Invoice + AccountPayable supaya bisa dibayar di Pembayaran Hutang.
 */
class NonGoodsBillService
{
    private const EPS = 0.01;

    public const IMPORT_COLUMNS = ['Jenis', 'Kode Vendor', 'No. Tagihan Vendor', 'Tanggal', 'Jatuh Tempo', 'Kode Akun', 'Keterangan', 'Jumlah', 'PPN'];

    public const IMPORT_EXAMPLE = ['Tagihan', 'SUP-001', 'INV-ATK-0012', '2026-12-17', '2027-01-16', '6110.01', 'ATK kantor Desember', 1500000, 0];

    /**
     * @param array{kind?: string, supplier_id: int|string, bill_date: string, due_date: string, supplier_ref?: ?string,
     *     tax_invoice_number?: ?string, ppn_amount?: float|string|null, notes?: ?string, amount?: float|string|null,
     *     lines?: array<int, array{coa_id?: int|string|null, description?: ?string, amount?: float|string|null}>} $data
     */
    public function create(array $data, User $user): NonGoodsBill
    {
        $kind = ($data['kind'] ?? NonGoodsBill::KIND_BILL) === NonGoodsBill::KIND_OPENING ? NonGoodsBill::KIND_OPENING : NonGoodsBill::KIND_BILL;
        $supplier = Supplier::withoutGlobalScopes()->find((int) ($data['supplier_id'] ?? 0));
        if (! $supplier) {
            throw ValidationException::withMessages(['supplier_id' => 'Pilih vendor.']);
        }
        $billDate = Carbon::parse($data['bill_date']);
        $dueDate = Carbon::parse($data['due_date']);
        if ($dueDate->lt($billDate)) {
            throw ValidationException::withMessages(['due_date' => 'Jatuh tempo tidak boleh sebelum tanggal tagihan.']);
        }
        $apCoa = ChartOfAccount::query()->where('code', config('coa.non_goods_payable', '2160.02'))->first();
        if (! $apCoa) {
            throw ValidationException::withMessages(['coa' => 'Akun hutang non-barang (' . config('coa.non_goods_payable', '2160.02') . ' Hutang Pihak Ke Tiga) tidak ditemukan. Solusi: buat / aktifkan akun itu di Bagan Akun, lalu ulangi.']);
        }
        $ref = trim((string) ($data['supplier_ref'] ?? ''));
        if ($ref !== '' && NonGoodsBill::query()->where('supplier_id', $supplier->id)->where('supplier_ref', $ref)
            ->where('status', NonGoodsBill::STATUS_POSTED)->exists()) {
            throw ValidationException::withMessages(['supplier_ref' => "No. tagihan {$ref} dari vendor ini sudah tercatat. Solusi: periksa daftar Tagihan Non-Barang supaya tidak tercatat dua kali."]);
        }

        if ($kind === NonGoodsBill::KIND_OPENING) {
            $amount = round((float) ($data['amount'] ?? 0), 2);
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'Isi sisa hutang saldo awal lebih dari 0.']);
            }
            $lines = collect([['coa_id' => null, 'description' => 'Saldo awal hutang', 'amount' => $amount]]);
            $ppn = 0.0;
        } else {
            $lines = collect($data['lines'] ?? [])
                ->filter(fn ($l) => ! empty($l['coa_id']) && (float) ($l['amount'] ?? 0) > 0)
                ->map(fn ($l) => [
                    'coa_id' => (int) $l['coa_id'],
                    'description' => isset($l['description']) ? mb_substr(trim((string) $l['description']), 0, 255) : null,
                    'amount' => round((float) $l['amount'], 2),
                ])->values();
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Isi minimal satu baris biaya dengan akun dan nominal lebih dari 0.']);
            }
            $valid = ExpenseRequestService::expenseAccountQuery()->whereIn('id', $lines->pluck('coa_id')->unique())->pluck('id')->all();
            if (count($valid) !== $lines->pluck('coa_id')->unique()->count()) {
                throw ValidationException::withMessages(['lines' => 'Akun harus akun Beban (atau Aset non-piutang / non-persediaan) yang aktif dan bukan akun induk / Kas / Bank.']);
            }
            $ppn = round((float) ($data['ppn_amount'] ?? 0), 2);
        }
        $subtotal = round((float) $lines->sum('amount'), 2);
        if ($ppn < 0 || $ppn > $subtotal) {
            throw ValidationException::withMessages(['ppn_amount' => 'PPN harus 0 sampai jumlah biaya.']);
        }
        $total = round($subtotal + $ppn, 2);

        return DB::transaction(function () use ($data, $user, $kind, $supplier, $billDate, $dueDate, $apCoa, $ref, $lines, $subtotal, $ppn, $total) {
            $number = $this->nextNumber($kind === NonGoodsBill::KIND_OPENING ? 'SAH' : 'TNB');
            $cabangId = (int) ($data['cabang_id'] ?? 0) ?: $user->cabang_id;
            $vendor = $supplier->perusahaan ?? $supplier->name ?? 'Vendor';
            $bill = NonGoodsBill::create([
                'number' => $number, 'kind' => $kind, 'supplier_id' => $supplier->id, 'cabang_id' => $cabangId,
                'bill_date' => $billDate, 'due_date' => $dueDate, 'supplier_ref' => $ref !== '' ? $ref : null,
                'tax_invoice_number' => ($data['tax_invoice_number'] ?? null) ?: null,
                'subtotal' => $subtotal, 'ppn_amount' => $ppn, 'total' => $total, 'status' => NonGoodsBill::STATUS_POSTED,
                'ap_coa_id' => $apCoa->id, 'notes' => ($data['notes'] ?? null) ?: null, 'created_by' => $user->getKey(),
            ]);
            foreach ($lines as $line) {
                $bill->items()->create($line);
            }

            if ($kind === NonGoodsBill::KIND_BILL) {
                $entries = [];
                foreach ($bill->items()->with('coa')->get() as $item) {
                    $entries[] = ['coa_id' => $item->coa_id, 'description' => "{$number}: " . ($item->description ?: $item->coa?->name), 'debit' => (float) $item->amount, 'credit' => 0];
                }
                if ($ppn > self::EPS) {
                    $ppnCoa = ChartOfAccount::query()->where('code', config('coa.ppn_masukan'))->first();
                    if (! $ppnCoa) {
                        throw ValidationException::withMessages(['ppn_amount' => 'Akun PPN Masukan (' . config('coa.ppn_masukan') . ') tidak ditemukan. Solusi: aktifkan akun itu di Bagan Akun, atau isi PPN 0.']);
                    }
                    $entries[] = ['coa_id' => $ppnCoa->id, 'description' => "PPN Masukan {$number}", 'debit' => $ppn, 'credit' => 0];
                }
                $entries[] = ['coa_id' => $apCoa->id, 'description' => "Hutang {$vendor} {$number}", 'debit' => 0, 'credit' => $total];
                $this->writeJournal($bill, $number, $entries, $billDate->toDateString(), $cabangId);
            }

            $invoice = Invoice::create([
                'invoice_number' => $number, 'from_model_type' => NonGoodsBill::class, 'from_model_id' => $bill->id,
                'supplier_id' => $supplier->id, 'supplier_name' => $vendor, 'supplier_invoice_number' => $bill->supplier_ref,
                'tax_invoice_number' => $bill->tax_invoice_number, 'invoice_date' => $billDate, 'due_date' => $dueDate, 'cabang_id' => $cabangId,
                'currency_id' => Currency::query()->where('code', 'IDR')->value('id'), 'exchange_rate' => 1,
                'subtotal' => $subtotal, 'dpp' => $subtotal, 'dpp_nilai_lain' => 0, 'tax' => $ppn, 'other_fee' => [], 'total' => $total,
                'ppn_rate' => 0, 'tipe_pajak' => 'Eksklusif', 'status' => Invoice::STATUS_SENT,
            ]);
            $payable = AccountPayable::create([
                'invoice_id' => $invoice->id, 'supplier_id' => $supplier->id, 'currency_id' => $invoice->currency_id, 'exchange_rate' => 1,
                'total_original' => $total, 'paid_original' => 0, 'remaining_original' => $total,
                'total' => $total, 'paid' => 0, 'remaining' => $total, 'status' => PaymentStatus::UNPAID->value, 'cabang_id' => $cabangId,
            ]);
            $payable->ageingSchedule()->create([
                'invoice_date' => $billDate, 'due_date' => $dueDate, 'days_outstanding' => $billDate->diffInDays($dueDate), 'bucket' => 'Current',
            ]);
            $bill->update(['invoice_id' => $invoice->id]);

            return $bill->fresh(['items.coa', 'invoice.accountPayable']);
        });
    }

    /** Batal hanya bila belum dibayar. Jurnal dibalik (tagihan), hutang ditutup. */
    public function cancel(NonGoodsBill $bill, User $user, string $reason): NonGoodsBill
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['cancel_reason' => 'Isi alasan pembatalan.']);
        }

        return DB::transaction(function () use ($bill, $user, $reason) {
            $bill = NonGoodsBill::query()->lockForUpdate()->findOrFail($bill->id);
            if ($bill->isCancelled()) {
                throw ValidationException::withMessages(['status' => "{$bill->number} sudah dibatalkan."]);
            }
            $ap = AccountPayable::withoutGlobalScopes()->where('invoice_id', $bill->invoice_id)->lockForUpdate()->first();
            if ($ap && (float) $ap->paid > self::EPS) {
                throw ValidationException::withMessages(['status' => "{$bill->number} sudah dibayar sebagian/lunas. Solusi: batalkan pembayarannya dulu di Pembayaran Hutang."]);
            }
            $entries = $bill->journalEntries()->withoutGlobalScopes()->where('description', 'not like', 'Batal %')->get()
                ->map(fn ($e) => ['coa_id' => $e->coa_id, 'description' => 'Batal ' . $e->description, 'debit' => (float) $e->credit, 'credit' => (float) $e->debit])->all();
            if ($entries !== []) {
                $this->writeJournal($bill, $bill->number, $entries, now()->toDateString(), $bill->cabang_id);
            }
            Invoice::withoutGlobalScopes()->whereKey($bill->invoice_id)->update(['status' => Invoice::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $user->getKey(), 'cancel_reason' => $reason]);
            $ap?->forceFill(['remaining' => 0, 'remaining_original' => 0, 'total' => 0, 'total_original' => 0, 'status' => PaymentStatus::PAID->value])->saveQuietly();
            $bill->update(['status' => NonGoodsBill::STATUS_CANCELLED, 'cancelled_by' => $user->getKey(), 'cancelled_at' => now(), 'cancel_reason' => $reason]);

            return $bill->fresh();
        });
    }

    /**
     * Import Excel: satu baris = satu tagihan atau satu saldo awal. Semua baris diperiksa dulu; bila ada yang salah,
     * tidak ada yang disimpan.
     *
     * @return array{created: array<int, string>, errors: array<int, string>}
     */
    public function import(string|\Illuminate\Http\UploadedFile $path, User $user): array
    {
        try {
            $rows = Excel::toArray(new class {}, $path)[0] ?? [];
        } catch (Throwable) {
            return ['created' => [], 'errors' => ['File tidak bisa dibaca. Solusi: simpan ulang sebagai .xlsx dari template di halaman ini.']];
        }
        $col = array_flip(array_map(fn ($h) => trim((string) $h), $rows[0] ?? []));
        foreach (['Jenis', 'Kode Vendor', 'Tanggal', 'Jatuh Tempo', 'Jumlah'] as $required) {
            if (! isset($col[$required])) {
                return ['created' => [], 'errors' => ["Kolom \"{$required}\" tidak ada di baris pertama. Solusi: pakai template dari halaman ini dan jangan ubah judul kolom."]];
            }
        }

        $errors = [];
        $payloads = [];
        $seenRefs = [];
        $expenseIds = ExpenseRequestService::expenseAccountQuery()->pluck('id', 'code');
        foreach (array_slice($rows, 1) as $i => $row) {
            $line = $i + 2;
            $cell = fn (string $name) => isset($col[$name]) ? $row[$col[$name]] ?? null : null;
            $vendorCode = trim((string) $cell('Kode Vendor'));
            if ($vendorCode === '' && trim((string) $cell('Jumlah')) === '') {
                continue;
            }
            $jenis = mb_strtolower(trim((string) $cell('Jenis')));
            $kind = match (true) {
                in_array($jenis, ['tagihan', 'bill'], true) => NonGoodsBill::KIND_BILL,
                in_array($jenis, ['saldo awal', 'saldo_awal', 'opening'], true) => NonGoodsBill::KIND_OPENING,
                default => null,
            };
            if ($kind === null) {
                $errors[] = "Baris {$line}: Jenis harus \"Tagihan\" atau \"Saldo Awal\".";
                continue;
            }
            $supplier = $vendorCode !== '' ? Supplier::withoutGlobalScopes()->where('code', $vendorCode)->first() : null;
            if (! $supplier) {
                $errors[] = "Baris {$line}: kode vendor \"{$vendorCode}\" tidak ditemukan di Master Supplier.";
                continue;
            }
            $billDate = $this->date($cell('Tanggal'));
            $dueDate = $this->date($cell('Jatuh Tempo'));
            if (! $billDate || ! $dueDate) {
                $errors[] = "Baris {$line}: Tanggal dan Jatuh Tempo wajib diisi dengan format 2026-12-31.";
                continue;
            }
            if ($dueDate->lt($billDate)) {
                $errors[] = "Baris {$line}: Jatuh Tempo sebelum Tanggal.";
                continue;
            }
            $amount = $this->number($cell('Jumlah'));
            $ppn = $this->number($cell('PPN'));
            if ($amount <= 0) {
                $errors[] = "Baris {$line}: Jumlah harus lebih dari 0.";
                continue;
            }
            if ($ppn < 0 || $ppn > $amount) {
                $errors[] = "Baris {$line}: PPN harus 0 sampai Jumlah.";
                continue;
            }
            $ref = trim((string) $cell('No. Tagihan Vendor'));
            if ($ref !== '') {
                $key = $supplier->id . '|' . $ref;
                if (isset($seenRefs[$key]) || NonGoodsBill::query()->where('supplier_id', $supplier->id)->where('supplier_ref', $ref)->where('status', NonGoodsBill::STATUS_POSTED)->exists()) {
                    $errors[] = "Baris {$line}: No. Tagihan Vendor {$ref} untuk {$vendorCode} sudah tercatat atau dobel di file.";
                    continue;
                }
                $seenRefs[$key] = true;
            }
            $payload = [
                'kind' => $kind, 'supplier_id' => $supplier->id, 'bill_date' => $billDate->toDateString(), 'due_date' => $dueDate->toDateString(),
                'supplier_ref' => $ref, 'notes' => trim((string) $cell('Keterangan')) ?: null,
            ];
            if ($kind === NonGoodsBill::KIND_OPENING) {
                if ($ppn > 0) {
                    $errors[] = "Baris {$line}: Saldo Awal tidak memakai kolom PPN; isi sisa hutang (termasuk PPN) di Jumlah.";
                    continue;
                }
                $payload['amount'] = $amount;
            } else {
                $coaCode = trim((string) $cell('Kode Akun'));
                $coaId = $expenseIds[$coaCode] ?? null;
                if (! $coaId) {
                    $errors[] = "Baris {$line}: Kode Akun \"{$coaCode}\" bukan akun Beban/Aset yang bisa dipakai (aktif, bukan induk, bukan Kas/Bank/Piutang/Persediaan).";
                    continue;
                }
                $payload['lines'] = [['coa_id' => $coaId, 'description' => trim((string) $cell('Keterangan')) ?: null, 'amount' => $amount]];
                $payload['ppn_amount'] = $ppn;
            }
            $payloads[$line] = $payload;
        }
        if ($errors !== []) {
            return ['created' => [], 'errors' => $errors];
        }
        if ($payloads === []) {
            return ['created' => [], 'errors' => ['File tidak berisi baris data. Solusi: isi mulai baris ke-2, satu baris per tagihan.']];
        }

        $created = [];
        try {
            DB::transaction(function () use ($payloads, $user, &$created) {
                foreach ($payloads as $line => $payload) {
                    try {
                        $created[] = $this->create($payload, $user)->number;
                    } catch (ValidationException $e) {
                        throw ValidationException::withMessages(['import' => "Baris {$line}: " . collect($e->errors())->flatten()->first()]);
                    }
                }
            });
        } catch (ValidationException $e) {
            return ['created' => [], 'errors' => collect($e->errors())->flatten()->all()];
        }

        return ['created' => $created, 'errors' => []];
    }

    private function date(mixed $value): ?Carbon
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        try {
            return is_numeric($value)
                ? Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay()
                : Carbon::parse(trim((string) $value))->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    private function number(mixed $value): float
    {
        if (is_numeric($value)) {
            return round((float) $value, 2);
        }
        $s = str_replace(['Rp', ' '], '', trim((string) $value));
        if ($s === '') {
            return 0.0;
        }
        // 1.500.000,50 -> 1500000.50
        $s = str_contains($s, ',') ? str_replace(',', '.', str_replace('.', '', $s)) : str_replace('.', '', $s);

        return is_numeric($s) ? round((float) $s, 2) : 0.0;
    }

    private function writeJournal(NonGoodsBill $source, string $reference, array $entries, string $date, ?int $cabangId): void
    {
        $debit = round(array_sum(array_column($entries, 'debit')), 2);
        $credit = round(array_sum(array_column($entries, 'credit')), 2);
        if (abs($debit - $credit) > self::EPS) {
            throw ValidationException::withMessages(['amount' => "Jurnal {$reference} tidak seimbang (debit {$debit}, kredit {$credit}); tidak disimpan. Solusi: hubungi tim IT dengan nomor ini."]);
        }
        foreach ($entries as $e) {
            JournalEntry::create($e + [
                'date' => $date, 'reference' => $reference, 'journal_type' => 'purchase',
                'source_type' => NonGoodsBill::class, 'source_id' => $source->getKey(), 'cabang_id' => $cabangId,
            ]);
        }
    }

    /** TNB-YYYYMM-0001 (tagihan) / SAH-YYYYMM-0001 (saldo awal hutang). */
    private function nextNumber(string $code): string
    {
        $prefix = $code . '-' . now()->format('Ym') . '-';
        $last = NonGoodsBill::query()->where('number', 'like', $prefix . '%')->lockForUpdate()->orderByDesc('number')->value('number');

        return $prefix . str_pad((string) ((int) substr((string) $last, -4) + 1), 4, '0', STR_PAD_LEFT);
    }
}
