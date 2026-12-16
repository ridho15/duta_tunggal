<?php
// Salin menjadi diag-sql.config.php SATU folder di atas public_html (mis. /home/<user>/diag-sql.config.php). Jangan di-commit.
return [
    // Token acak min. 32 karakter. Nilai yang sama disimpan Rey di pengaturan environment sesi Claude (host 2belas.com).
    'token' => '8c2732439a22bc76183283ee6ecd19d19c97864411abcb8ee491637068c1fa6d',
    // Sebaiknya user MySQL khusus dengan hak SELECT saja (cPanel > MySQL Databases), diberi akses ke database V1.
    'dsn' => 'mysql:host=localhost;dbname=n1605981_duta_tunggal;charset=utf8mb4',
    'username' => 'n1605981_diag_dutatunggal',
    'password' => 'QO%2T_aDkE~%vQVJ',
    'max_rows' => 1000,
    'timeout_seconds' => 20,
];