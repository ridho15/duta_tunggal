@extends('layouts.app')

@section('title', 'Modal Tertahan di Stok · Duta Tunggal ERP')

@php
    use App\Services\Reports\Center\SlowStockReport as SSR;
    $rp = fn ($v) => 'Rp ' . number_format(round((float) $v), 0, ',', '.');
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
    $field = 'mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $total = collect($summary)->sum('value');
    $slowValue = $summary['never']['value'] + $summary['gt180']['value'] + $summary['91_180']['value'];
    $slowProducts = $summary['never']['products'] + $summary['gt180']['products'] + $summary['91_180']['products'];
    $q = fn (array $extra) => route('laporan.stok-lambat.index', array_merge(request()->except('page'), $extra));
    $bucketTitle = $bucket === 'slow' ? 'Belum pernah terjual atau tidak terjual lebih dari 90 hari' : SSR::BUCKETS[$bucket];
    // Batang kelompok lambat = amber, laku = hijau (warna berarti, bukan hiasan)
    $tone = ['never' => 'bg-amber-600', 'gt180' => 'bg-amber-500', '91_180' => 'bg-amber-400', '31_90' => 'bg-[#86efac]', 'le30' => 'bg-[#15803d]'];
@endphp

@section('content')
<div class="space-y-5 max-w-6xl">
    @include('laporan.pusat._owner-head', [
        'title' => 'Modal Tertahan di Stok',
        'question' => 'Berapa uang yang tertahan di barang yang lama tidak laku, dan barang apa saja. Nilai = stok sekarang × HPP rata-rata; "terakhir terjual" dari tanggal faktur penjualan terakhir.',
    ])

    @if (in_array('all', (array) (auth()->user()->manage_type ?? []), true) || \App\Support\Access::isSuper(auth()->user()))
        <form method="GET" class="bg-white rounded-2xl border border-gray-200 p-4 flex flex-col sm:flex-row gap-3 sm:items-end" aria-label="Filter cabang">
            <input type="hidden" name="kelompok" value="{{ $bucket }}">
            <label class="text-xs font-semibold text-gray-700 sm:w-72">Cabang (lokasi gudang)
                <select name="cabang_id" class="cursor-pointer {{ $field }}">
                    <option value="">Semua cabang</option>
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}" @selected((string) $cabangId === (string) $b->id)>{{ $b->nama }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="cursor-pointer min-h-11 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Tampilkan</button>
        </form>
    @endif

    @if ($total < 1)
        <p class="bg-white rounded-2xl border border-gray-200 p-6 text-sm text-gray-700">
            Tidak ada stok bernilai di gudang {{ $cabangId ? 'cabang ini' : '' }}. Bila stok ada tetapi nilainya nol, isi HPP produk lewat penerimaan barang atau master produk.
        </p>
    @else
        <section aria-labelledby="inti" class="bg-white rounded-2xl border border-gray-200 p-5 space-y-4">
            <div>
                <h2 id="inti" class="text-xs font-semibold text-gray-600">Nilai stok sekarang {{ $rp($total) }}</h2>
                <p class="mt-2 text-lg text-gray-900 leading-relaxed">
                    <b class="tabular-nums {{ $slowValue > 0 ? 'text-amber-800' : 'text-[#14532d]' }}">{{ $rp($slowValue) }}</b>
                    ({{ number_format($slowValue / $total * 100, 1, ',', '.') }}% dari nilai stok) tertahan di {{ $slowProducts }} produk yang belum pernah terjual atau tidak terjual lebih dari 90 hari.
                </p>
            </div>
            {{-- "Nilai stok menurut kapan terakhir terjual": tiap baris = filter tabel di bawah --}}
            <ul class="space-y-1.5" aria-label="Nilai stok menurut kapan terakhir terjual">
                @foreach (SSR::BUCKETS as $key => $label)
                    @php $v = $summary[$key]['value']; $sel = $bucket === $key; @endphp
                    <li>
                        <a href="{{ $q(['kelompok' => $key]) }}" class="grid grid-cols-[1fr_auto] sm:grid-cols-[18rem_1fr_9rem] gap-x-3 gap-y-1 items-center rounded-xl px-2 py-1.5 text-sm hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 {{ $sel ? 'bg-gray-50 font-bold' : '' }}" @if ($sel) aria-current="true" @endif>
                            <span class="text-gray-800">{{ $label }} <span class="text-xs font-normal text-gray-600">({{ $summary[$key]['products'] }} produk)</span></span>
                            <span class="order-last col-span-2 sm:col-span-1 sm:order-none h-2.5 rounded bg-gray-100 overflow-hidden" aria-hidden="true">
                                <span class="block h-full {{ $tone[$key] }}" style="width: {{ $v / $total * 100 }}%"></span>
                            </span>
                            <span class="text-right tabular-nums text-gray-900">{{ $rp($v) }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
            @if ($bucket !== 'slow')
                <a href="{{ $q(['kelompok' => 'slow']) }}" class="inline-block text-xs font-bold text-[#15803d] hover:underline underline-offset-2">Tampilkan semua yang lebih dari 90 hari</a>
            @endif
        </section>

        <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="daftar">
            <h2 id="daftar" class="px-4 py-3 border-b border-gray-100 text-sm font-bold text-gray-900">{{ $bucketTitle }}, nilai terbesar dulu</h2>
            @if ($rows->isEmpty())
                <p class="p-6 text-sm text-gray-700">Tidak ada produk di kelompok ini. Pilih kelompok lain di atas.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 text-xs font-semibold text-gray-700">
                            <tr>
                                <th scope="col" class="px-4 py-2 text-left">Produk</th>
                                <th scope="col" class="px-4 py-2 text-right whitespace-nowrap">Nilai tertahan</th>
                                <th scope="col" class="px-4 py-2 text-left whitespace-nowrap">Terakhir terjual</th>
                                <th scope="col" class="px-4 py-2 text-right">Qty</th>
                                <th scope="col" class="px-4 py-2 text-right whitespace-nowrap">HPP rata-rata</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($rows as $r)
                                <tr>
                                    <td class="px-4 py-2.5"><span class="font-semibold text-gray-900">{{ $r->name }}</span><span class="block text-xs text-gray-600">{{ $r->sku }}</span></td>
                                    <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap font-bold text-gray-900">{{ $rp($r->value) }}</td>
                                    <td class="px-4 py-2.5 whitespace-nowrap {{ $r->last_sold ? 'text-gray-800' : 'text-amber-800 font-semibold' }}">
                                        {{ $r->last_sold ? \Illuminate\Support\Carbon::parse($r->last_sold)->translatedFormat('j M Y') . ' (' . $r->days . ' hari)' : 'Belum pernah' }}
                                    </td>
                                    <td class="px-4 py-2.5 text-right tabular-nums text-gray-800">{{ $num($r->qty) }}</td>
                                    <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap text-gray-700">{{ $rp($r->cost_price) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if ($rows->hasPages())
                    <div class="px-4 py-3 border-t border-gray-100">{{ $rows->links() }}</div>
                @endif
            @endif
        </section>
    @endif
</div>
@endsection
