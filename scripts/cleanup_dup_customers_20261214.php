<?php

declare(strict_types=1);

/**
 * Penggabungan 4 Pasangan Customer Kredit Kembar (Poin #4 / A.5) via App\Services\CustomerMerger.
 *
 * Pasangan terverifikasi (NIK / HP / alamat identik, blocker = NULL):
 *  - 5633 -> 2928 (GERALD JASON WARTIN, 0 SO/AR)
 *  - 352  -> 5565 (KUMALA SAKTI, 0 SO/AR)
 *  - 683  -> 5566 (SUMBER INDO METAL, 0 SO/AR)
 *  - 2828 -> 5624 (NADIA INGRIDA KANALI, pindah 3 SO + 3 AR + 3 CR ke akun limit 100 jt)
 *
 * Mode default: --dry-run (READ-ONLY).
 */

$basePath = is_file(__DIR__ . '/../vendor/autoload.php') ? dirname(__DIR__) : getcwd();
require $basePath . '/vendor/autoload.php';
$app = require $basePath . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Customer;
use App\Models\CustomerMerge;
use App\Services\CustomerMerger;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$args = array_slice($argv ?? [], 1);
$execute = in_array('--execute', $args, true);
$actorId = 2; // Super Admin

foreach ($args as $arg) {
    if (str_starts_with($arg, '--actor=')) {
        $actorId = (int) substr($arg, strlen('--actor='));
    }
}

$pairs = [
    ['survivor' => 2928, 'merged' => 5633, 'reason' => 'Rapikan duplikat master V1 kode lama GJW ke akun ber-NPWP/NIK sama'],
    ['survivor' => 5565, 'merged' => 352,  'reason' => 'Rapikan duplikat master V1 kode lama K008 ke akun ber-NIK sama'],
    ['survivor' => 5566, 'merged' => 683,  'reason' => 'Rapikan duplikat master V1 kode lama S091 ke akun ber-NIK sama'],
    ['survivor' => 5624, 'merged' => 2828, 'reason' => 'Gabungkan duplikat NIK:3172054408910002 (3 SO 2024 lunas) ke akun utama NIK 3172054408910002 limit 100 jt'],
];

echo str_repeat('=', 86) . "\n";
echo 'RAPIKAN 4 PASANGAN CUSTOMER KREDIT KEMBAR (POIN #4) | MODE: ' . ($execute ? 'EXECUTE (WRITE)' : 'DRY-RUN (READ-ONLY)') . "\n";
echo 'Waktu: ' . date('Y-m-d H:i:s') . ' | DB: ' . DB::connection()->getDatabaseName() . "\n";
echo str_repeat('=', 86) . "\n";

$merger = app(CustomerMerger::class);
$ready = [];
$skipped = [];
$blocked = [];

foreach ($pairs as $p) {
    $surv = Customer::withoutGlobalScopes()->withTrashed()->find($p['survivor']);
    $merg = Customer::withoutGlobalScopes()->withTrashed()->find($p['merged']);

    if (! $surv || ! $merg) {
        $blocked[] = ['pair' => "{$p['merged']}->{$p['survivor']}", 'reason' => 'Customer survivor atau merged tidak ditemukan'];
        continue;
    }

    if ($merg->trashed() && (int) $merg->merged_into === (int) $surv->id) {
        $skipped[] = ['pair' => "{$merg->id}->{$surv->id}", 'reason' => "{$merg->name} sudah tergabung ke #{$surv->id}"];
        continue;
    }

    if ($surv->trashed() || $merg->trashed()) {
        $blocked[] = ['pair' => "{$merg->id}->{$surv->id}", 'reason' => 'Salah satu customer sudah ter-soft-delete tanpa merged_into yang cocok'];
        continue;
    }

    if ($msg = $merger->blocker($surv, $merg)) {
        $blocked[] = ['pair' => "{$merg->id}->{$surv->id}", 'reason' => $msg];
        continue;
    }

    $snapSurv = $merger->snapshot($surv);
    $snapMerg = $merger->snapshot($merg);

    $ready[] = [
        'surv' => $surv,
        'merg' => $merg,
        'reason' => $p['reason'],
        'snap_surv' => $snapSurv,
        'snap_merg' => $snapMerg,
    ];
}

echo "--- RINGKASAN VALIDASI ---\n";
echo sprintf("  READY   : %d pasangan\n", count($ready));
echo sprintf("  SKIPPED : %d pasangan\n", count($skipped));
echo sprintf("  BLOCKED : %d pasangan\n\n", count($blocked));

if ($ready) {
    echo "--- RINCIAN READY ---\n";
    foreach ($ready as $it) {
        $s = $it['surv'];
        $m = $it['merg'];
        $docsM = array_filter($it['snap_merg']['documents'], fn ($c) => $c > 0);
        $docsS = array_filter($it['snap_surv']['documents'], fn ($c) => $c > 0);
        echo sprintf(
            "  [READY] #%d (%s | %s) -> #%d (%s | %s)\n          docs_merged=%s (AR open=%.2f) | docs_survivor=%s (AR open=%.2f)\n",
            $m->id, $m->code, $m->name,
            $s->id, $s->code, $s->name,
            json_encode($docsM), $it['snap_merg']['receivables'],
            json_encode($docsS), $it['snap_surv']['receivables']
        );
    }
    echo "\n";
}

if ($skipped) {
    echo "--- DAFTAR SKIPPED ---\n";
    foreach ($skipped as $s) echo "  [SKIP] {$s['pair']}: {$s['reason']}\n";
    echo "\n";
}
if ($blocked) {
    echo "--- DAFTAR BLOCKED ---\n";
    foreach ($blocked as $b) echo "  [BLOCKED] {$b['pair']}: {$b['reason']}\n";
    echo "\n";
}

if (count($blocked) > 0) {
    echo "PERINGATAN: Ada item BLOCKED.\n";
    exit($execute ? 2 : 0);
}
if (! $execute) {
    echo "[DRY-RUN SELESAI] Tidak ada data yang diubah.\n";
    exit(0);
}
if (count($ready) === 0) {
    echo "[EXECUTE] Tidak ada pasangan READY yang perlu digabungkan.\n";
    exit(0);
}

echo "--- MENJALANKAN PENGGABUNGAN DALAM TRANSAKSI DATABASE ---\n";
Auth::loginUsingId($actorId);

$logs = [];
DB::transaction(function () use ($ready, $merger, &$logs) {
    foreach ($ready as $it) {
        $res = $merger->merge($it['surv'], $it['merg'], $it['reason']);
        $logs[] = $res['log']->id;
        echo sprintf("  [MERGED] #%d -> #%d (log_id=%d, moved=%s)\n",
            $it['merg']->id, $it['surv']->id, $res['log']->id, json_encode(array_filter($res['moved'])));
    }
});

echo sprintf("[OK] Selesai menggabungkan %d pasangan customer (CustomerMerge log IDs: %s).\n", count($logs), implode(', ', $logs));
