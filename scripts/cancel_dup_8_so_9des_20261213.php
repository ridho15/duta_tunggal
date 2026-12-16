<?php

declare(strict_types=1);

/**
 * Pembatalan 8 SO Duplikat 9 Des 2026 (SO-00130, SO-00157..SO-00163) beserta DO, SJ, Faktur, AR/Ageing, GL, dan pengembalian stok fisik.
 *
 * Pasangan asli V1 tanggal 7 Des 2026 (LEGACY-SO-DUA-00056237..56263 / LEGACY-INV-SO-duabelas-56237..56263) TETAP DIPERTAHANKAN.
 * Mode default: --dry-run (READ-ONLY). Gunakan --execute hanya setelah backup DB terbaru & verifikasi dry-run.
 */

$basePath = is_file(__DIR__ . '/../vendor/autoload.php') ? dirname(__DIR__) : getcwd();
require $basePath . '/vendor/autoload.php';
$app = require $basePath . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AccountReceivable;
use App\Models\AgeingSchedule;
use App\Models\DeliveryOrder;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SaleOrder;
use App\Models\StockReservation;
use App\Models\SuratJalan;
use App\Models\User;
use App\Services\DeliveryOrderService;
use App\Services\DeliveryShipments;
use App\Services\SalesInvoiceCancellation;
use App\Services\SalesOrderService;
use App\Services\SuratJalanService;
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

$cabangId = 2;
$targets = [
    ['so' => 'SO-00130', 'inv' => 'INV-20261213-0051', 'legacy_inv' => 'LEGACY-INV-SO-duabelas-56253'],
    ['so' => 'SO-00157', 'inv' => 'INV-20261213-0048', 'legacy_inv' => 'LEGACY-INV-SO-duabelas-56237'],
    ['so' => 'SO-00158', 'inv' => 'INV-20261213-0047', 'legacy_inv' => 'LEGACY-INV-SO-duabelas-56263'],
    ['so' => 'SO-00159', 'inv' => 'INV-20261213-0046', 'legacy_inv' => 'LEGACY-INV-SO-duabelas-56262'],
    ['so' => 'SO-00160', 'inv' => 'INV-20261213-0045', 'legacy_inv' => 'LEGACY-INV-SO-duabelas-56258'],
    ['so' => 'SO-00161', 'inv' => 'INV-20261213-0044', 'legacy_inv' => 'LEGACY-INV-SO-duabelas-56256'],
    ['so' => 'SO-00162', 'inv' => 'INV-20261213-0042', 'legacy_inv' => 'LEGACY-INV-SO-duabelas-56251'],
    ['so' => 'SO-00163', 'inv' => 'INV-20261213-0041', 'legacy_inv' => 'LEGACY-INV-SO-duabelas-56249'],
];

$rp = fn (float|int|string|null $n): string => number_format((float) ($n ?? 0), 2, ',', '.');

echo str_repeat('=', 86) . "\n";
echo 'PEMBATALAN 8 SO GANDA 9 DES (SO-00130, SO-00157..00163) | MODE: ' . ($execute ? 'EXECUTE (WRITE)' : 'DRY-RUN (READ-ONLY)') . "\n";
echo 'Waktu: ' . date('Y-m-d H:i:s') . ' | DB: ' . DB::connection()->getDatabaseName() . "\n";
echo str_repeat('=', 86) . "\n";

/** @var User|null $actor */
$actor = User::find($actorId);
if (! $actor || ! SalesInvoiceCancellation::mayCancel($actor)) {
    fwrite(STDERR, "FATAL: Actor ID {$actorId} tidak ditemukan atau tidak memiliki hak pembatalan faktur.\n");
    exit(1);
}
echo "Actor : [{$actor->id}] {$actor->name} ({$actor->email})\n\n";

$invCancellation = app(SalesInvoiceCancellation::class);
$sjService = app(SuratJalanService::class);
$doService = app(DeliveryOrderService::class);
$soService = app(SalesOrderService::class);
$shipments = app(DeliveryShipments::class);

$ready = [];
$skipped = [];
$blocked = [];

foreach ($targets as $t) {
    $so = SaleOrder::withoutGlobalScopes()->where('so_number', $t['so'])->first();
    $inv = Invoice::withoutGlobalScopes()->where('invoice_number', $t['inv'])->first();
    $legInv = Invoice::withoutGlobalScopes()->where('invoice_number', $t['legacy_inv'])->first();

    if (! $so || ! $inv) {
        $blocked[] = ['target' => $t['so'], 'reason' => 'SO atau Invoice target tidak ditemukan'];
        continue;
    }
    if (! $legInv || in_array(strtolower((string) $legInv->status), ['cancelled', 'canceled'], true)) {
        $blocked[] = ['target' => $t['so'], 'reason' => "Pasangan asli {$t['legacy_inv']} tidak aktif/tidak ditemukan"];
        continue;
    }
    if ((int) $inv->sale_order_id !== (int) $so->id) {
        $blocked[] = ['target' => $t['so'], 'reason' => "{$t['inv']} bukan milik {$t['so']}"];
        continue;
    }

    $dos = $so->deliveryOrder()->get();
    $sjs = SuratJalan::withoutGlobalScopes()
        ->whereIn('id', function ($q) use ($dos) {
            $q->select('surat_jalan_id')
                ->from('surat_jalan_delivery_orders')
                ->whereIn('delivery_order_id', $dos->pluck('id')->all())
                ->whereNull('deleted_at');
        })->get();

    // Idempotensi: jika semua dokumen pada paket ini sudah dibatalkan/ditutup
    $allDone = $so->status === 'canceled'
        && strtolower((string) $inv->status) === Invoice::STATUS_CANCELLED
        && $dos->every(fn (DeliveryOrder $d) => $d->status === 'closed')
        && $sjs->every(fn (SuratJalan $s) => $s->isCancelled());

    if ($allDone) {
        $skipped[] = ['target' => $t['so'], 'reason' => "{$t['so']} + {$t['inv']} + DO/SJ sudah dibatalkan"];
        continue;
    }

    if ((int) $so->cabang_id !== $cabangId || (int) $inv->cabang_id !== $cabangId) {
        $blocked[] = ['target' => $t['so'], 'reason' => "Cabang tidak sesuai ({$so->cabang_id}/{$inv->cabang_id})"];
        continue;
    }

    if ($blockerMsg = $invCancellation->blocker($inv)) {
        $blocked[] = ['target' => $t['so'], 'reason' => "Blocker {$t['inv']}: {$blockerMsg}"];
        continue;
    }

    foreach ($dos as $do) {
        if (! in_array($do->status, ['received', 'sent'], true)) {
            $blocked[] = ['target' => $t['so'], 'reason' => "DO {$do->do_number} berstatus {$do->status} (bukan received/sent)"];
            continue 2;
        }
        $extSo = DB::table('delivery_sales_orders')
            ->whereNull('deleted_at')
            ->where('delivery_order_id', $do->id)
            ->where('sales_order_id', '!=', $so->id)
            ->count();
        if ($extSo > 0) {
            $blocked[] = ['target' => $t['so'], 'reason' => "DO {$do->do_number} terhubung ke SO lain"];
            continue 2;
        }
    }

    foreach ($sjs as $sj) {
        $schedules = $sj->blockingDeliverySchedules();
        if ($schedules->isNotEmpty()) {
            $blocked[] = ['target' => $t['so'], 'reason' => "SJ {$sj->sj_number} masih punya DeliverySchedule aktif"];
            continue 2;
        }
        $extDo = DB::table('surat_jalan_delivery_orders')
            ->whereNull('deleted_at')
            ->where('surat_jalan_id', $sj->id)
            ->whereNotIn('delivery_order_id', $dos->pluck('id')->all())
            ->count();
        if ($extDo > 0) {
            $blocked[] = ['target' => $t['so'], 'reason' => "SJ {$sj->sj_number} terhubung ke DO di luar {$t['so']}"];
            continue 2;
        }
    }

    $stockReturns = [];
    foreach ($dos as $do) {
        foreach ($shipments->sources($do) as $src) {
            $net = DeliveryShipments::netShipped($src['item'], $src['warehouse_id'], $src['rak_id']);
            if ($net > 0) {
                $key = $src['item']->product_id . '|' . $src['warehouse_id'];
                $stockReturns[$key] = ($stockReturns[$key] ?? 0.0) + $net;
            }
        }
    }

    $ready[] = [
        'so' => $so,
        'inv' => $inv,
        'leg_inv' => $legInv,
        'dos' => $dos,
        'sjs' => $sjs,
        'stock_returns' => $stockReturns,
        'reason' => "Pembatalan duplikat 9 Des (asli tercatat di {$t['legacy_inv']} tgl 7 Des 2026)",
    ];
}

// Hitung agregat pembalikan stok & nilai
$aggReturnByProdWh = [];
$totalInvValue = 0.0;
$totalQtyReturn = 0.0;
foreach ($ready as $item) {
    $totalInvValue += (float) $item['inv']->total;
    foreach ($item['stock_returns'] as $key => $qty) {
        $aggReturnByProdWh[$key] = ($aggReturnByProdWh[$key] ?? 0.0) + $qty;
        $totalQtyReturn += $qty;
    }
}

echo "--- RINGKASAN VALIDASI ---\n";
echo sprintf("  READY   : %d SO | Total Invoice/AR dihapus: Rp %s | Total qty dikembalikan ke gudang: %s\n", count($ready), $rp($totalInvValue), number_format($totalQtyReturn, 0, ',', '.'));
echo sprintf("  SKIPPED : %d SO\n", count($skipped));
echo sprintf("  BLOCKED : %d SO\n\n", count($blocked));

if ($ready) {
    echo "--- RINCIAN READY ---\n";
    foreach ($ready as $item) {
        $doNums = $item['dos']->pluck('do_number')->implode(', ');
        $sjNums = $item['sjs']->pluck('sj_number')->implode(', ');
        $qty = array_sum($item['stock_returns']);
        echo sprintf(
            "  [READY] %s | %s (Rp %13s) | SJ=[%s] | DO=[%s] | return_qty=%s | keep=%s\n",
            $item['so']->so_number,
            $item['inv']->invoice_number,
            $rp($item['inv']->total),
            $sjNums,
            $doNums,
            number_format($qty, 0, ',', '.'),
            $item['leg_inv']->invoice_number
        );
    }
    echo "\n--- RENCANA PENGEMBALIAN STOK PER SKU & GUDANG (" . count($aggReturnByProdWh) . " BARIS) ---\n";
    foreach ($aggReturnByProdWh as $key => $qty) {
        [$pid, $wid] = array_map('intval', explode('|', $key));
        $info = DB::selectOne("SELECT p.sku, w.kode AS gudang, COALESCE(ist.qty_available,0) AS avail, COALESCE(ist.qty_reserved,0) AS res FROM products p CROSS JOIN warehouses w LEFT JOIN inventory_stocks ist ON ist.product_id=p.id AND ist.warehouse_id=w.id AND ist.deleted_at IS NULL WHERE p.id=? AND w.id=?", [$pid, $wid]);
        echo sprintf("  %-12s | %-10s | avail=%5s -> %-5s (+%s) | res=%s\n", $info->sku, $info->gudang, $info->avail, (float) $info->avail + $qty, $qty, $info->res);
    }
    echo "\n";
}

if ($skipped) {
    echo "--- DAFTAR SKIPPED ---\n";
    foreach ($skipped as $s) {
        echo "  [SKIP] {$s['target']}: {$s['reason']}\n";
    }
    echo "\n";
}
if ($blocked) {
    echo "--- DAFTAR BLOCKED ---\n";
    foreach ($blocked as $b) {
        echo "  [BLOCKED] {$b['target']}: {$b['reason']}\n";
    }
    echo "\n";
}

if (count($blocked) > 0) {
    echo "PERINGATAN: Ada item BLOCKED. Eksekusi dibatalkan.\n";
    exit($execute ? 2 : 0);
}
if (! $execute) {
    echo "[DRY-RUN SELESAI] Tidak ada data yang diubah.\n";
    exit(0);
}
if (count($ready) === 0) {
    echo "[EXECUTE] Tidak ada SO yang perlu dibatalkan.\n";
    exit(0);
}

// Snapshot stok sebelum transaksi untuk verifikasi pasca-pembatalan
$stockBefore = [];
foreach ($aggReturnByProdWh as $key => $qty) {
    [$pid, $wid] = array_map('intval', explode('|', $key));
    $row = DB::selectOne('SELECT COALESCE(SUM(qty_available),0) AS avail, COALESCE(SUM(qty_reserved),0) AS res FROM inventory_stocks WHERE deleted_at IS NULL AND product_id=? AND warehouse_id=?', [$pid, $wid]);
    $stockBefore[$key] = ['avail' => (float) $row->avail, 'res' => (float) $row->res];
}

echo "--- MENJALANKAN PEMBATALAN DALAM TRANSAKSI DATABASE ---\n";
Auth::loginUsingId($actorId);

$invIdsAll = [];
$doIdsAll = [];
$sjIdsAll = [];
$soIdsAll = [];

DB::transaction(function () use (
    $ready, $actor, $actorId, $cabangId, $aggReturnByProdWh, $stockBefore,
    $invCancellation, $sjService, $doService, $soService,
    &$invIdsAll, &$doIdsAll, &$sjIdsAll, &$soIdsAll
) {
    foreach ($ready as $item) {
        $reason = $item['reason'];
        /** @var Invoice $inv */
        $inv = $item['inv'];
        /** @var SaleOrder $so */
        $so = $item['so'];

        $arIds = AccountReceivable::where('invoice_id', $inv->id)->pluck('id')->all();

        // 1. Batalkan Invoice (jurnal VOID penjualan/PPN/HPP/piutang + zero & soft-delete AR + status cancelled)
        $invCancellation->cancel($inv, $reason, $actor);

        // Hapus AgeingSchedule piutang yang baru dibatalkan agar tidak tersisa
        if ($arIds) {
            AgeingSchedule::where('from_model_type', AccountReceivable::class)
                ->whereIn('from_model_id', $arIds)
                ->get()
                ->each->delete();
        }

        // 2. Batalkan Surat Jalan (mengembalikan stok fisik adjustment_in, membalik jurnal DO Dr 1140.10/Cr 1140.20, status DO -> confirmed, SJ -> cancelled)
        foreach ($item['sjs'] as $sj) {
            $sjService->cancel($sj->fresh(), $reason, $actorId);
            $sjIdsAll[] = $sj->id;
        }

        // 3. Tutup DO & lepas reservasi stok sementara dari langkah 2
        foreach ($item['dos'] as $do) {
            $doService->cancelUnshipped($do->fresh(), $reason);
            $doIdsAll[] = $do->id;
        }

        // 4. Batalkan SaleOrder & catat alasan pada notes
        $soFresh = $so->fresh();
        $soService->cancel($soFresh);
        $newNotes = trim(($soFresh->notes ? $soFresh->notes . "\n" : '') . '[BATAL DUPLIKAT 7 DES]: ' . $reason);
        $soFresh->forceFill(['notes' => $newNotes])->saveQuietly();

        $invIdsAll[] = $inv->id;
        $soIdsAll[] = $so->id;
    }

    // Validasi ketat 4 lapis di dalam transaksi (gagal = rollback otomatis)
    $invPh = implode(',', array_fill(0, count($invIdsAll), '?'));
    $doPh = implode(',', array_fill(0, count($doIdsAll), '?'));
    $sjPh = implode(',', array_fill(0, count($sjIdsAll), '?'));
    $soPh = implode(',', array_fill(0, count($soIdsAll), '?'));

    // Lapis 1: Invoice, AR, Ageing
    $openInv = (int) DB::selectOne("SELECT COUNT(*) AS c FROM invoices WHERE deleted_at IS NULL AND id IN ({$invPh}) AND status != 'cancelled'", $invIdsAll)->c;
    $openAr = (int) DB::selectOne("SELECT COUNT(*) AS c FROM account_receivables WHERE deleted_at IS NULL AND invoice_id IN ({$invPh})", $invIdsAll)->c;
    if ($openInv !== 0 || $openAr !== 0) {
        throw new \RuntimeException("Validasi Invoice/AR gagal: openInv={$openInv}, openAr={$openAr}");
    }

    // Lapis 2: SJ, DO, StockReservation, SO
    $openSj = (int) DB::selectOne("SELECT COUNT(*) AS c FROM surat_jalans WHERE deleted_at IS NULL AND id IN ({$sjPh}) AND status != 2", $sjIdsAll)->c;
    $openDo = (int) DB::selectOne("SELECT COUNT(*) AS c FROM delivery_orders WHERE deleted_at IS NULL AND id IN ({$doPh}) AND status != 'closed'", $doIdsAll)->c;
    $openSo = (int) DB::selectOne("SELECT COUNT(*) AS c FROM sale_orders WHERE deleted_at IS NULL AND id IN ({$soPh}) AND status != 'canceled'", $soIdsAll)->c;
    $remRes = (int) DB::selectOne("SELECT COUNT(*) AS c FROM stock_reservations WHERE sale_order_id IN ({$soPh}) OR delivery_order_id IN ({$doPh})", array_merge($soIdsAll, $doIdsAll))->c;
    if ($openSj !== 0 || $openDo !== 0 || $openSo !== 0 || $remRes !== 0) {
        throw new \RuntimeException("Validasi SJ/DO/SO gagal: openSj={$openSj}, openDo={$openDo}, openSo={$openSo}, remRes={$remRes}");
    }

    // Lapis 3: Stok fisik kembali persis + qty_reserved tetap
    foreach ($aggReturnByProdWh as $key => $expectedAdd) {
        [$pid, $wid] = array_map('intval', explode('|', $key));
        $after = DB::selectOne('SELECT COALESCE(SUM(qty_available),0) AS avail, COALESCE(SUM(qty_reserved),0) AS res FROM inventory_stocks WHERE deleted_at IS NULL AND product_id=? AND warehouse_id=?', [$pid, $wid]);
        $expAvail = $stockBefore[$key]['avail'] + $expectedAdd;
        if (abs((float) $after->avail - $expAvail) > 0.001 || abs((float) $after->res - $stockBefore[$key]['res']) > 0.001) {
            throw new \RuntimeException("Validasi stok gagal untuk {$key}: avail={$after->avail} (exp={$expAvail}), res={$after->res} (exp={$stockBefore[$key]['res']})");
        }
    }

    // Lapis 4: Saldo GL bersih per akun untuk 8 Invoice & 10 DO harus 0,00 dan cabang_id=2
    $netInvCoas = DB::select("SELECT coa_id, ROUND(SUM(debit) - SUM(credit), 2) AS net, SUM(CASE WHEN cabang_id != ? OR cabang_id IS NULL THEN 1 ELSE 0 END) AS bad_cab FROM journal_entries WHERE deleted_at IS NULL AND source_type = ? AND source_id IN ({$invPh}) GROUP BY coa_id HAVING ABS(net) > 0.01 OR bad_cab > 0", array_merge([$cabangId, Invoice::class], $invIdsAll));
    $netDoCoas = DB::select("SELECT coa_id, ROUND(SUM(debit) - SUM(credit), 2) AS net, SUM(CASE WHEN cabang_id != ? OR cabang_id IS NULL THEN 1 ELSE 0 END) AS bad_cab FROM journal_entries WHERE deleted_at IS NULL AND source_type = ? AND source_id IN ({$doPh}) GROUP BY coa_id HAVING ABS(net) > 0.01 OR bad_cab > 0", array_merge([$cabangId, DeliveryOrder::class], $doIdsAll));
    if (! empty($netInvCoas) || ! empty($netDoCoas)) {
        throw new \RuntimeException('Validasi GL net=0 gagal: inv=' . json_encode($netInvCoas) . ' do=' . json_encode($netDoCoas));
    }

    $glBal = DB::selectOne('SELECT COALESCE(SUM(debit)-SUM(credit),0) AS diff FROM journal_entries WHERE deleted_at IS NULL AND cabang_id = ?', [$cabangId]);
    if (abs((float) $glBal->diff) > 0.01) {
        throw new \RuntimeException("Validasi GL keseluruhan cabang_id={$cabangId} tidak seimbang: diff={$glBal->diff}");
    }
});

echo sprintf("[OK] Selesai membatalkan %d SO ganda, %d SJ, %d DO, dan %d Invoice (Rp %s).\n", count($soIdsAll), count($sjIdsAll), count($doIdsAll), count($invIdsAll), $rp($totalInvValue));
echo "     Seluruh net GL Invoice & DO = Rp 0,00 dan seluruh stok fisik telah kembali ke gudang.\n";
