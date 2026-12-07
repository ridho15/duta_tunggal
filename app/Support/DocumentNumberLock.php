<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu penyimpanan dokumen per jenis dalam satu waktu (kunci bernama MySQL), supaya dua user yang menyimpan bersamaan
 * tidak mendapat nomor yang sama dan dua klik "Simpan" tidak membuat dua dokumen. Ambil nomor DAN simpan di dalam $callback.
 */
class DocumentNumberLock
{
    public static function run(string $documentType, Closure $callback, int $waitSeconds = 10): mixed
    {
        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            return $callback();
        }

        $name = 'doc-number:' . $documentType;
        if ((int) DB::scalar('SELECT GET_LOCK(?, ?)', [$name, $waitSeconds]) !== 1) {
            throw ValidationException::withMessages([
                'number' => 'Penyimpanan sedang antre karena ada user lain yang menyimpan dokumen yang sama. Tunggu sebentar lalu klik Simpan lagi.',
            ]);
        }

        try {
            return $callback();
        } finally {
            DB::scalar('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }
}
