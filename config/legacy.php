<?php

/*
 * Migrasi data V1 (aplikasi inventory lama dutatunggal.com) ke V2. Dipakai `php artisan legacy:migrasi-v1`
 * dan scripts/migrate-v1.sh. Database V1 dimuat di server MySQL yang sama dengan nama tetap `inventory` (pusat, tabel knr_*)
 * dan `inventory_cab` (cabang, tabel dtm_*), sesuai alat legacy:* yang sudah ada.
 *
 * Target cabang & gudang V2 per sumber: isi di .env bila berbeda dari bawaan (bawaan = asumsi alat legacy:* lama: 2/2 dan 3/3).
 * Dua sumber WAJIB ke gudang berbeda (stok diimpor per gudang, bukan ditambahkan).
 */
return [
    'v1' => [
        'sources' => [
            'inventory' => [
                'label' => 'V1 pusat (inventory, knr_*)',
                'cabang_id' => (int) env('LEGACY_V1_PUSAT_CABANG_ID', 2),
                'warehouse_id' => (int) env('LEGACY_V1_PUSAT_GUDANG_ID', 2),
            ],
            'inventory_cab' => [
                'label' => 'V1 cabang (inventory_cab, dtm_*)',
                'cabang_id' => (int) env('LEGACY_V1_CABANG_CABANG_ID', 3),
                'warehouse_id' => (int) env('LEGACY_V1_CABANG_GUDANG_ID', 3),
            ],
        ],
        // Gudang target yang sudah berisi stok V2 ditolak pengecekan awal, kecuali diizinkan eksplisit.
        'allow_filled_warehouse' => (bool) env('LEGACY_V1_IZINKAN_GUDANG_BERISI', false),
        'report_dir' => storage_path('app/migrasi-v1'),
    ],
];
