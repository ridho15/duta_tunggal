<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\DiagnosticController;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Query baca diagnostik lewat SSH (dipanggil workflow GitHub "diagnose"), untuk server yang endpoint HTTP-nya
 * tertahan proteksi bot hosting. Aturan sama persis dengan /api/diagnostik/sql: satu query baca, sesi READ ONLY,
 * kolom rahasia ditolak/disamarkan, maks DIAGNOSTIC_SQL_MAX_ROWS baris. Hasil JSON di stdout.
 */
class DiagnosticSqlCommand extends Command
{
    protected $signature = 'diagnostik:sql {query : Satu query SELECT/WITH/SHOW/DESCRIBE/EXPLAIN}';

    protected $description = 'Jalankan satu query baca diagnostik (read-only) dan cetak hasilnya sebagai JSON';

    public function handle(DiagnosticController $controller): int
    {
        // Akses SSH sudah membuktikan wewenang; DIAGNOSTIC_SQL hanya mengatur jalur HTTP.
        config(['diagnostics.sql.enabled' => true]);

        try {
            $response = $controller->sql(Request::create('/', 'POST', ['q' => (string) $this->argument('query')]));
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->implode(' '));

            return self::FAILURE;
        }

        $this->line(json_encode($response->getData(true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $response->getStatusCode() === 200 ? self::SUCCESS : self::FAILURE;
    }
}
