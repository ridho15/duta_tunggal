<?php

/**
 * Audit & Review Read-Only Laporan Migrasi v4 / Excel v5 (per 13 Des 2026).
 *
 * Strictly READ-ONLY (zero INSERT/UPDATE/DELETE).
 * Jalankan di server produksi:
 *   /opt/alt/php84/usr/bin/php scripts/audit_migrasi_v4_v5_20261213.php
 */

declare(strict_types=1);

$root = file_exists(__DIR__ . '/../vendor/autoload.php') ? __DIR__ . '/..' : getcwd();
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$fmt = static fn (float|int|string|null $v): string => number_format((float) ($v ?? 0), 2, ',', '.');

echo str_repeat('=', 74) . PHP_EOL;
echo "AUDIT & REVIEW VERIFIKASI V4 / EXCEL V5 (READ-ONLY)\n";
echo 'Waktu: ' . date('Y-m-d H:i:s') . ' | DB: ' . DB::connection()->getDatabaseName() . PHP_EOL;
echo str_repeat('=', 74) . PHP_EOL;

// 0. Status Git & Deploy Kode UI (IT-01)
$headRaw = trim((string) @file_get_contents(base_path('.git/HEAD')));
$gitHead = $headRaw;
if (str_starts_with($headRaw, 'ref: ')) {
    $refPath = base_path('.git/' . trim(substr($headRaw, 5)));
    $gitHead = trim((string) @file_get_contents($refPath)) . ' (' . trim(substr($headRaw, 5)) . ')';
}
$ctrlCode = @file_get_contents(app_path('Http/Controllers/Penjualan/SalesInvoiceController.php')) ?: '';
$invCode = @file_get_contents(app_path('Models/Invoice.php')) ?: '';
$hasIt01Ctrl = str_contains($ctrlCode, 'issued_credit_notes_total') && str_contains($ctrlCode, 'AccountReceivable');
$hasIt01Model = str_contains($invCode, 'hasMany(CreditNote::class');
echo "\n--- 0. STATUS KODE SERVER (IT-01) ---\n";
echo '  git HEAD          : ' . ($gitHead ?: '(unknown)') . PHP_EOL;
echo '  Model Invoice.php : ' . ($hasIt01Model ? 'OK (CreditNote::class)' : 'BELUM TERUPDATE (masih creditNotes::class / belum deploy)') . PHP_EOL;
echo '  SalesInvoiceCtrl  : ' . ($hasIt01Ctrl ? 'OK (issued_credit_notes_total & AR)' : 'BELUM TERUPDATE (perlu deploy)') . PHP_EOL;

// 1. B.1 - Penjualan 56242 (PT Simed Prakarsa Indonesia, Rp 1.529.000)
echo "\n--- 1. B.1 PENJUALAN 56242 (PT SIMED PRAKARSA INDONESIA) ---\n";
$sos = DB::select("
    SELECT so.id, so.so_number, so.legacy_legacy_id, so.legacy_reference_number, so.order_date,
           so.status, so.total_amount, COALESCE(so.shipping_cost, 0) AS shipping_cost,
           c.code AS cust_code, c.name AS cust_name, so.deleted_at
    FROM sale_orders so
    LEFT JOIN customers c ON c.id = so.customer_id
    WHERE so.legacy_legacy_id = 56242
       OR so.so_number LIKE '%56242%'
       OR so.legacy_reference_number = 'SL20261207-82Z1'
");
foreach ($sos as $so) {
    echo "  SO #{$so->id} {$so->so_number} | ref={$so->legacy_reference_number} | tgl={$so->order_date} | status={$so->status} | total=" . $fmt($so->total_amount) . " | ship=" . $fmt($so->shipping_cost) . " | cust={$so->cust_name} | del=" . ($so->deleted_at ?? 'NULL') . PHP_EOL;
    $items = DB::select("
        SELECT soi.id, p.sku, p.name, soi.quantity, soi.delivered_quantity, soi.unit_price, soi.discount, soi.tax, soi.deleted_at
        FROM sale_order_items soi
        JOIN products p ON p.id = soi.product_id
        WHERE soi.sale_order_id = ?
    ", [$so->id]);
    echo '    Items (' . count($items) . '):' . PHP_EOL;
    foreach ($items as $it) {
        echo "      - {$it->sku} | qty={$it->quantity} (deliv={$it->delivered_quantity}) | price=" . $fmt($it->unit_price) . " | disc={$it->discount} | tax={$it->tax} | del=" . ($it->deleted_at ?? 'NULL') . PHP_EOL;
    }

    $dos = DB::select("
        SELECT do.id, do.do_number, do.status, do.delivery_date, do.deleted_at
        FROM delivery_sales_orders dso
        JOIN delivery_orders do ON do.id = dso.delivery_order_id
        WHERE dso.sales_order_id = ? AND dso.deleted_at IS NULL
    ", [$so->id]);
    echo '    DO (' . count($dos) . '): ' . (count($dos) ? implode(', ', array_map(fn ($d) => "#{$d->id} {$d->do_number} ({$d->status})", $dos)) : 'TIDAK ADA') . PHP_EOL;

    if (count($dos)) {
        $doIds = array_map(fn ($d) => (int) $d->id, $dos);
        $ph = implode(',', array_fill(0, count($doIds), '?'));
        $sjs = DB::select("
            SELECT DISTINCT sj.id, sj.sj_number, sj.status, sj.issued_at, sj.deleted_at
            FROM surat_jalan_delivery_orders sjdo
            JOIN surat_jalans sj ON sj.id = sjdo.surat_jalan_id
            WHERE sjdo.delivery_order_id IN ({$ph}) AND sjdo.deleted_at IS NULL
        ", $doIds);
        echo '    SJ (' . count($sjs) . '): ' . (count($sjs) ? implode(', ', array_map(fn ($s) => "#{$s->id} {$s->sj_number} (status={$s->status})", $sjs)) : 'TIDAK ADA') . PHP_EOL;
    }

    $invs = DB::select("
        SELECT i.id, i.invoice_number, i.status, i.total, i.deleted_at,
               ar.id AS ar_id, ar.total AS ar_tot, ar.paid AS ar_paid, ar.remaining AS ar_rem, ar.status AS ar_status
        FROM invoices i
        LEFT JOIN account_receivables ar ON ar.invoice_id = i.id AND ar.deleted_at IS NULL
        WHERE i.sale_order_id = ?
           OR (i.from_model_type LIKE '%SaleOrder' AND i.from_model_id = ?)
           OR i.invoice_number LIKE '%56242%'
    ", [$so->id, $so->id]);
    echo '    Invoices (' . count($invs) . '): ' . (count($invs) ? json_encode($invs) : 'TIDAK ADA') . PHP_EOL;
    foreach ($invs as $invRow) {
        $jInv = DB::select("
            SELECT coa.code, coa.name, SUM(je.debit) AS debit, SUM(je.credit) AS credit, MIN(je.reference) AS ref
            FROM journal_entries je
            JOIN chart_of_accounts coa ON coa.id = je.coa_id
            WHERE je.deleted_at IS NULL
              AND je.source_type LIKE '%Invoice'
              AND je.source_id = ?
            GROUP BY coa.code, coa.name
        ", [$invRow->id]);
        foreach ($jInv as $j) {
            echo "      Jurnal Inv [{$j->code} {$j->name}] ref={$j->ref}: D=" . $fmt($j->debit) . ' | K=' . $fmt($j->credit) . PHP_EOL;
        }
    }
}

// 2. B.1 - Pembelian PO 11903, 11905, 11907
echo "\n--- 2. B.1 PEMBELIAN PO 11903, 11905, 11907 ---\n";
$pos = DB::select("
    SELECT po.id, po.po_number, po.legacy_legacy_id, po.legacy_reference_number, po.order_date,
           po.status, po.total_amount, po.is_import, s.perusahaan AS supplier_name, po.deleted_at
    FROM purchase_orders po
    LEFT JOIN suppliers s ON s.id = po.supplier_id
    WHERE po.legacy_legacy_id IN (11903, 11905, 11907)
       OR po.po_number LIKE '%11903%'
       OR po.po_number LIKE '%11905%'
       OR po.po_number LIKE '%11907%'
    ORDER BY po.id
");
foreach ($pos as $po) {
    echo "  PO #{$po->id} {$po->po_number} | leg_id={$po->legacy_legacy_id} | ref={$po->legacy_reference_number} | tgl={$po->order_date} | status={$po->status} | total=" . $fmt($po->total_amount) . " | supp={$po->supplier_name} | del=" . ($po->deleted_at ?? 'NULL') . PHP_EOL;

    $grns = DB::select("
        SELECT pr.id, pr.receipt_number, pr.receipt_date, pr.status, pr.deleted_at,
               COALESCE((SELECT SUM(pri.qty_received * COALESCE(poi.unit_price, 0))
                         FROM purchase_receipt_items pri
                         LEFT JOIN purchase_order_items poi ON poi.id = pri.purchase_order_item_id
                         WHERE pri.purchase_receipt_id = pr.id AND pri.deleted_at IS NULL), 0) AS est_val,
               (SELECT COUNT(*) FROM purchase_receipt_items pri WHERE pri.purchase_receipt_id = pr.id AND pri.deleted_at IS NULL) AS item_cnt
        FROM purchase_receipts pr
        WHERE pr.purchase_order_id = ?
    ", [$po->id]);
    foreach ($grns as $g) {
        echo "    GRN #{$g->id} {$g->receipt_number} | tgl={$g->receipt_date} | status={$g->status} | items={$g->item_cnt} | del=" . ($g->deleted_at ?? 'NULL') . PHP_EOL;

        $jns = DB::select("
            SELECT coa.code, coa.name, SUM(je.debit) AS debit, SUM(je.credit) AS credit
            FROM journal_entries je
            JOIN chart_of_accounts coa ON coa.id = je.coa_id
            WHERE je.deleted_at IS NULL
              AND (
                  (je.source_type LIKE '%PurchaseReceipt' AND je.source_id = ?)
                  OR je.reference LIKE ?
              )
            GROUP BY coa.code, coa.name
        ", [$g->id, "%{$g->receipt_number}%"]);
        if (count($jns)) {
            foreach ($jns as $j) {
                echo "      Jurnal GRN [{$j->code} {$j->name}]: D=" . $fmt($j->debit) . ' | K=' . $fmt($j->credit) . PHP_EOL;
            }
        } else {
            echo "      Jurnal GRN: TIDAK ADA\n";
        }
    }

    $grnIds = array_map(fn ($g) => (int) $g->id, $grns);
    $pinvs = DB::select("
        SELECT i.id, i.invoice_number, i.status, i.total, i.invoice_date, i.deleted_at,
               i.from_model_type, i.from_model_id, i.purchase_order_ids, i.purchase_receipts,
               ap.id AS ap_id, ap.total AS ap_tot, ap.paid AS ap_paid, ap.remaining AS ap_rem, ap.status AS ap_status
        FROM invoices i
        LEFT JOIN account_payables ap ON ap.invoice_id = i.id AND ap.deleted_at IS NULL
        WHERE i.purchase_order_ids LIKE ?
           OR (i.from_model_type LIKE '%PurchaseOrder' AND i.from_model_id = ?)
           OR i.invoice_number LIKE ?
    ", ["%{$po->id}%", $po->id, "%{$po->po_number}%"]);
    // Filter eksak agar LIKE tidak salah cocok ID substring, plus cek PurchaseReceipt
    $matchedPinvs = [];
    foreach ($pinvs as $pi) {
        $poIdsArr = json_decode((string) ($pi->purchase_order_ids ?? '[]'), true) ?: [];
        $okPo = in_array((int) $po->id, array_map('intval', $poIdsArr), true)
            || (str_contains((string) $pi->from_model_type, 'PurchaseOrder') && (int) $pi->from_model_id === (int) $po->id)
            || str_contains((string) $pi->invoice_number, (string) $po->po_number);
        if ($okPo) $matchedPinvs[$pi->id] = $pi;
    }
    if (count($grnIds)) {
        $ph = implode(',', array_fill(0, count($grnIds), '?'));
        $grnInvs = DB::select("
            SELECT i.id, i.invoice_number, i.status, i.total, i.invoice_date, i.deleted_at,
                   ap.id AS ap_id, ap.total AS ap_tot, ap.paid AS ap_paid, ap.remaining AS ap_rem, ap.status AS ap_status
            FROM invoices i
            LEFT JOIN account_payables ap ON ap.invoice_id = i.id AND ap.deleted_at IS NULL
            WHERE i.from_model_type LIKE '%PurchaseReceipt' AND i.from_model_id IN ({$ph})
        ", $grnIds);
        foreach ($grnInvs as $gi) $matchedPinvs[$gi->id] = $gi;
    }
    $matchedList = array_values($matchedPinvs);
    echo '    Purchase Invoices (' . count($matchedList) . '): ' . (count($matchedList) ? json_encode($matchedList) : 'TIDAK ADA') . PHP_EOL;
    foreach ($matchedList as $pi) {
        $jPi = DB::select("
            SELECT coa.code, coa.name, SUM(je.debit) AS debit, SUM(je.credit) AS credit, MIN(je.reference) AS ref
            FROM journal_entries je
            JOIN chart_of_accounts coa ON coa.id = je.coa_id
            WHERE je.deleted_at IS NULL AND je.source_type LIKE '%Invoice' AND je.source_id = ?
            GROUP BY coa.code, coa.name
        ", [$pi->id]);
        foreach ($jPi as $j) {
            echo "      Jurnal PI [{$j->code} {$j->name}] ref={$j->ref}: D=" . $fmt($j->debit) . ' | K=' . $fmt($j->credit) . PHP_EOL;
        }
    }
}

// 3. B.3 / IT-01 - 371 Faktur Retur Sebagian & Verifikasi Lunas vs UI Sisa
echo "\n--- 3. B.3 / IT-01 FAKTUR RETUR SEBAGIAN & SAMPEL 54919 / 53295 ---\n";
$cnStats = DB::selectOne("
    SELECT COUNT(DISTINCT cn.invoice_id) AS jml_inv_unik,
           COUNT(*) AS jml_cn_issued,
           COALESCE(SUM(cn.total), 0) AS sum_cn_total
    FROM credit_notes cn
    JOIN invoices i ON i.id = cn.invoice_id AND i.deleted_at IS NULL
    WHERE cn.deleted_at IS NULL
      AND cn.status = 'issued'
      AND i.invoice_number LIKE 'LEGACY-INV-%'
");
echo "  CN Issued pada faktur LEGACY: inv_unik={$cnStats->jml_inv_unik} | jml_cn={$cnStats->jml_cn_issued} | sum_cn=" . $fmt($cnStats->sum_cn_total) . PHP_EOL;

$legacyPaidMismatch = DB::selectOne("
    SELECT
        SUM(CASE WHEN ar.id IS NOT NULL AND ar.remaining > 0 THEN 1 ELSE 0 END) AS paid_dengan_ar_sisa_gt_0,
        SUM(CASE WHEN (i.total - COALESCE(cn.cn_sum, 0) - COALESCE(ar.paid, 0)) > 0.01 THEN 1 ELSE 0 END) AS paid_dengan_net_kurang_paid_gt_0,
        SUM(CASE WHEN COALESCE(cn.cn_sum, 0) > 0 AND i.status = 'paid' THEN 1 ELSE 0 END) AS paid_punya_cn_issued,
        SUM(CASE WHEN COALESCE(cn.cn_sum, 0) > 0 AND i.status = 'paid' AND COALESCE(ar.remaining, 0) > 0 THEN 1 ELSE 0 END) AS paid_punya_cn_dan_ar_sisa_gt_0
    FROM invoices i
    LEFT JOIN account_receivables ar ON ar.invoice_id = i.id AND ar.deleted_at IS NULL
    LEFT JOIN (
        SELECT invoice_id, SUM(total) AS cn_sum
        FROM credit_notes
        WHERE deleted_at IS NULL AND status = 'issued'
        GROUP BY invoice_id
    ) cn ON cn.invoice_id = i.id
    WHERE i.deleted_at IS NULL
      AND i.invoice_number LIKE 'LEGACY-%'
      AND i.status = 'paid'
");
echo '  LEGACY status=paid dengan ar.remaining > 0 (target UI = 0)    : ' . ($legacyPaidMismatch->paid_dengan_ar_sisa_gt_0 ?? 0) . PHP_EOL;
echo '  LEGACY status=paid dengan (total - cn - paid) > 0            : ' . ($legacyPaidMismatch->paid_dengan_net_kurang_paid_gt_0 ?? 0) . PHP_EOL;
echo '  LEGACY status=paid punya CN issued                           : ' . ($legacyPaidMismatch->paid_punya_cn_issued ?? 0) . PHP_EOL;
echo '  LEGACY status=paid punya CN issued & ar.remaining > 0        : ' . ($legacyPaidMismatch->paid_punya_cn_dan_ar_sisa_gt_0 ?? 0) . PHP_EOL;

$samples = DB::select("
    SELECT i.id, i.invoice_number, i.status, i.total AS bruto,
           COALESCE(SUM(CASE WHEN cn.status = 'issued' THEN cn.total ELSE 0 END), 0) AS cn_issued,
           GROUP_CONCAT(CASE WHEN cn.status = 'issued' THEN cn.credit_note_number END ORDER BY cn.id) AS cn_nums,
           ar.total AS ar_total, ar.paid AS ar_paid, ar.remaining AS ar_rem, ar.status AS ar_status
    FROM invoices i
    LEFT JOIN credit_notes cn ON cn.invoice_id = i.id AND cn.deleted_at IS NULL
    LEFT JOIN account_receivables ar ON ar.invoice_id = i.id AND ar.deleted_at IS NULL
    WHERE i.invoice_number IN ('LEGACY-INV-SO-duabelas-54919', 'LEGACY-INV-SO-duabelas-53295')
      AND i.deleted_at IS NULL
    GROUP BY i.id, i.invoice_number, i.status, i.total, ar.total, ar.paid, ar.remaining, ar.status
");
foreach ($samples as $s) {
    $netto = max(0.0, (float) $s->bruto - (float) $s->cn_issued);
    echo "  Sampel {$s->invoice_number} [{$s->status}]: Bruto=" . $fmt($s->bruto) . " | CN=-" . $fmt($s->cn_issued) . " ({$s->cn_nums}) | Netto=" . $fmt($netto) . ' | Paid=' . $fmt($s->ar_paid) . ' | AR.Rem=' . $fmt($s->ar_rem) . " ({$s->ar_status})" . PHP_EOL;
}

// 4. B.2 - Mutasi 10614 (MT20261207-MEVK, 7 Des, DUTA ke DUTA-K01.2, REDT009006 70 btg)
echo "\n--- 4. B.2 MUTASI 10614 (MT20261207-MEVK / REDT009006 70 BTG) ---\n";
$mts = DB::select("
    SELECT st.id, st.transfer_number, st.transfer_date, st.status, w1.kode AS from_wh, w2.kode AS to_wh, st.notes, st.deleted_at
    FROM stock_transfers st
    LEFT JOIN warehouses w1 ON w1.id = st.from_warehouse_id
    LEFT JOIN warehouses w2 ON w2.id = st.to_warehouse_id
    WHERE st.transfer_number LIKE '%10614%' OR st.transfer_number LIKE '%MEVK%' OR st.notes LIKE '%MEVK%' OR st.notes LIKE '%10614%'
");
echo '  stock_transfers match (' . count($mts) . '): ' . (count($mts) ? json_encode($mts) : 'TIDAK ADA') . PHP_EOL;

$redtMvs = DB::select("
    SELECT sm.id, sm.date, sm.type, w.kode AS gudang, sm.quantity, sm.reference_id, sm.notes
    FROM stock_movements sm
    JOIN products p ON p.id = sm.product_id
    JOIN warehouses w ON w.id = sm.warehouse_id
    WHERE sm.deleted_at IS NULL
      AND LOWER(p.sku) = 'redt009006'
      AND sm.date >= '2026-12-07 00:00:00'
    ORDER BY sm.date, sm.id
");
echo '  stock_movements redt009006 (>= 07 Des, ' . count($redtMvs) . " baris):\n";
foreach ($redtMvs as $m) {
    echo "    #{$m->id} | {$m->date} | {$m->type} | {$m->gudang} | qty={$m->quantity} | ref=" . ($m->reference_id ?? 'NULL') . " | {$m->notes}\n";
}

$redtStocks = DB::select("
    SELECT w.kode AS gudang, ist.qty_available, ist.qty_reserved
    FROM inventory_stocks ist
    JOIN products p ON p.id = ist.product_id
    JOIN warehouses w ON w.id = ist.warehouse_id
    WHERE ist.deleted_at IS NULL
      AND LOWER(p.sku) = 'redt009006'
      AND (ist.qty_available != 0 OR ist.qty_reserved != 0)
    ORDER BY w.kode
");
echo '  inventory_stocks redt009006 saat ini: ' . json_encode($redtStocks) . PHP_EOL;

// 5. C - Sinkron Transaksi V1 Pasca Cut-Off (Vendor Payments & Customer Receipts)
echo "\n--- 5. BAGIAN C: PEMBAYARAN HUTANG & PIUTANG PASCA CUT-OFF ---\n";
$vpStats = DB::select("
    SELECT
        CASE
            WHEN payment_number LIKE 'LEGACY-%' THEN 'LEGACY'
            ELSE 'NON-LEGACY V2'
        END AS sumber,
        status,
        COUNT(*) AS jml,
        COALESCE(SUM(total_payment), 0) AS sum_pay,
        MIN(payment_date) AS min_tgl,
        MAX(payment_date) AS max_tgl
    FROM vendor_payments
    WHERE deleted_at IS NULL AND cabang_id = 2 AND payment_date >= '2026-12-07'
    GROUP BY sumber, status
    ORDER BY sumber, status
");
echo "  vendor_payments (>= 2026-12-07):\n";
foreach ($vpStats as $v) {
    echo "    {$v->sumber} [{$v->status}]: jml={$v->jml} | total=" . $fmt($v->sum_pay) . " | {$v->min_tgl}..{$v->max_tgl}\n";
}

$poRefsC = DB::select("
    SELECT po.id, po.po_number, po.legacy_legacy_id, po.total_amount, s.perusahaan AS supp,
           i.invoice_number, i.purchase_order_ids, ap.id AS ap_id, ap.total AS ap_tot, ap.paid AS ap_paid, ap.remaining AS ap_rem, ap.status AS ap_status
    FROM purchase_orders po
    LEFT JOIN suppliers s ON s.id = po.supplier_id
    LEFT JOIN invoices i ON i.deleted_at IS NULL AND (
        (i.from_model_type LIKE '%PurchaseOrder' AND i.from_model_id = po.id)
        OR i.purchase_order_ids LIKE CONCAT('%', po.id, '%')
    )
    LEFT JOIN account_payables ap ON ap.invoice_id = i.id AND ap.deleted_at IS NULL
    WHERE po.deleted_at IS NULL AND po.legacy_legacy_id IN (11804, 11796, 11794)
    ORDER BY po.legacy_legacy_id
");
echo "  Sample PO di Bagian C.1 (11804 Sumbermetal, 11796 & 11794 Indomakmur):\n";
foreach ($poRefsC as $p) {
    if ($p->purchase_order_ids) {
        $arr = json_decode((string) $p->purchase_order_ids, true) ?: [];
        if (! in_array((int) $p->id, array_map('intval', $arr), true)) {
            continue;
        }
    }
    echo "    PO #{$p->legacy_legacy_id} ({$p->po_number}) {$p->supp} | inv={$p->invoice_number} | ap_tot=" . $fmt($p->ap_tot) . ' | paid=' . $fmt($p->ap_paid) . ' | rem=' . $fmt($p->ap_rem) . " ({$p->ap_status})\n";
}

$crStats = DB::select("
    SELECT
        CASE WHEN notes LIKE 'Pembayaran V1%' THEN 'LEGACY (Pembayaran V1)' ELSE 'NON-LEGACY V2' END AS sumber,
        status,
        COUNT(*) AS jml,
        COALESCE(SUM(total_payment), 0) AS sum_pay,
        MIN(payment_date) AS min_tgl,
        MAX(payment_date) AS max_tgl
    FROM customer_receipts
    WHERE deleted_at IS NULL AND cabang_id = 2 AND payment_date >= '2026-12-08'
    GROUP BY sumber, status
    ORDER BY sumber, status
");
echo "  customer_receipts (>= 2026-12-08):\n";
foreach ($crStats as $c) {
    echo "    {$c->sumber} [{$c->status}]: jml={$c->jml} | total=" . $fmt($c->sum_pay) . " | {$c->min_tgl}..{$c->max_tgl}\n";
}

// 6. Sanity Check Cepat Item Bagian A
echo "\n--- 6. SANITY CHECK BAGIAN A ---\n";
$cnAll = DB::selectOne("SELECT COUNT(*) AS jml, COALESCE(SUM(total),0) AS tot FROM credit_notes WHERE deleted_at IS NULL AND status='issued'");
$prAll = DB::selectOne("SELECT COUNT(*) AS jml, (SELECT COUNT(*) FROM purchase_return_items WHERE deleted_at IS NULL) AS items FROM purchase_returns WHERE deleted_at IS NULL");
$po11908 = DB::select("SELECT po.id, i.invoice_number, i.total, i.purchase_order_ids, ap.remaining, ap.status FROM purchase_orders po LEFT JOIN invoices i ON i.deleted_at IS NULL AND i.purchase_order_ids LIKE CONCAT('%', po.id, '%') LEFT JOIN account_payables ap ON ap.invoice_id=i.id AND ap.deleted_at IS NULL WHERE po.legacy_legacy_id=11908");
$so452 = DB::select("SELECT id, so_number, status, total_amount FROM sale_orders WHERE so_number = 'SO-00452' AND deleted_at IS NULL");
$impAp = DB::selectOne("SELECT COUNT(*) AS jml, COALESCE(SUM(ap.remaining_original),0) AS rem_orig, COALESCE(SUM(ap.remaining),0) AS rem_idr FROM account_payables ap JOIN invoices i ON i.id=ap.invoice_id AND i.deleted_at IS NULL WHERE ap.deleted_at IS NULL AND ap.remaining > 0 AND i.invoice_number LIKE '%IMP%'");
echo "  CN issued total: {$cnAll->jml} dok (" . $fmt($cnAll->tot) . ")\n";
echo "  Purchase returns: {$prAll->jml} dok, {$prAll->items} items\n";
echo '  PO 11908: ' . json_encode($po11908) . PHP_EOL;
echo '  SO-00452: ' . json_encode($so452) . PHP_EOL;
echo "  AP Import terbuka: {$impAp->jml} | rem_idr=" . $fmt($impAp->rem_idr) . PHP_EOL;

echo "\n" . str_repeat('=', 74) . PHP_EOL;
echo "SELESAI AUDIT READ-ONLY.\n";
