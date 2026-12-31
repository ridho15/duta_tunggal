@extends('layouts.app')

@section('title', "Detail Nota Kredit {$creditNote->credit_note_number} – Duta Tunggal ERP")

@section('content')
@php
    // Retur net sales (periode sama): nomor pajak yang diisi adalah FP Pengganti untuk Invoice Pengganti, bukan Nota Retur.
    // Draf: dinilai dari tanggal (retur sebulan dengan invoice); sudah terbit: dari tandanya.
    $isNetSales = $creditNote->isIssued() || $creditNote->isVoid()
        ? (bool) $creditNote->net_sales
        : ($creditNote->invoice && app(\App\Services\CreditNoteService::class)->qualifiesForNetSales($creditNote, $creditNote->invoice));
    $taxDocLabel = $isNetSales ? 'No. FP Pengganti' : 'No. Nota Retur Pajak';
@endphp
<div class="space-y-6" x-data="{ showIssueModal: {{ $errors->hasAny(['excess_settlement', 'refund_coa_id', 'refund_note']) ? 'true' : 'false' }}, showTaxDocModal: false, showVoidModal: false }">
    {{-- Header & Aksi --}}
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-xs font-semibold text-gray-500 mb-1">
                <a href="{{ route('penjualan.credit-notes.index') }}" class="hover:text-gray-700 transition">Nota Kredit</a>
                <span class="text-gray-300">/</span>
                <span class="text-[#15803d] font-mono">{{ $creditNote->credit_note_number }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <h1 class="text-xl font-semibold text-gray-900">{{ $creditNote->credit_note_number }}</h1>
                @php
                    $typeBadge = match ($creditNote->type) {
                        \App\Models\CreditNote::TYPE_CANCELLATION => ['bg' => 'bg-rose-50', 'text' => 'text-rose-700', 'border' => 'border-rose-200', 'label' => 'Pembatalan Invoice'],
                        \App\Models\CreditNote::TYPE_RETURN => ['bg' => 'bg-amber-50', 'text' => 'text-amber-800', 'border' => 'border-amber-200', 'label' => 'Retur Barang'],
                        \App\Models\CreditNote::TYPE_CORRECTION => ['bg' => 'bg-blue-50', 'text' => 'text-blue-700', 'border' => 'border-blue-200', 'label' => 'Koreksi Sebagian'],
                        default => ['bg' => 'bg-gray-50', 'text' => 'text-gray-700', 'border' => 'border-gray-200', 'label' => $creditNote->type],
                    };

                    $statusBadge = match ($creditNote->status) {
                        \App\Models\CreditNote::STATUS_ISSUED => ['bg' => 'bg-emerald-50', 'text' => 'text-emerald-700', 'border' => 'border-emerald-200', 'label' => 'Terbit (Issued)'],
                        \App\Models\CreditNote::STATUS_VOID => ['bg' => 'bg-rose-50', 'text' => 'text-rose-700', 'border' => 'border-rose-200', 'label' => 'Dibatalkan (Void)'],
                        default => ['bg' => 'bg-amber-50', 'text' => 'text-amber-700', 'border' => 'border-amber-200', 'label' => 'Draf'],
                    };
                @endphp
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold border {{ $typeBadge['bg'] }} {{ $typeBadge['text'] }} {{ $typeBadge['border'] }}">
                    {{ $typeBadge['label'] }}
                </span>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold border {{ $statusBadge['bg'] }} {{ $statusBadge['text'] }} {{ $statusBadge['border'] }}">
                    {{ $statusBadge['label'] }}
                </span>
            </div>
            <p class="text-xs text-gray-500 mt-1">
                Dibuat tanggal {{ $creditNote->credit_date ? \Carbon\Carbon::parse($creditNote->credit_date)->translatedFormat('d F Y') : '-' }}
                oleh <span class="font-semibold text-gray-700">{{ $creditNote->createdBy->name ?? 'Sistem' }}</span>
                @if ($creditNote->isIssued())
                    • Diterbitkan oleh <span class="font-semibold text-emerald-800">{{ $creditNote->issuedBy->name ?? 'Admin' }}</span> pada {{ $creditNote->issued_at ? \Carbon\Carbon::parse($creditNote->issued_at)->translatedFormat('d M Y H:i') : '-' }}
                @elseif ($creditNote->isVoid())
                    • <span class="font-bold text-rose-700">Dibatalkan (Void)</span> oleh <span class="font-semibold text-rose-800">{{ $creditNote->voidedBy->name ?? 'Admin' }}</span> pada {{ $creditNote->voided_at ? \Carbon\Carbon::parse($creditNote->voided_at)->translatedFormat('d M Y H:i') : '-' }} · Alasan: "{{ $creditNote->void_reason }}"
                @endif
            </p>
            <x-ui.created-at variant="line" class="mt-0.5" :model="$creditNote" />
        </div>

        {{-- Action Buttons --}}
        <div class="flex flex-wrap items-center gap-2">
            <a
                href="{{ route('penjualan.credit-notes.index') }}"
                class="px-3 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-semibold rounded-lg transition"
            >
                Kembali
            </a>

            {{-- Tombol Cetak PDF --}}
            @accessRoute('penjualan.credit-notes.pdf')
            <a
                href="{{ route('penjualan.credit-notes.pdf', $creditNote->id) }}"
                target="_blank"
                class="inline-flex items-center gap-1.5 px-3 py-2 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 text-sm font-semibold rounded-lg shadow-sm transition"
            >
                <svg class="w-4 h-4 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                </svg>
                Cetak PDF
            </a>
            @endaccessRoute

            {{-- Invoice Pengganti netto (retur net sales periode sama): <invoice>-01, tanpa baris retur --}}
            @if ($creditNote->net_sales && $creditNote->isIssued() && $creditNote->replacement_number)
            @accessRoute('penjualan.credit-notes.replacementPdf')
            <a
                href="{{ route('penjualan.credit-notes.replacementPdf', $creditNote->id) }}"
                target="_blank"
                title="Invoice netto tanpa baris retur, untuk dikirim ke customer"
                class="inline-flex items-center gap-1.5 px-3 py-2 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 text-sm font-semibold rounded-lg shadow-sm transition"
            >
                <svg class="w-4 h-4 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                </svg>
                Cetak Invoice Pengganti
            </a>
            @endaccessRoute
            @endif

            {{-- Aksi Draf --}}
            @if ($creditNote->isDraft())
                {{-- Tombol Terbitkan --}}
                @accessRoute('penjualan.credit-notes.issue')
                <button
                    type="button"
                    @click="showIssueModal = true"
                    class="inline-flex items-center gap-1.5 px-4 py-2 bg-[#15803d] hover:bg-[#166534] text-white text-sm font-semibold rounded-lg shadow-sm transition active:scale-[0.98]"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    Terbitkan Nota Kredit
                </button>
                @else
                <p class="text-sm text-gray-700">Menunggu diterbitkan oleh Sales Manager, Finance Manager, Owner, atau peran yang ditunjuk.</p>
                @endaccessRoute

                {{-- Hapus Draf --}}
                @accessRoute('penjualan.credit-notes.destroy')
                <button
                    type="button"
                    @click="$dispatch('open-modal-delete-credit-note', { action: '{{ route('penjualan.credit-notes.destroy', $creditNote->id) }}' })"
                    class="p-2 text-rose-600 hover:bg-rose-50 rounded-lg transition"
                    title="Hapus Draf"
                >
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                    </svg>
                </button>
                @endaccessRoute
            @else
                {{-- Tombol Ubah Faktur Pajak Retur --}}
                @if(!$creditNote->isVoid())
                    @accessRoute('penjualan.credit-notes.updateTaxDocument')
                    <button
                        type="button"
                        @click="showTaxDocModal = true"
                        class="inline-flex items-center gap-1.5 px-3 py-2 bg-gray-50 border border-gray-300 hover:bg-gray-100 text-gray-700 text-sm font-semibold rounded-lg transition"
                    >
                        <svg class="w-4 h-4 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                        </svg>
                        No. Faktur Pajak Retur
                    </button>
                    @endaccessRoute

                    @if(auth()->user() && (\App\Support\MenuAccess::isSuper(auth()->user()) || auth()->user()->hasRole(['Super Admin', 'Finance Manager', 'Director']) || (method_exists(auth()->user(), 'canManageAllCabang') && auth()->user()->canManageAllCabang())))
                        @accessRoute('penjualan.credit-notes.void')
                        <button
                            type="button"
                            @click="showVoidModal = true"
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white text-sm font-semibold rounded-lg shadow-sm transition active:scale-[0.98]"
                            title="Batalkan / Void Nota Kredit Terbit (Super Admin / Finance Manager)"
                        >
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            Void Nota Kredit
                        @endaccessRoute
                        </button>
                    @endif
                @endif
            @endif
        </div>
    </div>


    {{-- Visual 2-Step Workflow Stepper --}}
    <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-5">
        <div class="flex items-center justify-between max-w-xl mx-auto">
            {{-- Step 1: Draf --}}
            <div class="flex flex-col items-center flex-1">
                <div class="w-9 h-9 rounded-full bg-[#15803d] text-white flex items-center justify-center font-bold text-sm shadow-sm ring-4 ring-emerald-50">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                    </svg>
                </div>
                <span class="text-xs font-bold text-gray-900 mt-2">1. Draf</span>
                
            </div>

            {{-- Divider Bar --}}
            <div class="h-1 flex-1 mx-4 {{ $creditNote->isIssued() ? 'bg-[#15803d]' : 'bg-gray-200' }} rounded"></div>

            {{-- Step 2: Terbit (Issued) --}}
            <div class="flex flex-col items-center flex-1">
                <div class="w-9 h-9 rounded-full {{ $creditNote->isIssued() ? 'bg-[#15803d] text-white ring-4 ring-emerald-50' : 'bg-gray-200 text-gray-500' }} flex items-center justify-center font-bold text-sm shadow-sm">
                    @if ($creditNote->isIssued())
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                        </svg>
                    @else
                        2
                    @endif
                </div>
                <span class="text-xs font-bold {{ $creditNote->isIssued() ? 'text-gray-900' : 'text-gray-500' }} mt-2">2. Terbit & Terjurnal</span>
                
            </div>
        </div>
    </div>

    {{-- 3 Kartu Parameter Finansial --}}
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        {{-- Total Nilai Nota Kredit --}}
        <div class="bg-white rounded-xl border border-gray-200 p-5 shadow-sm">
            <span class="text-xs font-bold text-gray-500">Total Nilai Nota Kredit</span>
            <div class="mt-2 text-2xl font-black text-gray-900">
                Rp {{ number_format((float) $creditNote->total, 0, ',', '.') }}
            </div>
            <div class="mt-2 text-xs text-gray-500 space-y-0.5">
                <div class="flex justify-between">
                    <span>DPP (Subtotal):</span>
                    <span class="font-semibold text-gray-700">Rp {{ number_format((float) $creditNote->subtotal, 0, ',', '.') }}</span>
                </div>
                @if ((float) $creditNote->tax_amount > 0)
                    {{-- DPP Nilai Lain = 11/12 × DPP, untuk Faktur Pajak Pengganti/Retur --}}
                    <div class="flex justify-between">
                        <span>DPP Nilai Lain (11/12):</span>
                        <span class="font-semibold text-gray-700">Rp {{ number_format((float) $creditNote->subtotal * 11 / 12, 0, ',', '.') }}</span>
                    </div>
                @endif
                <div class="flex justify-between">
                    <span>PPN Reversal{{ (float) $creditNote->tax_amount > 0 ? ' (12% × DPP Nilai Lain)' : '' }}:</span>
                    <span class="font-semibold text-gray-700">Rp {{ number_format((float) $creditNote->tax_amount, 0, ',', '.') }}</span>
                </div>
                @if ((float) $creditNote->other_fee_amount > 0)
                    <div class="flex justify-between">
                        <span>Biaya Pengiriman:</span>
                        <span class="font-semibold text-gray-700">Rp {{ number_format((float) $creditNote->other_fee_amount, 0, ',', '.') }}</span>
                    </div>
                @endif
            </div>
        </div>

        {{-- Alokasi Potong Piutang --}}
        <div class="bg-white rounded-xl border border-emerald-200 p-5 shadow-sm bg-gradient-to-br from-emerald-50/30 to-white">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-emerald-800">Potong Piutang</span>
                <span class="text-xs px-2 py-0.5 rounded font-bold {{ $creditNote->isIssued() ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-100 text-gray-600' }}">
                    {{ $creditNote->isIssued() ? 'Tereksekusi' : 'Estimasi' }}
                </span>
            </div>
            <div class="mt-2 text-2xl font-black text-emerald-900">
                @if ($creditNote->isIssued())
                    Rp {{ number_format((float) $creditNote->applied_to_ar, 0, ',', '.') }}
                @else
                    Rp {{ number_format((float) ($impact['apply_to_ar'] ?? 0), 0, ',', '.') }}
                @endif
            </div>
            <p class="mt-2 text-xs text-emerald-700">
                Mengurangi piutang <strong class="font-mono">{{ $creditNote->invoice->invoice_number }}</strong>.
            </p>
        </div>

        {{-- Kelebihan di atas piutang: saldo customer atau uang dikembalikan --}}
        @php
            $isRefund = $creditNote->excess_settlement === \App\Models\CreditNote::SETTLEMENT_REFUND;
            $excessTitle = match (true) {
                ! $creditNote->isIssued() && ! $creditNote->isVoid() => 'Kelebihan',
                $isRefund => 'Uang Dikembalikan',
                default => 'Saldo Customer',
            };
            $excessAmount = $creditNote->isDraft()
                ? (float) ($impact['excess'] ?? 0)
                : (float) $creditNote->applied_to_deposit + (float) $creditNote->applied_to_refund;
        @endphp
        <div class="bg-white rounded-xl border border-blue-200 p-5 shadow-sm bg-gradient-to-br from-blue-50/30 to-white">
            <div class="flex items-center justify-between">
                <span class="text-xs font-bold text-blue-800">{{ $excessTitle }}</span>
                <span class="text-xs px-2 py-0.5 rounded font-bold {{ $creditNote->isIssued() ? 'bg-blue-100 text-blue-800' : 'bg-gray-100 text-gray-600' }}">
                    {{ $creditNote->isIssued() ? 'Tereksekusi' : 'Estimasi' }}
                </span>
            </div>
            <div class="mt-2 text-2xl font-black text-blue-900">
                Rp {{ number_format($excessAmount, 0, ',', '.') }}
            </div>
            <p class="mt-2 text-xs text-blue-700">
                @if ($creditNote->isDraft())
                    {{ $excessAmount > 0 ? 'Dipilih saat terbit: kembalikan uang atau saldo customer.' : 'Tidak ada kelebihan.' }}
                @elseif ($isRefund)
                    Dari {{ $creditNote->refundCoa?->code }} {{ $creditNote->refundCoa?->name }}@if ($creditNote->refund_note) · {{ $creditNote->refund_note }}@endif
                @else
                    Masuk saldo deposit customer.
                @endif
            </p>
        </div>
    </div>

    {{-- Informasi Dokumen & Referensi --}}
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- Kolom Kiri: Metadata Dokumen --}}
        <div class="lg:col-span-2 bg-white rounded-xl border border-gray-200 shadow-sm p-6 space-y-4">
            <h2 class="text-base font-bold text-gray-900 border-b border-gray-100 pb-3 flex items-center justify-between">
                <span>Rincian Dokumen & Referensi</span>
                <span class="text-xs font-normal text-gray-400">ID: {{ $creditNote->id }}</span>
            </h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
                <div>
                    <span class="text-gray-400 block font-semibold mb-0.5">Customer:</span>
                    <span class="text-gray-900 font-bold text-sm block">{{ $creditNote->customer->name ?? '-' }}</span>
                    <span class="text-gray-500 font-mono">{{ $creditNote->customer->code ?? '' }}</span>
                </div>
                <div>
                    <span class="text-gray-400 block font-semibold mb-0.5">Invoice:</span>
                    <a
                        href="{{ route('penjualan.invoices.show', $creditNote->invoice_id) }}"
                        class="text-[#15803d] font-bold text-sm font-mono hover:underline inline-flex items-center gap-1"
                    >
                        {{ $creditNote->invoice->invoice_number ?? '-' }}
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                        </svg>
                    </a>
                    <span class="text-gray-500 block">Total Faktur: Rp {{ number_format((float) ($creditNote->invoice->total ?? 0), 0, ',', '.') }}</span>
                </div>
                @if ($creditNote->customerReturn)
                    <div>
                        <span class="text-gray-400 block font-semibold mb-0.5">Retur:</span>
                        <a
                            href="{{ route('penjualan.returns.show', $creditNote->customer_return_id) }}"
                            class="text-amber-800 font-bold text-sm font-mono hover:underline inline-flex items-center gap-1"
                        >
                            {{ $creditNote->customerReturn->return_number }}
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
                            </svg>
                        </a>
                    </div>
                @endif
                @if ($isNetSales)
                    <div>
                        <span class="text-gray-400 block font-semibold mb-0.5">Invoice Pengganti:</span>
                        <span class="font-mono text-gray-800 font-semibold">{{ $creditNote->replacement_number ?: 'Terbit setelah Nota Kredit diterbitkan' }}</span>
                        <span class="block text-xs text-gray-500 mt-0.5">Retur periode yang sama: mengurangi akun Penjualan (net sales).</span>
                    </div>
                @endif
                <div>
                    <span class="text-gray-400 block font-semibold mb-0.5">{{ $taxDocLabel }}:</span>
                    <span class="font-mono text-gray-800 font-semibold">
                        {{ $creditNote->tax_document_number ?: 'Belum diisi (Metadata Pajak)' }}
                    </span>
                    @if ($isNetSales && filled($creditNote->invoice?->tax_invoice_number))
                        <span class="block text-xs text-amber-700 mt-0.5">Faktur pajak invoice asal sudah terbit ({{ $creditNote->invoice->tax_invoice_number }}). Terbitkan FP pengganti di e-Faktur, lalu isi nomornya di sini.</span>
                    @endif
                </div>
            </div>

            <div class="pt-3 border-t border-gray-100">
                <span class="text-gray-400 block font-semibold text-xs mb-1">Alasan:</span>
                <p class="text-sm text-gray-800 bg-gray-50 p-3 rounded-lg border border-gray-200">
                    {{ $creditNote->reason }}
                </p>
            </div>
        </div>

        {{-- Kolom Kanan: Status Tagihan & Jejak Audit --}}
        <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-6 space-y-4">
            <h2 class="text-base font-bold text-gray-900 border-b border-gray-100 pb-3">
                Tagihan & Audit
            </h2>

            <div class="space-y-3 text-xs">
                @if ($ar)
                    <div class="bg-gray-50 p-3 rounded-lg space-y-1.5 border border-gray-200">
                        <div class="font-bold text-gray-700 text-[11px]">Posisi Piutang Faktur</div>
                        <div class="flex justify-between">
                            <span class="text-gray-500">Nilai Tagihan Faktur:</span>
                            <span class="font-bold text-gray-800">Rp {{ number_format((float) $ar->total, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-500">Sudah Dibayar:</span>
                            <span class="font-bold text-emerald-700">Rp {{ number_format((float) $ar->paid, 0, ',', '.') }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-500">Sisa Piutang:</span>
                            <span class="font-bold text-amber-700">Rp {{ number_format((float) $ar->remaining, 0, ',', '.') }}</span>
                        </div>
                    </div>
                @endif

                <div class="space-y-2 pt-2 text-gray-600">
                    <div class="flex justify-between">
                        <span class="text-gray-400">Dibuat Oleh:</span>
                        <span class="font-semibold text-gray-800">{{ $creditNote->createdBy->name ?? '-' }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-gray-400">Waktu Dibuat:</span>
                        <span class="font-medium">{{ $creditNote->created_at ? $creditNote->created_at->translatedFormat('d M Y H:i') : '-' }}</span>
                    </div>
                    @if ($creditNote->isIssued())
                        <div class="flex justify-between">
                            <span class="text-gray-400">Diterbitkan Oleh:</span>
                            <span class="font-semibold text-emerald-800">{{ $creditNote->issuedBy->name ?? '-' }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-gray-400">Waktu Terbit:</span>
                            <span class="font-medium text-emerald-700">{{ $creditNote->issued_at ? \Carbon\Carbon::parse($creditNote->issued_at)->translatedFormat('d M Y H:i') : '-' }}</span>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- Tabel Rincian Item --}}
    <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
        <div class="p-4 bg-gray-50/70 border-b border-gray-200 flex items-center justify-between">
            <h2 class="text-sm font-bold text-gray-900">
                Barang
            </h2>
            <span class="text-xs text-gray-500 font-medium">
                {{ formatNumber($creditNote->items->count()) }} baris item
            </span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm text-gray-600">
                <thead class="bg-gray-50 border-b border-gray-200 text-xs font-bold text-gray-500">
                    <tr>
                        <th class="py-3 px-4 text-center w-12">No</th>
                        <th class="py-3 px-4">Deskripsi / Produk</th>
                        <th class="py-3 px-4 text-right">Qty</th>
                        <th class="py-3 px-4 text-right">Harga Satuan</th>
                        <th class="py-3 px-4 text-right">DPP</th>
                        <th class="py-3 px-4 text-right">PPN</th>
                        <th class="py-3 px-4 text-right">Total</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200">
                    @forelse ($creditNote->items as $idx => $line)
                        <tr class="hover:bg-gray-50/70 transition">
                            <td class="py-3 px-4 text-center font-bold text-gray-400">{{ $idx + 1 }}</td>
                            <td class="py-3 px-4">
                                <div class="font-bold text-gray-900">
                                    {{ $line->product->name ?? ($line->description ?: 'Barang #' . $line->id) }}
                                </div>
                                @if ($line->product?->code)
                                    <div class="text-[11px] text-gray-400 font-mono">{{ $line->product->code }}</div>
                                @endif
                            </td>
                            <td class="py-3 px-4 text-right font-bold text-gray-900">
                                {{ number_format((float) $line->quantity, 2, ',', '.') }}
                                <span class="text-xs font-normal text-gray-500">{{ ($line->product?->uom?->abbreviation ?: $line->product?->uom?->name) ?? '' }}</span>
                            </td>
                            <td class="py-3 px-4 text-right font-medium text-gray-700">
                                Rp {{ number_format((float) $line->unit_price, 0, ',', '.') }}
                            </td>
                            <td class="py-3 px-4 text-right font-medium text-gray-800">
                                Rp {{ number_format((float) $line->subtotal, 0, ',', '.') }}
                            </td>
                            <td class="py-3 px-4 text-right font-medium text-gray-600">
                                Rp {{ number_format((float) $line->tax_amount, 0, ',', '.') }}
                            </td>
                            <td class="py-3 px-4 text-right font-extrabold text-gray-900">
                                Rp {{ number_format((float) $line->total, 0, ',', '.') }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="py-6 text-center text-gray-400">Belum ada barang.</td>
                        </tr>
                    @endforelse
                </tbody>
                <tfoot class="bg-gray-50 border-t-2 border-gray-200 font-bold text-gray-900 text-sm">
                    <tr>
                        <td colspan="4" class="py-3 px-4 text-right text-xs text-gray-600">Total Nilai Kredit:</td>
                        <td class="py-3 px-4 text-right font-bold">Rp {{ number_format((float) $creditNote->subtotal, 0, ',', '.') }}</td>
                        <td class="py-3 px-4 text-right font-bold">Rp {{ number_format((float) $creditNote->tax_amount, 0, ',', '.') }}</td>
                        <td class="py-3 px-4 text-right font-black text-base text-[#15803d]">Rp {{ number_format((float) $creditNote->total, 0, ',', '.') }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    {{-- Tab Jurnal Umum Akuntansi (Saat Dokumen Terbit) --}}
    @if ($creditNote->isIssued())
        <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
            <div class="p-4 bg-gray-50/70 border-b border-gray-200 flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <span class="p-1.5 bg-emerald-100 text-emerald-800 rounded-lg">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                        </svg>
                    </span>
                    <h2 class="text-sm font-bold text-gray-900">
                        Jurnal
                    </h2>
                </div>
                @php
                    $totalDebit = (float) $creditNote->journalEntries->sum('debit');
                    $totalCredit = (float) $creditNote->journalEntries->sum('credit');
                    $isBalanced = abs($totalDebit - $totalCredit) < 0.05 && $totalDebit > 0;
                @endphp
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-bold {{ $isBalanced ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' }}">
                    {{ $isBalanced ? '✓ Jurnal Seimbang (Balanced)' : 'Belum Seimbang' }}
                </span>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm text-gray-600">
                    <thead class="bg-gray-50 border-b border-gray-200 text-xs font-bold text-gray-500">
                        <tr>
                            <th class="py-3 px-4 w-32">Tanggal</th>
                            <th class="py-3 px-4 w-36">Kode Akun</th>
                            <th class="py-3 px-4">Nama Akun (COA)</th>
                            <th class="py-3 px-4">Keterangan</th>
                            <th class="py-3 px-4 text-right w-36">Debit</th>
                            <th class="py-3 px-4 text-right w-36">Kredit</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200">
                        @forelse ($creditNote->journalEntries as $journal)
                            <tr class="hover:bg-gray-50/70 transition">
                                <td class="py-2.5 px-4 font-mono text-xs text-gray-500">
                                    {{ $journal->date ? \Carbon\Carbon::parse($journal->date)->translatedFormat('d/m/Y') : '-' }}
                                </td>
                                <td class="py-2.5 px-4 font-mono font-bold text-gray-800 text-xs">
                                    {{ $journal->coa->code ?? ($journal->coa_code ?? '-') }}
                                </td>
                                <td class="py-2.5 px-4 font-medium text-gray-900">
                                    {{ $journal->coa->name ?? ($journal->coa_name ?? '-') }}
                                </td>
                                <td class="py-2.5 px-4 text-xs text-gray-500">
                                    {{ $journal->description }}
                                </td>
                                <td class="py-2.5 px-4 text-right font-mono font-bold text-gray-900">
                                    {{ (float) $journal->debit > 0 ? 'Rp ' . number_format((float) $journal->debit, 0, ',', '.') : '-' }}
                                </td>
                                <td class="py-2.5 px-4 text-right font-mono font-bold text-gray-900">
                                    {{ (float) $journal->credit > 0 ? 'Rp ' . number_format((float) $journal->credit, 0, ',', '.') : '-' }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="py-6 text-center text-gray-400">Belum ada jurnal.</td>
                            </tr>
                        @endforelse
                    </tbody>
                    <tfoot class="bg-gray-50 border-t-2 border-gray-200 font-bold text-gray-900 text-sm">
                        <tr>
                            <td colspan="4" class="py-3 px-4 text-right text-xs text-gray-600">Total Debit & Kredit:</td>
                            <td class="py-3 px-4 text-right font-mono font-black text-[#15803d]">Rp {{ number_format($totalDebit, 0, ',', '.') }}</td>
                            <td class="py-3 px-4 text-right font-mono font-black text-[#15803d]">Rp {{ number_format($totalCredit, 0, ',', '.') }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    @endif

    {{-- MODAL 1: Konfirmasi Penerbitan (Issue Modal) --}}
    @accessRoute('penjualan.credit-notes.issue')
    <div
        x-show="showIssueModal"
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        class="fixed inset-0 z-50 overflow-y-auto bg-black/50 backdrop-blur-sm flex items-center justify-center p-4"
        style="display: none;"
    >
        <div class="bg-white rounded-2xl max-w-lg w-full p-6 space-y-5 shadow-2xl" @click.outside="showIssueModal = false" x-data="{ settlement: @js(old('excess_settlement', '')) }">
            <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                <h3 class="text-base font-bold text-gray-900 flex items-center gap-2">
                    <span class="p-1.5 bg-emerald-100 text-emerald-800 rounded-lg">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                        </svg>
                    </span>
                    Terbitkan Nota Kredit
                </h3>
                <button type="button" @click="showIssueModal = false" class="text-gray-400 hover:text-gray-600">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            {{-- Ringkasan Dampak Finansial --}}
            <div class="bg-emerald-50/50 border border-emerald-200 rounded-xl p-4 text-xs space-y-2">
                <div class="font-bold text-emerald-900 text-[11px]">
                    Dampak
                </div>
                <div class="flex justify-between text-gray-600">
                    <span>Total Nilai Nota Kredit:</span>
                    <span class="font-extrabold text-gray-900">Rp {{ number_format((float) $creditNote->total, 0, ',', '.') }}</span>
                </div>
                <div class="flex justify-between text-gray-600">
                    <span>Mengurangi Piutang Invoice:</span>
                    <span class="font-bold text-emerald-800">
                        Rp {{ number_format((float) ($impact['apply_to_ar'] ?? $creditNote->applied_to_ar), 0, ',', '.') }}
                    </span>
                </div>
                @if (($impact['excess'] ?? 0) > 0)
                    <div class="flex justify-between text-blue-800 font-semibold">
                        <span x-text="settlement === 'refund' ? 'Dikembalikan ke customer:' : (settlement === 'deposit' ? 'Masuk saldo customer:' : 'Lebih dari sisa piutang:')"></span>
                        <span class="font-bold">Rp {{ number_format((float) $impact['excess'], 0, ',', '.') }}</span>
                    </div>
                @endif
                <div class="text-[11px] text-gray-500 pt-1 border-t border-emerald-100">
                    Setelah terbit, dokumen final dan jurnal langsung diposting.
                </div>
            </div>

            <form method="POST" action="{{ route('penjualan.credit-notes.issue', $creditNote->id) }}" class="space-y-4">
                @csrf
                @if (($impact['excess'] ?? 0) > 0)
                    <fieldset class="space-y-2">
                        <legend class="block text-xs font-semibold text-gray-700 mb-1">Kelebihan Rp {{ number_format((float) $impact['excess'], 0, ',', '.') }} <span class="text-red-500">*</span></legend>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            @foreach (\App\Models\CreditNote::SETTLEMENT_LABELS as $value => $label)
                                <label class="flex items-center gap-2 p-3 border rounded-lg text-sm cursor-pointer" :class="settlement === '{{ $value }}' ? 'border-[#15803d] bg-emerald-50' : 'border-gray-300'">
                                    <input type="radio" name="excess_settlement" value="{{ $value }}" x-model="settlement" required class="text-[#15803d] focus:ring-[#15803d]">
                                    <span class="font-semibold text-gray-800">{{ $label }}</span>
                                </label>
                            @endforeach
                        </div>
                        @error('excess_settlement')<span class="text-[11px] text-red-600 block">{{ $message }}</span>@enderror
                    </fieldset>

                    <div x-show="settlement === 'refund'" x-cloak class="space-y-3">
                        <div>
                            <label for="refund_coa_id" class="block text-xs font-semibold text-gray-700 mb-1">Dibayar dari kas/bank <span class="text-red-500">*</span></label>
                            <select id="refund_coa_id" name="refund_coa_id" :required="settlement === 'refund'" :disabled="settlement !== 'refund'"
                                class="w-full text-sm border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]">
                                <option value="">Pilih akun</option>
                                @foreach ($cashBankAccounts as $coa)
                                    <option value="{{ $coa->id }}" @selected((int) old('refund_coa_id') === $coa->id)>{{ $coa->code }} {{ $coa->name }}</option>
                                @endforeach
                            </select>
                            @if ($cashBankAccounts->isEmpty())
                                <span class="text-[11px] text-red-600 block mt-0.5">Belum ada akun kas/bank. Centang "Akun kas / bank" di Bagan Akun.</span>
                            @endif
                            @error('refund_coa_id')<span class="text-[11px] text-red-600 block mt-0.5">{{ $message }}</span>@enderror
                        </div>
                        <div>
                            <label for="refund_note" class="block text-xs font-semibold text-gray-700 mb-1">Catatan pengembalian (opsional)</label>
                            <input id="refund_note" type="text" name="refund_note" maxlength="255" value="{{ old('refund_note') }}" :disabled="settlement !== 'refund'" placeholder="Transfer BCA 05/12"
                                class="w-full text-sm border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]">
                        </div>
                    </div>
                @endif

                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        {{ $taxDocLabel }} (opsional)
                    </label>
                    <input
                        type="text"
                        name="tax_document_number"
                        value="{{ $creditNote->tax_document_number }}"
                        placeholder="NR-2026-0001"
                        class="w-full text-sm border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]"
                    >
                    <span class="text-[11px] text-gray-400 mt-0.5 block">Bisa diisi setelah terbit.</span>
                </div>

                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Alasan Override (jika menyetujui buatan sendiri)
                    </label>
                    <textarea
                        name="override_reason"
                        rows="2"
                        placeholder=""
                        class="w-full text-sm border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]"
                    ></textarea>
                </div>

                <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100">
                    <button
                        type="button"
                        @click="showIssueModal = false"
                        class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-semibold rounded-lg transition"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        class="px-5 py-2 bg-[#15803d] hover:bg-[#166534] text-white text-sm font-semibold rounded-lg shadow-sm transition active:scale-[0.98]"
                    >
                        Ya, Terbitkan Sekarang
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endaccessRoute

    {{-- MODAL 2: Ubah Nomor Faktur Pajak Retur --}}
    @accessRoute('penjualan.credit-notes.updateTaxDocument')
    <div
        x-show="showTaxDocModal"
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        class="fixed inset-0 z-50 overflow-y-auto bg-black/50 backdrop-blur-sm flex items-center justify-center p-4"
        style="display: none;"
    >
        <div class="bg-white rounded-2xl max-w-md w-full p-6 space-y-4 shadow-2xl" @click.outside="showTaxDocModal = false">
            <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                <h3 class="text-base font-bold text-gray-900">{{ $taxDocLabel }}</h3>
                <button type="button" @click="showTaxDocModal = false" class="text-gray-400 hover:text-gray-600">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <form method="POST" action="{{ route('penjualan.credit-notes.updateTaxDocument', $creditNote->id) }}" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        {{ $taxDocLabel }}
                    </label>
                    <input
                        type="text"
                        name="tax_document_number"
                        value="{{ $creditNote->tax_document_number }}"
                        placeholder="NR-2026-0001"
                        class="w-full text-sm border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]"
                    >
                </div>

                <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100">
                    <button
                        type="button"
                        @click="showTaxDocModal = false"
                        class="px-4 py-2 bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-semibold rounded-lg transition"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        class="px-4 py-2 bg-[#15803d] hover:bg-[#166534] text-white text-sm font-semibold rounded-lg shadow-sm transition"
                    >
                        Simpan
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endaccessRoute

    {{-- Modal Konfirmasi Void Nota Kredit (Super Admin) --}}
    @accessRoute('penjualan.credit-notes.void')
    <div
        x-show="showVoidModal"
        x-cloak
        class="fixed inset-0 z-50 overflow-y-auto bg-black/50 backdrop-blur-xs flex items-center justify-center p-4"
    >
        <div
            @click.away="showVoidModal = false"
            class="bg-white rounded-2xl max-w-lg w-full p-6 space-y-4 shadow-xl border border-gray-100"
        >
            <div class="flex items-center justify-between border-b border-gray-100 pb-3">
                <div class="flex items-center gap-2 text-rose-700">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                    </svg>
                    <h3 class="text-base font-extrabold text-gray-900">Batalkan / Void Nota Kredit</h3>
                </div>
                <button type="button" @click="showVoidModal = false" class="text-gray-400 hover:text-gray-600">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>

            <div class="text-xs text-gray-600 space-y-2">
                <p>
                    Void <span class="font-bold text-gray-900 font-mono">{{ $creditNote->credit_note_number }}</span>? Tidak bisa dibatalkan.
                </p>
                <ul class="list-disc list-inside space-y-1 text-gray-700 bg-rose-50/60 p-3 rounded-xl border border-rose-100">
                    <li>Piutang invoice kembali <span class="font-bold text-gray-900">Rp {{ number_format((float) $creditNote->applied_to_ar, 0, ',', '.') }}</span>.</li>
                    @if((float) $creditNote->applied_to_deposit > 0)
                        <li>Deposit customer ditarik <span class="font-bold text-gray-900">Rp {{ number_format((float) $creditNote->applied_to_deposit, 0, ',', '.') }}</span>.</li>
                    @endif
                    @if((float) $creditNote->applied_to_refund > 0)
                        <li>Pengembalian uang <span class="font-bold text-gray-900">Rp {{ number_format((float) $creditNote->applied_to_refund, 0, ',', '.') }}</span> dari {{ $creditNote->refundCoa?->code }} dibatalkan; uang harus sudah kembali.</li>
                    @endif
                    <li>Jurnal nota kredit ini dihapus.</li>
                </ul>
            </div>

            <form method="POST" action="{{ route('penjualan.credit-notes.void', $creditNote->id) }}" class="space-y-4">
                @csrf
                <div class="space-y-1.5">
                    <label class="block text-xs font-bold text-gray-700">
                        Alasan Pembatalan / Void <span class="text-red-500">*</span> <span class="font-normal text-gray-500">(min. 10 karakter)</span>
                    </label>
                    <textarea
                        name="reason"
                        rows="3"
                        required
                        minlength="10"
                        placeholder="Salah nominal retur"
                        class="w-full text-xs p-3 border border-gray-300 rounded-xl focus:ring-2 focus:ring-rose-500 focus:border-rose-500"
                    ></textarea>
                </div>

                <div class="flex items-center justify-end gap-2 pt-2 border-t border-gray-100">
                    <button
                        type="button"
                        @click="showVoidModal = false"
                        class="px-4 py-2 text-xs font-bold text-gray-600 hover:bg-gray-100 rounded-xl transition"
                    >
                        Tutup
                    </button>
                    <button
                        type="submit"
                        class="px-4 py-2 text-xs font-extrabold text-white bg-rose-600 hover:bg-rose-700 rounded-xl shadow-xs transition"
                    >
                        Konfirmasi Void Nota Kredit
                    </button>
                </div>
            </form>
        </div>
    </div>
    @endaccessRoute

    {{-- Modal Konfirmasi Hapus Draf Nota Kredit --}}
    @accessRoute('penjualan.credit-notes.destroy')
    <x-confirmation-modal
        name="delete-credit-note"
        title="Hapus Draf Nota Kredit"
        variant="danger"
        confirm-text="Ya, Hapus Draf"
        cancel-text="Batal"
        method="DELETE"
    >
        <p class="text-sm text-gray-600">
            Hapus draf <span class="font-bold text-gray-900 font-mono">{{ $creditNote->credit_note_number }}</span>? Tidak bisa dibatalkan.
        </p>
    </x-confirmation-modal>
    @endaccessRoute
</div>
@endsection
