<?php

namespace App\Support;

use App\Http\Controllers\Penjualan\QuotationController;
use App\Http\Controllers\Penjualan\SaleOrderController;
use App\Models\Cabang;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Product;
use App\Models\TaxSetting;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use RuntimeException;
use Throwable;

/**
 * Import Excel dokumen transaksi (Ko Handy 16 Des 2026): setiap kelompok "No. Ref" menjadi SATU dokumen BARU
 * berstatus Draft, disimpan lewat aksi simpan form yang sama (validasi, batas harga, nomor, total, observer).
 * Dokumen lama tidak pernah diubah. Satu dokumen gagal = seluruh file dibatalkan.
 */
class TransactionImport
{
    public const REF = 'No. Ref';

    /** Definisi per halaman: kolom template, aksi simpan, rute izin simpan & detail. */
    public static function definitions(): array
    {
        return [
            'penjualan.quotations' => [
                'label' => 'Penawaran Harga',
                'store_route' => 'penjualan.quotations.store',
                'show_route' => 'penjualan.quotations.show',
                'controller' => QuotationController::class,
                'columns' => [self::REF, 'Kode Customer', 'Tanggal', 'Berlaku Sampai', 'Tempo (hari)', 'Dikirim Ke', 'Catatan',
                    'Kode / SKU', 'Qty', 'Harga Satuan', 'Diskon %', 'Tipe Pajak', 'Catatan Barang', 'Kode Cabang', 'Mata Uang'],
                'required' => [self::REF, 'Kode Customer', 'Tanggal', 'Kode / SKU', 'Qty', 'Harga Satuan'],
                'example' => ['PNW-1', 'CUST-001', now()->format('d/m/Y'), '', 30, 'Jl. Contoh No. 1', '', 'SKU-001', 10, 50000, 0, 'Inklusif', '', '', 'IDR'],
            ],
            'penjualan.so' => [
                'label' => 'Pesanan Penjualan (SO)',
                'store_route' => 'penjualan.so.store',
                'show_route' => 'penjualan.so.show',
                'controller' => SaleOrderController::class,
                'columns' => [self::REF, 'Kode Customer', 'Tanggal', 'Tgl Kirim', 'Tipe Pengiriman', 'Dikirim Ke', 'No. PO Customer',
                    'Tempo (hari)', 'Ongkir', 'Tipe Pajak', 'Catatan', 'Kode / SKU', 'Qty', 'Harga Satuan', 'Diskon %', 'Kode Cabang', 'Mata Uang'],
                'required' => [self::REF, 'Kode Customer', 'Tanggal', 'Kode / SKU', 'Qty', 'Harga Satuan'],
                'example' => ['SO-1', 'CUST-001', now()->format('d/m/Y'), '', 'Kirim Langsung', 'Jl. Contoh No. 1', '', 30, 0, 'Inklusif', '', 'SKU-001', 10, 50000, 0, '', 'IDR'],
            ],
        ];
    }

    public static function supports(string $page): bool
    {
        return isset(self::definitions()[$page]);
    }

    public static function definition(string $page): array
    {
        return self::definitions()[$page] ?? throw new RuntimeException("Import dokumen tidak tersedia untuk {$page}.");
    }

    /**
     * @return array{created: array<int, array{ref: string, number: string, url: string}>, errors: array<int, string>}
     */
    public static function import(string $page, string|\Illuminate\Http\UploadedFile $path): array
    {
        $def = self::definition($page);
        try {
            $rows = Excel::toArray(new class {}, $path)[0] ?? [];
        } catch (Throwable) {
            return ['created' => [], 'errors' => ['File tidak bisa dibaca. Solusi: simpan ulang sebagai .xlsx dari template yang diunduh di halaman ini.']];
        }
        $head = array_map(fn ($h) => trim((string) $h), $rows[0] ?? []);
        $col = array_flip($head);
        foreach ($def['required'] as $required) {
            if (! isset($col[$required])) {
                return ['created' => [], 'errors' => ["Kolom \"{$required}\" tidak ada di baris pertama. Solusi: pakai template dari halaman ini dan jangan ubah judul kolom."]];
            }
        }

        // Kelompokkan baris per No. Ref; header dokumen diambil dari baris pertama kelompok.
        $groups = [];
        foreach (array_slice($rows, 1) as $i => $row) {
            $cell = fn (string $name) => isset($col[$name]) ? $row[$col[$name]] ?? null : null;
            $ref = trim((string) $cell(self::REF));
            if ($ref === '' && trim((string) $cell('Kode / SKU')) === '') {
                continue;
            }
            $groups[$ref][] = ['line' => $i + 2, 'cell' => $cell];
        }
        if ($groups === []) {
            return ['created' => [], 'errors' => ['File tidak berisi baris data. Solusi: isi mulai baris ke-2, satu baris per barang.']];
        }

        $errors = [];
        $payloads = [];
        foreach ($groups as $ref => $lines) {
            $payload = self::payload($page, (string) $ref, $lines, $errors);
            if ($payload !== null) {
                $payloads[$ref] = $payload;
            }
        }
        if ($errors !== []) {
            return ['created' => [], 'errors' => $errors];
        }

        $created = [];
        try {
            DB::transaction(function () use ($def, $payloads, &$created, &$errors) {
                foreach ($payloads as $ref => $payload) {
                    $result = self::store($def, $payload);
                    if (is_string($result)) {
                        $errors[] = "No. Ref {$ref}: {$result}";

                        continue;
                    }
                    $created[] = ['ref' => (string) $ref, 'number' => $result['number'], 'url' => $result['url']];
                }
                if ($errors !== []) {
                    throw new RuntimeException('rollback');
                }
            });
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'rollback') {
                throw $e;
            }

            return ['created' => [], 'errors' => $errors];
        }

        return ['created' => $created, 'errors' => []];
    }

    /** Bangun isian form dari satu kelompok baris. Null bila ada kesalahan (ditulis ke $errors). */
    private static function payload(string $page, string $ref, array $lines, array &$errors): ?array
    {
        $first = $lines[0]['cell'];
        $at = "No. Ref {$ref} (baris {$lines[0]['line']})";
        $before = count($errors);

        if ($ref === '') {
            $errors[] = "Baris {$lines[0]['line']}: kolom No. Ref kosong. Solusi: isi kode bebas yang sama untuk semua barang dalam satu dokumen.";

            return null;
        }
        $customerKey = trim((string) $first('Kode Customer'));
        $customer = $customerKey === '' ? null
            : (Customer::query()->where('code', $customerKey)->first() ?? Customer::query()->where('name', $customerKey)->first());
        if (! $customer) {
            $errors[] = "{$at}: customer \"{$customerKey}\" tidak ditemukan. Solusi: isi kode customer dari Master Customer.";
        }
        $date = self::date($first('Tanggal'));
        if (! $date) {
            $errors[] = "{$at}: Tanggal \"{$first('Tanggal')}\" tidak valid. Solusi: tulis dd/mm/yyyy, mis. 16/12/2026.";
        }

        $cabangKey = trim((string) $first('Kode Cabang'));
        $cabangId = $cabangKey !== ''
            ? Cabang::query()->where('kode', $cabangKey)->orWhere('nama', $cabangKey)->value('id')
            : (Auth::user()?->cabang_id ?? $customer?->cabang_id);
        if (! $cabangId) {
            $errors[] = "{$at}: cabang \"{$cabangKey}\" tidak ditemukan. Solusi: isi Kode Cabang dari Master Cabang atau kosongkan.";
        }
        $currencyCode = strtoupper(trim((string) $first('Mata Uang'))) ?: 'IDR';
        $currency = Currency::query()->where('code', $currencyCode)->first();
        if (! $currency) {
            $errors[] = "{$at}: mata uang {$currencyCode} tidak ada. Solusi: isi kode di Master Mata Uang, atau kosongkan untuk IDR.";
        }
        $taxType = self::taxType($first('Tipe Pajak'));
        if ($taxType === false) {
            $errors[] = "{$at}: Tipe Pajak \"{$first('Tipe Pajak')}\" tidak dikenal. Solusi: isi Inklusif, Eksklusif, atau None.";
        }

        $items = [];
        foreach ($lines as ['line' => $line, 'cell' => $cell]) {
            $sku = trim((string) $cell('Kode / SKU'));
            $product = $sku === '' ? null : Product::query()->where('sku', $sku)->first();
            if (! $product) {
                $errors[] = "Baris {$line}: kode barang \"{$sku}\" tidak ada di Master Produk. Solusi: periksa kodenya.";

                continue;
            }
            $qty = self::number($cell('Qty'));
            $price = self::number($cell('Harga Satuan'));
            $disc = self::number($cell('Diskon %')) ?? 0.0;
            if ($qty === null || $qty <= 0) {
                $errors[] = "Baris {$line}: Qty \"{$cell('Qty')}\" harus angka lebih dari 0.";
            }
            if ($price === null || $price < 0) {
                $errors[] = "Baris {$line}: Harga Satuan \"{$cell('Harga Satuan')}\" harus angka 0 atau lebih.";
            }
            if ($disc < 0 || $disc > 100) {
                $errors[] = "Baris {$line}: Diskon % harus 0 sampai 100.";
            }
            $item = ['product_id' => $product->id, 'quantity' => $qty, 'unit_price' => $price, 'discount' => $disc];
            if ($page === 'penjualan.quotations') {
                $lineTax = self::taxType($cell('Tipe Pajak'));
                $lineTax = $lineTax === false || $lineTax === null ? ($taxType ?: 'None') : $lineTax;
                $item['tax_type'] = $lineTax;
                $item['tax'] = $lineTax === 'None' ? 0 : (float) (TaxSetting::activeRate('PPN') ?: 11.0);
                $item['notes'] = trim((string) $cell('Catatan Barang')) ?: null;
            }
            $items[] = $item;
        }

        if (count($errors) > $before) {
            return null;
        }

        $common = [
            'customer_id' => $customer->id,
            'cabang_id' => $cabangId,
            'currency_id' => $currency->id,
            'exchange_rate' => (float) ($currency->to_rupiah ?: 1),
            'tempo_pembayaran' => (int) (self::number($first('Tempo (hari)')) ?? $customer->tempo_kredit ?? 30),
            'shipped_to' => trim((string) $first('Dikirim Ke')) ?: ($customer->address ?? null),
            'notes' => trim(trim((string) $first('Catatan')) . "\n[Import Excel, No. Ref {$ref}]"),
            'action' => 'draft',
            'items' => $items,
        ];

        if ($page === 'penjualan.quotations') {
            $valid = self::date($first('Berlaku Sampai'));

            return $common + ['date' => $date->toDateString(), 'valid_until' => $valid?->toDateString()];
        }

        $delivery = trim((string) $first('Tipe Pengiriman')) ?: 'Kirim Langsung';
        $deliveryMatch = collect(['Kirim Langsung', 'Ambil Sendiri'])->first(fn ($o) => strcasecmp($o, $delivery) === 0);
        if (! $deliveryMatch) {
            $errors[] = "{$at}: Tipe Pengiriman \"{$delivery}\" tidak dikenal. Solusi: isi Kirim Langsung atau Ambil Sendiri.";

            return null;
        }

        return $common + [
            'order_date' => $date->toDateString(),
            'delivery_date' => self::date($first('Tgl Kirim'))?->toDateString(),
            'tipe_pengiriman' => $deliveryMatch,
            'customer_po_number' => trim((string) $first('No. PO Customer')) ?: null,
            'shipping_cost' => self::number($first('Ongkir')) ?? 0,
            'tax_type' => $taxType ?: 'None',
        ];
    }

    /** Simpan satu dokumen lewat aksi simpan form. Hasil: nomor & tautan, atau pesan kesalahan. */
    private static function store(array $def, array $payload): array|string
    {
        $request = Request::create('/', 'POST', $payload);
        $request->setUserResolver(fn () => Auth::user());
        $session = session();
        $session->forget('errors');

        try {
            $response = app($def['controller'])->store($request);
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first() ?? 'data tidak valid.';
        } finally {
            $session->forget(['success', 'warning', '_old_input']);
        }

        $bag = $session->pull('errors');
        if ($bag && method_exists($bag, 'any') && $bag->any()) {
            return (string) $bag->first();
        }
        $target = method_exists($response, 'getTargetUrl') ? $response->getTargetUrl() : '';
        $id = (int) basename(parse_url($target, PHP_URL_PATH) ?: '');
        $model = $def['controller'] === QuotationController::class ? \App\Models\Quotation::class : \App\Models\SaleOrder::class;
        $doc = $id ? $model::withoutGlobalScopes()->find($id) : null;
        if (! $doc) {
            return 'dokumen tidak tersimpan. Solusi: buat dokumen ini lewat form untuk melihat pesan lengkapnya.';
        }

        return ['number' => (string) ($doc->quotation_number ?? $doc->so_number), 'url' => route($def['show_route'], $doc)];
    }

    private static function date(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            if (is_numeric($value)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->startOfDay();
            }
            $value = trim((string) $value);
            foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y'] as $format) {
                $d = Carbon::createFromFormat('!' . $format, $value);
                if ($d && $d->format($format) === $value) {
                    return $d;
                }
            }
        } catch (Throwable) {
        }

        return null;
    }

    private static function number(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        // Teks "12.500" berarti dua belas ribu lima ratus (format Indonesia), bukan 12,5.
        $v = str_replace([' ', 'Rp', 'rp'], '', (string) $value);
        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $v)) {
            $v = str_replace(['.', ','], ['', '.'], $v);
        } else {
            $v = str_replace(',', '.', $v);
        }

        return is_numeric($v) ? (float) $v : null;
    }

    /** null = kosong, false = tidak dikenal. */
    private static function taxType(mixed $value): string|null|false
    {
        $v = strtolower(trim((string) $value));

        return match (true) {
            $v === '' => null,
            in_array($v, ['inklusif', 'include', 'included', 'ppn included', 'termasuk ppn'], true) => 'Inklusif',
            in_array($v, ['eksklusif', 'exclude', 'excluded', 'ppn excluded', 'belum termasuk ppn'], true) => 'Eksklusif',
            in_array($v, ['none', 'tanpa ppn', 'non ppn', 'tidak'], true) => 'None',
            default => false,
        };
    }
}
