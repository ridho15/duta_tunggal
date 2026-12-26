<?php

namespace App\Services;

use App\Exports\ArrayReportExport;
use App\Models\StockOpname;
use App\Models\Product;
use App\Models\Rak;
use App\Models\StockOpnameItem;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

/**
 * Lembar hitung Stock Opname lewat Excel (Ko Handy 16 Des 2026, untuk opname 23 Des):
 * unduh daftar barang sesi opname, isi kolom "Hasil Fisik" di luar sistem, lalu unggah kembali.
 * Hitung buta: stok sistem tidak ikut di lembar, sama seperti layar hitung.
 */
class StockOpnameSheet
{
    public const COL_ID = 'ID Baris (jangan diubah)';
    public const COL_SKU = 'Kode / SKU';
    public const COL_QTY = 'Hasil Fisik';
    public const COL_NOTE = 'Catatan';
    public const COL_RAK = 'Rak';

    public const HEADINGS = [self::COL_ID, self::COL_SKU, 'Nama Produk', 'Satuan', self::COL_RAK, self::COL_QTY, self::COL_NOTE];

    public const COL_SYSTEM = 'Stok Sistem (info)';

    public function download(StockOpname $opname)
    {
        $opname->load(['items.product.uom', 'items.rak']);
        // Stok sistem hanya untuk peran yang dicentang "Lihat stok sistem saat hitung"; kolom ini diabaikan saat unggah.
        $withSystem = \App\Support\Access::allows('gudang.opname.system-qty');
        $rows = $opname->items->sortBy(fn ($i) => [$i->rak?->name ?? '', $i->product?->name ?? ''])->map(fn (StockOpnameItem $i) => array_merge([
            $i->id,
            (string) ($i->product?->sku ?? ''),
            (string) ($i->product?->name ?? ''),
            (string) ($i->product?->uom?->abbreviation ?: ($i->product?->uom?->name ?? '')),
            (string) ($i->rak?->name ?? 'Stok gantung'),
        ], $withSystem ? [(float) $i->system_qty] : [], [
            $i->physical_qty === null ? null : (float) $i->physical_qty,
            (string) ($i->notes ?? ''),
        ]))->values()->all();
        $headings = $withSystem
            ? array_merge(array_slice(self::HEADINGS, 0, 5), [self::COL_SYSTEM], array_slice(self::HEADINGS, 5))
            : self::HEADINGS;

        return Excel::download(new ArrayReportExport($headings, $rows, 'Lembar Hitung'),
            "Lembar-Hitung-{$opname->opname_number}.xlsx");
    }

    /** Excel bisa membuang nol di depan kode angka (000123 -> 123): bandingkan tanpa nol depan & beda huruf besar. */
    private static function normSku(string $sku): string
    {
        $sku = strtoupper(trim($sku));

        return ltrim($sku, '0') === '' ? '0' : ltrim($sku, '0');
    }

    /**
     * Isi Hasil Fisik dari file. Semua baris diperiksa dulu; bila ada yang salah, tidak ada yang disimpan.
     *
     * Hasil Fisik kosong = 0. Baris tanpa ID tapi ber-SKU = barang baru; rak kosong / tidak dikenal = stok gantung.
     *
     * @return array{filled: int, skipped: int, added: int, hanging: int, errors: array<int, string>}
     */
    public function import(StockOpname $opname, string|\Illuminate\Http\UploadedFile $path): array
    {
        try {
            $rows = Excel::toArray(new class {}, $path)[0] ?? [];
        } catch (Throwable $e) {
            return ['filled' => 0, 'skipped' => 0, 'added' => 0, 'hanging' => 0, 'errors' => ['File tidak bisa dibaca. Solusi: simpan ulang sebagai .xlsx dari lembar yang diunduh di halaman ini.']];
        }

        $head = array_map(fn ($h) => trim((string) $h), $rows[0] ?? []);
        $col = array_flip($head);
        foreach ([self::COL_ID, self::COL_SKU, self::COL_QTY] as $required) {
            if (! isset($col[$required])) {
                return ['filled' => 0, 'skipped' => 0, 'added' => 0, 'hanging' => 0, 'errors' => ["Kolom \"{$required}\" tidak ditemukan di baris pertama. Solusi: pakai lembar yang diunduh dari tombol \"Unduh Lembar Hitung\", jangan ubah judul kolom."]];
            }
        }

        $items = $opname->items()->with('product')->get()->keyBy('id');
        $raks = Rak::query()->where('warehouse_id', $opname->warehouse_id)->get(['id', 'name', 'code']);
        $updates = [];
        $newRows = [];
        $errors = [];
        $skipped = 0;
        $hanging = 0;
        foreach (array_slice($rows, 1) as $i => $row) {
            $line = $i + 2;
            $id = trim((string) ($row[$col[self::COL_ID]] ?? ''));
            $sku = trim((string) ($row[$col[self::COL_SKU]] ?? ''));
            $qty = $row[$col[self::COL_QTY]] ?? null;
            $qty = is_string($qty) ? trim(str_replace(',', '.', $qty)) : $qty;
            $note = isset($col[self::COL_NOTE]) ? trim((string) ($row[$col[self::COL_NOTE]] ?? '')) : null;
            $rakText = isset($col[self::COL_RAK]) ? trim((string) ($row[$col[self::COL_RAK]] ?? '')) : '';

            if ($id === '' && $sku === '') {
                continue;   // baris kosong
            }
            // Ko Handy 16 Des: Hasil Fisik kosong dianggap 0 (barang tidak ditemukan saat hitung).
            if ($qty === null || $qty === '') {
                $qty = 0;
                $skipped++;
            }
            if (! is_numeric($qty) || (float) $qty < 0) {
                $errors[] = "Baris {$line}: Hasil Fisik \"{$qty}\" bukan angka 0 atau lebih. Solusi: isi angka saja, desimal pakai titik atau koma.";

                continue;
            }

            if ($id === '') {
                // Barang ditemukan di gudang tapi tidak ada di lembar: baris baru berdasarkan SKU.
                $product = self::findProduct($sku);
                if (! $product) {
                    $errors[] = "Baris {$line}: kode {$sku} tidak ada di Master Produk. Solusi: periksa kode, atau daftarkan produknya dulu.";

                    continue;
                }
                $rak = $rakText === '' ? null : $raks->first(fn ($r) => strcasecmp($r->name, $rakText) === 0 || strcasecmp((string) $r->code, $rakText) === 0);
                $rakId = $rak?->id;
                if ($rakId === null) {
                    $hanging++;   // tanpa rak / rak tidak dikenal = stok gantung
                }
                $existing = $items->first(fn ($it) => (int) $it->product_id === (int) $product->id && (int) $it->rak_id === (int) $rakId);
                if ($existing) {
                    $updates[$existing->id] = [(float) $qty, $note];
                } else {
                    $newRows[$product->id . '|' . ($rakId ?? '')] = [$product->id, $rakId, (float) $qty, $note];
                }

                continue;
            }

            $item = ctype_digit($id) ? $items->get((int) $id) : null;
            if (! $item) {
                $errors[] = "Baris {$line}: ID Baris \"{$id}\" bukan barang sesi opname ini. Solusi: jangan ubah kolom ID; untuk barang baru kosongkan ID dan isi Kode / SKU.";

                continue;
            }
            if ($sku !== '' && self::normSku($sku) !== self::normSku((string) $item->product?->sku)) {
                $errors[] = "Baris {$line}: kode {$sku} tidak cocok dengan barang di ID {$id} ({$item->product?->sku}). Solusi: jangan pindahkan isi antar baris.";

                continue;
            }
            $updates[$item->id] = [(float) $qty, $note];
        }

        if ($errors !== []) {
            return ['filled' => 0, 'skipped' => $skipped, 'added' => 0, 'hanging' => 0, 'errors' => $errors];
        }

        DB::transaction(function () use ($updates, $items, $newRows, $opname) {
            foreach ($updates as $id => [$qty, $note]) {
                $item = $items->get($id);
                $item->physical_qty = $qty;
                if ($note !== null && $note !== '') {
                    $item->notes = $note;
                }
                $item->save();   // observer menghitung selisih & nilai
            }
            $service = app(StockOpnameService::class);
            foreach ($newRows as [$productId, $rakId, $qty, $note]) {
                $item = $service->newCountItem($opname, $productId, $rakId);
                $item->physical_qty = $qty;
                $item->notes = $note ?: 'Ditambahkan dari unggahan lembar hitung';
                $item->save();
            }
        });

        return ['filled' => count($updates) + count($newRows), 'skipped' => $skipped, 'added' => count($newRows), 'hanging' => $hanging, 'errors' => []];
    }

    private static function findProduct(string $sku): ?Product
    {
        $norm = self::normSku($sku);

        return Product::query()->where('sku', $sku)->first()
            ?? Product::query()->whereRaw("UPPER(TRIM(LEADING '0' FROM sku)) = ?", [$norm])->first();
    }
}
