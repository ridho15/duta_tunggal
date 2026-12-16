<?php

declare(strict_types=1);

/**
 * Eksekusi bersih 5 butir perbaikan/sinkronisasi produksi (14 Des 2026, cabang_id=2):
 *  1. Ubah notes 27 baris stock_movements (KOREKSI-MIG-%, +428) -> "Koreksi potong ganda migrasi".
 *  2. Terbitkan Nota Kredit CR-2026-0009 (INV-20261212-0105, Rp 50.350, V1 #56670 Retur Semua) -> AR=0 & cancelled.
 *  3. Samakan pembulatan -Rp 1 pada INV-20261213-0048 (SO-00157: 835.692 -> 835.691 = V1 SL20261207-W0MD).
 *  4. Batalkan duplikat SO-00180 / INV-20261213-0037 (ganda SO-00070) & pulihkan stok prof009025 (+8) ke DUTA-K01.4.
 *  5. Terbitkan PINV + VendorPayment pp#10233 (PO-20261212-0003 / GRN-20261212-0003, Cash Cabang Rp 37.800, 12 Des).
 *
 * Guard wajib: INV-20261211-0005 (ZLKL) & INV-20261213-0040 (EKEA) TETAP aktif / tidak tersentuh.
 * Mode default: --dry-run (READ-ONLY). Gunakan --execute hanya setelah backup DB & verifikasi dry-run.
 */

$basePath = is_file(__DIR__ . '/../vendor/autoload.php') ? dirname(__DIR__) : getcwd();
require $basePath . '/vendor/autoload.php';
$app = require $basePath . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\AgeingSchedule;
use App\Models\ChartOfAccount;
use App\Models\CreditNote;
use App\Models\CustomerReturn;
use App\Models\DeliveryOrder;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use App\Models\SaleOrder;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\VendorPayment;
use App\Models\VendorPaymentDetail;
use App\Observers\VendorPaymentObserver;
use App\Services\CreditNoteService;
use App\Services\DeliveryOrderService;
use App\Services\DeliveryShipments;
use App\Services\InvoiceService;
use App\Services\LedgerPostingService;
use App\Services\PurchaseInvoiceAccountingService;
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
$rp = fn (float|int|string|null $n): string => number_format((float) ($n ?? 0), 2, ',', '.');

echo str_repeat('=', 86) . "\n";
echo 'SYNC CLEANUP V2 (cabang_id=2) | MODE: ' . ($execute ? 'EXECUTE (WRITE)' : 'DRY-RUN (READ-ONLY)') . "\n";
echo 'Waktu: ' . date('Y-m-d H:i:s') . ' | DB: ' . DB::connection()->getDatabaseName() . "\n";
echo str_repeat('=', 86) . "\n";

/** @var User|null $actor */
$actor = User::find($actorId);
if (! $actor || ! SalesInvoiceCancellation::mayCancel($actor)) {
    fwrite(STDERR, "FATAL: Actor ID {$actorId} tidak valid.\n");
    exit(1);
}
echo "Actor : [{$actor->id}] {$actor->name}\n\n";
Auth::loginUsingId($actorId);

$blocked = [];
$statuses = [];

// Guard wajib: ZLKL & EKEA aktif
$guardInvoices = ['INV-20261211-0005', 'INV-20261213-0040'];
foreach ($guardInvoices as $gNum) {
    $gInv = Invoice::withoutGlobalScopes()->where('invoice_number', $gNum)->first();
    if (! $gInv || in_array(strtolower((string) $gInv->status), ['cancelled', 'canceled'], true)) {
        $blocked[] = "GUARD {$gNum} tidak ditemukan atau tidak aktif.";
    }
}
$crZlkl = CustomerReturn::withoutGlobalScopes()->with('customerReturnItems')->where('return_number', 'CR-2026-0007')->first();
if (! $crZlkl || $crZlkl->customerReturnItems->contains(fn ($i) => $i->decision !== 'replace')) {
    $blocked[] = 'GUARD CR-2026-0007 tidak ber-decision=replace seluruhnya.';
}

// 1. Cek KOREKSI-MIG-% notes
$targetNote = 'Koreksi potong ganda migrasi';
$korStats = DB::selectOne("
    SELECT COUNT(*) AS total_rows,
           COALESCE(SUM(quantity), 0) AS total_qty,
           SUM(CASE WHEN COALESCE(notes, '') != ? THEN 1 ELSE 0 END) AS need_update
    FROM stock_movements
    WHERE deleted_at IS NULL AND reference_id LIKE 'KOREKSI-MIG-%'
", [$targetNote]);
$p1 = (int) $korStats->total_rows === 27 && abs((float) $korStats->total_qty - 428) < 0.01
    ? ((int) $korStats->need_update > 0 ? 'READY' : 'SKIP')
    : 'BLOCKED';
if ($p1 === 'BLOCKED') {
    $blocked[] = "Bagian 1: KOREKSI-MIG rows={$korStats->total_rows} qty={$korStats->total_qty} (expected 27/428).";
}
$statuses[] = "[{$p1}] 1. Notes +428 KOREKSI-MIG: {$korStats->need_update}/{$korStats->total_rows} baris -> '{$targetNote}'";

// 2. Cek CR-2026-0009 / INV-20261212-0105
$inv105 = Invoice::withoutGlobalScopes()->where('invoice_number', 'INV-20261212-0105')->first();
$cr09 = CustomerReturn::withoutGlobalScopes()->where('return_number', 'CR-2026-0009')->first();
$ar105 = $inv105 ? AccountReceivable::where('invoice_id', $inv105->id)->first() : null;
$cn09 = $cr09 ? CreditNote::where('customer_return_id', $cr09->id)->where('status', '!=', CreditNote::STATUS_VOID)->first() : null;
if (! $inv105 || ! $cr09) {
    $p2 = 'BLOCKED';
    $blocked[] = 'Bagian 2: INV-20261212-0105 atau CR-2026-0009 tidak ditemukan.';
} elseif (strtolower((string) $inv105->status) === 'cancelled' && $cn09 && $cn09->isIssued()) {
    $p2 = 'SKIP';
} elseif (! $ar105 || (float) $ar105->paid > 0.01) {
    $p2 = 'BLOCKED';
    $blocked[] = 'Bagian 2: AR INV-20261212-0105 tidak ada atau sudah ada pembayaran.';
} else {
    $p2 = 'READY';
}
$statuses[] = "[{$p2}] 2. Nota Kredit CR-2026-0009 -> INV-20261212-0105 (Rp " . $rp($inv105?->total) . ', AR rem=' . $rp($ar105?->remaining) . ')';

// 3. Cek INV-20261213-0048 (-Rp 1 rounding)
$inv48 = Invoice::withoutGlobalScopes()->where('invoice_number', 'INV-20261213-0048')->first();
$ar48 = $inv48 ? AccountReceivable::where('invoice_id', $inv48->id)->first() : null;
$inv48Item = $inv48 ? InvoiceItem::where('invoice_id', $inv48->id)->whereHas('product', fn ($q) => $q->whereRaw("LOWER(sku) = 'prof009006'"))->first() : null;
$jeAr48 = $inv48 ? JournalEntry::withoutGlobalScopes()->where('source_type', Invoice::class)->where('source_id', $inv48->id)->whereHas('coa', fn ($q) => $q->where('code', '1120'))->first() : null;
$jeVat48 = $inv48 ? JournalEntry::withoutGlobalScopes()->where('source_type', Invoice::class)->where('source_id', $inv48->id)->whereHas('coa', fn ($q) => $q->where('code', '2120.06'))->first() : null;
if (! $inv48 || ! $ar48 || ! $inv48Item || ! $jeAr48 || ! $jeVat48) {
    $p3 = 'BLOCKED';
    $blocked[] = 'Bagian 3: Komponen INV-20261213-0048 / AR / Item prof009006 / GL tidak lengkap.';
} elseif (abs((float) $inv48->total - 835691.00) <= 0.01 && abs((float) $ar48->total - 835691.00) <= 0.01) {
    $p3 = 'SKIP';
} elseif (abs((float) $inv48->total - 835692.00) > 0.01 || (float) $ar48->paid > 0.01) {
    $p3 = 'BLOCKED';
    $blocked[] = "Bagian 3: Total INV-20261213-0048={$inv48->total} atau AR paid={$ar48->paid} tidak sesuai prasyarat.";
} else {
    $p3 = 'READY';
}
$statuses[] = "[{$p3}] 3. Pembulatan -Rp 1 INV-20261213-0048 (SO-00157): " . $rp($inv48?->total) . ' -> 835.691,00';

// 4. Cek Duplikat SO-00180 / INV-20261213-0037
$so180 = SaleOrder::withoutGlobalScopes()->where('so_number', 'SO-00180')->first();
$inv37 = Invoice::withoutGlobalScopes()->where('invoice_number', 'INV-20261213-0037')->first();
$so70 = SaleOrder::withoutGlobalScopes()->where('so_number', 'SO-00070')->first();
$sj130 = $inv37 ? \App\Models\SuratJalan::withoutGlobalScopes()->whereIn('id', (array) $inv37->surat_jalan_ids)->get() : collect();
$do189 = $so180 ? $so180->deliveryOrder()->get() : collect();
$invCancelSvc = app(SalesInvoiceCancellation::class);
$shipments = app(DeliveryShipments::class);
if (! $so180 || ! $inv37 || ! $so70) {
    $p4 = 'BLOCKED';
    $blocked[] = 'Bagian 4: SO-00180, INV-20261213-0037, atau pasangan asli SO-00070 tidak ditemukan.';
} elseif (strtolower((string) $so180->status) === 'canceled' && strtolower((string) $inv37->status) === 'cancelled') {
    $p4 = 'SKIP';
} elseif ($blocker37 = $invCancelSvc->blocker($inv37)) {
    $p4 = 'BLOCKED';
    $blocked[] = "Bagian 4: INV-20261213-0037 blocked: {$blocker37}";
} else {
    $p4 = 'READY';
}
$k014StockBefore = DB::selectOne("SELECT COALESCE(SUM(qty_available),0) AS avail, COALESCE(SUM(qty_reserved),0) AS res FROM inventory_stocks WHERE deleted_at IS NULL AND warehouse_id = 19 AND product_id = (SELECT id FROM products WHERE LOWER(sku)='prof009025' AND deleted_at IS NULL LIMIT 1)");
$statuses[] = "[{$p4}] 4. Batal duplikat SO-00180 / INV-20261213-0037 (Rp " . $rp($inv37?->total) . ') & pulih prof009025 DUTA-K01.4: ' . (int) $k014StockBefore->avail . ' -> ' . ((int) $k014StockBefore->avail + ($p4 === 'READY' ? 8 : 0));

// 5. Cek pp#10233 -> PO-20261212-0003 / GRN-20261212-0003 (Cash Cabang Rp 37.800)
$po3 = PurchaseOrder::withoutGlobalScopes()->where('po_number', 'PO-20261212-0003')->first();
$grn3 = $po3 ? PurchaseReceipt::withoutGlobalScopes()->where('purchase_order_id', $po3->id)->where('receipt_number', 'GRN-20261212-0003')->first() : null;
$kasCoa = ChartOfAccount::where('code', '1111.01')->whereNull('deleted_at')->first();
$existingVp10233 = VendorPayment::whereNull('deleted_at')->where('notes', 'like', '%pp#10233%')->first();
$existingPinv3 = $grn3 ? Invoice::withoutGlobalScopes()->whereNull('deleted_at')->where('status', '!=', 'cancelled')->whereJsonContains('purchase_receipts', $grn3->id)->first() : null;
$piAccounting = app(PurchaseInvoiceAccountingService::class);
$pinvPreview = null;
if (! $po3 || ! $grn3 || ! $kasCoa) {
    $p5 = 'BLOCKED';
    $blocked[] = 'Bagian 5: PO-20261212-0003, GRN-20261212-0003, atau COA 1111.01 tidak ditemukan.';
} elseif ($existingVp10233 && $existingPinv3 && strtolower((string) $existingPinv3->status) === 'paid') {
    $p5 = 'SKIP';
} elseif ($existingPinv3 && ! $existingVp10233) {
    $ap3 = AccountPayable::where('invoice_id', $existingPinv3->id)->whereNull('deleted_at')->first();
    if (! $ap3 || abs((float) $ap3->remaining - 37800.00) > 1.0) {
        $p5 = 'BLOCKED';
        $blocked[] = "Bagian 5: PINV {$existingPinv3->invoice_number} sudah ada tapi AP remaining=" . ($ap3?->remaining ?? 'null');
    } else {
        $p5 = 'READY';
    }
} else {
    $pinvPreview = $piAccounting->expectedReceiptBackedInvoiceDataFromReceiptIds([$grn3->id]);
    $prevTotal = array_sum(array_map(fn ($x) => (float) $x['total'] + (float) ($x['tax_amount'] ?? 0), $pinvPreview['invoice_items'] ?? []));
    $dryNorm = $piAccounting->normalizeFormData([
        'purchase_receipts' => [$grn3->id],
        'purchase_order_ids' => [$po3->id],
        'supplier_id' => $po3->supplier_id,
        'cabang_id' => $cabangId,
    ]);
    $piAccounting->validateReceiptBackedCreateData($dryNorm, lockForUpdate: false);
    if (! $pinvPreview || abs($prevTotal - 37800.00) > 1.0) {
        $p5 = 'BLOCKED';
        $blocked[] = "Bagian 5: Preview PINV GRN-20261212-0003 total={$prevTotal} (expected 37800).";
    } else {
        $p5 = 'READY';
    }
}
$statuses[] = "[{$p5}] 5. Sinkron pp#10233 (PO-20261212-0003 / GRN-20261212-0003): PINV + VP Cash 1111.01 Rp 37.800,00" . ($existingPinv3 ? " (PINV ada: {$existingPinv3->invoice_number})" : '');

foreach ($statuses as $line) {
    echo "  {$line}\n";
}
echo "\n";

if ($blocked) {
    echo "--- BLOCKED ---\n";
    foreach ($blocked as $b) {
        echo "  [BLOCKED] {$b}\n";
    }
    exit(2);
}

if (! $execute) {
    echo "[DRY-RUN SELESAI] Semua guard & prasyarat lulus tanpa error. Tidak ada data diubah.\n";
    exit(0);
}

$badArBefore = (int) DB::selectOne('SELECT COUNT(*) c FROM account_receivables WHERE deleted_at IS NULL AND cabang_id = ? AND ABS((total - paid) - remaining) > 0.05', [$cabangId])->c;
$badApBefore = (int) DB::selectOne('SELECT COUNT(*) c FROM account_payables WHERE deleted_at IS NULL AND cabang_id = ? AND ABS((total - paid) - remaining) > 0.05', [$cabangId])->c;
$summary = [];

DB::transaction(function () use (
    $p1, $p2, $p3, $p4, $p5, $cabangId, $actorId, $actor, $badArBefore, $badApBefore,
    $targetNote, $cr09, $inv105, $inv48, $ar48, $inv48Item, $jeAr48, $jeVat48,
    $so180, $inv37, $sj130, $do189, $invCancelSvc, $k014StockBefore,
    $po3, $grn3, $kasCoa, $existingPinv3, $piAccounting, $guardInvoices, &$summary
) {
    // 1. Update notes +428 KOREKSI-MIG-%
    if ($p1 === 'READY') {
        $upd = DB::table('stock_movements')
            ->whereNull('deleted_at')
            ->where('reference_id', 'like', 'KOREKSI-MIG-%')
            ->update(['notes' => $targetNote, 'updated_at' => now()]);
        $summary[] = "1. Updated {$upd} baris stock_movements KOREKSI-MIG-% notes='{$targetNote}'.";
    }

    // 2. Credit Note CR-2026-0009 -> INV-20261212-0105
    if ($p2 === 'READY') {
        /** @var CreditNoteService $cnSvc */
        $cnSvc = app(CreditNoteService::class);
        $stockGlBefore = (int) DB::table('stock_movements')->whereNull('deleted_at')->where('product_id', 16568)->count();
        $draftCn = $cnSvc->draftFromReturn($cr09->fresh(), $actor);
        $issuedCn = $cnSvc->issue($draftCn, $actor, [
            'override_reason' => 'Sinkron retur penuh V1 #56670 (SL20261212-MXZA / PO BATAL)',
        ]);
        $stockGlAfter = (int) DB::table('stock_movements')->whereNull('deleted_at')->where('product_id', 16568)->count();
        if ($stockGlAfter !== $stockGlBefore) {
            throw new \RuntimeException('Bagian 2 memicu pergerakan stok ganda.');
        }
        $inv105Fresh = $inv105->fresh();
        $ar105Fresh = AccountReceivable::where('invoice_id', $inv105->id)->first();
        if (strtolower((string) $inv105Fresh->status) !== 'cancelled' || ! $ar105Fresh || (float) $ar105Fresh->remaining > 0.01) {
            throw new \RuntimeException("Bagian 2 gagal: inv_st={$inv105Fresh->status}, ar_rem=" . ($ar105Fresh?->remaining ?? 'null'));
        }
        $summary[] = "2. Issued {$issuedCn->credit_note_number} (Rp {$issuedCn->total}); INV-20261212-0105 -> cancelled, AR -> 0.";
    }

    // 3. Pembulatan -Rp 1 INV-20261213-0048
    if ($p3 === 'READY') {
        $rate = (float) ($ar48->exchange_rate ?: 1) ?: 1.0;
        $inv48Item->forceFill(['tax_amount' => 19831.00, 'total' => 200119.00])->saveQuietly();
        $inv48->forceFill(['tax' => 82816.00, 'total' => 835691.00])->saveQuietly();
        $ar48->forceFill([
            'total' => 835691.00,
            'remaining' => 835691.00,
            'total_original' => round(835691.00 / $rate, 4),
            'remaining_original' => round(835691.00 / $rate, 4),
        ])->saveQuietly();
        $jeAr48->forceFill(['debit' => 835691.00, 'amount_original_currency' => round(835691.00 / $rate, 4)])->saveQuietly();
        $jeVat48->forceFill(['credit' => 82816.00, 'amount_original_currency' => round(82816.00 / $rate, 4)])->saveQuietly();

        $bal48 = DB::selectOne('SELECT COALESCE(SUM(debit)-SUM(credit),0) AS diff FROM journal_entries WHERE deleted_at IS NULL AND source_type = ? AND source_id = ?', [Invoice::class, $inv48->id]);
        if (abs((float) $bal48->diff) > 0.01) {
            throw new \RuntimeException("Bagian 3 GL INV-20261213-0048 tidak seimbang: {$bal48->diff}");
        }
        $summary[] = '3. Adjusted INV-20261213-0048 (SO-00157), AR #268938, GL 1120/2120.06: 835.692,00 -> 835.691,00.';
    }

    // 4. Pembatalan duplikat SO-00180
    if ($p4 === 'READY') {
        $reason4 = 'Pembatalan duplikat SO-00070 (V1 SL20261208-BHGU tgl 8 Des)';
        $arIds = AccountReceivable::where('invoice_id', $inv37->id)->pluck('id')->all();
        $invCancelSvc->cancel($inv37, $reason4, $actor);
        if ($arIds) {
            AgeingSchedule::where('from_model_type', AccountReceivable::class)->whereIn('from_model_id', $arIds)->get()->each->delete();
        }
        $sjSvc = app(SuratJalanService::class);
        foreach ($sj130 as $sj) {
            $sjSvc->cancel($sj->fresh(), $reason4, $actorId);
        }
        $doSvc = app(DeliveryOrderService::class);
        foreach ($do189 as $do) {
            $doSvc->cancelUnshipped($do->fresh(), $reason4);
        }
        $soFresh = $so180->fresh();
        app(SalesOrderService::class)->cancel($soFresh);
        $soFresh->forceFill(['notes' => trim(($soFresh->notes ? $soFresh->notes . "\n" : '') . '[BATAL DUPLIKAT SO-00070]: ' . $reason4)])->saveQuietly();

        $afterK014 = DB::selectOne("SELECT COALESCE(SUM(qty_available),0) AS avail FROM inventory_stocks WHERE deleted_at IS NULL AND warehouse_id = 19 AND product_id = (SELECT id FROM products WHERE LOWER(sku)='prof009025' AND deleted_at IS NULL LIMIT 1)");
        if (abs((float) $afterK014->avail - ((float) $k014StockBefore->avail + 8)) > 0.001) {
            throw new \RuntimeException("Bagian 4 gagal pulihkan stok prof009025: {$afterK014->avail}");
        }
        $summary[] = "4. Cancelled SO-00180 / INV-20261213-0037 / DO-DUTA-K01.4-20261209-17 / SJ-20261209-0049; prof009025 K01.4 -> {$afterK014->avail}.";
    }

    // 5. PINV + VP pp#10233 untuk PO-20261212-0003
    if ($p5 === 'READY') {
        $pinv = $existingPinv3;
        if (! $pinv) {
            $normalized = $piAccounting->normalizeFormData([
                'purchase_receipts' => [$grn3->id],
                'purchase_order_ids' => [$po3->id],
                'supplier_id' => $po3->supplier_id,
                'cabang_id' => $cabangId,
            ]);
            $resolved = $piAccounting->validateReceiptBackedCreateData($normalized, lockForUpdate: true);
            $merged = array_merge($normalized, $resolved);
            $items = collect($merged['invoiceItem'] ?? []);
            $subtotal = (float) $items->sum('total');
            $taxTotal = (float) $items->sum(fn ($it) => (float) ($it['tax_amount'] ?? 0));
            $totalAmount = round($subtotal + $taxTotal, 2);
            $pinvNum = app(InvoiceService::class)->generatePurchaseInvoiceNumber();

            $pinv = PurchaseInvoiceAccountingService::withoutObserverPosting(function () use ($pinvNum, $resolved, $merged, $items, $subtotal, $taxTotal, $totalAmount, $cabangId) {
                $inv = Invoice::create([
                    'invoice_number' => $pinvNum,
                    'from_model_type' => PurchaseOrder::class,
                    'from_model_id' => $resolved['from_model_id'],
                    'purchase_order_ids' => $resolved['purchase_order_ids'],
                    'purchase_receipts' => $resolved['purchase_receipts'],
                    'supplier_id' => $resolved['supplier_id'],
                    'supplier_name' => $resolved['supplier_name'],
                    'supplier_phone' => $resolved['supplier_phone'],
                    'invoice_date' => '2026-12-12',
                    'due_date' => '2026-12-12',
                    'cabang_id' => $cabangId,
                    'subtotal' => $subtotal,
                    'dpp' => $subtotal,
                    'tax' => $items->first()['tax_rate'] ?? 0,
                    'ppn_rate' => $items->first()['tax_rate'] ?? 0,
                    'tipe_pajak' => $merged['tipe_pajak'] ?? 'Include',
                    'other_fee' => [],
                    'price_variance_amount' => 0,
                    'total' => $totalAmount,
                    'status' => Invoice::STATUS_SENT,
                    'currency_id' => $merged['currency_id'] ?? null,
                    'exchange_rate' => (float) ($merged['exchange_rate'] ?? 1) ?: 1.0,
                ]);
                $inv->forceFill([
                    'dpp_nilai_lain' => $taxTotal > 0 ? round($subtotal * 11 / 12, 2) : $subtotal,
                ])->saveQuietly();
                foreach ($items as $it) {
                    InvoiceItem::create([
                        'invoice_id' => $inv->id,
                        'product_id' => $it['product_id'],
                        'quantity' => $it['quantity'],
                        'price' => $it['price'],
                        'po_price' => $it['po_price'] ?? $it['price'],
                        'subtotal' => $it['subtotal'] ?? round($it['price'] * $it['quantity'], 2),
                        'tax_rate' => $it['tax_rate'] ?? 0,
                        'tax_amount' => $it['tax_amount'] ?? 0,
                        'total' => $it['total'] ?? round($it['price'] * $it['quantity'], 2),
                    ]);
                }
                return $inv;
            });
            $pinv = $piAccounting->finaliseInvoice($pinv);
        }

        $payAmt = (float) $pinv->total;
        $rate = (float) ($pinv->exchange_rate ?: 1) ?: 1.0;
        $noteVp = 'Sinkron V1 pp#10233 (PO20261212-DAK3, Cash Cabang)';
        $vp = VendorPayment::withoutEvents(fn () => VendorPayment::create([
            'payment_number' => VendorPayment::generatePaymentNumber(),
            'supplier_id' => $pinv->supplier_id,
            'cabang_id' => $cabangId,
            'payment_date' => '2026-12-12',
            'payment_method' => 'Cash',
            'coa_id' => $kasCoa->id,
            'notes' => $noteVp,
            'selected_invoices' => [['invoice_id' => (int) $pinv->id, 'amount' => $payAmt]],
            'invoice_receipts' => [$pinv->id => $payAmt],
            'total_payment' => $payAmt,
            'total_payment_idr' => round($payAmt * $rate, 2),
            'pph23_total' => 0,
            'currency_id' => $pinv->currency_id,
            'exchange_rate' => $rate,
            'status' => VendorPayment::STATUS_PAID,
        ]));
        VendorPaymentDetail::create([
            'vendor_payment_id' => $vp->id,
            'invoice_id' => $pinv->id,
            'currency_id' => $pinv->currency_id,
            'exchange_rate' => $rate,
            'method' => 'Cash',
            'amount' => $payAmt,
            'amount_idr' => round($payAmt * $rate, 2),
            'pph23_amount' => 0,
            'coa_id' => $kasCoa->id,
            'payment_date' => '2026-12-12',
            'notes' => $noteVp,
        ]);
        (new VendorPaymentObserver)->updateAccountPayableAndInvoiceStatus($vp);
        app(LedgerPostingService::class)->postVendorPayment($vp);

        $apAfter = AccountPayable::where('invoice_id', $pinv->id)->whereNull('deleted_at')->first();
        if (! $apAfter || (float) $apAfter->remaining > 0.01 || strtolower((string) $pinv->fresh()->status) !== 'paid') {
            throw new \RuntimeException('Bagian 5 gagal melunasi AP PO-20261212-0003.');
        }
        $summary[] = "5. Terbit {$pinv->invoice_number} + {$vp->payment_number} (Rp {$payAmt}) via COA 1111.01; AP Lunas.";
    }

    // Invarian akhir: Guard & Keseimbangan GL & AR/AP
    foreach ($guardInvoices as $gNum) {
        $g = Invoice::withoutGlobalScopes()->where('invoice_number', $gNum)->first();
        if (! $g || strtolower((string) $g->status) !== 'sent') {
            throw new \RuntimeException("GUARD VIOLATION: {$gNum} status=" . ($g?->status ?? 'null'));
        }
    }
    $glBal = DB::selectOne('SELECT COALESCE(SUM(debit)-SUM(credit),0) AS diff FROM journal_entries WHERE deleted_at IS NULL AND cabang_id = ?', [$cabangId]);
    if (abs((float) $glBal->diff) > 0.01) {
        throw new \RuntimeException("GL cabang_id={$cabangId} tidak seimbang: diff={$glBal->diff}");
    }
    $badAr = (int) DB::selectOne('SELECT COUNT(*) c FROM account_receivables WHERE deleted_at IS NULL AND cabang_id = ? AND ABS((total - paid) - remaining) > 0.05', [$cabangId])->c;
    $badAp = (int) DB::selectOne('SELECT COUNT(*) c FROM account_payables WHERE deleted_at IS NULL AND cabang_id = ? AND ABS((total - paid) - remaining) > 0.05', [$cabangId])->c;
    if ($badAr > $badArBefore || $badAp > $badApBefore) {
        throw new \RuntimeException("AR/AP tidak konsisten bertambah: badAr={$badAr} (before={$badArBefore}), badAp={$badAp} (before={$badApBefore})");
    }
    foreach ([$inv105->id, $inv48->id] as $chkInvId) {
        $chkAr = DB::selectOne('SELECT ABS((total - paid) - remaining) AS d FROM account_receivables WHERE deleted_at IS NULL AND invoice_id = ?', [$chkInvId]);
        if (! $chkAr || (float) $chkAr->d > 0.01) {
            throw new \RuntimeException("Target AR invoice_id={$chkInvId} tidak konsisten.");
        }
    }
});

echo "--- EKSEKUSI SELESAI (COMMITTED) ---\n";
foreach ($summary as $s) {
    echo "  [OK] {$s}\n";
}
echo "  [OK] Guard INV-20261211-0005 (ZLKL) & INV-20261213-0040 (EKEA) aktif + GL seimbang (badAr unchanged={$badArBefore}, badAp={$badApBefore}).\n";
