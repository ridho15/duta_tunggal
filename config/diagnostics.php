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
        // Tanpa user DB khusus di atas, query jalan sebagai user aplikasi (hak penuh, hanya ditahan READ ONLY + penyaring).
        // Default-tolak: endpoint menolak dijalankan tanpa user khusus, kecuali sengaja di-set true.
        'allow_app_user' => (bool) env('DIAGNOSTIC_SQL_ALLOW_APP_USER', false),
        'max_rows' => 1000,
        'timeout_seconds' => 20,
    ],
];
