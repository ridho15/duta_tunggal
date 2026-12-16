<?php

/**
 * Eksekusi batch sinkronisasi lanjutan V1 -> V2 (14 Des 2026):
 * 1. Pembatalan 2 SO duplikat nyata: SO-00304 & SO-00300 (+ balik DEP/Receipt/INV duplikat).
 * 2. Mutasi V1 #10629 (MT20261208-O6SE: ascr014003 x 42 DUTA-K01.4 -> DUTA).
 * 3. 18 Invoice terbuka V2 yg Lunas di V1: batal INV-20261212-0105, lunasi 9 via Deposit aktif, 8 via Transfer BCA.
 * 4. Terbitkan Nota Kredit resmi untuk CR-2026-0008 (ANAS, decision=credit).
 * 5. Update kurs master USD -> 18.407,00 & sesuaikan PO Hailiang PO-20261212-0004 (is_import=1, kurs 18.407).
 *
 * Mode default: --dry-run (READ-ONLY). Gunakan --execute untuk menerapkan ke DB.
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Enums\PaymentStatus;
use App\Models\AccountReceivable;
use App\Models\ChartOfAccount;
use App\Models\CreditNote;
use App\Models\Currency;
use App\Models\CustomerReceipt;
use App\Models\CustomerReceiptItem;
use App\Models\CustomerReturn;
use App\Models\DeliveryOrder;
use App\Models\Deposit;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderCurrency;
use App\Models\SaleOrder;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\SuratJalan;
use App\Models\User;
use App\Observers\CustomerReceiptObserver;
use App\Services\CreditNoteService;
use App\Services\JournalReversalService;
use App\Services\LedgerPostingService;
use App\Services\PurchaseOrderService;
use App\Services\SalesInvoiceCancellation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$execute = in_array('--execute', $argv ?? [], true);
$dryRun = !$execute;

echo "====================================================================\n";
echo "SYNC BATCH FINAL (2026-12-14) | MODE: " . ($dryRun ? 'DRY-RUN (READ-ONLY)' : 'EXECUTE') . "\n";
echo "====================================================================\n";

$superAdmin = User::find(1);
$makerUser = User::find(2) ?? $superAdmin;
if (!$superAdmin) {
    fwrite(STDERR, "FATAL: User ID 1 tidak ditemukan.\n");
    exit(1);
}
if (!$dryRun) {
    Auth::login($superAdmin);
}

$invCancel = app(SalesInvoiceCancellation::class);
$reversal = app(JournalReversalService::class);
$ledger = app(LedgerPostingService::class);
$cnService = app(CreditNoteService::class);
$poService = app(PurchaseOrderService::class);

// -----------------------------------------------------------------------------
// 1. PEMBATALAN 2 SO DUPLIKAT NYATA: SO-00304 & SO-00300
// -----------------------------------------------------------------------------
echo "\n--- 1. PEMBATALAN 2 SO DUPLIKAT (SO-00304 & SO-00300) ---\n";

// 1A. SO-00304 -> INV-20261213-0021
$so304 = SaleOrder::withoutGlobalScopes()->where('so_number', 'SO-00304')->first();
if (!$so304) {
    echo "[BLOCKED] SO-00304 tidak ditemukan.\n";
} elseif (in_array(strtolower((string)$so304->status), ['canceled', 'cancelled', 'closed'], true)) {
    echo "[SKIP] SO-00304 sudah {$so304->status}.\n";
} else {
    $inv304 = Invoice::withoutGlobalScopes()->where('sale_order_id', $so304->id)->where('status', '!=', 'cancelled')->first();
    $do362 = DeliveryOrder::withoutGlobalScopes()->find(362);
    $sj233 = $inv304 && $inv304->from_model_type === SuratJalan::class ? SuratJalan::withoutGlobalScopes()->find($inv304->from_model_id) : null;
    $smExists = StockMovement::where('reference_id', 'KOREKSI-DUP-SO-00304')->exists();
    if ($dryRun) {
        echo "[READY] Batalkan SO-00304 (INV=" . ($inv304?->invoice_number ?? '-') . ", DO=" . ($do362?->do_number ?? '-') . ", SJ=" . ($sj233?->sj_number ?? '-') . ") + koreksi stok DNKI010006 +1 ke DUTA-K01.2\n";
    } else {
        DB::transaction(function () use ($so304, $inv304, $do362, $sj233, $smExists, $invCancel, $reversal, $superAdmin) {
            if ($inv304) {
                $invCancel->cancel($inv304, 'Duplikat SO-00244 (V1 hanya 1x SL20261210-A238)', $superAdmin);
            }
            if ($do362) {
                $reversal->reverseSource($do362, 'Duplikat SO-00244 (V1 hanya 1x SL20261210-A238)', '2026-12-10');
                $do362->forceFill([
                    'status' => 'closed',
                    'cancel_request_reason' => 'Duplikat SO-00244 (V1 hanya 1x SL20261210-A238)',
                ])->saveQuietly();
            }
            if ($sj233) {
                $sj233->forceFill([
                    'status' => 0,
                    'cancelled_at' => now(),
                    'cancelled_by' => $superAdmin->id,
                    'cancel_reason' => 'Duplikat SO-00244 (V1 hanya 1x SL20261210-A238)',
                ])->saveQuietly();
            }
            if (!$smExists) {
                StockMovement::create([
                    'product_id' => 29626, // DNKI010006
                    'warehouse_id' => 17,  // DUTA-K01.2
                    'type' => 'adjustment_in',
                    'quantity' => 1,
                    'value' => 6688.29,
                    'date' => '2026-12-10 17:51:00',
                    'reference_id' => 'KOREKSI-DUP-SO-00304',
                    'notes' => 'Koreksi potong ganda duplikat SO-00304 / DO-DUTA-K01.2-20261210-74',
                ]);
            }
            $so304->forceFill([
                'status' => 'canceled',
                'reason_close' => 'Duplikat SO-00244 (V1 hanya 1x SL20261210-A238)',
                'notes' => trim(($so304->notes ? $so304->notes . "\n" : '') . '[BATAL DUPLIKAT SO-00244]: V1 hanya 1x SL20261210-A238'),
            ])->saveQuietly();
        });
        echo "[DONE] SO-00304 dibatalkan, GL dibalik, dan stok DNKI010006 (+1) dipulihkan.\n";
    }
}

// 1B. SO-00300 -> INV-20261211-0001 + Receipt 266944 + DEP-20261210-0039 (stok sdh dikoreksi CR-2026-0006)
$so300 = SaleOrder::withoutGlobalScopes()->where('so_number', 'SO-00300')->first();
if (!$so300) {
    echo "[BLOCKED] SO-00300 tidak ditemukan.\n";
} elseif (in_array(strtolower((string)$so300->status), ['canceled', 'cancelled', 'closed'], true)) {
    echo "[SKIP] SO-00300 sudah {$so300->status}.\n";
} else {
    $inv300 = Invoice::withoutGlobalScopes()->find(297676);
    $rcp300 = CustomerReceipt::withoutGlobalScopes()->find(266944);
    $dep300 = Deposit::withoutGlobalScopes()->find(124);
    if ($dryRun) {
        echo "[READY] Batalkan SO-00300 (INV-20261211-0001 + balik Receipt #266944 & DEP-20261210-0039 Rp 13.034.000 + balik Omzet/PPN; stok TIDAK diubah krn sdh dipulihkan CR-2026-0006)\n";
    } else {
        DB::transaction(function () use ($so300, $inv300, $rcp300, $dep300, $reversal, $superAdmin) {
            if ($rcp300 && strtolower((string)$rcp300->status) !== 'cancelled') {
                $reversal->reverseSource($rcp300, 'Duplikat pembayaran SO-00259 (Transfer 0681234569)', '2026-12-11');
                $rcp300->forceFill([
                    'status' => 'Cancelled',
                    'cancelled_at' => now(),
                    'cancelled_by' => $superAdmin->id,
                    'cancel_reason' => 'Duplikat pembayaran SO-00259',
                ])->saveQuietly();
            }
            if ($dep300 && $dep300->cancelled_at === null) {
                $reversal->reverseSource($dep300, 'Duplikat titip dana SO-00259 (Transfer 0681234569)', '2026-12-10');
                $dep300->forceFill([
                    'status' => 'closed',
                    'remaining_amount' => 0,
                    'used_amount' => 0,
                    'cancelled_at' => now(),
                    'cancelled_by' => $superAdmin->id,
                    'cancel_reason' => 'Duplikat titip dana SO-00259',
                ])->saveQuietly();
            }
            if ($inv300 && strtolower((string)$inv300->status) !== 'cancelled') {
                // Balik HANYA bagian penjualan (1120/4100.10/2120.06) krn HPP/Persediaan sudah dinolkan oleh CR-2026-0006!
                if (!JournalEntry::withoutGlobalScopes()->where('reference', 'VOID-AR-INV-20261211-0001')->exists()) {
                    $coaPiutang = ChartOfAccount::where('code', '1120')->firstOrFail();
                    $coaRev = ChartOfAccount::where('code', '4100.10')->firstOrFail();
                    $coaPpn = ChartOfAccount::where('code', '2120.06')->firstOrFail();
                    foreach ([
                        ['coa_id' => $coaRev->id, 'debit' => 11742341.00, 'credit' => 0, 'desc' => '[VOID] Omzet duplikat INV-20261211-0001 (SO-00300)'],
                        ['coa_id' => $coaPpn->id, 'debit' => 1291659.00, 'credit' => 0, 'desc' => '[VOID] PPN Keluaran duplikat INV-20261211-0001 (SO-00300)'],
                        ['coa_id' => $coaPiutang->id, 'debit' => 0, 'credit' => 13034000.00, 'desc' => '[VOID] Piutang duplikat INV-20261211-0001 (SO-00300)'],
                    ] as $j) {
                        JournalEntry::create([
                            'coa_id' => $j['coa_id'],
                            'date' => '2026-12-11',
                            'reference' => 'VOID-AR-INV-20261211-0001',
                            'description' => $j['desc'],
                            'debit' => $j['debit'],
                            'credit' => $j['credit'],
                            'journal_type' => 'sales',
                            'cabang_id' => 2,
                            'source_type' => Invoice::class,
                            'source_id' => $inv300->id,
                            'is_reversal' => true,
                        ]);
                    }
                }
                AccountReceivable::where('invoice_id', $inv300->id)->get()->each(function ($ar) {
                    $ar->forceFill(['paid' => 0, 'paid_original' => 0, 'remaining' => 0, 'remaining_original' => 0])->saveQuietly();
                    $ar->delete();
                });
                $inv300->forceFill([
                    'status' => Invoice::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancelled_by' => $superAdmin->id,
                    'cancel_reason' => 'Duplikat SO-00259 (stok sudah dikoreksi CR-2026-0006)',
                ])->saveQuietly();
                if ($inv300->from_model_type === SuratJalan::class) {
                    SuratJalan::withoutGlobalScopes()->where('id', $inv300->from_model_id)->update([
                        'status' => 0,
                        'cancelled_at' => now(),
                        'cancelled_by' => $superAdmin->id,
                        'cancel_reason' => 'Duplikat SO-00259 (stok sudah dikoreksi CR-2026-0006)',
                    ]);
                }
            }
            DeliveryOrder::withoutGlobalScopes()->whereIn('id', [357, 358, 359])->update([
                'status' => 'closed',
                'cancel_request_reason' => 'Duplikat SO-00259 (stok sudah dikoreksi CR-2026-0006)',
            ]);
            $so300->forceFill([
                'status' => 'canceled',
                'reason_close' => 'Duplikat SO-00259 (V1 hanya 1x SL20261210-RHNU)',
                'notes' => trim(($so300->notes ? $so300->notes . "\n" : '') . '[BATAL DUPLIKAT SO-00259]: V1 hanya 1x SL20261210-RHNU'),
            ])->saveQuietly();
        });
        echo "[DONE] SO-00300 dibatalkan + DEP/Receipt/Omzet+PPN duplikat Rp 13.034.000 dibalik bersih.\n";
    }
}

// -----------------------------------------------------------------------------
// 2. MUTASI V1 #10629 (MT20261208-O6SE): ascr014003 x 42 (DUTA-K01.4 -> DUTA)
// -----------------------------------------------------------------------------
echo "\n--- 2. MUTASI V1 #10629 (MT20261208-O6SE) ---\n";
$existingSt = StockTransfer::withoutGlobalScopes()->where('notes', 'like', '%MT20261208-O6SE%')->first();
if ($existingSt) {
    echo "[SKIP] Mutasi MT20261208-O6SE sudah ada: {$existingSt->transfer_number} (id={$existingSt->id})\n";
} else {
    $prodAscr = Product::whereRaw('LOWER(sku) = ?', ['ascr014003'])->first();
    if (!$prodAscr) {
        echo "[BLOCKED] SKU ascr014003 tidak ditemukan.\n";
    } elseif ($dryRun) {
        echo "[READY] Buat StockTransfer Completed (DUTA-K01.4 [19] -> DUTA [1], ascr014003 x 42, 2026-12-08) utk V1 #10629 MT20261208-O6SE\n";
    } else {
        $stCreated = DB::transaction(function () use ($prodAscr, $superAdmin) {
            $st = StockTransfer::create([
                'transfer_number' => StockTransfer::generateTransferNumber(),
                'from_warehouse_id' => 19, // DUTA-K01.4
                'to_warehouse_id' => 2,    // DUTA
                'transfer_date' => '2026-12-08',
                'status' => 'Completed',
                'notes' => 'Sinkron V1 #10629 MT20261208-O6SE (lebihan penjualan PT AMSAR PRIMA MANDIRI SL20261208-L172)',
            ]);
            StockTransferItem::create([
                'stock_transfer_id' => $st->id,
                'product_id' => $prodAscr->id,
                'quantity' => 42,
                'from_warehouse_id' => 19,
                'to_warehouse_id' => 2,
            ]);
            StockMovement::create([
                'product_id' => $prodAscr->id,
                'warehouse_id' => 19,
                'type' => 'transfer_out',
                'quantity' => 42,
                'value' => 42 * (float)($prodAscr->cost_price ?? 0),
                'date' => '2026-12-08 14:46:47',
                'from_model_type' => StockTransfer::class,
                'from_model_id' => $st->id,
                'reference_id' => $st->transfer_number,
                'notes' => 'Dikirim ke PT DUTA TUNGGAL (' . $st->transfer_number . ' / MT20261208-O6SE)',
            ]);
            StockMovement::create([
                'product_id' => $prodAscr->id,
                'warehouse_id' => 2,
                'type' => 'transfer_in',
                'quantity' => 42,
                'value' => 42 * (float)($prodAscr->cost_price ?? 0),
                'date' => '2026-12-08 14:47:12',
                'from_model_type' => StockTransfer::class,
                'from_model_id' => $st->id,
                'reference_id' => $st->transfer_number,
                'notes' => 'Diterima dari GUDANG DUTA-K01.4 (' . $st->transfer_number . ' / MT20261208-O6SE)',
            ]);
            return $st;
        });
        echo "[DONE] Dibuat {$stCreated->transfer_number} (id={$stCreated->id}): ascr014003 x 42 DUTA-K01.4 -> DUTA.\n";
    }
}

// -----------------------------------------------------------------------------
// 3. 18 INVOICE TERBUKA V2 YG LUNAS DI V1
// -----------------------------------------------------------------------------
echo "\n--- 3. TINDAK LANJUT 18 INVOICE (1 BATAL + 9 DEPOSIT + 8 TRANSFER BCA) ---\n";

// 3A. Batal re-invoice #14 INV-20261212-0105 (id=298075, SO-00453)
$inv105 = Invoice::withoutGlobalScopes()->find(298075);
if (!$inv105) {
    echo "[SKIP] Invoice id=298075 tidak ditemukan.\n";
} elseif (strtolower((string)$inv105->status) === 'cancelled') {
    echo "[SKIP] INV-20261212-0105 (id=298075) sudah cancelled.\n";
} else {
    if ($dryRun) {
        echo "[READY] Batalkan INV-20261212-0105 (id=298075, Rp 50.350,00) — V1 #56670 Retur Semua & CN-20261214-0001 sudah terbit\n";
    } else {
        $invCancel->cancel($inv105, 'Re-invoice ganda atas SO-00453; V1 #56670 Retur Semua & CN-20261214-0001 terbit', $superAdmin);
        echo "[DONE] INV-20261212-0105 (id=298075) dibatalkan & GL dibalik.\n";
    }
}

// 3B. 17 Pelunasan (9 via Deposit, 8 via Transfer BCA)
$settlementSpecs = [
    // 9 Deposit-backed
    ['inv' => 'INV-20261208-0002', 'method' => 'Deposit',  'coa' => 156, 'date' => '2026-12-08', 'ref' => 'DEP-20261208-0037', 'v1' => 'SL20261208-SYAW'],
    ['inv' => 'INV-20261212-0028', 'method' => 'Deposit',  'coa' => 156, 'date' => '2026-12-09', 'ref' => 'DEP-20261209-0018', 'v1' => 'SL20261209-BNBI'],
    ['inv' => 'INV-20261212-0030', 'method' => 'Deposit',  'coa' => 156, 'date' => '2026-12-09', 'ref' => 'DEP-20261209-0011', 'v1' => 'SL20261209-DL6X'],
    ['inv' => 'INV-20261212-0046', 'method' => 'Deposit',  'coa' => 156, 'date' => '2026-12-09', 'ref' => 'DEP-20261209-0027', 'v1' => 'SL20261209-O9V0'],
    ['inv' => 'INV-20261212-0052', 'method' => 'Deposit',  'coa' => 156, 'date' => '2026-12-09', 'ref' => 'DEP-20261209-0019', 'v1' => 'SL20261209-V1AW'],
    ['inv' => 'INV-20261213-0043', 'method' => 'Deposit',  'coa' => 156, 'date' => '2026-12-09', 'ref' => 'DEP-20261209-0017', 'v1' => 'SL20261208-K5UR'],
    ['inv' => 'INV-20261213-0023', 'method' => 'Deposit',  'coa' => 156, 'date' => '2026-12-10', 'ref' => 'DEP-20261210-0018', 'v1' => 'SL20261210-1926'],
    ['inv' => 'INV-20261212-0108', 'method' => 'Deposit',  'coa' => 156, 'date' => '2026-12-12', 'ref' => 'DEP-20261212-0034', 'v1' => 'SL20261212-X1W1'],
    ['inv' => 'INV-20261212-0143', 'method' => 'Deposit',  'coa' => 156, 'date' => '2026-12-12', 'ref' => 'DEP-20261212-0013', 'v1' => 'SL20261210-FLA0'],
    // 8 Transfer BCA
    ['inv' => 'INV-20261211-0003', 'method' => 'Transfer', 'coa' => 253, 'date' => '2026-12-08', 'ref' => 'V1-BCA-0681234569', 'v1' => 'SL20261208-TSWV'],
    ['inv' => 'INV-20261212-0106', 'method' => 'Transfer', 'coa' => 253, 'date' => '2026-12-08', 'ref' => 'V1-BCA-0681234569', 'v1' => 'SL20261208-QLBG'],
    ['inv' => 'INV-20261212-0018', 'method' => 'Transfer', 'coa' => 253, 'date' => '2026-12-10', 'ref' => 'V1-BCA-0681234569', 'v1' => 'SL20261210-Z97Z'],
    ['inv' => 'INV-20261212-0074', 'method' => 'Transfer', 'coa' => 253, 'date' => '2026-12-10', 'ref' => 'V1-BCA-0681234569', 'v1' => 'SL20261208-ZOGC'],
    ['inv' => 'INV-20261212-0094', 'method' => 'Transfer', 'coa' => 253, 'date' => '2026-12-10', 'ref' => 'V1-BCA-0681234569', 'v1' => 'SL20261210-KYKJ'],
    ['inv' => 'INV-20261213-0025', 'method' => 'Transfer', 'coa' => 253, 'date' => '2026-12-10', 'ref' => 'V1-BCA-0681234569', 'v1' => 'SL20261209-FEI6'],
    ['inv' => 'INV-20261212-0161', 'method' => 'Transfer', 'coa' => 253, 'date' => '2026-12-11', 'ref' => 'V1-BCA-0681234569', 'v1' => 'SL20261210-HRWU'],
    ['inv' => 'INV-20261212-0109', 'method' => 'Transfer', 'coa' => 253, 'date' => '2026-12-12', 'ref' => 'V1-BCA-0681234569', 'v1' => 'SL20261212-AXHI'],
];

foreach ($settlementSpecs as $sp) {
    $inv = Invoice::withoutGlobalScopes()->where('invoice_number', $sp['inv'])->whereNull('deleted_at')->first();
    if (!$inv) {
        echo "[BLOCKED] Invoice {$sp['inv']} tidak ditemukan.\n";
        continue;
    }
    $ar = AccountReceivable::where('invoice_id', $inv->id)->whereNull('deleted_at')->first();
    if (!$ar || (float)$ar->remaining <= 1.00) {
        echo "[SKIP] {$sp['inv']} AR sudah lunas/kosong.\n";
        continue;
    }
    $amount = round((float)$ar->remaining, 2);
    if ($sp['method'] === 'Deposit') {
        $availDep = Deposit::availableForCustomer((int)$ar->customer_id);
        if ($availDep + 0.01 < $amount) {
            echo "[BLOCKED] {$sp['inv']} saldo Deposit ({$availDep}) < tagihan ({$amount}).\n";
            continue;
        }
    }

    if ($dryRun) {
        echo "[READY] Lunasi {$sp['inv']} (Rp " . number_format($amount, 2, ',', '.') . ") | tgl={$sp['date']} | metode={$sp['method']} (COA {$sp['coa']}) | V1={$sp['v1']}\n";
        continue;
    }

    $rcpCreated = DB::transaction(function () use ($inv, $ar, $amount, $sp, $superAdmin, $ledger) {
        $rate = (float)($inv->exchange_rate ?? 1.0) ?: 1.0;
        $receipt = CustomerReceipt::create([
            'customer_id' => (int)$ar->customer_id,
            'cabang_id' => 2,
            'invoice_id' => $inv->id,
            'selected_invoices' => [$inv->id],
            'invoice_receipts' => [(string)$inv->id => $amount],
            'payment_date' => $sp['date'],
            'payment_method' => $sp['method'],
            'payment_reference' => $sp['ref'],
            'bank_name' => $sp['method'] === 'Transfer' ? 'BCA' : null,
            'coa_id' => $sp['coa'],
            'total_payment' => $amount,
            'total_payment_idr' => $amount,
            'overpayment_amount' => 0,
            'notes' => "Sinkron pelunasan V1 {$sp['v1']} ({$sp['method']})",
            'status' => 'Draft',
            'created_by' => $superAdmin->id,
            'currency_id' => $inv->currency_id ?? 1,
            'exchange_rate' => $rate,
        ]);

        CustomerReceiptObserver::markArUpdatedInCreate($receipt->id);

        CustomerReceiptItem::create([
            'customer_receipt_id' => $receipt->id,
            'invoice_id' => $inv->id,
            'currency_id' => $inv->currency_id ?? 1,
            'exchange_rate' => $rate,
            'method' => $sp['method'],
            'amount' => $amount,
            'amount_idr' => $amount,
            'coa_id' => $sp['coa'],
            'payment_date' => $sp['date'],
            'selected_invoices' => [$inv->id],
        ]);

        $newPaid = round((float)$ar->paid + $amount, 2);
        $ar->update([
            'paid' => $newPaid,
            'remaining' => 0,
            'paid_original' => round($newPaid / $rate, 4),
            'remaining_original' => 0,
            'status' => PaymentStatus::PAID->value,
        ]);
        $inv->update(['status' => Invoice::STATUS_PAID]);
        if ($ar->ageingSchedule) {
            $ar->ageingSchedule->delete();
        }
        $receipt->recalculateTotalPayment();
        $receipt->update(['status' => 'Paid']);
        $ledger->postCustomerReceipt($receipt->fresh());
        return $receipt;
    });
    echo "[DONE] {$sp['inv']} LUNAS via Receipt #{$rcpCreated->id} ({$sp['method']} Rp " . number_format($amount, 2, ',', '.') . ").\n";
}

// -----------------------------------------------------------------------------
// 4. CREDIT NOTE UNTUK CR-2026-0008 (ANAS)
// -----------------------------------------------------------------------------
echo "\n--- 4. NOTA KREDIT CR-2026-0008 (ANAS) ---\n";
$existingCn8 = CreditNote::where('customer_return_id', 3912)->where('status', '!=', CreditNote::STATUS_VOID)->first();
if ($existingCn8) {
    echo "[SKIP] CR-2026-0008 sudah punya Nota Kredit: {$existingCn8->credit_note_number} (status={$existingCn8->status}, total={$existingCn8->total})\n";
} else {
    $cr8 = CustomerReturn::find(3912);
    if (!$cr8) {
        echo "[BLOCKED] CR-2026-0008 (id=3912) tidak ditemukan.\n";
    } elseif ($dryRun) {
        echo "[READY] Terbitkan Nota Kredit dari CR-2026-0008 (ANAS / INV-20261211-0135 paid, regb000022 x 1 = Rp 100.000 -> Deposit customer)\n";
    } else {
        $issuedCn = DB::transaction(function () use ($cr8, $cnService, $makerUser, $superAdmin) {
            $draft = $cnService->draftFromReturn($cr8, $makerUser, '2026-12-11');
            return $cnService->issue($draft, $superAdmin, [
                'override_reason' => 'Sinkron retur sebagian V1 SL20261211-ADM9 Lunas',
            ]);
        });
        echo "[DONE] Terbit {$issuedCn->credit_note_number} (total={$issuedCn->total}, to_deposit={$issuedCn->applied_to_deposit}).\n";
    }
}

// -----------------------------------------------------------------------------
// 5. KURS USD -> 18.407,00 & PENYESUAIAN PO HAILIANG (PO-20261212-0004)
// -----------------------------------------------------------------------------
echo "\n--- 5. UPDATE KURS USD (18.407,00) & PO HAILIANG PO-20261212-0004 ---\n";
$usd = Currency::where('code', 'USD')->first();
$po4 = PurchaseOrder::withoutGlobalScopes()->where('po_number', 'PO-20261212-0004')->first();
$po4Usd = $po4 ? PurchaseOrderCurrency::where('purchase_order_id', $po4->id)->where('currency_id', $usd?->id)->first() : null;
$needUsd = $usd && abs((float)$usd->to_rupiah - 18407.00) > 0.01;
$needPo4 = $po4 && (!$po4->is_import || ($po4Usd && abs((float)$po4Usd->nominal - 18407.00) > 0.01));

if (!$needUsd && !$needPo4) {
    echo "[SKIP] Master USD sudah {$usd?->to_rupiah} dan PO-20261212-0004 sudah is_import=1 / nominal={$po4Usd?->nominal} (total={$po4?->total_amount}).\n";
} elseif ($dryRun) {
    echo "[READY] Update master USD {$usd?->to_rupiah} -> 18407.00 & PO-20261212-0004 (is_import=1, kurs {$po4Usd?->nominal} -> 18407.00, hitung ulang total_amount)\n";
} else {
    DB::transaction(function () use ($usd, $po4, $po4Usd, $poService) {
        if ($usd) {
            $usd->update(['to_rupiah' => 18407.00]);
        }
        if ($po4Usd) {
            $po4Usd->update(['nominal' => 18407.00]);
        }
        if ($po4) {
            $po4->forceFill(['is_import' => true])->saveQuietly();
            $poService->updateTotalAmount($po4->fresh());
        }
    });
    $po4->refresh();
    echo "[DONE] Master USD=18.407,00 & PO-20261212-0004 is_import=1, total_amount={$po4->total_amount}.\n";
}

echo "\n====================================================================\n";
echo "SELESAI.\n";
