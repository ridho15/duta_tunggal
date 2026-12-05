# HANDOFF — Duta Tunggal ERP (state as of 3 Des 2026)

> **Next session: read this file completely before doing anything.** It replaces the conversation history.
> It is function-focused on purpose: no client data, passwords, server addresses or personal details belong here.
> Update the "Status" and "Open items" sections at the end of every session (commit + push).

---

## 0. Start-of-session checklist

1. `git fetch origin claude/sweet-maxwell-th20g8 && git status` — work only on branch **`claude/sweet-maxwell-th20g8`**.
2. Read `CLAUDE.md` (SDLC rules) and this file. Domain background: `docs/FUNGSI-SISTEM-ANALIS.md`, `docs/PEMAHAMAN-SISTEM.md`.
3. Start the database if tests fail with "Connection refused": `service mariadb start` (it stops on its own in this container).
4. Check section 9 (open items) — some are waiting on the client's answers.

## 1. Working rules (from the user, still in force)

| Rule | Detail |
|---|---|
| Branch / push | Commit on `claude/sweet-maxwell-th20g8`; `git push -u origin claude/sweet-maxwell-th20g8`. **No pull request** unless asked. |
| Commit trailer | Every commit message ends with the two lines `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>` and `Claude-Session: <session link>` (the harness supplies the link). |
| Stop hook | The session cannot end with uncommitted changes — commit + push, or park unverified changes outside the repo. |
| People | Requests come from **Ko Handy** (owner) and his accountant. Always write "Ko Handy", never "Bapak". |
| Message format | User usually wants replies as **short WhatsApp (WA) text**, Indonesian: one for Ko Handy (business language), one for the developer (deploy steps). |
| Safety | Never type a client password; never permanently delete client data; no personal/client details in external requests or committed docs. |
| UI work | Use the anti-slop skill (github.com/miqdadbadjuber/anti-slop) "during" building: readable at a glance, semantic Tailwind, mobile width works. |
| Engineering (CLAUDE.md) | Minimal diff, no placeholders, explicit errors with **cause + solution** text, UI contracts: server pagination, async combobox (`<x-searchable-select :remote-url>`), single alert, confirm modal (`<x-confirmation-modal>`). |
| ElevenLabs | If ever used: never retry a generation call. |

## 2. Stack & environment facts

- Laravel 12 (12.74 after the 29 Nov security update), Blade + Alpine.js, Tailwind, MySQL 8 in production (Docker), MariaDB in this container.
- UI/labels/messages are Indonesian. Money: IDR; PPN 12% × DPP Nilai Lain (11/12) = 11% effective (`app/Support/LineAmounts.php`).
- Production runs Docker (`docker-compose.duta-tunggal.yml`). **Not yet deployed:** everything from 27 Nov onward (see section 8).
- Test databases: `duta_tunggal_test`, `duta_tunggal_test_2` … `_11` (one process per DB). Demo DB for browser checks: `duta_tunggal_demo_test`.
- Web rate limit 60 req/min → browser crawlers wait ~1.1 s between pages.
- Pest cannot load tests from a path containing a folder that **starts with a digit** (e.g. scratchpad worktrees). Run tests from `/home/user/duta_tunggal` or a worktree under `/home/user/<name>`; reuse vendor with `cp -al vendor <worktree>/vendor`.
- Browser screenshots in this container: Alpine/CDN assets are blocked by the network proxy, so pages render without Alpine unless CDN requests are routed to local files (Playwright `context.route` → `node_modules`). Without that, `x-for`/`x-text` content appears empty — not an app bug.
- `php artisan tinker --execute=...` must get `< /dev/null` or it hangs waiting for stdin.
- `composer install` may refuse because of a mode-only change in `vendor/nesbot/carbon`: use `COMPOSER_DISCARD_CHANGES=true composer install`.
- Disk allowance is small (~11 GB free after cleanup). Remove old worktrees/scratch copies when done.

## 3. Testing & regression

- Single file: `DB_DATABASE=duta_tunggal_test php artisan test tests/Feature/...Test.php`
- Full suite per file, 6 in parallel (~35 min):
  ```bash
  find tests -name '*Test.php' | sort > /tmp/all.txt && split -n r/6 -d /tmp/all.txt /tmp/part
  for i in 0 1 2 3 4 5; do db=duta_tunggal_test$([ $i -gt 0 ] && echo _$((i+1))); scripts/regression/run-by-file.sh $db /tmp/part0$i /tmp/res$i.txt & done; wait
  cat /tmp/res*.txt | sort > /tmp/after.txt
  scripts/regression/compare.sh scripts/regression/baseline-2026-11-29.txt /tmp/after.txt
  ```
- Baseline `scripts/regression/baseline-2026-11-29.txt`: 486 files, **0 failing files** (after the 29 Nov test-fix round). Any failure in a later run is new: run that file alone first (leftover data in shared test DBs can cause one-off failures), then compare with the previous commit in a worktree.
- Test-writing rules learned in the fix round: never rely on `User::first()` / `Product::first()` / leftover rows — create fixtures with the needed role, branch (`cabang_id`, CabangScope hides other branches) and fixed prices (minimum-price rule `ProductPriceLimitation`); set stock with `stkSetStock` (products auto-create one stock row per warehouse); `purchase_order_currencies.nominal` is the IDR rate (1 for IDR), not an amount; the DB-name guard is `toStartWith('duta_tunggal_test')`.

## 4. Feature map (what exists and where)

### 4.1 Access checklist (Peran & Hak Akses) — 27 Nov
- Catalog `config/access.php` (pages → actions → route names → legacy permissions). Keys are Spatie permissions prefixed `akses:`; sentinel `akses:__diatur` marks a configured role.
- `App\Support\Access::keyForRoute` (export suffix → `route_overrides` → `shared_prefixes` → exact → longest prefix). Middleware `EnforceAccess`; `.view` keys on detail routes only need any key on the page.
- Defaults `App\Support\AccessDefaults` (+ `database/data/access_default_views.php`, `default_from`, `default_all`, `manager_actions`). Unknown roles get all pages. Users with no roles and no overrides are unmanaged.
- **The checklist only narrows**: legacy controller/policy rules still apply (no Gate::before bypass). Saving keys also grants mapped legacy permissions (`AccessManager`).
- Master data restricted to manager-level roles; export/import (CSV/Excel) only Owner/Super Admin.
- Adding a new page: add it to `config/access.php`, a migration that grants the keys to configured roles (pattern: `2026_11_28_100003_grant_payment_request_access.php`, `2026_12_01_100001_landed_cost_v2.php`), and a sidebar entry in `resources/views/layouts/partials/sidebar.blade.php` using `$can('route.name')`.

### 4.2 Cash/receipt vouchers & customer deposit (titip dana) — 27 Nov
- Receipt vouchers printed by the cashier who recorded them; Finance Manager/Owner print all.
- Titip dana tab, deposit voucher, "Bukti Pemakaian Saldo Titip"; deposits carry payment date/method/reference/branch.

### 4.3 Pusat Laporan (Report Center) — 28 Nov
- `ReportCenterController::REPORTS`, services `app/Services/Reports/Center/{SalesDetailReport,SoldStockReport,ProductStockList}.php`, views `resources/views/laporan/pusat/*`. More reports will follow: add to `REPORTS` + a service + view.

### 4.4 Permintaan Bayar (non-goods payment request) + digital signatures — 28 Nov
- `ExpenseRequest` draft → submitted → approved → paid (+ rejected/cancelled). Approvers by amount via `ApprovalRule::TYPE_PAYMENT_REQUEST` (≤5 jt managers; above → Finance Manager; Owner/Super Admin always). Payers: Kasir, Finance Manager, Accounting, Admin Keuangan, Admin. Paying creates a CashBankTransaction + journal; voucher PDF with signatures.
- Signatures: table `document_signatures` (snapshot copy), `SignatureService`, traits `HasSignatures`/`SignsOnCreate`; applied to PO approval, cash-bank, vendor payment, receipt vouchers. User draws own signature at "Tanda tangan saya" (`signature.edit`).

### 4.5 Ops / SaaS readiness — 29 Nov (nothing here changes app behaviour unless configured)
- `ops/backup/*`: daily dump + hourly binlog sync, GFS retention (LTR), PITR restore into a **new** DB, monthly automated restore test. Docs: `docs/ops/DR-PLAN.md`, `docs/ops/SECURITY-BASELINE.md`, `docs/ops/OBSERVABILITY.md`, overview `ops/README.md` (16 keywords → status).
- `GET /api/ops/health` (404 unless `HEALTH_TOKEN` set), `SecurityHeaders` middleware (HSTS opt-in), `php artisan ops:security-check` (config, weak DB password, `.env` perms, web-shell scan, optional ClamAV), scheduler heartbeat. Config `config/ops.php`.
- CI `.github/workflows/security.yml` (composer/npm audit, gitleaks, dangerous-function grep). Dependencies updated (remaining advisories: phpunit, psysh — dev only).

### 4.6 Accounting changes from Ko Handy's purchase/sales sketch — 29 Nov
Client answers (WA): landed cost absorbed proportional to value then per qty; sold portion → HPP; third-party PPN → vendor AP not HPP; vendor AP = cost + PPN, PPh 23 only withheld at payment; non-HPP lines → chosen expense account; rate = goods transaction rate; ongkir entered at Sales Invoice, in DPP + PPN, same sales account, charged once; new invoices only.

**a. Ongkir on Sales Invoice** (`57605f17`)
- Columns `invoices.shipping_dpp`, `invoices.shipping_tax`. `SalesInvoiceController::store` → `shippingAmounts()`; ongkir no longer prefilled from SO `shipping_cost`.
- Journal `InvoiceObserver::executeSalesInvoicePosting`: Cr first item's `product.sales_coa_id` (else default revenue) + PPN Keluaran. Old invoices (shipping_dpp = 0) keep `other_fee` → expense 6100.02.
- Shown in invoice page ("termasuk Ongkos Kirim"), PDF line "Ongkos Kirim", `SalesReportService::invoiceRow` (dpp/ppn).
- Limitation: credit notes cannot refund ongkir of new-style invoices (`CreditNoteService::creditableShipping` = 0).
- Tests: `BladeSuratJalanInvoiceWorkflowTest::test_ongkir_faktur_*`, `tests/Audit/Sales/SalesCycleAuditTest` B1/C1 updated to the new rule.

**b. PPh 23 withheld at vendor payment** (`d0324119`)
- Columns `vendor_payment_details.pph23_amount`, `vendor_payments.pph23_total`; form field `pph23[invoice_id]` on create/edit; validation in `VendorPaymentController::pph23Allocations` (< amount, not with Deposit).
- Journal `LedgerPostingService::postVendorPayment`: Dr Hutang Dagang (full) / Cr Kas-Bank (net) / Cr `config('coa.pph23_payable')` = 2120.02. AP is cleared by the full amount.
- Test: `BladeVendorPaymentWorkflowTest::test_pph23_*`.

**c. Landed cost v2** (1 Des 2026, spec `docs/sdlc/SPEC-landed-cost-v2.md`; replaces the v1 GR-based "Biaya Landed Cost" menu, which was never deployed: v1 tables/routes/views/tests removed, migration `2026_12_01_100001_landed_cost_v2.php` drops `landed_cost*` and the old access keys)
- Tables `purchase_costs` (1 row = 1 REF, `REF-YYYYMM-####`, source `supplier` | `third_party`, `purchase_cost_bill_id`), `purchase_cost_allocations` (per invoice item: share, absorbed, per pcs, stock/sold split, cost_price before/after), `purchase_cost_bills` (`TBV-YYYYMM-####`). Models `PurchaseCost*`, service `App\Services\PurchaseCostService`, controllers `Pembelian\PurchaseCostController` (Step 2), `Pembelian\PurchaseCostBillController` (Step 3). Account **2100.20 Biaya Pembelian Belum Ditagih** = `config('coa.purchase_cost_unbilled')` (created by the migration, also in ChartOfAccountSeeder).
- Absorption basis = purchase invoice items (subtotal × invoice rate); share = amount ÷ total amount; per pcs = absorbed ÷ qty; last item takes the rounding rest. AVERAGING: absorbed → Dr Persediaan + `cost_price = (cost × on-hand + absorbed) / on-hand` (4 dp, global on-hand); product with stock 0 → Dr HPP.
- Step 1 (purchase invoice create/edit, `fees[]` rows → `other_fee` JSON with `masuk_hpp`): supplier AP unchanged (includes fees). `LedgerPostingService::postInvoice` posts flagged fees Dr 2100.20 instead of 6100; `PurchaseInvoiceAccountingService::finaliseInvoice` then calls `PurchaseCostService::postSupplierFees` (one REF per fee, Dr Persediaan/HPP / Cr 2100.20, once per invoice). Fees without the flag (old invoices, API scalar `other_fee`, "tidak masuk HPP") keep the old expense posting; asset-PO invoices never absorb. Already-posted invoices are not re-posted.
- Step 2 (invoice detail page, section "Biaya pembelian (landed cost)", route `pembelian.invoices.costs.store|cancel`, access action `pembelian.invoices.costs`): third-party cost without vendor, IDR or invoice currency at invoice rate, masuk HPP or chosen expense account; posted immediately Dr Persediaan/HPP (or expense) / Cr 2100.20. Only while the invoice is posted and not LUNAS (`blockReason`). Shows REF list with billed status, the sketch absorption table and HPP rata-rata before → after.
- Step 3 menu Pembelian → **Tagihan Biaya Vendor** (`pembelian.cost-bills.*`, `/pembelian/tagihan-biaya-vendor`): vendor (async combobox) + 1..n unbilled third-party REFs (async REF picker) + PPN (helper 12% × 11/12) → Dr 2100.20 per REF + Dr 1170.06 / Cr 2110; creates `Invoice` (`from_model_type = PurchaseCostBill`, supplier_id = vendor) + `AccountPayable` + ageing, payable in Pembayaran Hutang (PPh 23 at payment). A REF can be billed once (row lock). Not in `Invoice::sales()`.
- Cancel: bill only while unpaid (reversal, invoice cancelled, AP closed, REFs unbilled again); third-party REF only when unbilled and invoice not LUNAS (reversal; cost_price lowered for stock still on hand, the part already sold credited to HPP); supplier REFs are cancelled together with the purchase invoice (invoice cancel is blocked while third-party REFs are active).
- Test: `tests/Feature/Purchasing/LandedCostV2Test.php` (9 tests: sketch numbers, Step 1 HPP vs expense, draft edit, averaging, LUNAS block, multi-REF bill + PPN + PPh 23 payment, double billing, cancel bill / REF, invoice cancel, access).

### 4.7 Dashboard Owner (Ko Handy 29 Nov: "ringkas, termasuk persetujuan")
- `DashboardController::executiveDashboard` (OWN/FIN) → `App\Services\Dashboard\ExecutiveDashboardService` + `PendingApprovalService`, view `resources/views/dashboard/executive.blade.php`. Operational (staff) dashboard unchanged.
- Sections: Menunggu keputusan Anda (per user, not cached; 12 types: SO, penawaran, PO, OR, permintaan bayar, retur penjualan/pembelian, retur DO, penyesuaian stok, stock opname, pindah stok, mutasi aset; each gated by `Access::allowsRoute(<approve route>)` + the controller's own rule), Uang (kas/bank from ledger on `ChartOfAccount::cashBank()` + opening balance like Neraca, AR, AP ≤ 7 days), Laba bulan ini (`IncomeStatementService::getSummary`, vs same dates last month), Perlu dicek (stock < min, SO not yet in DO, SJ not invoiced). All mock fallbacks removed. **1 Des 2026 update:** "Setujui" and "Tolak" directly on every row (all types except opname reject = recount, on its page; PO / asset transfer "Tolak" = existing cancel route). Forms post to the existing approve/reject routes with `return_to=dashboard`; `App\Http\Middleware\ReturnToDashboard` (web group) sends the redirect back to the dashboard, fixed value only (no open redirect). Approve reason required only for SO credit-limit / COD cases (server rule). Layout: one key-figure strip (kas, piutang, hutang, laba kotor), approvals list scrolls inside its box (max-h 26rem), Perlu Dicek + Saldo Rekening on the side, Laba Rugi table below.
- Test: `tests/Feature/Dashboard/OwnerDashboardTest.php`.

### 4.8 Pusat Laporan > Gambaran Usaha (owner reports) + sales invoice → SO link — 29 Nov
- `OwnerReportController` (routes `laporan.ringkasan-bisnis.index`, `laporan.laba-produk-customer.index`, `laporan.stok-lambat.index`), services in `app/Services/Reports/Center/{BusinessSummaryReport,ProfitabilityReport,SlowStockReport}.php`, views `resources/views/laporan/pusat/{ringkasan-bisnis,laba-produk-customer,stok-lambat}.blade.php`. Access: default for roles that can open Laporan Keuangan (migration 100005).
- Ringkasan Bisnis: P&L from `IncomeStatementService::getSummary` (same as Laporan Keuangan) for the month vs same-length period last month and last year; position (kas/bank ledger, AR, AP ≤ 30 days, stock value, AR days, stock days) only for the current month (no historic AR/AP/stock snapshots); 12-month trend.
- Laba per Produk & Customer: invoice_items of all sales invoices, sales = item subtotal (DPP, no PPN/ongkir, before credit notes), HPP = `cogs_amount` or qty × current cost_price (flagged estimate).
- Modal Tertahan di Stok: on-hand qty × cost_price grouped by days since last sales-invoice date.
- **Sales invoice source bug fixed:** Blade invoices (since 20 Oct) are stored with `from_model_type = SuratJalan`; Laporan Penjualan and Detail Penjualan only read `SaleOrder` invoices. New column `invoices.sale_order_id` (auto-filled on create via SO / SJ→DO→SO, backfilled by migration 100004), `Invoice::sales()` scope, `Invoice::saleOrderIdSql()` (fallback to from_model_id for direct inserts / legacy import). Use these in any new sales query; never filter only `from_model_type = SaleOrder`.
- Design rules for screens: `docs/sdlc/antislop-rules.md` (anti-slop, during mode) — real data only, empty states with cause + action, no em dash, mobile 390px. New Tailwind classes need `npm run build`.

### 4.9 Ekspor Faktur Pajak (Coretax) — 1 Des 2026
Ko Handy: "upload (multiple) Faktur Pajak ke Coretax: filter single/multi, filter tanggal", format = the client's GABUNGAN template.
- Menu Penjualan → **Ekspor Faktur Pajak** (`penjualan.coretax.index` GET `/penjualan/faktur-pajak-coretax`, `.download` POST `/unduh`, `.settings` POST `/pengaturan`), `Penjualan\CoretaxExportController`, service `App\Services\Coretax\CoretaxFakturExport`, view `resources/views/penjualan/coretax/index.blade.php`. Access page `penjualan.coretax` (view / download / settings, `default_from` Invoice Penjualan); migration `2026_12_01_100003_coretax_faktur_export.php` grants it to configured roles that have `penjualan.invoices.view` (Accounting / Finance Manager do not have that by default: tick in Peran & Hak Akses). Download/settings also require the page's view key.
- List: `Invoice::sales()`, `tax > 0`, not draft/cancelled, invoice date range (default this month), cabang (all-branch users), "Hanya yang belum diekspor". Server pagination 25; each row Siap / Data kurang (+ reasons with link to the master page). Download: selected rows or "Unduh semua yang siap" (blocked ones skipped); explicit selection with a blocked faktur is refused. Max 500 per download; Multi requires one seller NPWP.
- Mode **Multi** = one .xlsx `Faktur_SL{yyyymmdd}-{N}faktur.xlsx`; **Single** = `Faktur_SL{yyyymmdd}-{invoice no, / → -}.xlsx`, more than one → `.zip` of those. yyyymmdd = export (download) date.
- File: sheet Faktur (A1 "NPWP Penjual", C1 seller NPWP, header row 3, data from row 4: Baris "01".. text, Tanggal dd/mm/yyyy text, Normal, Kode Transaksi "04" for 12% else "01", Referensi = invoice number, ID TKU = NPWP + 000000, TIN, IDN, Nama = customer perusahaan else name, alamat, email; last row END). Sheet DetailFaktur (Baris = faktur index number, A/B, Kode Barang = `products.coretax_code` or 000000, nama, satuan = `unit_of_measures.coretax_code`, Harga = DPP ÷ qty, Diskon 0, DPP = `invoice_items.subtotal`, DPP Nilai Lain = round(DPP × 11/12) (other rates: DPP), Tarif, PPN = round(`invoice_items.tax_amount`), PPnBM 0; END). New-style ongkir (`shipping_dpp/shipping_tax`) = jasa line "B" "Ongkos Kirim" with the unit code from AppSetting `coretax_ongkir_unit_code` (set on the page). Old-style `other_fee` is not in DPP and not exported.
- Data fields: `products.coretax_code` (6 digits, Master Produk), `unit_of_measures.coretax_code` (UM.xxxx, Master Satuan + column in list), `cabangs.npwp` (field added to Master Cabang form; fallback AppSetting `company_npwp`, same as the printed invoice), `customers.nik_npwp/address/email`, `invoices.coretax_exported_at` (set on download with a query-builder update: no model events, no journal change; re-export allowed).
- Blocks (no invented data): seller NPWP missing/not 15-16 digits; buyer customer not linked, NIK/NPWP not 15-16 digits (15 → leading 0), address empty; unit without Coretax code; ongkir without unit setting; foreign-currency invoice; line without qty/PPN; Σ line PPN ≠ invoice PPN (> Rp 1).
- Test: `tests/Feature/Sales/CoretaxExportTest.php` (5 tests: workbook cells/types/values multi, single xlsx + zip, blocks, settings + master fields, access).

### 4.10 Multi cabang / multi gudang per user — 3 Des 2026
- Ko Handy: a user can manage more than 1 branch/warehouse but not all. `users.cabang_id` / `users.warehouse_id` stay the **main** one (default for new documents, POS, journal branch); extra ones live in pivots `cabang_user` and `user_warehouse` (migration `2026_12_03_100001`).
- `User::cabangIds()` / `warehouseIds()` (main + extra, read with `DB::table` so CabangScope does not recurse), `extraCabangIds()`, `syncAssignments()` (empty main → first extra becomes main), `seesAllCabang()`, `canAccessCabang()` uses the list.
- Every branch filter that used `$user->cabang_id` now uses `whereIn(..., $user->cabangIds())`: `CabangScope`, Product/StockOpname scopes, list controllers, report services, API pickers. Rule for new code: **never filter by `$user->cabang_id`; use `cabangIds()`** (keep `cabang_id` only as a default value).
- Single-branch reports (Laporan Keuangan, Gambaran Usaha, Coretax, Dashboard Owner) let a restricted user pick one of their branches; "Semua cabang" is hidden for them. Pusat Laporan detail reports: "Semua cabang" = all assigned branches.
- Warehouse screens (`HpWarehouse`, Siapkan & Kirim, picking list): options = assigned warehouses (explicit assignment wins over branch scope); exactly 1 warehouse = locked as before; URL `warehouse_id` outside the assignment is ignored / 403.
- Form: Pengaturan > Pengguna, section 3: "Cabang Utama/Gudang Utama" + "Cabang Tambahan/Gudang Tambahan" (`<x-multi-check-select>`). Test: `tests/Feature/Settings/UserMultiCabangWarehouseTest.php`.
- Not done (pre-existing, same as before): store endpoints do not reject a `cabang_id` outside the user's branches when posted manually; forms only offer the user's branches.

### 4.11 Mutasi: terima dengan qty berbeda — 4 Des 2026
- Receive modal (Pindah Stok > detail > "Terima di Gudang Tujuan") has a "Qty diterima" per item (default = qty dikirim, 0..dikirim; over-receive rejected) and "Alasan" (required when anything is short). Only the received qty moves transit → destination.
- Shortage stays in the transit warehouse; the transfer stays "Dikirim" until each short line is decided ("Selisih menunggu keputusan" on the shipment): **Kembalikan ke Gudang Asal** (transit → origin warehouse/rak, movements leg `kembali`) or **Catat sebagai Kerugian** (`adjustment_out` from transit, leg `hilang`, value = unit value at shipping).
- Journal (`syncInterBranchJournal`, same source): inter-branch value = shipped − returned − lost; loss = Dr HPP / Cr Persediaan on the **sending** branch (also for same-branch transfers).
- Columns: `stock_transfer_shipment_items.received_quantity`, `shortage_resolution`, `shortage_resolved_at/_by`, `shortage_note`; `stock_transfer_shipments.receive_note` (migration `2026_12_04_120001`). Old shipments: `received_quantity` null = received in full.
- Access: tick `gudang.transfer.resolve` "Putuskan Selisih Terima" (legacy `response stock transfer`). Ko Handy 4 Des: **only Owner / Super Admin / Inventory Manager** (+ copies via base_role), via `config('access.limited_actions')` (not in defaults, cannot be ticked for other roles, controller 403 via `StockTransferController::mayResolveShortage`); migration `2026_12_04_130001` removed the tick from other roles (logged). Loss charged to the sending branch: confirmed. Test: `tests/Feature/Gudang/StockTransferReceiveShortageTest.php`.

## 5. Key accounts (codes used by code/config)
1112.01 Kas/Bank default · 1120 Piutang · 1140.10 Persediaan · 1140.20 Barang Terkirim · 1170.06 PPN Masukan · 2100.10 Pembelian belum ditagih · 2100.20 Biaya pembelian belum ditagih (landed cost REF) · 2110 Hutang Dagang · 2120.02 Hutang PPh 23 · 2120.06 PPN Keluaran · 2160.04 Deposit Pelanggan · 4000 Penjualan · 5100.10 HPP · 5160 Selisih Pembelian · 6100.02 Biaya Pengiriman (old-style ongkir). Mapping: `config/coa.php`, Pengaturan Akuntansi (`AccountingSettings`).

## 6. Deploy procedure (developer runs it on the server)
`git pull` → `composer install --no-dev` → `php artisan migrate` → `npm ci && npm run build` → `php artisan optimize:clear`. After deploy: one Sales Invoice with ongkir, one purchase invoice with a "masuk HPP" fee + one REF + one Tagihan Biaya Vendor, one vendor payment with PPh 23. Ops extras (backup cron, health token, security check): `ops/README.md`.

## 7. Repository housekeeping notes
- Root files `duta-tunggal-kode-*.zip`, `duta-tunggal-restore-kit-*.zip`, `duta-tunggal-riwayat-git-*.bundle` are local backups, excluded via `.git/info/exclude` — do not commit or delete without asking.
- `.claude/worktrees/agent-a3d152cad12af1ff9` is an old agent worktree with **uncommitted changes** (its last commit is merged). Do not delete without reviewing/asking.
- Purchase invoice supplier fees (`other_fee`): rows flagged "masuk HPP" (landed cost v2) go to 2100.20 and are absorbed; unflagged rows (old invoices, "tidak masuk HPP") still post to expense 6100.

## 8. Status (end of 5 Des 2026)
- Test-fix round done: the 82 long-failing test files were triaged (5 parallel groups); all fixed — real bugs fixed in app code (see §9 item 5), outdated tests updated to the current rules, 2 obsolete test cases deleted (removed Filament grouped-journal route; auto-invoice on SO completion). Full suite: 484 files, 0 failing.
- All work above is committed and pushed (HEAD includes `72b032ae` + this handoff). Full regression vs previous run: no new failures.
- **Not deployed** to production yet. WA with deploy steps was given to the user for the developer.
- Owner dashboard rebuilt (4.7, merged) and owner reports added (4.8); sales reports now include Surat Jalan invoices. Deploy needs `php artisan migrate` (migrations 100004 sale_order_id, 100005 report access) and `npm run build`.

- 1 Des 2026: landed cost v2 built (§4.6 c), committed on an agent worktree branch for review/merge. Also fixed: purchase invoice create/edit pages had a double quote inside a JS comment in the Alpine `x-data` attribute (`("1.576.600,50" ...)`), which cut the attribute and broke the whole form in the browser (no supplier/GR loading, buttons dead); Feature tests could not see it. Deploy needs `php artisan migrate` (100001 landed cost v2) and `npm run build`.

- 1 Des 2026: Ekspor Faktur Pajak (Coretax) built (§4.9), committed on an agent worktree branch for review/merge. Deploy needs `php artisan migrate` (100003) and `npm run build`; after deploy fill NPWP per cabang, Kode Satuan Coretax per satuan and the ongkir unit code on the page.

- 1 Des 2026 (end): landed cost v2, Coretax export, Surat Jalan PDF redesign, No. PO Customer + Jumlah Paket are all merged on `claude/sweet-maxwell-th20g8` and pushed. Full regression: 487 files, 0 failing (2 flaky runs traced to `CabangFactory` kode `CBG-###` collisions, widened to 5 digits). **Deployed to the DT server 1 Des 2026** (developer confirmed; all migrations up to 2026_12_01_100003 show Ran, batches 47-53). After deploy, data still to fill: NPWP per cabang, Kode Satuan Coretax per satuan, ongkir unit code on the Coretax page.

- 1 Des 2026 (late): owner dashboard gets Setujui/Tolak on every row (§4.7). Anti-slop copy pass on ALL screens (owner: "deskripsi terlalu panjang / seperti AI"): rules in `docs/sdlc/antislop-rules.md` → "Copy rules for every screen"; titles only, no explanatory subtitles/boxes, one-sentence empty states, no decorative uppercase/emoji/em dash. PDFs/prints untouched. Fixed on the way: JS error on invoice/SJ create when nothing to bill; fake hardcoded rack label on picking cards. Full regression: 487 files, 0 failing. Not deployed yet (deploy = git pull, npm run build, optimize:clear; no new migrations). Demo DB note: 9 leftover journal rows reference the removed v1 `App\Models\LandedCost` and make Jurnal page 500 on the demo DB only (prod never ran v1).

- 2 Des 2026: owner created role "Operasional Umum" (copy of Admin, note "umum", 120 of 258 keys; no Keuangan except Permintaan Bayar, no approvals). Fixed: Admin-based copies without Kas & Bank / Laporan Keuangan access saw the owner dashboard (cash, AR/AP, profit) — now they get the task home page (`DashboardController::index`); SO list "Approve" link now follows `penjualan.so.approve`. Tutorial video for this role made on the demo DB (role recreated from screenshots; demo user `operasional`). Deploy: `git pull` + `php artisan optimize:clear`, no migration.

- 2 Des 2026 (later): A-Z tutorial flow for "Operasional Umum" scripted end to end on the demo DB (OR > PO > GR > SPK > MI > Produksi > QC > Penawaran > SO > DO > Siapkan & Kirim > SJ > Faktur > Coretax > Terima Pembayaran > Pindah Stok > Opname > Penyesuaian > Permintaan Bayar > Laporan). Bugs found and fixed on the way: PO "Simpan & Setujui Langsung" bypassed `pembelian.po.approve` (now guarded + self-approve limit check); PO from OR could not be approved ("sisa Order Request 0") because PO store counted OR qty as fulfilled; PO warehouse list used `status='active'` (warehouses use 1/0); OR currency dropdown lost its selection; quotation cabang default; Siapkan & Kirim defaulted to another cabang's warehouse and listed inactive ones; invoice from SJ showed the wrong SO number (`from_model_id` = SJ id read as SO id); SJ page showed signer user id; receipt journal table read non-existent columns; stock adjustment avg cost with 4 decimals blocked Save (`step=0.01`); topbar showed "Beranda" on pages using `@section('title')`. Deploy: `git pull` + `php artisan optimize:clear`, no migration.
- 3 Des 2026: multi cabang / multi gudang per user (§4.10). Deploy: `git pull` + `php artisan migrate --force` (new tables `cabang_user`, `user_warehouse`) + `php artisan optimize:clear`. Existing users unchanged until an admin adds extra branches/warehouses.
- 4 Des 2026: bug — "Konfirmasi Stok DO" (Siapkan & Kirim) and "Kirim" (Perintah Kirim DO) looked ticked for many roles but the server still applied the old rule (`DeliveryOrderController::canRespond`: Super Admin/Owner/Admin/Checker or permission `response delivery order`) → 403 for e.g. Warehouse Staff copies. Fix: both actions now map to legacy permission `response delivery order` (`config/access.php`), so ticking = really allowed. Data migration `2026_12_04_100001` (decision: option 1): roles that could already do it unchanged; warehouse roles (Checker, Warehouse Staff, Admin Inventory, Inventory Manager + copies) that had the tick get the permission; other roles that had the tick but could not use it lose the two ticks (logged in access history, can be re-ticked — e.g. Admin Pengiriman if it should send DOs). Deploy: `git pull` + `php artisan migrate --force` + `optimize:clear`.
- 4 Des 2026 (later): mutasi terima dengan qty berbeda (§4.11). Deploy: `git pull` + `php artisan migrate --force` + `php artisan optimize:clear`. **Deployed 4 Des 2026** (user confirmed). Defaults pending Ko Handy (§9 item 10).
- 4 Des 2026 (end): shortage decision limited to Owner / Inventory Manager (§4.11). Tester feedback #9 fixed: an SO mixing in-stock and no-stock items could not create a DO (DO store required `items.*.warehouses`, which the form does not send for items without free stock → "items.1.warehouses wajib diisi"); now those items are skipped and the rest gets a DO. Deploy: `git pull` + `php artisan migrate --force` + `optimize:clear`.
- 4 Des 2026 (end): tester "Sales Umum" could not make an SJ. Reproduced on the demo DB (role "Sales Umum" from template Sales, demo user `salesumum`, test SO-UJI-SALESUMUM / DO-GU001-20261204-01 / SJ-20261204-0001 left on the demo DB): the SO page "Langkah berikutnya → Buat Surat Jalan" linked to the SJ **list** (`penjualan.sj.index`, needs "Surat Jalan: Lihat", which Sales does not have by default) → 403. Fixed in `SaleOrderController::show`: button goes to `sj.create?so_id&do_id`, only when a DO is `confirmed` (checked by Checker, same as DO pages) and the user has "Buat SJ"; otherwise a one-line explanation. Deploy: `git pull` + `optimize:clear`, no migration.
- 4 Des 2026 (end, 2): real cause of the "Sales Umum" SJ report (prod role screenshots): the role had SJ Lihat + Buat SJ, but its DO never became ready — "Konfirmasi Stok DO" unticked, and "Siapkan & Kirim: Cek / Ubah Qty" ticked but not working (`KirimanController` still used the old rule: menu code OWN/GDG + warehouse role names) → 403. Decision (Rey, option 1): ticks saved by the Owner now really work — `Access::explicitlyGranted()` (key in a role's saved checklist or a user add-override, not defaults) passes `KirimanController` (view / process / retur) and the picking-list PDF. Migration `2026_12_04_140001`: roles that could already use the module unchanged; other roles holding those ticks lose them (logged, incl. Sales Umum on prod) so Sales/Kasir etc. do not suddenly enter the warehouse module. **After deploy the Owner must tick for Sales Umum: Siapkan & Kirim → Lihat, Konfirmasi Stok DO, Cek / Ubah Qty.** Verified on demo as Sales Umum alone: SO → DO → Konfirmasi Stok → Cek → SJ-20261204-0002. Deploy: `git pull` + `php artisan migrate --force` + `optimize:clear`.
- 5 Des 2026: OR form (create/edit) "Pilihan Rekanan / Supplier" showed only "Bebas": the list was fetched only after a product was chosen, and the dropdown search filtered only the first 25 suppliers client-side. Now the dropdown fetches from `pembelian.suppliers.search` when opened (product optional; linked suppliers + price still first) and the search box queries the server (debounced, stale replies ignored, error shown with cause + solution). Verified in browser on demo (note: OR pages load Alpine from cdn.jsdelivr.net, blocked in the dev sandbox; tests route it to a local copy). Deploy: `git pull` + `optimize:clear`, no migration.
- 5 Des 2026: Ko Handy decision — every customer must have a credit limit (Rp) and credit term (days). Master Customer create/edit now require `kredit_limit` ≥ 1 and `tempo_kredit` ≥ 1 (no more 0 / pre-filled defaults; errors say cause + fix). Existing customers are not changed: the customer list shows a banner with the count still at 0 / empty and a "Tampilkan yang belum" filter (`?kredit=belum`); rows show "Belum diisi". Over-limit sales still go through SO approval credit override (escalation). Deploy: `git pull` + `optimize:clear`, no migration. After deploy admin fills the flagged customers.

## 9. Open items
9. AR account (2 Des 2026): Pengaturan Akun > Piutang Dagang resolves to 1120 PIUTANG DAGANG, a parent; the code takes its first leaf, which is 1121.01 PIUTANG TOKOPEDIA, so every customer invoice/receipt posts AR to Piutang Tokopedia. Needs Ko Handy/accounting: create a leaf such as 1120.01 Piutang Usaha and set it in Pengaturan Akun (no code change needed).
8. Coretax export (§4.9) questions for Ko Handy: (a) ✅ file name for Single: Ko Handy 1 Des 2026, no special naming rule; keep `Faktur_SL{tanggal unduh}-{no invoice}.xlsx`; (b) ✅ official Coretax unit list received 1 Des 2026 (UM.0001-UM.0039, `config/coretax.php`); Master Satuan and the ongkir setting are now dropdowns validated against it. Admin still has to pick the code per satuan and for ongkir; (c) whether Accounting / Finance Manager should get the menu by default; (d) PPN per line = invoice PPN rounded to rupiah (matches the sample, can differ by Rp 1 from 12% × DPP Nilai Lain).
1. **Ko Handy's answers on the 3 landed-cost / ongkir assumptions:**
   a. ✅ Answered 1 Des: averaging (see item 6), FIFO assumption dropped.
   b. ✅ Confirmed (29 Nov) — handling/freight from the goods supplier is entered via Biaya Landed Cost (vendor = goods supplier); the purchase-invoice "Ongkos Kirim/Biaya Lain" field stays expense.
   c. ✅ Confirmed (29 Nov) — ongkir is entered only at Sales Invoice; SO `shipping_cost` is not used for invoices. Done 29 Nov: the ongkir field is removed from the SO form; old SOs keep their stored `shipping_cost` (shown as "Ongkos kirim (SO lama)" only when > 0, preserved when a draft is edited). API still accepts `shipping_cost` for compatibility.
2. Server security findings for the developer (documented in `docs/ops/SECURITY-BASELINE.md` §2): `docker-compose.override.yml` sets `APP_DEBUG=true`/`APP_ENV=local`; MySQL port published on all interfaces; default password fallbacks in compose; `.env` permissions. Install backup cron + offsite copy.
3. Possible follow-ups not requested yet: credit note for new-style ongkir; landed cost PDF/print; more Pusat Laporan reports (client said more will come); 2FA / Cloudflare WAF (needs cost decision).
4. Business questions raised while fixing the old failing tests (29 Nov, test-fix round) — code follows the option marked ✔ until Ko Handy decides:
   a. SO approval when an item carries only `warehouse_id` and stock is short: ✔ not blocked at approval (FUNGSI §4: stock checked at DO). The 13 Nov branch in `SalesOrderService::assertAllocationStock` was removed. Alternative: block (revert c78e1b92 app part).
   b. `DeliveryOrder` delete guard blocks `sent`/`completed` but NOT `received` → a received DO can still be deleted (stock returns, journals removed). Recommend adding `received`; not changed yet.
   c. `sales:resync-so-status` no longer corrects old SOs wrongly marked `completed` (12/20 sent). Accept, or add a one-off `--include-completed`.
   d. Self-pickup ("Ambil Sendiri"): ✔ stock leaves only via DO/SJ, never when the SO is completed. `docs/PEMAHAMAN-SISTEM.md` still describes the old rule.
   e. Quotation API with unit price 0: ✔ auto-filled from product sell price, then min-price checked. Alternative: reject 0.
   f. Foreign-currency SO invoiced from Surat Jalan: `SalesInvoiceLineBuilder::fromFormItems` copies SO unit price without IDR conversion — needs a decision on invoice currency. Not changed.
   g. PO completion only counts receipts visible to the user's branch (CabangScope) → a user of another branch finishing QC leaves the PO `approved`. Option: count receipts regardless of branch.
   h. Order request mixed approve/reject sets header `partial`, label "Diproses Sebagian" (= partly received). Option: show `approved` or add a "partly approved" status.
   i. Delete rights: tests now follow `RoleSeeder` (Owner/Super Admin + `access.master_data_roles`, incl. Admin & Sales Manager). If Admin/Sales Manager must not delete, change RoleSeeder.
6. ✅ Landed cost = AVERAGING (Ko Handy 1 Des 2026): the whole cost raises the average cost of stock still on hand and shows up in later sales; past sales are not changed. Only when a product has no stock left does its share go straight to HPP. Assumption 1a (FIFO) is superseded.
   ✅ Built as landed cost v2 (1 Des 2026, §4.6 c) from the updated sketch (SKETCH_PEMBELIAN_UPDATED_30_NOV_2026): costs on the purchase invoice (D/E from the goods supplier, third-party F/G/H as REF), vendor AP only from REF (Tagihan Biaya Vendor). All confirmed by Ko Handy (1 Des 2026): (a) line B follows the formula, 1.015,38 = 1,0154/pcs (the sketch's 553,85 was a spreadsheet slip; A 11,2821 and C 56,41 match); (b) a supplier-fee REF is corrected by cancelling the purchase invoice; (c) vendor bills post directly, no draft; (d) absorption uses total on-hand stock across all branches (one moving average per product).
7. Owner dashboard follow-ups: material issue (SPK bahan) approval not listed (multi-step submit/confirm flow); credit notes have no approval step (draft → issue). Ask Ko Handy if either should appear.
5. Real bugs fixed in the test-fix round (for the developer's release notes): draft SPK delete 500 (ambiguous `status`); import-PO invoice booked PPN impor as other expense; posted customer receipt / DO delete attempt silently removed their journals; multi-item QC put "wait next delivery"/"reduce PO" rejects into the supplier return; quotation API rejected price 0 before auto-fill; admin-fee error message now has a solution.
