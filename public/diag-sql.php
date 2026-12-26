<?php
/**
 * Diagnostik baca-saja untuk server V1 (2belas.com), pembanding data V2. Satu file, tanpa framework, PHP 7.0+.
 *
 * Pasang: upload file ini ke public_html (nama bebas, mis. diag-sql.php) dan buat diag-sql.config.php SATU folder
 * DI ATAS public_html (tidak bisa dibuka dari web). Contoh isi ada di diag-sql.config.example.php.
 * Pakai:  POST https://<domain>/diag-sql.php  header "Authorization: Bearer <token>"  body q=<satu query baca>
 * Tutup akses: hapus file ini atau kosongkan token di config.
 *
 * Pengaman: token min. 32 karakter (hash_equals), satu perintah per permintaan, hanya SELECT/WITH/SHOW/DESCRIBE/EXPLAIN,
 * sesi MySQL READ ONLY (MySQL menolak semua penulisan), batas waktu & baris, kolom rahasia ditolak/disamarkan, log per query.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function diag_out($code, $data)
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

$configFile = dirname(__DIR__) . '/diag-sql.config.php';
//var_dump($configFile);
//die();
if (! is_file($configFile)) {
    diag_out(404, ['message' => 'Tidak ditemukan.']);
}
$cfg = require $configFile;
$token = isset($cfg['token']) ? (string) $cfg['token'] : '';
if (strlen($token) < 32) {
    diag_out(404, ['message' => 'Tidak ditemukan.']);
}

$auth = '';
if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
    $auth = $_SERVER['HTTP_AUTHORIZATION'];
} elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
    $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
} elseif (function_exists('apache_request_headers')) {
    foreach (apache_request_headers() as $k => $v) {
        if (strtolower($k) === 'authorization') {
            $auth = $v;
        }
    }
}
$given = preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m) ? trim($m[1]) : '';
if ($given === '' || ! hash_equals($token, $given)) {
    diag_out(401, ['message' => 'Token diagnostik salah atau tidak dikirim. Bila token benar, hosting mungkin membuang header Authorization: lihat README.']);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    diag_out(405, ['message' => 'Gunakan POST dengan field q.']);
}

$sql = isset($_POST['q']) ? (string) $_POST['q'] : '';
if ($sql === '') {
    $json = json_decode((string) file_get_contents('php://input'), true);
    $sql = is_array($json) && isset($json['q']) ? (string) $json['q'] : '';
}
$sql = rtrim(trim($sql), "; \t\n\r");
if ($sql === '' || strlen($sql) > 20000) {
    diag_out(422, ['message' => 'Field q wajib diisi (maks. 20.000 karakter).']);
}

$secret = '/(password|passwd|pass_word|remember_token|two_factor_\w*|api_token|access_token|refresh_token|secret)/i';
$code = preg_replace("/'(?:[^'\\\\]|\\\\.)*'|\"(?:[^\"\\\\]|\\\\.)*\"/s", "''", $sql);
$code = preg_replace('/--[^\n]*|#[^\n]*|\/\*.*?\*\//s', ' ', (string) $code);
if (strpos((string) $code, ';') !== false) {
    diag_out(422, ['message' => 'Hanya satu perintah per permintaan.']);
}
if (! preg_match('/^\s*\(?\s*(select|with|show|describe|desc|explain)\b/i', (string) $code)) {
    diag_out(422, ['message' => 'Hanya query baca: SELECT, WITH, SHOW, DESCRIBE, EXPLAIN.']);
}
if (preg_match('/\b(into\s+(outfile|dumpfile|@)|load_file|sleep|benchmark|get_lock|release_lock|is_used_lock|for\s+update|lock\s+in\s+share\s+mode|insert|update|delete|replace\s+into|drop|alter|create|truncate|grant|revoke|rename|call|handler|load\s+data|set\s+@)\b/i', (string) $code, $m)) {
    diag_out(422, ['message' => 'Perintah "' . strtoupper(trim($m[1])) . '" tidak diizinkan (hanya baca).']);
}
if (! preg_match('/^\s*\(?\s*(show|describe|desc|explain)\b/i', (string) $code) && preg_match('/\\b(?:(?:from|join)\\s+`?(?:\\w+`?\\.`?)?(\\w*user\\w*|sessions?|password_reset\\w*|personal_access_tokens|oauth_\\w+|cache\\w*)|,\\s*`?(users?|sessions|password_reset_tokens|personal_access_tokens))`?\\b/i', (string) $code, $m)) {
    // Alias UNION/subquery bisa mengganti nama kolom rahasia, jadi tabel berisi kredensial ditolak utuh (audit 24 Des 2026).
    diag_out(422, ['message' => 'Tabel "' . ($m[1] ?: ($m[2] ?? '')) . '" berisi data login dan tidak boleh dibaca lewat diagnostik.']);
}
if (preg_match($secret, $sql, $m)) {
    diag_out(422, ['message' => 'Kolom rahasia "' . $m[1] . '" tidak boleh dibaca.']);
}

$maxRows = isset($cfg['max_rows']) ? (int) $cfg['max_rows'] : 1000;
$timeout = isset($cfg['timeout_seconds']) ? (int) $cfg['timeout_seconds'] : 20;
$started = microtime(true);
try {
    $pdo = new PDO($cfg['dsn'], $cfg['username'], $cfg['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
    ]);
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    foreach (['SET SESSION max_execution_time = ' . ($timeout * 1000), 'SET SESSION max_statement_time = ' . $timeout] as $limit) {
        try {
            $pdo->exec($limit);
        } catch (Exception $e) {
        }
    }
    $stmt = $pdo->query($sql);
    $rows = [];
    $truncated = false;
    while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
        if (count($rows) >= $maxRows) {
            $truncated = true;
            break;
        }
        foreach ($row as $col => $val) {
            if (preg_match($secret, (string) $col)) {
                $row[$col] = $val === null ? null : '***';
            }
        }
        $rows[] = $row;
    }
    $stmt->closeCursor();
} catch (Exception $e) {
    diag_out(422, ['message' => 'Query gagal: ' . preg_replace('/[\w.+-]+@[\w-]+\.[\w.]+/', '[email]', $e->getMessage())]);
}

$log = isset($cfg['log_file']) ? $cfg['log_file'] : dirname(__DIR__) . '/diag-sql.log';
@file_put_contents($log, date('c') . ' ' . (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '-') . ' ' . count($rows) . ' ' . str_replace(["\n", "\r"], ' ', substr($sql, 0, 2000)) . "\n", FILE_APPEND);

diag_out(200, [
    'server' => 'v1',
    'waktu_server' => date('Y-m-d H:i:s'),
    'baris' => count($rows),
    'terpotong' => $truncated,
    'maks_baris' => $maxRows,
    'detik' => round(microtime(true) - $started, 3),
    'data' => $rows,
]);
