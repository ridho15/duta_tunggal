<?php

namespace App\Services\Reports;

use App\Services\Reports\CashFlowReportService;
use Illuminate\Support\Carbon;

/**
 * Data laporan untuk halaman Blade. Diekstrak dari ViewCashFlow (halaman Filament) tanpa bagian UI Filament;
 * properti diisi controller, lalu getReportData() menghitung laporannya.
 */
class CashFlowReportData
{
    public bool $showPreview = false;

    public ?string $startDate = null;

    public ?string $endDate = null;

    public array $branchIds = [];

    public ?string $method = 'direct';

    public function getReportData(): array
    {
        $start = $this->startDate ? Carbon::parse($this->startDate)->toDateString() : null;
        $end = $this->endDate ? Carbon::parse($this->endDate)->toDateString() : null;

        try {
            return app(CashFlowReportService::class)->generate($start, $end, [
                'branches' => array_filter($this->branchIds),
                'method' => $this->method ?? 'direct',
            ]);
        } catch (\Throwable $e) {
            // Jangan tampilkan nol seolah saldo sebenarnya: catat galatnya dan kirim pesan untuk alert halaman.
            $ref = 'AK-' . now()->format('ymdHis');
            logger()->error('CashFlow report generation failed [' . $ref . ']: ' . $e->getMessage(), [
                'exception' => $e,
                'start' => $start,
                'end' => $end,
                'branches' => $this->branchIds,
                'method' => $this->method,
            ]);

            return [
                'period' => ['start' => $start ?? now()->startOfMonth()->toDateString(), 'end' => $end ?? now()->endOfMonth()->toDateString()],
                'method' => $this->method ?? 'direct',
                'opening_balance' => 0,
                'net_change' => 0,
                'closing_balance' => 0,
                'sections' => [],
                'error' => "Laporan Arus Kas gagal dihitung karena terjadi kesalahan saat membaca buku besar kas & bank (kode {$ref}). "
                    . 'Angka tidak ditampilkan agar tidak dikira saldo sebenarnya. Solusi: muat ulang halaman; bila tetap gagal, '
                    . 'kirim kode tersebut ke admin sistem untuk dicek di log aplikasi.',
            ];
        }
    }
}
