@extends('layouts.app')

@section('title', 'Pecah Satuan – Duta Tunggal ERP')

@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <div class="text-xs font-semibold text-gray-500 mb-1">Produksi & Manufaktur</div>
            <h1 class="text-xl font-semibold text-gray-900">Pecah Satuan (Ecer)</h1>
            <p class="text-xs text-gray-500 mt-1">Dus jadi Pcs, karung jadi bungkus. Stok dan HPP langsung pindah ke barang hasil.</p>
        </div>
        @accessRoute('manufaktur.pecah-satuan.create')
        <a href="{{ route('manufaktur.pecah-satuan.create') }}" class="px-4 py-2.5 bg-[#15803d] hover:bg-[#166534] text-white text-xs sm:text-sm font-semibold rounded-xl shadow-sm transition whitespace-nowrap">Buat Pecah Satuan</a>
        @endaccessRoute
    </div>

    <form method="GET" class="flex flex-wrap items-end gap-3">
        <div>
            <label for="search" class="block text-[11px] font-bold text-gray-600 mb-1">Nomor / barang</label>
            <input id="search" type="search" name="search" value="{{ $search }}" placeholder="PS-... atau nama barang" class="px-3 py-2 text-xs sm:text-sm border border-gray-200 rounded-xl focus:ring-1 focus:ring-[#15803d] outline-none">
        </div>
        <button type="submit" class="px-4 py-2 bg-white border border-gray-200 hover:bg-gray-50 text-gray-700 text-xs sm:text-sm font-semibold rounded-xl transition">Cari</button>
    </form>

    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
        @if ($breakdowns->isEmpty())
            <div class="p-10 text-center">
                <p class="text-sm font-semibold text-gray-700">{{ $search ? 'Tidak ada pecah satuan yang cocok. Coba kata lain.' : 'Belum ada pecah satuan. Klik Buat Pecah Satuan untuk memecah barang pertama.' }}</p>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs sm:text-sm">
                    <thead class="bg-gray-50 text-gray-500 text-[11px]">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-bold">Nomor</th>
                            <th scope="col" class="px-4 py-3 font-bold">Tanggal</th>
                            <th scope="col" class="px-4 py-3 font-bold">Gudang</th>
                            <th scope="col" class="px-4 py-3 font-bold">Barang asal</th>
                            <th scope="col" class="px-4 py-3 font-bold">Barang hasil</th>
                            <th scope="col" class="px-4 py-3 font-bold text-right">Biaya produksi</th>
                            <th scope="col" class="px-4 py-3 font-bold text-right">HPP / unit hasil</th>
                            <th scope="col" class="px-4 py-3 font-bold">Dibuat</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($breakdowns as $b)
                            <tr class="hover:bg-gray-50/60">
                                <td class="px-4 py-3 font-semibold whitespace-nowrap"><a href="{{ route('manufaktur.pecah-satuan.show', $b) }}" class="text-[#15803d] hover:underline">{{ $b->breakdown_number }}</a></td>
                                <td class="px-4 py-3 whitespace-nowrap text-gray-700">{{ $b->date?->format('d/m/Y') }}</td>
                                <td class="px-4 py-3 text-gray-700">{{ $b->warehouse->name }}@if ($b->to_warehouse_id && $b->to_warehouse_id !== $b->warehouse_id)<span class="block text-[11px] text-gray-500">ke {{ $b->toWarehouse->name }}</span>@endif</td>
                                <td class="px-4 py-3 text-gray-700"><span class="tabular-nums font-semibold">{{ formatNumber($b->from_qty) }}</span> {{ $b->fromProduct->name }}</td>
                                <td class="px-4 py-3 text-gray-700"><span class="tabular-nums font-semibold">{{ formatNumber($b->to_qty) }}</span> {{ $b->toProduct->name }}</td>
                                <td class="px-4 py-3 text-right text-gray-700">{{ $b->production_cost > 0 ? 'Rp '.formatNumber($b->production_cost) : '-' }}</td>
                                <td class="px-4 py-3 text-right text-gray-900 font-semibold">Rp {{ formatNumber($b->totalValue() / max($b->to_qty, 0.01)) }}</td>
                                <td class="px-4 py-3 text-gray-700">{{ $b->creator->name }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="px-4 py-3 border-t border-gray-100">{{ $breakdowns->links() }}</div>
        @endif
    </div>
</div>
@endsection
