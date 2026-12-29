@extends('layouts.app')

@section('title', 'Buat Faktur Pembelian – Duta Tunggal ERP')

@section('content')
<div
    class="max-w-6xl mx-auto space-y-6"
    x-data="{
        selectedSupplierId: '{{ old('supplier_id', $supplierId ?? '') }}',
        supplierDetails: null,
        loadingReceipts: false,
        loadingItems: false,
        availableReceipts: [],
        selectedReceiptIds: {{ json_encode(array_map('intval', (array)old('purchase_receipts', ($receiptId ? [$receiptId] : [])))) }},
        items: [],
        receiptError: '',
        currencyCode: 'IDR',
        currencySymbol: 'Rp',
        exchangeRate: 1,
        // Biaya dari supplier per baris (landed cost v2 Step 1): masuk_hpp = diserap ke HPP barang invoice
        fees: {{ json_encode(collect(old('fees', []))->values()->map(fn ($f, $i) => ['key' => $i + 1, 'name' => (string) ($f['name'] ?? ''), 'amount' => (float) ($f['amount'] ?? 0) ?: '', 'masuk_hpp' => filter_var($f['masuk_hpp'] ?? true, FILTER_VALIDATE_BOOLEAN)])->all()) }},
        feeSeq: 100,
        addFee() { this.fees.push({ key: ++this.feeSeq, name: '', amount: '', masuk_hpp: true }); },
        removeFee(i) { this.fees.splice(i, 1); },
        feeTotal() { return this.fees.reduce((s, f) => s + (parseFloat(f.amount) || 0), 0); },
        invoiceDate: '{{ old('invoice_date', date('Y-m-d')) }}',
        dueDate: '{{ old('due_date', date('Y-m-d', strtotime('+30 days'))) }}',
        notes: '{{ old('notes', '') }}',
        supplierInvoiceNumber: '{{ old('supplier_invoice_number', '') }}',
        taxInvoiceNumber: '{{ old('tax_invoice_number', '') }}',
        // DPP/PPN sesuai Faktur Pajak supplier: null = ikut hitungan sistem (keputusan Ko Handy 24 Nov 2026)
        fakturDpp: {{ old('faktur_dpp') !== null && old('faktur_dpp') !== '' ? (float) old('faktur_dpp') : 'null' }},
        fakturPpn: {{ old('faktur_ppn') !== null && old('faktur_ppn') !== '' ? (float) old('faktur_ppn') : 'null' }},
        maxTaxDiff: {{ \App\Services\PurchaseInvoiceTaxAdjustment::MAX_DIFFERENCE }},

        init() {
            if (this.selectedSupplierId) {
                this.loadAvailableReceipts(this.selectedSupplierId);
            }
        },

        onSupplierChange(supplierId) {
            // Searchable select mengirim 2 event change (detail id, lalu event bawaan input tersembunyi); abaikan yang sama
            supplierId = supplierId ? String(supplierId) : '';
            if (supplierId === String(this.selectedSupplierId || '')) return;
            this.selectedSupplierId = supplierId;
            this.selectedReceiptIds = [];
            this.items = [];
            this.receiptError = '';
            this.currencyCode = 'IDR';
            this.currencySymbol = 'Rp';
            this.exchangeRate = 1;
            if (supplierId) {
                this.loadAvailableReceipts(supplierId);
            } else {
                this.availableReceipts = [];
            }
        },

        async loadAvailableReceipts(supplierId) {
            this.loadingReceipts = true;
            this.receiptError = '';
            try {
                const res = await fetch(`{{ url('pembelian/invoice-available-receipts') }}/${supplierId}`, {
                    headers: { 'Accept': 'application/json' },
                });
                const data = await res.json().catch(() => null);
                if (!res.ok || !data?.success) {
                    this.availableReceipts = [];
                    this.items = [];
                    this.receiptError = data?.message || 'Daftar GRN belum dapat dimuat saat ini. Coba muat ulang halaman atau hubungi admin bila berlanjut.';
                    return;
                }
                this.availableReceipts = data.receipts || [];
                this.supplierDetails = data.supplier;
                if (data.supplier && data.supplier.tempo_hutang) {
                    const days = parseInt(data.supplier.tempo_hutang) || 30;
                    const d = new Date(this.invoiceDate);
                    d.setDate(d.getDate() + days);
                    this.dueDate = d.toISOString().split('T')[0];
                }

                // Jika ada default receipt terpilih
                if (this.selectedReceiptIds.length > 0) {
                    this.loadReceiptDetails();
                }
            } catch (err) {
                this.availableReceipts = [];
                this.items = [];
                this.receiptError = 'Daftar GRN gagal dimuat karena gangguan koneksi. Periksa koneksi Anda lalu pilih pemasok ulang.';
            } finally {
                this.loadingReceipts = false;
            }
        },

        toggleReceipt(receiptId) {
            receiptId = parseInt(receiptId);
            const idx = this.selectedReceiptIds.indexOf(receiptId);
            if (idx === -1) {
                this.selectedReceiptIds.push(receiptId);
            } else {
                this.selectedReceiptIds.splice(idx, 1);
            }
            this.loadReceiptDetails();
        },

        async loadReceiptDetails() {
            if (this.selectedReceiptIds.length === 0) {
                this.items = [];
                this.receiptError = '';
                this.currencyCode = 'IDR';
                this.currencySymbol = 'Rp';
                this.exchangeRate = 1;
                return;
            }

            this.loadingItems = true;
            this.receiptError = '';
            try {
                const queryParams = this.selectedReceiptIds.map(id => `receipt_ids[]=${id}`).join('&');
                const res = await fetch(`{{ route('pembelian.invoices.receipt-details') }}?${queryParams}`);
                const json = await res.json();
                if (json.success && json.data) {
                    this.items = (json.data.invoice_items || []).map(item => {
                        return {
                            purchase_receipt_item_id: item.purchase_receipt_item_id,
                            product_id: item.product_id,
                            product_name: item.product_name,
                            sku: item.sku,
                            uom: item.uom,
                            quantity: parseFloat(item.quantity) || 0,
                            po_price: parseFloat(item.po_price) || 0,
                            price: parseFloat(item.price) || parseFloat(item.po_price) || 0,
                            tax_rate: parseFloat(item.tax_rate) || 0,
                        };
                    });
                }
                this.currencyCode = json.data.currency_code || 'IDR';
                this.currencySymbol = json.data.currency_symbol || 'Rp';
                this.exchangeRate = parseFloat(json.data.exchange_rate) || 1;
                this.items = (json.data.invoice_items || []).map(item => {
                    return {
                        product_id: item.product_id,
                        product_name: item.product_name,
                        sku: item.sku,
                        uom: item.uom,
                        quantity: parseFloat(item.quantity) || 0,
                        po_price: parseFloat(item.po_price) || 0,
                        price: parseFloat(item.price) || parseFloat(item.po_price) || 0,
                        tax_rate: parseFloat(item.tax_rate) || 0,
                    };
                });
            } catch (err) {
                this.items = [];
                this.receiptError = 'Rincian barang GRN gagal dimuat karena gangguan koneksi. Silakan centang ulang GRN atau muat ulang halaman.';
            } finally {
                this.loadingItems = false;
            }
        },

        updateDueDateFromInvoiceDate() {
            if (this.invoiceDate && this.supplierDetails && this.supplierDetails.tempo_hutang) {
                const days = parseInt(this.supplierDetails.tempo_hutang) || 30;
                const d = new Date(this.invoiceDate);
                d.setDate(d.getDate() + days);
                this.dueDate = d.toISOString().split('T')[0];
            }
        },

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

        // Angka format Indonesia: titik = ribuan, koma = desimal (mis. 1.576.600,50 → 1576600.5)
        parseIdr(val) {
            const clean = String(val ?? '').replace(/[^0-9,.-]/g, '').replace(/\./g, '').replace(',', '.');
            const n = parseFloat(clean);
            return Number.isFinite(n) ? n : null;
        },

        formatIdr(val) {
            return Number(val || 0).toLocaleString('id-ID', { maximumFractionDigits: 2 });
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
                <span class="text-[#15803d] font-bold">Buat Faktur Baru</span>
            </div>
            <h1 class="text-xl font-semibold text-gray-900">Buat Faktur Pembelian</h1>
        </div>
        <div>
            <a
                href="{{ route('pembelian.invoices.index') }}"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 border border-gray-200 text-gray-700 bg-white hover:bg-gray-50 text-xs font-semibold rounded-lg shadow-sm transition"
            >
                <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                </svg>
                Kembali ke Daftar
            </a>
        </div>
    </div>

    {{-- Form Utama --}}
    <form action="{{ route('pembelian.invoices.store') }}" method="POST" class="space-y-6">
        @csrf

        {{-- Kartu 1: Pilihan Pemasok & Informasi Header --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-6">
            <h2 class="text-base font-bold text-gray-900 border-b border-gray-100 pb-3 flex items-center gap-2">
                <span class="w-2 h-2 rounded-full bg-[#15803d]"></span>
                1. Pemasok &amp; Dokumen
            </h2>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                {{-- Dropdown Searchable Supplier --}}
                <div class="md:col-span-2">
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Pemasok (Supplier) <span class="text-red-500">*</span>
                    </label>
                    <div @change="onSupplierChange($event.detail ?? $event.target.value)">
                        @php
                            $supplierOptions = $suppliers->map(function($s) {
                                return [
                                    'value' => (string)$s->id,
                                    'label' => $s->perusahaan ? $s->perusahaan . ' (' . $s->name . ')' : $s->name,
                                    'subtext' => 'Telp: ' . ($s->phone ?? $s->telephone ?? '-') . ' | Tempo: ' . ($s->tempo_hutang ?? 30) . ' hari',
                                ];
                            })->values()->all();
                        @endphp
                        <x-searchable-select
                            name="supplier_id"
                            :options="$supplierOptions"
                            :value="old('supplier_id', $supplierId ?? '')"
                            placeholder="Cari pemasok"
                            empty-message="Pemasok tidak ditemukan."
                        />
                    </div>
                    @error('supplier_id')
                        <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Nomor Faktur Pemasok --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        No. Faktur Supplier
                    </label>
                    <input
                        type="text"
                        name="supplier_invoice_number"
                        x-model="supplierInvoiceNumber"
                        placeholder="INV/2026/001"
                        class="w-full px-3 py-2 border border-gray-200 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-[#15803d] focus:border-transparent transition"
                    />
                    @error('supplier_invoice_number')
                        <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Nomor Faktur Pajak --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        No. Faktur Pajak (NSFP)
                    </label>
                    <input
                        type="text"
                        name="tax_invoice_number"
                        x-model="taxInvoiceNumber"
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
                        @change="updateDueDateFromInvoiceDate()"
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

                {{-- Cabang Operasional --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Cabang Operasional
                    </label>
                    <input
                        type="text"
                        readonly
                        value="{{ $activeCabang?->nama ?? 'Pusat' }}"
                        class="w-full px-3 py-2 border border-gray-200 bg-gray-50 rounded-lg text-xs text-gray-500 focus:outline-none"
                    />
                </div>
            </div>
        </div>

        {{-- Kartu 2: Checklist Penerimaan Barang (GRN) --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-4">
            <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                <h2 class="text-base font-bold text-gray-900 flex items-center gap-2">
                    <span class="w-2 h-2 rounded-full bg-[#15803d]"></span>
                    2. Pilih Penerimaan Barang (GRN)
                    <span class="text-xs font-normal text-gray-500">(Wajib minimal 1 dokumen)</span>
                </h2>
                <span class="text-xs font-bold text-[#15803d]" x-show="selectedReceiptIds.length > 0">
                    <span x-text="Number(selectedReceiptIds.length).toLocaleString('id-ID')"></span> GRN dipilih
                </span>
            </div>

            {{-- Loading State --}}
            <div x-show="loadingReceipts" class="py-8 text-center text-gray-400 text-xs">
                <svg class="animate-spin h-5 w-5 mx-auto text-[#15803d] mb-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                </svg>
                Memuat GRN...
            </div>

            {{-- Empty Supplier State --}}
            <div x-show="!selectedSupplierId && !loadingReceipts" class="py-8 text-center text-gray-400 text-xs">
                <svg class="w-10 h-10 mx-auto text-gray-300 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                </svg>
                Pilih pemasok dulu untuk melihat GRN.
            </div>

            {{-- Empty Receipts State --}}
            <div x-show="selectedSupplierId && availableReceipts.length === 0 && !loadingReceipts" class="py-8 text-center text-gray-400 text-xs">
                <svg class="w-10 h-10 mx-auto text-amber-300 mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                </svg>
                Tidak ada GRN yang belum difakturkan untuk pemasok ini.
            </div>

            {{-- Grid Checklist Receipts --}}
            <div x-show="availableReceipts.length > 0 && !loadingReceipts" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                <template x-for="rcp in availableReceipts" :key="rcp.id">
                    <label
                        class="flex items-start gap-3 p-3 rounded-lg border cursor-pointer transition select-none"
                        :class="selectedReceiptIds.includes(rcp.id) ? 'border-[#15803d] bg-emerald-50/50 shadow-sm' : 'border-gray-200 hover:bg-gray-50'"
                    >
                        <input
                            type="checkbox"
                            name="purchase_receipts[]"
                            :value="rcp.id"
                            :checked="selectedReceiptIds.includes(rcp.id)"
                            @change="toggleReceipt(rcp.id)"
                            class="mt-0.5 rounded text-[#15803d] focus:ring-[#15803d] border-gray-300"
                        />
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center justify-between gap-1">
                                <span class="font-bold text-xs text-gray-900" x-text="rcp.receipt_number"></span>
                                <span class="text-[10px] font-semibold text-emerald-700 bg-emerald-100 px-1.5 py-0.5 rounded" x-text="rcp.status_label"></span>
                            </div>
                            <div class="text-[11px] text-gray-500 mt-1">
                                Tgl. Terima: <span class="font-medium text-gray-700" x-text="rcp.receipt_date"></span>
                            </div>
                            <div class="text-[11px] text-gray-500">
                                PO Terkait: <span class="font-medium text-gray-700" x-text="rcp.po_number"></span>
                            </div>
                            <div class="text-[10px] text-gray-400 mt-1">
                                <span x-text="Number(rcp.items_count).toLocaleString('id-ID')"></span> item barang diterima
                            </div>
                        </div>
                    </label>
                </template>
            </div>
            @error('purchase_receipts')
                <p class="text-xs text-red-600 mt-1">{{ $message }}</p>
            @enderror
        </div>

        {{-- Kartu 3: Baris Item Barang & 3-Way Price Match --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 border-b border-gray-100 pb-3">
                <div>
                    <h2 class="text-base font-bold text-gray-900 flex items-center gap-2">
                        <span class="w-2 h-2 rounded-full bg-[#15803d]"></span>
                        3. Rincian Barang &amp; Pemeriksaan 3-Way Matching
                    </h2>
                </div>
            </div>

            {{-- Loading Items --}}
            <div x-show="loadingItems" class="py-8 text-center text-gray-400 text-xs">
                <svg class="animate-spin h-5 w-5 mx-auto text-[#15803d] mb-2" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                </svg>
                Memuat barang...
            </div>

            {{-- Alert Error Tarik GRN (Single Deduplicated Alert) --}}
            <div x-show="receiptError && !loadingItems" x-cloak role="alert" class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-800 flex items-start gap-2.5">
                <svg class="w-4 h-4 text-rose-600 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86l-7.5 13A1 1 0 003.65 18.5h16.7a1 1 0 00.86-1.5l-7.5-13a1 1 0 00-1.72 0z" />
                </svg>
                <div class="space-y-0.5">
                    <p class="font-bold">Gagal memuat item dari GRN</p>
                    <p x-text="receiptError"></p>
                </div>
            </div>

            {{-- Tabel Item Barang --}}
            <div x-show="items.length > 0 && !loadingItems" class="overflow-x-auto">
                <table class="w-full text-left border-collapse text-xs">
                    <thead>
                        <tr class="bg-gray-50 border-b border-gray-200 text-gray-500 font-semibold">
                            <th class="py-2.5 px-3">Produk / Barang</th>
                            <th class="py-2.5 px-3 text-right">Qty Terima</th>
                            <th class="py-2.5 px-3">Satuan</th>
                            <th class="py-2.5 px-3 text-right">Harga PO (<span x-text="currencyCode"></span>)</th>
                            <th class="py-2.5 px-3 text-right w-40">Harga Vendor (<span x-text="currencyCode"></span>)</th>
                            <th class="py-2.5 px-3 text-right">PPN %</th>
                            <th class="py-2.5 px-3 text-right">Subtotal</th>
                            <th class="py-2.5 px-3 text-right">Selisih (PPV)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 text-gray-700">
                        <template x-for="(item, idx) in items" :key="item.purchase_receipt_item_id ?? `${item.product_id}-${idx}`">
                            <tr class="hover:bg-gray-50/75 transition">
                                <td class="py-2.5 px-3">
                                    <div class="font-bold text-gray-900" x-text="item.product_name"></div>
                                    <div class="text-[10px] text-gray-400 font-mono" x-text="item.sku"></div>
                                    <input type="hidden" :name="`items[${idx}][purchase_receipt_item_id]`" :value="item.purchase_receipt_item_id">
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

            {{-- Empty Items Placeholder --}}
            <div x-show="items.length === 0 && !loadingItems && !receiptError" class="py-8 text-center text-gray-400 text-xs">
                Belum ada barang. Centang minimal satu GRN di atas.
            </div>
        </div>

        {{-- Kartu 4: Catatan & Ringkasan Finansial --}}
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
            {{-- Catatan Faktur --}}
            <div class="lg:col-span-7 bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-3">
                <label class="block text-xs font-semibold text-gray-700">
                    Catatan
                </label>
                <textarea
                    name="notes"
                    x-model="notes"
                    rows="4"
                    placeholder="Termin 30 hari"
                    class="w-full px-3 py-2 border border-gray-200 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-[#15803d] focus:border-transparent transition"
                ></textarea>

            </div>

            {{-- Ringkasan Finansial --}}
            <div class="lg:col-span-5 bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-3">
                <h3 class="text-xs font-bold text-gray-500 border-b border-gray-100 pb-2 flex items-center justify-between gap-2">
                    <span>Ringkasan</span>
                    <span x-show="currencyCode !== 'IDR'" x-cloak class="text-[11px] font-semibold text-emerald-800 bg-emerald-50 border border-emerald-200 px-2 py-0.5 rounded">
                        Kurs: 1 <span x-text="currencyCode"></span> = Rp <span x-text="Number(exchangeRate || 1).toLocaleString('id-ID')"></span>
                    </span>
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
                        value="save_and_post"
                        :disabled="items.length === 0"
                        class="w-full py-2.5 px-4 bg-[#15803d] hover:bg-[#14532d] disabled:opacity-50 disabled:cursor-not-allowed text-white text-xs font-bold rounded-lg shadow-sm transition active:scale-[0.98] flex items-center justify-center gap-2"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                        </svg>
                        Simpan &amp; Terbitkan
                    </button>

                    <button
                        type="submit"
                        name="action"
                        value="save_draft"
                        :disabled="items.length === 0"
                        class="w-full py-2 px-4 border border-gray-200 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed text-gray-700 text-xs font-semibold rounded-lg transition active:scale-[0.98]"
                    >
                        Simpan Draf
                    </button>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection
