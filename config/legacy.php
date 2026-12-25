<?php

/*
 * Migrasi data V1 (aplikasi inventory lama dutatunggal.com) ke V2. Dipakai `php artisan legacy:migrasi-v1`
 * dan scripts/migrate-v1.sh. Database V1 dimuat di server MySQL yang sama dengan nama tetap `inventory` (pusat, tabel knr_*)
 * dan `inventory_cab` (cabang, tabel dtm_*), sesuai alat legacy:* yang sudah ada.
 *
 * Target cabang & gudang V2 diambil dari V1 sendiri (LegacyV1TargetResolver): setiap toko V1 yang dipakai data → cabang V2 berkode/bernama
 * sama (dibuat bila belum ada), tempat toko → gudang V2 toko itu, gudang V1 → gudang V2 sendiri di cabang toko pemiliknya. Variabel
 * *_CABANG_ID/_GUDANG_ID di bawah HANYA menimpa target toko sumber yang memakai satu toko (kosong = ikut V1). Dua sumber/tempat tidak
 * boleh ke gudang yang sama (stok diimpor per gudang, bukan ditambahkan).
 */
return [
    'v1' => [
        // Prefiks nomor dokumen hasil migrasi agar tidak menampilkan kata "LEGACY" kepada pengguna.
        'doc_prefix' => env('LEGACY_V1_DOC_PREFIX', 'NPL-'),
        'archive_table' => 'transaction_archives',
        'sources' => [
            'inventory' => [
                'label' => 'V1 pusat (inventory, knr_*)',
                'database' => env('LEGACY_V1_PUSAT_DB', 'inventory'),
                'prefix' => 'knr',
                'doc_tag' => 'INV',
                'cabang_id' => (int) env('LEGACY_V1_PUSAT_CABANG_ID') ?: null,
                'warehouse_id' => (int) env('LEGACY_V1_PUSAT_GUDANG_ID') ?: null,
            ],
            'inventory_cab' => [
                'label' => 'V1 cabang (inventory_cab, dtm_*)',
                'database' => env('LEGACY_V1_CABANG_DB', 'inventory_cab'),
                'prefix' => 'dtm',
                'doc_tag' => 'CAB',
                'cabang_id' => (int) env('LEGACY_V1_CABANG_CABANG_ID') ?: null,
                'warehouse_id' => (int) env('LEGACY_V1_CABANG_GUDANG_ID') ?: null,
            ],
            'duabelas' => [
                'label' => 'V1 PT Duta Tunggal (duabelas, dtm_*)',
                'database' => env('LEGACY_V1_DUABELAS_DB', 'duabelas'),
                'prefix' => 'dtm',
                'doc_tag' => 'DUA',
                'cabang_id' => (int) env('LEGACY_V1_DUABELAS_CABANG_ID') ?: null,
                'warehouse_id' => (int) env('LEGACY_V1_DUABELAS_GUDANG_ID') ?: null,
            ],
            'medalin' => [
                'label' => 'Starmed / Medalin V1 (starmed_v1, stm_*)',
                'database' => env('LEGACY_V1_MEDALIN_DB', 'starmed_v1'),
                'prefix' => 'stm',
                'doc_tag' => 'MDL',
                'cabang_id' => (int) env('LEGACY_V1_MEDALIN_CABANG_ID') ?: null,
                'warehouse_id' => (int) env('LEGACY_V1_MEDALIN_GUDANG_ID') ?: null,
            ],
            'nepelindo' => [
                'label' => 'Nepelindo Cabang V1 aktif (nepelindo_v1, dtm_* + bak_*)',
                'database' => env('LEGACY_V1_NEPELINDO_DB', 'nepelindo_v1'),
                'prefix' => 'dtm',
                'doc_tag' => 'NPL',
                'cabang_id' => (int) env('LEGACY_V1_NEPELINDO_CABANG_ID') ?: null,
                'warehouse_id' => (int) env('LEGACY_V1_NEPELINDO_GUDANG_ID') ?: null,
            ],
            'nepelindo_old' => [
                'label' => 'Nepelindo V1 awal arsip-saja (nepelindo_old_v1, knr_*)',
                'database' => env('LEGACY_V1_NEPELINDO_OLD_DB', 'nepelindo_old_v1'),
                'prefix' => 'knr',
                'doc_tag' => 'NPO',
                'cabang_id' => null,
                'warehouse_id' => null,
            ],
        ],
        // Pemilik gudang V1 yang tidak tercatat (knr_warehouses tanpa store_id) bila data tidak memastikannya:
        // "inventory:warehouse#3=store#1,inventory_cab:warehouse#2=store#4".
        'warehouse_store' => env('LEGACY_V1_GUDANG_TOKO', ''),
        // Gudang target yang sudah berisi stok V2 ditolak pengecekan awal, kecuali diizinkan eksplisit.
        'allow_filled_warehouse' => (bool) env('LEGACY_V1_IZINKAN_GUDANG_BERISI', false),
        'report_dir' => storage_path('app/migrasi-v1'),
    ],
];
