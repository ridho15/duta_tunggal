@extends('layouts.app', ['title' => 'Laporan Stok & Mutasi'])

@inject('invService', 'App\Services\Reports\InventoryReportService')

@section('content')
<div class="space-y-6">

    {{-- Breadcrumb & Top Bar --}}
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 pb-2 border-b border-gray-200">
        <div>
            <div class="flex items-center gap-2 text-xs text-gray-500 mb-1">
                <a href="{{ route('gudang.stok.index') }}" class="hover:text-gray-700">Gudang & Stok</a>
                <span>&rsaquo;</span>
                <span class="text-gray-800 font-semibold">Laporan Stok & Mutasi</span>
            </div>
            <h1 class="text-xl font-semibold text-gray-900">Laporan Persediaan & Mutasi Stok</h1>
        </div>

        {{-- Action Buttons (PDF & Excel) --}}
        <div class="flex items-center gap-2">
            @accessRoute('gudang.laporan.pdf')
            <a
                href="{{ route('gudang.laporan.pdf', request()->query()) }}"
                target="_blank"
                class="inline-flex items-center gap-2 px-3.5 py-2 bg-white hover:bg-gray-50 text-gray-700 text-xs font-semibold rounded-xl border border-gray-200 shadow-sm transition active:scale-[0.98]"
                title="Cetak PDF"
            >
                <svg class="w-4 h-4 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                </svg>
                <span>Cetak PDF</span>
            </a>
            @endaccessRoute

            @accessRoute('gudang.laporan.excel')
            <a
                href="{{ route('gudang.laporan.excel', request()->query()) }}"
                class="inline-flex items-center gap-2 px-3.5 py-2 bg-[#15803d] hover:bg-[#166534] text-white text-xs font-semibold rounded-xl shadow-sm transition active:scale-[0.98]"
                title="Unduh Excel"
            >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                </svg>
                <span>Ekspor Excel</span>
            </a>
            @endaccessRoute
        </div>
    </div>

    {{-- Mode Selector Tabs --}}
    @php
        $tabs = [
            'stock' => [
                'label' => 'Posisi Stok Fisik',
                'desc' => '',
                'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>',
            ],
            'movement' => [
                'label' => 'Riwayat Keluar-Masuk',
                'desc' => 'Semua transaksi stok: penjualan, pembelian, mutasi, produksi.',
                'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h10"/>',
            ],
            'transfer' => [
                'label' => 'Mutasi Antar Gudang',
                'desc' => 'Gudang asal dan tujuan berdampingan, dengan status kirim dan terima.',
                'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/>',
            ],
            'adjustment' => [
                'label' => 'Penyesuaian Stok',
                'desc' => 'Hanya penyesuaian yang sudah disetujui, dengan alasan dan keterangan.',
                'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"/>',
            ],
            'aging' => [
                'label' => 'Analisis Umur Stok',
                'desc' => 'Aktif ≤30 hari, Slow Moving ≤90 hari, lalu Stagnan dan Dead Stock.',
                'icon' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>',
            ],
        ];
    @endphp

    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-1.5">
        <div class="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-5 gap-1.5">
            @foreach ($tabs as $key => $t)
                @php
                    $isActive = ($type === $key);
                    $url = route('gudang.laporan.index', array_merge(request()->query(), ['type' => $key, 'page' => 1]));
                @endphp
                <a
                    href="{{ $url }}"
                    class="flex items-start gap-3 p-3.5 rounded-xl transition {{ $isActive ? 'bg-[#f0fdf4] border border-[#86efac] shadow-sm' : 'hover:bg-gray-50 border border-transparent text-gray-700' }}"
                >
                    <span class="p-2 rounded-xl {{ $isActive ? 'bg-[#15803d] text-white' : 'bg-gray-100 text-gray-500' }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            {!! $t['icon'] !!}
                        </svg>
                    </span>
                    <div class="flex-1 min-w-0">
                        <span class="text-xs font-bold {{ $isActive ? 'text-[#15803d]' : 'text-gray-900' }}">
                            {{ $t['label'] }}
                        </span>
                        @if ($t['desc'])
                            <p class="text-[11px] mt-0.5 {{ $isActive ? 'text-[#166534]' : 'text-gray-500' }} leading-tight">
                                {{ $t['desc'] }}
                            </p>
                        @endif
                    </div>
                </a>
            @endforeach
        </div>
    </div>

    {{-- Ringkasan KPI Cards --}}
    @if (!empty($kpi))
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
            <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
                <span class="text-[11px] font-bold text-gray-400 block mb-1">
                    Total SKU
                </span>
                <span class="text-base sm:text-lg font-black text-gray-900 font-mono tracking-tight block">
                    {{ number_format($kpi['total_sku'], 0, ',', '.') }} SKU
                </span>
            </div>

            <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
                <span class="text-[11px] font-bold text-gray-400 block mb-1">
                    Total Qty Fisik
                </span>
                <span class="text-base sm:text-lg font-black text-[#15803d] font-mono tracking-tight block">
                    {{ number_format($kpi['total_qty'], 0, ',', '.') }} pcs
                </span>
            </div>

            <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
                <span class="text-[11px] font-bold text-gray-400 block mb-1">
                    Stok Dipesan (Reserved)
                </span>
                <span class="text-base sm:text-lg font-black text-amber-600 font-mono tracking-tight block">
                    {{ number_format($kpi['total_reserved'], 0, ',', '.') }} pcs
                </span>
            </div>

            <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
                <span class="text-[11px] font-bold text-gray-400 block mb-1">
                    Di Bawah Batas Minimum
                </span>
                <span class="text-base sm:text-lg font-black {{ $kpi['low_stock_count'] > 0 ? 'text-red-600' : 'text-gray-900' }} font-mono tracking-tight block">
                    {{ number_format($kpi['low_stock_count'], 0, ',', '.') }} Item
                </span>
            </div>

            <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
                <span class="text-[11px] font-bold text-gray-400 block mb-1">
                    Gudang Aktif
                </span>
                <span class="text-base sm:text-lg font-black text-gray-900 font-mono tracking-tight block">
                    {{ number_format($kpi['total_warehouses'], 0, ',', '.') }} Lokasi
                </span>
            </div>
        </div>
    @endif

    {{-- Filter Toolbar --}}
    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
        <form method="GET" action="{{ route('gudang.laporan.index') }}" class="space-y-3">
            <input type="hidden" name="type" value="{{ $type }}">

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                {{-- Gudang Filter --}}
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">
                        Gudang
                    </label>
                    <select
                        name="warehouse_id"
                        class="w-full text-xs rounded-xl border border-gray-200 px-3 py-2 bg-gray-50 focus:bg-white focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] transition"
                    >
                        <option value="">-- Semua Gudang --</option>
                        @foreach ($warehouses as $w)
                            <option value="{{ $w->id }}" {{ (string)$warehouseId === (string)$w->id ? 'selected' : '' }}>
                                {{ $w->name }} ({{ $w->kode ?? $w->code }})
                            </option>
                        @endforeach
                    </select>
                </div>

                {{-- Produk Filter: pencarian async (ribuan produk tidak dimuat sekaligus) --}}
                <div x-data="productFilter(@js(route('gudang.laporan.products')), @js($selectedProduct?->id), @js($selectedProduct ? trim(($selectedProduct->sku ? $selectedProduct->sku . ' - ' : '') . $selectedProduct->name) : ''))"
                    class="relative" @click.outside="open = false">
                    <label for="product-filter" class="block text-xs font-bold text-gray-700 mb-1">Produk</label>
                    <input type="hidden" name="product_id" :value="selectedId ?? ''">
                    <input id="product-filter" type="text" autocomplete="off" role="combobox" aria-autocomplete="list"
                        aria-controls="product-filter-list" :aria-expanded="open ? 'true' : 'false'"
                        :aria-activedescendant="active >= 0 ? 'product-opt-' + active : null"
                        placeholder="Semua produk (ketik SKU atau nama)" x-model="query"
                        @focus="search()" @input.debounce.300ms="selectedId = null; search()"
                        @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)"
                        @keydown.enter="if (open && active >= 0) { $event.preventDefault(); pick(items[active]) }"
                        @keydown.escape="open = false"
                        class="w-full text-xs rounded-xl border border-gray-200 px-3 py-2 bg-gray-50 focus:bg-white focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] transition">
                    <ul id="product-filter-list" role="listbox" x-show="open" x-cloak
                        class="absolute z-30 left-0 right-0 mt-1 max-h-64 overflow-y-auto bg-white border border-gray-200 rounded-xl shadow-lg list-none p-1 m-0 text-xs">
                        <li role="option" id="product-opt-clear" @mousedown.prevent="clear()" class="px-3 py-2 rounded-lg cursor-pointer text-gray-700 hover:bg-gray-100">Semua produk</li>
                        <template x-for="(item, i) in items" :key="item.id">
                            <li role="option" :id="'product-opt-' + i" :aria-selected="active === i ? 'true' : 'false'"
                                @mousedown.prevent="pick(item)" @mouseenter="active = i"
                                :class="active === i ? 'bg-[#f0fdf4] text-gray-900' : 'text-gray-800'"
                                class="px-3 py-2 rounded-lg cursor-pointer" x-text="item.label"></li>
                        </template>
                        <li x-show="loading" class="px-3 py-2 text-gray-600">Mencari...</li>
                        <li x-show="!loading && !error && items.length === 0" class="px-3 py-2 text-gray-600">Produk tidak ditemukan. Coba SKU atau sebagian nama.</li>
                        <li x-show="error" class="px-3 py-2 text-red-700" x-text="error"></li>
                    </ul>
                </div>

                {{-- Tanggal Mulai (untuk mutasi) --}}
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">
                        Tanggal Mulai {{ ! in_array($type, ['movement', 'adjustment', 'transfer'], true) ? '(As of Date)' : '' }}
                    </label>
                    <input
                        type="date"
                        name="start_date"
                        value="{{ $startDate }}"
                        class="w-full text-xs rounded-xl border border-gray-200 px-3 py-2 bg-gray-50 focus:bg-white focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] transition font-mono"
                    >
                </div>

                {{-- Tanggal Akhir (untuk mutasi) --}}
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-1">
                        Tanggal Akhir
                    </label>
                    <input
                        type="date"
                        name="end_date"
                        value="{{ $endDate }}"
                        class="w-full text-xs rounded-xl border border-gray-200 px-3 py-2 bg-gray-50 focus:bg-white focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] transition font-mono"
                    >
                </div>
            </div>

            {{-- Filter Footer --}}
            <div class="flex flex-wrap items-center justify-end gap-2 pt-2 border-t border-gray-100">
                @if ($type === 'movement')
                    <label class="inline-flex items-center gap-2 text-xs font-bold text-gray-700">Jenis
                        <select name="jenis" class="cursor-pointer text-xs rounded-xl border border-gray-200 px-3 py-2 bg-gray-50 focus:bg-white focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] font-normal">
                            <option value="">Semua jenis</option>
                            @foreach (\App\Models\StockMovement::TYPE_GROUPS as $key => $g)
                                <option value="{{ $key }}" @selected(($filters['jenis'] ?? null) === $key)>{{ $g['label'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="mr-auto inline-flex items-center gap-2 text-xs text-gray-700">
                        <input type="checkbox" name="include_adjustment" value="1" @checked($filters['include_adjustment']) class="rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]">
                        Sertakan penyesuaian stok
                    </label>
                @endif
                <a
                    href="{{ route('gudang.laporan.index', ['type' => $type]) }}"
                    class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-gray-100 hover:bg-gray-200 text-gray-600 text-xs font-semibold rounded-xl transition"
                    title="Reset Filter"
                >
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
                    </svg>
                    <span>Reset</span>
                </a>

                <button
                    type="submit"
                    class="inline-flex items-center gap-1.5 px-4 py-1.5 bg-[#15803d] hover:bg-[#166534] text-white text-xs font-bold rounded-xl shadow-sm transition active:scale-95"
                >
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z" />
                    </svg>
                    <span>Terapkan</span>
                </button>
            </div>
        </form>
    </div>

    {{-- Data Table --}}
    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            @if ($type === 'stock')
                {{-- TABEL MODE POSISI STOK --}}
                <table class="w-full text-left text-xs">
                    <thead class="bg-gray-50/75 border-b border-gray-200 text-gray-600 font-bold text-[11px]">
                        <tr>
                            <th class="px-3.5 py-3">Gudang</th>
                            <th class="px-3.5 py-3">Kode SKU</th>
                            <th class="px-3.5 py-3">Nama Produk</th>
                            <th class="px-3.5 py-3">Rak</th>
                            <th class="px-3.5 py-3 text-right">Qty Fisik</th>
                            <th class="px-3.5 py-3 text-right">Qty Dipesan</th>
                            <th class="px-3.5 py-3 text-right">Qty Minimum</th>
                            <th class="px-3.5 py-3 text-right font-black">Qty Tersedia</th>
                            <th class="px-3.5 py-3 text-center">Status Stok</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($records as $item)
                            @php
                                $qtyOnHand = $invService->qtyOnHand($item);
                                $status = $invService->stockStatusForRecord($item);
                                $badgeClass = match ($status) {
                                    'Habis' => 'bg-red-50 text-red-800 border-red-200',
                                    'Minimum' => 'bg-amber-50 text-amber-800 border-amber-200',
                                    default => 'bg-emerald-50 text-[#15803d] border-emerald-200',
                                };
                            @endphp
                            <tr class="hover:bg-gray-50/80 transition">
                                <td class="px-3.5 py-2.5 font-semibold text-gray-900">
                                    {{ $item->warehouse->name ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 font-mono font-bold text-gray-900">
                                    {{ $item->product->sku ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 font-medium text-gray-800">
                                    {{ $item->product->name ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 text-gray-600 font-mono">
                                    {{ $item->rak->nama_rak ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono text-gray-800">
                                    {{ number_format((float) $item->qty_available, 0, ',', '.') }}
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono text-amber-600">
                                    {{ number_format((float) $item->qty_reserved, 0, ',', '.') }}
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono text-gray-500">
                                    {{ number_format((float) $item->qty_min, 0, ',', '.') }}
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono font-extrabold text-gray-900">
                                    {{ number_format($qtyOnHand, 0, ',', '.') }}
                                </td>
                                <td class="px-3.5 py-2.5 text-center">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold border {{ $badgeClass }}">
                                        {{ $status }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center py-12 text-gray-400">
                                    Tidak ada stok yang cocok. Coba ubah filter.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>

            @elseif ($type === 'movement')
                {{-- TABEL MODE RIWAYAT MUTASI --}}
                <table class="w-full text-left text-xs">
                    <thead class="bg-gray-50/75 border-b border-gray-200 text-gray-600 font-bold text-[11px]">
                        <tr>
                            <th class="px-3.5 py-3">Tanggal</th>
                            <th class="px-3.5 py-3">Kode SKU</th>
                            <th class="px-3.5 py-3">Nama Produk</th>
                            <th class="px-3.5 py-3">Gudang</th>
                            <th class="px-3.5 py-3">Rak</th>
                            <th class="px-3.5 py-3 text-center">Tipe Mutasi</th>
                            <th class="px-3.5 py-3 text-right font-black">Perubahan Qty</th>
                            <th class="px-3.5 py-3">Referensi</th>
                            <th class="px-3.5 py-3">Catatan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($records as $m)
                            @php
                                $ref = $invService->movementReference($m);
                                $signed = $m->signedQuantity();
                                $isPositive = $signed > 0;
                            @endphp
                            <tr class="hover:bg-gray-50/80 transition">
                                <td class="px-3.5 py-2.5 font-mono text-gray-600">
                                    {{ \Carbon\Carbon::parse($m->date)->format('d/m/Y') }}
                                </td>
                                <td class="px-3.5 py-2.5 font-mono font-bold text-gray-900">
                                    {{ $m->product->sku ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 font-medium text-gray-800">
                                    {{ $m->product->name ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 text-gray-700">
                                    {{ $m->warehouse->name ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 text-gray-600 font-mono">
                                    {{ $m->rak->nama_rak ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 text-center">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold border bg-gray-50 text-gray-700 border-gray-200">
                                        {{ $m->typeLabel() }}
                                    </span>
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono font-extrabold {{ $isPositive ? 'text-[#15803d]' : 'text-red-600' }}">
                                    {{ $isPositive ? '+' : '−' }}{{ number_format(abs($signed), 0, ',', '.') }}
                                </td>
                                <td class="px-3.5 py-2.5 font-mono text-[11px] text-gray-600">
                                    {{ $ref }}
                                </td>
                                <td class="px-3.5 py-2.5 text-gray-500 text-[11px]">
                                    {{ $m->notes ?: '-' }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center py-12 text-gray-400">
                                    Tidak ada mutasi pada periode ini. Coba ubah tanggal.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>

            @elseif ($type === 'transfer')
                @php
                    $tone = fn (string $st) => match (true) {
                        str_starts_with($st, 'Diterima semua'), str_starts_with($st, 'Dikirim semua') => 'bg-[#f0fdf4] text-[#166534] border-[#86efac]',
                        str_contains($st, 'sebagian'), $st === 'Dalam perjalanan' => 'bg-amber-50 text-amber-800 border-amber-200',
                        default => 'bg-gray-50 text-gray-700 border-gray-200',
                    };
                    $qn = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
                @endphp
                <table class="w-full text-xs text-left">
                    <thead class="bg-gray-50 text-gray-600 border-b border-gray-200">
                        <tr>
                            <th class="px-3.5 py-3">Tanggal · No. Mutasi</th>
                            <th class="px-3.5 py-3">Produk</th>
                            <th class="px-3.5 py-3 border-l border-gray-200">Gudang Asal</th>
                            <th class="px-3.5 py-3 text-right whitespace-nowrap">Diminta</th>
                            <th class="px-3.5 py-3 text-right whitespace-nowrap">Dikirim</th>
                            <th class="px-3.5 py-3 border-l border-gray-200">Gudang Tujuan</th>
                            <th class="px-3.5 py-3 text-right whitespace-nowrap">Diterima</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($records as $r)
                            @php $st = \App\Services\Reports\InventoryReportService::transferStatus($r); @endphp
                            <tr class="hover:bg-gray-50/80 align-top">
                                <td class="px-3.5 py-2.5 whitespace-nowrap">
                                    <span class="font-mono text-gray-600">{{ \Carbon\Carbon::parse($r->transfer_date)->format('d/m/Y') }}</span>
                                    <span class="block font-mono font-semibold text-gray-900">{{ $r->transfer_number }}</span>
                                </td>
                                <td class="px-3.5 py-2.5"><span class="font-mono font-bold text-gray-900">{{ $r->sku }}</span><span class="block text-gray-800">{{ $r->product }}</span></td>
                                <td class="px-3.5 py-2.5 border-l border-gray-100">
                                    <span class="block text-gray-900">{{ $r->from_code ?: $r->from_name }}</span>
                                    <span class="mt-1 inline-flex px-2 py-0.5 rounded-full text-[10px] font-bold border {{ $tone($st['from']) }}">{{ $st['from'] }}</span>
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono text-gray-700">{{ $qn($r->requested) }}</td>
                                <td class="px-3.5 py-2.5 text-right font-mono font-bold text-gray-900">{{ $qn($r->shipped) }}</td>
                                <td class="px-3.5 py-2.5 border-l border-gray-100">
                                    <span class="block text-gray-900">{{ $r->to_code ?: $r->to_name }}</span>
                                    <span class="mt-1 inline-flex px-2 py-0.5 rounded-full text-[10px] font-bold border {{ $tone($st['to']) }}">{{ $st['to'] }}</span>
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono font-bold text-gray-900">{{ $qn($r->received) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center py-12 text-gray-600">Tidak ada mutasi antar gudang di periode ini. Ubah tanggal atau gudang.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @elseif ($type === 'adjustment')
                {{-- TABEL MODE PENYESUAIAN STOK --}}
                <table class="w-full text-left text-xs">
                    <thead class="bg-gray-50/75 border-b border-gray-200 text-gray-600 font-bold text-[11px]">
                        <tr>
                            <th class="px-3.5 py-3">Tanggal</th>
                            <th class="px-3.5 py-3">No. Penyesuaian</th>
                            <th class="px-3.5 py-3">Gudang</th>
                            <th class="px-3.5 py-3">Produk</th>
                            <th class="px-3.5 py-3 text-right">Sebelum</th>
                            <th class="px-3.5 py-3 text-right">Sesudah</th>
                            <th class="px-3.5 py-3 text-right font-black">Selisih</th>
                            <th class="px-3.5 py-3 text-right">Nilai Selisih</th>
                            <th class="px-3.5 py-3">Alasan</th>
                            <th class="px-3.5 py-3">Keterangan</th>
                            <th class="px-3.5 py-3">Dibuat Oleh</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($records as $a)
                            @php $adj = $a->stockAdjustment; $diff = (float) $a->difference_qty; @endphp
                            <tr class="hover:bg-gray-50/50">
                                <td class="px-3.5 py-2.5 text-gray-600 font-mono">{{ $adj->adjustment_date?->format('d/m/Y') }}</td>
                                <td class="px-3.5 py-2.5 font-mono font-bold">
                                    <a href="{{ route('gudang.adjustment.show', $adj->id) }}" class="text-[#15803d] hover:underline">{{ $adj->adjustment_number }}</a>
                                </td>
                                <td class="px-3.5 py-2.5 text-gray-700">{{ $adj->warehouse->name ?? '-' }}</td>
                                <td class="px-3.5 py-2.5 text-gray-900">{{ $a->product->name ?? '-' }}<span class="block text-[11px] text-gray-500">{{ $a->product->sku }}{{ $a->rak->name ? ' · ' . $a->rak->name : '' }}</span></td>
                                <td class="px-3.5 py-2.5 text-right font-mono text-gray-600">{{ formatNumber($a->current_qty) }}</td>
                                <td class="px-3.5 py-2.5 text-right font-mono text-gray-600">{{ formatNumber($a->adjusted_qty) }}</td>
                                <td class="px-3.5 py-2.5 text-right font-mono font-bold {{ $diff < 0 ? 'text-rose-700' : 'text-[#15803d]' }}">{{ $diff > 0 ? '+' : '' }}{{ formatNumber($diff) }}</td>
                                <td class="px-3.5 py-2.5 text-right font-mono text-gray-700">{{ \App\Helpers\MoneyHelper::rupiah($a->difference_value) }}</td>
                                <td class="px-3.5 py-2.5 text-gray-700 min-w-40">{{ $adj->reason ?: '-' }}</td>
                                <td class="px-3.5 py-2.5 text-gray-600 min-w-48 whitespace-pre-line">{{ trim(($adj->notes ?? '') . ($a->notes ? ' / ' . $a->notes : ''), ' /') ?: '-' }}</td>
                                <td class="px-3.5 py-2.5 text-gray-600">{{ $adj->creator->name ?? '-' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="11" class="text-center py-12 text-gray-500">
                                    Tidak ada penyesuaian stok yang disetujui pada periode ini. Coba ubah tanggal atau gudang.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>

            @else
                {{-- TABEL MODE AGING STOK --}}
                <table class="w-full text-left text-xs">
                    <thead class="bg-gray-50/75 border-b border-gray-200 text-gray-600 font-bold text-[11px]">
                        <tr>
                            <th class="px-3.5 py-3">Gudang</th>
                            <th class="px-3.5 py-3">Kode SKU</th>
                            <th class="px-3.5 py-3">Nama Produk</th>
                            <th class="px-3.5 py-3">Rak</th>
                            <th class="px-3.5 py-3 text-right">Qty Tersedia</th>
                            <th class="px-3.5 py-3 text-right">Qty Dipesan</th>
                            <th class="px-3.5 py-3 text-right font-black">Qty On Hand</th>
                            <th class="px-3.5 py-3 text-center">Terakhir Mutasi</th>
                            <th class="px-3.5 py-3 text-right">Hari di Gudang</th>
                            <th class="px-3.5 py-3 text-center">Kategori Aging</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse ($records as $item)
                            @php
                                $invService->primeLastMovements($records->getCollection());   // sekali per halaman; berikutnya tanpa kueri
                                $qtyOnHand = $invService->qtyOnHand($item);
                                $lastMove = $invService->lastMovementDateForRecord($item);
                                $days = $invService->agingDaysForRecord($item);
                                $cat = $invService->agingCategoryForRecord($item);
                                $badgeClass = match ($cat) {
                                    'Aktif' => 'bg-emerald-50 text-[#15803d] border-emerald-200',
                                    'Slow Moving' => 'bg-amber-50 text-amber-800 border-amber-200',
                                    'Stagnan' => 'bg-orange-50 text-orange-800 border-orange-200',
                                    'Dead Stock' => 'bg-red-50 text-red-800 border-red-200',
                                    default => 'bg-gray-50 text-gray-700 border-gray-200',
                                };
                            @endphp
                            <tr class="hover:bg-gray-50/80 transition">
                                <td class="px-3.5 py-2.5 font-semibold text-gray-900">
                                    {{ $item->warehouse->name ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 font-mono font-bold text-gray-900">
                                    {{ $item->product->sku ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 font-medium text-gray-800">
                                    {{ $item->product->name ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 text-gray-600 font-mono">
                                    {{ $item->rak->nama_rak ?? '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono text-gray-800">
                                    {{ number_format((float) $item->qty_available, 0, ',', '.') }}
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono text-amber-600">
                                    {{ number_format((float) $item->qty_reserved, 0, ',', '.') }}
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono font-extrabold text-gray-900">
                                    {{ number_format($qtyOnHand, 0, ',', '.') }}
                                </td>
                                <td class="px-3.5 py-2.5 text-center font-mono text-gray-600">
                                    {{ $lastMove ? $lastMove->format('d/m/Y') : '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 text-right font-mono font-bold text-gray-900">
                                    {{ $days !== null ? $days . ' hari' : '-' }}
                                </td>
                                <td class="px-3.5 py-2.5 text-center">
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold border {{ $badgeClass }}">
                                        {{ $cat }}
                                    </span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="text-center py-12 text-gray-400">
                                    Tidak ada stok untuk dianalisis. Coba ubah filter.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            @endif
        </div>

        {{-- Pagination Footer --}}
        <div class="px-4 py-3 border-t border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <span class="text-xs text-gray-500 font-mono">
                Menampilkan {{ $records->firstItem() ?? 0 }} - {{ $records->lastItem() ?? 0 }} dari {{ formatNumber($records->total()) }} baris
            </span>

            <div>
                {{ $records->links() }}
            </div>
        </div>
    </div>

</div>
<script>
    // Filter produk Laporan Gudang: cari di server, hasil terakhir saja yang dipakai (balasan lama diabaikan)
    function productFilter(url, initialId, initialLabel) {
        return {
            query: initialLabel, selectedId: initialId, items: [], open: false, loading: false, error: '', active: -1, seq: 0,
            async search() {
                const mine = ++this.seq;
                this.open = true; this.loading = true; this.error = '';
                try {
                    const res = await fetch(url + '?q=' + encodeURIComponent(this.selectedId ? '' : this.query), { headers: { Accept: 'application/json' } });
                    if (!res.ok) throw new Error(res.status === 403 ? 'Anda tidak punya akses Laporan Gudang. Minta Owner mencentang aksesnya.' : 'Server membalas ' + res.status + '. Muat ulang halaman lalu coba lagi.');
                    const data = await res.json();
                    if (mine !== this.seq) return;
                    this.items = data.items || []; this.active = this.items.length ? 0 : -1;
                } catch (e) {
                    if (mine !== this.seq) return;
                    this.items = []; this.error = e.message.startsWith('Anda') || e.message.startsWith('Server') ? e.message : 'Koneksi terputus. Periksa jaringan lalu ketik ulang.';
                } finally {
                    if (mine === this.seq) this.loading = false;
                }
            },
            move(step) { if (!this.open) { this.search(); return; } if (this.items.length) this.active = (this.active + step + this.items.length) % this.items.length; },
            pick(item) { this.selectedId = item.id; this.query = item.label; this.open = false; },
            clear() { this.selectedId = null; this.query = ''; this.open = false; },
        };
    }
</script>
@endsection
