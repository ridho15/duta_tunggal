<?php

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Models\AccountPayable;
use App\Models\ChartOfAccount;
use App\Models\Currency;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\LandedCost;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\User;
use App\Support\JournalCurrencyAmountResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Biaya Landed Cost (Ko Handy 29 Nov 2026, SKETCH_PEMBELIAN):
 * - persen serap barang = nilai barang ÷ total nilai barang di GR; serapan per pcs = serapan ÷ qty; HPP baru = harga beli + serapan per pcs
 * - averaging: seluruh biaya menaikkan HPP rata-rata stok yang tersisa (Dr Persediaan) dan baru terasa di penjualan berikutnya;
 *   hanya bila stok produk sudah habis, biayanya langsung ke HPP Penjualan (Dr HPP)
 * - PPN biaya → PPN Masukan (tidak ke HPP); baris "tidak masuk HPP" → akun beban pilihan
 * - hutang vendor = biaya + PPN (Cr Hutang Dagang); PPh 23 baru dipotong saat bayar (Pembayaran Hutang)
 * - kurs = kurs transaksi barang (kurs PO pada GR)
 */
class LandedCostService
{
    private const EPS = 0.005;

    /** Mata uang yang boleh dipakai: IDR + mata uang PO pada GR, masing-masing dengan kurs transaksi barang. */
    public function currencyOptions(PurchaseReceipt $receipt): Collection
    {
        $receipt->loadMissing('purchaseOrder.purchaseOrderCurrency.currency');
        $options = collect();
        $idr = Currency::query()->where('code', 'IDR')->first();
        if ($idr) {
            $options->put($idr->id, ['id' => $idr->id, 'code' => 'IDR', 'rate' => 1.0]);
        }
        foreach ($receipt->purchaseOrder?->purchaseOrderCurrency ?? [] as $pc) {
            if ($pc->currency && $pc->currency->code !== 'IDR' && (float) $pc->nominal > 0) {
                $options->put($pc->currency_id, ['id' => $pc->currency_id, 'code' => $pc->currency->code, 'rate' => (float) $pc->nominal]);
            }
        }

        return $options->values();
    }

    /** Baris GR yang menyerap biaya: qty diterima > 0, nilai = qty × harga beli (DPP, IDR). */
    public function receiptItems(PurchaseReceipt $receipt): Collection
    {
        return $receipt->purchaseReceiptItem()->with('product')->where('qty_accepted', '>', 0)->get()
            ->map(function (PurchaseReceiptItem $item) {
                $unit = (float) JournalCurrencyAmountResolver::resolvePurchaseReceiptItemUnitCost($item)['unit_price_idr'];

                return ['item' => $item, 'qty' => (float) $item->qty_accepted, 'unit_idr' => $unit, 'value_idr' => round((float) $item->qty_accepted * $unit, 2)];
            })->filter(fn ($r) => $r['value_idr'] > 0)->values();
    }

    /**
     * Rincian serapan (murni, tanpa menulis) — dipakai pratinjau dan posting.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allocate(PurchaseReceipt $receipt, float $hppTotalIdr): array
    {
        $rows = $this->receiptItems($receipt);
        $totalValue = (float) $rows->sum('value_idr');
        if ($rows->isEmpty() || $totalValue <= 0) {
            throw ValidationException::withMessages(['purchase_receipt_id' => 'GR ini belum punya barang diterima yang bernilai. Solusi: pastikan QC/penerimaan sudah selesai dan harga PO terisi.']);
        }

        $onHand = [];
        $result = [];
        $allocated = 0.0;
        foreach ($rows->values() as $i => $r) {
            $item = $r['item'];
            $share = $r['value_idr'] / $totalValue;
            $absorbed = $i === $rows->count() - 1 ? round($hppTotalIdr - $allocated, 2) : round($hppTotalIdr * $share, 2);
            $allocated += $absorbed;

            // AVERAGING (Ko Handy 1 Des 2026): seluruh biaya menaikkan harga perolehan stok yang tersisa; penjualan yang
            // sudah lewat tidak diubah, biaya baru terasa di HPP penjualan berikutnya. Hanya bila stok produk sudah habis
            // (tidak ada yang bisa menyerap) biaya produk itu langsung menjadi HPP penjualan.
            $pid = (int) $item->product_id;
            $onHand[$pid] ??= max(0.0, (float) InventoryStock::query()->where('product_id', $pid)->sum('qty_available'));
            $stockQty = $onHand[$pid];
            $stockIdr = $stockQty > 0 ? $absorbed : 0.0;

            $result[] = [
                'purchase_receipt_item_id' => $item->id, 'product_id' => $pid, 'product' => $item->product,
                'qty' => $r['qty'], 'unit_idr' => $r['unit_idr'], 'goods_value_idr' => $r['value_idr'], 'share_pct' => round($share * 100, 6),
                'absorbed_idr' => $absorbed, 'per_unit_idr' => $r['qty'] > 0 ? round($absorbed / $r['qty'], 6) : 0.0,
                'stock_qty' => $stockQty, 'stock_idr' => $stockIdr, 'sold_idr' => round($absorbed - $stockIdr, 2),
            ];
        }

        return $result;
    }

    /** Simpan / ubah draf. */
    public function save(?LandedCost $cost, array $data, User $user): LandedCost
    {
        $receipt = PurchaseReceipt::query()->findOrFail($data['purchase_receipt_id']);
        $currency = $this->currencyOptions($receipt)->firstWhere('id', (int) $data['currency_id']);
        if (! $currency) {
            throw ValidationException::withMessages(['currency_id' => 'Mata uang harus IDR atau mata uang PO pada GR ini (kurs = kurs transaksi barang).']);
        }
        $lines = $this->normalizeLines($data['lines'] ?? []);

        return DB::transaction(function () use ($cost, $data, $user, $receipt, $currency, $lines) {
            $subtotal = round(array_sum(array_column($lines, 'amount')), 2);
            $ppn = round(array_sum(array_column($lines, 'ppn_amount')), 2);
            $attrs = [
                'purchase_receipt_id' => $receipt->id, 'supplier_id' => (int) $data['supplier_id'],
                'cabang_id' => $receipt->cabang_id ?? $user->cabang_id, 'cost_date' => $data['cost_date'], 'due_date' => $data['due_date'],
                'supplier_ref' => $data['supplier_ref'] ?? null, 'tax_invoice_number' => $data['tax_invoice_number'] ?? null,
                'currency_id' => $currency['id'], 'exchange_rate' => $currency['rate'], 'notes' => $data['notes'] ?? null,
                'subtotal' => $subtotal, 'ppn_total' => $ppn, 'total' => round($subtotal + $ppn, 2),
                'total_idr' => round(($subtotal + $ppn) * $currency['rate'], 2),
                'hpp_total_idr' => round(collect($lines)->where('masuk_hpp', true)->sum('amount') * $currency['rate'], 2),
            ];
            if ($cost) {
                abort_unless($cost->isEditable(), 422, 'Hanya draf yang bisa diubah.');
                $cost->update($attrs);
                $cost->lines()->delete();
            } else {
                $cost = LandedCost::create($attrs + ['number' => $this->nextNumber(), 'status' => LandedCost::STATUS_DRAFT, 'created_by' => $user->getKey()]);
            }
            $cost->lines()->createMany($lines);

            return $cost->fresh('lines');
        });
    }

    /** Posting: hutang vendor + jurnal + serapan HPP. */
    public function post(LandedCost $cost, User $user): LandedCost
    {
        return DB::transaction(function () use ($cost, $user) {
            $cost = LandedCost::query()->lockForUpdate()->findOrFail($cost->id);
            if ($cost->status !== LandedCost::STATUS_DRAFT) {
                throw ValidationException::withMessages(['status' => "Biaya {$cost->number} sudah {$cost->statusLabel()}; tidak bisa diposting lagi."]);
            }
            $cost->load(['lines', 'purchaseReceipt', 'supplier']);
            if ($cost->lines->isEmpty() || $cost->total <= 0) {
                throw ValidationException::withMessages(['lines' => 'Isi minimal satu baris biaya bernilai > 0 sebelum posting.']);
            }
            $rate = (float) $cost->exchange_rate ?: 1.0;
            $idr = fn (float $v) => round($v * $rate, 2);

            $allocations = $cost->hpp_total_idr > 0 ? $this->allocate($cost->purchaseReceipt, (float) $cost->hpp_total_idr) : [];
            $entries = [];
            $add = function (?ChartOfAccount $coa, string $desc, float $debit, float $credit, string $missing) use (&$entries) {
                if ($debit <= self::EPS && $credit <= self::EPS) {
                    return;
                }
                if (! $coa) {
                    throw ValidationException::withMessages(['coa' => "{$missing} tidak ditemukan. Solusi: lengkapi akun di Chart of Accounts / master produk lalu posting ulang."]);
                }
                $entries[] = ['coa_id' => $coa->id, 'description' => $desc, 'debit' => round($debit, 2), 'credit' => round($credit, 2)];
            };

            // Serapan HPP (averaging): ke Persediaan (HPP rata-rata stok tersisa); ke HPP Penjualan hanya bila stok produk habis
            $perProduct = [];
            foreach ($allocations as $a) {
                /** @var Product $product */
                $product = $a['product'];
                $add($product->resolveInventoryCoaOrDefault(), "Landed cost {$cost->number}: {$product->name} (stok)", $a['stock_idr'], 0, "Akun persediaan produk {$product->name}");
                $add($product->resolveCogsCoaOrDefault(), "Landed cost {$cost->number}: {$product->name} (stok sudah habis)", $a['sold_idr'], 0, "Akun HPP produk {$product->name}");
                $perProduct[$a['product_id']] = ($perProduct[$a['product_id']] ?? 0) + $a['stock_idr'];
            }
            // Baris tidak masuk HPP → akun beban
            foreach ($cost->lines->where('masuk_hpp', false) as $line) {
                $add($line->expenseCoa, "Landed cost {$cost->number}: {$line->description}", $idr($line->amount), 0, "Akun beban baris \"{$line->description}\"");
            }
            $ppnIdr = $idr($cost->ppn_total);
            $add(ChartOfAccount::where('code', config('coa.ppn_masukan'))->first(), "PPN Masukan landed cost {$cost->number}", $ppnIdr, 0, 'Akun PPN Masukan (' . config('coa.ppn_masukan') . ')');

            $apIdr = (float) $cost->total_idr;
            $debit = round(array_sum(array_column($entries, 'debit')), 2);
            $diff = round($apIdr - $debit, 2);
            if (abs($diff) > 1.0) {
                throw ValidationException::withMessages(['total' => "Jurnal tidak seimbang (debit {$debit} ≠ hutang {$apIdr}). Solusi: periksa baris biaya & akun lalu coba lagi."]);
            }
            if (abs($diff) > 0 && $entries !== []) {   // sisa pembulatan kurs ke baris debit terbesar
                $max = array_keys(array_column($entries, 'debit'), max(array_column($entries, 'debit')))[0];
                $entries[$max]['debit'] = round($entries[$max]['debit'] + $diff, 2);
            }
            $supplierName = $cost->supplier?->perusahaan ?? $cost->supplier?->name ?? 'Vendor';
            $add(ChartOfAccount::where('code', config('coa.accounts_payable'))->first(), "Hutang {$supplierName} - landed cost {$cost->number}", 0, $apIdr, 'Akun Hutang Dagang (' . config('coa.accounts_payable') . ')');

            // Tagihan vendor agar bisa dibayar di Pembayaran Hutang (PPh 23 dipotong di sana)
            $invoice = Invoice::create([
                'invoice_number' => $cost->number, 'from_model_type' => LandedCost::class, 'from_model_id' => $cost->id,
                'supplier_id' => $cost->supplier_id, 'supplier_name' => $supplierName, 'supplier_invoice_number' => $cost->supplier_ref,
                'tax_invoice_number' => $cost->tax_invoice_number, 'invoice_date' => $cost->cost_date, 'due_date' => $cost->due_date,
                'cabang_id' => $cost->cabang_id, 'currency_id' => $cost->currency_id, 'exchange_rate' => $rate,
                'subtotal' => $cost->subtotal, 'dpp' => $cost->subtotal, 'dpp_nilai_lain' => 0, 'tax' => $cost->ppn_total,
                'other_fee' => [], 'total' => $cost->total, 'ppn_rate' => 0, 'tipe_pajak' => 'Eksklusif', 'status' => Invoice::STATUS_SENT,
            ]);
            $payable = AccountPayable::create([
                'invoice_id' => $invoice->id, 'supplier_id' => $cost->supplier_id, 'currency_id' => $cost->currency_id, 'exchange_rate' => $rate,
                'total_original' => $cost->total, 'paid_original' => 0, 'remaining_original' => $cost->total,
                'total' => $apIdr, 'paid' => 0, 'remaining' => $apIdr, 'status' => PaymentStatus::UNPAID->value, 'cabang_id' => $cost->cabang_id,
            ]);
            $payable->ageingSchedule()->create([
                'invoice_date' => $cost->cost_date, 'due_date' => $cost->due_date,
                'days_outstanding' => $cost->cost_date->diffInDays($cost->due_date), 'bucket' => 'Current',
            ]);

            $this->writeJournal($cost, $entries, $cost->cost_date->toDateString(), '');

            // HPP rata-rata baru untuk porsi yang masih di stok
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
                $cost->allocations()->create(collect($a)->except(['product', 'unit_idr'])->all() + [
                    'cost_before' => $before[$a['product_id']] ?? 0,
                    'cost_after' => (float) Product::withoutGlobalScopes()->whereKey($a['product_id'])->value('cost_price'),
                ]);
            }

            $cost->update(['status' => LandedCost::STATUS_POSTED, 'invoice_id' => $invoice->id, 'posted_by' => $user->getKey(), 'posted_at' => now()]);

            return $cost->fresh(['lines', 'allocations.product', 'invoice.accountPayable']);
        });
    }

    /** Batal: hanya bila hutang belum dibayar. Jurnal dibalik; HPP stok diturunkan kembali (yang sudah keluar ke HPP Penjualan). */
    public function cancel(LandedCost $cost, User $user, string $reason): LandedCost
    {
        return DB::transaction(function () use ($cost, $user, $reason) {
            $cost = LandedCost::query()->lockForUpdate()->findOrFail($cost->id);
            if ($cost->status === LandedCost::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['status' => "Biaya {$cost->number} sudah dibatalkan."]);
            }
            if (trim($reason) === '') {
                throw ValidationException::withMessages(['cancel_reason' => 'Isi alasan pembatalan.']);
            }
            if ($cost->status === LandedCost::STATUS_POSTED) {
                $ap = $cost->invoice?->accountPayable;
                if ($ap && (float) $ap->paid > self::EPS) {
                    throw ValidationException::withMessages(['status' => "Hutang {$cost->number} sudah dibayar sebagian/lunas. Solusi: batalkan pembayarannya dulu di Pembayaran Hutang."]);
                }
                $entries = $cost->journalEntries()->where('description', 'not like', 'Batal %')->get()
                    ->map(fn ($e) => ['coa_id' => $e->coa_id, 'description' => 'Batal ' . $e->description, 'debit' => (float) $e->credit, 'credit' => (float) $e->debit])->all();

                // Porsi stok yang sudah tidak ada lagi tidak bisa dikeluarkan dari persediaan → ke HPP Penjualan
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
                        $cogs = $product->resolveCogsCoaOrDefault();
                        foreach ($entries as &$e) {
                            if ($inv && $e['coa_id'] === $inv->id && $e['credit'] >= $moved) {
                                $e['credit'] = round($e['credit'] - $moved, 2);
                                break;
                            }
                        }
                        unset($e);
                        $entries[] = ['coa_id' => $cogs?->id ?? $inv?->id, 'description' => "Batal landed cost {$cost->number}: {$product->name} (stok sudah keluar)", 'debit' => 0, 'credit' => $moved];
                    }
                    if ($qty > 0 && $fromStock > 0) {
                        $product->forceFill(['cost_price' => round(max(0.0, ((float) $product->cost_price * $qty - $fromStock) / $qty), 4)])->saveQuietly();
                    }
                }
                $this->writeJournal($cost, array_values(array_filter($entries, fn ($e) => $e['debit'] > 0 || $e['credit'] > 0)), now()->toDateString(), 'Batal ');

                if ($cost->invoice) {
                    $cost->invoice->update(['status' => Invoice::STATUS_CANCELLED]);
                    $ap?->forceFill(['remaining' => 0, 'remaining_original' => 0, 'total' => 0, 'total_original' => 0, 'status' => PaymentStatus::PAID->value])->saveQuietly();
                }
            }
            $cost->update(['status' => LandedCost::STATUS_CANCELLED, 'cancelled_by' => $user->getKey(), 'cancelled_at' => now(), 'cancel_reason' => $reason]);

            return $cost->fresh();
        });
    }

    /** @param array<int, array{coa_id:int, description:string, debit:float, credit:float}> $entries */
    private function writeJournal(LandedCost $cost, array $entries, string $date, string $prefix): void
    {
        $debit = round(array_sum(array_column($entries, 'debit')), 2);
        $credit = round(array_sum(array_column($entries, 'credit')), 2);
        if (abs($debit - $credit) > self::EPS) {
            throw ValidationException::withMessages(['total' => "Jurnal {$prefix}{$cost->number} tidak seimbang (debit {$debit} ≠ kredit {$credit}); dibatalkan."]);
        }
        foreach ($entries as $e) {
            JournalEntry::create($e + [
                'date' => $date, 'reference' => $cost->number, 'journal_type' => 'purchase',
                'source_type' => LandedCost::class, 'source_id' => $cost->id, 'cabang_id' => $cost->cabang_id,
            ]);
        }
    }

    /** @return array<int, array{description:string, amount:float, ppn_amount:float, masuk_hpp:bool, expense_coa_id:?int}> */
    private function normalizeLines(array $raw): array
    {
        $lines = [];
        $allowedExpense = ExpenseRequestService::expenseAccountQuery()->pluck('id')->all();
        foreach ($raw as $i => $l) {
            $amount = round((float) ($l['amount'] ?? 0), 2);
            $desc = trim((string) ($l['description'] ?? ''));
            if ($amount <= 0 && $desc === '') {
                continue;
            }
            $n = $i + 1;
            if ($desc === '' || $amount <= 0) {
                throw ValidationException::withMessages(['lines' => "Baris {$n}: isi keterangan dan nominal > 0."]);
            }
            $ppn = round((float) ($l['ppn_amount'] ?? 0), 2);
            if ($ppn < 0 || $ppn > $amount) {
                throw ValidationException::withMessages(['lines' => "Baris {$n}: PPN harus 0 sampai nominal biaya."]);
            }
            $hpp = filter_var($l['masuk_hpp'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $coa = $hpp ? null : (int) ($l['expense_coa_id'] ?? 0);
            if (! $hpp && ! in_array($coa, $allowedExpense, true)) {
                throw ValidationException::withMessages(['lines' => "Baris {$n}: biaya yang tidak masuk HPP wajib memilih akun beban."]);
            }
            $lines[] = ['description' => $desc, 'amount' => $amount, 'ppn_amount' => $ppn, 'masuk_hpp' => $hpp, 'expense_coa_id' => $coa ?: null];
        }
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Isi minimal satu baris biaya.']);
        }

        return $lines;
    }

    private function nextNumber(): string
    {
        $prefix = 'LC-' . now()->format('Ym') . '-';
        $last = LandedCost::query()->where('number', 'like', $prefix . '%')->lockForUpdate()->orderByDesc('number')->value('number');

        return $prefix . str_pad((string) ((int) substr((string) $last, -4) + 1), 4, '0', STR_PAD_LEFT);
    }
}
