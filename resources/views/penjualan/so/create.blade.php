@extends('layouts.app')

@section('title', 'Buat Pesanan Penjualan – ERP Duta Tunggal')

@section('content')
@php $editSaleOrder = $editSaleOrder ?? null; @endphp
<div class="max-w-[1080px] mx-auto w-full flex flex-col gap-5">
    <!-- Header Page -->
    <div class="pb-5 border-b border-gray-200">
        <div class="flex items-center gap-2 text-xs sm:text-sm text-gray-500 mb-1">
            <a href="{{ route('penjualan.so.index') }}" class="hover:text-[#15803d] transition-colors">Pesanan Penjualan</a>
            <span class="text-gray-300">/</span>
            <span class="font-semibold text-gray-800">{{ $editSaleOrder ? 'Ubah '.$editSaleOrder->so_number : 'Buat baru' }}</span>
        </div>
        <h1 class="text-xl font-semibold text-gray-900">{{ $editSaleOrder ? 'Ubah Pesanan Penjualan' : 'Buat Pesanan Penjualan' }}</h1>
        @if($editSaleOrder)<div class="text-sm text-gray-500 mt-1 font-mono">{{ $editSaleOrder->so_number }}</div>@endif
        @if($editSaleOrder)<x-ui.created-at variant="line" class="mt-0.5" :model="$editSaleOrder" />@endif
    </div>

    @if($errors->any())
        <div class="bg-red-50 border border-red-200 rounded-xl p-4 text-sm text-red-800">
            <div class="font-bold mb-1">Periksa isian berikut:</div>
            <ul class="list-disc list-inside space-y-1">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ $editSaleOrder ? route('penjualan.so.update', $editSaleOrder) : route('penjualan.so.store') }}" id="soForm" class="flex flex-wrap lg:flex-nowrap gap-5 items-start">
        @csrf
        @if($editSaleOrder) @method('PUT') @endif
        <input type="hidden" name="action" id="formAction" value="request_approve">
        @unless($editSaleOrder)
            <input type="hidden" name="submit_token" value="{{ old('submit_token', (string) \Illuminate\Support\Str::uuid()) }}">
        @endunless

        <!-- Kolom Kiri: Form Input -->
        <div class="w-full lg:flex-1 flex flex-col gap-4 min-w-0">

            @if($editSaleOrder)
                <div class="rounded-2xl border border-sky-300 bg-sky-50 p-4 text-xs text-sky-900">
                    <span class="font-bold">Mengubah SO draft {{ $editSaleOrder->so_number }}.</span> Perubahan menimpa isi SO ini (bukan membuat SO baru).
                </div>
            @elseif(!empty($copyFrom))
                <div class="rounded-2xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-900">
                    <span class="font-bold">Disalin dari SO {{ $copyFrom->so_number }}</span> ({{ \App\Models\SaleOrder::statusLabel($copyFrom->status) }}). Periksa dan perbaiki isinya, lalu simpan sebagai SO baru.
                </div>
            @endif

            <!-- Section 1: Customer -->
            <section class="bg-white border border-gray-100 rounded-2xl p-5 sm:p-6 flex flex-col gap-4 shadow-sm">
                <div class="flex items-center gap-3 pb-3.5 border-b border-gray-100">
                    <span class="w-7 h-7 rounded-lg bg-emerald-50 text-[#15803d] border border-[#15803d]/20 inline-flex items-center justify-center font-extrabold text-sm">1</span>
                    <h2 class="m-0 text-base font-bold text-gray-900">Customer & Pengiriman</h2>
                </div>

                @if(isset($quotations) && $quotations->isNotEmpty())
                    <div class="flex flex-col gap-1.5 pb-2 border-b border-gray-100"
                         @change="if ($event.detail !== undefined && String($event.detail) !== String(@js($selectedQuotationId ?? ''))) window.location = @js(route('penjualan.so.create')) + ($event.detail ? '?quotation_id=' + encodeURIComponent($event.detail) : '')">
                        <x-searchable-select
                            name="quotation_id"
                            id="quotationSelect"
                            label="Dari Penawaran (opsional)"
                            :options="$quotations->map(fn($qo) => [
                                'id' => $qo->id,
                                'label' => $qo->quotation_number . ' – ' . ($qo->customer->name ?? '-'),
                                'subtext' => 'Total: Rp ' . number_format($qo->total_amount, 0, ',', '.'),
                                'badge' => 'Penawaran'
                            ])"
                            :value="old('quotation_id', $selectedQuotationId ?? null)"
                            placeholder="Tanpa penawaran"
                            :required="false"
                        />
                        @if($selectedQuotation)
                            <p class="text-[11px] text-emerald-800 font-semibold">Diisi dari penawaran {{ $selectedQuotation->quotation_number }}.</p>
                        @endif
                    </div>
                @else
                    <input type="hidden" name="quotation_id" value="{{ old('quotation_id', $selectedQuotationId ?? '') }}">
                @endif

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div class="flex flex-col gap-1.5" @change="if ($event.detail !== undefined) handleCustomerSelectChange($event.detail)">
                        <x-searchable-select
                            name="customer_id"
                            id="customerSelect"
                            label="Customer"
                            :options="$customers"
                            :remote-url="route('penjualan.customers.search')"
                            :value="old('customer_id', ($selectedQuotation->customer_id ?? $copyFrom?->customer_id) ?? null)"
                            placeholder="-- Pilih Customer --"
                            :required="true"
                        />
                        <p id="tipe2Badge" class="hidden text-[11px] font-semibold text-purple-700">Customer Tipe 2: diskon kategori produk terisi otomatis di kolom Diskon (bisa diubah).</p>
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <x-searchable-select
                            name="cabang_id"
                            label="Cabang"
                            :options="$cabangs->map(fn($cb) => [
                                'id' => $cb->id,
                                'label' => $cb->nama,
                                'subtext' => $cb->kode ?? '',
                                'badge' => $cb->kode ?? ''
                            ])"
                            :value="old('cabang_id', $selectedQuotation?->cabang_id ?? $copyFrom?->cabang_id ?? $user?->cabang_id)"
                            placeholder="-- Pilih Cabang --"
                            :required="true"
                        />
                    </div>
                </div>

                <!-- Info Limit Kredit Customer -->
                <div class="grid grid-cols-3 gap-2.5 pt-1" id="creditSummaryCard">
                    <div class="border border-dashed border-gray-300 rounded-xl p-3 bg-gray-50/50">
                        <div class="text-[11px] text-gray-500">Limit kredit</div>
                        <div class="font-bold text-sm text-gray-800 mt-0.5" id="valKreditLimit">Rp 0</div>
                    </div>
                    <div class="border border-dashed border-gray-300 rounded-xl p-3 bg-gray-50/50">
                        <div class="text-[11px] text-gray-500">Saldo Titip / Terpakai</div>
                        <div class="font-bold text-sm text-gray-800 mt-0.5" id="valDepositBalance">Rp 0</div>
                    </div>
                    <div class="border border-[#15803d]/30 bg-emerald-50/60 rounded-xl p-3" id="boxSisaLimit">
                        <div class="text-[11px] text-[#15803d] font-semibold">Tipe Pembayaran</div>
                        <div class="font-bold text-sm text-[#15803d] mt-0.5" id="valTipePembayaran">-</div>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3.5 pt-2 border-t border-gray-100">
                    <div class="flex flex-col gap-1.5">
                        <label class="text-xs font-semibold text-gray-700">Tanggal Order <span class="text-red-500">*</span></label>
                        <input type="date" name="order_date" value="{{ old('order_date', now()->format('Y-m-d')) }}" required class="border border-gray-300 rounded-xl px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label class="text-xs font-semibold text-gray-700">Estimasi Kirim</label>
                        <input type="date" name="delivery_date" value="{{ old('delivery_date', now()->addDays(7)->format('Y-m-d')) }}" class="border border-gray-300 rounded-xl px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <label class="text-xs font-semibold text-gray-700">Tipe Pengiriman <span class="text-red-500">*</span></label>
                        <select name="tipe_pengiriman" class="border border-gray-300 rounded-xl px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] bg-white">
                            <option value="Kirim Langsung" {{ old('tipe_pengiriman', $copyFrom?->tipe_pengiriman) === 'Kirim Langsung' ? 'selected' : '' }}>Kirim Langsung</option>
                            <option value="Ambil Sendiri" {{ old('tipe_pengiriman', $copyFrom?->tipe_pengiriman) === 'Ambil Sendiri' ? 'selected' : '' }}>Ambil Sendiri</option>
                        </select>
                    </div>
                </div>

                {{-- Tujuan Pengiriman & Alamat Proyek (Ship-To) --}}
                <div class="pt-3 border-t border-gray-100 flex flex-col gap-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <label class="text-xs font-bold text-gray-800 flex items-center gap-1.5">
                            <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                            Alamat Kirim
                        </label>
                        <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                            <input type="checkbox" id="sameAsCustomer" name="same_as_customer" value="1"
                                   {{ old('same_as_customer', (old('shipping_recipient_name', ($selectedQuotation->shipping_recipient_name ?? $copyFrom?->shipping_recipient_name) ?? '') || old('shipped_to', ($selectedQuotation->shipped_to ?? $copyFrom?->shipped_to) ?? '')) ? '0' : '1') === '1' ? 'checked' : '' }}
                                   class="rounded border-gray-300 text-[#15803d] focus:ring-[#15803d] w-4 h-4 cursor-pointer">
                            <span class="text-xs font-semibold text-gray-700">Sama dengan alamat kantor pembeli</span>
                        </label>
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <label for="customerPoNumber" class="text-xs font-semibold text-gray-700">No. PO Customer <span class="font-normal text-gray-600">(opsional)</span></label>
                        <input type="text" name="customer_po_number" id="customerPoNumber" maxlength="100"
                               value="{{ old('customer_po_number', $editSaleOrder?->customer_po_number ?? '') }}"
                               placeholder="PO/CTM/XI/2026/118"
                               class="border border-gray-300 rounded-xl px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                        @error('customer_po_number')<span class="text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5" id="recipientContactFields">
                        <div class="flex flex-col gap-1.5">
                            <label class="text-xs font-semibold text-gray-700">Nama Penerima / Nama Proyek</label>
                            <input type="text" name="shipping_recipient_name" id="shippingRecipientName"
                                   value="{{ old('shipping_recipient_name', ($selectedQuotation->shipping_recipient_name ?? $copyFrom?->shipping_recipient_name) ?? '') }}"
                                   placeholder="Proyek RSUD Hasan Sadikin"
                                   class="border border-gray-300 rounded-xl px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label class="text-xs font-semibold text-gray-700">PIC Proyek & No. Telepon</label>
                            <input type="text" name="shipping_recipient_phone" id="shippingRecipientPhone"
                                   value="{{ old('shipping_recipient_phone', ($selectedQuotation->shipping_recipient_phone ?? $copyFrom?->shipping_recipient_phone) ?? '') }}"
                                   placeholder="Bpk. Hendra (0812-3456-7890)"
                                   class="border border-gray-300 rounded-xl px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                        </div>
                    </div>

                    <div class="flex flex-col gap-1.5">
                        <label class="text-xs font-semibold text-gray-700">Alamat Pengiriman</label>
                        <input type="text" name="shipped_to" id="shippedToInput"
                               value="{{ old('shipped_to', ($selectedQuotation->shipped_to ?? $copyFrom?->shipped_to) ?? '') }}"
                               placeholder="Jl. Soekarno-Hatta No. 10, Bandung"
                               class="border border-gray-300 rounded-xl px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">
                    </div>
                </div>
            </section>

            <!-- Section 2: Barang -->
            <section class="bg-white border border-gray-100 rounded-2xl p-5 sm:p-6 flex flex-col gap-4 shadow-sm">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pb-3.5 border-b border-gray-100">
                    <div class="flex items-center gap-3">
                        <span class="w-7 h-7 rounded-lg bg-emerald-50 text-[#15803d] border border-[#15803d]/20 inline-flex items-center justify-center font-extrabold text-sm">2</span>
                        <h2 class="m-0 text-base font-bold text-gray-900">Barang</h2>
                        <span class="text-xs text-gray-500" id="itemCountLabel">0 item</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <button type="button" onclick="collapseAllSoItems()"
                                class="px-2.5 py-1.5 text-xs font-semibold text-gray-600 bg-gray-50 hover:bg-gray-100 rounded-xl border border-gray-200 transition">
                            Tutup Semua
                        </button>
                        <button type="button" onclick="expandAllSoItems()"
                                class="px-2.5 py-1.5 text-xs font-semibold text-gray-600 bg-gray-50 hover:bg-gray-100 rounded-xl border border-gray-200 transition">
                            Buka Semua
                        </button>
                        <button type="button" id="addItemBtn"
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
                        <span>Enter menambah baris, atau Qty +1 bila barang sudah ada.</span>
                        <span class="text-gray-400 font-mono text-[10px]">↑ ↓ Enter · Esc</span>
                    </div>
                </div>

                <!-- Container Baris Barang -->
                <div id="itemsContainer" class="flex flex-col gap-3">
                    <!-- Dynamic Rows Rendered by JS -->
                </div>

                <!-- Catatan Tambahan (ongkir diinput di Sales Invoice, bukan di SO — Ko Handy 29 Nov 2026) -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5 pt-3 border-t border-gray-100">
                    <div class="flex flex-col gap-1.5">
                        <x-searchable-select
                            name="currency_id"
                            label="Mata Uang"
                            :options="$currencies->map(fn($curr) => [
                                'id' => $curr->id,
                                'label' => $curr->code . ' - ' . $curr->name,
                                'badge' => $curr->code
                            ])"
                            :value="old('currency_id', $defaultCurrencyId)"
                            placeholder="-- Pilih Mata Uang --"
                        />
                    </div>
                    <div class="flex flex-col gap-1.5 sm:col-span-2">
                        <label for="taxTypeSelect" class="text-xs font-semibold text-gray-700">Tipe Pajak <span class="text-red-500">*</span></label>
                        <select name="tax_type" id="taxTypeSelect" onchange="calculateTotals()" class="border border-gray-300 rounded-xl px-3 py-2 text-sm text-gray-800 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] bg-white">
                            @php $taxSel = old('tax_type', $prefillTaxType ?? 'Inklusif'); @endphp
                            <option value="None" {{ $taxSel === 'None' ? 'selected' : '' }}>Non Pajak</option>
                            <option value="Eksklusif" {{ $taxSel === 'Eksklusif' ? 'selected' : '' }}>PPN Eksklusif (harga belum termasuk PPN)</option>
                            <option value="Inklusif" {{ $taxSel === 'Inklusif' ? 'selected' : '' }}>PPN Inklusif (harga sudah termasuk PPN)</option>
                        </select>
                        <span class="text-[11px] text-gray-500">Berlaku untuk semua barang di SO ini.</span>
                    </div>
                </div>

                <div x-data="{ openNotes: false }" class="border border-gray-200 rounded-xl overflow-hidden bg-gray-50/50">
                    <button type="button" @click="openNotes = !openNotes" class="w-full flex items-center justify-between p-3 text-xs font-semibold text-gray-700 hover:text-[#15803d] select-none">
                        <span class="flex items-center gap-2">
                            <svg class="w-4 h-4 text-[#15803d]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                            <span>Catatan Internal</span>
                        </span>
                        <svg class="w-4 h-4 transition-transform duration-200" :class="{ 'rotate-180': openNotes }" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                    </button>
                    <div x-show="openNotes" x-collapse class="p-3 pt-0">
                        <textarea name="notes" rows="2" placeholder="" class="w-full border border-gray-300 rounded-xl p-2.5 text-xs text-gray-800 bg-white focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d]">{{ old('notes') }}</textarea>
                    </div>
                </div>
            </section>
        </div>

        <!-- Kolom Kanan: Ringkasan Sticky (Aside) -->
        <aside class="w-full lg:w-[320px] shrink-0 bg-white border border-gray-100 rounded-2xl p-5 sm:p-6 flex flex-col gap-3.5 shadow-sm sticky top-[70px] max-h-[calc(100vh-90px)] overflow-y-auto">
            <h2 class="m-0 text-base font-bold text-gray-900 border-b border-gray-100 pb-3">Ringkasan</h2>

            <div class="flex justify-between text-sm text-gray-600">
                <span>Subtotal barang</span>
                <span class="font-mono font-semibold text-gray-900" id="summarySubtotal">Rp 0</span>
            </div>
            <div class="flex justify-between text-sm text-gray-600" id="summaryDppRow">
                <span>DPP Nilai Lain (11/12)</span>
                <span class="font-mono font-semibold text-gray-900" id="summaryDpp">Rp 0</span>
            </div>
            <div class="flex justify-between text-sm text-gray-600" id="summaryPpnRow">
                <span>PPN (12% × DPP)</span>
                <span class="font-mono font-semibold text-gray-900" id="summaryPpn">Rp 0</span>
            </div>

            <div class="flex justify-between text-lg font-extrabold text-gray-900 border-t border-gray-100 pt-3">
                <span>Total</span>
                <span id="summaryTotal" class="font-mono text-[#15803d]">Rp 0</span>
            </div>

            <!-- Price Violation Warning Card -->
            <div id="priceViolationAlert" class="hidden bg-red-50 border border-red-200 rounded-xl p-3 text-xs text-red-900">
                <span class="font-bold">Harga di bawah batas.</span> Gunakan Penawaran yang sudah di-approve.
            </div>

            <!-- Credit Limit Status Card -->
            <div id="creditStatusAlert" class="bg-emerald-50 border border-[#15803d]/30 rounded-xl p-3 text-xs text-[#15803d] font-medium">
                Pilih customer untuk cek limit kredit.
            </div>

            <button type="button" data-so-submit onclick="submitSo('request_approve')" class="disabled:opacity-60 disabled:cursor-wait w-full py-3 bg-[#15803d] hover:bg-[#166534] text-white font-bold text-sm rounded-xl min-h-[46px] shadow-sm transition-colors cursor-pointer mt-1">
                Simpan & Ajukan Approve
            </button>
            <button type="button" data-so-submit onclick="submitSo('draft')" class="disabled:opacity-60 disabled:cursor-wait w-full py-2.5 bg-white border border-gray-200 hover:bg-gray-50 text-gray-700 font-semibold text-sm rounded-xl min-h-[42px] shadow-sm transition-colors cursor-pointer">
                Simpan sebagai draft
            </button>
        </aside>
    </form>
</div>

<!-- Template Script & Interaktivitas Form -->
<script>
    window.__itemSeq = window.__itemSeq || 0;
    // Cache produk yang pernah dimuat (prefill dari server + hasil pencarian). Master produk TIDAK dikirim di halaman ini.
    const productsData = @json($products);
    const productSearchUrl = @json(route('penjualan.so.products.search'));
    // Harga khusus Tipe 2: diskon % kategori produk otomatis untuk customer yang dicentang Tipe 2 (sales masih bisa ubah).
    const tipe2CustomerIds = new Set(@json(\App\Models\Customer::query()->where('is_tipe_2', true)->pluck('id')));
    function refreshTipe2Badge() {
        const cid = Number(document.querySelector('input[name="customer_id"]')?.value || 0);
        document.getElementById('tipe2Badge')?.classList.toggle('hidden', !(cid && tipe2CustomerIds.has(cid)));
    }
    document.addEventListener('change', (e) => {
        if (e.target?.name !== 'customer_id') return;
        refreshTipe2Badge();
        if (typeof calculateTotals === 'function') calculateTotals();   // batas harga ikut tipe customer
    });
    document.addEventListener('DOMContentLoaded', refreshTipe2Badge);
    document.addEventListener('alpine:initialized', refreshTipe2Badge);
    /** Batas harga per customer: customer Tipe 2 boleh sampai harga Tipe 2 (Ko Handy 17 Des 2026). */
    function bottomPrice(prod) {
        const cid = Number(document.querySelector('input[name="customer_id"]')?.value || 0);
        return (cid && tipe2CustomerIds.has(cid) ? prod?.bottom_price_tipe2 : prod?.bottom_price) || 0;
    }
    function tipe2Discount(prod) {
        const cid = Number(document.querySelector('input[name="customer_id"]')?.value || 0);
        return cid && tipe2CustomerIds.has(cid) ? (parseFloat(prod?.tipe2_discount) || 0) : 0;
    }
    let itemIndex = 0;

    function esc(v) {
        return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function rememberProducts(list) {
        list.forEach(p => {
            const i = productsData.findIndex(x => x.id == p.id);
            if (i >= 0) productsData[i] = p; else productsData.push(p);
        });
    }

    function getProduct(id) {
        return id ? (productsData.find(p => p.id == id) || null) : null;
    }

    function getRowProduct(idx) {
        return getProduct(document.getElementById(`product-id-${idx}`)?.value);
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

    function setRowProduct(idx, product) {
        document.getElementById(`product-id-${idx}`).value = product ? product.id : '';
        document.getElementById(`product-search-${idx}`).value = productLabel(product);
        hideRowResults(idx);
        handleProductChange(idx, true);
    }

    function hideRowResults(idx) {
        document.getElementById(`product-results-${idx}`)?.classList.add('hidden');
        document.getElementById(`product-search-${idx}`)?.setAttribute('aria-expanded', 'false');
    }

    function renderRowResults(idx, html) {
        const box = document.getElementById(`product-results-${idx}`);
        if (!box) return;
        box.innerHTML = html;
        box.classList.remove('hidden');
        document.getElementById(`product-search-${idx}`)?.setAttribute('aria-expanded', 'true');
    }

    function onRowProductInput(idx, value) {
        // mengetik = membatalkan pilihan sebelumnya sampai produk baru dipilih
        document.getElementById(`product-id-${idx}`).value = '';
        handleProductChange(idx, false);
        clearTimeout(rowSearchTimers[idx]);

        const q = value.trim();
        if (!q) { hideRowResults(idx); return; }

        renderRowResults(idx, '<div class="p-3 text-xs text-gray-600">Mencari produk...</div>');
        const seq = (rowSearchSeq[idx] = (rowSearchSeq[idx] || 0) + 1);
        rowSearchTimers[idx] = setTimeout(async () => {
            try {
                const list = await fetchProducts(q);
                if (seq !== rowSearchSeq[idx]) return;   // hasil usang: pengguna sudah mengetik lagi
                if (!list.length) {
                    renderRowResults(idx, '<div class="p-3 text-xs text-gray-600">Tidak ada produk yang cocok. Coba SKU atau kata lain.</div>');
                    return;
                }
                renderRowResults(idx, list.map(p => `
                    <button type="button" role="option" onclick="pickRowProduct(${idx}, ${p.id})"
                            class="w-full min-h-[44px] px-3 py-2 flex items-center justify-between gap-3 text-left text-xs hover:bg-emerald-50 focus:bg-emerald-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[#15803d]">
                        <span class="min-w-0"><span class="font-mono font-bold text-emerald-800">[${esc(p.sku)}]</span> <span class="text-gray-900">${esc(p.name)}</span></span>
                        <span class="shrink-0 font-mono font-bold text-gray-800">${formatRupiah(p.sell_price)}</span>
                    </button>`).join(''));
            } catch (e) {
                if (seq !== rowSearchSeq[idx]) return;
                renderRowResults(idx, `<div class="p-3 text-xs text-red-700">Gagal memuat produk. <button type="button" class="underline font-bold" onclick="onRowProductInput(${idx}, document.getElementById('product-search-${idx}').value)">Coba lagi</button></div>`);
            }
        }, 250);
    }

    function pickRowProduct(idx, productId) {
        setRowProduct(idx, getProduct(productId));
        document.getElementById(`product-search-${idx}`)?.focus();
    }

    function onRowProductKeydown(e, idx) {
        const box = document.getElementById(`product-results-${idx}`);
        const options = box ? Array.from(box.querySelectorAll('[role="option"]')) : [];
        if (e.key === 'ArrowDown' && options.length) { e.preventDefault(); options[0].focus(); }
        else if (e.key === 'Enter') { e.preventDefault(); options[0]?.click(); }
        else if (e.key === 'Escape') { hideRowResults(idx); }
    }

    function onRowResultKeydown(e, idx) {
        const options = Array.from(e.currentTarget.querySelectorAll('[role="option"]'));
        const at = options.indexOf(document.activeElement);
        if (e.key === 'ArrowDown') { e.preventDefault(); options[Math.min(at + 1, options.length - 1)]?.focus(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); (at <= 0 ? document.getElementById(`product-search-${idx}`) : options[at - 1])?.focus(); }
        else if (e.key === 'Escape') { hideRowResults(idx); document.getElementById(`product-search-${idx}`)?.focus(); }
    }

    document.addEventListener('click', e => {
        document.querySelectorAll('[id^="product-results-"]:not(.hidden)').forEach(box => {
            if (!box.parentElement.contains(e.target)) hideRowResults(box.id.replace('product-results-', ''));
        });
    });

    function formatRupiah(amount) {
        return 'Rp ' + Number(amount || 0).toLocaleString('id-ID');
    }

    function toggleSoItem(idx) {
        const body = document.getElementById(`item-body-${idx}`);
        const chevron = document.getElementById(`chevron-${idx}`);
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

    function collapseAllSoItems() {
        document.querySelectorAll('[id^="item-body-"]').forEach(el => el.classList.add('hidden'));
        document.querySelectorAll('[id^="chevron-"]').forEach(el => el.classList.remove('rotate-180'));
    }

    function expandAllSoItems() {
        document.querySelectorAll('[id^="item-body-"]').forEach(el => el.classList.remove('hidden'));
        document.querySelectorAll('[id^="chevron-"]').forEach(el => el.classList.add('rotate-180'));
    }

    function handleSoPriceInput(idx, rawVal) {
        const cleanDigits = String(rawVal).replace(/\D/g, '');
        const numVal = parseFloat(cleanDigits) || 0;
        document.getElementById(`unit-price-${idx}`).value = numVal;
        document.getElementById(`display-price-${idx}`).value = numVal > 0 ? Number(numVal).toLocaleString('id-ID') : '';
        calculateTotals();
    }

    function renumberItemRows() {
        const rows = document.querySelectorAll('#itemsContainer > [id^="item-row-"]');
        rows.forEach((row, i) => {
            const visualNum = i + 1;
            const badge = row.querySelector('.item-badge-number');
            if (badge) {
                badge.innerText = visualNum;
            }
            const idx = row.id.replace('item-row-', '');
            updateSoItemSummary(idx, visualNum);
        });
    }

    function updateSoItemSummary(idx, visualNum = null) {
        const row = document.getElementById(`item-row-${idx}`);
        if (!row) return;

        if (visualNum === null) {
            const rows = Array.from(document.querySelectorAll('#itemsContainer > [id^="item-row-"]'));
            const foundIdx = rows.indexOf(row);
            visualNum = foundIdx >= 0 ? foundIdx + 1 : parseInt(idx) + 1;
        }

        const prod = getRowProduct(idx);
        const qty = parseFloat(row.querySelector(`input[name="items[${idx}][quantity]"]`)?.value || 0);
        const uom = document.getElementById(`item-uom-${idx}`)?.innerText || 'PCS';
        const subtotalText = document.getElementById(`item-subtotal-${idx}`)?.innerText || 'Rp 0';
        const summaryEl = document.getElementById(`item-summary-${idx}`);

        if (summaryEl) {
            if (prod) {
                const sku = prod.sku || '';
                summaryEl.innerText = `#${visualNum} · ${sku ? '[' + sku + '] ' : ''}${prod.name} · ${qty} ${uom} · ${subtotalText}`;
            } else {
                summaryEl.innerText = `Item #${visualNum} · Pilih produk`;
            }
        }
    }

    function createItemRow(prefill = {}, isOpen = true, atTop = true) {
        if (isOpen && itemIndex > 0) {
            collapseAllSoItems();
        }

        const idx = itemIndex++;
        const row = document.createElement('div');
        row.className = 'border border-gray-200 rounded-2xl overflow-hidden bg-white hover:border-gray-300 transition-all shadow-xs';
        row.id = `item-row-${idx}`;

        const prefillProduct = getProduct(prefill.product_id);

        const rawPrice = parseFloat(prefill.unit_price) || 0;

        row.innerHTML = `
            {{-- Header Accordion --}}
            <div class="flex items-center justify-between px-4 py-3 bg-gray-50/80 cursor-pointer select-none border-b border-gray-100 hover:bg-gray-100/60 transition" onclick="toggleSoItem(${idx})">
                <div class="flex items-center gap-3 min-w-0">
                    <span class="item-badge-number inline-flex items-center justify-center w-6 h-6 rounded-full bg-emerald-50 text-emerald-700 font-bold text-[11px] border border-emerald-200 shrink-0">
                        1
                    </span>
                    <div class="truncate">
                        <span id="item-summary-${idx}" class="text-xs font-bold text-gray-800">
                            Item #1 · Pilih produk
                        </span>
                    </div>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <span id="item-subtotal-${idx}" class="text-xs font-mono font-bold text-emerald-700 mr-1">
                        Rp 0
                    </span>
                    <button type="button" onclick="event.stopPropagation(); removeItemRow(${idx})" class="p-1.5 text-gray-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition" title="Hapus item">
                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18M6 6l12 12"/></svg>
                    </button>
                    <div id="chevron-${idx}" class="text-gray-400 transition-transform duration-200 ${isOpen ? 'rotate-180' : ''}">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                    </div>
                </div>
            </div>

            {{-- Form Body --}}
            <div id="item-body-${idx}" class="p-4 flex flex-col gap-3 ${isOpen ? '' : 'hidden'}">
                <div class="flex flex-col gap-1.5 relative">
                    <label for="product-search-${idx}" class="text-[11px] font-bold text-gray-700">Produk <span class="text-red-500">*</span></label>
                    <input type="hidden" name="items[${idx}][product_id]" id="product-id-${idx}" value="${prefillProduct ? prefillProduct.id : ''}">
                    <input type="text" id="product-search-${idx}" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="product-results-${idx}"
                           value="${esc(productLabel(prefillProduct))}" placeholder="SKU atau nama produk"
                           oninput="onRowProductInput(${idx}, this.value)" onkeydown="onRowProductKeydown(event, ${idx})"
                           class="w-full border border-gray-300 rounded-xl px-3 py-2 text-xs font-semibold text-gray-800 placeholder:text-gray-500 focus:outline-none focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600 bg-white">
                    <div id="product-results-${idx}" role="listbox" aria-label="Hasil pencarian produk" onkeydown="onRowResultKeydown(event, ${idx})"
                         class="hidden absolute left-0 right-0 top-full mt-1 max-h-60 overflow-y-auto bg-white border border-gray-200 rounded-xl shadow-lg z-40 divide-y divide-gray-100"></div>
                </div>

                <div class="flex flex-wrap items-center gap-2 text-xs" id="item-meta-${idx}">
                    <span class="text-gray-500 text-[11px]" id="item-sku-${idx}">Pilih produk dulu</span>
                    <span class="hidden rounded px-2 py-0.5 font-bold text-[11px]" id="item-stock-badge-${idx}"></span>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-2 border-t border-gray-100">
                    <div>
                        <label class="text-[11px] font-bold text-gray-700">Qty (<span id="item-uom-${idx}">PCS</span>) <span class="text-red-500">*</span></label>
                        <input type="number" name="items[${idx}][quantity]" value="${prefill.quantity || 1}" min="0.01" step="any" required oninput="calculateTotals()" class="w-full border border-gray-300 rounded-xl px-3 py-2 text-xs font-bold text-gray-800 text-right font-mono focus:outline-none focus:border-emerald-600">
                        <div class="text-[10.5px] text-amber-700 font-semibold mt-1 hidden" id="item-stock-warning-${idx}"></div>
                    </div>
                    <div>
                        <label class="text-[11px] font-bold text-gray-700">Harga Satuan <span class="text-red-500">*</span></label>
                        <div class="relative">
                            <span class="absolute inset-y-0 left-0 pl-3 flex items-center text-xs font-semibold text-gray-400 pointer-events-none">Rp</span>
                            <input type="text" id="display-price-${idx}" value="${rawPrice > 0 ? Number(rawPrice).toLocaleString('id-ID') : ''}"
                                   oninput="handleSoPriceInput(${idx}, this.value)"
                                   placeholder="0"
                                   class="w-full pl-9 pr-3 py-2 text-xs font-bold text-gray-800 text-right font-mono border border-gray-300 rounded-xl focus:outline-none focus:border-emerald-600">
                            <input type="hidden" name="items[${idx}][unit_price]" id="unit-price-${idx}" value="${rawPrice}">
                        </div>
                        <div class="text-[10.5px] text-gray-500 mt-1" id="item-floor-info-${idx}">Min. Rp 0</div>
                    </div>
                    <div>
                        <label class="text-[11px] font-bold text-gray-700">Diskon (%)</label>
                        <input type="number" name="items[${idx}][discount]" id="discount-${idx}" value="${parseFloat(prefill.discount) || 0}" min="0" max="100" step="any" oninput="calculateTotals()"
                               class="w-full border border-gray-300 rounded-xl px-3 py-2 text-xs font-bold text-gray-800 text-right font-mono focus:outline-none focus:border-emerald-600">
                    </div>
                </div>
            </div>
        `;

        const container = document.getElementById('itemsContainer');
        // Urutan input dicatat; baris baru tampil di atas, tapi disimpan sesuai urutan input (24 Des 2026).
        row.dataset.seq = String(++window.__itemSeq);
        if (atTop && container.firstChild) {
            container.prepend(row);
        } else {
            container.appendChild(row);
        }

        if (prefill.product_id) {
            handleProductChange(idx, false);
        }
        renumberItemRows();
        calculateTotals();
    }

    function removeItemRow(idx) {
        const row = document.getElementById(`item-row-${idx}`);
        if (row) {
            row.remove();
            renumberItemRows();
            calculateTotals();
        }
    }

    function handleProductChange(idx, resetPrice = true) {
        const row = document.getElementById(`item-row-${idx}`);
        if (!row) return;

        const prod = getRowProduct(idx);
        if (!prod) {
            document.getElementById(`item-sku-${idx}`).innerText = 'Pilih produk dulu';
            document.getElementById(`item-stock-badge-${idx}`).className = 'hidden';
            updateSoItemSummary(idx);
            return;
        }

        const price = prod.sell_price || 0;
        const bottom = bottomPrice(prod);
        const stock = prod.free_stock || 0;
        const uom = prod.uom || 'PCS';
        const sku = prod.sku || '-';

        document.getElementById(`item-sku-${idx}`).innerText = sku;
        document.getElementById(`item-uom-${idx}`).innerText = uom;

        const badge = document.getElementById(`item-stock-badge-${idx}`);
        badge.className = 'inline-block rounded px-2 py-0.5 font-bold text-[11px] bg-emerald-50 text-emerald-800 border border-emerald-200';
        badge.innerText = `Stok bebas ${stock} ${uom}`;

        const priceHidden = document.getElementById(`unit-price-${idx}`);
        const priceDisplay = document.getElementById(`display-price-${idx}`);
        if (resetPrice && (!priceHidden.value || parseFloat(priceHidden.value) === 0)) {
            priceHidden.value = price;
            priceDisplay.value = price > 0 ? Number(price).toLocaleString('id-ID') : '';
        }
        const discInput = document.getElementById(`discount-${idx}`);
        if (resetPrice && discInput && !(parseFloat(discInput.value) > 0) && tipe2Discount(prod) > 0) {
            discInput.value = tipe2Discount(prod);
        }

        document.getElementById(`item-floor-info-${idx}`).innerText = bottom > 0 ? `Min. ${formatRupiah(bottom)}` : 'Tanpa batas minimum';

        calculateTotals();
    }

    function calculateTotals() {
        let subtotalBarang = 0;
        let hasPriceViolation = false;
        const rows = document.querySelectorAll('[id^="item-row-"]');

        rows.forEach(row => {
            const idx = row.id.replace('item-row-', '');
            const prod = getRowProduct(idx);
            const qtyInput = row.querySelector(`input[name="items[${idx}][quantity]"]`);
            const priceInput = document.getElementById(`unit-price-${idx}`);
            const displayPriceInput = document.getElementById(`display-price-${idx}`);

            const qty = parseFloat(qtyInput?.value || 0);
            const price = parseFloat(priceInput?.value || 0);
            const disc = Math.min(100, Math.max(0, parseFloat(document.getElementById(`discount-${idx}`)?.value || 0)));
            const effectivePrice = price * (1 - disc / 100);
            const lineSubtotal = qty * effectivePrice;

            const subtotalEl = document.getElementById(`item-subtotal-${idx}`);
            if (subtotalEl) {
                subtotalEl.innerText = formatRupiah(lineSubtotal);
            }

            subtotalBarang += lineSubtotal;

            if (prod) {
                const bottom = bottomPrice(prod);
                const stock = prod.free_stock || 0;
                const floorInfo = document.getElementById(`item-floor-info-${idx}`);
                const warningEl = document.getElementById(`item-stock-warning-${idx}`);

                if (bottom > 0 && effectivePrice < bottom) {
                    hasPriceViolation = true;
                    if (floorInfo) {
                        floorInfo.innerText = `Di bawah min. ${formatRupiah(bottom)}`;
                        floorInfo.className = 'text-[10.5px] text-red-600 font-bold mt-1';
                    }
                    if (displayPriceInput) {
                        displayPriceInput.className = 'w-full pl-9 pr-3 py-2 text-xs font-bold text-gray-800 text-right font-mono border-1.5 border-red-500 rounded-xl focus:outline-none';
                    }
                } else {
                    if (floorInfo) {
                        floorInfo.innerText = bottom > 0 ? `Min. ${formatRupiah(bottom)}` : 'Tanpa batas minimum';
                        floorInfo.className = 'text-[10.5px] text-gray-500 mt-1';
                    }
                    if (displayPriceInput) {
                        displayPriceInput.className = 'w-full pl-9 pr-3 py-2 text-xs font-bold text-gray-800 text-right font-mono border border-gray-300 rounded-xl focus:outline-none focus:border-emerald-600';
                    }
                }

                if (warningEl) {
                    if (qty > stock) {
                        const selisih = qty - stock;
                        warningEl.innerText = `Stok kurang ${selisih} · Sisa dikirim menyusul`;
                        warningEl.classList.remove('hidden');
                    } else {
                        warningEl.classList.add('hidden');
                    }
                }
            }

            updateSoItemSummary(idx);
        });

        // Pajak: Eksklusif → PPN 11% ditambahkan; Inklusif → PPN sudah di dalam harga. DPP Nilai Lain = 11/12 × harga jual (PMK 131/2024).
        const taxType = document.getElementById('taxTypeSelect')?.value || 'None';
        let hargaJual = subtotalBarang, ppn = 0, barangTotal = subtotalBarang;
        if (taxType === 'Eksklusif') {
            ppn = subtotalBarang * 0.11;
            barangTotal = subtotalBarang + ppn;
        } else if (taxType === 'Inklusif') {
            hargaJual = subtotalBarang / 1.11;
            ppn = subtotalBarang - hargaJual;
        }
        const grandTotal = barangTotal;
        const taxed = taxType !== 'None';
        document.getElementById('summaryDppRow')?.classList.toggle('hidden', !taxed);
        document.getElementById('summaryPpnRow')?.classList.toggle('hidden', !taxed);
        if (document.getElementById('summaryDpp')) document.getElementById('summaryDpp').innerText = formatRupiah(hargaJual * 11 / 12);
        if (document.getElementById('summaryPpn')) document.getElementById('summaryPpn').innerText = formatRupiah(ppn);

        document.getElementById('summarySubtotal').innerText = formatRupiah(subtotalBarang);
        document.getElementById('summaryTotal').innerText = formatRupiah(grandTotal);
        document.getElementById('itemCountLabel').innerText = `${rows.length.toLocaleString('id-ID')} item`;

        // Update Price Violation Alert
        const alertEl = document.getElementById('priceViolationAlert');
        if (hasPriceViolation) {
            alertEl.classList.remove('hidden');
        } else {
            alertEl.classList.add('hidden');
        }

        // Cek Limit Kredit
        const custId = document.getElementById('customerSelect')?.value;
        const cust = customersData[custId];
        const creditAlert = document.getElementById('creditStatusAlert');

        if (cust) {
            const tipe = cust.tipe;
            const limit = cust.limit;
            const deposit = cust.deposit;

            if (tipe === 'Kredit' && limit > 0) {
                if (grandTotal > limit) {
                    creditAlert.className = 'bg-red-50 border border-red-200 rounded-xl p-3 text-xs text-red-900 font-bold';
                    creditAlert.innerText = `Melebihi limit kredit (${formatRupiah(limit)}).`;
                } else {
                    creditAlert.className = 'bg-emerald-50 border border-emerald-200 rounded-xl p-3 text-xs text-emerald-900 font-medium';
                    creditAlert.innerText = `Sisa limit kredit ${formatRupiah(limit - grandTotal)}.`;
                }
            } else if (tipe && tipe.includes('COD')) {
                creditAlert.className = 'bg-blue-50 border border-blue-200 rounded-xl p-3 text-xs text-blue-900 font-medium';
                creditAlert.innerText = `COD. Saldo titip ${formatRupiah(deposit)}.`;
            } else {
                creditAlert.className = 'bg-gray-50 border border-gray-200 rounded-xl p-3 text-xs text-gray-700';
                creditAlert.innerText = `Tipe Pembayaran: ${tipe || 'Cash'}.`;
            }
        } else {
            creditAlert.className = 'bg-emerald-50 border border-emerald-200 rounded-xl p-3 text-xs text-emerald-900 font-medium';
            creditAlert.innerText = 'Pilih customer untuk cek limit kredit.';
        }
    }

    // Cache data customer: hanya customer terpilih dari server; sisanya diisi saat dipilih dari hasil pencarian AJAX.
    const customersData = @json(\App\Support\CustomerPicker::dataMap($customers));

    function handleCustomerSelectChange(custId) {
        const cust = customersData[custId];
        if (!cust) {
            document.getElementById('valKreditLimit').innerText = 'Rp 0';
            document.getElementById('valDepositBalance').innerText = 'Rp 0';
            document.getElementById('valTipePembayaran').innerText = '-';
            calculateTotals();
            return;
        }

        document.getElementById('valKreditLimit').innerText = formatRupiah(cust.limit);
        document.getElementById('valDepositBalance').innerText = formatRupiah(cust.deposit);
        document.getElementById('valTipePembayaran').innerText = cust.tipe;

        const sameCheckbox = document.getElementById('sameAsCustomer');
        const shippedInput = document.getElementById('shippedToInput');
        const recipientName = document.getElementById('shippingRecipientName');
        const recipientPhone = document.getElementById('shippingRecipientPhone');

        if (sameCheckbox && sameCheckbox.checked) {
            if (shippedInput) shippedInput.value = cust.address || '';
            if (recipientName) recipientName.value = cust.name || '';
            if (recipientPhone) recipientPhone.value = cust.phone || '';
        } else if (shippedInput && !shippedInput.value) {
            shippedInput.value = cust.address || '';
        }

        calculateTotals();
    }

    document.getElementById('sameAsCustomer')?.addEventListener('change', function () {
        const custId = document.getElementById('customerSelect')?.value;
        const cust = customersData[custId];
        const shippedInput = document.getElementById('shippedToInput');
        const recipientName = document.getElementById('shippingRecipientName');
        const recipientPhone = document.getElementById('shippingRecipientPhone');

        if (this.checked && cust) {
            if (shippedInput) shippedInput.value = cust.address || '';
            if (recipientName) recipientName.value = cust.name || '';
            if (recipientPhone) recipientPhone.value = cust.phone || '';
        }
    });

    // Hasil pencarian AJAX membawa data customer; simpan sebelum event 'change' membacanya.
    document.getElementById('customerSelect')?.closest('[x-data]')?.addEventListener('option-selected', function (e) {
        customersData[e.detail.id] = e.detail.data;
    });

    document.getElementById('customerSelect')?.addEventListener('change', function () {
        handleCustomerSelectChange(this.value);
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
        quickSearchSeq++;   // abaikan hasil pencarian yang masih di jalan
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
            const stockBadge = p.free_stock > 0
                ? `<span class="px-2 py-0.5 rounded text-[10.5px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">Stok: ${p.free_stock} ${esc(p.uom)}</span>`
                : `<span class="px-2 py-0.5 rounded text-[10.5px] font-bold bg-amber-50 text-amber-700 border border-amber-200">Stok: 0 ${esc(p.uom)}</span>`;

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
                        ${stockBadge}
                        <span class="font-mono font-bold text-gray-800">${formatRupiah(p.sell_price)}</span>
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
        const row = document.getElementById(`item-row-${idx}`);
        if (!row) return;
        row.scrollIntoView({ behavior: 'smooth', block: 'center' });
        row.classList.add('ring-2', 'ring-emerald-500', 'bg-emerald-50/60');
        setTimeout(() => {
            row.classList.remove('ring-2', 'ring-emerald-500', 'bg-emerald-50/60');
        }, 1200);
    }

    function selectQuickProduct(productId) {
        const product = productsData.find(p => p.id == productId);
        if (!product) return;

        const container = document.getElementById('itemsContainer');
        const rows = document.querySelectorAll('#itemsContainer > [id^="item-row-"]');
        let targetRowIdx = null;
        let targetRowEl = null;
        let isExistingProduct = false;
        let emptyRowIdx = null;
        let emptyRowEl = null;

        rows.forEach(row => {
            const idx = row.id.replace('item-row-', '');
            const sel = row.querySelector(`input[name="items[${idx}][product_id]"]`);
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
            const qtyInput = document.querySelector(`input[name="items[${targetRowIdx}][quantity]"]`);
            if (qtyInput) {
                const curQty = parseFloat(qtyInput.value) || 0;
                const newQty = curQty + 1;
                qtyInput.value = newQty;
            }

            // PINDAHKAN KARTU KE PALING ATAS
            collapseAllSoItems();
            container.prepend(targetRowEl);
            const body = document.getElementById(`item-body-${targetRowIdx}`);
            const chevron = document.getElementById(`chevron-${targetRowIdx}`);
            body?.classList.remove('hidden');
            chevron?.classList.add('rotate-180');

            renumberItemRows();
            calculateTotals();
            flashRowHighlight(targetRowIdx);
            const uom = document.getElementById(`item-uom-${targetRowIdx}`)?.innerText || product.uom;
            const finalQty = qtyInput ? qtyInput.value : 1;
            showQuickFeedback(`+1 ${product.sku} (Dipindahkan ke posisi #1 · Total: ${finalQty} ${uom})`, true);

        } else if (emptyRowIdx !== null) {
            // Ada baris kosong bawaan -> Isi dan letakkan di posisi teratas
            collapseAllSoItems();
            container.prepend(emptyRowEl);
            const body = document.getElementById(`item-body-${emptyRowIdx}`);
            const chevron = document.getElementById(`chevron-${emptyRowIdx}`);
            body?.classList.remove('hidden');
            chevron?.classList.add('rotate-180');

            setRowProduct(emptyRowIdx, product);
            renumberItemRows();
            flashRowHighlight(emptyRowIdx);
            showQuickFeedback(`Item [${product.sku}] ditambahkan (#1)`, true);

        } else {
            // Tambahkan baris baru di posisi paling atas (atTop = true)
            createItemRow({
                product_id: product.id,
                quantity: 1,
                unit_price: product.sell_price
            }, true, true);

            renumberItemRows();
            const newIdx = itemIndex - 1;
            flashRowHighlight(newIdx);
            showQuickFeedback(`Item [${product.sku}] ditambahkan (#1)`, true);
        }

        clearQuickSearch();
    }

    // Event listener untuk input pencarian (AJAX, debounce 250ms; hasil usang diabaikan)
    let quickSearchSeq = 0;
    let quickSearchTimer = null;

    function showQuickMessage(html) {
        if (!quickSearchResults) return;
        quickSearchResults.innerHTML = `<div class="p-4 text-center text-xs text-gray-600">${html}</div>`;
        quickSearchResults.classList.remove('hidden');
    }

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

            showQuickMessage('Mencari produk...');
            quickSearchTimer = setTimeout(async () => {
                try {
                    const matches = await fetchProducts(query);
                    if (seq === quickSearchSeq) renderQuickSearchResults(matches);
                } catch (e) {
                    if (seq === quickSearchSeq) showQuickMessage('<span class="text-red-700">Gagal memuat produk. Periksa koneksi lalu ketik ulang.</span>');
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
                // 1. Cek jika ada produk yang match persis SKU (Barcode Scanner case): tanya server, jangan andalkan hasil debounce yang mungkin belum datang
                clearTimeout(quickSearchTimer);
                const seq = ++quickSearchSeq;
                try {
                    const fresh = await fetchProducts(query);
                    if (seq !== quickSearchSeq) return;
                    currentFilteredProducts = fresh;
                    const exactSku = fresh.find(p => (p.sku || '').toLowerCase() === query);
                    if (exactSku) {
                        selectQuickProduct(exactSku.id);
                        return;
                    }
                } catch (err) {
                    showQuickMessage('<span class="text-red-700">Gagal memuat produk. Periksa koneksi lalu coba lagi.</span>');
                    return;
                }
                // 2. Cek item yang sedang di-highlight
                if (quickHighlightedIndex >= 0 && currentFilteredProducts[quickHighlightedIndex]) {
                    selectQuickProduct(currentFilteredProducts[quickHighlightedIndex].id);
                    return;
                }
                // 3. Fallback: pilih item pertama jika ada hasil
                if (currentFilteredProducts.length > 0) {
                    selectQuickProduct(currentFilteredProducts[0].id);
                }
            } else if (e.key === 'Escape') {
                e.preventDefault();
                clearQuickSearch();
            }
        });
    }

    // Klik di luar container untuk menutup dropdown
    document.addEventListener('click', function (e) {
        if (quickAddContainer && !quickAddContainer.contains(e.target)) {
            if (quickSearchResults) quickSearchResults.classList.add('hidden');
        }
    });

    document.getElementById('addItemBtn').addEventListener('click', () => createItemRow({}, true, true));

    function submitSo(actionType) {
        const emptyRow = Array.from(document.querySelectorAll('#itemsContainer > [id^="item-row-"]'))
            .find(r => !r.querySelector('input[id^="product-id-"]')?.value);
        if (emptyRow) {
            const idx = emptyRow.id.replace('item-row-', '');
            document.getElementById(`item-body-${idx}`)?.classList.remove('hidden');
            const input = document.getElementById(`product-search-${idx}`);
            input?.focus();
            showQuickFeedback('Pilih produk dari hasil pencarian di semua baris.', false);
            return;
        }
        // Ketukan kedua saat halaman belum pindah (sinyal lambat) tidak mengirim form lagi.
        if (window.__soSubmitting) return;
        window.__soSubmitting = true;
        document.querySelectorAll('[data-so-submit]').forEach(b => { b.disabled = true; });
        const clicked = document.querySelector(`[data-so-submit][onclick*="'${actionType}'"]`);
        if (clicked) clicked.textContent = 'Menyimpan…';
        document.getElementById('formAction').value = actionType;
        document.getElementById('soForm').submit();
    }

    // Kembali ke halaman ini lewat tombol Back (cache browser): tombol simpan aktif lagi.
    window.addEventListener('pageshow', (e) => {
        if (!e.persisted) return;
        window.__soSubmitting = false;
        document.querySelectorAll('[data-so-submit]').forEach(b => { b.disabled = false; });
    });

    // Baris awal: dari penawaran (beserta diskon) atau dari SO yang disalin
    const quotationItems = @json($prefillItems ?? []);

    // Buat item awal saat halaman pertama kali dibuka
    window.addEventListener('DOMContentLoaded', () => {
        const initialCustId = document.getElementById('customerSelect')?.value;
        if (initialCustId) {
            handleCustomerSelectChange(initialCustId);
        }

        @if(old('items'))
            const oldItems = @json(old('items'));
            const itemsList = Object.values(oldItems);
            itemsList.forEach((item, index) => {
                createItemRow(item, index === itemsList.length - 1, false);
            });
        @elseif(!empty($prefillItems))
            if (quotationItems && quotationItems.length > 0) {
                quotationItems.forEach((item, idx) => createItemRow(item, idx === 0, false));
            } else {
                createItemRow({}, true, false);
            }
        @else
            createItemRow({}, true, false);
        @endif
        renumberItemRows();
    });

    // Barang disimpan sesuai urutan input (a, b, c ...), bukan urutan tampil (baris terbaru di atas),
    // supaya SO, DO, Surat Jalan dan Invoice tercetak dengan urutan yang sama seperti saat diinput.
    document.getElementById('soForm').addEventListener('submit', (e) => {
        if (e.defaultPrevented) return;
        const box = document.getElementById('itemsContainer');
        [...box.children].filter((el) => el.dataset.seq)
            .sort((a, b) => Number(a.dataset.seq) - Number(b.dataset.seq))
            .forEach((el) => box.appendChild(el));
    });
</script>
@endsection
