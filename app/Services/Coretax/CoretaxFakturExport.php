<?php

namespace App\Services\Coretax;

use App\Models\AppSetting;
use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerReturn;
use App\Models\CustomerReturnItem;
use App\Models\Invoice;
use App\Models\SaleOrder;
use App\Services\CreditNoteService;
use App\Services\Reports\SalesReportService;
use App\Services\SalesInvoiceLineBuilder;
use App\Support\Access;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * File impor Faktur Pajak Keluaran untuk Coretax (format template "GABUNGAN" milik klien: sheet Faktur + DetailFaktur).
 *
 * Nilai per baris diambil apa adanya dari faktur penjualan (DPP = invoice_items.subtotal, PPN = invoice_items.tax_amount,
 * ongkir baru = invoices.shipping_dpp / shipping_tax), sehingga total file = total faktur = jurnal. Hanya membaca data:
 * Bila ada retur sebulan (net sales) dan nomor Faktur Pajak belum diisi, dipakai nilai setelah retur (Ko Handy 29 Des 2026).
 * tidak ada jurnal atau nilai faktur yang berubah (satu-satunya tulisan: invoices.coretax_exported_at oleh controller).
 *
 * Data yang tidak boleh dikarang (NPWP penjual/pembeli, kode satuan Coretax) wajib ada; bila kurang, faktur diblokir
 * dengan alasan (sebab + solusi + tautan perbaikan).
 */
class CoretaxFakturExport
{
    public const ONGKIR_UNIT_SETTING = 'coretax_ongkir_unit_code';
    public const MAX_PER_DOWNLOAD = 500;
    public const FACILITY_SETTING = 'coretax_facility_codes';
    public const EXCLUDED_CUSTOMERS_SETTING = 'coretax_excluded_customers';

    /** Kata kunci bawaan customer/marketplace yang tidak dibuatkan Faktur Pajak Keluaran di Coretax (bisa diubah/dikosongkan di UI). */
    public const DEFAULT_EXCLUDED_CUSTOMERS = ['SHOPEE', 'TOKOPEDIA', 'TOKPED'];

    /** Kode Transaksi Coretax untuk faktur PPN 0% (fasilitas): penyerahan ke pemungut / tidak dipungut / dibebaskan. */
    public const FACILITY_TRANSACTION_CODES = [
        '02' => '02 Kepada pemungut instansi pemerintah',
        '03' => '03 Kepada pemungut selain instansi pemerintah',
        '07' => '07 PPN tidak dipungut',
        '08' => '08 PPN dibebaskan',
    ];

    /** Bawaan kode transaksi per alasan PPN 0% (bisa diubah di halaman Ekspor Faktur Pajak). */
    public const FACILITY_DEFAULT_CODES = ['Kawasan Berikat' => '07', 'BUMN' => '03', 'Bendahara Negara' => '02'];

    /**
     * Daftar kata kunci customer/marketplace yang dikecualikan dari Ekspor Faktur Pajak (UPPERCASE, unik).
     * Bila setting belum pernah disimpan → pakai bawaan; bila dikosongkan admin (`[]`) → tidak ada yang dikecualikan.
     *
     * @return list<string>
     */
    public static function excludedCustomers(): array
    {
        $raw = AppSetting::get(self::EXCLUDED_CUSTOMERS_SETTING, null);
        if ($raw === null) {
            return self::DEFAULT_EXCLUDED_CUSTOMERS;
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($decoded)) {
            return [];
        }

        return self::normalizeExcludedList($decoded);
    }

    /**
     * @param  array<int, mixed>  $items
     * @return list<string>
     */
    public static function normalizeExcludedList(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $clean = mb_strtoupper(trim((string) $item));
            if ($clean !== '' && ! in_array($clean, $out, true)) {
                $out[] = $clean;
            }
        }

        return $out;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    /**
     * Terapkan pengecualian kata kunci customer/marketplace secara NULL-safe dan bebas SQL injection.
     *
     * @param  list<string>  $keywords
     */
    public static function applyExclusions(Builder $query, array $keywords, bool $onlyExcluded = false): Builder
    {
        if ($keywords === []) {
            return $onlyExcluded ? $query->whereRaw('1 = 0') : $query;
        }

        $matchesKeyword = function (Builder $match) use ($keywords): void {
            $match->where(function (Builder $invQ) use ($keywords) {
                foreach ($keywords as $kw) {
                    $pattern = '%' . self::escapeLike(mb_strtolower($kw)) . '%';
                    $invQ->orWhereRaw("LOWER(COALESCE(invoices.customer_name, '')) LIKE ? ESCAPE '!'", [$pattern]);
                }
            })->orWhereHas('saleOrder.customer', function (Builder $custQ) use ($keywords) {
                $custQ->where(function (Builder $or) use ($keywords) {
                    foreach ($keywords as $kw) {
                        $pattern = '%' . self::escapeLike(mb_strtolower($kw)) . '%';
                        $or->orWhereRaw("LOWER(COALESCE(customers.name, '')) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(customers.perusahaan, '')) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(customers.code, '')) LIKE ? ESCAPE '!'", [$pattern]);
                    }
                });
            });
        };

        if ($onlyExcluded) {
            return $query->where($matchesKeyword);
        }

        return $query->where(function (Builder $outer) use ($keywords) {
            $outer->where(function (Builder $invQ) use ($keywords) {
                foreach ($keywords as $kw) {
                    $pattern = '%' . self::escapeLike(mb_strtolower($kw)) . '%';
                    $invQ->whereRaw("LOWER(COALESCE(invoices.customer_name, '')) NOT LIKE ? ESCAPE '!'", [$pattern]);
                }
            })->whereDoesntHave('saleOrder.customer', function (Builder $custQ) use ($keywords) {
                $custQ->where(function (Builder $or) use ($keywords) {
                    foreach ($keywords as $kw) {
                        $pattern = '%' . self::escapeLike(mb_strtolower($kw)) . '%';
                        $or->orWhereRaw("LOWER(COALESCE(customers.name, '')) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(customers.perusahaan, '')) LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("LOWER(COALESCE(customers.code, '')) LIKE ? ESCAPE '!'", [$pattern]);
                    }
                });
            });
        });
    }

    /** Faktur penjualan kena PPN, atau PPN 0% karena fasilitas (bukan draf/batal) dalam filter. */
    public function query(array $filters): Builder
    {
        $query = Invoice::query()->sales()
            ->where(fn ($q) => $q->where('tax', '>', 0)->orWhereNotNull('ppn_exempt_reason'))
            ->whereNotIn('status', SalesReportService::EXCLUDED_INVOICE_STATUSES)
            ->whereDate('invoice_date', '>=', $filters['date_from'])
            ->whereDate('invoice_date', '<=', $filters['date_to'])
            ->when($filters['cabang_id'] ?? null, fn ($q, $id) => $q->where('cabang_id', $id))
            ->when(! empty($filters['belum']), fn ($q) => $q->whereNull('coretax_exported_at'))
            ->with([
                'cabang',
                'saleOrder.customer',
                'invoiceItem.product.uom',
                'creditNotes',
                'customerReturns' => fn ($q) => $q
                    ->with(['customerReturnItems', 'creditNotes'])
                    ->withExists(['journalEntries as has_sales_return_journal' => fn ($j) => $j->where('description', 'like', '%Sales Return%')]),
            ])
            ->orderBy('invoice_date')->orderBy('id');

        if (empty($filters['tampilkan_dikecualikan'])) {
            $keywords = self::excludedCustomers();
            self::applyExclusions($query, $keywords);
        }

        return $query;
    }

    /**
     * Kode Coretax per alasan PPN 0%: [alasan => [kode_transaksi, keterangan, cap]]. Keterangan Tambahan & Cap Fasilitas
     * diisi admin dari daftar resmi Coretax (wajib untuk kode 07/08).
     *
     * @return array<string, array{kode_transaksi: ?string, keterangan: ?string, cap: ?string}>
     */
    public static function facilityCodes(): array
    {
        $saved = json_decode((string) AppSetting::get(self::FACILITY_SETTING, ''), true);
        $saved = is_array($saved) ? $saved : [];
        $out = [];
        foreach (\App\Http\Controllers\Penjualan\SalesInvoiceController::PPN_EXEMPT_REASONS as $reason) {
            $row = is_array($saved[$reason] ?? null) ? $saved[$reason] : [];
            $kode = $row['kode_transaksi'] ?? self::FACILITY_DEFAULT_CODES[$reason] ?? null;
            $out[$reason] = [
                'kode_transaksi' => isset(self::FACILITY_TRANSACTION_CODES[$kode]) ? $kode : null,
                'keterangan' => filled($row['keterangan'] ?? null) ? (string) $row['keterangan'] : null,
                'cap' => filled($row['cap'] ?? null) ? (string) $row['cap'] : null,
            ];
        }

        return $out;
    }

    public static function needsFacilityDetail(?string $kode): bool
    {
        return in_array($kode, ['07', '08'], true);
    }

    public static function ongkirUnitCode(): ?string
    {
        $value = AppSetting::get(self::ONGKIR_UNIT_SETTING);
        $value = is_string($value) ? strtoupper(trim($value)) : null;

        return self::isUnitCode($value) ? $value : null;
    }

    /** Hanya kode dari daftar resmi Coretax (config/coretax.php); kode lain ditolak saat upload ke Coretax. */
    public static function isUnitCode(?string $code): bool
    {
        return $code !== null && array_key_exists($code, config('coretax.units', []));
    }

    /** NPWP 16 digit; NPWP lama 15 digit diberi awalan 0. Null bila tidak valid. */
    public static function normalizeNpwp(?string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $raw);
        if (strlen($digits) === 15) {
            $digits = '0' . $digits;
        }

        return strlen($digits) === 16 && trim($digits, '0') !== '' ? $digits : null;
    }

    public static function customerOf(Invoice $invoice): ?Customer
    {
        $so = $invoice->sale_order_id ? $invoice->saleOrder : $invoice->originSaleOrder();
        $customer = $so instanceof SaleOrder ? $so->customer : null;

        return $customer && $customer->exists ? $customer : null;
    }

    /**
     * Nilai faktur setelah retur sebulan. Null = pakai nilai asal: tidak ada retur yang sah secara buku besar,
     * fitur net_sales mati, atau nomor Faktur Pajak sudah diisi (koreksi lewat Faktur Pajak Pengganti / Nota Retur).
     *
     * Sumber yang digabungkan tanpa double-count:
     * 1. CreditNote berstatus issued dengan net_sales = true.
     * 2. CustomerReturn berstatus approved/completed yang memiliki jurnal reversal '%Sales Return%'
     *    (kasus decision = replace seperti CR-2026-0016, atau decision = credit tanpa CreditNote issued).
     */
    private function netAfterReturn(Invoice $invoice): ?array
    {
        if (filled($invoice->tax_invoice_number) || ! config('sales.controls.net_sales_same_period_return', true)) {
            return null;
        }

        if (! $invoice->relationLoaded('creditNotes')) {
            $invoice->load('creditNotes');
        }
        if (! $invoice->relationLoaded('customerReturns')) {
            $invoice->load([
                'customerReturns' => fn ($q) => $q
                    ->with(['customerReturnItems', 'creditNotes'])
                    ->withExists(['journalEntries as has_sales_return_journal' => fn ($j) => $j->where('description', 'like', '%Sales Return%')]),
            ]);
        }

        $netNotes = $invoice->creditNotes
            ->filter(fn (CreditNote $note) => $note->isIssued() && $note->net_sales)
            ->sortBy('id')
            ->values();

        // ID CustomerReturn yang sudah diwakili CreditNote issued agar tidak pernah terpotong dua kali
        $issuedCnReturnIds = $invoice->creditNotes
            ->filter(fn (CreditNote $note) => $note->isIssued() && $note->customer_return_id !== null)
            ->pluck('customer_return_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $invoicePeriod = $invoice->invoice_date?->format('Y-m');
        $invoiceItems = $invoice->invoiceItem->keyBy('id');
        $dec = SalesInvoiceLineBuilder::invoiceDecimals();

        $deductByItem = [];
        $sources = [];
        $latestReturnAt = null;
        $trackLatest = function ($dt) use (&$latestReturnAt): void {
            if ($dt === null) {
                return;
            }
            $parsed = $dt instanceof Carbon ? $dt : Carbon::parse($dt);
            if ($latestReturnAt === null || $parsed->gt($latestReturnAt)) {
                $latestReturnAt = $parsed;
            }
        };

        $shippingCreditedDpp = 0.0;
        $shippingCreditedTax = 0.0;
        $shippingCreditedTotal = 0.0;

        if ($netNotes->isNotEmpty()) {
            $cnService = app(CreditNoteService::class);
            $noteIds = $netNotes->pluck('id');
            $cnItems = CreditNoteItem::query()
                ->whereIn('credit_note_id', $noteIds)
                ->whereNotNull('invoice_item_id')
                ->selectRaw('invoice_item_id, SUM(quantity) qty, SUM(subtotal) subtotal, SUM(tax_amount) tax, SUM(total) total')
                ->groupBy('invoice_item_id')
                ->get();

            foreach ($cnItems as $ci) {
                $id = (int) $ci->invoice_item_id;
                $deductByItem[$id] = [
                    'qty' => (float) ($deductByItem[$id]['qty'] ?? 0) + (float) $ci->qty,
                    'subtotal' => (float) ($deductByItem[$id]['subtotal'] ?? 0) + (float) $ci->subtotal,
                    'tax' => (float) ($deductByItem[$id]['tax'] ?? 0) + (float) $ci->tax,
                    'total' => (float) ($deductByItem[$id]['total'] ?? 0) + (float) $ci->total,
                ];
            }

            foreach ($netNotes as $note) {
                $sources[] = (string) $note->credit_note_number;
                $trackLatest($note->issued_at ?? $note->credit_date);
            }
            $cnRep = $cnService->replacementInvoiceData($netNotes->last());
            $shippingCreditedDpp = max(0.0, round((float) $invoice->shipping_dpp - (float) $cnRep['shipping_dpp'], 2));
            $shippingCreditedTax = max(0.0, round((float) $invoice->shipping_tax - (float) $cnRep['shipping_tax'], 2));
            $shippingCreditedTotal = (float) $netNotes->sum('other_fee_amount');
        }

        $contributingCrCount = 0;
        foreach ($invoice->customerReturns->sortBy('id') as $cr) {
            if (! in_array($cr->status, [CustomerReturn::STATUS_APPROVED, CustomerReturn::STATUS_COMPLETED], true)) {
                continue;
            }
            $crPeriodDate = $cr->completed_at ?? $cr->return_date;
            if (! $invoicePeriod || ! $crPeriodDate || Carbon::parse($crPeriodDate)->format('Y-m') !== $invoicePeriod) {
                continue;
            }
            $hasJournal = array_key_exists('has_sales_return_journal', $cr->getAttributes())
                ? (bool) $cr->getAttribute('has_sales_return_journal')
                : $cr->journalEntries()->where('description', 'like', '%Sales Return%')->exists();
            if (! $hasJournal) {
                continue;
            }

            $crHasIssuedCn = in_array((int) $cr->id, $issuedCnReturnIds, true)
                || ($cr->relationLoaded('creditNotes') && $cr->creditNotes->contains(fn (CreditNote $n) => $n->isIssued()));

            $contributed = false;
            foreach ($cr->customerReturnItems as $ri) {
                if (! $ri->invoice_item_id) {
                    continue;
                }
                if (in_array($ri->decision, [CustomerReturnItem::DECISION_REPAIR, CustomerReturnItem::DECISION_REJECT], true)) {
                    continue;
                }
                if ($ri->decision === CustomerReturnItem::DECISION_CREDIT && $crHasIssuedCn) {
                    continue;
                }
                $invItem = $invoiceItems->get((int) $ri->invoice_item_id);
                if (! $invItem) {
                    continue;
                }
                $retQty = (float) $ri->quantity;
                if ($retQty <= 0) {
                    continue;
                }
                $invQty = max(0.0001, (float) $invItem->quantity);
                $retDpp = round($retQty * ((float) $invItem->subtotal / $invQty), $dec);
                $retTax = round($retQty * ((float) $invItem->tax_amount / $invQty), $dec);
                $id = (int) $invItem->id;
                $deductByItem[$id] = [
                    'qty' => (float) ($deductByItem[$id]['qty'] ?? 0) + $retQty,
                    'subtotal' => (float) ($deductByItem[$id]['subtotal'] ?? 0) + $retDpp,
                    'tax' => (float) ($deductByItem[$id]['tax'] ?? 0) + $retTax,
                    'total' => (float) ($deductByItem[$id]['total'] ?? 0) + round($retDpp + $retTax, 2),
                ];
                $contributed = true;
            }

            if ($contributed) {
                $contributingCrCount++;
                $sources[] = (string) $cr->return_number;
                $trackLatest($cr->completed_at ?? $cr->approved_at ?? $cr->return_date);
            }
        }

        if ($netNotes->isEmpty() && $contributingCrCount === 0) {
            return null;
        }

        $items = collect();
        $totalDeductedTax = 0.0;
        foreach ($invoice->invoiceItem as $item) {
            $d = $deductByItem[$item->id] ?? null;
            $qty = (float) $item->quantity;
            $netQty = round($qty - (float) ($d['qty'] ?? 0), 4);
            if ($netQty <= 0.0001) {
                $totalDeductedTax += (float) $item->tax_amount;

                continue;
            }
            $totalDeductedTax += (float) ($d['tax'] ?? 0);
            $ratio = $qty > 0 ? $netQty / $qty : 1.0;
            $line = $item->replicate();
            $line->id = $item->id;
            $line->quantity = $netQty;
            $line->subtotal = max(0.0, round((float) $item->subtotal - (float) ($d['subtotal'] ?? 0), 2));
            $line->tax_amount = max(0.0, round((float) $item->tax_amount - (float) ($d['tax'] ?? 0), 2));
            $line->total = max(0.0, round((float) $item->total - (float) ($d['total'] ?? 0), 2));
            if ($item->gross_amount !== null) {
                $line->gross_amount = round((float) $item->gross_amount * $ratio, 2);
            }
            if ($item->discount_amount !== null) {
                $line->discount_amount = round((float) $item->discount_amount * $ratio, 2);
            }
            $line->setRelation('product', $item->product);
            $line->setRelation('invoice', $invoice);
            $items->push($line);
        }

        return [
            'items' => $items,
            'shipping_credited' => $shippingCreditedTotal > 0.05,
            'shipping_dpp' => max(0.0, round((float) $invoice->shipping_dpp - $shippingCreditedDpp, 2)),
            'shipping_tax' => max(0.0, round((float) $invoice->shipping_tax - $shippingCreditedTax, 2)),
            'tax' => max(0.0, round((float) $invoice->tax - $totalDeductedTax - $shippingCreditedTax, 2)),
            'sources' => array_values(array_unique(array_filter($sources))),
            // Pernah diunduh sebelum retur terbit: bisa jadi nilai asalnya sudah diunggah ke Coretax
            'exported_before' => $invoice->coretax_exported_at !== null && $latestReturnAt !== null
                && Carbon::parse($invoice->coretax_exported_at)->lt($latestReturnAt),
        ];
    }

    /**
     * Susun satu faktur atau alasan pemblokirannya. `net` = nilai setelah retur bila itu yang diekspor.
     *
     * @return array{faktur: ?array, reasons: list<array{text: string, fix: string, url: ?string, label: ?string}>, net: ?array{dpp: float, ppn: float, exported_before: bool, sources: list<string>}}
     */
    public function build(Invoice $invoice): array
    {
        $reasons = [];
        $reason = function (string $text, string $fix, ?string $route = null, mixed $param = null) use (&$reasons): void {
            $url = $route && $param !== null && Access::allowsRoute($route) ? route($route, $param) : null;
            $label = ['master.cabang.edit' => 'Buka Master Cabang', 'master.customers.edit' => 'Buka Master Customer',
                'master.satuan.edit' => 'Buka Master Satuan', 'master.products.edit' => 'Buka Master Produk'][(string) $route] ?? null;
            $reasons[] = ['text' => $text, 'fix' => $fix, 'url' => $url, 'label' => $url ? $label : null];
        };

        // Penjual: NPWP cabang penerbit (sama dengan yang tercetak di invoice; cadangan NPWP perusahaan di pengaturan cetak)
        $cabang = $invoice->cabang;
        $sellerRaw = trim((string) ($cabang?->npwp ?? '')) !== '' ? $cabang->npwp : AppSetting::get('company_npwp');
        $seller = self::normalizeNpwp(is_string($sellerRaw) ? $sellerRaw : null);
        if ($seller === null) {
            $reason(
                'NPWP penjual (cabang ' . ($cabang?->nama ?: '-') . ') ' . (trim((string) $sellerRaw) === '' ? 'belum diisi' : 'tidak 15/16 digit') . '.',
                'Isi NPWP 16 digit di Master Cabang.',
                'master.cabang.edit', $cabang?->id
            );
        }

        // Pembeli: customer dari SO faktur
        $customer = self::customerOf($invoice);
        $buyer = null;
        $buyerIsNik = false;
        if (! $customer) {
            $reason('Faktur tidak terhubung ke Sales Order / customer.', 'Periksa sumber faktur (Surat Jalan / SO) atau hubungi admin sistem.');
        } else {
            // PRI (perorangan) dilaporkan dengan NIK (Jenis ID "National ID", kolom NPWP diisi 0000...); PKP dengan NPWP (TIN).
            $buyerIsNik = strtoupper(trim((string) $customer->tipe)) === 'PRI';
            $buyer = $buyerIsNik
                ? (strlen($nik = preg_replace('/\D/', '', (string) $customer->nik_npwp)) === 16 && trim($nik, '0') !== '' ? $nik : null)
                : self::normalizeNpwp($customer->nik_npwp);
            if ($buyer === null && $buyerIsNik) {
                $reason(
                    'NIK customer perorangan (PRI) ' . $customer->name . ' ' . (trim((string) $customer->nik_npwp) === '' ? 'kosong' : 'tidak 16 digit (' . $customer->nik_npwp . ')') . '.',
                    'Isi NIK 16 digit di Master Customer, atau ubah Tipe Customer ke PKP bila yang diisi NPWP.',
                    'master.customers.edit', $customer->id
                );
            } elseif ($buyer === null) {
                $reason(
                    'NIK/NPWP customer ' . $customer->name . ' ' . (trim((string) $customer->nik_npwp) === '' ? 'kosong' : 'tidak 15/16 digit (' . $customer->nik_npwp . ')') . '.',
                    'Isi NIK/NPWP 16 digit di Master Customer.',
                    'master.customers.edit', $customer->id
                );
            }
            if (trim((string) $customer->address) === '') {
                $reason('Alamat customer ' . $customer->name . ' kosong.', 'Isi alamat sesuai NPWP di Master Customer.', 'master.customers.edit', $customer->id);
            }
        }

        // Faktur Pajak dalam Rupiah: faktur mata uang asing tidak diekspor (nilainya belum tentu Rupiah)
        $currencyCode = $invoice->currency_id ? Currency::query()->whereKey($invoice->currency_id)->value('code') : null;
        if ($currencyCode !== null && strtoupper($currencyCode) !== 'IDR') {
            $reason("Faktur bermata uang {$currencyCode}; file Coretax harus dalam Rupiah.", 'Buat Faktur Pajak ini manual di Coretax dengan nilai Rupiah.');
        }

        $rate = (float) $invoice->ppn_rate;

        // PPN 0% karena fasilitas (kawasan berikat / BUMN / bendahara): Faktur Pajak tetap dibuat dengan kode transaksi
        // fasilitas; PPN baris dihitung dari tarif SO (tidak ditagih di invoice, dipungut pembeli / tidak dipungut / dibebaskan).
        $facility = null;
        if (filled($invoice->ppn_exempt_reason)) {
            $reasonKey = trim(explode(':', (string) $invoice->ppn_exempt_reason, 2)[0]);
            $facility = self::facilityCodes()[$reasonKey] ?? ['kode_transaksi' => null, 'keterangan' => null, 'cap' => null];
            $note = trim(explode(':', (string) $invoice->ppn_exempt_reason, 2)[1] ?? '');
            $facility['dokumen'] = $note !== '' ? $note : null;
            if ($facility['kode_transaksi'] === null) {
                $reason("Kode transaksi Coretax untuk PPN 0% \"{$reasonKey}\" belum diatur.", 'Isi di bagian "Kode PPN 0%" halaman ini.');
            } elseif (self::needsFacilityDetail($facility['kode_transaksi']) && (! $facility['keterangan'] || ! $facility['cap'])) {
                $reason("Keterangan Tambahan / Cap Fasilitas untuk PPN 0% \"{$reasonKey}\" (kode {$facility['kode_transaksi']}) belum diatur.",
                    'Isi kodenya dari daftar resmi Coretax di bagian "Kode PPN 0%" halaman ini.');
            }
            $so = $invoice->sale_order_id ? $invoice->saleOrder : $invoice->originSaleOrder();
            $rate = $so instanceof SaleOrder ? (float) app(\App\Services\SalesInvoiceTaxResolver::class)->resolveFromSaleOrder($so)['ppn_rate'] : 0.0;
            if ($rate <= 0) {
                $reason('Invoice PPN 0% ini berasal dari SO tanpa PPN, jadi tarif PPN untuk Faktur Pajak tidak diketahui.',
                    'Buat Faktur Pajak ini manual di Coretax.');
            }
        }
        $facilityPpn = fn (float $dpp): float => round((abs($rate - 12.0) < 0.0001 ? round($dpp * 11 / 12) : $dpp) * $rate / 100);

        $net = $this->netAfterReturn($invoice);
        $invoiceTax = $net['tax'] ?? (float) $invoice->tax;

        $lines = [];
        $missingUnits = [];
        $sumDpp = 0.0;
        $sumPpn = 0.0;
        foreach ($net['items'] ?? $invoice->invoiceItem as $item) {
            $product = $item->product;
            $qty = (float) $item->quantity;
            $bd = $item->breakdown();
            $dpp = (float) $bd['dpp'];
            // DPP sebelum diskon: diskon baris ikut ke kolom Total Diskon Coretax (Ko Handy 18 Des 2026)
            $netGross = (float) $bd['gross'] - (float) $bd['discount_amount'];
            $grossDpp = $dpp;
            if ((float) $bd['discount_amount'] > 0 && $netGross > 0) {
                if (abs($netGross - $dpp) <= 0.01) {
                    $grossDpp = round((float) $bd['gross'], 2); // Eksklusif: harga sudah DPP
                } elseif ($dpp > 0 && abs($netGross - (float) $bd['total']) <= 0.01) {
                    // Inklusif: harga termasuk PPN, dibagi tarif efektif baris (total / DPP)
                    $effRate = round(((float) $bd['total'] - $dpp) / $dpp, 4);
                    $grossDpp = round((float) $bd['gross'] / (1 + $effRate), 2);
                } else {
                    $grossDpp = round($dpp * (float) $bd['gross'] / $netGross, 2);
                }
            }
            $ppn = $facility ? $facilityPpn($dpp) : (float) $item->tax_amount;
            $itemRate = $facility ? $rate : (float) $item->tax_rate;
            if ($qty <= 0 || $dpp <= 0) {
                $reason("Baris {$product?->name} bernilai/qty 0.", 'Periksa baris faktur; Coretax menolak baris tanpa nilai.');

                continue;
            }
            if (! $facility && ($itemRate <= 0 || $ppn <= 0)) {
                $reason("Baris {$product?->name} tanpa PPN pada faktur kena pajak.", 'Buat Faktur Pajak ini manual di Coretax atau perbaiki faktur penjualan.');

                continue;
            }
            $rate = $rate > 0 ? $rate : $itemRate;
            $uom = $product?->uom;
            $unitCode = $uom ? strtoupper(trim((string) $uom->coretax_code)) : '';
            if (! $uom || ! $uom->exists) {
                $reason("Produk {$product?->name} tidak punya satuan.", 'Pilih satuan produk di Master Produk.', 'master.products.edit', $product?->id);
            } elseif (! self::isUnitCode($unitCode)) {
                $missingUnits[$uom->id] = $uom;
            }
            $rawCode = $product?->coretax_code;
            if (! preg_match('/^\d{6}$/', (string) $rawCode) || $rawCode === '000000') {
                $catCode = $product?->productCategory?->coretax_code;
                if (preg_match('/^\d{6}$/', (string) $catCode) && $catCode !== '000000') {
                    $rawCode = $catCode;
                }
            }
            $code = preg_match('/^\d{6}$/', (string) $rawCode) ? (string) $rawCode : '000000';
            $lines[] = $this->line('A', $code, (string) $product?->name, $unitCode, $qty, $dpp, $ppn, $itemRate, $grossDpp);
            $sumDpp += $dpp;
            $sumPpn += $ppn;
        }
        foreach ($missingUnits as $uom) {
            $reason(
                "Satuan {$uom->name} ({$uom->abbreviation}) belum punya kode satuan Coretax.",
                'Isi Kode Satuan Coretax (UM.xxxx) di Master Satuan.',
                'master.satuan.edit', $uom->id
            );
        }

        // Ongkir faktur baru (masuk DPP + PPN) = baris jasa
        $shippingDpp = (float) ($net['shipping_dpp'] ?? $invoice->shipping_dpp ?? 0);
        if ($shippingDpp > 0) {
            $unit = self::ongkirUnitCode();
            if ($unit === null) {
                $reason('Faktur memuat ongkos kirim, tetapi kode satuan Coretax untuk ongkir belum diatur.', 'Isi "Kode satuan ongkir" di bagian pengaturan halaman ini.');
            }
            $shippingPpn = $facility ? $facilityPpn($shippingDpp) : (float) ($net['shipping_tax'] ?? $invoice->shipping_tax);
            $lines[] = $this->line('B', '000000', 'Ongkos Kirim', (string) $unit, 1, $shippingDpp, $shippingPpn, $rate);
            $sumDpp += $shippingDpp;
            $sumPpn += $shippingPpn;
        }

        if ($net && $lines === [] && $reasons === []) {
            $reason('Semua barang di faktur ini sudah diretur.', 'Faktur Pajak tidak perlu dibuat.');
        } elseif ($lines === [] && $reasons === []) {
            $reason('Faktur tidak memiliki baris barang.', 'Periksa faktur penjualan.');
        }
        // Total baris harus sama dengan PPN faktur (yang dijurnal); selisih = data faktur tidak konsisten
        if (! $facility && $lines !== [] && abs($sumPpn - $invoiceTax) > 1) {
            $reason(
                'Jumlah PPN baris (' . number_format($sumPpn, 0, ',', '.') . ') berbeda dengan PPN faktur (' . number_format($invoiceTax, 0, ',', '.') . ').',
                'Faktur lama/tidak konsisten: buat Faktur Pajak ini manual di Coretax dan laporkan ke admin sistem.'
            );
        }

        $netInfo = $net ? ['dpp' => $sumDpp, 'ppn' => $sumPpn, 'exported_before' => $net['exported_before'], 'sources' => $net['sources']] : null;
        if ($reasons !== []) {
            return ['faktur' => null, 'reasons' => $reasons, 'net' => $netInfo];
        }

        $name = trim((string) $customer->perusahaan) !== '' ? trim((string) $customer->perusahaan) : trim((string) $customer->name);

        return ['faktur' => [
            'invoice_id' => $invoice->id,
            'seller_npwp' => $seller,
            'date' => $invoice->invoice_date?->format('d/m/Y'),
            'kode_transaksi' => $facility['kode_transaksi'] ?? (self::isNilaiLain($rate) ? '04' : '01'),
            'keterangan' => $facility && self::needsFacilityDetail($facility['kode_transaksi']) ? $facility['keterangan'] : null,
            'dokumen' => $facility['dokumen'] ?? null,
            'cap' => $facility && self::needsFacilityDetail($facility['kode_transaksi']) ? $facility['cap'] : null,
            'referensi' => (string) $invoice->invoice_number,
            'buyer_npwp' => $buyer,
            'buyer_is_nik' => $buyerIsNik,
            'buyer_name' => $name,
            'buyer_address' => trim((string) $customer->address),
            'buyer_email' => trim((string) $customer->email),
            'lines' => $lines,
        ], 'reasons' => [], 'net' => $netInfo];
    }

    /** Baris DetailFaktur dari nilai faktur: DPP Nilai Lain = 11/12 DPP (tarif 12%), PPN = PPN faktur dibulatkan ke rupiah. */
    /**
     * PPN efektif 11% (faktur V2 bertarif 11%) dan 12% atas DPP Nilai Lain sama-sama dilaporkan di Coretax sebagai
     * kode 04: tarif 12% x DPP Nilai Lain 11/12 (PMK 131/2024), nilai PPN tetap sama. Sama dengan yang dipakai di V1.
     */
    private static function isNilaiLain(float $rate): bool
    {
        return abs($rate - 12.0) < 0.0001 || abs($rate - 11.0) < 0.0001;
    }

    private function line(string $kind, string $code, string $name, string $unit, float $qty, float $dpp, float $ppn, float $rate, ?float $grossDpp = null): array
    {
        $nilaiLain = self::isNilaiLain($rate);
        $dpp = round($dpp, 2);
        // Harga Satuan = DPP sebelum diskon / qty; Total Diskon = diskon faktur (+ sisa pembulatan harga), DPP tetap = DPP faktur
        $base = max($dpp, round((float) ($grossDpp ?? $dpp), 2));
        // Coretax menghitung DPP = Harga Satuan (2 desimal) x Jumlah - Total Diskon. Harga satuan DPP/qty yang tidak habis dibagi
        // (mis. 92.666,666..) dibulatkan Coretax ke 2 desimal sehingga DPP selisih Rp 1. Harga dibulatkan ke atas 2 desimal dan
        // kelebihannya ditulis sebagai Total Diskon, agar DPP Coretax sama persis dengan DPP faktur.
        $price = round($base / $qty, 2);
        if (round($price * $qty, 2) < $dpp - 0.001 || ($base === $dpp && abs(round($price * $qty, 2) - $dpp) > 0.001)) {
            $price = ceil(round($base / $qty * 100, 6)) / 100;
        }
        $discount = max(0.0, round($price * $qty - $dpp, 2));

        return [
            'kind' => $kind, 'code' => $code, 'name' => $name, 'unit' => $unit,
            'price' => $price, 'discount' => $discount, 'qty' => $qty, 'dpp' => $dpp,
            'dpp_nilai_lain' => $nilaiLain ? round($dpp * 11 / 12) : round($dpp, 2),
            'rate' => $nilaiLain ? 12.0 : $rate, 'ppn' => round($ppn),
        ];
    }

    /** Tulis satu workbook (1..n faktur) ke $path. */
    public function write(array $fakturs, string $path): void
    {
        $book = new Spreadsheet();
        $faktur = $book->getActiveSheet()->setTitle('Faktur');
        $detail = $book->createSheet()->setTitle('DetailFaktur');
        $text = fn ($sheet, string $cell, ?string $value) => $value === null || $value === ''
            ? null : $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);

        // Bilangan bulat ditulis sebagai bilangan bulat (3, 12, 141514) seperti template, pecahan apa adanya
        $num = fn (float|int $v): float|int => floor((float) $v) == (float) $v && abs((float) $v) < PHP_INT_MAX ? (int) $v : (float) $v;

        $faktur->setCellValue('A1', 'NPWP Penjual');
        $text($faktur, 'C1', $fakturs[0]['seller_npwp']);
        $faktur->fromArray(['Baris', 'Tanggal Faktur', 'Jenis Faktur', 'Kode Transaksi', 'Keterangan Tambahan', 'Dokumen Pendukung', 'Referensi',
            'Cap Fasilitas', 'ID TKU Penjual', 'NPWP/NIK Pembeli', 'Jenis ID Pembeli', 'Negara Pembeli', 'Nomor Dokumen Pembeli', 'Nama Pembeli',
            'Alamat Pembeli', 'Email Pembeli', 'ID TKU Pembeli'], null, 'A3');
        $detail->fromArray(['Baris', 'Barang/Jasa', 'Kode Barang Jasa', 'Nama Barang/Jasa', 'Nam Satuan Ukur', 'Harga Satuan', 'Jumlah Barang Jasa',
            'Total Diskon', 'DPP', 'DPP Nilai Lain', 'Tarif PPN', 'PPN', 'Tarif PPnBM', 'PPnBM'], null, 'A1');

        $row = 4;
        $drow = 2;
        foreach (array_values($fakturs) as $i => $f) {
            $text($faktur, "A{$row}", str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT));
            $text($faktur, "B{$row}", $f['date']);
            $text($faktur, "C{$row}", 'Normal');
            $text($faktur, "D{$row}", $f['kode_transaksi']);
            $text($faktur, "E{$row}", $f['keterangan'] ?? null);
            $text($faktur, "F{$row}", $f['dokumen'] ?? null);
            $text($faktur, "G{$row}", $f['referensi']);
            $text($faktur, "H{$row}", $f['cap'] ?? null);
            $text($faktur, "I{$row}", $f['seller_npwp'] . '000000');
            $isNik = $f['buyer_is_nik'] ?? false;
            $text($faktur, "J{$row}", $isNik ? '0000000000000000' : $f['buyer_npwp']);
            $text($faktur, "K{$row}", $isNik ? 'National ID' : 'TIN');
            $text($faktur, "L{$row}", 'IDN');
            $text($faktur, "M{$row}", $f['buyer_npwp']);
            $text($faktur, "N{$row}", $f['buyer_name']);
            $text($faktur, "O{$row}", $f['buyer_address']);
            $text($faktur, "P{$row}", $f['buyer_email']);
            $text($faktur, "Q{$row}", $f['buyer_npwp'] . '000000');
            $faktur->getStyle("A{$row}")->getNumberFormat()->setFormatCode('@');
            $faktur->getStyle("D{$row}")->getNumberFormat()->setFormatCode('@');
            $row++;

            foreach ($f['lines'] as $l) {
                $detail->setCellValue("A{$drow}", $i + 1);
                $text($detail, "B{$drow}", $l['kind']);
                $text($detail, "C{$drow}", $l['code']);
                $text($detail, "D{$drow}", $l['name']);
                $text($detail, "E{$drow}", $l['unit']);
                $detail->setCellValue("F{$drow}", $num($l['price']));
                $detail->setCellValue("G{$drow}", $num($l['qty']));
                $detail->setCellValue("H{$drow}", $num($l['discount'] ?? 0));
                $detail->setCellValue("I{$drow}", $num($l['dpp']));
                $detail->setCellValue("J{$drow}", $num($l['dpp_nilai_lain']));
                $detail->setCellValue("K{$drow}", $num($l['rate']));
                $detail->setCellValue("L{$drow}", $num($l['ppn']));
                $detail->setCellValue("M{$drow}", 0);
                $detail->setCellValue("N{$drow}", 0);
                foreach (['F', 'H', 'I', 'J', 'L', 'N'] as $col) {
                    $detail->getStyle("{$col}{$drow}")->getNumberFormat()->setFormatCode('###0.00');
                }
                $drow++;
            }
        }
        $faktur->setCellValue("A{$row}", 'END');
        $detail->setCellValue("A{$drow}", 'END');

        foreach (['A' => 7, 'B' => 14, 'C' => 12, 'D' => 14, 'E' => 12, 'F' => 12, 'G' => 26, 'H' => 12, 'I' => 24, 'J' => 18, 'K' => 10,
            'L' => 10, 'M' => 18, 'N' => 32, 'O' => 40, 'P' => 22, 'Q' => 24] as $col => $w) {
            $faktur->getColumnDimension($col)->setWidth($w);
        }
        foreach (['A' => 5.29, 'B' => 11.43, 'C' => 16.14, 'D' => 44.29, 'E' => 16.43, 'F' => 12.43, 'G' => 18, 'H' => 11.86, 'I' => 10.57,
            'J' => 13.29, 'K' => 9, 'L' => 9.57, 'M' => 11.86, 'N' => 7.43] as $col => $w) {
            $detail->getColumnDimension($col)->setWidth($w);
        }

        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    /** Nama file seperti template: Faktur_SL{yyyymmdd}-{referensi}.xlsx / Faktur_SL{yyyymmdd}-{N}faktur.xlsx (tanggal = tanggal ekspor). */
    public static function fileName(string $suffix, string $ext = 'xlsx'): string
    {
        $safe = trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', $suffix), '-');

        return 'Faktur_SL' . now()->format('Ymd') . '-' . $safe . '.' . $ext;
    }
}
