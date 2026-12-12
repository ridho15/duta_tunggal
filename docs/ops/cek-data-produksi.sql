-- Cek data V2 produksi (hanya baca). Jalankan satu per satu di phpMyAdmin (database V2), lalu kirim hasilnya.
-- Semua query SELECT, tidak mengubah data.

-- 1) Versi kode yang terpasang: 5 migration terakhir yang sudah jalan.
SELECT migration, batch FROM migrations ORDER BY id DESC LIMIT 5;

-- 2) Customer Kredit yang tertahan tagihan V1 (LEGACY) lewat jatuh tempo, 20 terbesar.
SELECT c.name AS customer, COUNT(*) AS jml_tagihan, ROUND(SUM(ar.remaining)) AS sisa
FROM account_receivables ar
JOIN invoices i ON i.id = ar.invoice_id
JOIN customers c ON c.id = ar.customer_id
WHERE ar.deleted_at IS NULL AND ar.remaining > 0 AND i.invoice_number LIKE 'LEGACY-%'
  AND i.due_date < CURDATE() AND c.tipe_pembayaran = 'Kredit'
GROUP BY c.id, c.name ORDER BY sisa DESC LIMIT 20;

-- 3) Jumlah customer per tipe pembayaran, dan berapa yang limit kreditnya masih 0.
SELECT tipe_pembayaran, COUNT(*) AS jumlah, SUM(COALESCE(kredit_limit, 0) = 0) AS limit_nol
FROM customers WHERE deleted_at IS NULL GROUP BY tipe_pembayaran;

-- 4) Status 13 SO yang dilaporkan tertahan.
SELECT so.so_number, so.status, so.approve_at, so.cashier_approved_at, c.tipe_pembayaran, ROUND(so.total_amount) AS total
FROM sale_orders so JOIN customers c ON c.id = so.customer_id
WHERE so.so_number REGEXP '(00269|00264|00263|00262|00260|00259|00256|00254|00252|00251|00250|00249|00197)$';

-- 5) Induk akun 1121 (penyebab jurnal masuk Piutang Tokopedia). Benar bila induknya 1100.
SELECT a.code, a.name, p.code AS induk_kode, p.name AS induk
FROM chart_of_accounts a LEFT JOIN chart_of_accounts p ON p.id = a.parent_id
WHERE a.code IN ('1120', '1121', '1121.01');

-- 6) Faktur penjualan V2 yang akun piutangnya 1121.01 (perlu dipindah ke 1120).
SELECT COUNT(*) AS jumlah, ROUND(SUM(i.total)) AS nilai
FROM invoices i JOIN chart_of_accounts a ON a.id = i.ar_coa_id
WHERE a.code = '1121.01' AND i.invoice_number NOT LIKE 'LEGACY-%' AND i.deleted_at IS NULL;

-- 7) Gudang entitas lain yang masih aktif.
SELECT kode, name, status FROM warehouses
WHERE deleted_at IS NULL AND (name LIKE '%KENARI%' OR name LIKE '%NEPELINDO%' OR name LIKE '%DAYA GAS%');
