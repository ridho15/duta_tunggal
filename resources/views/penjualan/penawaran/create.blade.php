@extends('layouts.app')

@section('title', 'Buat Penawaran Harga Baru – ERP Duta Tunggal')

@section('content')
<div class="max-w-[1100px] mx-auto space-y-6">
    {{-- Header & Breadcrumbs --}}
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pb-4 border-b border-gray-200">
        <div>
            <nav class="flex items-center gap-2 text-xs font-medium text-gray-500 mb-1">
                <a href="{{ route('penjualan.quotations.index') }}" class="hover:text-[#15803d]">Penawaran Harga</a>
                <span class="text-gray-300">/</span>
                <span class="text-[#15803d] font-bold">Baru</span>
            </nav>
            <h1 class="text-xl font-semibold text-gray-900">Buat Penawaran Harga (Quotation)</h1>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('penjualan.quotations.index') }}"
               class="px-3.5 py-2 text-xs font-semibold text-gray-700 bg-white border border-gray-200 rounded-xl hover:bg-gray-50 transition shadow-sm">
                Batal
            </a>
        </div>
    </div>

    {{-- Error Alert --}}
    @if ($errors->any())
        <div class="p-4 bg-red-50 border border-red-200 rounded-2xl text-xs font-medium text-red-800 shadow-sm">
            <div class="font-bold mb-1 flex items-center gap-1.5">
                <svg class="w-4 h-4 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                Periksa isian berikut:
            </div>
            <ul class="list-disc list-inside space-y-0.5 text-red-700 ml-1">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('penjualan.quotations.store') }}" id="quotationForm" class="space-y-6">
        @csrf

        {{-- Section 1: Informasi Pelanggan & Cabang --}}
        <div class="bg-white border border-gray-100 rounded-2xl p-5 shadow-sm space-y-4">
            <div class="flex items-center gap-2 pb-3 border-b border-gray-100">
                <div class="w-2 h-2 rounded-full bg-[#15803d]"></div>
                <h2 class="text-sm font-bold text-gray-900 tracking-tight">1. Customer & Cabang</h2>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                {{-- Cabang --}}
                <div>
                    @if($canAccessAll)
                        <x-searchable-select
                            name="cabang_id"
                            label="Cabang Penjual"
                            :options="$cabangs->map(fn($cb) => [
                                'id' => $cb->id,
                                'label' => $cb->nama,
                                'subtext' => $cb->kode ?? '',
                                'badge' => $cb->kode ?? ''
                            ])"
                            :value="old('cabang_id', $selectedCabangId)"
                            placeholder="-- Pilih Cabang --"
                            :required="true"
                        />
                    @else
                        <label class="block text-xs font-bold text-gray-700 mb-1">
                            Cabang Penjual <span class="text-red-500">*</span>
                        </label>
                        <input type="hidden" name="cabang_id" value="{{ $selectedCabangId }}">
                        <input type="text" readonly
                               value="{{ $cabangs->firstWhere('id', $selectedCabangId)?->nama ?? 'Cabang Terpilih' }}"
                               class="w-full py-2 px-3 text-xs bg-gray-50 border border-gray-200 rounded-xl text-gray-700 font-semibold cursor-not-allowed">
                    @endif
                </div>

                {{-- Pelanggan --}}
                <div class="md:col-span-2" @change="if ($event.detail) handleCustomerChange($event.detail)">
                    <x-searchable-select
                        name="customer_id"
                        id="customer_id"
                        label="Customer"
                        :options="$customers"
                        :remote-url="route('penjualan.customers.search')"
                        :value="old('customer_id')"
                        placeholder="-- Pilih Customer --"
                        :required="true"
                    />
                    <p id="tipe2Badge" class="hidden text-[11px] font-semibold text-purple-700">Customer Tipe 2: diskon kategori produk terisi otomatis di kolom Diskon (bisa diubah).</p>
                    <p id="tipe3Badge" class="hidden text-[11px] font-semibold text-sky-700">Customer Tipe 3: diskon kategori produk terisi otomatis di kolom Diskon (bisa diubah).</p>
                </div>

                {{-- Nomor Penawaran --}}
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">
                        No. Penawaran
                    </label>
                    <input type="text" name="quotation_number" value="{{ old('quotation_number', $nextNumber) }}"
                           placeholder="Otomatis"
                           class="w-full py-2 px-3 text-xs bg-gray-50 border border-gray-200 rounded-xl text-gray-700 font-mono font-medium focus:bg-white focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                    
                </div>

                {{-- Tanggal Penawaran --}}
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">
                        Tanggal Penawaran <span class="text-red-500">*</span>
                    </label>
                    <input type="date" name="date" id="date" value="{{ old('date', now()->format('Y-m-d')) }}" required
                           class="w-full py-2 px-3 text-xs bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                </div>

                {{-- Masa Berlaku / Valid Until --}}
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">
                        Berlaku Sampai <span class="text-red-500">*</span>
                    </label>
                    <input type="date" name="valid_until" id="valid_until"
                           value="{{ old('valid_until', now()->addDays(30)->format('Y-m-d')) }}" required
                           class="w-full py-2 px-3 text-xs bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                    
                </div>
            </div>
        </div>

        {{-- Section 2: Parameter Finansial & Pengiriman --}}
        <div class="bg-white border border-gray-100 rounded-2xl p-5 shadow-sm space-y-4">
            <div class="flex items-center gap-2 pb-3 border-b border-gray-100">
                <div class="w-2 h-2 rounded-full bg-[#15803d]"></div>
                <h2 class="text-sm font-bold text-gray-900 tracking-tight">2. Pembayaran & Alamat Kirim</h2>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
                {{-- Mata Uang --}}
                <div @change="if ($event.detail) handleCurrencyChange($event.detail)">
                    <x-searchable-select
                        name="currency_id"
                        id="currency_id"
                        label="Mata Uang"
                        :options="$currencies->map(fn($curr) => [
                            'id' => $curr->id,
                            'label' => $curr->code . ' – ' . $curr->name,
                            'subtext' => 'Simbol: ' . ($curr->symbol ?? '') . ($curr->to_rupiah > 1 ? ' | Kurs: ' . number_format($curr->to_rupiah, 2, ',', '.') : ''),
                            'badge' => $curr->code
                        ])"
                        :value="old('currency_id', $defaultCurrencyId)"
                        placeholder="-- Pilih Mata Uang --"
                        :required="true"
                    />
                </div>

                {{-- Kurs --}}
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">
                        Kurs
                    </label>
                    <input type="number" step="any" name="exchange_rate" id="exchange_rate"
                           value="{{ old('exchange_rate', 1) }}"
                           class="w-full py-2 px-3 text-xs bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] text-right font-mono">
                </div>

                {{-- Tempo Pembayaran --}}
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">
                        Tempo Pembayaran (Hari)
                    </label>
                    <input type="number" name="tempo_pembayaran" id="tempo_pembayaran"
                           value="{{ old('tempo_pembayaran', 30) }}" min="0"
                           class="w-full py-2 px-3 text-xs bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] text-right font-mono">
                    <span class="text-[10px] text-gray-400 mt-0.5 block">0 = Cash / Tunai.</span>
                    <p id="tempoHint" class="text-xs font-semibold text-amber-800 mt-1" aria-live="polite" hidden></p>
                </div>

                {{-- Alamat Kirim --}}
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">
                        Alamat Kirim
                    </label>
                    <input type="text" name="shipped_to" id="shipped_to" value="{{ old('shipped_to') }}"
                           placeholder="Jl. Soekarno-Hatta No. 10, Bandung"
                           class="w-full py-2 px-3 text-xs bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                </div>

                {{-- Catatan Penawaran --}}
                <div class="md:col-span-4">
                    <label class="block text-xs font-bold text-gray-700 mb-1">
                        Catatan / Syarat Khusus
                    </label>
                    <textarea name="notes" rows="2"
                              placeholder="Harga belum termasuk biaya bongkar"
                              class="w-full py-2 px-3 text-xs bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">{{ old('notes') }}</textarea>
                </div>
            </div>
        </div>

        {{-- Section 3: Rincian Produk Penawaran --}}
        <div class="bg-white border border-gray-100 rounded-2xl p-5 shadow-sm space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pb-3 border-b border-gray-100">
                <div class="flex items-center gap-2">
                    <div class="w-2 h-2 rounded-full bg-[#15803d]"></div>
                    <h2 class="text-sm font-bold text-gray-900 tracking-tight">3. Barang & Harga</h2>
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="collapseAllRows()"
                            class="px-2.5 py-1.5 text-xs font-semibold text-gray-600 bg-gray-50 hover:bg-gray-100 rounded-xl border border-gray-200 transition">
                        Tutup Semua
                    </button>
                    <button type="button" onclick="expandAllRows()"
                            class="px-2.5 py-1.5 text-xs font-semibold text-gray-600 bg-gray-50 hover:bg-gray-100 rounded-xl border border-gray-200 transition">
                        Buka Semua
                    </button>
                    <button type="button" id="btnAddRow"
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-bold text-[#15803d] bg-[#f0fdf4] border border-[#86efac] rounded-xl hover:bg-[#dcfce7] transition shadow-sm">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                        <span>Tambah Baris</span>
                    </button>
                </div>
            </div>

            <!-- Quick-Add Search Bar (Non-terikat ke form item baris) -->
            <div class="relative bg-gradient-to-r from-emerald-50/70 to-teal-50/40 border border-emerald-200/80 rounded-2xl p-3.5 sm:p-4 transition shadow-xs" id="quickAddContainer">
                <div class="flex items-center justify-between gap-2 mb-2">
                    <label for="quickSearchInput" class="text-xs font-bold text-gray-800 flex items-center gap-1.5">
                        <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                        <span>Cari / Scan Produk</span>
                    </label>
                    <span id="quickAddFeedback" class="text-xs font-semibold text-[#15803d] transition-all duration-300 opacity-0 translate-x-1"></span>
                </div>

                <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-emerald-600">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                        </svg>
                    </div>
                    <input type="text"
                           id="quickSearchInput"
                           autocomplete="off"
                           placeholder="SKU, nama barang, atau barcode"
                           class="w-full pl-10 pr-28 py-2.5 text-xs font-medium text-gray-900 bg-white border border-emerald-300 rounded-xl focus:outline-none focus:ring-2 focus:ring-[#15803d]/30 focus:border-[#15803d] placeholder:text-gray-400 shadow-xs transition">
                    
                    <div class="absolute inset-y-0 right-0 pr-2.5 flex items-center gap-1.5">
                        <button type="button"
                                id="btnQuickAddClear"
                                onclick="clearQuickSearch()"
                                class="hidden px-2 py-1 text-[11px] font-semibold text-gray-500 hover:text-gray-800 hover:bg-gray-100 rounded-lg transition"
                                title="Bersihkan pencarian">
                            Bersihkan
                        </button>
                        <span class="hidden sm:inline-flex items-center gap-1 px-2 py-0.5 text-[10.5px] font-mono font-semibold text-emerald-800 bg-emerald-100/80 border border-emerald-200 rounded-md">
                            <svg class="w-3 h-3 text-emerald-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v1m6 11h2m-6 0h-2v4m0-11v3m0 0h.01M12 12h4.01M16 20h4M4 12h4m12 0h.01M5 8h2a1 1 0 001-1V5a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1zm12 0h2a1 1 0 001-1V5a1 1 0 00-1-1h-2a1 1 0 00-1 1v2a1 1 0 001 1zM5 20h2a1 1 0 001-1v-2a1 1 0 00-1-1H5a1 1 0 00-1 1v2a1 1 0 001 1z"/>
                            </svg>
                            Scanner
                        </span>
                    </div>
                </div>

                <!-- Dropdown List Hasil Pencarian (Floating) -->
                <div id="quickSearchResults"
                     class="hidden absolute left-3 right-3 sm:left-4 sm:right-4 top-full mt-1.5 max-h-72 overflow-y-auto bg-white border border-gray-200 rounded-2xl shadow-xl z-50 divide-y divide-gray-100">
                    <!-- Populated dynamically by JS -->
                </div>

                <div class="mt-2 text-[11px] text-gray-500 flex flex-wrap items-center justify-between gap-2 px-1">
                    <span>Enter menambah baris teratas, atau Qty +1 bila barang sudah ada.</span>
                    <span class="text-gray-400 font-mono text-[10px]">↑ ↓ Enter · Esc</span>
                </div>
            </div>

            <div id="itemsContainer" class="space-y-3">
                {{-- Repeater cards injected via JS --}}
            </div>

            {{-- Summary Calculation Box --}}
            <div class="flex flex-col md:flex-row justify-end pt-4 border-t border-gray-100">
                <div class="w-full md:w-80 bg-gray-50 rounded-2xl p-4 border border-gray-200 space-y-2 text-xs shadow-sm">
                    <div class="flex justify-between text-gray-600 font-medium">
                        <span>Subtotal Kotor:</span>
                        <span id="txtGrossSubtotal" class="font-semibold text-gray-900 font-mono">Rp 0</span>
                    </div>
                    <div class="flex justify-between text-gray-600 font-medium">
                        <span>Total Diskon:</span>
                        <span id="txtTotalDiscount" class="text-red-600 font-semibold font-mono">- Rp 0</span>
                    </div>
                    <div class="flex justify-between text-gray-600 font-medium">
                        <span>DPP Nilai Lain (11/12):</span>
                        <span id="txtDpp" class="font-semibold text-gray-900 font-mono">Rp 0</span>
                    </div>
                    <div class="flex justify-between text-gray-600 font-medium">
                        <span>Total PPN (12% × DPP):</span>
                        <span id="txtTotalTax" class="font-semibold text-gray-900 font-mono">Rp 0</span>
                    </div>
                    <div class="pt-2 border-t border-gray-200 flex justify-between text-sm font-black text-gray-900">
                        <span>Grand Total:</span>
                        <span id="txtGrandTotal" class="text-[#15803d] font-mono">Rp 0</span>
                    </div>
                </div>
            </div>
        </div>

        {{-- Section 4: Action Buttons --}}
        <div class="flex items-center justify-between p-4 bg-white border border-gray-100 rounded-2xl shadow-sm">
            <a href="{{ route('penjualan.quotations.index') }}"
               class="px-4 py-2 text-xs font-semibold text-gray-600 hover:text-gray-800">
                Batal
            </a>
            <div class="flex items-center gap-2.5">
                <button type="submit" name="action" value="draft"
                        class="px-4 py-2 text-xs font-bold text-gray-700 bg-white border border-gray-200 rounded-xl hover:bg-gray-50 transition shadow-sm">
                    Simpan sebagai Draft
                </button>
                <button type="submit" name="action" value="request_approve"
                        class="px-5 py-2 text-xs font-bold text-white bg-[#15803d] hover:bg-[#166534] rounded-xl transition shadow-sm flex items-center gap-1.5">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span>Simpan & Ajukan Persetujuan</span>
                </button>
            </div>
        </div>
    </form>
</div>

{{-- Product dataset in JSON for JavaScript --}}
<script>
    window.__itemSeq = window.__itemSeq || 0;
    // Katalog hanya berisi produk yang sudah dipakai di form; produk lain dicari lewat AJAX (±29 ribu SKU tidak dikirim ke halaman).
    const productsCatalog = @json($products);
    const productSearchUrl = @json(route('penjualan.so.products.search'));
    @include('penjualan.partials.tipe-harga-js')

    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }
    function rememberProducts(list) {
        list.forEach(p => {
            const i = productsCatalog.findIndex(x => x.id == p.id);
            if (i >= 0) productsCatalog[i] = p; else productsCatalog.push(p);
        });
    }
    function getProduct(id) {
        return id ? (productsCatalog.find(p => p.id == id) || null) : null;
    }
    function productLabel(p) {
        return p ? `${p.sku || '-'} – ${p.name}` : '';
    }
    async function fetchProducts(q) {
        const res = await fetch(`${productSearchUrl}?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } });
        if (!res.ok) throw new Error(`HTTP ${res.status}`);
        const data = await res.json();
        rememberProducts(data.products);
        return data.products;
    }

    // --- Pemilih produk per baris (pencarian AJAX) ---
    const rowSearchSeq = {};
    const rowSearchTimers = {};
    function hideRowResults(idx) {
        document.getElementById(`product_results_${idx}`)?.classList.add('hidden');
    }
    function renderRowResults(idx, html) {
        const box = document.getElementById(`product_results_${idx}`);
        if (!box) return;
        box.innerHTML = html;
        box.classList.remove('hidden');
    }
    function onRowProductInput(idx, value) {
        document.getElementById(`product_id_${idx}`).value = '';
        clearTimeout(rowSearchTimers[idx]);
        const q = value.trim();
        if (!q) { hideRowResults(idx); updateSummary(idx); return; }
        renderRowResults(idx, '<div class="p-3 text-xs text-gray-600">Mencari produk...</div>');
        const seq = (rowSearchSeq[idx] = (rowSearchSeq[idx] || 0) + 1);
        rowSearchTimers[idx] = setTimeout(async () => {
            try {
                const list = await fetchProducts(q);
                if (seq !== rowSearchSeq[idx]) return;
                if (!list.length) {
                    renderRowResults(idx, '<div class="p-3 text-xs text-gray-600">Tidak ada produk yang cocok. Coba SKU atau kata lain.</div>');
                    return;
                }
                renderRowResults(idx, list.map(p => `
                    <button type="button" role="option" onclick="pickRowProduct(${idx}, ${p.id})"
                            class="w-full min-h-[40px] px-3 py-2 flex items-center justify-between gap-3 text-left text-xs hover:bg-emerald-50 focus:bg-emerald-50 focus:outline-none">
                        <span class="min-w-0"><span class="font-mono font-bold text-emerald-800">[${esc(p.sku)}]</span> <span class="text-gray-900">${esc(p.name)}</span></span>
                        <span class="shrink-0 font-mono font-bold text-gray-800">Rp ${formatNumber(p.sell_price)}</span>
                    </button>`).join(''));
            } catch (e) {
                if (seq !== rowSearchSeq[idx]) return;
                renderRowResults(idx, '<div class="p-3 text-xs text-red-700">Gagal memuat produk. Ketik ulang untuk mencoba lagi.</div>');
            }
        }, 250);
    }
    function pickRowProduct(idx, productId) {
        document.getElementById(`product_id_${idx}`).value = productId;
        hideRowResults(idx);
        onProductChange(idx, true);
    }
    function onRowProductKeydown(e, idx) {
        const box = document.getElementById(`product_results_${idx}`);
        const options = box ? Array.from(box.querySelectorAll('[role="option"]')) : [];
        if (e.key === 'Enter') { e.preventDefault(); options[0]?.click(); }
        else if (e.key === 'Escape') { hideRowResults(idx); }
    }
    document.addEventListener('click', e => {
        document.querySelectorAll('[id^="product_results_"]:not(.hidden)').forEach(box => {
            if (!box.parentElement.contains(e.target)) hideRowResults(box.id.replace('product_results_', ''));
        });
    });
    let rowCounter = 0;

    function formatNumber(num) {
        return new Intl.NumberFormat('id-ID', { minimumFractionDigits: 0, maximumFractionDigits: 2 }).format(num || 0);
    }

    function toggleRow(idx) {
        const body = document.getElementById(`card_body_${idx}`);
        const chevron = document.getElementById(`chevron_${idx}`);
        if (!body) return;
        const isHidden = body.classList.contains('hidden');
        if (isHidden) {
            body.classList.remove('hidden');
            chevron?.classList.add('rotate-180');
        } else {
            body.classList.add('hidden');
            chevron?.classList.remove('rotate-180');
        }
    }

    function collapseAllRows() {
        document.querySelectorAll('[id^="card_body_"]').forEach(el => el.classList.add('hidden'));
        document.querySelectorAll('[id^="chevron_"]').forEach(el => el.classList.remove('rotate-180'));
    }

    function expandAllRows() {
        document.querySelectorAll('[id^="card_body_"]').forEach(el => el.classList.remove('hidden'));
        document.querySelectorAll('[id^="chevron_"]').forEach(el => el.classList.add('rotate-180'));
    }

    function handlePriceInput(idx, rawVal) {
        // Strip non-digits except comma/dot if needed
        const cleanDigits = String(rawVal).replace(/\D/g, '');
        const numVal = parseFloat(cleanDigits) || 0;
        document.getElementById(`unit_price_${idx}`).value = numVal;
        document.getElementById(`display_price_${idx}`).value = numVal > 0 ? formatNumber(numVal) : '';
        calculateRow(idx);
    }

    function renumberItemRows() {
        const rows = document.querySelectorAll('#itemsContainer > [id^="row_"]');
        rows.forEach((row, i) => {
            const visualNum = i + 1;
            const badge = row.querySelector('.item-badge-number');
            if (badge) {
                badge.innerText = visualNum;
            }
            const idx = row.id.replace('row_', '');
            updateSummary(idx, visualNum);
        });
    }

    function updateSummary(idx, visualNum = null) {
        const tr = document.getElementById(`row_${idx}`);
        if (!tr) return;

        if (visualNum === null) {
            const rows = Array.from(document.querySelectorAll('#itemsContainer > [id^="row_"]'));
            const foundIdx = rows.indexOf(tr);
            visualNum = foundIdx >= 0 ? foundIdx + 1 : parseInt(idx);
        }

        const product = getProduct(tr.querySelector('.product-select')?.value);
        const qty = parseFloat(tr.querySelector('.item-qty')?.value) || 0;
        const uom = document.getElementById(`uom_${idx}`)?.innerText || 'PCS';
        const subtotalText = document.getElementById(`badge_subtotal_${idx}`)?.innerText || 'Rp 0';

        const summaryEl = document.getElementById(`summary_${idx}`);
        if (summaryEl) {
            if (product) {
                const sku = product.sku ? `[${product.sku}] ` : '';
                const name = product.name;
                summaryEl.innerText = `#${visualNum} · ${sku}${name} · ${qty} ${uom} · ${subtotalText}`;
            } else {
                summaryEl.innerText = `Item #${visualNum} · Pilih produk`;
            }
        }
    }

    function addRow(data = {}, isOpen = true, atTop = true) {
        // Auto-collapse older rows when user explicitly clicks add row
        if (isOpen && rowCounter > 0) {
            collapseAllRows();
        }

        rowCounter++;
        const idx = rowCounter;
        const container = document.getElementById('itemsContainer');

        const card = document.createElement('div');
        card.className = 'border border-gray-200 bg-white rounded-2xl overflow-hidden shadow-xs hover:border-gray-300 transition-all';
        card.id = `row_${idx}`;

        const rawPrice = parseFloat(data.unit_price) || 0;

        card.innerHTML = `
            {{-- Header Accordion --}}
            <div class="flex items-center justify-between px-4 py-3 bg-gray-50/80 cursor-pointer select-none border-b border-gray-100 hover:bg-gray-100/60 transition" onclick="toggleRow(${idx})">
                <div class="flex items-center gap-3 min-w-0">
                    <span class="item-badge-number inline-flex items-center justify-center w-6 h-6 rounded-full bg-[#f0fdf4] text-[#15803d] font-bold text-[11px] border border-[#86efac] shrink-0">
                        1
                    </span>
                    <div class="truncate">
                        <span id="summary_${idx}" class="text-xs font-bold text-gray-800">
                            Item #1 · Pilih produk
                        </span>
                    </div>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <span id="badge_subtotal_${idx}" class="text-xs font-mono font-bold text-[#15803d] mr-1">
                        Rp 0
                    </span>
                    <button type="button" onclick="event.stopPropagation(); removeRow(${idx})" class="p-1.5 text-red-500 hover:text-red-700 hover:bg-red-50 rounded-lg transition" title="Hapus Baris">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                    </button>
                    <div id="chevron_${idx}" class="text-gray-400 transition-transform duration-200 ${isOpen ? 'rotate-180' : ''}">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                    </div>
                </div>
            </div>

            {{-- Body Form --}}
            <div id="card_body_${idx}" class="p-4 space-y-3 ${isOpen ? '' : 'hidden'}">
                <div class="grid grid-cols-1 md:grid-cols-12 gap-3">
                    {{-- Produk --}}
                    <div class="md:col-span-8">
                        <label class="block text-[11px] font-bold text-gray-700 mb-1">
                            Produk / Barang <span class="text-red-500">*</span>
                        </label>
                        <div class="relative">
                            <input type="hidden" name="items[${idx}][product_id]" id="product_id_${idx}" class="product-select" value="${data.product_id || ''}">
                            <input type="text" id="product_search_${idx}" autocomplete="off" placeholder="SKU atau nama produk"
                                   value="${esc(productLabel(getProduct(data.product_id)))}"
                                   oninput="onRowProductInput(${idx}, this.value)" onkeydown="onRowProductKeydown(event, ${idx})"
                                   class="w-full py-2 px-3 text-xs bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                            <div id="product_results_${idx}" role="listbox" class="hidden absolute left-0 right-0 top-full mt-1 max-h-60 overflow-y-auto bg-white border border-gray-200 rounded-xl shadow-lg z-40 divide-y divide-gray-100"></div>
                        </div>
                    </div>
                    {{-- Catatan / Spesifikasi --}}
                    <div class="md:col-span-4">
                        <label class="block text-[11px] font-bold text-gray-700 mb-1">
                            Catatan / Spesifikasi Khusus
                        </label>
                        <input type="text" name="items[${idx}][notes]" value="${esc(data.notes || '')}" placeholder="Garansi 1 tahun" class="w-full py-2 px-3 text-xs bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                    </div>
                </div>

                <div class="grid grid-cols-2 md:grid-cols-6 gap-3 pt-2 border-t border-gray-100">
                    {{-- Qty --}}
                    <div>
                        <label class="block text-[11px] font-bold text-gray-700 mb-1">
                            Qty <span class="text-red-500">*</span>
                        </label>
                        <input type="number" step="any" min="0.01" name="items[${idx}][quantity]" value="${data.quantity || 1}" required
                               class="w-full py-2 px-3 text-xs text-right bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] item-qty font-mono" oninput="calculateRow(${idx})">
                    </div>

                    {{-- Satuan --}}
                    <div>
                        <label class="block text-[11px] font-bold text-gray-700 mb-1">Satuan</label>
                        <div class="py-2 px-3 text-xs text-center font-bold text-gray-600 bg-gray-50 border border-gray-200 rounded-xl">
                            <span id="uom_${idx}">${esc(data.uom || 'PCS')}</span>
                        </div>
                    </div>

                    {{-- Harga Satuan (Masked Currency) --}}
                    <div class="col-span-2">
                        <label class="block text-[11px] font-bold text-gray-700 mb-1">
                            Harga Satuan <span class="text-red-500">*</span>
                        </label>
                        <div class="relative">
                            <span class="absolute inset-y-0 left-0 pl-3 flex items-center text-xs font-semibold text-gray-400 pointer-events-none">Rp</span>
                            <input type="text" id="display_price_${idx}" value="${rawPrice > 0 ? formatNumber(rawPrice) : ''}"
                                   class="w-full pl-9 pr-3 py-2 text-xs text-right font-mono font-semibold bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]"
                                   oninput="handlePriceInput(${idx}, this.value)" placeholder="0">
                            <input type="hidden" name="items[${idx}][unit_price]" id="unit_price_${idx}" value="${rawPrice}" class="item-price">
                        </div>
                    </div>

                    {{-- Diskon (%) --}}
                    <div>
                        <label class="block text-[11px] font-bold text-gray-700 mb-1">Diskon (%)</label>
                        <input type="number" step="any" min="0" max="100" name="items[${idx}][discount]" value="${data.discount || 0}"
                               class="w-full py-2 px-3 text-xs text-right bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] item-disc font-mono" oninput="calculateRow(${idx})">
                    </div>

                    {{-- PPN --}}
                    <div>
                        <label class="block text-[11px] font-bold text-gray-700 mb-1">Pajak (PPN)</label>
                        <select name="items[${idx}][tax_type]" class="w-full py-2 px-3 text-xs bg-white border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] item-tax-type" onchange="calculateRow(${idx})">
                            <option value="None" ${data.tax_type === 'None' ? 'selected' : ''}>0% (None)</option>
                            <option value="PPN Excluded" ${(data.tax_type === 'PPN Excluded' || data.tax_type === 'Eksklusif') ? 'selected' : ''}>11% Eksklusif</option>
                            <option value="PPN Included" ${(!data.tax_type || data.tax_type === 'PPN Included' || data.tax_type === 'Inklusif') ? 'selected' : ''}>11% Inklusif</option>
                        </select>
                        <input type="hidden" name="items[${idx}][tax]" value="11" class="item-tax-rate">
                    </div>
                </div>
            </div>
        `;

        // Urutan input dicatat; baris baru tampil di atas, tapi disimpan sesuai urutan input (24 Des 2026).
        card.dataset.seq = String(++window.__itemSeq);
        if (atTop && container.firstChild) {
            container.prepend(card);
        } else {
            container.appendChild(card);
        }

        if (data.product_id) {
            onProductChange(idx, false);
        }
        renumberItemRows();
        calculateRow(idx);
    }

    function removeRow(idx) {
        const row = document.getElementById(`row_${idx}`);
        if (row) {
            row.remove();
            renumberItemRows();
            calculateAll();
        }
    }

    function onProductChange(idx, resetPrice = true) {
        const tr = document.getElementById(`row_${idx}`);
        if (!tr) return;
        const product = getProduct(tr.querySelector('.product-select')?.value);
        const searchInput = document.getElementById(`product_search_${idx}`);
        if (searchInput && product) searchInput.value = productLabel(product);
        const uomSpan = document.getElementById(`uom_${idx}`);
        const priceHidden = document.getElementById(`unit_price_${idx}`);
        const priceDisplay = document.getElementById(`display_price_${idx}`);

        if (product) {
            uomSpan.innerText = product.uom || 'PCS';
            if (resetPrice && product.sell_price !== undefined) {
                const p = parseFloat(product.sell_price) || 0;
                priceHidden.value = p;
                priceDisplay.value = p > 0 ? formatNumber(p) : '';
                const discInput = tr.querySelector(`[name="items[${idx}][discount]"]`);
                if (discInput && !(parseFloat(discInput.value) > 0) && tipeHargaDiscount(product) > 0) {
                    discInput.value = tipeHargaDiscount(product);
                }
            }
        } else {
            uomSpan.innerText = 'PCS';
            if (resetPrice) {
                priceHidden.value = 0;
                priceDisplay.value = '';
            }
        }

        calculateRow(idx);
    }

    function calculateRow(idx) {
        const tr = document.getElementById(`row_${idx}`);
        if (!tr) return;

        const qty = parseFloat(tr.querySelector('.item-qty')?.value) || 0;
        const price = parseFloat(document.getElementById(`unit_price_${idx}`)?.value) || 0;
        const disc = parseFloat(tr.querySelector('.item-disc')?.value) || 0;
        const taxType = tr.querySelector('.item-tax-type')?.value;

        const gross = qty * price;
        const discAmount = gross * (disc / 100);
        const netBeforeTax = gross - discAmount;

        let rowTotal = netBeforeTax;
        if (taxType === 'PPN Excluded' || taxType === 'Eksklusif') {
            rowTotal = netBeforeTax + (netBeforeTax * 0.11);
        } else if (taxType === 'PPN Included' || taxType === 'Inklusif') {
            rowTotal = netBeforeTax; // PPN sudah tercakup di dalam harga
        }

        const formattedSubtotal = 'Rp ' + formatNumber(rowTotal);
        const badgeSubtotal = document.getElementById(`badge_subtotal_${idx}`);
        if (badgeSubtotal) badgeSubtotal.innerText = formattedSubtotal;

        updateSummary(idx);
        calculateAll();
    }

    function calculateAll() {
        let totalGross = 0;
        let totalDiscount = 0;
        let totalDpp = 0;
        let totalTax = 0;
        let grandTotal = 0;

        const rows = document.querySelectorAll('#itemsContainer [id^="row_"]');
        rows.forEach(tr => {
            const qty = parseFloat(tr.querySelector('.item-qty')?.value) || 0;
            const price = parseFloat(tr.querySelector('.item-price')?.value) || 0;
            const disc = parseFloat(tr.querySelector('.item-disc')?.value) || 0;
            const taxType = tr.querySelector('.item-tax-type')?.value;

            const gross = qty * price;
            const discAmount = gross * (disc / 100);
            const net = gross - discAmount;

            totalGross += gross;
            totalDiscount += discAmount;

            if (taxType === 'PPN Excluded' || taxType === 'Eksklusif') {
                const tax = net * 0.11;
                totalDpp += net * 11 / 12;   // DPP Nilai Lain = 11/12 × harga jual (PMK 131/2024)
                totalTax += tax;
                grandTotal += (net + tax);
            } else if (taxType === 'PPN Included' || taxType === 'Inklusif') {
                const dpp = net / 1.11;      // harga jual sebelum PPN
                const tax = net - dpp;
                totalDpp += dpp * 11 / 12;   // DPP Nilai Lain = 11/12 × harga jual
                totalTax += tax;
                grandTotal += net;
            } else {
                totalDpp += net;
                grandTotal += net;
            }
        });

        document.getElementById('txtGrossSubtotal').innerText = 'Rp ' + formatNumber(totalGross);
        document.getElementById('txtTotalDiscount').innerText = '- Rp ' + formatNumber(totalDiscount);
        document.getElementById('txtDpp').innerText = 'Rp ' + formatNumber(totalDpp);
        document.getElementById('txtTotalTax').innerText = 'Rp ' + formatNumber(totalTax);
        document.getElementById('txtGrandTotal').innerText = 'Rp ' + formatNumber(grandTotal);
    }

    // Cache data customer: hanya yang terpilih dari server; sisanya diisi saat dipilih dari hasil pencarian AJAX.
    const customersData = @json(\App\Support\CustomerPicker::dataMap($customers));

    const currenciesData = {
        @foreach($currencies as $curr)
            "{{ $curr->id }}": {
                rate: {{ (float)($curr->to_rupiah ?? 1) }},
                code: "{{ $curr->code }}"
            },
        @endforeach
    };

    // Tempo berbeda dari Master Customer perlu approval, seperti harga di bawah batas (Ko Handy 29 Des 2026).
    let masterTempo = null;
    function showTempoHint() {
        const hint = document.getElementById('tempoHint');
        const input = document.getElementById('tempo_pembayaran');
        const differs = masterTempo !== null && input.value !== '' && Number(input.value) !== masterTempo;
        hint.hidden = !differs;
        hint.innerText = differs ? `Berbeda dari Master Customer (${masterTempo} hari), perlu approval.` : '';
    }
    document.getElementById('tempo_pembayaran').addEventListener('input', showTempoHint);
    document.addEventListener('DOMContentLoaded', function () {
        const c = customersData[document.getElementById('customer_id')?.value];
        if (c) {
            masterTempo = c.tempo || {{ \App\Services\SalesOrderService::DEFAULT_TEMPO_PEMBAYARAN }};
            showTempoHint();
        }
    });

    function handleCustomerChange(custId) {
        const c = customersData[custId];
        if (c) {
            masterTempo = c.tempo || {{ \App\Services\SalesOrderService::DEFAULT_TEMPO_PEMBAYARAN }};
            const shippedTo = document.getElementById('shipped_to');
            if (shippedTo && !shippedTo.value && c.address) {
                shippedTo.value = c.address;
            }
            const tempoEl = document.getElementById('tempo_pembayaran');
            if (tempoEl) {
                tempoEl.value = masterTempo;
                showTempoHint();
            }
        }
    }

    function handleCurrencyChange(currId) {
        const curr = currenciesData[currId];
        if (curr) {
            const rateInput = document.getElementById('exchange_rate');
            if (rateInput) {
                rateInput.value = curr.rate || 1;
            }
        }
    }

    document.getElementById('customer_id')?.closest('[x-data]')?.addEventListener('option-selected', function (e) {
        customersData[e.detail.id] = e.detail.data;
    });

    document.getElementById('customer_id')?.addEventListener('change', function() {
        handleCustomerChange(this.value);
    });

    // --- QUICK-ADD SEARCH PRODUCT ENGINE ---
    let quickHighlightedIndex = -1;
    let currentFilteredProducts = [];

    const quickSearchInput = document.getElementById('quickSearchInput');
    const quickSearchResults = document.getElementById('quickSearchResults');
    const btnQuickAddClear = document.getElementById('btnQuickAddClear');
    const quickAddFeedback = document.getElementById('quickAddFeedback');
    const quickAddContainer = document.getElementById('quickAddContainer');

    function showQuickFeedback(message, isSuccess = true) {
        if (!quickAddFeedback) return;
        quickAddFeedback.innerText = message;
        quickAddFeedback.className = `text-xs font-semibold ${isSuccess ? 'text-[#15803d]' : 'text-amber-700'} transition-all duration-300 opacity-100 translate-x-0`;
        clearTimeout(quickAddFeedback._timeout);
        quickAddFeedback._timeout = setTimeout(() => {
            quickAddFeedback.className = 'text-xs font-semibold text-[#15803d] transition-all duration-300 opacity-0 translate-x-1';
        }, 3000);
    }

    function clearQuickSearch() {
        if (!quickSearchInput) return;
        quickSearchInput.value = '';
        if (quickSearchResults) {
            quickSearchResults.innerHTML = '';
            quickSearchResults.classList.add('hidden');
        }
        if (btnQuickAddClear) btnQuickAddClear.classList.add('hidden');
        currentFilteredProducts = [];
        quickHighlightedIndex = -1;
        quickSearchInput.focus();
    }

    function renderQuickSearchResults(matches) {
        currentFilteredProducts = matches;
        quickHighlightedIndex = matches.length > 0 ? 0 : -1;

        if (!quickSearchResults) return;
        if (matches.length === 0) {
            quickSearchResults.innerHTML = `
                <div class="p-4 text-center text-xs text-gray-500">
                    Tidak ditemukan produk yang cocok dengan pencarian Anda.
                </div>
            `;
            quickSearchResults.classList.remove('hidden');
            return;
        }

        let html = '';
        matches.slice(0, 25).forEach((p, index) => {
            const isHighlighted = index === quickHighlightedIndex;
            html += `
                <div class="px-4 py-2.5 cursor-pointer flex items-center justify-between gap-3 text-xs transition ${isHighlighted ? 'bg-emerald-50/90 text-emerald-950 font-semibold' : 'hover:bg-gray-50 text-gray-800'}"
                     id="quick-item-${index}"
                     onclick="selectQuickProduct(${p.id})">
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-2">
                            <span class="font-mono font-bold text-emerald-700 shrink-0">[${esc(p.sku)}]</span>
                            <span class="truncate font-medium text-gray-900">${esc(p.name)}</span>
                        </div>
                    </div>
                    <div class="flex items-center gap-3 shrink-0">
                        <span class="px-2 py-0.5 rounded text-[10.5px] font-bold bg-gray-100 text-gray-700 border border-gray-200">${esc(p.uom || 'PCS')}</span>
                        <span class="font-mono font-bold text-[#15803d]">Rp ${formatNumber(p.sell_price)}</span>
                    </div>
                </div>
            `;
        });

        quickSearchResults.innerHTML = html;
        quickSearchResults.classList.remove('hidden');
    }

    function highlightQuickItem(index) {
        if (!quickSearchResults || currentFilteredProducts.length === 0) return;
        const total = Math.min(currentFilteredProducts.length, 25);
        if (index < 0) index = total - 1;
        if (index >= total) index = 0;
        quickHighlightedIndex = index;

        for (let i = 0; i < total; i++) {
            const el = document.getElementById(`quick-item-${i}`);
            if (el) {
                if (i === quickHighlightedIndex) {
                    el.className = 'px-4 py-2.5 cursor-pointer flex items-center justify-between gap-3 text-xs transition bg-emerald-50/90 text-emerald-950 font-semibold';
                    el.scrollIntoView({ block: 'nearest' });
                } else {
                    el.className = 'px-4 py-2.5 cursor-pointer flex items-center justify-between gap-3 text-xs transition hover:bg-gray-50 text-gray-800';
                }
            }
        }
    }

    function flashRowHighlight(idx) {
        const row = document.getElementById(`row_${idx}`);
        if (!row) return;
        row.scrollIntoView({ behavior: 'smooth', block: 'center' });
        row.classList.add('ring-2', 'ring-emerald-500', 'bg-emerald-50/60');
        setTimeout(() => {
            row.classList.remove('ring-2', 'ring-emerald-500', 'bg-emerald-50/60');
        }, 1200);
    }

    function selectQuickProduct(productId) {
        const product = productsCatalog.find(p => p.id == productId);
        if (!product) return;

        const container = document.getElementById('itemsContainer');
        const rows = document.querySelectorAll('#itemsContainer > [id^="row_"]');
        let targetRowIdx = null;
        let targetRowEl = null;
        let isExistingProduct = false;
        let emptyRowIdx = null;
        let emptyRowEl = null;

        rows.forEach(row => {
            const idx = row.id.replace('row_', '');
            const sel = row.querySelector('.product-select');
            if (sel) {
                if (sel.value == product.id) {
                    targetRowIdx = idx;
                    targetRowEl = row;
                    isExistingProduct = true;
                } else if (!sel.value && emptyRowIdx === null) {
                    emptyRowIdx = idx;
                    emptyRowEl = row;
                }
            }
        });

        if (isExistingProduct && targetRowIdx !== null) {
            // Produk sudah ada -> Naikkan kuantitas +1
            const qtyInput = targetRowEl.querySelector('.item-qty');
            if (qtyInput) {
                const curQty = parseFloat(qtyInput.value) || 0;
                const newQty = curQty + 1;
                qtyInput.value = newQty;
            }

            // PINDAHKAN KARTU KE PALING ATAS
            collapseAllRows();
            container.prepend(targetRowEl);
            const body = document.getElementById(`card_body_${targetRowIdx}`);
            const chevron = document.getElementById(`chevron_${targetRowIdx}`);
            body?.classList.remove('hidden');
            chevron?.classList.add('rotate-180');

            renumberItemRows();
            calculateRow(targetRowIdx);
            flashRowHighlight(targetRowIdx);
            const uom = document.getElementById(`uom_${targetRowIdx}`)?.innerText || product.uom;
            const finalQty = qtyInput ? qtyInput.value : 1;
            showQuickFeedback(`+1 ${product.sku} (Dipindahkan ke posisi #1 · Total: ${finalQty} ${uom})`, true);

        } else if (emptyRowIdx !== null) {
            // Ada baris kosong bawaan -> Isi dan letakkan di posisi teratas
            collapseAllRows();
            container.prepend(emptyRowEl);
            const body = document.getElementById(`card_body_${emptyRowIdx}`);
            const chevron = document.getElementById(`chevron_${emptyRowIdx}`);
            body?.classList.remove('hidden');
            chevron?.classList.add('rotate-180');

            const sel = emptyRowEl.querySelector('.product-select');
            if (sel) {
                sel.value = product.id;
                onProductChange(emptyRowIdx, true);
            }
            renumberItemRows();
            flashRowHighlight(emptyRowIdx);
            showQuickFeedback(`Item [${product.sku}] ditambahkan (#1)`, true);

        } else {
            // Tambahkan baris baru di posisi paling atas (atTop = true)
            addRow({
                product_id: product.id,
                quantity: 1,
                unit_price: product.sell_price,
                uom: product.uom
            }, true, true);

            renumberItemRows();
            const newIdx = rowCounter;
            flashRowHighlight(newIdx);
            showQuickFeedback(`Item [${product.sku}] ditambahkan (#1)`, true);
        }

        clearQuickSearch();
    }

    // Pencarian cepat lewat AJAX (debounce 250 ms; hasil usang diabaikan). Enter = cocokkan SKU persis (pemindai barcode).
    let quickSearchSeq = 0;
    let quickSearchTimer = null;
    if (quickSearchInput) {
        quickSearchInput.addEventListener('input', function () {
            const query = this.value.trim();
            if (btnQuickAddClear) {
                btnQuickAddClear.classList.toggle('hidden', query.length === 0);
            }
            clearTimeout(quickSearchTimer);
            const seq = ++quickSearchSeq;
            if (!query) {
                if (quickSearchResults) quickSearchResults.classList.add('hidden');
                currentFilteredProducts = [];
                quickHighlightedIndex = -1;
                return;
            }
            quickSearchTimer = setTimeout(async () => {
                try {
                    const matches = await fetchProducts(query);
                    if (seq === quickSearchSeq) renderQuickSearchResults(matches);
                } catch (e) {
                    if (seq === quickSearchSeq) renderQuickSearchResults([]);
                }
            }, 250);
        });

        quickSearchInput.addEventListener('keydown', async function (e) {
            const query = this.value.trim().toLowerCase();

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                highlightQuickItem(quickHighlightedIndex + 1);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                highlightQuickItem(quickHighlightedIndex - 1);
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (!query) return;
                if (quickHighlightedIndex >= 0 && currentFilteredProducts[quickHighlightedIndex]) {
                    selectQuickProduct(currentFilteredProducts[quickHighlightedIndex].id);
                    return;
                }
                clearTimeout(quickSearchTimer);
                const seq = ++quickSearchSeq;
                try {
                    const fresh = await fetchProducts(query);
                    if (seq !== quickSearchSeq) return;
                    currentFilteredProducts = fresh;
                    const exactSku = fresh.find(p => (p.sku || '').toLowerCase() === query);
                    if (exactSku) { selectQuickProduct(exactSku.id); return; }
                    if (fresh.length > 0) { selectQuickProduct(fresh[0].id); return; }
                    renderQuickSearchResults([]);
                } catch (err) {
                    renderQuickSearchResults([]);
                }
            } else if (e.key === 'Escape') {
                e.preventDefault();
                clearQuickSearch();
            }
        });
    }

    document.addEventListener('click', function (e) {
        if (quickAddContainer && !quickAddContainer.contains(e.target)) {
            if (quickSearchResults) quickSearchResults.classList.add('hidden');
        }
    });

    document.getElementById('btnAddRow').addEventListener('click', () => addRow({}, true, true));

    // Initialize with old items or 1 default row on load
    document.addEventListener('DOMContentLoaded', () => {
        @if(old('items'))
            const oldItems = @json(old('items'));
            const itemsList = Object.values(oldItems);
            itemsList.forEach((item, index) => {
                addRow(item, index === itemsList.length - 1, false);
            });
        @else
            addRow({}, true, false);
        @endif
        renumberItemRows();
    });

    // Barang disimpan sesuai urutan input (a, b, c ...), bukan urutan tampil (baris terbaru di atas),
    // supaya SO, DO, Surat Jalan dan Invoice tercetak dengan urutan yang sama seperti saat diinput.
    document.getElementById('quotationForm').addEventListener('submit', (e) => {
        if (e.defaultPrevented) return;
        const box = document.getElementById('itemsContainer');
        [...box.children].filter((el) => el.dataset.seq)
            .sort((a, b) => Number(a.dataset.seq) - Number(b.dataset.seq))
            .forEach((el) => box.appendChild(el));
    });
</script>
@endsection
