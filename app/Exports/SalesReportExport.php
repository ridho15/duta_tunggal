<?php

namespace App\Exports;

use App\Services\Reports\SalesReportService;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

class SalesReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths
{
    protected $query;

    protected string $mode;

    /** false = kolom HPP/margin dibuang (peran tanpa akses penjualan.laporan.margin) */
    protected bool $showCost;

    /**
     * @param  \Illuminate\Database\Eloquent\Builder  $query  query dari SalesReportService::query()
     * @param  string|null  $mode  invoice | delivery | order; bila kosong disimpulkan dari model query
     */
    public function __construct($query, ?string $mode = null, bool $showCost = true)
    {
        $this->query = $query;
        $this->showCost = $showCost;
        $this->mode = $mode ?? match (true) {
            $query->getModel() instanceof \App\Models\Invoice => SalesReportService::MODE_INVOICE,
            $query->getModel() instanceof \App\Models\DeliveryOrder => SalesReportService::MODE_DELIVERY,
            default => SalesReportService::MODE_ORDER,
        };
    }

    public function collection()
    {
        $rows = app(SalesReportService::class)->exportCollectionFromQuery($this->query);
        if ($this->showCost) {
            return $rows;
        }
        $drop = $this->costIndexes();

        return $rows->map(fn ($row) => is_array($row) ? SalesReportService::dropColumns($row, $drop) : $row);
    }

    public function headings(): array
    {
        return $this->showCost ? $this->allHeadings() : SalesReportService::dropColumns($this->allHeadings(), $this->costIndexes());
    }

    private function allHeadings(): array
    {
        return app(SalesReportService::class)->exportHeadings($this->mode);
    }

    private function costIndexes(): array
    {
        return SalesReportService::costColumnIndexes($this->allHeadings());
    }

    public function styles(Worksheet $sheet)
    {
        if ($this->mode !== SalesReportService::MODE_ORDER) {
            return $this->flatStyles($sheet);
        }

        // Style for headings
        $sheet->getStyle('A1:S1')->applyFromArray([
            'font' => [
                'bold' => true,
                'size' => 12,
                'color' => ['rgb' => 'FFFFFF'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '4F81BD'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => '000000'],
                ],
            ],
        ]);

        // Style for order headers (rows where No. SO is not empty and not SUMMARY)
        $highestRow = $sheet->getHighestRow();
        for ($row = 2; $row <= $highestRow; $row++) {
            $soValue = $sheet->getCell('A' . $row)->getValue();
            if ($soValue === 'SUMMARY') {
                // Style for summary header
                $sheet->getStyle('A' . $row . ':S' . $row)->applyFromArray([
                    'font' => [
                        'bold' => true,
                        'size' => 14,
                        'color' => ['rgb' => 'FFFFFF'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => '9C27B0'],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical' => Alignment::VERTICAL_CENTER,
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => '000000'],
                        ],
                    ],
                ]);
                // Style for summary data rows (next 3 rows)
                for ($i = 1; $i <= 3; $i++) {
                    $nextRow = $row + $i;
                    if ($nextRow <= $highestRow) {
                        $sheet->getStyle('A' . $nextRow . ':S' . $nextRow)->applyFromArray([
                            'font' => [
                                'bold' => true,
                                'size' => 12,
                                'color' => ['rgb' => '000000'],
                            ],
                            'fill' => [
                                'fillType' => Fill::FILL_SOLID,
                                'startColor' => ['rgb' => 'E1BEE7'],
                            ],
                            'borders' => [
                                'allBorders' => [
                                    'borderStyle' => Border::BORDER_THIN,
                                    'color' => ['rgb' => '000000'],
                                ],
                            ],
                        ]);
                    }
                }
                break; // Assuming summary is at the end
            } elseif (!empty($soValue)) {
                $sheet->getStyle('A' . $row . ':S' . $row)->applyFromArray([
                    'font' => [
                        'bold' => true,
                        'color' => ['rgb' => '000000'],
                    ],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => 'D9E1F2'],
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => '000000'],
                        ],
                    ],
                ]);
            } else {
                // Style for item rows
                $sheet->getStyle('A' . $row . ':M' . $row)->applyFromArray([
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => '000000'],
                        ],
                    ],
                ]);
            }
        }

        // Auto height for all rows
        foreach ($sheet->getRowIterator() as $row) {
            $sheet->getRowDimension($row->getRowIndex())->setRowHeight(-1);
        }

        return [];
    }

    /** Mode invoice/pengiriman: satu baris per baris dokumen (datar) — header berwarna, baris TOTAL tebal. */
    private function flatStyles(Worksheet $sheet): array
    {
        $lastColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($this->headings()));
        $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4F81BD']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);

        $highestRow = $sheet->getHighestRow();
        $sheet->getStyle("A1:{$lastColumn}{$highestRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CCCCCC']]],
        ]);
        $sheet->getStyle("A{$highestRow}:{$lastColumn}{$highestRow}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E1BEE7']],
        ]);

        return [];
    }

    public function columnWidths(): array
    {
        if ($this->mode !== SalesReportService::MODE_ORDER) {
            $widths = [];
            foreach ($this->headings() as $index => $heading) {
                $widths[\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1)] = str_contains($heading, 'Nama') || str_contains($heading, 'Produk') ? 30 : 16;
            }

            return $widths;
        }

        return [
            'A' => 15, // No. SO
            'B' => 12, // Tanggal
            'C' => 15, // Kode Customer
            'D' => 25, // Nama Customer
            'E' => 30, // Alamat Customer
            'F' => 15, // No. Telp
            'G' => 25, // Email
            'H' => 30, // Produk
            'I' => 8,  // Qty
            'J' => 15, // Harga Satuan
            'K' => 15, // Discount
            'L' => 12, // Tax Rate
            'M' => 15, // Tipe Pajak
            'N' => 15, // DPP
            'O' => 15, // PPN Amount
            'P' => 15, // Item Subtotal
            'Q' => 15, // Subtotal
            'R' => 15, // Total SO
            'S' => 12, // Status
        ];
    }
}