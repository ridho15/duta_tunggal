<?php

namespace App\Console\Commands;

use App\Services\LegacyV1MigrationService;
use App\Services\LegacyV1TargetResolver;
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
        {--sumber=* : Sumber V1 (bawaan: inventory_cab, inventory)}
        {--arsip-saja=* : Sumber V1 yang hanya disimpan utuh ke transaction_archives tanpa mengisi tabel aktif}
        {--keep-existing-master : Jangan timpa data master V2 yang sudah ada (aman untuk migrasi tambahan per cabang)}
        {--pertahankan-v2 : Pertahankan delta mutasi stok V2 non-opening dan qty_reserved dari stock_reservations}';

    protected $description = 'Migrasi V1 (inventory / inventory_cab) ke V2 dalam satu perintah, dengan pengecekan awal dan laporan pencocokan';

    private array $log = [];

    public function handle(LegacyV1MigrationService $service): int
    {
        // Ratusan ribu baris V1: tidak dicatat per baris di Audit Trail (riwayat V1 ada di arsip legacy_transaction_archives).
        return \App\Support\AuditTrail::withoutLogging(fn () => $this->migrate($service));
    }

    private function migrate(LegacyV1MigrationService $service): int
    {
        ini_set('memory_limit', '-1');
        set_time_limit(0);
        $execute = (bool) $this->option('execute');
        $keepExistingMaster = (bool) $this->option('keep-existing-master');
        $preserveV2 = (bool) $this->option('pertahankan-v2');
        $sources = $this->option('sumber') ?: ['inventory_cab', 'inventory'];
        $archiveOnly = array_values(array_unique(array_filter(array_map('trim', $this->option('arsip-saja') ?: []))));
        // Cabang dulu, pusat terakhir: kode produk/customer/supplier yang sama di keduanya memakai data pusat.
        $ordered = array_intersect(['inventory_cab', 'inventory'], $sources);
        $sources = array_values(array_unique(array_merge($ordered, $sources)));

        $this->line('Migrasi V1 → V2 (' . ($execute ? 'EKSEKUSI' : 'cek saja, tidak menulis data') . '), sumber: ' . implode(', ', $sources) . ($archiveOnly ? ' | arsip-saja: ' . implode(', ', $archiveOnly) : ''));
        $this->section('1. Pengecekan awal');
        $checks = $service->preflight($sources, $preserveV2);
        foreach ($checks as $c) {
            $tag = ['ok' => 'OK   ', 'warn' => 'AWAS ', 'error' => 'GAGAL'][$c['level']];
            $this->out("[{$tag}] {$c['text']}" . ($c['fix'] ? "\n        Solusi: {$c['fix']}" : ''));
        }
        if (collect($checks)->contains('level', 'error')) {
            $this->out("\nMigrasi dihentikan: perbaiki semua [GAGAL] di atas lalu jalankan lagi. Belum ada data yang ditulis.");

            return $this->finish(self::FAILURE, $execute);
        }

        $this->section('2. Isi database V1');
        foreach (array_merge($sources, $archiveOnly) as $source) {
            if (! $service->databaseExists($source)) {
                $this->out("[GAGAL] Database sumber `{$source}` belum ada.");

                return $this->finish(self::FAILURE, $execute);
            }
            foreach ($service->sourceTableCounts($source) as $table => $count) {
                $this->out(sprintf('  %-14s %-40s %12s baris', $source, $table, number_format($count, 0, ',', '.')));
            }
        }

        if (! $execute) {
            $this->section('3. Rencana master data (tanpa menulis)');
            foreach ($sources as $source) {
                // Cabang/gudang yang belum ada di V2 belum dibuat; rencana stok menampilkan "(dibuat saat --execute)".
                $this->runStep("Master data {$source} (cek)", 'legacy:import-master-data', ['source' => $source, '--keep-existing-master' => $keepExistingMaster, '--pertahankan-v2' => $preserveV2]);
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
            $resolver = app(LegacyV1TargetResolver::class);
            foreach ($resolver->storeCabangs($source) as $storeId => $cabangId) {
                $this->out("[OK   ] {$source}: toko V1 #{$storeId} → cabang id {$cabangId}, gudang toko id " . ($resolver->storeTarget($source, $storeId)['warehouse_id'] ?? '-'));
            }
            if (! $created) {
                $this->out("[OK   ] {$source}: semua cabang/gudang sudah ada, dipakai ulang.");
            }
        }

        // Cabang & gudang ditentukan per dokumen dari toko/tempat V1-nya (LegacyV1TargetResolver): tidak ada opsi target tunggal.
        $sourceOpt = ['--source' => $sources, '--execute' => true];
        $steps = [];
        foreach ($sources as $source) {
            $steps[] = ["Master data {$source}", 'legacy:import-master-data', ['source' => $source, '--keep-existing-master' => $keepExistingMaster, '--pertahankan-v2' => $preserveV2, '--execute' => true]];
        }
        $steps[] = ['Arsip transaksi', 'legacy:import-transaction-archive', $sourceOpt];
        foreach ($sources as $source) {
            $steps[] = ["Akun user {$source}", 'legacy:import-users', ['source' => $source, '--execute' => true]];
        }
        $steps[] = ['Permintaan barang (OR)', 'legacy:rehydrate-order-requests', $sourceOpt];
        $steps[] = ['Quotation', 'legacy:rehydrate-quotations', $sourceOpt];
        $steps[] = ['Sales Order', 'legacy:rehydrate-sales-orders', $sourceOpt];
        $steps[] = ['Invoice penjualan', 'legacy:rehydrate-sale-invoices', $sourceOpt];
        $steps[] = ['Purchase Order', 'legacy:rehydrate-purchase-orders', $sourceOpt];
        $steps[] = ['Invoice pembelian', 'legacy:rehydrate-purchase-invoices', $sourceOpt];
        $steps[] = ['Mutasi stok', 'legacy:rehydrate-stock-transfers', $sourceOpt];
        $steps[] = ['Penyesuaian stok', 'legacy:rehydrate-stock-adjustments', $sourceOpt];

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
        if ($archiveOnly) {
            $this->out("\n--- Arsip-saja (tidak masuk tabel aktif)");
            foreach ($archiveOnly as $archSource) {
                if (! $this->runStep("Arsip transaksi {$archSource}", 'legacy:import-transaction-archive', ['--source' => [$archSource], '--execute' => true])) {
                    return $this->finish(self::FAILURE, $execute);
                }
                $res = $service->archiveAllTables($archSource, true);
                $this->out("[OK   ] Arsip lengkap {$archSource}: " . count($res) . ' tabel lain, ' . number_format(array_sum(array_column($res, 'written')), 0, ',', '.') . ' baris');
                foreach ($service->sourceTableCounts($archSource) as $tbl => $cnt) {
                    $got = (int) \Illuminate\Support\Facades\DB::table('transaction_archives')
                        ->where('source_name', $archSource)
                        ->where('table_name', $service->archiveName($archSource, $tbl))
                        ->count();
                    $rows[] = ['area' => 'Arsip-saja', 'item' => "{$archSource}.{$tbl}", 'v1' => (string) $cnt, 'v2' => (string) $got, 'ok' => $cnt === $got, 'note' => ''];
                }
            }
        }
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
        $started = microtime(true);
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
        $took = sprintf(' (%s dtk, memori puncak %d MB)', number_format(microtime(true) - $started, 1, ',', '.'), intdiv(memory_get_peak_usage(true), 1048576));
        $this->out(($code === 0 ? '[OK   ] ' . $label : "[GAGAL] {$label} (kode keluar {$code})") . $took);

        return $code === 0;
    }

    private function section(string $title): void
    {
        $this->out("\n=== {$title} ===");
    }

    private function out(string $text): void
    {
        // Pesan error query Laravel memuat seluruh SQL beserta isi data V1 (data pribadi customer): cukup sebab dari MySQL.
        $text = preg_replace('/ \(Connection: [^,]*, (?:Host: [^,]*, Port: [^,]*, Database: [^,]*, )?SQL: .*?\)(?=\s*$|\n)/s', ' (isi query tidak dicetak)', $text) ?? $text;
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
