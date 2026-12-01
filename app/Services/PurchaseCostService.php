<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\AccountPayable;
use App\Models\ChartOfAccount;
use App\Models\Currency;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseCost;
use App\Models\PurchaseCostBill;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Landed cost v2 (docs/sdlc/SPEC-landed-cost-v2.md, Ko Handy 30 Nov + 1 Des 2026).
 *
 * - Dasar serapan = barang di Invoice Pembelian: % serap = amount barang ÷ total amount barang invoice; serapan = biaya × %;
 *   per pcs = serapan ÷ qty; HPP setelah serapan = unit price + per pcs.
 * - AVERAGING: seluruh serapan menaikkan HPP rata-rata stok yang tersisa (Dr Persediaan); hanya bila stok produk habis
 *   biayanya langsung ke HPP penjualan (Dr HPP). Penjualan yang sudah lewat tidak diubah.
 * - Step 1 (biaya supplier barang, ikut hutang invoice): saat invoice diposting Dr 2100.20 (LedgerPostingService), lalu
 *   serapan Dr Persediaan/HPP / Cr 2100.20 per REF.
 * - Step 2 (biaya pihak ke-3, tanpa vendor): per REF Dr Persediaan/HPP (atau akun beban bila tidak masuk HPP) / Cr 2100.20.
 * - Step 3 (Tagihan Biaya Vendor): Dr 2100.20 (Σ REF) + Dr PPN Masukan / Cr Hutang Dagang; Invoice + AccountPayable + ageing
 *   sehingga bisa dibayar di Pembayaran Hutang (PPh 23 dipotong saat bayar).
 */
class PurchaseCostService
{
    private const EPS = 0.005;

    // ------------------------------------------------------------------ dasar serapan

    /** Kurs invoice pembelian (IDR = 1). */
    public static function invoiceRate(Invoice $invoice): float
    {
        $rate = (float) ($invoice->exchange_rate ?? 1);

        return $rate > 0 ? $rate : 1.0;
    }

    public static function isAssetInvoice(Invoice $invoice): bool
    {
        return $invoice->from_model_type === PurchaseOrder::class && $invoice->from_model_id
            && (bool) PurchaseOrder::withoutGlobalScopes()->whereKey($invoice->from_model_id)->value('is_asset');
    }

    /**
     * Biaya supplier barang yang ditandai "masuk HPP" (other_fee[].masuk_hpp, Step 1), nominal IDR per baris.
     * Faktur lama (tanpa tanda) dan invoice pembelian aset: kosong (biaya lain tetap ke beban seperti dulu).
     *
     * @return array<int, array{name:string, amount:float, amount_idr:float}>
     */
    public static function supplierHppFees(Invoice $invoice, float $rate): array
    {
        if ($invoice->from_model_type !== PurchaseOrder::class || self::isAssetInvoice($invoice)) {
            return [];
        }
        $lines = [];
        foreach ((array) $invoice->other_fee as $fee) {
            if (! is_array($fee) || ! filter_var($fee['masuk_hpp'] ?? false, FILTER_VALIDATE_BOOLEAN) || (float) ($fee['amount'] ?? 0) <= 0) {
                continue;
            }
            $amount = round((float) $fee['amount'], 2);
            $lines[] = ['name' => (string) ($fee['name'] ?? 'Biaya supplier'), 'amount' => $amount, 'amount_idr' => round($amount * $rate, 2)];
        }

        return $lines;
    }

    /** Faktur dengan biaya lain bertanda masuk_hpp (format v2): semua baris biaya dihitung per baris. */
    public static function hasFlaggedFees(Invoice $invoice): bool
    {
        foreach ((array) $invoice->other_fee as $fee) {
            if (is_array($fee) && array_key_exists('masuk_hpp', $fee)) {
                return true;
            }
        }

        return false;
    }

    /** Mata uang biaya: IDR dan mata uang invoice (kurs invoice). */
    public function currencyOptions(Invoice $invoice): Collection
    {
        $options = collect();
        $idr = Currency::query()->where('code', 'IDR')->first();
        if ($idr) {
            $options->put($idr->id, ['id' => $idr->id, 'code' => 'IDR', 'rate' => 1.0]);
        }
        $cur = $invoice->currency_id ? Currency::query()->find($invoice->currency_id) : null;
        if ($cur && $cur->code !== 'IDR') {
            $options->put($cur->id, ['id' => $cur->id, 'code' => $cur->code, 'rate' => self::invoiceRate($invoice)]);
        }

        return $options->values();
    }

    /** Barang invoice yang menyerap biaya: amount = subtotal baris (qty × harga, DPP) × kurs invoice. */
    public function basis(Invoice $invoice): Collection
    {
        $rate = self::invoiceRate($invoice);

        return InvoiceItem::query()->where('invoice_id', $invoice->id)->with('product')->orderBy('id')->get()
            ->map(function (InvoiceItem $item) use ($rate) {
                $qty = (float) $item->quantity;
                $sub = (float) ($item->subtotal ?: (float) $item->price * $qty);

                return ['item' => $item, 'qty' => $qty, 'unit_idr' => $qty > 0 ? round($sub * $rate / $qty, 4) : 0.0, 'value_idr' => round($sub * $rate, 2)];
            })->filter(fn ($r) => $r['qty'] > 0 && $r['value_idr'] > 0)->values();
    }

    /**
     * Rincian serapan (tanpa menulis), averaging.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allocate(Invoice $invoice, float $amountIdr): array
    {
        $rows = $this->basis($invoice);
        $totalValue = (float) $rows->sum('value_idr');
        if ($rows->isEmpty() || $totalValue <= 0) {
            throw ValidationException::withMessages(['amount' => "Invoice {$invoice->invoice_number} tidak punya barang bernilai untuk menyerap biaya. Solusi: periksa qty dan harga barang di invoice, atau catat biaya sebagai \"tidak masuk HPP\"."]);
        }

        $onHand = [];
        $result = [];
        $allocated = 0.0;
        foreach ($rows as $i => $r) {
            $item = $r['item'];
            $share = $r['value_idr'] / $totalValue;
            $absorbed = $i === $rows->count() - 1 ? round($amountIdr - $allocated, 2) : round($amountIdr * $share, 2);
            $allocated += $absorbed;
            $pid = (int) $item->product_id;
            $onHand[$pid] ??= max(0.0, (float) InventoryStock::query()->where('product_id', $pid)->sum('qty_available'));
            $stockIdr = $onHand[$pid] > 0 ? $absorbed : 0.0;   // stok habis → tidak ada yang menyerap → HPP penjualan

            $result[] = [
                'invoice_item_id' => $item->id, 'product_id' => $pid, 'product' => $item->product,
                'qty' => $r['qty'], 'unit_idr' => $r['unit_idr'], 'goods_value_idr' => $r['value_idr'], 'share_pct' => round($share * 100, 6),
                'absorbed_idr' => $absorbed, 'per_unit_idr' => round($absorbed / $r['qty'], 6),
                'stock_qty' => $onHand[$pid], 'stock_idr' => $stockIdr, 'sold_idr' => round($absorbed - $stockIdr, 2),
            ];
        }

        return $result;
    }

    // ------------------------------------------------------------------ syarat invoice

    /** Alasan biaya tidak bisa ditambah / dibatalkan pada invoice ini, atau null bila boleh. */
    public function blockReason(Invoice $invoice): ?string
    {
        $status = strtolower((string) $invoice->status);
        if ($invoice->from_model_type !== PurchaseOrder::class) {
            return 'Biaya landed cost hanya untuk invoice pembelian barang.';
        }
        if ($status === Invoice::STATUS_DRAFT) {
            return 'Invoice masih draf, belum diposting. Solusi: posting invoice dulu, lalu tambahkan biaya.';
        }
        if ($status === Invoice::STATUS_CANCELLED) {
            return 'Invoice sudah dibatalkan, biaya tidak bisa ditambah atau diubah.';
        }
        if (self::isAssetInvoice($invoice)) {
            return 'Invoice pembelian aset tetap tidak menyerap landed cost ke HPP barang. Solusi: catat biaya lewat modul aset / Permintaan Bayar.';
        }
        $ap = AccountPayable::withoutGlobalScopes()->where('invoice_id', $invoice->id)->first();
        if ($status === Invoice::STATUS_PAID || ($ap && (float) $ap->remaining <= 0.01)) {
            return 'Invoice pembelian sudah LUNAS. Sesuai aturan, biaya hanya bisa ditambah atau dibatalkan sampai invoice lunas.';
        }

        return null;
    }

    // ------------------------------------------------------------------ Step 1 & 2

    /** Step 1: buat REF + serapan untuk biaya supplier "masuk HPP" saat invoice diposting (aman diulang). */
    public function postSupplierFees(Invoice $invoice, ?int $userId = null): void
    {
        $fees = self::supplierHppFees($invoice, self::invoiceRate($invoice));
        if ($fees === [] || PurchaseCost::query()->where('invoice_id', $invoice->id)->where('source', PurchaseCost::SOURCE_SUPPLIER)->exists()) {
            return;
        }
        foreach ($fees as $fee) {
            $cost = PurchaseCost::create([
                'number' => $this->nextNumber('REF', PurchaseCost::class), 'invoice_id' => $invoice->id, 'source' => PurchaseCost::SOURCE_SUPPLIER,
                'description' => $fee['name'], 'currency_id' => $invoice->currency_id, 'exchange_rate' => self::invoiceRate($invoice),
                'amount' => $fee['amount'], 'amount_idr' => $fee['amount_idr'], 'masuk_hpp' => true,
                'cost_date' => $invoice->invoice_date ?? now(), 'status' => PurchaseCost::STATUS_POSTED, 'cabang_id' => $invoice->cabang_id, 'created_by' => $userId,
            ]);
            $this->postCost($cost, $invoice);
        }
    }

    /** Step 2: biaya pihak ke-3 (tanpa vendor) → REF baru, langsung diserap / dibebankan. */
    public function addThirdPartyCost(Invoice $invoice, array $data, User $user): PurchaseCost
    {
        return DB::transaction(function () use ($invoice, $data, $user) {
            $invoice = Invoice::withoutGlobalScopes()->lockForUpdate()->findOrFail($invoice->id);
            if ($reason = $this->blockReason($invoice)) {
                throw ValidationException::withMessages(['amount' => $reason]);
            }
            $currency = $this->currencyOptions($invoice)->firstWhere('id', (int) ($data['currency_id'] ?? 0));
            if (! $currency) {
                throw ValidationException::withMessages(['currency_id' => 'Mata uang biaya harus IDR atau mata uang invoice ini (kurs = kurs invoice pembelian).']);
            }
            $amount = round((float) $data['amount'], 2);
            if ($amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'Nominal biaya harus lebih dari 0.']);
            }
            $hpp = filter_var($data['masuk_hpp'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $expense = $hpp ? null : (int) ($data['expense_coa_id'] ?? 0);
            if (! $hpp && ! ExpenseRequestService::expenseAccountQuery()->whereKey($expense)->exists()) {
                throw ValidationException::withMessages(['expense_coa_id' => 'Biaya yang tidak masuk HPP wajib memilih akun beban.']);
            }
            $cost = PurchaseCost::create([
                'number' => $this->nextNumber('REF', PurchaseCost::class), 'invoice_id' => $invoice->id, 'source' => PurchaseCost::SOURCE_THIRD_PARTY,
                'description' => trim((string) $data['description']), 'currency_id' => $currency['id'], 'exchange_rate' => $currency['rate'],
                'amount' => $amount, 'amount_idr' => round($amount * $currency['rate'], 2), 'masuk_hpp' => $hpp, 'expense_coa_id' => $expense ?: null,
                'cost_date' => $data['cost_date'] ?? now()->toDateString(), 'status' => PurchaseCost::STATUS_POSTED,
                'cabang_id' => $invoice->cabang_id ?? $user->cabang_id, 'created_by' => $user->getKey(),
            ]);
            $this->postCost($cost, $invoice);

            return $cost->fresh('allocations.product');
        });
    }

    /** Jurnal + serapan satu REF: Dr Persediaan / HPP (atau beban) / Cr 2100.20; HPP rata-rata stok dinaikkan. */
    private function postCost(PurchaseCost $cost, Invoice $invoice): void
    {
        $entries = [];
        $allocations = $cost->masuk_hpp ? $this->allocate($invoice, (float) $cost->amount_idr) : [];
        $perProduct = [];
        foreach ($allocations as $a) {
            /** @var Product $product */
            $product = $a['product'];
            $this->entry($entries, $product->resolveInventoryCoaOrDefault(), "{$cost->number} {$cost->description}: {$product->name} (stok)", $a['stock_idr'], 0, "Akun persediaan produk {$product->name}");
            $this->entry($entries, $product->resolveCogsCoaOrDefault(), "{$cost->number} {$cost->description}: {$product->name} (stok habis, ke HPP)", $a['sold_idr'], 0, "Akun HPP produk {$product->name}");
            $perProduct[$a['product_id']] = ($perProduct[$a['product_id']] ?? 0) + $a['stock_idr'];
        }
        if (! $cost->masuk_hpp) {
            $this->entry($entries, $cost->expenseCoa, "{$cost->number} {$cost->description} (tidak masuk HPP)", $cost->amount_idr, 0, 'Akun beban biaya');
        }
        $this->entry($entries, $this->unbilledCoa(), "{$cost->number} {$cost->description}: biaya pembelian belum ditagih ({$invoice->invoice_number})", 0, $cost->amount_idr, 'Akun ' . config('coa.purchase_cost_unbilled', '2100.20') . ' Biaya Pembelian Belum Ditagih');
        $this->writeJournal($cost, $cost->number, $entries, $cost->cost_date->toDateString(), $cost->cabang_id);

        // HPP rata-rata baru untuk stok yang masih ada
        $before = [];
        foreach ($perProduct as $pid => $stockIdr) {
            $product = Product::withoutGlobalScopes()->lockForUpdate()->find($pid);
            $qty = max(0.0, (float) InventoryStock::query()->where('product_id', $pid)->sum('qty_available'));
            $before[$pid] = (float) $product->cost_price;
            if ($qty > 0 && $stockIdr > 0) {
                $product->forceFill(['cost_price' => round(((float) $product->cost_price * $qty + $stockIdr) / $qty, 4)])->saveQuietly();
            }
        }
        foreach ($allocations as $a) {
            $cost->allocations()->create(collect($a)->except(['product'])->all() + [
                'cost_before' => $before[$a['product_id']] ?? 0,
                'cost_after' => (float) Product::withoutGlobalScopes()->whereKey($a['product_id'])->value('cost_price'),
            ]);
        }
    }

    // ------------------------------------------------------------------ batal REF

    /** Batal REF pihak ke-3: belum ditagih & invoice belum lunas. Jurnal dibalik; HPP stok yang masih ada diturunkan. */
    public function cancelCost(PurchaseCost $cost, User $user, string $reason): PurchaseCost
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['cancel_reason' => 'Isi alasan pembatalan REF.']);
        }

        return DB::transaction(function () use ($cost, $user, $reason) {
            $cost = PurchaseCost::query()->lockForUpdate()->findOrFail($cost->id);
            if (! $cost->isActive()) {
                throw ValidationException::withMessages(['status' => "{$cost->number} sudah dibatalkan."]);
            }
            if (! $cost->isThirdParty()) {
                throw ValidationException::withMessages(['status' => "{$cost->number} adalah biaya dari supplier barang dan ikut hutang invoice. Solusi: bila salah, batalkan invoice pembeliannya lalu buat ulang."]);
            }
            if ($cost->isBilled()) {
                $bill = $cost->bill;
                throw ValidationException::withMessages(['status' => "{$cost->number} sudah ditagih di {$bill?->number}. Solusi: batalkan tagihan vendor itu dulu (hanya bila belum dibayar), baru REF."]);
            }
            $invoice = Invoice::withoutGlobalScopes()->lockForUpdate()->findOrFail($cost->invoice_id);
            if ($block = $this->blockReason($invoice)) {
                throw ValidationException::withMessages(['status' => $block]);
            }
            $this->reverseCost($cost, $user->getKey(), $reason);

            return $cost->fresh();
        });
    }

    /** Dipanggil saat invoice pembelian dibatalkan: REF supplier ikut batal; REF pihak ke-3 aktif menghalangi. */
    public function thirdPartyBlockReason(Invoice $invoice): ?string
    {
        $refs = PurchaseCost::query()->where('invoice_id', $invoice->id)->active()->where('source', PurchaseCost::SOURCE_THIRD_PARTY)->pluck('number');

        return $refs->isEmpty() ? null
            : 'Invoice masih punya biaya pihak ke-3 aktif (' . $refs->implode(', ') . '). Solusi: batalkan REF tersebut dulu (batalkan tagihan vendornya bila sudah ditagih).';
    }

    public function cancelSupplierCosts(Invoice $invoice, ?int $userId, string $reason): void
    {
        foreach (PurchaseCost::query()->where('invoice_id', $invoice->id)->active()->where('source', PurchaseCost::SOURCE_SUPPLIER)->lockForUpdate()->get() as $cost) {
            $this->reverseCost($cost, $userId, 'Invoice dibatalkan: ' . $reason);
        }
    }

    private function reverseCost(PurchaseCost $cost, ?int $userId, string $reason): void
    {
        $entries = $cost->journalEntries()->withoutGlobalScopes()->where('description', 'not like', 'Batal %')->get()
            ->map(fn ($e) => ['coa_id' => $e->coa_id, 'description' => 'Batal ' . $e->description, 'debit' => (float) $e->credit, 'credit' => (float) $e->debit])->all();

        // Porsi yang sudah tidak ada di stok tidak bisa dikeluarkan dari persediaan → ke HPP penjualan
        foreach ($cost->allocations()->with('product')->get() as $a) {
            if ($a->stock_idr <= 0) {
                continue;
            }
            $product = Product::withoutGlobalScopes()->lockForUpdate()->find($a->product_id);
            $qty = max(0.0, (float) InventoryStock::query()->where('product_id', $a->product_id)->sum('qty_available'));
            $fromStock = $a->stock_qty > 0 ? round($a->stock_idr * min(1.0, $qty / $a->stock_qty), 2) : 0.0;
            $moved = round($a->stock_idr - $fromStock, 2);
            if ($moved > 0) {
                $inv = $product->resolveInventoryCoaOrDefault();
                foreach ($entries as &$e) {
                    if ($inv && $e['coa_id'] === $inv->id && $e['credit'] >= $moved) {
                        $e['credit'] = round($e['credit'] - $moved, 2);
                        break;
                    }
                }
                unset($e);
                $entries[] = ['coa_id' => $product->resolveCogsCoaOrDefault()?->id ?? $inv?->id, 'description' => "Batal {$cost->number}: {$product->name} (stok sudah keluar, ke HPP)", 'debit' => 0, 'credit' => $moved];
            }
            if ($qty > 0 && $fromStock > 0) {
                $product->forceFill(['cost_price' => round(max(0.0, ((float) $product->cost_price * $qty - $fromStock) / $qty), 4)])->saveQuietly();
            }
        }
        $this->writeJournal($cost, $cost->number, array_values(array_filter($entries, fn ($e) => $e['debit'] > 0 || $e['credit'] > 0)), now()->toDateString(), $cost->cabang_id, 'Batal ');
        $cost->update(['status' => PurchaseCost::STATUS_CANCELLED, 'cancelled_by' => $userId, 'cancelled_at' => now(), 'cancel_reason' => $reason]);
    }

    // ------------------------------------------------------------------ Step 3: tagihan vendor

    public function createBill(array $data, User $user): PurchaseCostBill
    {
        $ids = collect($data['ref_ids'] ?? [])->map(fn ($v) => (int) $v)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            throw ValidationException::withMessages(['ref_ids' => 'Pilih minimal satu REF yang belum ditagih.']);
        }
        $supplier = Supplier::withoutGlobalScopes()->find((int) ($data['supplier_id'] ?? 0));
        if (! $supplier) {
            throw ValidationException::withMessages(['supplier_id' => 'Pilih vendor penagih.']);
        }

        return DB::transaction(function () use ($data, $user, $ids, $supplier) {
            $refs = PurchaseCost::query()->whereIn('id', $ids)->lockForUpdate()->orderBy('id')->get();
            if ($refs->count() !== $ids->count()) {
                throw ValidationException::withMessages(['ref_ids' => 'Sebagian REF tidak ditemukan. Solusi: muat ulang halaman lalu pilih REF lagi.']);
            }
            foreach ($refs as $ref) {
                $why = match (true) {
                    ! $ref->isActive() => 'sudah dibatalkan',
                    ! $ref->isThirdParty() => 'biaya supplier barang (sudah ikut hutang invoice pembelian)',
                    $ref->isBilled() => 'sudah ditagih di ' . $ref->bill?->number,
                    default => null,
                };
                if ($why) {
                    throw ValidationException::withMessages(['ref_ids' => "{$ref->number} {$why}; satu REF hanya bisa ditagih sekali. Solusi: hapus REF itu dari daftar."]);
                }
            }
            $subtotal = round((float) $refs->sum('amount_idr'), 2);
            $ppn = round((float) ($data['ppn_amount'] ?? 0), 2);
            if ($ppn < 0 || $ppn > $subtotal) {
                throw ValidationException::withMessages(['ppn_amount' => 'PPN harus 0 sampai jumlah biaya REF.']);
            }
            $total = round($subtotal + $ppn, 2);
            $number = $this->nextNumber('TBV', PurchaseCostBill::class);
            $cabangId = $refs->first()->cabang_id ?? $user->cabang_id;
            $billDate = \Illuminate\Support\Carbon::parse($data['bill_date']);
            $dueDate = \Illuminate\Support\Carbon::parse($data['due_date']);
            $bill = PurchaseCostBill::create([
                'number' => $number, 'supplier_id' => $supplier->id, 'cabang_id' => $cabangId, 'bill_date' => $billDate, 'due_date' => $dueDate,
                'supplier_ref' => $data['supplier_ref'] ?? null, 'tax_invoice_number' => $data['tax_invoice_number'] ?? null,
                'subtotal' => $subtotal, 'ppn_amount' => $ppn, 'total' => $total, 'status' => PurchaseCostBill::STATUS_POSTED,
                'notes' => $data['notes'] ?? null, 'created_by' => $user->getKey(),
            ]);

            $entries = [];
            foreach ($refs as $ref) {
                $this->entry($entries, $this->unbilledCoa(), "{$number}: tagihan {$ref->number} {$ref->description}", $ref->amount_idr, 0, 'Akun ' . config('coa.purchase_cost_unbilled', '2100.20'));
            }
            $this->entry($entries, ChartOfAccount::where('code', config('coa.ppn_masukan'))->first(), "PPN Masukan {$number}", $ppn, 0, 'Akun PPN Masukan (' . config('coa.ppn_masukan') . ')');
            $vendor = $supplier->perusahaan ?? $supplier->name ?? 'Vendor';
            $this->entry($entries, ChartOfAccount::where('code', config('coa.accounts_payable'))->first(), "Hutang {$vendor} {$number}", 0, $total, 'Akun Hutang Dagang (' . config('coa.accounts_payable') . ')');

            // Hutang vendor: dibayar di Pembayaran Hutang (Invoice.supplier_id + AccountPayable), PPh 23 dipotong saat bayar
            $invoice = Invoice::create([
                'invoice_number' => $number, 'from_model_type' => PurchaseCostBill::class, 'from_model_id' => $bill->id,
                'supplier_id' => $supplier->id, 'supplier_name' => $vendor, 'supplier_invoice_number' => $bill->supplier_ref,
                'tax_invoice_number' => $bill->tax_invoice_number, 'invoice_date' => $billDate, 'due_date' => $dueDate, 'cabang_id' => $cabangId,
                'currency_id' => Currency::query()->where('code', 'IDR')->value('id'), 'exchange_rate' => 1,
                'subtotal' => $subtotal, 'dpp' => $subtotal, 'dpp_nilai_lain' => 0, 'tax' => $ppn, 'other_fee' => [], 'total' => $total,
                'ppn_rate' => 0, 'tipe_pajak' => 'Eksklusif', 'status' => Invoice::STATUS_SENT,
            ]);
            $payable = AccountPayable::create([
                'invoice_id' => $invoice->id, 'supplier_id' => $supplier->id, 'currency_id' => $invoice->currency_id, 'exchange_rate' => 1,
                'total_original' => $total, 'paid_original' => 0, 'remaining_original' => $total,
                'total' => $total, 'paid' => 0, 'remaining' => $total, 'status' => PaymentStatus::UNPAID->value, 'cabang_id' => $cabangId,
            ]);
            $payable->ageingSchedule()->create([
                'invoice_date' => $billDate, 'due_date' => $dueDate, 'days_outstanding' => $billDate->diffInDays($dueDate), 'bucket' => 'Current',
            ]);
            $this->writeJournal($bill, $number, $entries, $billDate->toDateString(), $cabangId);

            PurchaseCost::query()->whereIn('id', $ids)->update(['purchase_cost_bill_id' => $bill->id]);
            $bill->update(['invoice_id' => $invoice->id]);

            return $bill->fresh(['costs', 'invoice.accountPayable']);
        });
    }

    /** Batal tagihan vendor: hanya bila belum dibayar. Jurnal dibalik, hutang ditutup, REF kembali "belum ditagih". */
    public function cancelBill(PurchaseCostBill $bill, User $user, string $reason): PurchaseCostBill
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['cancel_reason' => 'Isi alasan pembatalan tagihan.']);
        }

        return DB::transaction(function () use ($bill, $user, $reason) {
            $bill = PurchaseCostBill::query()->lockForUpdate()->findOrFail($bill->id);
            if ($bill->isCancelled()) {
                throw ValidationException::withMessages(['status' => "Tagihan {$bill->number} sudah dibatalkan."]);
            }
            $ap = AccountPayable::withoutGlobalScopes()->where('invoice_id', $bill->invoice_id)->lockForUpdate()->first();
            if ($ap && (float) $ap->paid > self::EPS) {
                throw ValidationException::withMessages(['status' => "Tagihan {$bill->number} sudah dibayar sebagian/lunas. Solusi: batalkan pembayarannya dulu di Pembayaran Hutang."]);
            }
            $entries = $bill->journalEntries()->withoutGlobalScopes()->where('description', 'not like', 'Batal %')->get()
                ->map(fn ($e) => ['coa_id' => $e->coa_id, 'description' => 'Batal ' . $e->description, 'debit' => (float) $e->credit, 'credit' => (float) $e->debit])->all();
            $this->writeJournal($bill, $bill->number, $entries, now()->toDateString(), $bill->cabang_id, 'Batal ');

            Invoice::withoutGlobalScopes()->whereKey($bill->invoice_id)->update(['status' => Invoice::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $user->getKey(), 'cancel_reason' => $reason]);
            $ap?->forceFill(['remaining' => 0, 'remaining_original' => 0, 'total' => 0, 'total_original' => 0, 'status' => PaymentStatus::PAID->value])->saveQuietly();
            PurchaseCost::query()->where('purchase_cost_bill_id', $bill->id)->update(['purchase_cost_bill_id' => null]);
            $bill->update(['status' => PurchaseCostBill::STATUS_CANCELLED, 'cancelled_by' => $user->getKey(), 'cancelled_at' => now(), 'cancel_reason' => $reason]);

            return $bill->fresh();
        });
    }

    // ------------------------------------------------------------------ bantu

    private function unbilledCoa(): ?ChartOfAccount
    {
        return ChartOfAccount::where('code', config('coa.purchase_cost_unbilled', '2100.20'))->first();
    }

    private function entry(array &$entries, ?ChartOfAccount $coa, string $desc, float $debit, float $credit, string $missing): void
    {
        if ($debit <= self::EPS && $credit <= self::EPS) {
            return;
        }
        if (! $coa) {
            throw ValidationException::withMessages(['coa' => "{$missing} tidak ditemukan. Solusi: buat / aktifkan akun itu di Chart of Accounts (atau lengkapi akun di master produk), lalu ulangi."]);
        }
        $entries[] = ['coa_id' => $coa->id, 'description' => $desc, 'debit' => round($debit, 2), 'credit' => round($credit, 2)];
    }

    /** @param array<int, array{coa_id:int, description:string, debit:float, credit:float}> $entries */
    private function writeJournal(Model $source, string $reference, array $entries, string $date, ?int $cabangId, string $prefix = ''): void
    {
        $debit = round(array_sum(array_column($entries, 'debit')), 2);
        $credit = round(array_sum(array_column($entries, 'credit')), 2);
        if ($entries === [] || abs($debit - $credit) > self::EPS) {
            throw ValidationException::withMessages(['amount' => "Jurnal {$prefix}{$reference} tidak seimbang (debit {$debit}, kredit {$credit}); tidak disimpan. Solusi: hubungi tim IT dengan nomor ini."]);
        }
        foreach ($entries as $e) {
            JournalEntry::create($e + [
                'date' => $date, 'reference' => $reference, 'journal_type' => 'purchase',
                'source_type' => $source::class, 'source_id' => $source->getKey(), 'cabang_id' => $cabangId,
            ]);
        }
    }

    /** Nomor berurutan per bulan (REF-YYYYMM-0001 / TBV-YYYYMM-0001), dikunci dalam transaksi. */
    private function nextNumber(string $code, string $model): string
    {
        $prefix = $code . '-' . now()->format('Ym') . '-';
        $last = $model::query()->where('number', 'like', $prefix . '%')->lockForUpdate()->orderByDesc('number')->value('number');

        return $prefix . str_pad((string) ((int) substr((string) $last, -4) + 1), 4, '0', STR_PAD_LEFT);
    }
}
