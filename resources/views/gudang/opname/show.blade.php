@extends('layouts.app')

@section('title', 'Workspace Stock Opname ' . $opname->opname_number . ' – ERP Duta Tunggal')

@section('content')
<div class="space-y-6">
    {{-- Header & Breadcrumbs --}}
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <nav class="flex items-center gap-2 text-xs font-medium text-gray-500 mb-1.5">
                <a href="{{ route('dashboard') }}" class="hover:text-gray-700">Dashboard</a>
                <span class="text-gray-300">/</span>
                <a href="{{ route('gudang.opname.index') }}" class="hover:text-gray-700">Stock Opname</a>
                <span class="text-gray-300">/</span>
                <span class="text-[#15803d] font-bold font-mono">{{ $opname->opname_number }}</span>
            </nav>
            <div class="flex items-center gap-3">
                <h1 class="text-xl font-semibold text-gray-900 font-mono">
                    {{ $opname->opname_number }}
                </h1>
                {{-- Status Badge --}}
                @if ($opname->status === 'approved')
                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-[#f0fdf4] text-[#15803d] border border-[#86efac]">
                        <span class="w-2 h-2 rounded-full bg-[#15803d]"></span>
                        Disetujui
                    </span>
                @elseif ($opname->status === 'completed')
                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-amber-50 text-amber-700 border border-amber-200">
                        <span class="w-2 h-2 rounded-full bg-amber-500"></span>
                        Menunggu Approval
                    </span>
                @elseif ($opname->status === 'in_progress')
                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-sky-50 text-sky-700 border border-sky-200">
                        <span class="w-2 h-2 rounded-full bg-sky-500 animate-pulse"></span>
                        Sedang Dihitung
                    </span>
                @else
                    <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-bold bg-gray-100 text-gray-700 border border-gray-200">
                        <span class="w-2 h-2 rounded-full bg-gray-400"></span>
                        Draft
                    </span>
                @endif
            </div>
            <x-ui.created-at variant="line" :model="$opname" />
        </div>

        {{-- Top Actions --}}
        <div class="flex items-center gap-2" x-data>
            <a href="{{ route('gudang.opname.index') }}"
               class="px-3.5 py-2 text-xs font-semibold text-gray-700 bg-white border border-gray-200 rounded-xl hover:bg-gray-50 transition shadow-sm">
                Kembali
            </a>

            @if ($opname->status === 'draft')
                @accessRoute('gudang.opname.destroy')
                <button type="button" @click="$dispatch('open-modal-delete-opname')" class="px-3 py-2 text-xs font-semibold text-rose-600 bg-white border border-rose-200 rounded-xl hover:bg-rose-50 transition shadow-sm">
                    Hapus Sesi
                </button>
                @endaccessRoute

                @accessRoute('gudang.opname.start')
                <form action="{{ route('gudang.opname.start', $opname) }}" method="POST">
                    @csrf
                    <button type="submit"
                            class="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-semibold text-white bg-[#15803d] hover:bg-[#166534] rounded-xl transition shadow-sm active:scale-[0.98]">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z" stroke-width="2"></path>
                            <path d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z" stroke-width="2"></path>
                        </svg>
                        <span>Mulai Hitung Fisik</span>
                    </button>
                </form>
                @endaccessRoute
            @endif

            @if (in_array($opname->status, ['in_progress', 'completed']))
                @accessRoute('gudang.opname.cancel')
                <button type="button"
                        @click="$dispatch('open-modal-cancel-opname')"
                        class="px-3.5 py-2 text-xs font-semibold text-rose-700 bg-rose-50 border border-rose-200 rounded-xl hover:bg-rose-100 transition shadow-sm">
                    Batalkan Sesi
                </button>
                @endaccessRoute
            @endif

            @if ($opname->status === 'cancelled')
                @accessRoute('gudang.opname.destroy')
                <button type="button" @click="$dispatch('open-modal-delete-opname')" class="px-3 py-2 text-xs font-semibold text-rose-600 bg-white border border-rose-200 rounded-xl hover:bg-rose-50 transition shadow-sm">
                    Hapus Sesi
                </button>
                @endaccessRoute
            @endif

            @if ($opname->status === 'completed')
                @accessRoute('gudang.opname.recount')
                <button type="button" @click="$dispatch('open-modal-recount-opname')" class="px-3.5 py-2 text-xs font-semibold text-gray-700 bg-white border border-gray-200 rounded-xl hover:bg-gray-50 transition shadow-sm">
                    Hitung Ulang
                </button>
                @endaccessRoute

                @accessRoute('gudang.opname.approve')
                <button type="button"
                        @click="$dispatch('open-modal-approve-opname')"
                        class="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-semibold text-white bg-[#15803d] hover:bg-[#14532d] rounded-xl transition shadow-sm active:scale-[0.98]">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M5 13l4 4L19 7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Setujui &amp; Sesuaikan Stok</span>
                </button>
                @endaccessRoute
            @endif

            {{-- Cetak PDF & Excel --}}
            @accessRoute('gudang.opname.pdf')
            <a href="{{ route('gudang.opname.pdf', $opname) }}"
               target="_blank"
               class="inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold text-gray-700 bg-white border border-gray-200 rounded-xl hover:bg-gray-50 transition shadow-sm"
               title="Cetak PDF">
                <svg class="w-4 h-4 text-[#15803d]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path d="M17 17h2a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2h2m2 4h6a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2H9a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2zm8-12V5a2 2 0 0 0-2-2H9a2 2 0 0 0-2 2v4h10z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                </svg>
                <span>PDF</span>
            </a>
            @endaccessRoute

            @if (in_array($opname->status, ['in_progress', 'completed', 'approved']))
                @accessRoute('gudang.opname.excel')
                <a href="{{ route('gudang.opname.excel', $opname) }}"
                   class="inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold text-gray-700 bg-white border border-gray-200 rounded-xl hover:bg-gray-50 transition shadow-sm"
                   title="Unduh Excel">
                    <svg class="w-4 h-4 text-[#15803d]" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Excel</span>
                </a>
                @endaccessRoute
            @endif
        </div>
    </div>


    {{-- Banner Approved & Jurnal GL --}}
    @if ($opname->status === 'approved')
        <div class="p-4 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-950 text-xs flex flex-col md:flex-row md:items-center justify-between gap-3">
            <div class="flex items-start gap-3">
                <div class="w-8 h-8 rounded-lg bg-[#15803d] text-white flex items-center justify-center flex-shrink-0 mt-0.5">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M5 13l4 4L19 7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                </div>
                <div>
                    <h4 class="font-bold text-sm text-emerald-900">Opname sudah dibukukan</h4>
                    <p class="text-emerald-800 mt-0.5 text-xs">
                        Disetujui oleh <strong>{{ $opname->approver?->name ?? 'Supervisor' }}</strong> pada {{ \Carbon\Carbon::parse($opname->approved_at)->translatedFormat('d F Y H:i') }}.
                    </p>
                </div>
            </div>
            @if ($hasAdjustmentJournal)
                <a href="{{ route('keuangan.journal.index', ['search' => 'ADJ-' . $opname->opname_number]) }}"
                   target="_blank"
                   class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-[#15803d] text-white font-semibold text-xs hover:bg-[#166534] transition flex-shrink-0 shadow-sm active:scale-[0.98]">
                    <span>Lihat Jurnal Penyesuaian</span>
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                </a>
            @else
                <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-white/80 text-emerald-900 border border-emerald-200 font-medium text-xs flex-shrink-0">
                    Tanpa jurnal penyesuaian (selisih nilai Rp 0)
                </span>
            @endif
        </div>
    @endif

    {{-- Header Info Sesi Opname --}}
    <div class="bg-white rounded-2xl p-5 border border-gray-100 shadow-sm space-y-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 text-xs">
            <div>
                <span class="text-gray-400 block mb-1">Tanggal</span>
                <span class="font-bold text-gray-900 text-sm">
                    {{ \Carbon\Carbon::parse($opname->opname_date)->translatedFormat('d F Y') }}
                </span>
            </div>
            <div>
                <span class="text-gray-400 block mb-1">Gudang</span>
                <div class="font-bold text-gray-900 text-sm flex items-center gap-1.5">
                    <span class="w-2 h-2 rounded-full bg-[#15803d]"></span>
                    <span>{{ $opname->warehouse?->name ?? '-' }}</span>
                </div>
                <span class="text-[11px] text-gray-400">Kode: {{ $opname->warehouse?->kode ?? '-' }}</span>
            </div>
            <div>
                <span class="text-gray-400 block mb-1">Dibuka oleh</span>
                <span class="font-bold text-gray-900 text-sm">
                    {{ $opname->creator?->name ?? 'Admin Gudang' }}
                </span>
                <span class="text-[11px] text-gray-400 block">Dibuat {{ $opname->created_at->diffForHumans() }}</span>
            </div>
            <div>
                <span class="text-gray-400 block mb-1">Catatan</span>
                <span class="font-medium text-gray-700 italic">
                    {{ $opname->notes ?: '-' }}
                </span>
            </div>
        </div>
    </div>

    {{-- State 1: DRAFT (Belum Mulai) --}}
    @if ($opname->status === 'draft')
        <div class="bg-white rounded-2xl p-10 border border-gray-100 text-center shadow-sm space-y-4">
            <div class="w-14 h-14 rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center mx-auto">
                <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2" stroke-width="1.8"></path>
                    <rect x="9" y="3" width="6" height="4" rx="1" stroke-width="1.8"></rect>
                    <path d="M9 14l2 2 4-4" stroke-width="1.8" stroke-linecap="round"></path>
                </svg>
            </div>
            <div class="max-w-md mx-auto space-y-1">
                <h3 class="text-base font-bold text-gray-900">Sesi siap dimulai</h3>
                <p class="text-xs text-gray-500">
                    Stok sistem di <strong>{{ $opname->warehouse?->name }}</strong> diambil saat hitung dimulai.
                </p>
            </div>
            <div class="pt-2 flex items-center justify-center gap-3">
                @accessRoute('gudang.opname.pdf')
                <a href="{{ route('gudang.opname.pdf', $opname) }}"
                   target="_blank"
                   class="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-semibold text-gray-700 bg-white border border-gray-200 rounded-xl hover:bg-gray-50 transition shadow-sm">
                    <svg class="w-4 h-4 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M17 17h2a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2h2m2 4h6a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2H9a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2zm8-12V5a2 2 0 0 0-2-2H9a2 2 0 0 0-2 2v4h10z" stroke-width="1.8"></path>
                    </svg>
                    <span>Cetak Formulir (PDF)</span>
                </a>
                @endaccessRoute
                @accessRoute('gudang.opname.start')
                <form action="{{ route('gudang.opname.start', $opname) }}" method="POST">
                    @csrf
                    <button type="submit"
                            class="inline-flex items-center gap-1.5 px-5 py-2 text-xs font-semibold text-white bg-[#15803d] hover:bg-[#166534] rounded-xl transition shadow-sm active:scale-[0.98]">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z" stroke-width="2"></path>
                            <path d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z" stroke-width="2"></path>
                        </svg>
                        <span>Mulai Hitung Fisik</span>
                    </button>
                </form>
                @endaccessRoute
            </div>
        </div>
    @else
        {{-- State 2, 3, 4: IN_PROGRESS / COMPLETED / APPROVED --}}
        @php
            // Blind count: selama penghitungan (in_progress), stok sistem & selisih DISEMBUNYIKAN dari penghitung
            // agar angka fisik murni. Baru ditampilkan setelah sesi diselesaikan (temuan UAT).
            // Peran yang dicentang "Lihat stok sistem saat hitung" (Ko Handy 19 Des 2026) tetap melihat stok sistem & selisih.
            $blind = $opname->status === 'in_progress' && ! \App\Support\Access::allows('gudang.opname.system-qty');
        @endphp
        @if ($blind)
            <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-xs text-amber-900 flex items-center gap-2">
                <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                <span><strong>Hitung buta:</strong> stok sistem dan selisih muncul setelah sesi selesai.</span>
            </div>
        @endif

        @if (in_array($opname->status, \App\Http\Middleware\LockWarehouseDuringOpname::LOCKING_STATUSES, true))
            <p class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5 text-xs text-amber-900" role="status">
                DO dan Surat Jalan dari gudang <strong>{{ $opname->warehouse?->name }}</strong> dikunci sampai opname ini disetujui atau dibatalkan.
            </p>
        @endif

        @if ($opname->status === 'in_progress')
            @accessRoute('gudang.opname.upload')
            {{-- Hitung lewat Excel: unduh, isi Hasil Fisik, unggah (Ko Handy 16 Des 2026) --}}
            <div class="bg-white rounded-2xl border border-gray-200 p-4 flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                <div class="min-w-0">
                    <h2 class="text-sm font-bold text-gray-900">Isi hasil hitung lewat Excel</h2>
                    <p class="text-xs text-gray-600 mt-1">Unduh lembar hitung, isi kolom <strong>Hasil Fisik</strong>, lalu unggah. Hasil Fisik yang kosong dihitung 0; untuk opname sebagian, hapus baris barang yang tidak dihitung lalu centang "Opname sebagian" saat Selesai. Barang yang ditemukan tapi tidak ada di lembar: tambah baris baru, kosongkan ID, isi Kode / SKU, Rak dan Hasil Fisik; tanpa rak masuk stok gantung. Kalau ada satu baris salah, seluruh file ditolak dan tidak ada angka yang berubah.</p>
                </div>
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center shrink-0">
                    <a href="{{ route('gudang.opname.sheet', $opname) }}"
                       class="inline-flex items-center justify-center gap-1.5 min-h-10 px-3.5 py-2 text-xs font-semibold text-gray-800 bg-white border border-gray-300 rounded-xl hover:bg-gray-50">
                        <svg class="w-4 h-4 text-[#15803d]" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path></svg>
                        Unduh Lembar Hitung
                    </a>
                    <form action="{{ route('gudang.opname.upload', $opname) }}" method="POST" enctype="multipart/form-data" class="flex flex-col gap-2 sm:flex-row sm:items-center">
                        @csrf
                        <label for="opnameSheetFile" class="sr-only">File lembar hitung</label>
                        <input type="file" name="file" id="opnameSheetFile" accept=".xlsx,.xls,.csv" required
                               class="block w-full sm:w-56 text-xs text-gray-700 file:mr-2 file:px-3 file:py-2 file:rounded-lg file:border-0 file:bg-gray-100 file:text-gray-800 file:font-semibold">
                        <button type="submit" class="inline-flex items-center justify-center min-h-10 px-3.5 py-2 text-xs font-semibold text-white bg-[#15803d] hover:bg-[#14532d] rounded-xl">
                            Unggah Hasil
                        </button>
                    </form>
                </div>
            </div>
            @error('file')<p class="text-xs font-semibold text-red-700">{{ $message }}</p>@enderror
            @endaccessRoute
        @endif
        {{-- KPI Cards Ringkasan Hitung Fisik --}}
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
            {{-- Total Item --}}
            <div class="bg-white rounded-2xl p-3.5 border border-gray-100 text-center shadow-sm">
                <span class="text-xs font-semibold text-gray-600 block mb-1">Total Produk</span>
                <span class="text-xl font-bold font-mono text-gray-900">{{ formatNumber($summary['total_items']) }}</span>
            </div>

            {{-- Dihitung --}}
            <div class="bg-white rounded-2xl p-3.5 border border-gray-100 text-center shadow-sm">
                <span class="text-xs font-semibold text-gray-600 block mb-1">Telah Dihitung</span>
                <span class="text-xl font-bold font-mono text-sky-600">{{ formatNumber($summary['counted_items']) }} / {{ formatNumber($summary['total_items']) }}</span>
            </div>

            {{-- Cocok --}}
            <div class="bg-white rounded-2xl p-3.5 border border-gray-100 text-center shadow-sm">
                <span class="text-xs font-semibold text-gray-600 block mb-1">Stok Cocok</span>
                <span class="text-xl font-bold font-mono text-[#15803d]">{{ $blind ? '-' : $summary['matched_items'] }}</span>
            </div>

            {{-- Surplus (+) --}}
            <div class="bg-white rounded-2xl p-3.5 border border-gray-100 text-center shadow-sm">
                <span class="text-xs font-semibold text-gray-600 block mb-1">Surplus (+)</span>
                <span class="text-xl font-bold font-mono text-[#15803d]">{{ $blind ? '-' : '+'.$summary['surplus_items'] }}</span>
            </div>

            {{-- Defisit (-) --}}
            <div class="bg-white rounded-2xl p-3.5 border border-gray-100 text-center shadow-sm">
                <span class="text-xs font-semibold text-gray-600 block mb-1">Defisit (-)</span>
                <span class="text-xl font-bold font-mono text-rose-600">{{ $blind ? '-' : '-'.$summary['deficit_items'] }}</span>
            </div>

            {{-- Total Nilai Selisih --}}
            <div class="bg-white rounded-2xl p-3.5 border border-gray-100 text-center shadow-sm">
                <span class="text-xs font-semibold text-gray-600 block mb-1">Total Selisih Rp</span>
                @if ($blind)
                    <span class="text-sm font-bold font-mono text-gray-300 block mt-1">-</span>
                @else
                    <span class="text-sm font-bold font-mono {{ $summary['total_diff_value'] >= 0 ? 'text-[#15803d]' : 'text-rose-600' }} block mt-1">
                        {{ $summary['total_diff_value'] >= 0 ? '+' : '' }}Rp {{ number_format($summary['total_diff_value'], 0, ',', '.') }}
                    </span>
                @endif
            </div>
        </div>

        {{-- Form Workspace Input Hitung Fisik --}}
        <form action="{{ route('gudang.opname.save-progress', $opname) }}" method="POST" id="opnameForm" class="space-y-4">
            @csrf

            <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
                <div class="p-4 bg-gray-50/80 border-b border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                    <div class="flex items-center gap-2">
                        <h3 class="text-xs font-bold text-gray-700">
                            Hasil Hitung Fisik ({{ formatNumber($opname->items->count()) }})
                        </h3>
                    </div>

                    {{-- Local Table Filter --}}
                    <div class="flex items-center gap-2">
                        <input type="text"
                               id="tableSearch"
                               onkeyup="filterTable()"
                               placeholder="Cari produk"
                               class="px-2.5 py-1.5 text-xs border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] text-gray-800 w-56">
                    </div>
                </div>

                <div class="overflow-x-auto max-h-[600px] overflow-y-auto">
                    <table class="w-full text-left text-xs border-collapse" id="opnameTable">
                        <thead class="sticky top-0 z-10 bg-gray-50/90 border-b border-gray-100 shadow-sm">
                            <tr class="text-gray-600 text-[11px] font-semibold">
                                <th class="py-3 px-3 w-10 text-center">No</th>
                                <th class="py-3 px-3">Kode / SKU</th>
                                <th class="py-3 px-3">Nama Produk</th>
                                <th class="py-3 px-3 text-center">Satuan</th>
                                <th class="py-3 px-3">Lokasi Rak</th>
                                <th class="py-3 px-3 text-right">Stok Sistem</th>
                                <th class="py-3 px-3 text-center w-36">Hasil Fisik</th>
                                <th class="py-3 px-3 text-right">Selisih Qty</th>
                                <th class="py-3 px-3 text-right">Selisih Nilai (Rp)</th>
                                <th class="py-3 px-3 w-48">Catatan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 text-gray-700" id="opnameTableBody">
                            @foreach ($opname->items as $idx => $item)
                                @php
                                    $diff = $item->difference_qty;
                                    $isUncounted = is_null($item->physical_qty);
                                    $isMatched = !$isUncounted && (float) $diff === 0.0;
                                    $isSurplus = !$isUncounted && (float) $diff > 0.0;
                                    $isDeficit = !$isUncounted && (float) $diff < 0.0;
                                @endphp
                                <tr class="hover:bg-gray-50/70 transition item-row" data-product-name="{{ strtolower($item->product?->name ?? '') }} {{ strtolower($item->product?->sku ?? '') }}">
                                    {{-- No --}}
                                    <td class="py-2.5 px-3 text-center font-mono text-gray-400">
                                        {{ $idx + 1 }}
                                    </td>

                                    {{-- SKU --}}
                                    <td class="py-2.5 px-3 font-mono font-bold text-gray-800">
                                        {{ $item->product?->sku ?? '-' }}
                                    </td>

                                    {{-- Nama Produk --}}
                                    <td class="py-2.5 px-3">
                                        <div class="font-bold text-gray-900">{{ $item->product?->name ?? '-' }}</div>
                                        @if ($item->product?->barcode)
                                            <span class="text-[10px] text-gray-400 font-mono">Barcode: {{ $item->product->barcode }}</span>
                                        @endif
                                    </td>

                                    {{-- UOM --}}
                                    <td class="py-2.5 px-3 text-center text-gray-600">
                                        {{ $item->product?->uom?->name ?? 'Pcs' }}
                                    </td>

                                    {{-- Rak --}}
                                    <td class="py-2.5 px-3 text-gray-600">
                                        {{ $item->rak?->name ?? 'Stok gantung (tanpa rak)' }}
                                    </td>

                                    {{-- Stok Sistem (disembunyikan saat blind count) --}}
                                    <td class="py-2.5 px-3 text-right font-mono font-bold text-gray-700">
                                        @if ($blind)
                                            <span class="text-gray-300" title="Disembunyikan selama penghitungan">-</span>
                                        @else
                                            {{ number_format($item->system_qty, 0, ',', '.') }}
                                        @endif
                                    </td>

                                    {{-- Input Fisik --}}
                                    <td class="py-2.5 px-3 text-center">
                                        @if ($opname->status === 'in_progress')
                                            <input type="number"
                                                   name="counts[{{ $item->id }}]"
                                                   id="input-{{ $item->id }}"
                                                   step="any"
                                                   min="0"
                                                   value="{{ $item->physical_qty !== null ? $item->physical_qty : '' }}"
                                                   placeholder="0"
                                                   @unless($blind) oninput="calculateRowVariance({{ $item->id }}, {{ $item->system_qty }}, {{ $item->unit_cost ?: ($item->average_cost ?: 0) }})" @endunless
                                                   class="w-28 px-2 py-1.5 text-xs text-center font-bold font-mono border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] text-[#15803d]">
                                        @else
                                            <span class="font-mono font-bold text-gray-900 text-sm">
                                                {{ $item->physical_qty !== null ? number_format($item->physical_qty, 0, ',', '.') : '-' }}
                                            </span>
                                        @endif
                                    </td>

                                    {{-- Selisih Qty --}}
                                    <td class="py-2.5 px-3 text-right font-mono font-bold" id="diff-qty-{{ $item->id }}">
                                        @if ($blind)
                                            <span class="text-gray-300">-</span>
                                        @elseif ($isUncounted)
                                            <span class="inline-flex px-2 py-0.5 rounded text-[10px] font-semibold bg-gray-100 text-gray-500">Belum</span>
                                        @elseif ($isMatched)
                                            <span class="inline-flex px-2 py-0.5 rounded text-[10px] font-semibold bg-emerald-50 text-[#15803d]">Cocok</span>
                                        @elseif ($isSurplus)
                                            <span class="inline-flex px-2 py-0.5 rounded text-[10px] font-semibold bg-emerald-50 text-[#15803d]">+{{ number_format($diff, 0, ',', '.') }}</span>
                                        @else
                                            <span class="inline-flex px-2 py-0.5 rounded text-[10px] font-semibold bg-rose-50 text-rose-700">{{ number_format($diff, 0, ',', '.') }}</span>
                                        @endif
                                    </td>

                                    {{-- Selisih Nilai --}}
                                    <td class="py-2.5 px-3 text-right font-mono font-bold" id="diff-val-{{ $item->id }}">
                                        @if ($blind)
                                            <span class="text-gray-300">-</span>
                                        @elseif ($isUncounted)
                                            <span class="text-gray-300">-</span>
                                        @elseif ($item->difference_value > 0)
                                            <span class="text-[#15803d]">+Rp {{ number_format($item->difference_value, 0, ',', '.') }}</span>
                                        @elseif ($item->difference_value < 0)
                                            <span class="text-rose-600">-Rp {{ number_format(abs($item->difference_value), 0, ',', '.') }}</span>
                                        @else
                                            <span class="text-gray-400">Rp 0</span>
                                        @endif
                                    </td>

                                    {{-- Catatan --}}
                                    <td class="py-2.5 px-3">
                                        @if ($opname->status === 'in_progress')
                                            <input type="text"
                                                   name="notes[{{ $item->id }}]"
                                                   value="{{ $item->notes }}"
                                                   placeholder="Keterangan"
                                                   class="w-full px-2 py-1 text-xs border border-gray-200 rounded-xl focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] text-gray-700">
                                        @else
                                            <span class="text-gray-500 text-[11px]">{{ $item->notes ?: '-' }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- Action Bar saat Status IN_PROGRESS --}}
                @if ($opname->status === 'in_progress')
                    @accessRoute('gudang.opname.save-progress')
                    <div class="p-4 bg-gray-50/80 border-t border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div class="space-y-1.5">
                            <span class="block text-xs text-gray-500">Simpan berkala agar hasil hitung tidak hilang.</span>
                            @if ($summary['uncounted_items'] > 0)
                                <label class="flex items-start gap-2 text-xs text-gray-800 cursor-pointer">
                                    <input type="checkbox" name="skip_uncounted" value="1" class="mt-0.5 rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]">
                                    <span><strong>Opname sebagian:</strong> {{ number_format($summary['uncounted_items'], 0, ',', '.') }} barang yang Hasil Fisik-nya kosong tidak ikut dihitung dan stoknya tidak diubah.</span>
                                </label>
                            @endif
                        </div>
                        <div class="flex items-center gap-2.5">
                            <button type="submit"
                                    name="action"
                                    value="save"
                                    class="px-4 py-2.5 text-xs font-semibold text-gray-700 bg-white border border-gray-200 rounded-xl hover:bg-gray-50 transition shadow-sm">
                                Simpan Progres Hitung
                            </button>
                            <button type="submit"
                                    name="action"
                                    value="complete"
                                    class="inline-flex items-center gap-1.5 px-4 py-2.5 text-xs font-semibold text-white bg-[#15803d] hover:bg-[#166534] rounded-xl transition shadow-sm active:scale-[0.98]">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path d="M5 13l4 4L19 7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                                </svg>
                                <span>Tandai Selesai Hitung</span>
                            </button>
                        </div>
                    </div>
                    @endaccessRoute
                @endif
            </div>
        </form>
    @endif
</div>

<script>
    // Sesi opname bisa berisi ribuan barang (2 isian per barang); PHP hanya menerima ±1000 isian per form.
    // Semua angka & catatan dikirim sebagai satu isian JSON supaya tidak terpotong (26 Des 2026).
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (form.id !== 'opnameForm' || e.defaultPrevented) return;
        const payload = { counts: {}, notes: {} };
        form.querySelectorAll('[name^="counts["], [name^="notes["]').forEach(function (el) {
            const m = el.name.match(/^(counts|notes)\[(\d+)\]$/);
            if (!m) return;
            payload[m[1]][m[2]] = el.value;
            el.dataset.origName = el.name;
            el.removeAttribute('name');
        });
        let hidden = form.querySelector('input[name="payload_json"]');
        if (!hidden) {
            hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'payload_json';
            form.appendChild(hidden);
        }
        hidden.value = JSON.stringify(payload);
    });
    // Kembali dari halaman (bfcache): pulihkan nama isian supaya simpan berikutnya tetap jalan
    window.addEventListener('pageshow', function () {
        document.querySelectorAll('#opnameForm [data-orig-name]').forEach(function (el) { el.name = el.dataset.origName; });
    });

    function filterTable() {
        const input = document.getElementById('tableSearch');
        const filter = input.value.toLowerCase();
        const rows = document.querySelectorAll('.item-row');

        rows.forEach(row => {
            const text = row.getAttribute('data-product-name');
            if (text.includes(filter)) {
                row.style.display = '';
            } else {
                row.style.display = 'none';
            }
        });
    }

    function calculateRowVariance(itemId, systemQty, unitCost) {
        const input = document.getElementById(`input-${itemId}`);
        const diffQtyElem = document.getElementById(`diff-qty-${itemId}`);
        const diffValElem = document.getElementById(`diff-val-${itemId}`);

        if (!input || !diffQtyElem || !diffValElem) return;

        const val = input.value.trim();
        if (val === '') {
            diffQtyElem.innerHTML = '<span class="inline-flex px-2 py-0.5 rounded text-[10px] font-semibold bg-gray-100 text-gray-500">Belum</span>';
            diffValElem.innerHTML = '<span class="text-gray-300">-</span>';
            return;
        }

        const physical = parseFloat(val);
        const diff = physical - systemQty;
        const diffVal = diff * unitCost;

        if (diff === 0) {
            diffQtyElem.innerHTML = '<span class="inline-flex px-2 py-0.5 rounded text-[10px] font-semibold bg-emerald-50 text-[#15803d]">Cocok</span>';
            diffValElem.innerHTML = '<span class="text-gray-400">Rp 0</span>';
        } else if (diff > 0) {
            diffQtyElem.innerHTML = `<span class="inline-flex px-2 py-0.5 rounded text-[10px] font-semibold bg-emerald-50 text-[#15803d]">+${diff.toLocaleString('id-ID')}</span>`;
            diffValElem.innerHTML = `<span class="text-[#15803d]">+Rp ${Math.abs(diffVal).toLocaleString('id-ID')}</span>`;
        } else {
            diffQtyElem.innerHTML = `<span class="inline-flex px-2 py-0.5 rounded text-[10px] font-semibold bg-rose-50 text-rose-700">${diff.toLocaleString('id-ID')}</span>`;
            diffValElem.innerHTML = `<span class="text-rose-600">-Rp ${Math.abs(diffVal).toLocaleString('id-ID')}</span>`;
        }
    }
</script>
    @if (in_array($opname->status, ['draft', 'cancelled']))
    {{-- Modal Konfirmasi Hapus Sesi Opname (Draft atau Cancelled) --}}
    @accessRoute('gudang.opname.destroy')
    <x-confirmation-modal
        name="delete-opname"
        title="Hapus Sesi Stock Opname"
        variant="danger"
        confirm-text="Ya, Hapus Sesi"
        cancel-text="Batal"
        action="{{ route('gudang.opname.destroy', $opname) }}"
        method="DELETE"
    >
        <p class="text-sm text-gray-600">
            Hapus sesi opname <strong>{{ $opname->opname_number }}</strong>?
        </p>
        <p class="text-xs text-rose-600 mt-2 font-medium">
            Tidak bisa dibatalkan. Semua hasil hitung ikut terhapus.
        </p>
    </x-confirmation-modal>
    @endaccessRoute
    @endif

    {{-- Modal Konfirmasi Batalkan Sesi Opname --}}
    @accessRoute('gudang.opname.cancel')
    <x-confirmation-modal
        name="cancel-opname"
        title="Batalkan Sesi Stock Opname"
        variant="danger"
        confirm-text="Ya, Batalkan Sesi"
        cancel-text="Kembali"
        action="{{ route('gudang.opname.cancel', $opname) }}"
        method="POST"
    >
        <p class="text-sm text-gray-600">
            Batalkan sesi opname <strong>{{ $opname->opname_number }}</strong>?
        </p>
        <p class="text-xs text-rose-600 mt-2 font-medium">
            Stok dan jurnal tidak berubah.
        </p>
        <div class="mt-3 text-left">
            <label class="block text-xs font-semibold text-gray-700 mb-1">Alasan pembatalan</label>
            <input type="text" name="cancel_reason" required placeholder="Jadwal audit diundur" class="w-full text-xs rounded-xl border border-gray-300 px-3 py-2 focus:ring-rose-500 focus:border-rose-500">
        </div>
    </x-confirmation-modal>
    @endaccessRoute

    {{-- Modal Konfirmasi Hitung Ulang --}}
    @accessRoute('gudang.opname.recount')
    <x-confirmation-modal
        name="recount-opname"
        title="Hitung Ulang Stock Opname"
        variant="warning"
        confirm-text="Ya, Hitung Ulang"
        cancel-text="Batal"
        action="{{ route('gudang.opname.recount', $opname) }}"
        method="POST"
    >
        <p class="text-sm text-gray-600">
            Kembalikan sesi opname <strong>{{ $opname->opname_number }}</strong> ke tahap hitung fisik?
        </p>
        <p class="text-xs text-amber-700 mt-2">
            Petugas bisa merevisi qty fisik.
        </p>
    </x-confirmation-modal>
    @endaccessRoute

    {{-- Modal Konfirmasi Setujui Opname --}}
    @accessRoute('gudang.opname.approve')
    <x-confirmation-modal
        name="approve-opname"
        title="Setujui Hasil Stock Opname"
        variant="success"
        confirm-text="Ya, Setujui dan Sesuaikan Stok"
        cancel-text="Batal"
        action="{{ route('gudang.opname.approve', $opname) }}"
        method="POST"
    >
        <p class="text-sm text-gray-600">
            Setujui hasil opname <strong>{{ $opname->opname_number }}</strong>?
        </p>
        <p class="text-xs text-[#15803d] mt-2 font-medium">
            Stok disesuaikan ke hasil fisik dan jurnal langsung dibukukan. Tidak bisa dibatalkan.
        </p>
    </x-confirmation-modal>
    @endaccessRoute
@endsection
