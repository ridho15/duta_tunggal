<?php

declare(strict_types=1);

/**
 * Audit Read-Only Lengkap Database Production V2 (srv169 / n1605981_duta_tunggal)
 * Memverifikasi kondisi terkini seluruh 19 Health Check Metrics & 8 Action Items Excel v5 / PDF.
 * ZERO WRITE: Hanya SELECT / READ-ONLY.
 */

$basePath = is_file(__DIR__ . '/../vendor/autoload.php') ? dirname(__DIR__) : getcwd();
require $basePath . '/vendor/autoload.php';
$app = require $basePath . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

function rp(float|int|string|null $n): string
{
    return number_format((float) ($n ?? 0), 2, ',', '.');
}

echo str_repeat('=', 78) . "\n";
echo "AUDIT PRODUKSI V2 TERKINI vs LAPORAN v5 (READ-ONLY)\n";
echo "Waktu Server : " . date('Y-m-d H:i:s') . " | DB: " . DB::connection()->getDatabaseName() . "\n";
echo str_repeat('=', 78) . "\n";

// 0. Cek database yang terlihat oleh koneksi DB saat ini
$dbs = array_map(fn ($r) => array_values((array) $r)[0], DB::select('SHOW DATABASES'));
echo "\n--- 0. DATABASE TERAKSES OLEH KONEKSI PRODUKSI ---\n";
echo "  " . implode(', ', $dbs) . "\n";

// 1. Re-run 19 Health Check Metrics dari Excel v5 Sheet 01
echo "\n--- 1. PERBANDINGAN 19 HEALTH CHECK METRICS (LAPORAN v5 11:39 vs LIVE SEKARANG) ---\n";
$hc1 = DB::selectOne("SELECT COUNT(*) c FROM deposits WHERE deleted_at IS NULL AND cabang_id IS NULL");
$hc2 = DB::selectOne("SELECT COUNT(*) c FROM journal_entries WHERE deleted_at IS NULL AND cabang_id IS NULL");
$hc3 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(debit)-SUM(credit),0) diff FROM journal_entries WHERE deleted_at IS NULL AND cabang_id = 2");
$hc4 = DB::selectOne("SELECT COALESCE(SUM(je.debit)-SUM(je.credit),0) bal FROM journal_entries je JOIN chart_of_accounts c ON c.id=je.coa_id WHERE je.deleted_at IS NULL AND je.cabang_id=2 AND c.code='1121.01'");
$hc5 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(je.debit)-SUM(je.credit),0) bal FROM journal_entries je JOIN chart_of_accounts c ON c.id=je.coa_id WHERE je.deleted_at IS NULL AND je.cabang_id=2 AND c.code='1120'");
$hc6 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(total_payment_idr),0) tot, SUM(CASE WHEN cabang_id IS NULL THEN 1 ELSE 0 END) null_cab FROM vendor_payments WHERE deleted_at IS NULL AND status='Paid' AND payment_date <= '2026-12-07'");
$hc7 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(ap.remaining),0) rem FROM account_payables ap JOIN invoices i ON i.id=ap.invoice_id WHERE ap.deleted_at IS NULL AND ap.cabang_id=2 AND ap.remaining > 0 AND i.invoice_date <= '2026-12-07'");
$hc8 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(ap.remaining),0) rem FROM account_payables ap WHERE ap.deleted_at IS NULL AND ap.cabang_id=2 AND ap.remaining > 0");
$hc9 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(total),0) tot FROM credit_notes WHERE deleted_at IS NULL AND status='draft'");
$hc10 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(total),0) tot FROM credit_notes WHERE deleted_at IS NULL AND status='issued'");
$hc12 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(ar.remaining),0) rem FROM account_receivables ar JOIN invoices i ON i.id=ar.invoice_id WHERE ar.deleted_at IS NULL AND ar.cabang_id=2 AND ar.remaining > 0 AND i.invoice_date <= '2026-12-07'");
$hc13 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(ar.remaining),0) rem FROM account_receivables ar WHERE ar.deleted_at IS NULL AND ar.cabang_id=2 AND ar.remaining > 0");
$hc14 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(ar.paid - ar.total),0) ov FROM account_receivables ar WHERE ar.deleted_at IS NULL AND ar.cabang_id=2 AND ar.paid > ar.total");
$hc15 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(remaining_amount),0) rem FROM deposits WHERE deleted_at IS NULL AND cabang_id=2 AND status='active'");
$hc16 = DB::selectOne("SELECT COUNT(*) c FROM products WHERE deleted_at IS NULL AND (inventory_coa_id IS NULL OR cogs_coa_id IS NULL OR sales_coa_id IS NULL)");
$hc17 = DB::selectOne("SELECT perusahaan AS name, code FROM suppliers WHERE id = 195");
$hc18 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(refund_amount),0) tot FROM purchase_returns WHERE deleted_at IS NULL");
$hc19 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(ap.remaining),0) rem FROM account_payables ap JOIN invoices i ON i.id=ap.invoice_id JOIN suppliers s ON s.id=ap.supplier_id WHERE ap.deleted_at IS NULL AND ap.remaining > 0 AND DATEDIFF(i.due_date, i.invoice_date) <= 1 AND COALESCE(s.tempo_hutang,0) > 1");

echo sprintf("  01 deposits_null_cabang     : %d\n", $hc1->c);
echo sprintf("  02 journals_null_cabang     : %d\n", $hc2->c);
echo sprintf("  03 gl_balance_diff          : %d baris | diff Rp %s\n", $hc3->c, rp($hc3->diff));
echo sprintf("  04 gl_1121_01_tokped        : Rp %s\n", rp($hc4->bal));
echo sprintf("  05 gl_1120_piutang_dagang   : %d baris | Rp %s\n", $hc5->c, rp($hc5->bal));
echo sprintf("  06 vp_aktif_le_7des         : %d dok | Rp %s\n", $hc6->c, rp($hc6->tot));
echo sprintf("  07 ap_open_le_7des          : %d inv | Rp %s (v5: 1.002 / 15.498.220.765)\n", $hc7->c, rp($hc7->rem));
echo sprintf("  08 ap_open_all              : %d inv | Rp %s (v5: 1.003 / 15.505.893.085)\n", $hc8->c, rp($hc8->rem));
echo sprintf("  09 cn_draft_remaining       : %d dok | Rp %s\n", $hc9->c, rp($hc9->tot));
echo sprintf("  10 cn_issued_all            : %d dok | Rp %s\n", $hc10->c, rp($hc10->tot));
echo sprintf("  12 ar_open_le_7des          : %d inv | Rp %s (v5: 1.296 / 8.382.920.171)\n", $hc12->c, rp($hc12->rem));
echo sprintf("  13 ar_open_all              : %d inv | Rp %s (v5: 1.487 / 9.330.846.408)\n", $hc13->c, rp($hc13->rem));
echo sprintf("  14 ar_overpaid_remaining    : %d inv | Rp %s\n", $hc14->c, rp($hc14->ov));
echo sprintf("  15 deposits_active          : %d dok | Rp %s\n", $hc15->c, rp($hc15->rem));
echo sprintf("  16 products_null_coa        : %d\n", $hc16->c);
echo sprintf("  17 supplier_195             : %s (%s)\n", $hc17->name ?? '-', $hc17->code ?? '-');
echo sprintf("  18 purchase_returns         : %d dok | Rp %s\n", $hc18->c, rp($hc18->tot));
echo sprintf("  19 ap_tempo_le1_sup_gt1     : %d inv | Rp %s\n", $hc19->c, rp($hc19->rem));

// 2. Aktivitas Keuangan & Stok Hari Ini (13 Des) vs Sisa Sinkronisasi (Bagian C & FIN-01)
echo "\n--- 2. AKTIVITAS PRODUKSI HARI INI (13 DESEMBER 2026) ---\n";
$latestVp = DB::select("SELECT id, payment_number, payment_date, total_payment, notes, created_at FROM vendor_payments WHERE created_at >= '2026-12-13 00:00:00' AND created_at < '2026-12-14 00:00:00' AND deleted_at IS NULL ORDER BY id");
echo "  VendorPayments dibuat hari ini (13 Des): " . count($latestVp) . " dok\n";
foreach ($latestVp as $r) {
    echo "    #{$r->id} {$r->payment_number} | tgl={$r->payment_date} | Rp " . rp($r->total_payment) . " | {$r->created_at} | {$r->notes}\n";
}
$latestCr = DB::select("SELECT cr.id, cr.payment_date, cr.payment_method, cr.total_payment, cr.notes, cr.created_at FROM customer_receipts cr WHERE cr.created_at >= '2026-12-13 00:00:00' AND cr.created_at < '2026-12-14 00:00:00' AND cr.deleted_at IS NULL ORDER BY cr.id");
echo "  CustomerReceipts dibuat hari ini (13 Des): " . count($latestCr) . " dok (non-COD: ";
$nonCod = array_filter($latestCr, fn ($r) => stripos((string) $r->notes, 'Otomatis: saldo titip COD') === false);
echo count($nonCod) . ")\n";
foreach ($nonCod as $r) {
    echo "    #{$r->id} {$r->payment_date} {$r->payment_method} Rp " . rp($r->total_payment) . " | {$r->notes}\n";
}

// 3. FIN-01: Saldo 2100.10 saat ini & daftar PR completed yang BELUM difakturkan
echo "\n--- 3. FIN-01: SALDO 2100.10 & PR COMPLETED BELUM DIFAKTURKAN ---\n";
$gl2100 = DB::selectOne("SELECT COALESCE(SUM(je.credit)-SUM(je.debit),0) bal FROM journal_entries je JOIN chart_of_accounts c ON c.id=je.coa_id WHERE je.deleted_at IS NULL AND je.cabang_id=2 AND c.code='2100.10'");
echo "  Saldo GL 2100.10 saat ini (Kredit net): Rp " . rp($gl2100->bal) . " (v5 11:39: 4.755.842.159,56)\n";
$openPrs = DB::select("
    SELECT pr.id AS pr_id, pr.receipt_number, DATE(pr.receipt_date) AS tgl, po.po_number, po.status AS po_status, s.perusahaan,
           IF(po.is_import = 1, 'IMPORT', 'LOKAL') AS jenis, po.total_amount,
           COALESCE((SELECT SUM(je.credit) FROM journal_entries je JOIN chart_of_accounts c ON c.id=je.coa_id WHERE je.deleted_at IS NULL AND c.code='2100.10' AND je.source_type='App\\\\Models\\\\PurchaseReceipt' AND je.source_id=pr.id), 0) AS grni_amt
    FROM purchase_receipts pr
    JOIN purchase_orders po ON po.id = pr.purchase_order_id
    LEFT JOIN suppliers s ON s.id = po.supplier_id
    WHERE pr.deleted_at IS NULL AND pr.status = 'completed' AND pr.receipt_date >= '2026-12-08'
      AND NOT EXISTS (
          SELECT 1 FROM invoices i
          WHERE i.deleted_at IS NULL AND i.status NOT IN ('cancelled','canceled')
            AND i.from_model_type = 'App\\\\Models\\\\PurchaseOrder' AND i.from_model_id = po.id
            AND (i.purchase_receipts LIKE CONCAT('%', pr.id, '%') OR i.purchase_receipts IS NULL)
      )
    ORDER BY pr.id
");
echo "  PR completed (>= 8 Des) belum punya Purchase Invoice: " . count($openPrs) . " PR\n";
$sumGrni = 0.0;
foreach ($openPrs as $r) {
    $sumGrni += (float) $r->grni_amt;
    echo "    PR #{$r->pr_id} {$r->receipt_number} ({$r->tgl}) | {$r->po_number} | {$r->perusahaan} | {$r->jenis} PO=" . rp($r->total_amount) . " | 2100.10=" . rp($r->grni_amt) . "\n";
}
echo "  Total 2100.10 dari PR terbuka di atas: Rp " . rp($sumGrni) . "\n";

// 4. ACC-01 & ACC-02: Kondisi 87 COA opening_balance & selisih akun kontrol SAAT INI
echo "\n--- 4. ACC-01 & ACC-02: OPENING BALANCE & AKUN KONTROL SAAT INI ---\n";
$obSummary = DB::select("
    SELECT type, COUNT(*) AS cnt, COALESCE(SUM(opening_balance),0) AS tot
    FROM chart_of_accounts WHERE deleted_at IS NULL AND opening_balance != 0
    GROUP BY type ORDER BY type
");
$byType = [];
foreach ($obSummary as $r) {
    $byType[$r->type] = (float) $r->tot;
    echo sprintf("  OB %-14s (%2d akun): Rp %s\n", $r->type, $r->cnt, rp($r->tot));
}
$tbDiff = (($byType['Asset'] ?? 0) + ($byType['Expense'] ?? 0)) - (($byType['Contra Asset'] ?? 0) + ($byType['Liability'] ?? 0) + ($byType['Equity'] ?? 0) + ($byType['Revenue'] ?? 0));
$plOb = ($byType['Revenue'] ?? 0) - ($byType['Expense'] ?? 0);
echo "  Selisih Trial Balance OB (Dr - Cr)  : Rp " . rp($tbDiff) . "\n";
echo "  Laba Berjalan OB (Rev - Exp)        : Rp " . rp($plOb) . "\n";

foreach (['1112.03.01', '1120', '1140.10', '1140.20', '2100.10', '2110', '2160.04'] as $code) {
    $row = DB::selectOne("
        SELECT c.code, c.name, c.type, c.opening_balance,
               COALESCE(SUM(je.debit),0) AS d, COALESCE(SUM(je.credit),0) AS cr
        FROM chart_of_accounts c
        LEFT JOIN journal_entries je ON je.coa_id=c.id AND je.deleted_at IS NULL AND je.cabang_id=2
        WHERE c.code = ? AND c.deleted_at IS NULL
        GROUP BY c.id, c.code, c.name, c.type, c.opening_balance
    ", [$code]);
    if ($row) {
        $mut = in_array($row->type, ['Asset', 'Expense'], true) ? ((float) $row->d - (float) $row->cr) : ((float) $row->cr - (float) $row->d);
        $end = (float) $row->opening_balance + $mut;
        echo sprintf("  %-10s %-35s | OB=%16s | Mut=%15s | Akhir=%16s\n", $row->code, substr($row->name, 0, 35), rp($row->opening_balance), rp($mut), rp($end));
    }
}

// 5. ACC-03: Status 13 SKU cost_price = 0
echo "\n--- 5. ACC-03: STATUS 13 SKU COST_PRICE = 0 SAAT INI ---\n";
$skus13 = ['PTBE009076','PTBE013089','PTBE019107','PTBE054091','PTBE016091','PTBE028100','PTBE025120','PTBE013071','PTBE028127','PTAE091632','ZMED110008','PTRE008071','ZMED600017'];
$rows13 = DB::select("SELECT p.sku, p.cost_price, COALESCE(SUM(s.qty_available),0) AS qty FROM products p LEFT JOIN inventory_stocks s ON s.product_id=p.id AND s.deleted_at IS NULL WHERE p.deleted_at IS NULL AND p.sku IN ('" . implode("','", $skus13) . "') GROUP BY p.id, p.sku, p.cost_price ORDER BY qty DESC");
$stillZero = 0;
foreach ($rows13 as $r) {
    if ((float) $r->cost_price <= 0) $stillZero++;
    echo "  {$r->sku} | cost=" . rp($r->cost_price) . " | qty={$r->qty}\n";
}
echo "  Masih cost_price <= 0: {$stillZero} dari " . count($rows13) . " SKU\n";

// 6. GDG-01: Cek status terkini 10 SO Ganda 9 Des + 4 pasangan native + SO-00165
echo "\n--- 6. GDG-01: STATUS TERKINI 15 SO DOBEL (10 GANDA + 4 PASANG NATIVE + SO-00165) ---\n";
$soCheck = [
    'SO-00130','SO-00162','SO-00166','SO-00160','SO-00158','SO-00157','SO-00163','SO-00161','SO-00159','SO-00164',
    'SO-00165',
    'SO-00070','SO-00180','SO-00080','SO-00136','SO-00244','SO-00304','SO-00259','SO-00300',
];
$soRows = DB::select("
    SELECT so.so_number, so.status, DATE(so.order_date) AS tgl, so.total_amount, c.name AS cust,
           (SELECT GROUP_CONCAT(CONCAT(i.invoice_number, ':', i.status) SEPARATOR ',') FROM invoices i WHERE i.sale_order_id=so.id AND i.deleted_at IS NULL AND i.status NOT IN ('cancelled','canceled')) AS invs
    FROM sale_orders so
    LEFT JOIN customers c ON c.id=so.customer_id
    WHERE so.deleted_at IS NULL AND so.so_number IN ('" . implode("','", $soCheck) . "')
    ORDER BY FIELD(so.so_number, '" . implode("','", $soCheck) . "')
");
foreach ($soRows as $r) {
    echo sprintf("  %-8s (%s) | %-9s | Rp %14s | %-25s | inv=%s\n", $r->so_number, $r->tgl, $r->status, rp($r->total_amount), substr((string) $r->cust, 0, 25), $r->invs ?: '-');
}

// 7. PUR-01: Cek kurs USD saat ini & 252 AP tempo <= 1 hari
echo "\n--- 7. PUR-01: KURS USD & AP TERBUKA TEMPO <= 1 HARI ---\n";
foreach (DB::select("SELECT id, code, name, to_rupiah, updated_at FROM currencies WHERE deleted_at IS NULL") as $r) {
    echo "  Currency #{$r->id} {$r->code} ({$r->name}): rate=" . rp($r->to_rupiah) . " | updated={$r->updated_at}\n";
}
$apTempo1 = DB::selectOne("SELECT COUNT(*) c, COALESCE(SUM(ap.remaining),0) rem FROM account_payables ap JOIN invoices i ON i.id=ap.invoice_id WHERE ap.deleted_at IS NULL AND ap.remaining > 0 AND DATEDIFF(i.due_date, i.invoice_date) <= 1");
echo "  AP terbuka dengan tempo <= 1 hari: {$apTempo1->c} inv | Rp " . rp($apTempo1->rem) . "\n";

// 8. Breakdown AP Terbuka <= 7 Des menurut kategori (Calon Sinkronisasi Bagian C.1 vs Impor vs Lainnya)
echo "\n--- 8. BREAKDOWN AP TERBUKA SAAT INI (<= 7 DES vs >= 8 DES) ---\n";
$apByMonth = DB::select("
    SELECT LEFT(i.invoice_date, 7) AS bln, c.code AS curr, COUNT(*) AS cnt, SUM(ap.remaining) AS rem_idr
    FROM account_payables ap
    JOIN invoices i ON i.id=ap.invoice_id
    LEFT JOIN currencies c ON c.id=ap.currency_id
    WHERE ap.deleted_at IS NULL AND ap.cabang_id=2 AND ap.remaining > 0
    GROUP BY bln, c.code ORDER BY bln DESC, rem_idr DESC
    LIMIT 15
");
foreach ($apByMonth as $r) {
    echo sprintf("  %s [%s] : %4d inv | Rp %s\n", $r->bln, $r->curr ?: 'IDR', $r->cnt, rp($r->rem_idr));
}

echo "\n" . str_repeat('=', 78) . "\n";
echo "SELESAI AUDIT PRODUKSI V2 TERKINI (READ-ONLY).\n";
