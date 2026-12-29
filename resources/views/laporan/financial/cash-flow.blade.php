@extends('layouts.app')

@section('title', 'Laporan Arus Kas – Duta Tunggal ERP')

@php
    $rp = function ($v) {
        $v = round((float) $v, 2);
        $s = 'Rp ' . number_format(abs($v), 0, ',', '.');

        return $v < 0 ? '(' . $s . ')' : $s;
    };
    $sections = $reportData['sections'] ?? [];
    $diff = (float) ($reportData['reconciliation']['difference'] ?? 0);
    $net = (float) ($reportData['net_change'] ?? 0);
    $field = 'w-full px-3 py-2 text-xs border border-gray-300 rounded-lg focus:ring-1 focus:ring-emerald-500 text-gray-900 bg-white';
    $printQuery = array_filter(['startDate' => $startDate, 'endDate' => $endDate, 'method' => $method, 'branchIds' => $cabangId ? [$cabangId] : null]);
@endphp

@section('content')
<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 text-xs font-semibold text-gray-500 mb-1">
                <a href="{{ route('laporan.financial.index') }}" class="hover:text-gray-700">Laporan</a>
                <span class="text-gray-300">/</span>
                <a href="{{ route('laporan.financial.index') }}" class="hover:text-gray-700">Keuangan</a>
                <span class="text-gray-300">/</span>
                <span class="text-[#15803d] font-bold">Arus Kas</span>
            </div>
            <h1 class="text-xl font-semibold text-gray-900">Arus Kas</h1>
            <p class="mt-1 text-sm text-gray-600">Kas &amp; bank masuk dan keluar dari buku besar, dikelompokkan per kegiatan operasi, investasi, dan pendanaan.</p>
        </div>
        <div class="flex items-center gap-2.5 flex-wrap">
            @include('partials.excel-button', ['route' => 'laporan.financial.cash-flow.excel'])
            <a href="{{ route('reports.cash-flow.preview', $printQuery) }}" target="_blank"
               class="inline-flex items-center gap-2 px-3.5 py-2 bg-blue-600 hover:bg-blue-700 text-white text-xs font-semibold rounded-lg shadow-sm transition">Cetak</a>
            <a href="{{ route('keuangan.journal.ledger') }}" class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-white border border-gray-300 hover:bg-gray-50 text-gray-700 text-xs font-semibold rounded-lg shadow-sm transition">Buku Besar &rarr;</a>
        </div>
    </div>

    @include('laporan.financial.partials.tabs', ['activeTab' => 'arus-kas'])

    <div class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 sm:p-5">
        <form method="GET" action="{{ route('laporan.financial.cash-flow') }}" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3.5 items-end">
            <div class="lg:col-span-2">
                <label for="start_date" class="block text-xs font-semibold text-gray-700 mb-1">Dari tanggal</label>
                <input type="date" name="start_date" id="start_date" value="{{ $startDate }}" required class="{{ $field }}">
            </div>
            <div class="lg:col-span-2">
                <label for="end_date" class="block text-xs font-semibold text-gray-700 mb-1">Sampai tanggal</label>
                <input type="date" name="end_date" id="end_date" value="{{ $endDate }}" required class="{{ $field }}">
            </div>
            <div class="lg:col-span-3">
                <label for="method" class="block text-xs font-semibold text-gray-700 mb-1">Metode</label>
                <select name="method" id="method" class="cursor-pointer {{ $field }}">
                    <option value="direct" @selected($method === 'direct')>Langsung (direct)</option>
                    <option value="indirect" @selected($method === 'indirect')>Tidak langsung (indirect)</option>
                </select>
            </div>
            <div class="lg:col-span-3">
                <label for="cabang_id" class="block text-xs font-semibold text-gray-700 mb-1">Cabang</label>
                <x-searchable-select name="cabang_id" :options="collect($cabangs)->map(fn ($cb) => ['id' => $cb->id, 'label' => $cb->nama . ' (' . $cb->kode . ')'])->values()" :value="$cabangId" placeholder="Semua cabang" size="sm" id="cabang_id" />
            </div>
            <div class="lg:col-span-2 flex items-center gap-2">
                <button type="submit" class="w-full px-4 py-2 bg-[#15803d] hover:bg-[#166534] text-white text-xs font-semibold rounded-lg shadow-sm transition">Tampilkan</button>
                <a href="{{ route('laporan.financial.cash-flow') }}" class="px-2.5 py-2 bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-lg text-xs font-semibold transition">Reset</a>
            </div>
        </form>
    </div>

    @if (empty($reportData['error']))
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div class="bg-white rounded-xl border border-gray-200 p-4">
            <p class="text-xs font-semibold text-gray-600">Saldo kas &amp; bank awal</p>
            <p class="mt-1 text-lg font-bold tabular-nums text-gray-900">{{ $rp($reportData['opening_balance'] ?? 0) }}</p>
            <p class="text-xs text-gray-500">per {{ \Illuminate\Support\Carbon::parse($startDate)->format('d/m/Y') }}</p>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-4">
            <p class="text-xs font-semibold text-gray-600">Kenaikan (penurunan) bersih</p>
            <p class="mt-1 text-lg font-bold tabular-nums {{ $net < 0 ? 'text-red-700' : 'text-[#14532d]' }}">{{ $rp($net) }}</p>
            <p class="text-xs text-gray-500">{{ $method === 'indirect' ? 'Metode tidak langsung' : 'Metode langsung' }}</p>
        </div>
        <div class="bg-white rounded-xl border border-gray-200 p-4">
            <p class="text-xs font-semibold text-gray-600">Saldo kas &amp; bank akhir</p>
            <p class="mt-1 text-lg font-bold tabular-nums text-gray-900">{{ $rp($reportData['closing_balance'] ?? 0) }}</p>
            <p class="text-xs text-gray-500">per {{ \Illuminate\Support\Carbon::parse($endDate)->format('d/m/Y') }}{{ $selectedCabang ? ' · ' . $selectedCabang->nama : '' }}</p>
        </div>
    </div>

    @if (abs($diff) >= 1)
        <div class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="alert">
            Total per kegiatan berbeda {{ $rp($diff) }} dari perubahan saldo kas di buku besar. Biasanya karena ada jurnal kas/bank tanpa pasangan akun yang jelas. Cek Buku Besar akun kas &amp; bank pada periode ini.
        </div>
    @endif

    @if (empty($sections))
        <div class="bg-white rounded-xl border border-gray-200 p-10 text-center text-sm text-gray-700">
            Belum ada pergerakan kas &amp; bank pada periode ini.<br><span class="text-gray-500">Ubah rentang tanggal atau cabang, lalu klik Tampilkan.</span>
        </div>
    @else
        <div class="bg-white rounded-xl border border-gray-200 shadow-sm divide-y divide-gray-100">
            @foreach ($sections as $section)
                <section class="p-4 sm:p-5" aria-labelledby="cf-{{ $section['key'] }}">
                    <h2 id="cf-{{ $section['key'] }}" class="text-sm font-bold text-gray-900">{{ $section['label'] }}</h2>
                    <ul class="mt-2 divide-y divide-gray-50">
                        @forelse ($section['items'] as $item)
                            @php $bd = $item['metadata']['breakdown'] ?? ['inflow' => [], 'outflow' => []]; $hasBd = ! empty($bd['inflow']) || ! empty($bd['outflow']); @endphp
                            <li class="py-2">
                                @if ($hasBd)
                                    <details class="group">
                                        <summary class="flex cursor-pointer list-none items-start justify-between gap-3 text-sm text-gray-800 hover:text-gray-900">
                                            <span class="flex items-start gap-1.5"><span class="text-gray-400 group-open:rotate-90 transition-transform" aria-hidden="true">&#9656;</span>{{ $item['label'] }}</span>
                                            <span class="shrink-0 whitespace-nowrap tabular-nums font-semibold {{ $item['amount'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($item['amount']) }}</span>
                                        </summary>
                                        <div class="mt-2 ml-5 space-y-1 text-xs text-gray-600">
                                            @foreach (['inflow' => 'Masuk', 'outflow' => 'Keluar'] as $dir => $dirLabel)
                                                @foreach ($bd[$dir] as $row)
                                                    <div class="flex justify-between gap-3">
                                                        <span>{{ $dirLabel }} · {{ $row['coa_code'] }} {{ $row['coa_name'] }}</span>
                                                        <span class="shrink-0 whitespace-nowrap tabular-nums">{{ $rp($row['amount']) }}</span>
                                                    </div>
                                                @endforeach
                                            @endforeach
                                        </div>
                                    </details>
                                @else
                                    <div class="flex items-start justify-between gap-3 text-sm text-gray-800">
                                        <span class="pl-5">{{ $item['label'] }}</span>
                                        <span class="shrink-0 whitespace-nowrap tabular-nums font-semibold {{ $item['amount'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($item['amount']) }}</span>
                                    </div>
                                @endif
                            </li>
                        @empty
                            <li class="py-2 text-sm text-gray-500">Tidak ada pergerakan.</li>
                        @endforelse
                    </ul>
                    <div class="mt-2 flex justify-between gap-3 border-t border-gray-200 pt-2 text-sm font-bold text-gray-900">
                        <span>Kas bersih {{ \Illuminate\Support\Str::lower($section['label']) }}</span>
                        <span class="shrink-0 whitespace-nowrap tabular-nums {{ $section['total'] < 0 ? 'text-red-700' : '' }}">{{ $rp($section['total']) }}</span>
                    </div>
                </section>
            @endforeach
            <div class="p-4 sm:p-5 flex justify-between gap-3 bg-gray-50 rounded-b-xl text-sm font-bold text-gray-900">
                <span>Kenaikan (penurunan) bersih kas &amp; bank</span>
                <span class="shrink-0 whitespace-nowrap tabular-nums {{ $net < 0 ? 'text-red-700' : 'text-[#14532d]' }}">{{ $rp($net) }}</span>
            </div>
        </div>
    @endif
    @endif
</div>
@endsection
