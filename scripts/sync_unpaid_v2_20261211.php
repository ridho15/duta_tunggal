<?php

declare(strict_types=1);

/**
 * Skrip sinkronisasi data piutang & faktur penjualan V2 (PT Duta Tunggal - cabang_id = 2).
 * Default berjalan dalam mode --dry-run (tidak mengubah database & tidak menaikkan document_sequences).
 *
 * Penggunaan:
 *   php scripts/sync_unpaid_v2_20261211.php --dry-run
 *   php scripts/sync_unpaid_v2_20261211.php --execute
 */

require __DIR__ . '/../vendor/autoload.php';

$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AccountReceivable;
use App\Models\Cabang;
use App\Models\CreditNote;
use App\Models\Currency;
use App\Models\DeliveryOrder;
use App\Models\Deposit;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\SaleOrder;
use App\Models\SaleOrderItem;
use App\Models\SuratJalan;
use App\Models\User;
use App\Observers\InvoiceObserver;
use App\Services\InvoiceService;
use App\Services\SalesInvoiceLineBuilder;
use App\Services\SalesInvoiceTaxResolver;
use App\Support\CurrencyConversionResolver;
use App\Support\LineAmounts;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$args = array_slice($argv, 1);
$execute = in_array('--execute', $args, true);
$dryRun = ! $execute;

const TARGET_CABANG_ID = 2;

const DUPLICATE_LEGACY_SO_NUMBER = 'LEGACY-SO-DUA-00056227';
const SURVIVING_SO_NUMBER = 'SO-00165';
const DEDUP_ITEMS_LEGACY_SO_NUMBER = 'LEGACY-SO-DUA-00056221';

const TARGET_CREDIT_NOTES = [
    'CN-20261207-0514',
    'CN-20261207-0524',
    'CN-20261207-0537',
    'CN-20261207-0543',
    'CN-20261207-0545',
    'CN-20261207-0549',
    'CN-20261207-0551',
    'CN-20261207-0552',
    'CN-20261207-0557',
    'CN-20261207-0560',
    'CN-20261207-0561',
    'CN-20261207-0564',
];

const TARGET_SO_IDS_127 = [
    268684, 268686, 268688, 268689, 268694, 268702, 268703, 268704, 268706, 268707,
    268708, 268709, 268710, 268711, 268713, 268714, 268716, 268718, 268721, 268723,
    268728, 268732, 268742, 268743, 268744, 268745, 268746, 268747, 268755, 268756,
    268761, 268763, 268766, 268767, 268769, 268770, 268771, 268772, 268773, 268782,
    268783, 268785, 268786, 268787, 268788, 268804, 268805, 268806, 268807, 268814,
    268815, 268816, 268817, 268820, 268830, 268832, 268833, 268834, 268835, 268836,
    268837, 268838, 268843, 268844, 268845, 268848, 268849, 268851, 268852, 268853,
    268854, 268855, 268857, 268869, 268872, 268873, 268874, 268875, 268876, 268877,
    268878, 268879, 268885, 268889, 268890, 268893, 268897, 268898, 268899, 268900,
    268902, 268903, 268904, 268905, 268906, 268907, 268912, 268913, 268915, 268917,
    268921, 268925, 268931, 268933, 268935, 268942, 268943, 268944, 268945, 268946,
    268947, 268948, 268949, 268950, 268951, 268959, 268962, 268963, 268965, 268966,
    268967, 268969, 268970, 268971, 268975, 268976, 268977,
];

function fmtRp(float $value): string
{
    return number_format($value, 2, ',', '.');
}

function shippingAmountsForSo(float $ongkir, array $taxData): array
{
    if ($ongkir <= 0) {
        return ['dpp' => 0.0, 'ppn' => 0.0];
    }
    $taxRate = (float) ($taxData['ppn_rate'] ?? 0);
    $tipe = (string) ($taxData['tipe_pajak'] ?? 'None');
    $type = (! in_array($tipe, ['Inklusif', 'Eksklusif'], true) || $taxRate <= 0) ? 'Non Pajak' : 'Eksklusif';
    $calc = LineAmounts::calculate(1, $ongkir, 0, $taxRate, $type, SalesInvoiceLineBuilder::invoiceDecimals());

    return ['dpp' => (float) $calc['dpp'], 'ppn' => (float) $calc['ppn']];
}

echo "====================================================================\n";
echo 'SYNC UNPAID V2 (cabang_id=' . TARGET_CABANG_ID . ') | MODE: ' . ($dryRun ? 'DRY-RUN (READ-ONLY)' : 'EXECUTE (WRITE)') . "\n";
echo 'Waktu: ' . now()->toDateTimeString() . "\n";
echo "====================================================================\n\n";

$cabang = Cabang::find(TARGET_CABANG_ID);
if (! $cabang) {
    fwrite(STDERR, "ERROR: Cabang ID " . TARGET_CABANG_ID . " tidak ditemukan.\n");
    exit(1);
}
echo "Cabang: [{$cabang->id}] {$cabang->kode} - {$cabang->nama}\n";

$actor = User::query()->where('id', 1)->first() ?? User::query()->orderBy('id')->first();
if (! $actor) {
    fwrite(STDERR, "ERROR: User actor tidak ditemukan.\n");
    exit(1);
}
if ($execute) {
    Auth::loginUsingId($actor->id);
}
echo "Actor : [{$actor->id}] {$actor->name}\n\n";

// =========================================================================
// BAGIAN 1: BERSIHKAN DUPLIKAT LEGACY-SO-DUA-00056227 & ITEM LEGACY-SO-DUA-00056221
// =========================================================================
echo "--- BAGIAN 1: DUPLIKAT SO-00165 vs LEGACY-SO-DUA-00056227 & ITEM LEGACY-SO-DUA-00056221 ---\n";

$survivingSo = SaleOrder::withoutGlobalScopes()
    ->where('cabang_id', TARGET_CABANG_ID)
    ->where('so_number', SURVIVING_SO_NUMBER)
    ->first();
$dupLegacySo = SaleOrder::withoutGlobalScopes()
    ->where('cabang_id', TARGET_CABANG_ID)
    ->where('so_number', DUPLICATE_LEGACY_SO_NUMBER)
    ->first();

if (! $survivingSo) {
    echo '  [WARN] ' . SURVIVING_SO_NUMBER . " tidak ditemukan di database ini — pembersihan " . DUPLICATE_LEGACY_SO_NUMBER . " dilewati demi keamanan.\n";
} elseif (! $dupLegacySo) {
    echo "  [SKIP] " . DUPLICATE_LEGACY_SO_NUMBER . " tidak ada / sudah dihapus.\n";
} else {
    $survivingInv = Invoice::withoutGlobalScopes()
        ->where('sale_order_id', $survivingSo->id)
        ->whereNotIn('status', [Invoice::STATUS_CANCELLED, 'canceled'])
        ->first();
    $survivingDoCount = DB::table('delivery_sales_orders as dso')
        ->join('delivery_orders as do', 'do.id', '=', 'dso.delivery_order_id')
        ->where('dso.sales_order_id', $survivingSo->id)
        ->whereNull('dso.deleted_at')
        ->whereNull('do.deleted_at')
        ->count();

    $dupDoCount = DB::table('delivery_sales_orders as dso')
        ->join('delivery_orders as do', 'do.id', '=', 'dso.delivery_order_id')
        ->where('dso.sales_order_id', $dupLegacySo->id)
        ->whereNull('dso.deleted_at')
        ->whereNull('do.deleted_at')
        ->count();

    $dupInvoices = Invoice::withoutGlobalScopes()
        ->where('sale_order_id', $dupLegacySo->id)
        ->get();

    $blockReason = null;
    if (! $survivingInv || $survivingDoCount < 1) {
        $blockReason = SURVIVING_SO_NUMBER . " belum punya invoice aktif / DO aktif (inv=" . ($survivingInv?->invoice_number ?? 'NULL') . ", do={$survivingDoCount})";
    } elseif ($dupDoCount > 0) {
        $blockReason = DUPLICATE_LEGACY_SO_NUMBER . " ternyata memiliki {$dupDoCount} DO aktif";
    } else {
        foreach ($dupInvoices as $di) {
            $ar = AccountReceivable::withoutGlobalScopes()->where('invoice_id', $di->id)->first();
            $rcptCount = DB::table('customer_receipts')->where('invoice_id', $di->id)->whereNull('deleted_at')->count();
            $jeCount = JournalEntry::where('source_type', Invoice::class)->where('source_id', $di->id)->count();
            if (($ar && (float) $ar->paid > 0.005) || $rcptCount > 0 || $jeCount > 0) {
                $blockReason = "Invoice {$di->invoice_number} sudah ada pembayaran/jurnal (paid=" . ($ar?->paid ?? 0) . ", rcpt={$rcptCount}, je={$jeCount})";
                break;
            }
        }
    }

    if ($blockReason !== null) {
        echo "  [BLOCKED] " . DUPLICATE_LEGACY_SO_NUMBER . ": {$blockReason}\n";
    } else {
        $invSummary = $dupInvoices->map(fn (Invoice $i) => "{$i->invoice_number} (Rp " . fmtRp((float) $i->total) . ")")->implode(', ');
        $itemCount = $dupLegacySo->saleOrderItem()->count();
        echo "  [READY] Pertahankan " . SURVIVING_SO_NUMBER . " (inv={$survivingInv->invoice_number}, do={$survivingDoCount}); ";
        echo "soft-delete " . DUPLICATE_LEGACY_SO_NUMBER . " (items={$itemCount}, inv=[{$invSummary}])\n";

        if ($execute) {
            DB::transaction(function () use ($dupLegacySo, $dupInvoices) {
                foreach ($dupInvoices as $di) {
                    $di->invoiceItem()->delete();
                    $di->delete(); // InvoiceObserver::deleting() turut menghapus AR & AgeingSchedule
                }
                $dupLegacySo->saleOrderItem()->delete();
                $dupLegacySo->delete();
            });
            echo "  [DONE] Soft-delete " . DUPLICATE_LEGACY_SO_NUMBER . " + invoice/AR-nya berhasil.\n";
        }
    }
}

$dedupSo = SaleOrder::withoutGlobalScopes()
    ->where('cabang_id', TARGET_CABANG_ID)
    ->where('so_number', DEDUP_ITEMS_LEGACY_SO_NUMBER)
    ->first();

if (! $dedupSo) {
    echo "  [SKIP] " . DEDUP_ITEMS_LEGACY_SO_NUMBER . " tidak ditemukan.\n";
} else {
    $items = SaleOrderItem::where('sale_order_id', $dedupSo->id)->orderBy('id')->get();
    $seenKeys = [];
    $toDeleteIds = [];
    foreach ($items as $item) {
        $key = implode('|', [
            (int) $item->product_id,
            number_format((float) $item->quantity, 4, '.', ''),
            number_format((float) $item->unit_price, 6, '.', ''),
            number_format((float) ($item->discount ?? 0), 4, '.', ''),
        ]);
        if (isset($seenKeys[$key])) {
            $toDeleteIds[] = $item->id;
        } else {
            $seenKeys[$key] = $item->id;
        }
    }

    if ($toDeleteIds === []) {
        echo "  [SKIP] " . DEDUP_ITEMS_LEGACY_SO_NUMBER . " sudah bersih (baris=" . $items->count() . ").\n";
    } else {
        echo "  [READY] " . DEDUP_ITEMS_LEGACY_SO_NUMBER . ": total baris=" . $items->count() . ", unik=" . count($seenKeys) . ", hapus duplikat ids=[" . implode(',', $toDeleteIds) . "]\n";
        if ($execute) {
            DB::transaction(function () use ($toDeleteIds) {
                SaleOrderItem::whereIn('id', $toDeleteIds)->delete();
            });
            echo "  [DONE] Berhasil menghapus " . count($toDeleteIds) . " baris item duplikat.\n";
        }
    }
}
echo "\n";

// =========================================================================
// BAGIAN 2: 12 CREDIT NOTE (OPSI B — POTONG AR & ISSUED TANPA JOURNAL_ENTRIES)
// =========================================================================
echo "--- BAGIAN 2: 12 CREDIT NOTE RETUR SEBAGIAN (OPSI B: TANPA JURNAL GL) ---\n";

$cnSummary = ['ready' => 0, 'skip' => 0, 'blocked' => 0, 'total_cn_ready' => 0.0];
foreach (TARGET_CREDIT_NOTES as $cnNumber) {
    $cn = CreditNote::withoutGlobalScopes()
        ->where('cabang_id', TARGET_CABANG_ID)
        ->where('credit_note_number', $cnNumber)
        ->first();

    if (! $cn) {
        echo "  [BLOCKED] {$cnNumber}: tidak ditemukan di cabang " . TARGET_CABANG_ID . "\n";
        $cnSummary['blocked']++;
        continue;
    }
    if ($cn->status === CreditNote::STATUS_ISSUED) {
        echo "  [SKIP] {$cnNumber}: sudah berstatus issued (applied_to_ar=" . fmtRp((float) $cn->applied_to_ar) . ")\n";
        $cnSummary['skip']++;
        continue;
    }
    if ($cn->status !== CreditNote::STATUS_DRAFT) {
        echo "  [BLOCKED] {$cnNumber}: status tidak terduga ({$cn->status})\n";
        $cnSummary['blocked']++;
        continue;
    }

    $inv = Invoice::withoutGlobalScopes()->find($cn->invoice_id);
    $ar = $inv ? AccountReceivable::withoutGlobalScopes()->where('invoice_id', $inv->id)->first() : null;

    if (! $inv || ! str_starts_with((string) $inv->invoice_number, 'LEGACY-')) {
        echo "  [BLOCKED] {$cnNumber}: invoice asal bukan LEGACY- (" . ($inv?->invoice_number ?? 'NULL') . ")\n";
        $cnSummary['blocked']++;
        continue;
    }
    if (! $ar) {
        echo "  [BLOCKED] {$cnNumber}: AR untuk invoice {$inv->invoice_number} tidak ditemukan.\n";
        $cnSummary['blocked']++;
        continue;
    }

    $cnTotal = round((float) $cn->total, 2);
    $arTotalBefore = round((float) $ar->total, 2);
    $arPaidBefore = round((float) $ar->paid, 2);
    $arRemBefore = round((float) $ar->remaining, 2);

    if ($arPaidBefore > 0.005) {
        echo "  [BLOCKED] {$cnNumber}: AR {$inv->invoice_number} sudah ada paid=" . fmtRp($arPaidBefore) . "\n";
        $cnSummary['blocked']++;
        continue;
    }
    if ($cnTotal <= 0 || $cnTotal > $arRemBefore + 0.01) {
        echo "  [BLOCKED] {$cnNumber}: total CN (" . fmtRp($cnTotal) . ") melebihi remaining AR (" . fmtRp($arRemBefore) . ")\n";
        $cnSummary['blocked']++;
        continue;
    }

    $applyToAr = round(min($cnTotal, $arRemBefore), 2);
    $newTotal = max(0.0, round($arTotalBefore - $cnTotal, 2));
    $newRemaining = max(0.0, round($arRemBefore - $applyToAr, 2));
    $newStatus = $newRemaining > 0.005 ? 'Belum Lunas' : 'Lunas';

    echo "  [READY] {$cnNumber} ({$inv->invoice_number}): CN=" . fmtRp($cnTotal)
        . " | AR remaining " . fmtRp($arRemBefore) . " -> " . fmtRp($newRemaining) . " ({$newStatus})\n";

    $cnSummary['ready']++;
    $cnSummary['total_cn_ready'] += $cnTotal;

    if ($execute) {
        DB::transaction(function () use ($cn, $inv, $actor) {
            $lockedCn = CreditNote::withoutGlobalScopes()->lockForUpdate()->findOrFail($cn->id);
            if ($lockedCn->status === CreditNote::STATUS_ISSUED) {
                return;
            }
            $lockedAr = AccountReceivable::withoutGlobalScopes()->where('invoice_id', $inv->id)->lockForUpdate()->firstOrFail();

            $total = round((float) $lockedCn->total, 2);
            $applyToAr = round(min($total, max(0.0, (float) $lockedAr->remaining)), 2);
            $rate = (float) ($lockedAr->exchange_rate ?: 1) ?: 1.0;

            $lockedAr->total = max(0.0, round((float) $lockedAr->total - $total, 2));
            $lockedAr->remaining = max(0.0, round((float) $lockedAr->remaining - $applyToAr, 2));
            $lockedAr->total_original = round((float) $lockedAr->total / $rate, 4);
            $lockedAr->remaining_original = round((float) $lockedAr->remaining / $rate, 4);
            $lockedAr->status = (float) $lockedAr->remaining > 0.005 ? 'Belum Lunas' : 'Lunas';
            $lockedAr->save();

            if ((float) $lockedAr->remaining <= 0.005 && $lockedAr->ageingSchedule()->exists()) {
                $lockedAr->ageingSchedule->delete();
            }

            $lockedCn->forceFill([
                'status' => CreditNote::STATUS_ISSUED,
                'applied_to_ar' => $applyToAr,
                'applied_to_deposit' => 0,
                'applied_to_refund' => 0,
                'issued_by' => $actor->id,
                'issued_at' => now(),
            ])->save();
        });
    }
}
echo "Ringkasan 12 CN: ready={$cnSummary['ready']}, skip={$cnSummary['skip']}, blocked={$cnSummary['blocked']}, total_CN=" . fmtRp($cnSummary['total_cn_ready']) . "\n\n";

// =========================================================================
// BAGIAN 3: TERBITKAN INVOICE & AR UNTUK 127 SO NON-LEGACY (08-11 DES 2026)
// =========================================================================
echo "--- BAGIAN 3: PENERBITAN INVOICE & AR UNTUK 127 SO NON-LEGACY (invoice_date = tanggal SO) ---\n";

$taxResolver = app(SalesInvoiceTaxResolver::class);
$lineBuilder = app(SalesInvoiceLineBuilder::class);
$invoiceService = app(InvoiceService::class);
$defaultCurrencyId = CurrencyConversionResolver::resolveCurrencyIdByCode('IDR') ?? Currency::first()?->id;

$invSummary = [
    'ready' => 0,
    'skip_already_invoiced' => 0,
    'blocked' => 0,
    'total_so_grand' => 0.0,
    'total_inv_computed' => 0.0,
    'diff_gt_5' => [],
];

foreach (TARGET_SO_IDS_127 as $soId) {
    $so = SaleOrder::withoutGlobalScopes()
        ->with(['customer', 'saleOrderItem'])
        ->where('cabang_id', TARGET_CABANG_ID)
        ->find($soId);

    if (! $so) {
        echo "  [BLOCKED] SO ID {$soId}: tidak ditemukan.\n";
        $invSummary['blocked']++;
        continue;
    }

    if (in_array($so->status, ['canceled', 'reject', 'draft', 'request_approve', 'approved'], true)) {
        echo "  [BLOCKED] {$so->so_number}: status SO={$so->status} (bukan received/completed/partially_delivered).\n";
        $invSummary['blocked']++;
        continue;
    }

    $existingActiveInv = Invoice::withoutGlobalScopes()
        ->where('sale_order_id', $so->id)
        ->whereNotIn('status', [Invoice::STATUS_CANCELLED, 'canceled'])
        ->first();
    if ($existingActiveInv) {
        echo "  [SKIP] {$so->so_number}: sudah punya invoice aktif {$existingActiveInv->invoice_number}.\n";
        $invSummary['skip_already_invoiced']++;
        continue;
    }

    // Ambil semua SJ Terbit (status=1) yang tertaut ke DO aktif SO ini dan belum difakturkan
    $sjIds = DB::table('delivery_sales_orders as dso')
        ->join('delivery_orders as do', 'do.id', '=', 'dso.delivery_order_id')
        ->join('surat_jalan_delivery_orders as sjdo', 'sjdo.delivery_order_id', '=', 'do.id')
        ->join('surat_jalans as sj', 'sj.id', '=', 'sjdo.surat_jalan_id')
        ->where('dso.sales_order_id', $so->id)
        ->whereNull('dso.deleted_at')
        ->whereNull('do.deleted_at')
        ->whereNull('sjdo.deleted_at')
        ->whereNull('sj.deleted_at')
        ->where('sj.status', SuratJalan::STATUS_ISSUED)
        ->whereNotIn('do.status', ['closed', 'canceled', 'cancelled', 'reject', 'delivery_failed'])
        ->distinct()
        ->pluck('sj.id')
        ->all();

    if ($sjIds === []) {
        echo "  [BLOCKED] {$so->so_number}: tidak ada SJ Terbit dari DO aktif.\n";
        $invSummary['blocked']++;
        continue;
    }

    $sjs = SuratJalan::withoutGlobalScopes()
        ->with(['deliveryOrder.salesOrders.customer', 'deliveryOrder.deliveryOrderItem.saleOrderItem', 'deliveryOrder.deliveryOrderItem.product'])
        ->whereIn('id', $sjIds)
        ->orderBy('id')
        ->get()
        ->reject(fn (SuratJalan $sj) => $sj->isInvoiced())
        ->values();

    if ($sjs->isEmpty()) {
        echo "  [SKIP] {$so->so_number}: seluruh SJ Terbit sudah tertaut ke invoice aktif.\n";
        $invSummary['skip_already_invoiced']++;
        continue;
    }

    // Pastikan tidak ada SJ lintas SO (harus 1 SO) atau lintas cabang
    $allSoIds = $sjs->flatMap(fn ($sj) => $sj->deliveryOrder)->flatMap(fn ($do) => $do->salesOrders)->pluck('id')->unique()->values();
    if ($allSoIds->count() > 1 || (int) $allSoIds->first() !== (int) $so->id) {
        echo "  [BLOCKED] {$so->so_number}: SJ tertaut ke lebih dari satu SO ([" . $allSoIds->implode(',') . "]).\n";
        $invSummary['blocked']++;
        continue;
    }

    $reservedDeposit = $so->customer_id ? Deposit::reservedForCustomer((int) $so->customer_id, (int) $so->id) : 0.0;
    if ($reservedDeposit > 0.005) {
        echo "  [BLOCKED] {$so->so_number}: punya deposit_reserved=" . fmtRp($reservedDeposit) . " (akan otomatis lunas jika diterbitkan!).\n";
        $invSummary['blocked']++;
        continue;
    }

    $taxData = $taxResolver->resolveFromSaleOrder($so);
    $taxRate = (float) ($taxData['ppn_rate'] ?? 0);
    $taxType = (string) ($taxData['tipe_pajak'] ?? 'None');
    $taxable = $taxRate > 0;

    $lineItems = [];
    $subtotal = 0.0;
    $totalTax = 0.0;
    $seenDoIds = [];

    foreach ($sjs as $sj) {
        foreach ($sj->deliveryOrder as $do) {
            if (isset($seenDoIds[$do->id])) {
                continue;
            }
            if (in_array($do->status, ['closed', 'canceled', 'cancelled', 'reject', 'delivery_failed'], true)) {
                continue;
            }
            $seenDoIds[$do->id] = true;

            foreach ($do->deliveryOrderItem as $doItem) {
                $qty = (float) $doItem->quantity;
                if ($qty <= 0) {
                    continue;
                }
                $soItem = $doItem->saleOrderItem;
                $unitPriceGross = $soItem ? (float) $soItem->unit_price : (float) ($doItem->product?->sell_price ?? 0);
                $discountPct = $soItem ? (float) ($soItem->discount ?? 0) : 0.0;

                $attrs = $lineBuilder->attributes(
                    $doItem->product_id,
                    $qty,
                    $unitPriceGross,
                    $discountPct,
                    $taxRate,
                    $taxType,
                    $doItem->product?->sales_coa_id
                );

                $lineItems[] = $attrs;
                $subtotal += (float) $attrs['subtotal'];
                $totalTax += (float) $attrs['tax_amount'];
            }
        }
    }

    $shipping = shippingAmountsForSo((float) ($so->shipping_cost ?? 0), $taxData);
    $dpp = $subtotal + $shipping['dpp'];
    $totalAmount = $subtotal + $totalTax + $shipping['dpp'] + $shipping['ppn'];

    if ($lineItems === [] || $totalAmount <= 0) {
        echo "  [BLOCKED] {$so->so_number}: nilai invoice terhitung Rp 0 atau item kosong.\n";
        $invSummary['blocked']++;
        continue;
    }

    $invoiceDate = Carbon::parse($so->order_date)->toDateString();
    $tempo = (int) ($so->tempo_pembayaran ?? $so->customer?->tempo_kredit ?? 30);
    $dueDate = Carbon::parse($invoiceDate)->addDays(max(0, $tempo))->toDateString();
    $soGrand = $so->grandTotal();
    $diff = round($totalAmount - $soGrand, 2);

    $invSummary['ready']++;
    $invSummary['total_so_grand'] += $soGrand;
    $invSummary['total_inv_computed'] += $totalAmount;

    if (abs($diff) > 5.0) {
        $invSummary['diff_gt_5'][] = sprintf(
            '%s (%s): SO=%s, InvSJ=%s, selisih=%s, status=%s, sj=[%s]',
            $so->so_number,
            $so->customer?->name,
            fmtRp($soGrand),
            fmtRp($totalAmount),
            fmtRp($diff),
            $so->status,
            $sjs->pluck('sj_number')->implode(',')
        );
    }

    if ($dryRun) {
        $flag = abs($diff) > 5.0 ? ' [DIFF>5]' : '';
        echo sprintf(
            "  [READY]%s %s | tgl=%s (due %s) | %s | tax=%s(%s%%) | SO=%s | Inv=%s | SJ=%s\n",
            $flag,
            $so->so_number,
            $invoiceDate,
            $dueDate,
            $so->customer?->name,
            $taxType,
            $taxRate,
            fmtRp($soGrand),
            fmtRp($totalAmount),
            $sjs->pluck('sj_number')->implode(',')
        );
    } else {
        $createdInv = DB::transaction(function () use (
            $so,
            $sjs,
            $seenDoIds,
            $lineItems,
            $subtotal,
            $dpp,
            $totalTax,
            $shipping,
            $totalAmount,
            $taxData,
            $taxable,
            $invoiceDate,
            $dueDate,
            $invoiceService,
            $defaultCurrencyId
        ) {
            $selectedSjIds = $sjs->pluck('id')->all();
            $lockedSjs = SuratJalan::withoutGlobalScopes()
                ->whereIn('id', $selectedSjIds)
                ->lockForUpdate()
                ->get();

            foreach ($lockedSjs as $lsj) {
                if ($lsj->status !== SuratJalan::STATUS_ISSUED || $lsj->isInvoiced()) {
                    throw new \RuntimeException("SJ {$lsj->sj_number} tidak valid atau sudah difakturkan.");
                }
            }

            $cabangId = $lockedSjs->pluck('cabang_id')->filter()->first() ?? $so->cabang_id;
            $invoiceNumber = $invoiceService->generateSalesInvoiceNumber((int) $cabangId, $taxable);

            $inv = Invoice::create([
                'invoice_number' => $invoiceNumber,
                'from_model_type' => SuratJalan::class,
                'from_model_id' => $lockedSjs->first()->id,
                'surat_jalan_ids' => $lockedSjs->pluck('id')->values()->all(),
                'delivery_orders' => array_keys($seenDoIds),
                'invoice_date' => $invoiceDate,
                'due_date' => $dueDate,
                'cabang_id' => $cabangId,
                'currency_id' => $so->currency_id ?? $defaultCurrencyId,
                'exchange_rate' => (float) ($so->exchange_rate ?? 1.0),
                'customer_name' => $so->customer?->name ?? 'Customer Umum',
                'customer_phone' => $so->customer?->phone ?? null,
                'subtotal' => $subtotal,
                'dpp' => $dpp,
                'dpp_nilai_lain' => $taxable ? round($dpp * 11 / 12, SalesInvoiceLineBuilder::invoiceDecimals()) : 0,
                'tax' => $totalTax + $shipping['ppn'],
                'other_fee' => [],
                'shipping_dpp' => $shipping['dpp'],
                'shipping_tax' => $shipping['ppn'],
                'total' => $totalAmount,
                'tipe_pajak' => $taxData['tipe_pajak'] ?? 'None',
                'ppn_rate' => $taxData['ppn_rate'] ?? 0,
                'status' => Invoice::STATUS_SENT,
                'notes' => "Penerbitan faktur sinkronisasi dari SJ untuk {$so->so_number}",
            ]);

            foreach ($lineItems as $line) {
                $inv->invoiceItem()->create($line);
            }

            (new InvoiceObserver())->postSalesInvoice($inv->fresh());

            return $inv->fresh();
        });

        echo "  [DONE] {$so->so_number} -> {$createdInv->invoice_number} (tgl={$invoiceDate}, total=" . fmtRp((float) $createdInv->total) . ")\n";
    }
}

echo "\nRingkasan 127 SO:\n";
echo "  ready                : {$invSummary['ready']}\n";
echo "  skip_already_invoiced: {$invSummary['skip_already_invoiced']}\n";
echo "  blocked              : {$invSummary['blocked']}\n";
echo "  sum_grand_total_SO   : Rp " . fmtRp($invSummary['total_so_grand']) . "\n";
echo "  sum_invoice_terhitung: Rp " . fmtRp($invSummary['total_inv_computed']) . "\n";

if ($invSummary['diff_gt_5'] !== []) {
    echo "  Selisih > Rp 5 antara SO dan SJ (" . count($invSummary['diff_gt_5']) . " SO):\n";
    foreach ($invSummary['diff_gt_5'] as $msg) {
        echo "    - {$msg}\n";
    }
}

echo "\n====================================================================\n";
echo ($dryRun ? 'DRY-RUN SELESAI (TIDAK ADA DATA YANG DIUBAH).' : 'EKSEKUSI SELESAI.') . "\n";
echo "====================================================================\n";
