<?php

/*
| Operasional (observability, keamanan, backup). Semua opsional: tanpa isian .env perilaku aplikasi tidak berubah.
*/

return [
    // GET /api/ops/health dengan header "Authorization: Bearer <token>". Kosong = endpoint mati (404).
    'health_token' => env('HEALTH_TOKEN'),

    // File status yang ditulis ops/backup/backup.sh (BACKUP_ROOT/LAST_SUCCESS) dan verify-restore.sh (LAST_DR_TEST).
    'backup_status_file' => env('BACKUP_STATUS_FILE'),
    'dr_test_status_file' => env('DR_TEST_STATUS_FILE'),
    'backup_max_age_hours' => (int) env('BACKUP_MAX_AGE_HOURS', 26),
    'dr_test_max_age_days' => (int) env('DR_TEST_MAX_AGE_DAYS', 35),

    // Ambang peringatan
    'disk_min_free_percent' => (int) env('DISK_MIN_FREE_PERCENT', 10),
    'scheduler_max_age_minutes' => (int) env('SCHEDULER_MAX_AGE_MINUTES', 5),

    // Header keamanan HTTP. HSTS hanya dinyalakan bila seluruh situs sudah HTTPS (sulit dibatalkan di browser).
    'security_headers' => (bool) env('SECURITY_HEADERS', true),
    'hsts' => (bool) env('SECURITY_HSTS', false),
    'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),

    // Pemindai unggahan (ops:security-check). ClamAV dipakai bila clamscan terpasang dan diaktifkan.
    'clamav' => (bool) env('OPS_CLAMAV', false),
    'scan_paths' => ['storage/app/public', 'public'],
];
