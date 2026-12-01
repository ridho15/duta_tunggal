<?php

namespace App\Services\Coretax;

use App\Models\AppSetting;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\SaleOrder;
use App\Services\Reports\SalesReportService;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * File impor Faktur Pajak Keluaran untuk Coretax (format template "GABUNGAN" milik klien: sheet Faktur + DetailFaktur).
 *
 * Nilai per baris diambil apa adanya dari faktur penjualan (DPP = invoice_items.subtotal, PPN = invoice_items.tax_amount,
 * ongkir baru = invoices.shipping_dpp / shipping_tax), sehingga total file = total faktur = jurnal. Hanya membaca data:
 * tidak ada jurnal atau nilai faktur yang berubah (satu-satunya tulisan: invoices.coretax_exported_at oleh controller).
 *
 * Data yang tidak boleh dikarang (NPWP penjual/pembeli, kode satuan Coretax) wajib ada; bila kurang, faktur diblokir
 * dengan alasan (sebab + solusi + tautan perbaikan).
 */
class CoretaxFakturExport
{
    public const ONGKIR_UNIT_SETTING = 'coretax_ongkir_unit_code';
    public const MAX_PER_DOWNLOAD = 500;

    /** Faktur penjualan kena PPN (bukan draf/batal) dalam filter. */
    public function query(array $filters): Builder
    {
        return Invoice::query()->sales()
            ->where('tax', '>', 0)
            ->whereNotIn('status', SalesReportService::EXCLUDED_INVOICE_STATUSES)
            ->whereDate('invoice_date', '>=', $filters['date_from'])
            ->whereDate('invoice_date', '<=', $filters['date_to'])
            ->when($filters['cabang_id'] ?? null, fn ($q, $id) => $q->where('cabang_id', $id))
            ->when(! empty($filters['belum']), fn ($q) => $q->whereNull('coretax_exported_at'))
            ->with(['cabang', 'saleOrder.customer', 'invoiceItem.product.uom'])
            ->orderBy('invoice_date')->orderBy('id');
    }

    public static function ongkirUnitCode(): ?string
    {
        $value = AppSetting::get(self::ONGKIR_UNIT_SETTING);
        $value = is_string($value) ? strtoupper(trim($value)) : null;

        return self::isUnitCode($value) ? $value : null;
    }

    /** Hanya kode dari daftar resmi Coretax (config/coretax.php); kode lain ditolak saat upload ke Coretax. */
    public static function isUnitCode(?string $code): bool
    {
        return $code !== null && array_key_exists($code, config('coretax.units', []));
    }

    /** NPWP 16 digit; NPWP lama 15 digit diberi awalan 0. Null bila tidak valid. */
    public static function normalizeNpwp(?string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $raw);
        if (strlen($digits) === 15) {
            $digits = '0' . $digits;
        }

        return strlen($digits) === 16 && trim($digits, '0') !== '' ? $digits : null;
    }

    public static function customerOf(Invoice $invoice): ?Customer
    {
        $so = $invoice->sale_order_id ? $invoice->saleOrder : $invoice->originSaleOrder();
        $customer = $so instanceof SaleOrder ? $so->customer : null;

        return $customer && $customer->exists ? $customer : null;
    }

    /**
     * Susun satu faktur atau alasan pemblokirannya.
     *
     * @return array{faktur: ?array, reasons: list<array{text: string, fix: string, url: ?string, label: ?string}>}
     */
    public function build(Invoice $invoice): array
    {
        $reasons = [];
        $reason = function (string $text, string $fix, ?string $route = null, mixed $param = null) use (&$reasons): void {
            $url = $route && $param !== null && Access::allowsRoute($route) ? route($route, $param) : null;
            $label = ['master.cabang.edit' => 'Buka Master Cabang', 'master.customers.edit' => 'Buka Master Customer',
                'master.satuan.edit' => 'Buka Master Satuan', 'master.products.edit' => 'Buka Master Produk'][(string) $route] ?? null;
            $reasons[] = ['text' => $text, 'fix' => $fix, 'url' => $url, 'label' => $url ? $label : null];
        };

        // Penjual: NPWP cabang penerbit (sama dengan yang tercetak di invoice; cadangan NPWP perusahaan di pengaturan cetak)
        $cabang = $invoice->cabang;
        $sellerRaw = trim((string) ($cabang?->npwp ?? '')) !== '' ? $cabang->npwp : AppSetting::get('company_npwp');
        $seller = self::normalizeNpwp(is_string($sellerRaw) ? $sellerRaw : null);
        if ($seller === null) {
            $reason(
                'NPWP penjual (cabang ' . ($cabang?->nama ?: '-') . ') ' . (trim((string) $sellerRaw) === '' ? 'belum diisi' : 'tidak 15/16 digit') . '.',
                'Isi NPWP 16 digit di Master Cabang.',
                'master.cabang.edit', $cabang?->id
            );
        }

        // Pembeli: customer dari SO faktur
        $customer = self::customerOf($invoice);
        $buyer = null;
        if (! $customer) {
            $reason('Faktur tidak terhubung ke Sales Order / customer.', 'Periksa sumber faktur (Surat Jalan / SO) atau hubungi admin sistem.');
        } else {
            $buyer = self::normalizeNpwp($customer->nik_npwp);
            if ($buyer === null) {
                $reason(
                    'NIK/NPWP customer ' . $customer->name . ' ' . (trim((string) $customer->nik_npwp) === '' ? 'kosong' : 'tidak 15/16 digit (' . $customer->nik_npwp . ')') . '.',
                    'Isi NIK/NPWP 16 digit di Master Customer.',
                    'master.customers.edit', $customer->id
                );
            }
            if (trim((string) $customer->address) === '') {
                $reason('Alamat customer ' . $customer->name . ' kosong.', 'Isi alamat sesuai NPWP di Master Customer.', 'master.customers.edit', $customer->id);
            }
        }

        // Faktur Pajak dalam Rupiah: faktur mata uang asing tidak diekspor (nilainya belum tentu Rupiah)
        $currencyCode = $invoice->currency_id ? Currency::query()->whereKey($invoice->currency_id)->value('code') : null;
        if ($currencyCode !== null && strtoupper($currencyCode) !== 'IDR') {
            $reason("Faktur bermata uang {$currencyCode}; file Coretax harus dalam Rupiah.", 'Buat Faktur Pajak ini manual di Coretax dengan nilai Rupiah.');
        }

        $rate = (float) $invoice->ppn_rate;
        $lines = [];
        $missingUnits = [];
        $sumDpp = 0.0;
        $sumPpn = 0.0;
        foreach ($invoice->invoiceItem as $item) {
            $product = $item->product;
            $qty = (float) $item->quantity;
            $dpp = (float) $item->breakdown()['dpp'];
            $ppn = (float) $item->tax_amount;
            $itemRate = (float) $item->tax_rate;
            if ($qty <= 0 || $dpp <= 0) {
                $reason("Baris {$product?->name} bernilai/qty 0.", 'Periksa baris faktur; Coretax menolak baris tanpa nilai.');

                continue;
            }
            if ($itemRate <= 0 || $ppn <= 0) {
                $reason("Baris {$product?->name} tanpa PPN pada faktur kena pajak.", 'Buat Faktur Pajak ini manual di Coretax atau perbaiki faktur penjualan.');

                continue;
            }
            $rate = $rate > 0 ? $rate : $itemRate;
            $uom = $product?->uom;
            $unitCode = $uom ? strtoupper(trim((string) $uom->coretax_code)) : '';
            if (! $uom || ! $uom->exists) {
                $reason("Produk {$product?->name} tidak punya satuan.", 'Pilih satuan produk di Master Produk.', 'master.products.edit', $product?->id);
            } elseif (! self::isUnitCode($unitCode)) {
                $missingUnits[$uom->id] = $uom;
            }
            $code = preg_match('/^\d{6}$/', (string) $product?->coretax_code) ? (string) $product->coretax_code : '000000';
            $lines[] = $this->line('A', $code, (string) $product?->name, $unitCode, $qty, $dpp, $ppn, $itemRate);
            $sumDpp += $dpp;
            $sumPpn += $ppn;
        }
        foreach ($missingUnits as $uom) {
            $reason(
                "Satuan {$uom->name} ({$uom->abbreviation}) belum punya kode satuan Coretax.",
                'Isi Kode Satuan Coretax (UM.xxxx) di Master Satuan.',
                'master.satuan.edit', $uom->id
            );
        }

        // Ongkir faktur baru (masuk DPP + PPN) = baris jasa
        $shippingDpp = (float) ($invoice->shipping_dpp ?? 0);
        if ($shippingDpp > 0) {
            $unit = self::ongkirUnitCode();
            if ($unit === null) {
                $reason('Faktur memuat ongkos kirim, tetapi kode satuan Coretax untuk ongkir belum diatur.', 'Isi "Kode satuan ongkir" di bagian pengaturan halaman ini.');
            }
            $lines[] = $this->line('B', '000000', 'Ongkos Kirim', (string) $unit, 1, $shippingDpp, (float) $invoice->shipping_tax, $rate);
            $sumDpp += $shippingDpp;
            $sumPpn += (float) $invoice->shipping_tax;
        }

        if ($lines === [] && $reasons === []) {
            $reason('Faktur tidak memiliki baris barang.', 'Periksa faktur penjualan.');
        }
        // Total baris harus sama dengan PPN faktur (yang dijurnal); selisih = data faktur tidak konsisten
        if ($lines !== [] && abs($sumPpn - (float) $invoice->tax) > 1) {
            $reason(
                'Jumlah PPN baris (' . number_format($sumPpn, 0, ',', '.') . ') berbeda dengan PPN faktur (' . number_format((float) $invoice->tax, 0, ',', '.') . ').',
                'Faktur lama/tidak konsisten: buat Faktur Pajak ini manual di Coretax dan laporkan ke admin sistem.'
            );
        }

        if ($reasons !== []) {
            return ['faktur' => null, 'reasons' => $reasons];
        }

        $name = trim((string) $customer->perusahaan) !== '' ? trim((string) $customer->perusahaan) : trim((string) $customer->name);

        return ['faktur' => [
            'invoice_id' => $invoice->id,
            'seller_npwp' => $seller,
            'date' => $invoice->invoice_date?->format('d/m/Y'),
            'kode_transaksi' => abs($rate - 12.0) < 0.0001 ? '04' : '01',
            'referensi' => (string) $invoice->invoice_number,
            'buyer_npwp' => $buyer,
            'buyer_name' => $name,
            'buyer_address' => trim((string) $customer->address),
            'buyer_email' => trim((string) $customer->email),
            'lines' => $lines,
        ], 'reasons' => []];
    }

    /** Baris DetailFaktur dari nilai faktur: DPP Nilai Lain = 11/12 DPP (tarif 12%), PPN = PPN faktur dibulatkan ke rupiah. */
    private function line(string $kind, string $code, string $name, string $unit, float $qty, float $dpp, float $ppn, float $rate): array
    {
        $nilaiLain = abs($rate - 12.0) < 0.0001;

        return [
            'kind' => $kind, 'code' => $code, 'name' => $name, 'unit' => $unit,
            'price' => $dpp / $qty, 'qty' => $qty, 'dpp' => round($dpp, 2),
            'dpp_nilai_lain' => $nilaiLain ? round($dpp * 11 / 12) : round($dpp, 2),
            'rate' => $rate, 'ppn' => round($ppn),
        ];
    }

    /** Tulis satu workbook (1..n faktur) ke $path. */
    public function write(array $fakturs, string $path): void
    {
        $book = new Spreadsheet();
        $faktur = $book->getActiveSheet()->setTitle('Faktur');
        $detail = $book->createSheet()->setTitle('DetailFaktur');
        $text = fn ($sheet, string $cell, ?string $value) => $value === null || $value === ''
            ? null : $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);

        // Bilangan bulat ditulis sebagai bilangan bulat (3, 12, 141514) seperti template, pecahan apa adanya
        $num = fn (float|int $v): float|int => floor((float) $v) == (float) $v && abs((float) $v) < PHP_INT_MAX ? (int) $v : (float) $v;

        $faktur->setCellValue('A1', 'NPWP Penjual');
        $text($faktur, 'C1', $fakturs[0]['seller_npwp']);
        $faktur->fromArray(['Baris', 'Tanggal Faktur', 'Jenis Faktur', 'Kode Transaksi', 'Keterangan Tambahan', 'Dokumen Pendukung', 'Referensi',
            'Cap Fasilitas', 'ID TKU Penjual', 'NPWP/NIK Pembeli', 'Jenis ID Pembeli', 'Negara Pembeli', 'Nomor Dokumen Pembeli', 'Nama Pembeli',
            'Alamat Pembeli', 'Email Pembeli', 'ID TKU Pembeli'], null, 'A3');
        $detail->fromArray(['Baris', 'Barang/Jasa', 'Kode Barang Jasa', 'Nama Barang/Jasa', 'Nam Satuan Ukur', 'Harga Satuan', 'Jumlah Barang Jasa',
            'Total Diskon', 'DPP', 'DPP Nilai Lain', 'Tarif PPN', 'PPN', 'Tarif PPnBM', 'PPnBM'], null, 'A1');

        $row = 4;
        $drow = 2;
        foreach (array_values($fakturs) as $i => $f) {
            $text($faktur, "A{$row}", str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT));
            $text($faktur, "B{$row}", $f['date']);
            $text($faktur, "C{$row}", 'Normal');
            $text($faktur, "D{$row}", $f['kode_transaksi']);
            $text($faktur, "G{$row}", $f['referensi']);
            $text($faktur, "I{$row}", $f['seller_npwp'] . '000000');
            $text($faktur, "J{$row}", $f['buyer_npwp']);
            $text($faktur, "K{$row}", 'TIN');
            $text($faktur, "L{$row}", 'IDN');
            $text($faktur, "M{$row}", $f['buyer_npwp']);
            $text($faktur, "N{$row}", $f['buyer_name']);
            $text($faktur, "O{$row}", $f['buyer_address']);
            $text($faktur, "P{$row}", $f['buyer_email']);
            $text($faktur, "Q{$row}", $f['buyer_npwp'] . '000000');
            $faktur->getStyle("A{$row}")->getNumberFormat()->setFormatCode('@');
            $faktur->getStyle("D{$row}")->getNumberFormat()->setFormatCode('@');
            $row++;

            foreach ($f['lines'] as $l) {
                $detail->setCellValue("A{$drow}", $i + 1);
                $text($detail, "B{$drow}", $l['kind']);
                $text($detail, "C{$drow}", $l['code']);
                $text($detail, "D{$drow}", $l['name']);
                $text($detail, "E{$drow}", $l['unit']);
                $detail->setCellValue("F{$drow}", $num($l['price']));
                $detail->setCellValue("G{$drow}", $num($l['qty']));
                $detail->setCellValue("H{$drow}", 0);
                $detail->setCellValue("I{$drow}", $num($l['dpp']));
                $detail->setCellValue("J{$drow}", $num($l['dpp_nilai_lain']));
                $detail->setCellValue("K{$drow}", $num($l['rate']));
                $detail->setCellValue("L{$drow}", $num($l['ppn']));
                $detail->setCellValue("M{$drow}", 0);
                $detail->setCellValue("N{$drow}", 0);
                foreach (['F', 'H', 'I', 'J', 'L', 'N'] as $col) {
                    $detail->getStyle("{$col}{$drow}")->getNumberFormat()->setFormatCode('###0.00');
                }
                $drow++;
            }
        }
        $faktur->setCellValue("A{$row}", 'END');
        $detail->setCellValue("A{$drow}", 'END');

        foreach (['A' => 7, 'B' => 14, 'C' => 12, 'D' => 14, 'E' => 12, 'F' => 12, 'G' => 26, 'H' => 12, 'I' => 24, 'J' => 18, 'K' => 10,
            'L' => 10, 'M' => 18, 'N' => 32, 'O' => 40, 'P' => 22, 'Q' => 24] as $col => $w) {
            $faktur->getColumnDimension($col)->setWidth($w);
        }
        foreach (['A' => 5.29, 'B' => 11.43, 'C' => 16.14, 'D' => 44.29, 'E' => 16.43, 'F' => 12.43, 'G' => 18, 'H' => 11.86, 'I' => 10.57,
            'J' => 13.29, 'K' => 9, 'L' => 9.57, 'M' => 11.86, 'N' => 7.43] as $col => $w) {
            $detail->getColumnDimension($col)->setWidth($w);
        }

        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    /** Nama file seperti template: Faktur_SL{yyyymmdd}-{referensi}.xlsx / Faktur_SL{yyyymmdd}-{N}faktur.xlsx (tanggal = tanggal ekspor). */
    public static function fileName(string $suffix, string $ext = 'xlsx'): string
    {
        $safe = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $suffix), '-');

        return 'Faktur_SL' . now()->format('Ymd') . '-' . $safe . '.' . $ext;
    }
}
