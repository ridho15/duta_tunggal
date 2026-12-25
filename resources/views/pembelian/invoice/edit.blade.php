@extends('layouts.app')

@section('title', 'Edit Faktur Pembelian ' . $invoice->invoice_number . ' – Duta Tunggal ERP')

@section('content')
<div
    class="max-w-6xl mx-auto space-y-6"
    x-data="{
        currencyCode: {{ json_encode($invoice->currency?->code ?: 'IDR') }},
        currencySymbol: {{ json_encode($invoice->currency?->symbol ?: 'Rp') }},
        exchangeRate: {{ (float) ($invoice->exchange_rate > 0 ? $invoice->exchange_rate : 1) }},
        items: {{ json_encode($invoice->invoiceItem->map(fn($it) => [
            'id' => $it->id,
            'product_id' => $it->product_id,
            'product_name' => $it->product?->name ?? 'Produk',
            'sku' => $it->product?->sku ?? '-',
            'uom' => $it->product?->uom?->name ?? 'Pcs',
            'quantity' => (float)$it->quantity,
            'po_price' => (float)($it->po_price ?? $it->price),
            'price' => (float)$it->price,
            'tax_rate' => (float)($it->tax_rate ?? $invoice->ppn_rate ?? 0),
        ])->values()->all()) }},
        // Biaya dari supplier per baris (landed cost v2 Step 1): masuk_hpp = diserap ke HPP barang invoice
        fees: {{ json_encode(collect(old('fees', collect($invoice->otherFeeLines())->map(fn ($f) => ['name' => $f['name'], 'amount' => $f['amount'], 'masuk_hpp' => (bool) $f['masuk_hpp']])->all()))->values()->map(fn ($f, $i) => ['key' => $i + 1, 'name' => (string) ($f['name'] ?? ''), 'amount' => (float) ($f['amount'] ?? 0) ?: '', 'masuk_hpp' => filter_var($f['masuk_hpp'] ?? true, FILTER_VALIDATE_BOOLEAN)])->all()) }},
        feeSeq: 100,
        addFee() { this.fees.push({ key: ++this.feeSeq, name: '', amount: '', masuk_hpp: true }); },
        removeFee(i) { this.fees.splice(i, 1); },
        feeTotal() { return this.fees.reduce((s, f) => s + (parseFloat(f.amount) || 0), 0); },
        invoiceDate: '{{ old('invoice_date', $invoice->invoice_date ? $invoice->invoice_date->format('Y-m-d') : date('Y-m-d')) }}',
        dueDate: '{{ old('due_date', $invoice->due_date ? $invoice->due_date->format('Y-m-d') : date('Y-m-d')) }}',
        // DPP/PPN sesuai Faktur Pajak supplier: null = ikut hitungan sistem (keputusan Ko Handy 24 Nov 2026)
        fakturDpp: {{ json_encode(old('faktur_dpp') !== null && old('faktur_dpp') !== '' ? (float) old('faktur_dpp') : ($invoice->tax_adjustment['faktur_dpp'] ?? null)) }},
        fakturPpn: {{ json_encode(old('faktur_ppn') !== null && old('faktur_ppn') !== '' ? (float) old('faktur_ppn') : ($invoice->tax_adjustment['faktur_ppn'] ?? null)) }},
        maxTaxDiff: {{ \App\Services\PurchaseInvoiceTaxAdjustment::MAX_DIFFERENCE }},

        calculateSubtotal() {
            return this.items.reduce((sum, it) => sum + (it.quantity * it.price), 0);
        },

        calculateTax() {
            return this.items.reduce((sum, it) => {
                const lineTotal = it.quantity * it.price;
                // Tarif 12% = 12% × DPP Nilai Lain 11/12 → 11% efektif (PMK 131/2024), sama dengan server
                const rate = Math.abs(parseFloat(it.tax_rate) - 12) < 0.0001 ? 11 : parseFloat(it.tax_rate || 0);
                return sum + Math.round(lineTotal * (rate / 100) * 100) / 100;
            }, 0);
        },

        finalDpp() { return this.fakturDpp !== null ? this.fakturDpp : this.calculateSubtotal(); },
        finalPpn() { return this.fakturPpn !== null ? this.fakturPpn : this.calculateTax(); },
        diffDpp() { return this.fakturDpp !== null ? this.fakturDpp - this.calculateSubtotal() : 0; },
        diffPpn() { return this.fakturPpn !== null ? this.fakturPpn - this.calculateTax() : 0; },
        taxDiffTooLarge() { return Math.abs(this.diffDpp()) > this.maxTaxDiff || Math.abs(this.diffPpn()) > this.maxTaxDiff; },

        // Angka format Indonesia: titik = ribuan, koma = desimal (mis. 1.576.600,50 → 1576600.5)
        parseIdr(val) {
            const clean = String(val ?? '').replace(/[^0-9,.-]/g, '').replace(/\./g, '').replace(',', '.');
            const n = parseFloat(clean);
            return Number.isFinite(n) ? n : null;
        },

        formatIdr(val) {
            return Number(val || 0).toLocaleString('id-ID', { maximumFractionDigits: 2 });
        },

        calculateVariance() {
            return this.items.reduce((sum, it) => {
                const diff = (it.price - it.po_price) * it.quantity;
                return sum + diff;
            }, 0);
        },

        calculateTotal() {
            return this.finalDpp() + this.finalPpn() + this.feeTotal();
        },

        parseInputPrice(val) {
            if (val === null || val === undefined) return 0;
            const cleaned = String(val).replace(/[^0-9.,]/g, '').trim();
            if (!cleaned) return 0;
            const hasComma = cleaned.includes(',');
            const hasDot = cleaned.includes('.');
            let normalized = cleaned;
            if (hasComma && hasDot) {
                normalized = cleaned.lastIndexOf('.') > cleaned.lastIndexOf(',')
                    ? cleaned.replace(/,/g, '')
                    : cleaned.replace(/\./g, '').replace(',', '.');
            } else if (hasComma) {
                const parts = cleaned.split(',');
                normalized = parts.length === 2 ? `${parts[0]}.${parts[1]}` : cleaned.replace(/,/g, '');
            } else if (hasDot) {
                const parts = cleaned.split('.');
                if (this.currencyCode !== 'IDR') {
                    normalized = parts.length === 2 ? cleaned : cleaned.replace(/\./g, '');
                } else {
                    const last = parts[parts.length - 1];
                    normalized = (parts.length === 2 && last.length <= 2) ? cleaned : cleaned.replace(/\./g, '');
                }
            }
            const n = parseFloat(normalized);
            return Number.isFinite(n) && n >= 0 ? n : 0;
        },

        formatNumber(val) {
            if (!val) return '';
            return Number(val).toLocaleString('id-ID', { maximumFractionDigits: this.currencyCode === 'IDR' ? 2 : 4 });
        },

        formatMoney(amount, maxDecimals = 2) {
            const prefix = this.currencyCode === 'IDR' ? 'Rp ' : `${this.currencyCode} `;
            return prefix + Number(amount || 0).toLocaleString('id-ID', {
                minimumFractionDigits: 0,
                maximumFractionDigits: maxDecimals
            });
        }
    }"
>
    {{-- Header Breadcrumb & Judul --}}
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-xs font-semibold text-gray-500 mb-1">
                <a href="{{ route('pembelian.invoices.index') }}" class="text-gray-500 hover:text-gray-900 transition">Faktur Pembelian</a>
                <span class="text-gray-300">/</span>
                <a href="{{ route('pembelian.invoices.show', $invoice) }}" class="text-gray-500 hover:text-gray-900 transition">{{ $invoice->invoice_number }}</a>
                <span class="text-gray-300">/</span>
                <span class="text-[#15803d] font-bold">Edit Faktur Draft</span>
            </div>
            <h1 class="text-xl font-semibold text-gray-900">Edit Faktur Pembelian (Draft)</h1>
            <x-ui.created-at variant="line" :model="$invoice" />
        </div>
        <div>
            <a
                href="{{ route('pembelian.invoices.show', $invoice) }}"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 border border-gray-200 text-gray-700 bg-white hover:bg-gray-50 text-xs font-semibold rounded-lg shadow-sm transition"
            >
                <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                </svg>
                Kembali ke Detail
            </a>
        </div>
    </div>

    {{-- Form Edit --}}
    <form action="{{ route('pembelian.invoices.update', $invoice) }}" method="POST" class="space-y-6">
        @csrf
        @method('PUT')

        {{-- Kartu 1: Informasi Header --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-6">
            <h2 class="text-base font-bold text-gray-900 border-b border-gray-100 pb-3 flex items-center gap-2">
                <span class="w-2 h-2 rounded-full bg-[#15803d]"></span>
                Dokumen &amp; Pemasok
            </h2>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                {{-- Supplier (Readonly) --}}
                <div class="md:col-span-2">
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Pemasok (Supplier)
                    </label>
                    <input
                        type="text"
                        readonly
                        value="{{ $invoice->supplier?->perusahaan ? $invoice->supplier->perusahaan . ' (' . $invoice->supplier->name . ')' : ($invoice->supplier_name ?? '-') }}"
                        class="w-full px-3 py-2 border border-gray-200 bg-gray-50 rounded-lg text-xs text-gray-700 font-semibold focus:outline-none"
                    />
                </div>

                {{-- No. Faktur Vendor --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        No. Faktur Supplier
                    </label>
                    <input
                        type="text"
                        name="supplier_invoice_number"
                        value="{{ old('supplier_invoice_number', $invoice->supplier_invoice_number) }}"
                        placeholder="INV/2026/001"
                        class="w-full px-3 py-2 border border-gray-200 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-[#15803d] focus:border-transparent transition"
                    />
                    @error('supplier_invoice_number')
                        <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                {{-- No. Faktur Pajak --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        No. Faktur Pajak (NSFP)
                    </label>
                    <input
                        type="text"
                        name="tax_invoice_number"
                        value="{{ old('tax_invoice_number', $invoice->tax_invoice_number) }}"
                        placeholder="010.000-26.12345678"
                        class="w-full px-3 py-2 border border-gray-200 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-[#15803d] focus:border-transparent transition"
                    />
                    @error('tax_invoice_number')
                        <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Tanggal Faktur --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Tanggal Faktur <span class="text-red-500">*</span>
                    </label>
                    <input
                        type="date"
                        name="invoice_date"
                        x-model="invoiceDate"
                        required
                        class="w-full px-3 py-2 border border-gray-200 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-[#15803d] focus:border-transparent transition"
                    />
                    @error('invoice_date')
                        <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Tanggal Jatuh Tempo --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Tanggal Jatuh Tempo <span class="text-red-500">*</span>
                    </label>
                    <input
                        type="date"
                        name="due_date"
                        x-model="dueDate"
                        required
                        class="w-full px-3 py-2 border border-gray-200 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-[#15803d] focus:border-transparent transition"
                    />
                    @error('due_date')
                        <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                @include('pembelian.invoice.partials.supplier-fees')

                {{-- Cabang (Readonly) --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Cabang
                    </label>
                    <input
                        type="text"
                        readonly
                        value="{{ $invoice->cabang?->name ?? 'Pusat' }}"
                        class="w-full px-3 py-2 border border-gray-200 bg-gray-50 rounded-lg text-xs text-gray-500 focus:outline-none"
                    />
                </div>
            </div>
        </div>

        {{-- Kartu 2: Rincian Item Barang --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-4">
            <h2 class="text-base font-bold text-gray-900 border-b border-gray-100 pb-3 flex items-center gap-2">
                <span class="w-2 h-2 rounded-full bg-[#15803d]"></span>
                Rincian Barang &amp; Harga Satuan
            </h2>

            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-xs">
                    <thead>
                        <tr class="bg-gray-50 border-b border-gray-200 text-gray-500 font-semibold">
                            <th class="py-2.5 px-3">Produk / Barang</th>
                            <th class="py-2.5 px-3 text-right">Qty</th>
                            <th class="py-2.5 px-3">Satuan</th>
                            <th class="py-2.5 px-3 text-right">Harga PO (<span x-text="currencyCode"></span>)</th>
                            <th class="py-2.5 px-3 text-right w-40">Harga Vendor (<span x-text="currencyCode"></span>)</th>
                            <th class="py-2.5 px-3 text-right">PPN %</th>
                            <th class="py-2.5 px-3 text-right">Subtotal</th>
                            <th class="py-2.5 px-3 text-right">Selisih (PPV)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-gray-700">
                        <template x-for="(item, idx) in items" :key="item.id">
                            <tr class="hover:bg-gray-50/75 transition">
                                <td class="py-2.5 px-3">
                                    <div class="font-bold text-gray-900" x-text="item.product_name"></div>
                                    <div class="text-[10px] text-gray-400 font-mono" x-text="item.sku"></div>
                                    <input type="hidden" :name="`items[${idx}][id]`" :value="item.id">
                                    <input type="hidden" :name="`items[${idx}][product_id]`" :value="item.product_id">
                                    <input type="hidden" :name="`items[${idx}][quantity]`" :value="item.quantity">
                                    <input type="hidden" :name="`items[${idx}][po_price]`" :value="item.po_price">
                                    <input type="hidden" :name="`items[${idx}][tax_rate]`" :value="item.tax_rate">
                                </td>
                                <td class="py-2.5 px-3 text-right font-semibold text-gray-900" x-text="item.quantity"></td>
                                <td class="py-2.5 px-3 text-gray-500" x-text="item.uom"></td>
                                <td class="py-2.5 px-3 text-right text-gray-500 font-mono" x-text="formatMoney(item.po_price, currencyCode === 'IDR' ? 2 : 4)"></td>
                                <td class="py-2.5 px-3 text-right">
                                    <div class="relative w-40 ml-auto">
                                        <span class="absolute inset-y-0 left-0 pl-2.5 flex items-center pointer-events-none text-[10px] font-bold text-gray-400" x-text="currencyCode === 'IDR' ? 'Rp' : currencyCode"></span>
                                        <input
                                            type="text"
                                            :value="item.price > 0 ? formatNumber(item.price) : ''"
                                            @input="item.price = parseInputPrice($event.target.value)"
                                            @blur="$event.target.value = item.price > 0 ? formatNumber(item.price) : ''"
                                            placeholder="0"
                                            class="w-full pl-10 pr-2 py-1 border border-gray-200 rounded text-right text-xs font-semibold font-mono text-gray-900 focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]"
                                        />
                                        <input type="hidden" :name="`items[${idx}][price]`" :value="item.price">
                                    </div>
                                </td>
                                <td class="py-2.5 px-3 text-right text-gray-600" x-text="`${item.tax_rate}%`"></td>
                                <td class="py-2.5 px-3 text-right font-bold text-gray-900 font-mono" x-text="formatMoney(item.quantity * item.price)"></td>
                                <td class="py-2.5 px-3 text-right font-semibold font-mono" :class="(item.price - item.po_price) > 0 ? 'text-amber-700' : ((item.price - item.po_price) < 0 ? 'text-emerald-700' : 'text-gray-400')">
                                    <span x-text="formatMoney((item.price - item.po_price) * item.quantity)"></span>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Kartu 3: Ringkasan Finansial & Tombol Simpan --}}
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
            <div class="lg:col-span-7 bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-3">
                <label class="block text-xs font-semibold text-gray-700">
                    Catatan
                </label>
                <textarea
                    name="notes"
                    rows="4"
                    class="w-full px-3 py-2 border border-gray-200 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-[#15803d] focus:border-transparent transition"
                >{{ old('notes', $invoice->notes) }}</textarea>
            </div>

            <div class="lg:col-span-5 bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-3">
                <h3 class="text-xs font-bold text-gray-500 border-b border-gray-100 pb-2">
                    Ringkasan
                </h3>

                <div class="space-y-2 text-xs">
                    <div class="flex items-center justify-between text-gray-600">
                        <span>Subtotal DPP:</span>
                        <span class="font-bold text-gray-900 font-mono" x-text="formatMoney(calculateSubtotal())"></span>
                    </div>
                    <div class="flex items-center justify-between text-gray-600">
                        <span>PPN Masukan:</span>
                        <span class="font-bold text-gray-900 font-mono" x-text="formatMoney(calculateTax())"></span>
                    </div>
                    {{-- DPP/PPN sesuai Faktur Pajak supplier (keputusan Ko Handy 24 Nov 2026) --}}
                    @php $canAdjustTax = \App\Services\PurchaseInvoiceTaxAdjustment::canAdjust(auth()->user()); @endphp
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 space-y-2" x-show="items.length > 0">
                        <p class="font-semibold text-gray-700">Sesuai Faktur Pajak Supplier</p>
                        @if ($canAdjustTax)
                            <p class="text-[11px] text-gray-500">Ubah hanya bila Faktur Pajak supplier beda pembulatan (maks. Rp {{ number_format(\App\Services\PurchaseInvoiceTaxAdjustment::MAX_DIFFERENCE, 0, ',', '.') }}).</p>
                            <label class="flex items-center justify-between gap-2 text-gray-600">
                                <span>DPP Faktur Pajak</span>
                                <input type="text" inputmode="numeric" class="w-36 rounded-md border-gray-300 text-right font-mono text-xs"
                                    :value="formatIdr(finalDpp())" @change="fakturDpp = parseIdr($event.target.value)" aria-label="DPP sesuai Faktur Pajak">
                            </label>
                            <label class="flex items-center justify-between gap-2 text-gray-600">
                                <span>PPN Faktur Pajak</span>
                                <input type="text" inputmode="numeric" class="w-36 rounded-md border-gray-300 text-right font-mono text-xs"
                                    :value="formatIdr(finalPpn())" @change="fakturPpn = parseIdr($event.target.value)" aria-label="PPN sesuai Faktur Pajak">
                            </label>
                            <template x-if="fakturDpp !== null"><input type="hidden" name="faktur_dpp" :value="fakturDpp"></template>
                            <template x-if="fakturPpn !== null"><input type="hidden" name="faktur_ppn" :value="fakturPpn"></template>
                            <div x-show="Math.abs(diffDpp()) >= 0.5 || Math.abs(diffPpn()) >= 0.5" class="text-[11px] space-y-1">
                                <p :class="taxDiffTooLarge() ? 'text-red-700 font-semibold' : 'text-amber-700'">
                                    Selisih DPP <span x-text="formatMoney(diffDpp())"></span> · PPN <span x-text="formatMoney(diffPpn())"></span>
                                </p>
                                <p x-show="taxDiffTooLarge()" class="text-red-700">Melebihi batas. Cocokkan harga satuan dengan PO.</p>
                                <p x-show="!taxDiffTooLarge()" class="text-amber-700">Selisih masuk akun Selisih Pembelian. Info ke Finance Manager.</p>
                                <button type="button" class="text-[#15803d] font-semibold underline" @click="fakturDpp = null; fakturPpn = null">Kembalikan ke hitungan sistem</button>
                            </div>
                        @else
                            <p class="text-[11px] text-gray-500">Bila beda dengan Faktur Pajak supplier, minta Finance yang menyimpan.</p>
                        @endif
                        @error('faktur_dpp')<p class="text-[11px] text-red-700">{{ $message }}</p>@enderror
                        @error('faktur_ppn')<p class="text-[11px] text-red-700">{{ $message }}</p>@enderror
                    </div>
                    <div class="flex items-center justify-between text-gray-600">
                        <span>Biaya dari supplier:</span>
                        <span class="font-bold text-gray-900 font-mono" x-text="formatMoney(feeTotal())"></span>
                    </div>
                    <div class="flex items-center justify-between text-gray-600 border-t border-gray-100 pt-2" x-show="Math.abs(calculateVariance()) > 0.01">
                        <span>Total Selisih Harga (PPV):</span>
                        <span class="font-bold font-mono" :class="calculateVariance() > 0 ? 'text-amber-700' : 'text-emerald-700'" x-text="formatMoney(calculateVariance())"></span>
                    </div>
                    <div class="flex items-center justify-between text-sm font-bold text-gray-900 border-t-2 border-gray-200 pt-3">
                        <span class="text-base">Total Tagihan (AP):</span>
                        <span class="text-lg text-[#15803d] font-mono font-bold" x-text="formatMoney(calculateTotal())"></span>
                    </div>
                </div>

                {{-- Tombol Aksi Form --}}
                <div class="pt-4 space-y-2">
                    <button
                        type="submit"
                        name="action"
                        value="update_and_post"
                        class="w-full py-2.5 px-4 bg-[#15803d] hover:bg-[#14532d] text-white text-xs font-bold rounded-lg shadow-sm transition active:scale-[0.98] flex items-center justify-center gap-2"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                        </svg>
                        Simpan &amp; Posting
                    </button>

                    <button
                        type="submit"
                        name="action"
                        value="update_draft"
                        class="w-full py-2 px-4 border border-gray-200 hover:bg-gray-50 text-gray-700 text-xs font-semibold rounded-lg transition active:scale-[0.98]"
                    >
                        Simpan Perubahan Draft
                    </button>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection
