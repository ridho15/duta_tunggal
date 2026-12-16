<?php

namespace App\Services;

use App\Exports\ArrayReportExport;
use App\Models\StockOpname;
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

    public const HEADINGS = [self::COL_ID, self::COL_SKU, 'Nama Produk', 'Satuan', 'Rak', self::COL_QTY, self::COL_NOTE];

    public function download(StockOpname $opname)
    {
        $opname->load(['items.product.uom', 'items.rak']);
        $rows = $opname->items->sortBy(fn ($i) => [$i->rak?->name ?? '', $i->product?->name ?? ''])->map(fn (StockOpnameItem $i) => [
            $i->id,
            (string) ($i->product?->sku ?? ''),
            (string) ($i->product?->name ?? ''),
            (string) ($i->product?->uom?->abbreviation ?: ($i->product?->uom?->name ?? '')),
            (string) ($i->rak?->name ?? ''),
            $i->physical_qty === null ? null : (float) $i->physical_qty,
            (string) ($i->notes ?? ''),
        ])->values()->all();

        return Excel::download(new ArrayReportExport(self::HEADINGS, $rows, 'Lembar Hitung'),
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
     * @return array{filled: int, skipped: int, errors: array<int, string>}
     */
    public function import(StockOpname $opname, string $path): array
    {
        try {
            $rows = Excel::toArray(new class {}, $path)[0] ?? [];
        } catch (Throwable $e) {
            return ['filled' => 0, 'skipped' => 0, 'errors' => ['File tidak bisa dibaca. Solusi: simpan ulang sebagai .xlsx dari lembar yang diunduh di halaman ini.']];
        }

        $head = array_map(fn ($h) => trim((string) $h), $rows[0] ?? []);
        $col = array_flip($head);
        foreach ([self::COL_ID, self::COL_SKU, self::COL_QTY] as $required) {
            if (! isset($col[$required])) {
                return ['filled' => 0, 'skipped' => 0, 'errors' => ["Kolom \"{$required}\" tidak ditemukan di baris pertama. Solusi: pakai lembar yang diunduh dari tombol \"Unduh Lembar Hitung\", jangan ubah judul kolom."]];
            }
        }

        $items = $opname->items()->with('product')->get()->keyBy('id');
        $updates = [];
        $errors = [];
        $skipped = 0;
        foreach (array_slice($rows, 1) as $i => $row) {
            $line = $i + 2;
            $id = trim((string) ($row[$col[self::COL_ID]] ?? ''));
            $sku = trim((string) ($row[$col[self::COL_SKU]] ?? ''));
            $qty = $row[$col[self::COL_QTY]] ?? null;
            $qty = is_string($qty) ? trim(str_replace(',', '.', $qty)) : $qty;
            $note = isset($col[self::COL_NOTE]) ? trim((string) ($row[$col[self::COL_NOTE]] ?? '')) : null;

            if ($id === '' && $sku === '' && ($qty === null || $qty === '')) {
                continue;   // baris kosong
            }
            if ($qty === null || $qty === '') {
                $skipped++;   // belum dihitung: isian lama di sistem dibiarkan

                continue;
            }
            $item = ctype_digit($id) ? $items->get((int) $id) : null;
            if (! $item) {
                $errors[] = "Baris {$line}: ID Baris \"{$id}\" bukan barang sesi opname ini. Solusi: jangan ubah kolom ID, unduh ulang lembar bila perlu.";

                continue;
            }
            if ($sku !== '' && self::normSku($sku) !== self::normSku((string) $item->product?->sku)) {
                $errors[] = "Baris {$line}: kode {$sku} tidak cocok dengan barang di ID {$id} ({$item->product?->sku}). Solusi: jangan pindahkan isi antar baris.";

                continue;
            }
            if (! is_numeric($qty) || (float) $qty < 0) {
                $errors[] = "Baris {$line}: Hasil Fisik \"{$qty}\" bukan angka 0 atau lebih. Solusi: isi angka saja, desimal pakai titik atau koma.";

                continue;
            }
            $updates[$item->id] = [(float) $qty, $note];
        }

        if ($errors !== []) {
            return ['filled' => 0, 'skipped' => $skipped, 'errors' => $errors];
        }

        DB::transaction(function () use ($updates, $items) {
            foreach ($updates as $id => [$qty, $note]) {
                $item = $items->get($id);
                $item->physical_qty = $qty;
                if ($note !== null && $note !== '') {
                    $item->notes = $note;
                }
                $item->save();   // observer menghitung selisih & nilai
            }
        });

        return ['filled' => count($updates), 'skipped' => $skipped, 'errors' => []];
    }
}
