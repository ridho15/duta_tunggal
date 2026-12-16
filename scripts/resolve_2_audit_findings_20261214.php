<?php

declare(strict_types=1);

/**
 * Penyelesaian 2 Temuan Audit Operasional V2 (cabang_id = 2):
 *  - Bagian 1 (Temuan #1): Terbitkan 2 Faktur Penjualan resmi untuk SO-00064 (SJ-20261208-0032, Rp 300.000)
 *    & SO-00179 (SJ-20261209-0041, Rp 760.000) mengikuti invoice_date SO, lengkap dengan GL & auto-settle
 *    titipan kasir COD (DEP-20261208-0007 dan DEP-20261209-0020 + DEP-20261212-0036).
 *  - Bagian 2 (Temuan #2 Opsi B): Pertahankan INV-20261212-0003 (Rp 1.266.000, coretax_exported_at utuh)
 *    dan realisasikan DEP-20261212-0004 (Rp 1.255.000) via CustomerReceipt metode Deposit,
 *    sehingga tersisa Rp 11.000 pada AR INV-20261212-0003.
 *
 * Mode default: --dry-run (READ-ONLY). Gunakan --execute untuk menulis ke database.
 */

$basePath = is_file(__DIR__ . '/../vendor/autoload.php') ? dirname(__DIR__) : getcwd();
require $basePath . '/vendor/autoload.php';
$app = require $basePath . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Enums\PaymentStatus;
use App\Models\AccountReceivable;
use App\Models\Cabang;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Models\CustomerReceiptItem;
use App\Models\DeliveryOrder;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\SaleOrder;
use App\Models\StockMovement;
use App\Models\SuratJalan;
use App\Observers\CustomerReceiptObserver;
use App\Observers\InvoiceObserver;
use App\Services\DeliveryOrderService;
use App\Services\InvoiceService;
use App\Services\LedgerPostingService;
use App\Services\SalesInvoiceLineBuilder;
use App\Services\SalesInvoiceTaxResolver;
use App\Support\CurrencyConversionResolver;
use Carbon\Carbon;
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

$rp = static fn (float|int|string|null $n): string => number_format((float) ($n ?? 0), 2, ',', '.');

echo str_repeat('=', 88) . "\n";
echo 'PENYELESAIAN 2 TEMUAN AUDIT V2 (cabang_id=2) | MODE: ' . ($execute ? 'EXECUTE (WRITE)' : 'DRY-RUN (READ-ONLY)') . "\n";
echo 'Waktu: ' . date('Y-m-d H:i:s') . ' | DB: ' . DB::connection()->getDatabaseName() . "\n";
echo str_repeat('=', 88) . "\n\n";

$targetsTemuan1 = [
    [
        'so_number' => 'SO-00064',
        'sj_number' => 'SJ-20261208-0032',
        'invoice_date' => '2026-12-08',
        'expected_total' => 300000.00,
    ],
    [
        'so_number' => 'SO-00179',
        'sj_number' => 'SJ-20261209-0041',
        'invoice_date' => '2026-12-09',
        'expected_total' => 760000.00,
    ],
];

$taxResolver = app(SalesInvoiceTaxResolver::class);
$lineBuilder = app(SalesInvoiceLineBuilder::class);
$invoiceService = app(InvoiceService::class);

$ready1 = [];
$skipped1 = [];
$blocked1 = [];

echo "--- BAGIAN 1: TEMUAN #1 (PENERBITAN 2 FAKTUR COD + AUTO-SETTLE DEPOSIT) ---\n";
foreach ($targetsTemuan1 as $t) {
    $so = SaleOrder::withoutGlobalScopes()->with('customer')->where('so_number', $t['so_number'])->first();
    $sj = SuratJalan::withoutGlobalScopes()->with([
        'deliveryOrder.salesOrders.customer',
        'deliveryOrder.deliveryOrderItem.product',
        'deliveryOrder.deliveryOrderItem.saleOrderItem',
    ])->where('sj_number', $t['sj_number'])->first();

    if (! $so || ! $sj) {
        $blocked1[] = "{$t['so_number']}: SO atau SJ {$t['sj_number']} tidak ditemukan";
        continue;
    }

    $existingInv = Invoice::withoutGlobalScopes()
        ->where('sale_order_id', $so->id)
        ->whereNull('deleted_at')
        ->whereNotIn('status', ['cancelled', 'canceled'])
        ->first();

    if ($existingInv || $sj->isInvoiced()) {
        $invLabel = $existingInv?->invoice_number ?? '(sudah terhubung SJ)';
        $skipped1[] = "{$so->so_number}: sudah memiliki faktur aktif {$invLabel}";
        continue;
    }

    if ((int) $sj->status !== SuratJalan::STATUS_ISSUED) {
        $blocked1[] = "{$so->so_number}: SJ {$sj->sj_number} bukan STATUS_ISSUED (status={$sj->status})";
        continue;
    }

    $taxData = $taxResolver->resolveFromSaleOrder($so);
    $approvedZeroCostHpp = [
        'fdpu000102' => 75000.00, // Disetujui User: fdpu000101 (4MTR = 300.000) / 4 = 75.000/MTR
    ];

    $lineItems = [];
    $subtotal = 0.0;
    $totalTax = 0.0;
    $unapprovedZeroCostSkus = [];
    $hppBackfillNotes = [];

    foreach ($sj->deliveryOrder as $do) {
        foreach ($do->deliveryOrderItem as $doItem) {
            $qty = (float) $doItem->quantity;
            if ($qty <= 0) {
                continue;
            }
            $sku = (string) ($doItem->product?->sku ?? "product#{$doItem->product_id}");
            $effectiveCost = (float) ($doItem->unit_cost ?? $doItem->product?->cost_price ?? 0);
            if ($effectiveCost <= 0) {
                if (isset($approvedZeroCostHpp[$sku])) {
                    $hppBackfillNotes[] = "{$sku}=Rp " . $rp($approvedZeroCostHpp[$sku]) . " (DO {$do->do_number})";
                } else {
                    $unapprovedZeroCostSkus[] = $sku;
                }
            }
            $soItem = $doItem->saleOrderItem;
            $unitPriceGross = $soItem ? (float) $soItem->unit_price : (float) $doItem->product->sell_price;
            $discountPct = $soItem ? (float) $soItem->discount : 0.0;
            $attrs = $lineBuilder->attributes(
                $doItem->product_id,
                $qty,
                $unitPriceGross,
                $discountPct,
                (float) ($taxData['ppn_rate'] ?? 0),
                $taxData['tipe_pajak'] ?? 'None',
                $doItem->product->sales_coa_id
            );
            $lineItems[] = $attrs;
            $subtotal += (float) $attrs['subtotal'];
            $totalTax += (float) $attrs['tax_amount'];
        }
    }

    if (count($unapprovedZeroCostSkus) > 0 && count($unapprovedZeroCostSkus) === count($lineItems)) {
        $blocked1[] = "{$so->so_number}: cost_price / unit_cost DO bernilai 0 untuk SKU [" . implode(', ', array_unique($unapprovedZeroCostSkus)) . '] sehingga InvoiceObserver menolak posting';
        continue;
    }

    $totalAmount = round($subtotal + $totalTax, 2);
    if (abs($totalAmount - $t['expected_total']) > 0.05) {
        $blocked1[] = "{$so->so_number}: hasil hitung total Rp {$rp($totalAmount)} != ekspektasi Rp {$rp($t['expected_total'])}";
        continue;
    }

    $reserved = Deposit::reservedForCustomer((int) $so->customer_id, (int) $so->id);
    $activeDepositsSum = (float) Deposit::where('from_model_type', Customer::class)
        ->where('from_model_id', $so->customer_id)
        ->where('status', 'active')
        ->where('remaining_amount', '>', 0)
        ->sum('remaining_amount');

    if ($reserved + 0.05 < $totalAmount || $activeDepositsSum + 0.05 < $totalAmount) {
        $blocked1[] = "{$so->so_number}: cadangan/deposit kurang (reserved={$rp($reserved)}, active={$rp($activeDepositsSum)}, need={$rp($totalAmount)})";
        continue;
    }

    $customer = $so->customer;
    $invDate = Carbon::parse($t['invoice_date']);
    $tempoDays = max(0, (int) ($customer?->tempo_kredit ?: 30));
    $dueDate = $invDate->copy()->addDays($tempoDays);

    $ready1[] = [
        'so' => $so,
        'sj' => $sj,
        'customer' => $customer,
        'taxData' => $taxData,
        'lineItems' => $lineItems,
        'subtotal' => $subtotal,
        'dpp' => $subtotal,
        'tax' => $totalTax,
        'total' => $totalAmount,
        'invoice_date' => $invDate,
        'due_date' => $dueDate,
        'reserved' => $reserved,
        'active_deposit' => $activeDepositsSum,
        'approved_hpp' => $approvedZeroCostHpp,
        'hpp_notes' => $hppBackfillNotes,
    ];

    echo sprintf(
        "  [READY] %s (%s) | SJ=%s | tgl=%s | total=Rp %s | cadangan COD=Rp %s | saldo deposit aktif=Rp %s%s\n",
        $so->so_number,
        $customer?->name ?? '-',
        $sj->sj_number,
        $invDate->toDateString(),
        $rp($totalAmount),
        $rp($reserved),
        $rp($activeDepositsSum),
        $hppBackfillNotes ? ' | HPP: ' . implode(', ', $hppBackfillNotes) : ''
    );
}
foreach ($skipped1 as $msg) {
    echo "  [SKIP]  {$msg}\n";
}
foreach ($blocked1 as $msg) {
    echo "  [BLOCK] {$msg}\n";
}

echo "\n--- BAGIAN 2: TEMUAN #2 OPSI B (REALISASI DEP-20261212-0004 KE INV-20261212-0003) ---\n";
$ready2 = null;
$skipped2 = null;
$blocked2 = null;

$inv2 = Invoice::withoutGlobalScopes()->where('invoice_number', 'INV-20261212-0003')->whereNull('deleted_at')->first();
$dep2 = Deposit::where('deposit_number', 'DEP-20261212-0004')->whereNull('deleted_at')->first();

if (! $inv2 || ! $dep2) {
    $blocked2 = 'INV-20261212-0003 atau DEP-20261212-0004 tidak ditemukan';
} else {
    $ar2 = AccountReceivable::where('invoice_id', $inv2->id)->whereNull('deleted_at')->first();
    $activeRcpt2 = CustomerReceipt::where('invoice_id', $inv2->id)
        ->whereNull('deleted_at')
        ->whereIn('status', ['Paid', 'Partial'])
        ->first();

    if ($activeRcpt2 && $ar2 && abs((float) $ar2->paid - 1255000.00) <= 0.05 && $inv2->status === Invoice::STATUS_PARTIALLY_PAID) {
        $skipped2 = "INV-20261212-0003 sudah terealisasi sebagian via Receipt #{$activeRcpt2->id} (paid=Rp {$rp($ar2->paid)}, sisa=Rp {$rp($ar2->remaining)})";
    } elseif (! $ar2 || ! in_array((string) $inv2->status, ['unpaid', Invoice::STATUS_SENT, Invoice::STATUS_OVERDUE], true) || (float) $ar2->paid > 0.01) {
        $blocked2 = "Status INV-20261212-0003 ({$inv2->status}) atau AR (paid={$ar2?->paid}) tidak sesuai ekspektasi awal";
    } elseif ($dep2->status !== 'active' || abs((float) $dep2->remaining_amount - 1255000.00) > 0.05) {
        $blocked2 = "DEP-20261212-0004 (status={$dep2->status}, rem={$dep2->remaining_amount}) tidak bernilai Rp 1.255.000,00";
    } elseif (! Deposit::customerDepositAccount()) {
        $blocked2 = 'Akun Deposit Pelanggan tidak ditemukan';
    } else {
        $ready2 = [
            'invoice' => $inv2,
            'ar' => $ar2,
            'deposit' => $dep2,
            'amount' => 1255000.00,
            'new_remaining' => round((float) $ar2->remaining - 1255000.00, 2),
        ];
        echo sprintf(
            "  [READY] %s (total=Rp %s, coretax=%s) <- realisasi %s (Rp %s) => sisa AR Rp %s (partially_paid)\n",
            $inv2->invoice_number,
            $rp($inv2->total),
            $inv2->coretax_exported_at ?? 'NULL',
            $dep2->deposit_number,
            $rp(1255000.00),
            $rp($ready2['new_remaining'])
        );
    }
}
if ($skipped2) {
    echo "  [SKIP]  {$skipped2}\n";
}
if ($blocked2) {
    echo "  [BLOCK] {$blocked2}\n";
}

echo "\nRingkasan: READY=" . (count($ready1) + ($ready2 ? 1 : 0))
    . ' | SKIPPED=' . (count($skipped1) + ($skipped2 ? 1 : 0))
    . ' | BLOCKED=' . (count($blocked1) + ($blocked2 ? 1 : 0)) . "\n";

if (! $execute) {
    echo "\n[DRY-RUN SELESAI] Tidak ada perubahan ditulis ke database.\n";
    exit(0);
}

if (count($ready1) === 0 && $ready2 === null) {
    echo "\n[EXECUTE] Semua item sudah selesai sebelumnya (idempoten). Tidak ada yang perlu diubah.\n";
    exit(0);
}

Auth::loginUsingId($actorId);

$glCheckBefore = DB::selectOne('SELECT COALESCE(SUM(debit),0) AS d, COALESCE(SUM(credit),0) AS c FROM journal_entries WHERE deleted_at IS NULL AND cabang_id = 2');

$createdInvoices = [];
$createdReceipt2 = null;

DB::transaction(function () use (
    $ready1, $ready2, $invoiceService,
    &$createdInvoices, &$createdReceipt2
) {
    // Eksekusi Bagian 1: Terbitkan Invoice SO-00064 & SO-00179
    foreach ($ready1 as $item) {
        /** @var SaleOrder $so */
        $so = SaleOrder::withoutGlobalScopes()->whereKey($item['so']->id)->lockForUpdate()->firstOrFail();
        /** @var SuratJalan $sj */
        $sj = SuratJalan::withoutGlobalScopes()->whereKey($item['sj']->id)->lockForUpdate()->firstOrFail();

        if ($sj->isInvoiced()) {
            throw new RuntimeException("SJ {$sj->sj_number} baru saja terhubung invoice lain.");
        }

        // Lengkapi HPP produk + unit_cost DO + jurnal Barang Terkirim DO bila sebelumnya 0 dan sudah disetujui
        $approvedHpp = $item['approved_hpp'] ?? [];
        foreach ($sj->deliveryOrder as $do) {
            $touchedDo = false;
            foreach ($do->deliveryOrderItem as $doItem) {
                $prod = Product::whereKey($doItem->product_id)->lockForUpdate()->first();
                $sku = (string) ($prod?->sku ?? '');
                if ($prod && isset($approvedHpp[$sku])) {
                    $unitCost = (float) $approvedHpp[$sku];
                    if ((float) $prod->cost_price <= 0) {
                        $prod->forceFill(['cost_price' => $unitCost])->saveQuietly();
                    }
                    if ((float) ($doItem->unit_cost ?? 0) <= 0) {
                        $doItem->forceFill(['unit_cost' => $unitCost])->saveQuietly();
                        $touchedDo = true;
                    }
                    StockMovement::where('from_model_type', get_class($doItem))
                        ->where('from_model_id', $doItem->id)
                        ->whereNull('deleted_at')
                        ->where('value', '<=', 0)
                        ->update(['value' => round($unitCost * (float) $doItem->quantity, 2)]);
                }
            }
            if ($touchedDo) {
                $doService = app(DeliveryOrderService::class);
                $ref = new \ReflectionMethod($doService, 'createJournalEntriesForDelivery');
                $ref->setAccessible(true);
                $ref->invoke($doService, $do->fresh());
            }
        }

        $sj->load('deliveryOrder.deliveryOrderItem.product');

        $cabangId = (int) ($sj->cabang_id ?: $so->cabang_id);
        if (! $cabangId || ! Cabang::whereKey($cabangId)->exists()) {
            throw new RuntimeException("Cabang SO {$so->so_number} tidak valid.");
        }

        $taxData = $item['taxData'];
        $taxable = ($taxData['ppn_rate'] ?? 0) > 0;
        $invoiceNumber = $invoiceService->generateSalesInvoiceNumber($cabangId, $taxable);

        $inv = Invoice::create([
            'invoice_number' => $invoiceNumber,
            'from_model_type' => SuratJalan::class,
            'from_model_id' => $sj->id,
            'sale_order_id' => $so->id,
            'surat_jalan_ids' => [$sj->id],
            'delivery_orders' => $sj->deliveryOrder->pluck('id')->values()->all(),
            'invoice_date' => $item['invoice_date'],
            'due_date' => $item['due_date'],
            'cabang_id' => $cabangId,
            'currency_id' => $so->currency_id ?? CurrencyConversionResolver::resolveCurrencyIdByCode('IDR') ?? Currency::first()?->id,
            'exchange_rate' => (float) ($so->exchange_rate ?? 1.0),
            'customer_name' => $item['customer']?->name ?? 'Customer Umum',
            'customer_phone' => $item['customer']?->phone ?? null,
            'subtotal' => $item['subtotal'],
            'dpp' => $item['dpp'],
            'dpp_nilai_lain' => $taxable ? round($item['dpp'] * 11 / 12, SalesInvoiceLineBuilder::invoiceDecimals()) : 0,
            'tax' => $item['tax'],
            'other_fee' => [],
            'shipping_dpp' => 0,
            'shipping_tax' => 0,
            'total' => $item['total'],
            'tipe_pajak' => $taxData['tipe_pajak'] ?? 'None',
            'ppn_rate' => $taxData['ppn_rate'] ?? 0,
            'status' => Invoice::STATUS_SENT,
        ]);

        foreach ($item['lineItems'] as $line) {
            $inv->invoiceItem()->create($line);
        }

        (new InvoiceObserver())->postSalesInvoice($inv->fresh());
        $createdInvoices[] = $inv->fresh(['accountReceivable']);
    }

    // Eksekusi Bagian 2: Opsi B INV-20261212-0003 <- DEP-20261212-0004 (Rp 1.255.000)
    if ($ready2 !== null) {
        /** @var Invoice $inv */
        $inv = Invoice::withoutGlobalScopes()->whereKey($ready2['invoice']->id)->lockForUpdate()->firstOrFail();
        /** @var AccountReceivable $ar */
        $ar = AccountReceivable::whereKey($ready2['ar']->id)->lockForUpdate()->firstOrFail();
        Deposit::where('from_model_type', Customer::class)->where('from_model_id', 19943)->lockForUpdate()->get();

        $depositAccount = Deposit::customerDepositAccount();
        $amount = $ready2['amount'];
        $payDate = $inv->invoice_date ? Carbon::parse($inv->invoice_date)->toDateString() : '2026-12-12';

        $receipt = CustomerReceipt::create([
            'customer_id' => 19943,
            'cabang_id' => (int) $inv->cabang_id,
            'invoice_id' => $inv->id,
            'selected_invoices' => [$inv->id],
            'invoice_receipts' => [$inv->id => $amount],
            'payment_date' => $payDate,
            'payment_method' => 'Deposit',
            'coa_id' => $depositAccount->id,
            'total_payment' => $amount,
            'total_payment_idr' => $amount,
            'overpayment_amount' => 0,
            'notes' => 'Realisasi deposit DEP-20261212-0004 (Opsi B temuan audit #2) untuk INV-20261212-0003; sisa Rp 11.000 selisih PPN ongkir.',
            'status' => 'Draft',
            'created_by' => Auth::id(),
            'currency_id' => $inv->currency_id,
            'exchange_rate' => (float) ($inv->exchange_rate ?: 1.0),
        ]);

        CustomerReceiptObserver::markArUpdatedInCreate($receipt->id);

        CustomerReceiptItem::create([
            'customer_receipt_id' => $receipt->id,
            'invoice_id' => $inv->id,
            'currency_id' => $inv->currency_id,
            'exchange_rate' => (float) ($inv->exchange_rate ?: 1.0),
            'method' => 'Deposit',
            'amount' => $amount,
            'amount_idr' => $amount,
            'coa_id' => $depositAccount->id,
            'payment_date' => $payDate,
            'selected_invoices' => [$inv->id],
        ]);

        $newPaid = round((float) $ar->paid + $amount, 2);
        $newRemaining = round(max(0.0, (float) $ar->remaining - $amount), 2);
        $arRate = (float) ($ar->exchange_rate ?: 1.0);
        $ar->update([
            'paid' => $newPaid,
            'remaining' => $newRemaining,
            'paid_original' => round($newPaid / $arRate, 4),
            'remaining_original' => round($newRemaining / $arRate, 4),
            'status' => $newRemaining <= 1.00 ? PaymentStatus::PAID->value : PaymentStatus::UNPAID->value,
        ]);

        $inv->forceFill(['status' => $newRemaining <= 1.00 ? Invoice::STATUS_PAID : Invoice::STATUS_PARTIALLY_PAID])->saveQuietly();
        $receipt->update(['status' => $newRemaining <= 1.00 ? 'Paid' : 'Partial']);
        app(LedgerPostingService::class)->postCustomerReceipt($receipt->fresh());

        $createdReceipt2 = $receipt->fresh();
    }
});

echo "\n--- HASIL EKSEKUSI & VERIFIKASI ---\n";
foreach ($createdInvoices as $ci) {
    $ar = $ci->accountReceivable;
    echo sprintf(
        "  [CREATED] %s (SO id=%d) | status=%s | total=Rp %s | AR paid=Rp %s | rem=Rp %s (%s)\n",
        $ci->invoice_number,
        $ci->sale_order_id,
        $ci->status,
        $rp($ci->total),
        $rp($ar?->paid),
        $rp($ar?->remaining),
        $ar?->status
    );
}
if ($createdReceipt2) {
    $inv2Now = Invoice::withoutGlobalScopes()->find($createdReceipt2->invoice_id);
    $ar2Now = AccountReceivable::where('invoice_id', $createdReceipt2->invoice_id)->whereNull('deleted_at')->first();
    $dep2Now = Deposit::where('deposit_number', 'DEP-20261212-0004')->first();
    echo sprintf(
        "  [CREATED] Receipt #%d (%s) | inv=%s (%s) | AR paid=Rp %s | AR rem=Rp %s (%s) | DEP rem=Rp %s (%s)\n",
        $createdReceipt2->id,
        $createdReceipt2->status,
        $inv2Now->invoice_number,
        $inv2Now->status,
        $rp($ar2Now?->paid),
        $rp($ar2Now?->remaining),
        $ar2Now?->status,
        $rp($dep2Now?->remaining_amount),
        $dep2Now?->status
    );
}

$glCheckAfter = DB::selectOne('SELECT COALESCE(SUM(debit),0) AS d, COALESCE(SUM(credit),0) AS c FROM journal_entries WHERE deleted_at IS NULL AND cabang_id = 2');
echo sprintf(
    "  GL cabang_id=2: Debit=Rp %s | Credit=Rp %s | Selisih=Rp %s\n",
    $rp($glCheckAfter->d),
    $rp($glCheckAfter->c),
    $rp((float) $glCheckAfter->d - (float) $glCheckAfter->c)
);
