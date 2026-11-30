@extends('layouts.app')

@section('title', 'Laba per Produk & Customer · Duta Tunggal ERP')

@php
    $rp = fn ($v) => ($v < 0 ? '-' : '') . 'Rp ' . number_format(abs(round((float) $v)), 0, ',', '.');
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
    $field = 'mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $byCustomer = $filters['by'] === 'customer';
    $unit = $byCustomer ? 'customer' : 'produk';
    $q = fn (array $extra) => route('laporan.laba-produk-customer.index', array_merge(request()->except('page'), $extra));
    $tab = 'min-h-11 inline-flex items-center px-4 text-sm rounded-xl focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40';
    $period = \Illuminate\Support\Carbon::parse($filters['date_from'])->translatedFormat('j M Y') . ' sampai ' . \Illuminate\Support\Carbon::parse($filters['date_to'])->translatedFormat('j M Y');
@endphp

@section('content')
<div class="space-y-5 max-w-6xl">
    @include('laporan.pusat._owner-head', [
        'title' => 'Laba per Produk & Customer',
        'question' => 'Produk dan customer mana yang paling menghasilkan laba kotor, dan mana yang rugi. Penjualan tanpa PPN dan ongkir, sebelum nota kredit.',
    ])

    <form method="GET" class="bg-white rounded-2xl border border-gray-200 p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end" aria-label="Filter laporan">
        <input type="hidden" name="by" value="{{ $filters['by'] }}">
        <input type="hidden" name="urut" value="{{ $filters['urut'] }}">
        <label class="text-xs font-semibold text-gray-700">Tanggal faktur dari
            <input type="date" name="date_from" value="{{ $filters['date_from'] }}" class="{{ $field }}">
        </label>
        <label class="text-xs font-semibold text-gray-700">Sampai
            <input type="date" name="date_to" value="{{ $filters['date_to'] }}" class="{{ $field }}">
            @error('date_to')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
        </label>
        @if (in_array('all', (array) (auth()->user()->manage_type ?? []), true) || \App\Support\Access::isSuper(auth()->user()))
            <label class="text-xs font-semibold text-gray-700">Cabang
                <select name="cabang_id" class="cursor-pointer {{ $field }}">
                    <option value="">Semua cabang</option>
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}" @selected((string) $filters['cabang_id'] === (string) $b->id)>{{ $b->nama }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <button type="submit" class="cursor-pointer min-h-11 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Tampilkan</button>
    </form>

    @if ($totals['invoices'] === 0)
        <p class="bg-white rounded-2xl border border-gray-200 p-6 text-sm text-gray-700">
            Tidak ada faktur penjualan pada {{ $period }}. Ubah tanggal di atas, atau pastikan faktur sudah diterbitkan (faktur draf dan batal tidak dihitung).
        </p>
    @else
        <section aria-labelledby="inti" class="bg-white rounded-2xl border border-gray-200 p-5">
            <h2 id="inti" class="text-xs font-semibold text-gray-600">{{ $period }} · {{ $totals['invoices'] }} faktur</h2>
            <p class="mt-2 text-lg text-gray-900 leading-relaxed">
                Laba kotor <b class="tabular-nums {{ $totals['gross'] < 0 ? 'text-red-700' : 'text-[#14532d]' }}">{{ $rp($totals['gross']) }}</b>
                dari penjualan <b class="tabular-nums">{{ $rp($totals['sales']) }}</b>
                (margin {{ $totals['margin'] === null ? '-' : number_format($totals['margin'], 1, ',', '.') . '%' }}).
            </p>
            <p class="mt-1 text-sm text-gray-700">
                @if ($pareto['top80'] > 0)
                    {{ $pareto['top80'] }} dari {{ $pareto['rows'] }} {{ $unit }} menghasilkan 80% laba kotor.
                @endif
                @if ($pareto['losing'] > 0)
                    <b class="text-red-700">{{ $pareto['losing'] }} {{ $unit }} rugi</b> (harga jual di bawah HPP);
                    <a href="{{ $q(['urut' => 'terendah']) }}" class="font-bold text-[#15803d] hover:underline underline-offset-2">lihat yang rugi dulu</a>.
                @endif
            </p>
            @if ($totals['estimated'] > 0)
                <p class="mt-2 text-xs text-gray-600">{{ $totals['estimated'] }} baris faktur belum punya HPP saat posting; HPP-nya diperkirakan dari HPP rata-rata produk saat ini (ditandai *).</p>
            @endif
        </section>

        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
            <nav class="flex gap-2" aria-label="Kelompokkan per">
                <a href="{{ $q(['by' => 'produk']) }}" class="{{ $tab }} {{ ! $byCustomer ? 'bg-[#15803d] text-white font-bold' : 'bg-white border border-gray-300 text-gray-800 hover:bg-gray-50' }}" @if (! $byCustomer) aria-current="page" @endif>Per produk</a>
                <a href="{{ $q(['by' => 'customer']) }}" class="{{ $tab }} {{ $byCustomer ? 'bg-[#15803d] text-white font-bold' : 'bg-white border border-gray-300 text-gray-800 hover:bg-gray-50' }}" @if ($byCustomer) aria-current="page" @endif>Per customer</a>
            </nav>
            <nav class="flex gap-2 text-sm" aria-label="Urutan">
                <a href="{{ $q(['urut' => 'tertinggi']) }}" class="{{ $tab }} {{ $filters['urut'] === 'tertinggi' ? 'font-bold text-[#14532d] underline underline-offset-4' : 'text-gray-700 hover:text-gray-900' }}">Laba tertinggi</a>
                <a href="{{ $q(['urut' => 'terendah']) }}" class="{{ $tab }} {{ $filters['urut'] === 'terendah' ? 'font-bold text-[#14532d] underline underline-offset-4' : 'text-gray-700 hover:text-gray-900' }}">Laba terendah / rugi</a>
            </nav>
        </div>

        <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-label="Daftar laba per {{ $unit }}">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-xs font-semibold text-gray-700">
                        <tr>
                            <th scope="col" class="px-4 py-2 text-left">{{ $byCustomer ? 'Customer' : 'Produk' }}</th>
                            <th scope="col" class="px-4 py-2 text-right whitespace-nowrap">Laba kotor</th>
                            <th scope="col" class="px-4 py-2 text-right">Margin</th>
                            <th scope="col" class="px-4 py-2 text-right whitespace-nowrap">Porsi laba</th>
                            <th scope="col" class="px-4 py-2 text-right">Penjualan</th>
                            <th scope="col" class="px-4 py-2 text-right">HPP</th>
                            <th scope="col" class="px-4 py-2 text-right">{{ $byCustomer ? 'Faktur' : 'Qty' }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($rows as $r)
                            @php $margin = (float) $r->sales != 0 ? (float) $r->gross / (float) $r->sales * 100 : null; $loss = (float) $r->gross < 0; @endphp
                            <tr class="{{ $loss ? 'bg-red-50/50' : '' }}">
                                <td class="px-4 py-2.5">
                                    <span class="font-semibold text-gray-900">{{ $r->name }}</span>
                                    <span class="block text-xs text-gray-600">{{ $r->code }}</span>
                                </td>
                                <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap font-bold {{ $loss ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($r->gross) }}{{ $r->estimated > 0 ? '*' : '' }}</td>
                                <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap {{ $loss ? 'text-red-700' : 'text-gray-800' }}">{{ $margin === null ? '-' : number_format($margin, 1, ',', '.') . '%' }}</td>
                                <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap text-gray-700">{{ $totals['gross'] > 0 && ! $loss ? number_format((float) $r->gross / $totals['gross'] * 100, 1, ',', '.') . '%' : '-' }}</td>
                                <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap text-gray-800">{{ $rp($r->sales) }}</td>
                                <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap text-gray-700">{{ $rp($r->hpp) }}</td>
                                <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap text-gray-700">{{ $num($r->qty) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($rows->hasPages())
                <div class="px-4 py-3 border-t border-gray-100">{{ $rows->links() }}</div>
            @endif
        </section>
    @endif
</div>
@endsection
