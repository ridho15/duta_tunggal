<?php

namespace App\Exports;

use App\Support\DataTransfer;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Export data satu halaman. Kolom & relasi dari DataTransfer.
 * Data non-master diberi baris keterangan "Data per <tanggal jam>" + periode di atas judul kolom;
 * data master tidak, supaya file export bisa langsung diimpor kembali.
 */
class PageDataExport implements FromQuery, WithHeadings, WithMapping
{
    private array $relations;

    public function __construct(private string $pageKey, private ?string $from = null, private ?string $to = null, private ?string $stamp = null)
    {
        $this->relations = DataTransfer::relations($pageKey);
    }

    public static function stampFor(string $pageKey, ?string $from, ?string $to, \DateTimeInterface $at): ?string
    {
        if (DataTransfer::importable($pageKey)) {
            return null;
        }
        $fmt = fn (string $d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y');
        $period = match (true) {
            empty(DataTransfer::dataset($pageKey)['date']) => null,
            $from && $to => 'Periode ' . $fmt($from) . ' s/d ' . $fmt($to),
            (bool) $from => 'Periode mulai ' . $fmt($from),
            (bool) $to => 'Periode sampai ' . $fmt($to),
            default => 'Semua tanggal',
        };

        return DataTransfer::label($pageKey) . ' - data per ' . $at->format('d/m/Y H:i') . ($period ? ' - ' . $period : '');
    }

    public function query(): Builder
    {
        return DataTransfer::query($this->pageKey, $this->from, $this->to);
    }

    public function headings(): array
    {
        $headings = DataTransfer::headings($this->pageKey);

        return $this->stamp ? [[$this->stamp], $headings] : $headings;
    }

    public function map($row): array
    {
        return DataTransfer::row($this->pageKey, $row, $this->relations);
    }
}
