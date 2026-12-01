@extends('layouts.app')

@section('title', 'Tagihan Biaya Vendor · Duta Tunggal ERP')

@php
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $tone = ['Belum dibayar' => 'bg-amber-50 text-amber-900 border-amber-300', 'Dibayar sebagian' => 'bg-amber-50 text-amber-900 border-amber-300',
        'Lunas' => 'bg-[#f0fdf4] text-[#14532d] border-[#86efac]', 'Dibatalkan' => 'bg-red-50 text-red-800 border-red-200'];
    $tabs = ['semua' => 'Semua'] + \App\Http\Controllers\Pembelian\PurchaseCostBillController::TABS;
    $activeTab = $tab ?? 'semua';
@endphp

@section('content')
<div class="space-y-5">
    <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3">
        <div>
            <p class="text-xs font-semibold text-gray-600">Pembelian</p>
            <h1 class="text-2xl font-bold text-gray-900 tracking-tight">Tagihan Biaya Vendor</h1>
            <p class="mt-1 text-sm text-gray-700 max-w-2xl">
                Hutang ke vendor pihak ke-3 (trucking, EMKL, asuransi) dibuat dari REF biaya pembelian yang belum ditagih.
                Hutang = jumlah REF + PPN; PPh 23 dipotong saat bayar di Pembayaran Hutang.
            </p>
        </div>
        @accessRoute('pembelian.cost-bills.create')
            <a href="{{ route('pembelian.cost-bills.create') }}" class="min-h-11 inline-flex items-center justify-center gap-2 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-width="2" d="M12 5v14M5 12h14"/></svg>
                Buat tagihan
            </a>
        @endaccessRoute
    </div>

    @if ($unbilledCount > 0)
        <p class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-900">{{ $unbilledCount }} REF biaya pihak ke-3 belum ditagih vendor.</p>
    @endif

    <nav class="flex gap-1 overflow-x-auto border-b border-gray-200" aria-label="Status">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('pembelian.cost-bills.index', ['tab' => $key === 'semua' ? null : $key, 'q' => $search ?: null]) }}"
               class="whitespace-nowrap px-3 py-2.5 text-sm border-b-2 -mb-px focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded-t {{ $activeTab === $key ? 'border-[#15803d] text-[#14532d] font-bold' : 'border-transparent text-gray-700 hover:text-gray-900' }}"
               @if ($activeTab === $key) aria-current="page" @endif>
                {{ $label }} <span class="ml-1 text-xs tabular-nums {{ $activeTab === $key ? 'text-[#15803d]' : 'text-gray-500' }}">{{ $counts[$key] ?? 0 }}</span>
            </a>
        @endforeach
    </nav>

    <form method="GET" class="flex gap-2" role="search">
        @if ($tab)<input type="hidden" name="tab" value="{{ $tab }}">@endif
        <label for="cb-q" class="sr-only">Cari tagihan</label>
        <input id="cb-q" type="search" name="q" value="{{ $search }}" placeholder="No. tagihan, no. vendor, nama vendor, no. REF"
               class="flex-1 min-w-0 rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none">
        <button type="submit" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Cari</button>
    </form>

    <div class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
        @if ($list->isEmpty())
            <div class="p-10 text-center text-sm text-gray-700 space-y-2">
                @if ($search !== '')
                    <p>Tidak ada tagihan yang cocok dengan "{{ $search }}".</p>
                    <a href="{{ route('pembelian.cost-bills.index', ['tab' => $tab]) }}" class="font-bold text-[#15803d] hover:underline underline-offset-2">Hapus pencarian</a>
                @elseif ($activeTab !== 'semua')
                    <p>Tidak ada tagihan berstatus "{{ $tabs[$activeTab] }}".</p>
                @else
                    <p>Belum ada tagihan biaya vendor. Tagihan dibuat dari REF biaya pihak ke-3 yang dicatat di halaman Invoice Pembelian.</p>
                @endif
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                        <tr>
                            <th scope="col" class="px-4 py-3">Nomor</th>
                            <th scope="col" class="px-4 py-3">Vendor</th>
                            <th scope="col" class="px-4 py-3">REF</th>
                            <th scope="col" class="px-4 py-3 text-right">Hutang</th>
                            <th scope="col" class="px-4 py-3 text-right">Sisa</th>
                            <th scope="col" class="px-4 py-3">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($list as $b)
                            @php $label = $b->statusLabel(); @endphp
                            <tr class="hover:bg-gray-50/70">
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <a href="{{ route('pembelian.cost-bills.show', $b) }}" class="font-bold text-gray-900 hover:text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">{{ $b->number }}</a>
                                    <span class="block text-xs text-gray-600">{{ $b->bill_date?->format('d/m/Y') }} · {{ $b->supplier_ref }}</span>
                                </td>
                                <td class="px-4 py-3 text-gray-800">{{ $b->supplier?->perusahaan ?? '-' }}</td>
                                <td class="px-4 py-3 text-gray-800 text-xs">{{ $b->costs->pluck('number')->implode(', ') ?: '-' }}</td>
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
