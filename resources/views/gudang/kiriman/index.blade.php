@extends('layouts.app', ['title' => 'Siapkan & Kirim – Checker'])

@section('content')
<div class="max-w-2xl mx-auto space-y-4">

    {{-- Header --}}
    <div class="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-gray-200">
        <div>
            <h1 class="text-xl font-semibold text-gray-900">Siapkan & Kirim</h1>
        </div>

        {{-- Warehouse Selector Dropdown --}}
        <div class="flex flex-wrap items-center gap-2">
            @include('partials.excel-button', ['route' => 'gudang.kiriman.excel', 'params' => ['tab' => $tab, 'warehouse_id' => $currentWarehouseId]])
            <form method="GET" action="{{ route('gudang.kiriman.index') }}" id="warehouseForm">
                <input type="hidden" name="tab" value="{{ $tab }}">
                <select data-searchable
                    name="warehouse_id"
                    onchange="document.getElementById('warehouseForm').submit()"
                    class="text-xs font-bold text-gray-800 bg-white border border-gray-200 rounded-xl px-2.5 py-1.5 focus:outline-none focus:ring-1 focus:ring-[#334155] focus:border-[#334155]"
                >
                    @foreach($warehouses as $wh)
                        <option value="{{ $wh->id }}" {{ $currentWarehouseId == $wh->id ? 'selected' : '' }}>
                            {{ $wh->name }}
                        </option>
                    @endforeach
                </select>
            </form>
        </div>
    </div>

    {{-- Search & Quick Tab Pills --}}
    <div class="space-y-3">
        <form method="GET" action="{{ route('gudang.kiriman.index') }}" class="flex gap-2">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <input type="hidden" name="warehouse_id" value="{{ $currentWarehouseId }}">

            <div class="relative flex-1">
                <input
                    type="text"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Cari no. DO / customer..."
                    class="w-full h-11 border border-gray-200 rounded-xl px-3.5 text-xs text-gray-800 placeholder-gray-400 focus:outline-none focus:ring-1 focus:ring-[#334155] focus:border-[#334155] bg-white"
                >
            </div>
            <button type="submit" class="h-11 px-4 bg-gray-900 text-white rounded-xl text-xs font-bold hover:bg-black transition shadow-sm">
                Cari
            </button>
        </form>

        {{-- Status Filter Tabs --}}
        <div class="flex items-center gap-1.5 overflow-x-auto pb-1 text-xs font-bold scrollbar-none">
            <a
                href="{{ route('gudang.kiriman.index', ['tab' => 'menunggu_stok', 'warehouse_id' => $currentWarehouseId]) }}"
                class="px-3.5 py-1.5 rounded-full whitespace-nowrap {{ $tab === 'menunggu_stok' ? 'bg-[#334155] text-white shadow-sm' : 'bg-white border border-gray-200 text-gray-600 hover:bg-gray-50' }}"
            >
                Menunggu konfirmasi stok ({{ formatNumber($counts['menunggu_stok']) }})
            </a>

            <a
                href="{{ route('gudang.kiriman.index', ['tab' => 'siap_dicek', 'warehouse_id' => $currentWarehouseId]) }}"
                class="px-3.5 py-1.5 rounded-full whitespace-nowrap {{ $tab === 'siap_dicek' ? 'bg-[#334155] text-white shadow-sm' : 'bg-white border border-gray-200 text-gray-600 hover:bg-gray-50' }}"
            >
                Siap dicek ({{ formatNumber($counts['siap_dicek']) }})
            </a>

            <a
                href="{{ route('gudang.kiriman.index', ['tab' => 'menunggu_sj', 'warehouse_id' => $currentWarehouseId]) }}"
                class="px-3.5 py-1.5 rounded-full whitespace-nowrap {{ $tab === 'menunggu_sj' ? 'bg-[#334155] text-white shadow-sm' : 'bg-white border border-gray-200 text-gray-600 hover:bg-gray-50' }}"
            >
                Menunggu SJ ({{ formatNumber($counts['menunggu_sj']) }})
            </a>

            <a
                href="{{ route('gudang.kiriman.index', ['tab' => 'terkirim', 'warehouse_id' => $currentWarehouseId]) }}"
                class="px-3.5 py-1.5 rounded-full whitespace-nowrap {{ $tab === 'terkirim' ? 'bg-[#334155] text-white shadow-sm' : 'bg-white border border-gray-200 text-gray-600 hover:bg-gray-50' }}"
            >
                Terkirim hari ini ({{ formatNumber($counts['terkirim']) }})
            </a>
        </div>
    </div>

    {{-- Active Warehouse Label Pill --}}
    <div>
        <span class="inline-flex items-center text-[11px] font-bold text-[#334155] bg-[#f8fafc] border border-[#cbd5e1] rounded-md px-2.5 py-1">
            {{ $activeWarehouse->name ?? 'Gudang cabang' }}
        </span>
    </div>

    {{-- Cards List DO --}}
    <div class="space-y-3">
        @forelse($deliveryOrders as $do)
            @php
                $primarySO = $do->salesOrders->first();
                $customer = $primarySO?->customer;
                $totalItems = $do->deliveryOrderItem->count();
                $totalPcs = (int) $do->deliveryOrderItem->sum('quantity');
                $isWaitingSJ = $do->status === 'confirmed' && $do->suratJalan->isEmpty();
                $isWaitingStock = in_array($do->status, ['request_stock', 'request_approve'], true);
            @endphp

            @if($isWaitingStock)
                {{-- Card Menunggu Konfirmasi Stok --}}
                <div class="bg-white border border-gray-100 rounded-2xl p-4 shadow-sm space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="font-extrabold text-base text-gray-900">{{ $do->do_number }}</span>
                        <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-semibold text-amber-800 bg-amber-50 border border-amber-200">
                            <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>
                            Menunggu konfirmasi stok
                        </span>
                    </div>

                    <div class="text-xs text-gray-600">
                        <span class="font-semibold text-gray-800">{{ $customer->name ?? 'Customer' }}</span> · {{ $totalItems }} barang · {{ $totalPcs }} pcs
                    </div>
                    <x-ui.created-at variant="line" :model="$do" />

                    <div class="flex items-center justify-between gap-3 pt-1">
                        <a href="{{ route('penjualan.do.show', $do->id) }}" class="text-xs font-bold text-gray-600 hover:text-gray-900 hover:underline">
                            Lihat detail DO
                        </a>

                        @accessRoute('penjualan.do.confirmStock')
                        <form method="POST" action="{{ route('penjualan.do.confirmStock', $do->id) }}">
                            @csrf
                            <button
                                type="submit"
                                class="min-h-[44px] bg-[#334155] hover:bg-[#1e293b] text-white px-4 py-2 rounded-xl font-semibold text-xs shadow-sm transition active:scale-[0.98] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#334155]"
                            >
                                Konfirmasi stok
                            </button>
                        </form>
                        @endaccessRoute
                    </div>
                </div>
            @elseif($isWaitingSJ)
                {{-- Card Menunggu SJ (Dashed) --}}
                <div class="bg-white border border-dashed border-gray-200 rounded-2xl p-4 space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="font-extrabold text-base text-gray-700">{{ $do->do_number }}</span>
                        <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-semibold text-amber-700 bg-amber-50 border border-amber-200">
                            <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>
                            Menunggu SJ
                        </span>
                    </div>
                    <div class="text-xs text-gray-600">
                        {{ $customer->name ?? 'Customer' }} · {{ $totalItems }} barang · {{ $totalPcs }} pcs
                    </div>
                    <x-ui.created-at variant="line" :model="$do" />
                    <div class="text-[11px] text-gray-400">
                        Sudah dicek, menunggu Surat Jalan dari admin.
                    </div>
                </div>
            @else
                {{-- Card Siap Dicek --}}
                <div class="bg-white border border-gray-100 rounded-2xl p-4 shadow-sm space-y-3 hover:border-gray-200 transition">
                    <div class="flex items-center justify-between">
                        <span class="font-extrabold text-base text-gray-900">{{ $do->do_number }}</span>
                        <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-semibold text-blue-700 bg-blue-50 border border-blue-200">
                            <span class="w-1.5 h-1.5 rounded-full bg-blue-500"></span>
                            Siap Dicek
                        </span>
                    </div>

                    <div class="text-xs text-gray-600">
                        <span class="font-semibold text-gray-800">{{ $customer->name ?? 'Customer' }}</span> · {{ $totalItems }} barang · {{ $totalPcs }} pcs
                    </div>
                    <x-ui.created-at variant="line" :model="$do" />

                    <div class="flex items-center justify-between pt-1">
                        <span></span>

                        @accessRoute('gudang.kiriman.check')
                        <a
                            href="{{ route('gudang.kiriman.check', $do->id) }}"
                            class="bg-[#334155] hover:bg-[#1e293b] text-white px-4 py-2 rounded-xl font-semibold text-xs shadow-sm transition active:scale-[0.98]"
                        >
                            Mulai cek
                        </a>
                        @endaccessRoute
                    </div>
                </div>
            @endif
        @empty
            <div class="bg-white border border-gray-100 rounded-2xl p-8 text-center text-gray-400 text-xs">
                Tidak ada kiriman di tab ini. Coba tab lain atau gudang lain.
            </div>
        @endforelse
    </div>

    {{-- Paginasi DO Kiriman --}}
    @if ($deliveryOrders->hasPages())
        <div class="bg-white border border-gray-100 rounded-2xl p-4 shadow-sm">
            {{ $deliveryOrders->links() }}
        </div>
    @endif

    {{-- Bottom Action Link Cetak Picking List --}}
    <div class="pt-4 text-center">
        <a
            href="{{ route('gudang.kiriman.pickingList', ['warehouse_id' => $currentWarehouseId]) }}"
            target="_blank"
            class="inline-flex items-center gap-1.5 text-xs font-bold text-[#334155] hover:text-[#0f172a] hover:underline"
        >
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" stroke-width="2"></path>
            </svg>
            <span>Cetak picking list</span>
        </a>
    </div>

</div>
@endsection
