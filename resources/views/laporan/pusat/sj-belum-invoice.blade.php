@extends('layouts.app')

@section('title', 'Surat Jalan Belum Diinvoice · Duta Tunggal ERP')

@php
    use App\Services\Reports\Center\UninvoicedDeliveryReport as UR;
    $field = 'mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $seesBranches = in_array('all', (array) (auth()->user()->manage_type ?? []), true) || \App\Support\Access::isSuper(auth()->user());
@endphp

@section('content')
<div class="space-y-5 max-w-6xl">
    @include('laporan.pusat._owner-head', [
        'excelRoute' => 'laporan.sj-belum-invoice.excel',
        'title' => 'Surat Jalan Belum Diinvoice',
        'question' => 'Barang sudah terkirim (Surat Jalan terbit) tetapi belum dibuatkan faktur penjualan. Yang paling lama di atas.',
    ])

    <form method="GET" class="bg-white rounded-2xl border border-gray-200 p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end" aria-label="Filter laporan">
        <label class="text-xs font-semibold text-gray-700">Terbit dari
            <input type="date" name="dari" value="{{ $filters['from'] }}" class="{{ $field }}">
        </label>
        <label class="text-xs font-semibold text-gray-700">Sampai
            <input type="date" name="sampai" value="{{ $filters['to'] }}" class="{{ $field }}">
        </label>
        @if ($seesBranches)
            <label class="text-xs font-semibold text-gray-700">Cabang
                <select name="cabang_id" class="cursor-pointer {{ $field }}">
                    @if ($allBranches)<option value="">Semua cabang</option>@endif
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}" @selected((string) $filters['cabang_id'] === (string) $b->id)>{{ $b->nama }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <button type="submit" class="cursor-pointer min-h-11 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Tampilkan</button>
    </form>

    @if ($errors->any())
        <p class="bg-red-50 border border-red-200 text-red-800 rounded-2xl p-4 text-sm" role="alert">{{ $errors->first() }}</p>
    @endif

    <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="daftar">
        <h2 id="daftar" class="px-4 py-3 border-b border-gray-100 text-sm font-bold text-gray-900">
            {{ number_format($rows->total(), 0, ',', '.') }} Surat Jalan belum diinvoice
        </h2>
        @if ($rows->isEmpty())
            <p class="p-6 text-sm text-gray-700">Semua Surat Jalan pada filter ini sudah dibuatkan faktur penjualan.</p>
        @else
            <ul class="sm:hidden divide-y divide-gray-100">
                @foreach ($rows as $sj)
                    @php $d = UR::describe($sj); @endphp
                    <li class="px-4 py-3 text-sm space-y-1">
                        <div class="flex justify-between gap-3">
                            <a href="{{ route('penjualan.sj.show', $sj->id) }}" class="font-semibold text-[#15803d] hover:underline underline-offset-2 break-all">{{ $sj->sj_number }}</a>
                            <span class="tabular-nums text-gray-700 whitespace-nowrap">{{ $d['age'] !== null ? $d['age'] . ' hari' : '-' }}</span>
                        </div>
                        <div class="text-gray-900">{{ $d['customers'] ?: '-' }}</div>
                        <div class="text-xs text-gray-600 break-words">{{ $sj->issued_at?->translatedFormat('j M Y') }} · SO {{ $d['sos'] ?: '-' }}</div>
                    </li>
                @endforeach
            </ul>
            <div class="hidden sm:block overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-xs font-semibold text-gray-700">
                        <tr>
                            <th scope="col" class="px-4 py-2 text-left whitespace-nowrap">No. Surat Jalan</th>
                            <th scope="col" class="px-4 py-2 text-left whitespace-nowrap">Terbit</th>
                            <th scope="col" class="px-4 py-2 text-right whitespace-nowrap">Umur</th>
                            <th scope="col" class="px-4 py-2 text-left">Customer</th>
                            <th scope="col" class="px-4 py-2 text-left">SO</th>
                            <th scope="col" class="px-4 py-2 text-left">DO (Gudang)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 align-top">
                        @foreach ($rows as $sj)
                            @php $d = UR::describe($sj); @endphp
                            <tr>
                                <td class="px-4 py-2.5 whitespace-nowrap">
                                    <a href="{{ route('penjualan.sj.show', $sj->id) }}" class="font-semibold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">{{ $sj->sj_number }}</a>
                                    @if ($sj->cabang)<span class="block text-xs text-gray-600">{{ $sj->cabang->nama }}</span>@endif
                                </td>
                                <td class="px-4 py-2.5 whitespace-nowrap tabular-nums text-gray-800">{{ $sj->issued_at?->translatedFormat('j M Y') }}</td>
                                <td class="px-4 py-2.5 text-right whitespace-nowrap tabular-nums {{ ($d['age'] ?? 0) > 7 ? 'font-bold text-rose-700' : 'text-gray-800' }}">{{ $d['age'] !== null ? $d['age'] . ' hari' : '-' }}</td>
                                <td class="px-4 py-2.5 text-gray-900">{{ $d['customers'] ?: '-' }}</td>
                                <td class="px-4 py-2.5 text-gray-800 whitespace-nowrap">{{ $d['sos'] ?: '-' }}</td>
                                <td class="px-4 py-2.5 text-gray-800">{{ $d['dos'] ?: '-' }}</td>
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
</div>
@endsection
