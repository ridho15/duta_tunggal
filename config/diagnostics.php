<?php

/*
 * Endpoint diagnostik hanya-baca (/api/diagnostik/*) untuk tim pengembang memeriksa data server tanpa akses database.
 * Mati bila DIAGNOSTIC_TOKEN kosong atau kurang dari 32 karakter (route menjawab 404). Hapus token untuk menutup akses.
 */
return [
    'token' => (string) env('DIAGNOSTIC_TOKEN', ''),
    'min_token_length' => 32,

    // POST /api/diagnostik/sql: satu query baca (SELECT/WITH/SHOW/DESCRIBE/EXPLAIN) di sesi MySQL READ ONLY.
    // Mati kecuali DIAGNOSTIC_SQL=true. Sebaiknya isi user MySQL khusus yang hanya punya hak SELECT;
    // bila kosong, memakai user aplikasi (tetap dikunci READ ONLY + penyaring perintah).
    'sql' => [
        'enabled' => (bool) env('DIAGNOSTIC_SQL', false),
        'username' => env('DIAGNOSTIC_DB_USERNAME'),
        'password' => env('DIAGNOSTIC_DB_PASSWORD'),
        'max_rows' => 1000,
        'timeout_seconds' => 20,
    ],
];
