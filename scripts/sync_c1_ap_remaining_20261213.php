<?php

declare(strict_types=1);

/**
 * Sinkronisasi Sisa Bagian C.1 — 37 Pembayaran Hutang V1 (SAANIOLC01, pp#10196..10232, Rp 409.622.342,00) ke V2 Production.
 *
 * Melanjutkan 9 pembayaran C.1 yang sudah masuk (VP-202612-0001..0009, pp#10187..10195 = Rp 426.839.000,00).
 * Mode default: --dry-run (READ-ONLY). Gunakan --execute hanya setelah backup & review hasil dry-run.
 * Opsi tanggal: --date-source=payment_date (default: tgl V1 14/16/18 Des) | --date-source=lunas_date (2026-12-12)
 */

$basePath = is_file(__DIR__ . '/../vendor/autoload.php') ? dirname(__DIR__) : getcwd();
require $basePath . '/vendor/autoload.php';
$app = require $basePath . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\VendorPayment;
use App\Models\VendorPaymentDetail;
use App\Observers\VendorPaymentObserver;
use App\Services\LedgerPostingService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$args = array_slice($argv ?? [], 1);
$execute = in_array('--execute', $args, true);
$dateSource = 'payment_date';
$actorId = 2;

foreach ($args as $arg) {
    if (str_starts_with($arg, '--date-source=')) {
        $val = substr($arg, strlen('--date-source='));
        if (! in_array($val, ['payment_date', 'lunas_date'], true)) {
            fwrite(STDERR, "Option --date-source harus 'payment_date' atau 'lunas_date'.\n");
            exit(1);
        }
        $dateSource = $val;
    } elseif (str_starts_with($arg, '--actor=')) {
        $actorId = (int) substr($arg, strlen('--actor='));
    }
}

$cabangId = 2; // DUTA - PT DUTA TUNGGAL
$bankCoaCode = '1112.01.01'; // BANK BCA - OPERASIONAL (id=253)

// 37 pembayaran hutang V1 (SAANIOLC01, Debit BCA) hasil query langsung dari u421339084_duabelas (pp#10196..10232)
$items = [
    ['pp_id' => 10196, 'po_id' => 11782, 'po_no' => 'PO20261027-IXBB', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 12981198.00],
    ['pp_id' => 10197, 'po_id' => 11777, 'po_no' => 'PO20261026-0OQ0', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 749000.00],
    ['pp_id' => 10198, 'po_id' => 11757, 'po_no' => 'PO20261021-Q659', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 1100000.00],
    ['pp_id' => 10199, 'po_id' => 11717, 'po_no' => 'PO20261007-9JNF', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 2650000.00],
    ['pp_id' => 10200, 'po_id' => 11701, 'po_no' => 'PO20261001-GALP', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 27110640.00],
    ['pp_id' => 10201, 'po_id' => 11800, 'po_no' => 'PO20261102-YPZ9', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 1798200.00],
    ['pp_id' => 10202, 'po_id' => 11864, 'po_no' => 'PO20261124-TFCA', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 23976000.00],
    ['pp_id' => 10203, 'po_id' => 11700, 'po_no' => 'PO20261001-2A53', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 3196800.00],
    ['pp_id' => 10204, 'po_id' => 11735, 'po_no' => 'PO20261012-SET3', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 3196800.00],
    ['pp_id' => 10205, 'po_id' => 11807, 'po_no' => 'PO20261106-QRB8', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 1240575.00],
    ['pp_id' => 10206, 'po_id' => 11793, 'po_no' => 'PO20261030-3A74', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 2843021.00],
    ['pp_id' => 10207, 'po_id' => 11791, 'po_no' => 'PO20261029-529O', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 1591962.00],
    ['pp_id' => 10208, 'po_id' => 11778, 'po_no' => 'PO20261027-P7DC', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 8099270.00],
    ['pp_id' => 10209, 'po_id' => 11814, 'po_no' => 'PO20261107-JLBX', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 5052720.00],
    ['pp_id' => 10210, 'po_id' => 11734, 'po_no' => 'PO20261012-3Y2V', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 476875.00],
    ['pp_id' => 10211, 'po_id' => 11792, 'po_no' => 'PO20261029-72AL', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 3181778.00],
    ['pp_id' => 10212, 'po_id' => 11797, 'po_no' => 'PO20261031-11IU', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 35332.00],
    ['pp_id' => 10213, 'po_id' => 11786, 'po_no' => 'PO20261028-70IV', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 70664.00],
    ['pp_id' => 10214, 'po_id' => 11789, 'po_no' => 'PO20261028-QB8Z', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 1460000.00],
    ['pp_id' => 10215, 'po_id' => 11790, 'po_no' => 'PO20261028-DNV7', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 416100.00],
    ['pp_id' => 10216, 'po_id' => 11783, 'po_no' => 'PO20261027-C5MM', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 843436.00],
    ['pp_id' => 10217, 'po_id' => 11784, 'po_no' => 'PO20261027-TG65', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 205276.00],
    ['pp_id' => 10218, 'po_id' => 11766, 'po_no' => 'PO20261021-BV98', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 102638.00],
    ['pp_id' => 10219, 'po_id' => 11772, 'po_no' => 'PO20261023-A4GB', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 44921.00],
    ['pp_id' => 10220, 'po_id' => 11749, 'po_no' => 'PO20261019-6YMU', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 6304300.00],
    ['pp_id' => 10221, 'po_id' => 11818, 'po_no' => 'PO20261109-8FL1', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 2016000.00],
    ['pp_id' => 10222, 'po_id' => 11776, 'po_no' => 'PO20261026-EAUO', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 630500.00],
    ['pp_id' => 10223, 'po_id' => 11775, 'po_no' => 'PO20261026-TA2Q', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 7489260.00],
    ['pp_id' => 10224, 'po_id' => 11773, 'po_no' => 'PO20261024-PVYF', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 1261000.00],
    ['pp_id' => 10225, 'po_id' => 11788, 'po_no' => 'PO20261028-CY53', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 6542262.00],
    ['pp_id' => 10226, 'po_id' => 11708, 'po_no' => 'PO20261002-FHBH', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 5920000.00],
    ['pp_id' => 10227, 'po_id' => 11806, 'po_no' => 'PO20261103-DRLJ', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 689310.00],
    ['pp_id' => 10228, 'po_id' => 11809, 'po_no' => 'PO20261106-TMRS', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 85248.00],
    ['pp_id' => 10229, 'po_id' => 11801, 'po_no' => 'PO20261102-A4YP', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-14', 'amount' => 570000.00],
    ['pp_id' => 10230, 'po_id' => 11804, 'po_no' => 'PO20261103-GY0Q', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-16', 'amount' => 145860000.00],
    ['pp_id' => 10231, 'po_id' => 11796, 'po_no' => 'PO20261030-P86S', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-18', 'amount' => 118748100.00],
    ['pp_id' => 10232, 'po_id' => 11794, 'po_no' => 'PO20261030-EP2B', 'lunas_date' => '2026-12-12', 'payment_date' => '2026-12-18', 'amount' => 11083156.00],
];

$rp = fn (float|int|string|null $n): string => number_format((float) ($n ?? 0), 2, ',', '.');

echo str_repeat('=', 78) . "\n";
echo "SINKRON SISA BAGIAN C.1 (37 AP SAANIOLC01) | MODE: " . ($execute ? 'EXECUTE (WRITE)' : 'DRY-RUN (READ-ONLY)') . "\n";
echo "Waktu: " . date('Y-m-d H:i:s') . " | DB: " . DB::connection()->getDatabaseName() . " | Date source: {$dateSource}\n";
echo str_repeat('=', 78) . "\n";

$cabang = DB::selectOne('SELECT id, kode, nama FROM cabangs WHERE id = ? AND deleted_at IS NULL', [$cabangId]);
$actor = DB::selectOne('SELECT id, name, email FROM users WHERE id = ?', [$actorId]);
$bankCoa = ChartOfAccount::where('code', $bankCoaCode)->whereNull('deleted_at')->first();
$apCoa = ChartOfAccount::where('code', config('coa.accounts_payable', '2110'))->whereNull('deleted_at')->first();

if (! $cabang || ! $actor || ! $bankCoa || ! $apCoa) {
    fwrite(STDERR, "FATAL: Master cabang/actor/COA tidak lengkap.\n");
    exit(1);
}

echo "Cabang   : [{$cabang->id}] {$cabang->kode} - {$cabang->nama}\n";
echo "Actor    : [{$actor->id}] {$actor->name} ({$actor->email})\n";
echo "Bank COA : [{$bankCoa->id}] {$bankCoa->code} - {$bankCoa->name}\n";
echo "AP COA   : [{$apCoa->id}] {$apCoa->code} - {$apCoa->name}\n\n";

$prefix = 'VP-' . date('Ym') . '-';
$seqPattern = '^' . $prefix . '[0-9]+$';
$lastSeqRow = DB::selectOne(
    "SELECT MAX(CAST(SUBSTRING_INDEX(payment_number, '-', -1) AS UNSIGNED)) AS max_seq
     FROM vendor_payments
     WHERE payment_number REGEXP ?",
    [$seqPattern]
);
$nextSeq = ((int) ($lastSeqRow->max_seq ?? 0)) + 1;

$ready = [];
$skipped = [];
$blocked = [];

foreach ($items as $row) {
    $ppId = $row['pp_id'];
    $poId = $row['po_id'];
    $amt = (float) $row['amount'];
    $invNum = 'LEGACY-INV-PO-duabelas-' . $poId;
    $refNum = 'V1-PP-' . $ppId;
    $postDate = $row[$dateSource];

    // 1. Cek idempotensi berdasarkan V1-PP-{pp_id}
    $existingVp = DB::selectOne(
        'SELECT id, payment_number, status, total_payment FROM vendor_payments WHERE deleted_at IS NULL AND (transfer_reference_number = ? OR notes LIKE ?)',
        [$refNum, "%pp#{$ppId}%"]
    );
    if ($existingVp) {
        $skipped[] = array_merge($row, ['reason' => "Sudah ada {$existingVp->payment_number} (#{$existingVp->id})"]);
        continue;
    }

    // 2. Cek Invoice & AP di V2
    $inv = DB::selectOne("
        SELECT i.id AS inv_id, i.invoice_number, i.status AS inv_status, i.total, i.currency_id, i.cabang_id, i.supplier_id,
               s.id AS s_id, s.perusahaan AS supp_name,
               ap.id AS ap_id, ap.supplier_id AS ap_supplier_id, ap.cabang_id AS ap_cabang_id, ap.currency_id AS ap_currency_id,
               ap.paid, ap.remaining, ap.status AS ap_status
        FROM invoices i
        LEFT JOIN suppliers s ON s.id = i.supplier_id
        LEFT JOIN account_payables ap ON ap.invoice_id = i.id AND ap.deleted_at IS NULL
        WHERE i.deleted_at IS NULL AND i.invoice_number = ?
    ", [$invNum]);

    if (! $inv || ! $inv->ap_id || ! $inv->s_id) {
        $blocked[] = array_merge($row, ['reason' => "Invoice/AP/Supplier {$invNum} tidak ditemukan"]);
        continue;
    }
    if (in_array(strtolower((string) $inv->inv_status), ['cancelled', 'canceled'], true)) {
        $blocked[] = array_merge($row, ['reason' => "{$invNum} berstatus {$inv->inv_status}"]);
        continue;
    }
    if ((int) $inv->cabang_id !== $cabangId || (int) $inv->ap_cabang_id !== $cabangId || (int) $inv->currency_id !== 1 || (int) $inv->ap_currency_id !== 1) {
        $blocked[] = array_merge($row, ['reason' => "Cabang ({$inv->cabang_id}/{$inv->ap_cabang_id}) atau Currency ({$inv->currency_id}/{$inv->ap_currency_id}) tidak cocok"]);
        continue;
    }
    if ((int) $inv->supplier_id !== (int) $inv->ap_supplier_id) {
        $blocked[] = array_merge($row, ['reason' => "Supplier ID mismatch: inv={$inv->supplier_id} vs ap={$inv->ap_supplier_id}"]);
        continue;
    }

    $v2Rem = (float) $inv->remaining;
    if ($v2Rem <= 0.01) {
        $skipped[] = array_merge($row, ['reason' => "{$invNum} sudah Lunas di V2 (rem=0)"]);
        continue;
    }
    if (abs($v2Rem - $amt) > 0.01) {
        $blocked[] = array_merge($row, ['reason' => "Selisih nominal: V1=" . $rp($amt) . " vs V2_rem=" . $rp($v2Rem)]);
        continue;
    }

    // 3. Cek apakah sudah ada detail pembayaran aktif pada invoice_id tersebut
    $existingVpd = DB::selectOne(
        "SELECT vpd.id, vp.payment_number FROM vendor_payment_details vpd JOIN vendor_payments vp ON vp.id = vpd.vendor_payment_id WHERE vpd.deleted_at IS NULL AND vp.deleted_at IS NULL AND vp.status != 'Cancelled' AND vpd.invoice_id = ?",
        [$inv->inv_id]
    );
    if ($existingVpd) {
        $blocked[] = array_merge($row, ['reason' => "Invoice {$invNum} sudah punya detail {$existingVpd->payment_number}"]);
        continue;
    }

    $ready[] = array_merge($row, [
        'inv_id' => (int) $inv->inv_id,
        'inv_num' => $inv->invoice_number,
        'ap_id' => (int) $inv->ap_id,
        'supplier_id' => (int) $inv->supplier_id,
        'supp_name' => $inv->supp_name ?? '-',
        'v2_rem' => $v2Rem,
        'post_date' => $postDate,
        'ref_num' => $refNum,
        'notes' => "Sinkron C.1 V1 pp#{$ppId} (PO {$poId}, Debit BCA)",
        'planned_vp' => $prefix . str_pad((string) ($nextSeq + count($ready)), 4, '0', STR_PAD_LEFT),
    ]);
}

$totalReady = array_sum(array_column($ready, 'amount'));
echo "--- RINGKASAN VALIDASI 37 ITEM ---\n";
echo sprintf("  READY   : %d item | Total Rp %s\n", count($ready), $rp($totalReady));
echo sprintf("  SKIPPED : %d item\n", count($skipped));
echo sprintf("  BLOCKED : %d item\n\n", count($blocked));

if ($ready) {
    echo "--- DAFTAR READY (" . count($ready) . " ITEM) ---\n";
    foreach ($ready as $r) {
        echo sprintf(
            "  [READY] %s | pp#%d | PO %d | %-28s | post=%s (lunas=%s) | Rp %14s | ref=%s\n",
            $r['planned_vp'],
            $r['pp_id'],
            $r['po_id'],
            substr((string) $r['supp_name'], 0, 28),
            $r['post_date'],
            $r['lunas_date'],
            $rp($r['amount']),
            $r['ref_num']
        );
    }
}
if ($skipped) {
    echo "\n--- DAFTAR SKIPPED (" . count($skipped) . " ITEM) ---\n";
    foreach ($skipped as $r) {
        echo "  [SKIP] pp#{$r['pp_id']} PO {$r['po_id']}: {$r['reason']}\n";
    }
}
if ($blocked) {
    echo "\n--- DAFTAR BLOCKED (" . count($blocked) . " ITEM) ---\n";
    foreach ($blocked as $r) {
        echo "  [BLOCKED] pp#{$r['pp_id']} PO {$r['po_id']}: {$r['reason']}\n";
    }
}

if (count($blocked) > 0) {
    echo "\nPERINGATAN: Ada item BLOCKED. Perbaiki atau investigasi sebelum eksekusi.\n";
    exit($execute ? 2 : 0);
}

if (! $execute) {
    echo "\n[DRY-RUN SELESAI] Tidak ada data yang diubah.\n";
    echo "Catatan pemilihan tanggal: default --date-source=payment_date memakai tgl V1 (2026-12-14/16/18);\n";
    echo "tambahkan --date-source=lunas_date bila ingin dibukukan per tanggal klik lunas di V1 (2026-12-12).\n";
    exit(0);
}

if (count($ready) === 0) {
    echo "\n[EXECUTE] Tidak ada item READY yang perlu dieksekusi.\n";
    exit(0);
}

echo "\n--- MENJALANKAN EKSEKUSI DALAM TRANSAKSI DATABASE ---\n";
Auth::loginUsingId($actorId);

$createdIds = [];
DB::transaction(function () use ($ready, $cabangId, $bankCoa, $prefix, $seqPattern, &$createdIds) {
    // Kunci baris VP bulan berjalan agar penomoran tidak tabrakan
    $maxSeqRow = DB::selectOne(
        "SELECT MAX(CAST(SUBSTRING_INDEX(payment_number, '-', -1) AS UNSIGNED)) AS max_seq
         FROM vendor_payments
         WHERE payment_number REGEXP ?
         FOR UPDATE",
        [$seqPattern]
    );
    $seq = ((int) ($maxSeqRow->max_seq ?? 0)) + 1;

    $observer = new VendorPaymentObserver();
    $ledger = new LedgerPostingService();
    $invIds = [];

    foreach ($ready as $r) {
        $vpNumber = $prefix . str_pad((string) $seq++, 4, '0', STR_PAD_LEFT);
        $invId = $r['inv_id'];
        $amt = $r['amount'];

        $payment = VendorPayment::withoutEvents(function () use ($vpNumber, $r, $cabangId, $bankCoa, $invId, $amt) {
            return VendorPayment::create([
                'payment_number' => $vpNumber,
                'supplier_id' => $r['supplier_id'],
                'cabang_id' => $cabangId,
                'payment_date' => $r['post_date'],
                'payment_method' => 'Bank Transfer',
                'coa_id' => $bankCoa->id,
                'target_bank_account' => null,
                'transfer_reference_number' => $r['ref_num'],
                'proof_file' => null,
                'notes' => $r['notes'],
                'selected_invoices' => [['invoice_id' => $invId, 'amount' => $amt]],
                'invoice_receipts' => [(string) $invId => $amt],
                'total_payment' => $amt,
                'total_payment_idr' => $amt,
                'pph23_total' => 0,
                'currency_id' => 1,
                'exchange_rate' => 1,
                'status' => VendorPayment::STATUS_PAID,
            ]);
        });

        VendorPaymentDetail::create([
            'vendor_payment_id' => $payment->id,
            'invoice_id' => $invId,
            'currency_id' => 1,
            'exchange_rate' => 1,
            'method' => 'Bank Transfer',
            'amount' => $amt,
            'amount_idr' => $amt,
            'pph23_amount' => 0,
            'coa_id' => $bankCoa->id,
            'payment_date' => $r['post_date'],
            'notes' => $r['notes'],
        ]);

        $observer->updateAccountPayableAndInvoiceStatus($payment);
        $res = $ledger->postVendorPayment($payment);
        if (($res['status'] ?? '') !== 'posted') {
            throw new \RuntimeException("Gagal post jurnal GL untuk {$vpNumber}: " . json_encode($res));
        }

        $createdIds[] = $payment->id;
        $invIds[] = $invId;
    }

    // Verifikasi integritas di dalam transaksi (gagal = rollback otomatis)
    $vpPh = implode(',', array_fill(0, count($createdIds), '?'));
    $invPh = implode(',', array_fill(0, count($invIds), '?'));

    $apLeft = DB::selectOne(
        "SELECT COUNT(*) AS open_cnt FROM account_payables WHERE deleted_at IS NULL AND invoice_id IN ({$invPh}) AND (remaining > 0.01 OR status != 'Lunas')",
        $invIds
    );
    if ((int) $apLeft->open_cnt !== 0) {
        throw new \RuntimeException("Validasi AP gagal: masih ada {$apLeft->open_cnt} AP belum Lunas.");
    }

    $invLeft = DB::selectOne(
        "SELECT COUNT(*) AS unpaid_cnt FROM invoices WHERE deleted_at IS NULL AND id IN ({$invPh}) AND status != 'paid'",
        $invIds
    );
    if ((int) $invLeft->unpaid_cnt !== 0) {
        throw new \RuntimeException("Validasi Invoice gagal: masih ada {$invLeft->unpaid_cnt} invoice belum paid.");
    }

    $jeInTx = DB::selectOne(
        "SELECT COUNT(*) AS cnt, COALESCE(SUM(debit),0) AS d, COALESCE(SUM(credit),0) AS c
         FROM journal_entries WHERE deleted_at IS NULL AND source_type = ? AND source_id IN ({$vpPh})",
        array_merge([VendorPayment::class], $createdIds)
    );
    if ((int) $jeInTx->cnt !== count($createdIds) * 2 || abs((float) $jeInTx->d - (float) $jeInTx->c) > 0.01) {
        throw new \RuntimeException("Validasi GL gagal: rows={$jeInTx->cnt}, D={$jeInTx->d}, C={$jeInTx->c}");
    }
});

// Verifikasi pasca-eksekusi
$placeholders = implode(',', array_fill(0, count($createdIds), '?'));
$jeVerify = DB::selectOne(
    "SELECT COUNT(*) AS cnt, COALESCE(SUM(debit),0) AS d, COALESCE(SUM(credit),0) AS c, COALESCE(SUM(debit)-SUM(credit),0) AS diff
     FROM journal_entries
     WHERE deleted_at IS NULL AND source_type = ? AND source_id IN ({$placeholders})",
    array_merge([VendorPayment::class], $createdIds)
);
echo sprintf(
    "[OK] Selesai membuat %d VendorPayment (%s .. %s).\n",
    count($createdIds),
    DB::table('vendor_payments')->where('id', min($createdIds))->value('payment_number'),
    DB::table('vendor_payments')->where('id', max($createdIds))->value('payment_number')
);
echo sprintf(
    "     Jurnal GL: %d baris | Debit Rp %s | Kredit Rp %s | Diff Rp %s\n",
    $jeVerify->cnt,
    $rp($jeVerify->d),
    $rp($jeVerify->c),
    $rp($jeVerify->diff)
);
