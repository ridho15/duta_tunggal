@extends('layouts.app')

@section('title', 'Tagihan Non-Barang · Duta Tunggal ERP')

@php
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $tone = ['Belum dibayar' => 'bg-amber-50 text-amber-900 border-amber-300', 'Dibayar sebagian' => 'bg-amber-50 text-amber-900 border-amber-300',
        'Lunas' => 'bg-[#f0fdf4] text-[#14532d] border-[#86efac]', 'Dibatalkan' => 'bg-red-50 text-red-800 border-red-200'];
    $tabs = ['semua' => 'Semua'] + \App\Http\Controllers\Pembelian\NonGoodsBillController::TABS;
    $activeTab = $tab ?? 'semua';
    $canImport = \App\Support\Access::canImport() && \App\Support\Access::allowsRoute('pembelian.non-goods-bills.store');
@endphp

@section('content')
<div class="space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
        <div>
            <p class="text-xs font-semibold text-gray-600">Pembelian</p>
            <h1 class="text-xl font-semibold text-gray-900">Tagihan Non-Barang</h1>
            <p class="mt-1 text-xs text-gray-600">ATK, servis, renovasi, jasa yang dibayar tempo. Dibayar di Pembayaran Hutang.</p>
        </div>
        @accessRoute('pembelian.non-goods-bills.create')
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('pembelian.non-goods-bills.create', ['jenis' => 'opening']) }}" class="min-h-11 inline-flex items-center justify-center px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-800 hover:bg-gray-50 active:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Saldo awal hutang</a>
                <a href="{{ route('pembelian.non-goods-bills.create') }}" class="min-h-11 inline-flex items-center justify-center gap-2 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-width="2" d="M12 5v14M5 12h14"/></svg>
                    Buat tagihan
                </a>
            </div>
        @endaccessRoute
    </div>

    <p class="text-sm text-gray-700">Sisa hutang belum lunas: <b class="tabular-nums text-gray-900">{{ $rp($openRemaining) }}</b></p>

    @if ($canImport)
        <details class="group rounded-xl border border-gray-200 bg-white text-sm" @if (session('import_errors')) open @endif>
            <summary class="cursor-pointer list-none flex items-center justify-between gap-2 px-4 py-2.5 rounded-xl hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">
                <span class="font-bold text-gray-800">Import dari Excel (tagihan &amp; saldo awal)</span>
                <span class="text-xs font-semibold text-[#15803d]"><span class="group-open:hidden">Buka</span><span class="hidden group-open:inline">Tutup</span></span>
            </summary>
            <div class="px-4 pb-4 pt-2 border-t border-gray-100 space-y-3">
                <p class="text-xs text-gray-700">Satu baris = satu tagihan. Kolom <b>Jenis</b> diisi <b>Tagihan</b> (dijurnal ke akun di Kode Akun) atau <b>Saldo Awal</b> (sisa hutang per vendor, tanpa jurnal, Kode Akun dikosongkan). Kalau ada baris yang salah, tidak ada yang disimpan.</p>
                <form method="POST" action="{{ route('pembelian.non-goods-bills.import-store') }}" enctype="multipart/form-data" class="flex flex-col sm:flex-row sm:items-end gap-2">
                    @csrf
                    <label class="text-xs font-semibold text-gray-700 min-w-0">File Excel
                        <input type="file" name="file" required accept=".xlsx,.xls,.csv" class="mt-1 block w-full text-sm file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:text-xs file:font-bold">
                    </label>
                    <button type="submit" class="cursor-pointer min-h-10 px-4 py-2 rounded-lg bg-[#15803d] text-white text-xs font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Import</button>
                    <a href="{{ route('pembelian.non-goods-bills.import-template') }}" class="min-h-10 inline-flex items-center px-3 py-2 rounded-lg border border-gray-300 bg-white text-xs font-bold text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Unduh template</a>
                </form>
                @error('file')<p class="text-xs font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                @if (session('import_errors'))
                    <ul class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800 list-disc list-inside space-y-0.5" role="alert">
                        @foreach (session('import_errors') as $err)<li>{{ $err }}</li>@endforeach
                    </ul>
                @endif
            </div>
        </details>
    @endif

    <nav class="flex gap-1 overflow-x-auto border-b border-gray-200" aria-label="Status">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('pembelian.non-goods-bills.index', ['tab' => $key === 'semua' ? null : $key, 'q' => $search ?: null]) }}"
               class="whitespace-nowrap px-3 py-2.5 text-sm border-b-2 -mb-px focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded-t {{ $activeTab === $key ? 'border-[#15803d] text-[#14532d] font-bold' : 'border-transparent text-gray-700 hover:text-gray-900' }}"
               @if ($activeTab === $key) aria-current="page" @endif>
                {{ $label }} <span class="ml-1 text-xs tabular-nums {{ $activeTab === $key ? 'text-[#15803d]' : 'text-gray-500' }}">{{ formatNumber($counts[$key] ?? 0) }}</span>
            </a>
        @endforeach
    </nav>

    <form method="GET" class="flex gap-2" role="search">
        @if ($tab)<input type="hidden" name="tab" value="{{ $tab }}">@endif
        <label for="ngb-q" class="sr-only">Cari tagihan</label>
        <input id="ngb-q" type="search" name="q" value="{{ $search }}" placeholder="No. tagihan, kode atau nama vendor"
               class="flex-1 min-w-0 rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none">
        <button type="submit" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Cari</button>
    </form>

    <div class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
        @if ($list->isEmpty())
            <div class="p-10 text-center text-sm text-gray-700 space-y-2">
                @if ($search !== '')
                    <p>Tidak ada tagihan yang cocok dengan "{{ $search }}".</p>
                    <a href="{{ route('pembelian.non-goods-bills.index', ['tab' => $tab]) }}" class="font-bold text-[#15803d] hover:underline underline-offset-2">Hapus pencarian</a>
                @elseif ($activeTab !== 'semua')
                    <p>Tidak ada tagihan berstatus "{{ $tabs[$activeTab] }}". Coba tab lain.</p>
                @else
                    <p>Belum ada tagihan non-barang. Klik Buat tagihan, atau isi Saldo awal hutang untuk hutang lama per vendor.</p>
                @endif
            </div>
        @else
            <ul class="sm:hidden divide-y divide-gray-100">
                @foreach ($list as $b)
                    @php $label = $b->statusLabel(); $overdue = ! $b->isCancelled() && $label !== 'Lunas' && $b->due_date?->isPast(); @endphp
                    <li class="p-4 space-y-1">
                        <div class="flex items-start justify-between gap-2">
                            <a href="{{ route('pembelian.non-goods-bills.show', $b) }}" class="font-bold text-gray-900 hover:text-[#15803d] hover:underline underline-offset-2 break-all">{{ $b->number }}</a>
                            <span class="shrink-0 inline-flex px-2 py-0.5 rounded-md border text-xs font-semibold {{ $tone[$label] ?? '' }}">{{ $label }}</span>
                        </div>
                        <p class="text-sm text-gray-800 break-words">{{ $b->supplier?->perusahaan ?? '-' }}</p>
                        <p class="text-xs text-gray-600">{{ $b->kindLabel() }} · {{ $b->bill_date?->format('d/m/Y') }} · <span class="{{ $overdue ? 'text-red-700 font-semibold' : '' }}">tempo {{ $b->due_date?->format('d/m/Y') }}{{ $overdue ? ' (lewat)' : '' }}</span></p>
                        <p class="text-sm tabular-nums">{{ $rp($b->total) }}@unless ($b->isCancelled()) · sisa <b>{{ $rp($b->invoice?->accountPayable?->remaining ?? $b->total) }}</b>@endunless</p>
                    </li>
                @endforeach
            </ul>
            <div class="hidden sm:block overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                        <tr>
                            <th scope="col" class="px-4 py-3">Nomor</th>
                            <th scope="col" class="px-4 py-3">Vendor</th>
                            <th scope="col" class="px-4 py-3">Jenis</th>
                            <th scope="col" class="px-4 py-3">Jatuh tempo</th>
                            <th scope="col" class="px-4 py-3 text-right">Hutang</th>
                            <th scope="col" class="px-4 py-3 text-right">Sisa</th>
                            <th scope="col" class="px-4 py-3">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($list as $b)
                            @php $label = $b->statusLabel(); $overdue = ! $b->isCancelled() && $label !== 'Lunas' && $b->due_date?->isPast(); @endphp
                            <tr class="hover:bg-gray-50/70">
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <a href="{{ route('pembelian.non-goods-bills.show', $b) }}" class="font-bold text-gray-900 hover:text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">{{ $b->number }}</a>
                                    <span class="block text-xs text-gray-600">{{ $b->bill_date?->format('d/m/Y') }}{{ $b->supplier_ref ? ' · ' . $b->supplier_ref : '' }}</span>
                                </td>
                                <td class="px-4 py-3 text-gray-800">{{ $b->supplier?->perusahaan ?? '-' }}</td>
                                <td class="px-4 py-3 text-gray-800">{{ $b->kindLabel() }}</td>
                                <td class="px-4 py-3 whitespace-nowrap {{ $overdue ? 'text-red-700 font-semibold' : 'text-gray-800' }}">{{ $b->due_date?->format('d/m/Y') }}{{ $overdue ? ' (lewat)' : '' }}</td>
                                <td class="px-4 py-3 text-right tabular-nums font-semibold text-gray-900 whitespace-nowrap">{{ $rp($b->total) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums text-gray-800 whitespace-nowrap">{{ $b->isCancelled() ? '-' : $rp($b->invoice?->accountPayable?->remaining ?? $b->total) }}</td>
                                <td class="px-4 py-3"><span class="inline-flex px-2 py-0.5 rounded-md border text-xs font-semibold whitespace-nowrap {{ $tone[$label] ?? '' }}">{{ $label }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($list->hasPages())
                <div class="px-4 py-3 border-t border-gray-100">{{ $list->links() }}</div>
            @endif
        @endif
    </div>
</div>
@endsection
