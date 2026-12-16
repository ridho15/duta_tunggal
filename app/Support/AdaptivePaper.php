<?php

namespace App\Support;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;

/**
 * Ukuran kertas cetak mengikuti isi (Ko Handy 16 Des 2026, printer dot matrix kertas karbon):
 * muat di A5 (landscape) -> A5; tidak muat -> A4 portrait, berlanjut ke beberapa halaman A4 yang seragam.
 * Ditentukan dari hasil render sebenarnya (jumlah halaman), bukan perkiraan jumlah baris.
 * View menerima $paper ('a5' | 'a4') untuk menyesuaikan ukuran huruf & jarak.
 */
class AdaptivePaper
{
    public const SIZES = [['a5', 'landscape'], ['a4', 'portrait']];

    public static function render(string $view, array $data): DomPdf
    {
        foreach (self::SIZES as [$size, $orientation]) {
            $pdf = Pdf::loadView($view, $data + ['paper' => $size])->setPaper($size, $orientation);
            $pdf->render();
            $pages = $pdf->getDomPDF()->getCanvas()->get_page_count();
            if ($pages === 1 || $size === 'a4') {
                if ($pages > 1) {
                    self::numberPages($pdf);
                }

                return $pdf;
            }
        }

        throw new \LogicException('AdaptivePaper: tidak ada ukuran kertas.');
    }

    /** "Hal. x dari y" di pojok kanan bawah setiap halaman A4 lanjutan. */
    private static function numberPages(DomPdf $pdf): void
    {
        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text($canvas->get_width() - 110, $canvas->get_height() - 24, 'Hal. {PAGE_NUM} dari {PAGE_COUNT}', $font, 8.5, [0, 0, 0]);
    }
}
