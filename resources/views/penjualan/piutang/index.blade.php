@extends('layouts.app', ['title' => 'Piutang Customer'])

@section('content')
@php
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
@endphp
<div class="space-y-6">
    <div>
        <nav class="flex items-center gap-1.5 text-xs text-gray-500 mb-1">
            <span>Penjualan</span>
            <span class="text-gray-300">/</span>
            <span class="text-gray-700 font-semibold">Piutang Customer</span>
        </nav>
        <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
        <h1 class="text-xl font-semibold text-gray-900">Piutang Customer</h1>
        <p class="text-sm text-gray-600 mt-1">Sisa tagihan yang belum dibayar, per customer. Diurutkan dari yang paling banyak lewat jatuh tempo.</p>
        </div>
            @accessRoute('penjualan.piutang.excel')
            <a href="{{ route('penjualan.piutang.excel', request()->query()) }}"
               class="inline-flex shrink-0 items-center gap-2 px-3.5 py-2 bg-[#15803d] hover:bg-[#166534] text-white text-xs font-semibold rounded-xl shadow-sm transition active:scale-[0.98]">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" /></svg>
                <span>Ekspor Excel (saldo per hari ini)</span>
            </a>
            @endaccessRoute
        </div>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white border border-gray-200 rounded-2xl p-4">
            <span class="text-xs font-semibold text-gray-600 block">Sisa piutang</span>
            <div class="text-xl font-bold text-gray-900 mt-1 tabular-nums">{{ $rp($totals->sisa) }}</div>
            <span class="text-xs text-gray-600 mt-0.5 block">{{ number_format((int) $totals->customers, 0, ',', '.') }} customer</span>
        </div>
        <div class="bg-white border border-amber-300 rounded-2xl p-4">
            <span class="text-xs font-semibold text-amber-900 block">Lewat jatuh tempo</span>
            <div class="text-xl font-bold text-amber-900 mt-1 tabular-nums">{{ $rp($totals->lewat) }}</div>
            <span class="text-xs text-gray-600 mt-0.5 block">{{ number_format((int) $totals->customers_lewat, 0, ',', '.') }} customer</span>
        </div>
        <div class="bg-white border border-gray-200 rounded-2xl p-4">
            <span class="text-xs font-semibold text-gray-600 block">Belum jatuh tempo</span>
            <div class="text-xl font-bold text-gray-900 mt-1 tabular-nums">{{ $rp((float) $totals->sisa - (float) $totals->lewat) }}</div>
            <span class="text-xs text-gray-600 mt-0.5 block">Per {{ now()->format('d/m/Y') }}</span>
        </div>
    </div>

    <form method="GET" action="{{ route('penjualan.piutang.index') }}" class="bg-white border border-gray-200 rounded-2xl p-3 flex flex-col sm:flex-row sm:items-center gap-2">
        <label for="piutang-q" class="sr-only">Cari customer</label>
        <input id="piutang-q" type="text" name="q" value="{{ $search }}" placeholder="Nama customer"
            class="flex-1 px-3 py-2 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]">
        <div class="w-full sm:w-52">
            <x-searchable-select name="cabang_id" :options="$cabangs->map(fn ($c) => ['id' => $c->id, 'label' => $c->nama])->values()" :value="$cabangId" placeholder="Semua Cabang" size="sm" :auto-submit="true" />
        </div>
        <label class="inline-flex items-center gap-2 text-sm text-gray-800 px-1">
            <input type="checkbox" name="lewat" value="1" @checked($onlyOverdue) class="rounded border-gray-400 text-[#15803d] focus:ring-[#15803d]">
            Hanya yang lewat tempo
        </label>
        <div class="flex items-center gap-2">
            <button type="submit" class="px-4 py-2 bg-gray-900 hover:bg-black text-white text-sm font-semibold rounded-xl focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-500">Tampilkan</button>
            @if($search !== '' || $cabangId || $onlyOverdue)
                <a href="{{ route('penjualan.piutang.index') }}" class="px-3 py-2 text-sm text-gray-700 hover:text-gray-900 underline underline-offset-2">Reset</a>
            @endif
        </div>
    </form>

    <div class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-gray-50 border-b border-gray-200 text-gray-700 text-xs font-semibold">
                    <tr>
                        <th class="py-3 px-4">Customer</th>
                        <th class="py-3 px-4 text-right">Invoice terbuka</th>
                        <th class="py-3 px-4 text-right">Sisa piutang</th>
                        <th class="py-3 px-4 text-right">Lewat tempo</th>
                        <th class="py-3 px-4 text-right">Terlama</th>
                        <th class="py-3 px-4 text-right">Limit kredit</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 text-gray-800">
                    @forelse($rows as $row)
                        @php $days = $row->oldest_due ? (int) \Carbon\Carbon::parse($row->oldest_due)->diffInDays(now()->startOfDay()) : null; @endphp
                        <tr class="hover:bg-gray-50">
                            <td class="py-3 px-4">
                                <a href="{{ route('penjualan.piutang.show', $row->customer_id) }}" class="font-semibold text-gray-900 hover:text-[#15803d] underline-offset-2 hover:underline">{{ $row->customer_name }}</a>
                                @if((int) $row->legacy_count > 0)
                                    <span class="block text-xs text-gray-600">{{ number_format((int) $row->legacy_count, 0, ',', '.') }} invoice dari V1</span>
                                @endif
                            </td>
                            <td class="py-3 px-4 text-right tabular-nums">{{ number_format((int) $row->invoice_count, 0, ',', '.') }}</td>
                            <td class="py-3 px-4 text-right tabular-nums font-semibold">{{ $rp($row->sisa) }}</td>
                            <td class="py-3 px-4 text-right tabular-nums {{ (float) $row->lewat > 0 ? 'text-amber-900 font-semibold' : 'text-gray-500' }}">{{ (float) $row->lewat > 0 ? $rp($row->lewat) : '-' }}</td>
                            <td class="py-3 px-4 text-right tabular-nums">{{ $days !== null ? number_format($days, 0, ',', '.') . ' hari' : '-' }}</td>
                            <td class="py-3 px-4 text-right tabular-nums text-gray-700">{{ (float) $row->kredit_limit > 0 ? $rp($row->kredit_limit) : '-' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="py-12 text-center text-sm text-gray-700">
                                @if($search !== '' || $cabangId || $onlyOverdue)
                                    Tidak ada piutang terbuka untuk filter ini.
                                    <a href="{{ route('penjualan.piutang.index') }}" class="ml-1 font-semibold text-[#15803d] underline underline-offset-2">Tampilkan semua</a>
                                @else
                                    Semua invoice customer sudah lunas.
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($rows->hasPages())
            <div class="p-4 border-t border-gray-200 bg-gray-50">{{ $rows->links() }}</div>
        @endif
    </div>
</div>
@endsection
