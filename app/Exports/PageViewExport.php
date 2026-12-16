<?php

namespace App\Exports;

use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Excel dari view tabel HTML (dipakai ulang dari tampilan cetak/PDF). Angka berformat Indonesia
 * ("Rp 1.234.567,50", "(2.000)") diubah menjadi angka supaya bisa dijumlah di Excel.
 */
class PageViewExport implements FromView, ShouldAutoSize, WithEvents, WithTitle
{
    public function __construct(private string $view, private array $data, private string $title = 'Laporan') {}

    public function view(): View
    {
        // <title> dan <style> dibuang: judul tab HTML bisa berisi karakter yang tidak boleh untuk nama sheet Excel.
        $html = preg_replace(['#<title>.*?</title>#is', '#<style.*?</style>#is'], '', view($this->view, $this->data)->render());

        return view('exports.raw-html', ['html' => $html]);
    }

    public function title(): string
    {
        return mb_substr($this->title, 0, 31);
    }

    public static function toNumber(string $text): ?float
    {
        $t = trim(str_replace(["\u{00A0}", ' '], '', $text));
        if (! preg_match('/^(\()?(-)?(Rp)?(-)?(\d{1,3}(\.\d{3})+|\d+)(,\d+)?(\))?$/i', $t, $m)) {
            return null;
        }
        // Kode akun / SKU (1120, 000777) tetap teks: angka polos hanya diubah bila pendek tanpa nol depan.
        $formatted = ($m[3] ?? '') !== '' || ($m[6] ?? '') !== '' || ($m[7] ?? '') !== '' || ($m[1] ?? '') === '(';
        if (! $formatted && (strlen($m[5]) > 3 || (strlen($m[5]) > 1 && $m[5][0] === '0'))) {
            return null;
        }
        $negative = ($m[1] ?? '') === '(' || ($m[2] ?? '') === '-' || ($m[4] ?? '') === '-';
        $number = (float) (str_replace('.', '', $m[5]) . (isset($m[7]) && $m[7] !== '' ? '.' . substr($m[7], 1) : ''));

        return $negative ? -$number : $number;
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event) {
            $sheet = $event->sheet->getDelegate();
            foreach ($sheet->getRowIterator() as $row) {
                foreach ($row->getCellIterator() as $cell) {
                    $value = $cell->getValue();
                    if (! is_string($value) || $value === '') {
                        continue;
                    }
                    $number = self::toNumber($value);
                    if ($number !== null) {
                        $cell->setValueExplicit($number, DataType::TYPE_NUMERIC);
                        $cell->getStyle()->getNumberFormat()->setFormatCode('#,##0.##;-#,##0.##');
                    }
                }
            }
        }];
    }
}
