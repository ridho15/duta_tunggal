@extends('layouts.app', ['title' => 'Faktur ' . $invoice->invoice_number])

@section('content')
@php
    $isCancelled = in_array(strtolower((string) $invoice->status), ['cancelled', 'canceled'], true);
    $isOverdue = ! $isCancelled && $invoice->status !== \App\Models\Invoice::STATUS_PAID && $invoice->due_date && $invoice->due_date < today();
@endphp

<div class="space-y-6">
    @if($isCancelled)
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="status">
            <p class="font-bold">Faktur ini dibatalkan{{ $invoice->cancelled_at ? ' pada ' . $invoice->cancelled_at->format('d/m/Y H:i') : '' }}{{ $invoice->cancelledBy?->name ? ' oleh ' . $invoice->cancelledBy->name : '' }}.</p>
            <p class="mt-0.5">Alasan: {{ $invoice->cancel_reason ?: '-' }}. Jurnal dan piutangnya sudah dibalik; Surat Jalan bisa difakturkan ulang.</p>
        </div>
    @endif

    {{-- Breadcrumbs & Header --}}
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
        <div>
            <nav class="flex items-center gap-1.5 text-xs text-gray-400 mb-1">
                <a href="{{ route('penjualan.invoices.index') }}" class="hover:text-gray-600 transition">Invoice Penjualan</a>
                <span class="text-gray-300">/</span>
                <span class="text-gray-700 font-semibold">{{ $invoice->invoice_number }}</span>
            </nav>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <h1 class="text-xl font-semibold text-gray-900 whitespace-nowrap">{{ $invoice->invoice_number }}</h1>
                @if($isCancelled)
                    <span class="text-xs font-bold text-red-700 bg-red-50 border border-red-200 rounded-lg px-2.5 py-1">
                        Dibatalkan
                    </span>
                @elseif($invoice->status === \App\Models\Invoice::STATUS_PAID)
                    <span class="text-xs font-bold text-emerald-800 bg-emerald-50 border border-emerald-200 rounded-lg px-2.5 py-1">
                        Lunas
                    </span>
                @elseif($isOverdue)
                    <span class="text-xs font-bold text-red-700 bg-red-50 border border-red-200 rounded-lg px-2.5 py-1">
                        Terlambat
                    </span>
                @else
                    <span class="text-xs font-bold text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2.5 py-1">
                        Menunggu Bayar
                    </span>
                @endif
            </div>
            <p class="text-xs text-gray-500 mt-1">
                {{ $invoice->customer_name ?? 'Customer' }} · Tanggal Faktur {{ $invoice->invoice_date ? \Carbon\Carbon::parse($invoice->invoice_date)->format('d F Y') : '-' }} · Jatuh Tempo {{ $invoice->due_date ? \Carbon\Carbon::parse($invoice->due_date)->format('d F Y') : '-' }}
            </p>
            <x-ui.created-at variant="line" class="mt-0.5" :model="$invoice" />
        </div>

        {{-- Top Action Buttons --}}
        <div class="flex flex-wrap items-center gap-2 sm:justify-end sm:max-w-[60%]">
            @accessRoute('penjualan.invoices.pdf')
            <a
                href="{{ route('penjualan.invoices.pdf', $invoice->id) }}"
                target="_blank"
                class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 font-bold text-xs shadow-xs transition"
            >
                <svg class="w-4 h-4 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" stroke-width="1.8"></path>
                    <rect x="6" y="14" width="12" height="8" rx="1" stroke-width="1.8"></rect>
                </svg>
                <span>Cetak Faktur (PDF)</span>
            </a>
            <a
                href="{{ route('penjualan.invoices.pdf', ['invoice' => $invoice->id, 'inklusif' => 1]) }}"
                target="_blank"
                title="Harga sudah termasuk pajak, tanpa DPP & PPN"
                class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 font-bold text-xs shadow-xs transition"
            >
                <svg class="w-4 h-4 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" stroke-width="1.8"></path>
                    <rect x="6" y="14" width="12" height="8" rx="1" stroke-width="1.8"></rect>
                </svg>
                <span>Cetak Tanpa PPN</span>
            </a>
            @endaccessRoute

            @php
                // Reprint Invoice final sales (Ko Handy 21 Des 2026): Invoice Pengganti terakhir setelah retur net sales, tanpa baris retur
                $finalNote = \App\Models\CreditNote::query()->where('invoice_id', $invoice->id)
                    ->where('status', \App\Models\CreditNote::STATUS_ISSUED)->where('net_sales', true)
                    ->whereNotNull('replacement_number')->latest('id')->first();
            @endphp
            @if ($finalNote)
            @accessRoute('penjualan.credit-notes.replacementPdf')
            @foreach ([[false, 'Reprint Invoice Final'], [true, 'Reprint Final Tanpa PPN']] as [$noTax, $label])
            <a
                href="{{ route('penjualan.credit-notes.replacementPdf', array_filter(['creditNote' => $finalNote->id, 'inklusif' => $noTax ? 1 : null])) }}"
                target="_blank"
                title="Invoice {{ $finalNote->replacement_number }}: nilai akhir setelah retur, tanpa baris retur, untuk customer"
                class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 font-bold text-xs shadow-xs transition"
            >
                <svg class="w-4 h-4 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" stroke-width="1.8"></path>
                    <rect x="6" y="14" width="12" height="8" rx="1" stroke-width="1.8"></rect>
                </svg>
                <span>{{ $label }} ({{ $finalNote->replacement_number }})</span>
            </a>
            @endforeach
            @endaccessRoute
            @endif

            @if($remainingAmount > 0 && ! $isCancelled)
                @accessRoute('penjualan.receipts.create')
                <a
                    href="{{ route('penjualan.receipts.create', ['invoice_id' => $invoice->id]) }}"
                    class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-[#334155] hover:bg-[#0f172a] text-white font-bold text-xs shadow-xs transition"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z" stroke-width="2"></path>
                    </svg>
                    <span>Terima Pembayaran</span>
                </a>
                @endaccessRoute
            @endif

            @if(($canCancel ?? false) && ! $isCancelled)
                <button
                    type="button"
                    onclick="document.getElementById('cancelInvoiceModal').classList.remove('hidden')"
                    class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-white hover:bg-red-50 border border-red-200 text-red-700 font-bold text-xs shadow-xs transition"
                >
                    Batalkan Faktur
                </button>
            @endif

            @if(!in_array(strtolower((string) $invoice->status), ['draft', 'cancelled', 'canceled']))
                @accessRoute('penjualan.invoices.updateTaxNumber')
                <button
                    type="button"
                    onclick="document.getElementById('taxNumberModal').classList.remove('hidden')"
                    class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-amber-500 hover:bg-amber-600 text-white font-bold text-xs shadow-xs transition"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                    </svg>
                    <span>{{ filled($invoice->tax_invoice_number) ? 'Ubah No. Faktur Pajak' : 'Isi No. Faktur Pajak' }}</span>
                </button>
                @endaccessRoute

                @accessRoute('penjualan.credit-notes.create')
                <a
                    href="{{ route('penjualan.credit-notes.create', ['invoice_id' => $invoice->id]) }}"
                    class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-amber-50 hover:bg-amber-100 border border-amber-200 text-amber-800 font-bold text-xs shadow-xs transition"
                    title="Buat Nota Kredit untuk koreksi atau pembatalan faktur ini"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 15v-1a4 4 0 0 0-4-4H4m0 0l3-3m-3 3l3 3"></path>
                        <rect x="2" y="4" width="20" height="16" rx="2" stroke-width="2"></rect>
                    </svg>
                    <span>Buat Nota Kredit</span>
                </a>
                @endaccessRoute
            @endif
        </div>
    </div>

    {{-- Progress Stepper 6 Langkah --}}
    <div class="bg-white border border-gray-200 rounded-2xl p-5 shadow-xs">
        <div class="grid grid-cols-2 md:grid-cols-6 gap-3 text-xs">
            <div class="space-y-1">
                <div class="font-bold text-[#334155] flex items-center gap-1.5">
                    <span>✓</span> <span>1. SO Dibuat</span>
                </div>
                <div class="text-[11px] text-gray-400">
                    {{ $primarySO?->so_number ?? '-' }}
                </div>
            </div>

            <div class="space-y-1">
                <div class="font-bold text-[#334155] flex items-center gap-1.5">
                    <span>✓</span> <span>2. Diapprove</span>
                </div>
                <div class="text-[11px] text-gray-400">
                    Disetujui
                </div>
            </div>

            <div class="space-y-1">
                <div class="font-bold text-[#334155] flex items-center gap-1.5">
                    <span>✓</span> <span>3. DO Gudang</span>
                </div>
                <div class="text-[11px] text-gray-400">
                    Teralokasi
                </div>
            </div>

            <div class="space-y-1">
                <div class="font-bold text-[#334155] flex items-center gap-1.5">
                    <span>✓</span> <span>4. Surat Jalan</span>
                </div>
                <div class="text-[11px] text-gray-400">
                    {{ $suratJalans->pluck('sj_number')->implode(', ') }}
                </div>
            </div>

            <div class="space-y-1">
                <div class="font-bold text-[#334155] flex items-center gap-1.5">
                    <span>✓</span> <span>5. Terkirim</span>
                </div>
                <div class="text-[11px] text-gray-400">
                    Selesai
                </div>
            </div>

            <div class="space-y-1 border-l-2 md:border-l-0 pl-2 md:pl-0 border-[#334155]">
                <div class="font-black text-gray-900 flex items-center gap-1.5">
                    <span class="w-2 h-2 rounded-full bg-[#334155]"></span> <span>6. Faktur</span>
                </div>
                <div class="text-[11px] font-semibold text-emerald-700">
                    {{ $invoice->status_label ?? $invoice->status }}
                </div>
            </div>
        </div>
    </div>

    {{-- Detail Tagihan & Ringkasan Keuangan --}}
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">

        {{-- Kartu Info Pelanggan & Pajak --}}
        <div class="md:col-span-2 bg-white border border-gray-200 rounded-2xl p-5 shadow-xs space-y-4">
            <h2 class="text-sm font-bold text-gray-900 pb-2 border-b border-gray-100 flex items-center justify-between">
                <span>Penagihan & Pajak</span>
                <span class="text-xs font-semibold px-2 py-0.5 bg-gray-100 text-gray-700 rounded">
                    @if($invoice->ppn_exempt_reason)
                        PPN 0%: {{ $invoice->ppn_exempt_reason }}
                    @else
                        Tipe Pajak: {{ $invoice->tipe_pajak ?? 'None' }}
                    @endif
                </span>
            </h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
                <div class="space-y-1">
                    <span class="text-gray-400 block text-[11px]">Ditagih ke:</span>
                    <span class="font-bold text-gray-800 text-sm block">{{ $invoice->customer_name }}</span>
                    <span class="text-gray-500 block">Telp: {{ $invoice->customer_phone ?? '-' }}</span>
                </div>

                <div class="space-y-1">
                    <span class="text-gray-400 block text-[11px]">Cabang Penerbit:</span>
                    <span class="font-bold text-gray-800 text-sm block">{{ $invoice->cabang->nama ?? 'Pusat' }}</span>
                    <span class="text-gray-500 block">{{ $invoice->cabang->alamat ?? '-' }}</span>
                </div>

                <div class="space-y-1">
                    <span class="text-gray-400 block text-[11px]">Tanggal Jatuh Tempo:</span>
                    <span class="font-semibold {{ $isOverdue ? 'text-red-600 font-bold' : 'text-gray-800' }} block">
                        {{ $invoice->due_date ? \Carbon\Carbon::parse($invoice->due_date)->format('d F Y') : '-' }}
                    </span>
                </div>

                <div class="space-y-1">
                    <span class="text-gray-400 block text-[11px]">Surat Jalan Terkait:</span>
                    <div class="flex flex-wrap gap-1">
                        @foreach($suratJalans as $sj)
                            <a href="{{ route('penjualan.sj.show', $sj->id) }}" class="text-[#334155] font-bold hover:underline">
                                {{ $sj->sj_number }}
                            </a>
                        @endforeach
                    </div>
                </div>

                <div class="space-y-1">
                    <span class="text-gray-400 block text-[11px]">No. Faktur Pajak:</span>
                    <span class="font-bold {{ filled($invoice->tax_invoice_number) ? 'text-emerald-700 font-mono' : 'text-gray-400 italic' }} text-sm block">
                        {{ $invoice->tax_invoice_number ?? 'Belum diisi' }}
                    </span>
                </div>
            </div>
        </div>

        {{-- Kartu Ringkasan Pembayaran --}}
        <div class="bg-white border border-gray-200 rounded-2xl p-5 shadow-xs space-y-4">
            <h2 class="text-sm font-bold text-gray-900 pb-2 border-b border-gray-100">
                Ringkasan Pembayaran
            </h2>

            <div class="space-y-2 text-xs">
                <div class="flex justify-between text-gray-600">
                    <span>DPP (Dasar Pengenaan Pajak)</span>
                    <span class="font-semibold text-gray-900">Rp {{ number_format((float)$invoice->dpp, 0, ',', '.') }}</span>
                </div>
                @if($invoice->hasShippingInDpp())
                    <div class="flex justify-between text-gray-600 pl-3">
                        <span>termasuk Ongkos Kirim</span>
                        <span class="font-semibold text-gray-900">Rp {{ number_format((float)$invoice->shipping_dpp, 0, ',', '.') }}</span>
                    </div>
                @endif

                @if((float)$invoice->tax > 0)
                    {{-- DPP Nilai Lain = 11/12 × DPP; PPN 12% × Nilai Lain (efektif 11%). Dipakai untuk Faktur Pajak. --}}
                    <div class="flex justify-between text-gray-600">
                        <span>DPP Nilai Lain (11/12)</span>
                        <span class="font-semibold text-gray-900">Rp {{ number_format((float)$invoice->dpp * 11 / 12, 0, ',', '.') }}</span>
                    </div>

                    <div class="flex justify-between text-gray-600">
                        <span>PPN (12% × DPP Nilai Lain)</span>
                        <span class="font-semibold text-gray-900">Rp {{ number_format((float)$invoice->tax, 0, ',', '.') }}</span>
                    </div>
                @else
                    <div class="flex justify-between text-gray-600">
                        <span>PPN ({{ (int)$invoice->ppn_rate }}%)</span>
                        <span class="font-semibold text-gray-900">Rp {{ number_format((float)$invoice->tax, 0, ',', '.') }}</span>
                    </div>
                @endif

                <div class="flex justify-between text-gray-600">
                    <span>Biaya Lain / Ongkos Kirim</span>
                    <span class="font-semibold text-gray-900">Rp {{ number_format((float)$invoice->other_fee_total, 0, ',', '.') }}</span>
                </div>

                <div class="pt-2 border-t border-gray-100 flex justify-between items-center text-sm">
                    <span class="font-bold text-gray-900">Total Tagihan (Bruto)</span>
                    <span class="font-black text-gray-900 text-base">
                        Rp {{ number_format((float)$invoice->total, 0, ',', '.') }}
                    </span>
                </div>

                @if(($creditNoteTotal ?? 0) > 0)
                    <div class="flex justify-between items-start gap-2 text-xs text-amber-700">
                        <span>
                            Nota Kredit (Terbit)
                            @if(isset($issuedCreditNotes) && $issuedCreditNotes->isNotEmpty())
                                <span class="block text-[11px] text-gray-500 font-normal">
                                    {{ $issuedCreditNotes->pluck('credit_note_number')->implode(', ') }}
                                </span>
                            @endif
                        </span>
                        <span class="font-bold whitespace-nowrap">
                            - Rp {{ number_format((float)$creditNoteTotal, 0, ',', '.') }}
                        </span>
                    </div>

                    <div class="flex justify-between items-center text-xs">
                        <span class="font-semibold text-gray-700">Tagihan Bersih (Netto)</span>
                        <span class="font-bold text-gray-900">
                            Rp {{ number_format((float)$netTotal, 0, ',', '.') }}
                        </span>
                    </div>
                @endif

                <div class="pt-2 border-t border-dashed border-gray-200 flex justify-between items-center text-xs">
                    <span class="text-gray-500">Sudah Dibayar</span>
                    <span class="font-bold text-emerald-700">Rp {{ number_format((float)$paidAmount, 0, ',', '.') }}</span>
                </div>

                <div class="flex justify-between items-center text-xs">
                    <span class="font-bold text-gray-700">Sisa Tagihan (Bersih)</span>
                    <span class="font-black {{ $remainingAmount > 0 ? 'text-red-600 text-sm' : 'text-emerald-700' }}">
                        Rp {{ number_format((float)$remainingAmount, 0, ',', '.') }}
                    </span>
                </div>
            </div>
        </div>
    </div>

    {{-- Tabel Rincian Item Tagihan --}}
    <div class="bg-white border border-gray-200 rounded-2xl shadow-xs overflow-hidden">
        <div class="p-5 border-b border-gray-100 flex items-center justify-between">
            <div>
                <h2 class="text-base font-bold text-gray-900">Barang</h2>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-sm">
                <thead>
                    <tr class="bg-gray-50/75 border-b border-gray-200 text-[11px] font-bold text-gray-500">
                        <th class="px-5 py-3 w-12 text-center">No</th>
                        <th class="px-4 py-3">Produk</th>
                        <th class="px-4 py-3 text-right">Kuantitas</th>
                        <th class="px-4 py-3 text-right">Harga Satuan</th>
                        <th class="px-4 py-3 text-right">Diskon</th>
                        <th class="px-4 py-3 text-right">DPP</th>
                        <th class="px-4 py-3 text-right">PPN</th>
                        <th class="px-5 py-3 text-right">Subtotal</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 text-xs">
                    @forelse($invoice->invoiceItem as $index => $item)
                        <tr class="hover:bg-gray-50/40">
                            <td class="px-5 py-3 text-center text-gray-400 font-medium">{{ $index + 1 }}</td>
                            <td class="px-4 py-3">
                                <span class="font-bold text-gray-800 block">{{ $item->product->name ?? 'Produk' }}</span>
                                <span class="text-gray-400 text-[11px] font-mono">{{ $item->product->sku ?? '-' }}</span>
                            </td>
                            <td class="px-4 py-3 text-right font-bold text-gray-900">
                                {{ (int)$item->quantity }} {{ $item->product->uom->abbreviation ?? 'pcs' }}
                            </td>
                            <td class="px-4 py-3 text-right text-gray-700">
                                Rp {{ number_format((float)$item->price, 0, ',', '.') }}
                            </td>
                            <td class="px-4 py-3 text-right text-gray-500">
                                {{ (float)$item->discount > 0 ? (float)$item->discount . '%' : '-' }}
                            </td>
                            <td class="px-4 py-3 text-right text-gray-800 font-medium">
                                Rp {{ number_format((float)$item->subtotal, 0, ',', '.') }}
                            </td>
                            <td class="px-4 py-3 text-right text-gray-600">
                                Rp {{ number_format((float)$item->tax_amount, 0, ',', '.') }}
                            </td>
                            <td class="px-5 py-3 text-right font-black text-gray-900">
                                Rp {{ number_format((float)$item->total, 0, ',', '.') }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-5 py-8 text-center text-gray-400 text-xs">
                                Belum ada barang di invoice ini.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- Modal Isi No. Faktur Pajak --}}
    @accessRoute('penjualan.invoices.updateTaxNumber')
    <div id="taxNumberModal" class="{{ $errors->has('tax_invoice_number') ? '' : 'hidden' }} fixed inset-0 z-50 overflow-y-auto bg-gray-900/60 backdrop-blur-xs flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl space-y-4">
            <div class="flex items-center justify-between pb-3 border-b border-gray-100">
                <h3 class="text-base font-bold text-gray-900">No. Faktur Pajak</h3>
                <button type="button" onclick="document.getElementById('taxNumberModal').classList.add('hidden')" class="text-gray-400 hover:text-gray-600">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12" stroke-width="2" stroke-linecap="round"></path></svg>
                </button>
            </div>

            <form method="POST" action="{{ route('penjualan.invoices.updateTaxNumber', $invoice->id) }}" class="space-y-4">
                @csrf
                <div>
                    <label for="tax_invoice_number" class="block text-xs font-semibold text-gray-700 mb-1">
                        No. Faktur Pajak
                    </label>
                    <input
                        type="text"
                        name="tax_invoice_number"
                        id="tax_invoice_number"
                        value="{{ old('tax_invoice_number', $invoice->tax_invoice_number) }}"
                        placeholder="010.000-26.12345678"
                        class="w-full px-3 py-2 border rounded-xl text-sm font-mono {{ $errors->has('tax_invoice_number') ? 'border-red-500 bg-red-50/50' : 'border-gray-300' }} focus:outline-none focus:border-[#334155]"
                    >
                    @if($errors->has('tax_invoice_number'))
                        <p class="text-xs text-red-600 font-semibold mt-1">
                            {{ $errors->first('tax_invoice_number') }}
                        </p>
                    @endif
                    <p class="text-[11px] text-gray-400 mt-1">
                        16 digit. Kosongkan untuk menghapus.
                    </p>
                </div>

                <div class="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        onclick="document.getElementById('taxNumberModal').classList.add('hidden')"
                        class="px-4 py-2 border border-gray-200 text-gray-600 rounded-xl text-xs font-bold hover:bg-gray-50 transition"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        class="px-5 py-2 bg-[#334155] hover:bg-[#0f172a] text-white rounded-xl text-xs font-bold shadow-xs transition"
                    >
                        Simpan
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endaccessRoute


    @if(($canCancel ?? false) && ! $isCancelled)
    <div id="cancelInvoiceModal" class="{{ $errors->cancelInvoice->any() ? '' : 'hidden' }} fixed inset-0 z-50 overflow-y-auto bg-gray-900/60 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="cancelInvoiceTitle">
        <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl space-y-4">
            <div class="flex items-center justify-between pb-3 border-b border-gray-100">
                <h3 id="cancelInvoiceTitle" class="text-base font-bold text-gray-900">Batalkan faktur {{ $invoice->invoice_number }}?</h3>
                <button type="button" onclick="document.getElementById('cancelInvoiceModal').classList.add('hidden')" class="p-1 text-gray-500 hover:text-gray-700" aria-label="Tutup">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path d="M6 18L18 6M6 6l12 12" stroke-width="2" stroke-linecap="round"></path></svg>
                </button>
            </div>

            @if($cancelBlocker)
                <p class="text-sm text-gray-800">{{ $cancelBlocker }}</p>
                <div class="flex justify-end">
                    <button type="button" onclick="document.getElementById('cancelInvoiceModal').classList.add('hidden')" class="px-4 py-2 border border-gray-200 text-gray-700 rounded-xl text-xs font-bold hover:bg-gray-50">Tutup</button>
                </div>
            @else
                <ul class="text-xs text-gray-700 space-y-1 list-disc pl-4">
                    <li>Jurnal penjualan, PPN, dan piutang dibalik dengan tanggal faktur ini.</li>
                    <li>Faktur tetap tersimpan dengan status Dibatalkan.</li>
                    <li>Surat Jalan tidak diubah dan bisa difakturkan ulang.</li>
                </ul>
                @if(filled($invoice->tax_invoice_number))
                    <p class="text-xs font-semibold text-amber-800 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2">
                        Faktur pajak {{ $invoice->tax_invoice_number }} sudah diisi. Batalkan juga faktur pajaknya di e-Faktur/Coretax.
                    </p>
                @endif
                <form method="POST" action="{{ route('penjualan.invoices.cancel', $invoice) }}" class="space-y-4">
                    @csrf
                    <div>
                        <label for="cancel_reason" class="block text-xs font-semibold text-gray-700 mb-1">Alasan pembatalan</label>
                        <textarea id="cancel_reason" name="reason" rows="3" required minlength="10" maxlength="500"
                            placeholder="Mis. salah tanggal, seharusnya 12 Des"
                            class="w-full px-3 py-2 border rounded-xl text-sm {{ $errors->cancelInvoice->has('reason') ? 'border-red-500 bg-red-50/50' : 'border-gray-300' }} focus:outline-none focus:border-[#334155]">{{ old('reason') }}</textarea>
                        @if($errors->cancelInvoice->has('reason'))
                            <p class="text-xs text-red-700 font-semibold mt-1" role="alert">{{ $errors->cancelInvoice->first('reason') }}</p>
                        @else
                            <p class="text-[11px] text-gray-600 mt-1">Minimal 10 karakter. Alasan dan nama Anda tercatat di faktur.</p>
                        @endif
                    </div>
                    <div class="flex justify-end gap-2">
                        <button type="button" onclick="document.getElementById('cancelInvoiceModal').classList.add('hidden')" class="min-h-10 px-4 py-2 border border-gray-200 text-gray-700 rounded-xl text-xs font-bold hover:bg-gray-50">Kembali</button>
                        <button type="submit" class="min-h-10 px-5 py-2 bg-red-700 hover:bg-red-800 text-white rounded-xl text-xs font-bold">Batalkan Faktur</button>
                    </div>
                </form>
            @endif
        </div>
    </div>
    @endif

</div>
@endsection
