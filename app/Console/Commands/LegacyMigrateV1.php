<?php

namespace App\Console\Commands;

use App\Services\LegacyV1MigrationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * Satu perintah migrasi V1 → V2 (lihat docs/ops/MIGRASI-V1.md). Tanpa --execute hanya cek & laporan rencana, tidak menulis apa pun.
 * Dengan --execute: master data → arsip transaksi → arsip lengkap semua tabel → bangun ulang dokumen → pencocokan V1 vs V2.
 * Semua langkah aman diulang (upsert / dilewati bila sudah ada). Laporan disimpan di storage/app/migrasi-v1/.
 */
class LegacyMigrateV1 extends Command
{
    protected $signature = 'legacy:migrasi-v1
        {--execute : Jalankan migrasi. Tanpa ini hanya pengecekan & rencana (tidak menulis data)}
        {--sumber=* : inventory dan/atau inventory_cab (bawaan: keduanya)}';

    protected $description = 'Migrasi V1 (inventory / inventory_cab) ke V2 dalam satu perintah, dengan pengecekan awal dan laporan pencocokan';

    private array $log = [];

    public function handle(LegacyV1MigrationService $service): int
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);
        $execute = (bool) $this->option('execute');
        $sources = $this->option('sumber') ?: ['inventory_cab', 'inventory'];
        // Cabang dulu, pusat terakhir: kode produk/customer/supplier yang sama di keduanya memakai data pusat.
        $sources = array_values(array_intersect(['inventory_cab', 'inventory'], $sources)) ?: $sources;

        $this->line('Migrasi V1 → V2 (' . ($execute ? 'EKSEKUSI' : 'cek saja, tidak menulis data') . '), sumber: ' . implode(', ', $sources));
        $this->section('1. Pengecekan awal');
        $checks = $service->preflight($sources);
        foreach ($checks as $c) {
            $tag = ['ok' => 'OK   ', 'warn' => 'AWAS ', 'error' => 'GAGAL'][$c['level']];
            $this->out("[{$tag}] {$c['text']}" . ($c['fix'] ? "\n        Solusi: {$c['fix']}" : ''));
        }
        if (collect($checks)->contains('level', 'error')) {
            $this->out("\nMigrasi dihentikan: perbaiki semua [GAGAL] di atas lalu jalankan lagi. Belum ada data yang ditulis.");

            return $this->finish(self::FAILURE, $execute);
        }

        $this->section('2. Isi database V1');
        foreach ($sources as $source) {
            foreach ($service->sourceTableCounts($source) as $table => $count) {
                $this->out(sprintf('  %-14s %-40s %12s baris', $source, $table, number_format($count, 0, ',', '.')));
            }
        }

        if (! $execute) {
            $this->section('3. Rencana master data (tanpa menulis)');
            foreach ($sources as $source) {
                // Cabang/gudang yang belum ada di V2 belum dibuat; rencana stok menampilkan "(dibuat saat --execute)".
                $this->runStep("Master data {$source} (cek)", 'legacy:import-master-data', ['source' => $source]);
            }
            $this->out("\nTidak ada data yang ditulis. Bila semua benar, jalankan: php artisan legacy:migrasi-v1 --execute");

            return $this->finish(self::SUCCESS, $execute);
        }

        $this->section('3. Cabang & gudang V2 dari V1');
        foreach ($sources as $source) {
            try {
                $created = $service->createTargets($source);
            } catch (\Throwable $e) {
                $this->out("[GAGAL] Cabang/gudang {$source}: " . $e->getMessage() . "\n        Solusi: perbaiki penyebab lalu jalankan lagi (aman diulang).");

                return $this->finish(self::FAILURE, $execute);
            }
            foreach ($created as $line) {
                $this->out("[OK   ] {$line}");
            }
            $target = LegacyV1MigrationService::targets()[$source];
            $this->out("[OK   ] {$source}: cabang id {$target['cabang_id']}, gudang toko id {$target['warehouse_id']}" . ($created ? '' : ' (sudah ada, dipakai ulang)'));
        }

        $t = LegacyV1MigrationService::targets();
        $sourceOpt = ['--source' => $sources];
        $docOpt = $sourceOpt + [
            '--inventory-cabang-id' => $t['inventory']['cabang_id'], '--inventory-warehouse-id' => $t['inventory']['warehouse_id'],
            '--inventory-cab-cabang-id' => $t['inventory_cab']['cabang_id'], '--inventory-cab-warehouse-id' => $t['inventory_cab']['warehouse_id'],
            '--execute' => true,
        ];
        $pick = fn (array $opts, array $allowed) => array_intersect_key($opts, array_flip([...$allowed, '--source', '--execute']));

        $steps = [];
        foreach ($sources as $source) {
            $steps[] = ["Master data {$source}", 'legacy:import-master-data', [
                'source' => $source, '--cabang_id' => $t[$source]['cabang_id'], '--warehouse_id' => $t[$source]['warehouse_id'], '--execute' => true,
            ]];
        }
        $steps[] = ['Arsip transaksi', 'legacy:import-transaction-archive', $sourceOpt + ['--execute' => true]];
        $steps[] = ['Permintaan barang (OR)', 'legacy:rehydrate-order-requests', $pick($docOpt, ['--inventory-cabang-id', '--inventory-cab-cabang-id'])];
        $steps[] = ['Quotation', 'legacy:rehydrate-quotations', $pick($docOpt, ['--inventory-cabang-id', '--inventory-cab-cabang-id'])];
        $steps[] = ['Sales Order', 'legacy:rehydrate-sales-orders', $docOpt];
        $steps[] = ['Invoice penjualan', 'legacy:rehydrate-sale-invoices', $pick($docOpt, ['--inventory-cabang-id', '--inventory-cab-cabang-id'])];
        $steps[] = ['Purchase Order', 'legacy:rehydrate-purchase-orders', $docOpt];
        $steps[] = ['Invoice pembelian', 'legacy:rehydrate-purchase-invoices', $pick($docOpt, ['--inventory-cabang-id', '--inventory-cab-cabang-id'])];
        $steps[] = ['Mutasi stok', 'legacy:rehydrate-stock-transfers', $pick($docOpt, ['--inventory-warehouse-id', '--inventory-cab-warehouse-id'])];
        $steps[] = ['Penyesuaian stok', 'legacy:rehydrate-stock-adjustments', $pick($docOpt, ['--inventory-warehouse-id', '--inventory-cab-warehouse-id'])];

        $this->section('4. Migrasi');
        foreach ($steps as [$label, $command, $options]) {
            if (! $this->runStep($label, $command, $options)) {
                $this->out("\nMigrasi berhenti di langkah \"{$label}\". Perbaiki penyebab di atas lalu jalankan lagi: langkah yang sudah selesai aman diulang.");

                return $this->finish(self::FAILURE, $execute);
            }
            if ($command === 'legacy:import-master-data' && $options['source'] === end($sources)) {
                $this->out('[OK   ] HPP produk dari rata-rata saldo awal V1 semua sumber: ' . $service->applyOpeningCost() . ' produk');
            }
            if ($command === 'legacy:import-transaction-archive') {
                foreach ($sources as $source) {
                    try {
                        $res = $service->archiveAllTables($source, true);
                    } catch (\Throwable $e) {
                        $this->out("[GAGAL] Arsip lengkap {$source}: " . $e->getMessage() . "\n        Solusi: perbaiki penyebab lalu jalankan lagi (aman diulang).");

                        return $this->finish(self::FAILURE, $execute);
                    }
                    $this->out("[OK   ] Arsip lengkap {$source}: " . count($res) . ' tabel lain, ' . number_format(array_sum(array_column($res, 'written')), 0, ',', '.') . ' baris');
                }
            }
        }

        $this->section('5. Pencocokan V1 vs V2');
        $rows = $service->reconcile($sources);
        $bad = 0;
        foreach ($rows as $r) {
            $bad += $r['ok'] ? 0 : 1;
            $this->out(sprintf('[%s] %-14s %-60s V1 %14s | V2 %14s%s', $r['ok'] ? 'COCOK ' : 'SELISIH', $r['area'], $r['item'], $r['v1'], $r['v2'], $r['note'] ? "  ({$r['note']})" : ''));
        }
        $this->out($bad === 0
            ? "\nSEMUA COCOK: " . count($rows) . ' pemeriksaan.'
            : "\n{$bad} SELISIH dari " . count($rows) . ' pemeriksaan. Jangan pakai V2 untuk operasional sebelum setiap selisih dijelaskan atau diperbaiki.');

        return $this->finish($bad === 0 ? self::SUCCESS : self::FAILURE, $execute);
    }

    private function runStep(string $label, string $command, array $options): bool
    {
        $this->out("\n--- {$label} ({$command})");
        try {
            $code = Artisan::call($command, $options);
            $output = trim(Artisan::output());
        } catch (\Throwable $e) {
            $this->out('[GAGAL] ' . $e->getMessage());

            return false;
        }
        if ($output !== '') {
            $this->out($output);
        }
        $this->out($code === 0 ? '[OK   ] ' . $label : "[GAGAL] {$label} (kode keluar {$code})");

        return $code === 0;
    }

    private function section(string $title): void
    {
        $this->out("\n=== {$title} ===");
    }

    private function out(string $text): void
    {
        $this->log[] = $text;
        $this->line($text);
    }

    private function finish(int $code, bool $execute): int
    {
        $dir = config('legacy.v1.report_dir');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $file = $dir . '/laporan-' . ($execute ? 'eksekusi' : 'cek') . '-' . now()->format('Ymd-His') . '.txt';
        if (@file_put_contents($file, implode("\n", $this->log) . "\n") !== false) {
            $this->line("\nLaporan tersimpan: {$file}");
        } else {
            $this->warn("Laporan tidak bisa disimpan ke {$file}. Solusi: pastikan folder storage/app bisa ditulis.");
        }

        return $code;
    }
}
