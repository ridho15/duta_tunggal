<?php

/*
 * Endpoint diagnostik hanya-baca (/api/diagnostik/*) untuk tim pengembang memeriksa data server tanpa akses database.
 * Mati bila DIAGNOSTIC_TOKEN kosong atau kurang dari 32 karakter (route menjawab 404). Hapus token untuk menutup akses.
 */
return [
    'token' => (string) env('DIAGNOSTIC_TOKEN', ''),
    'min_token_length' => 32,
];
