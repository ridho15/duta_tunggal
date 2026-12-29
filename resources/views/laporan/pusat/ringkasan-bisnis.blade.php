@extends('layouts.app')

@section('title', 'Ringkasan Bisnis · Duta Tunggal ERP')

@php
    use App\Services\Reports\Center\BusinessSummaryReport as BSR;
    $rp = fn ($v) => ($v < 0 ? '-' : '') . 'Rp ' . number_format(abs(round((float) $v)), 0, ',', '.');
    $pct = fn ($v) => $v === null ? '-' : number_format((float) $v, 1, ',', '.') . '%';
    // Perubahan dibanding periode pembanding; null bila pembanding nol (tidak ada dasar perbandingan)
    $delta = function ($now, $base) {
        if (abs((float) $base) < 1) {
            return null;
        }

        return ((float) $now - (float) $base) / abs((float) $base) * 100;
    };
    $field = 'mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $monthLabel = BSR::monthLabel($month) . ($isCurrent ? ' (sampai hari ini)' : '');
    $hasData = abs($now['sales']) >= 1 || abs($now['cogs']) >= 1 || abs($now['opex']) >= 1;
    $salesDelta = $delta($now['sales'], $prev['sales']);
    $trendMax = max(1, collect($trend)->max('sales'));
    $lines = [
        ['Penjualan (tanpa PPN)', 'sales', false],
        ['Harga pokok penjualan', 'cogs', false],
        ['Laba kotor', 'gross', true],
        ['Beban operasional', 'opex', false],
        ['Pendapatan / beban lain & pajak', 'other', false],
        ['Laba bersih', 'net', true],
    ];
@endphp

@section('content')
<div class="space-y-6 max-w-6xl">
    @include('laporan.pusat._owner-head', [
        'excelRoute' => 'laporan.ringkasan-bisnis.excel',
        'title' => 'Ringkasan Bisnis',
        'question' => 'Sumber laba rugi: buku besar.',
    ])

    <form method="GET" class="bg-white rounded-2xl border border-gray-200 p-4 grid grid-cols-1 sm:grid-cols-3 gap-3 items-end" aria-label="Pilih periode">
        <label class="text-xs font-semibold text-gray-700">Bulan
            <input type="month" name="bulan" value="{{ $month->format('Y-m') }}" max="{{ now()->format('Y-m') }}" class="{{ $field }}">
            @error('bulan')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
        </label>
        @if (in_array('all', (array) (auth()->user()->manage_type ?? []), true) || \App\Support\Access::isSuper(auth()->user()))
            <label class="text-xs font-semibold text-gray-700">Cabang
                <select name="cabang_id" class="cursor-pointer {{ $field }}">
                    @if ($allBranches ?? true)<option value="">Semua cabang</option>@endif
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}" @selected((string) $cabangId === (string) $b->id)>{{ $b->nama }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <button type="submit" class="cursor-pointer min-h-11 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Tampilkan</button>
    </form>

    {{-- Fokus utama: tiga angka "untung berapa" bulan ini --}}
    <section aria-labelledby="hasil" class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
        <header class="px-5 pt-4 flex flex-wrap items-center justify-between gap-2">
            <h2 id="hasil" class="text-xs font-semibold text-gray-600">{{ $monthLabel }}</h2>
            @if ($hasData && $salesDelta !== null)
                <p class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-semibold {{ $salesDelta >= 0 ? 'bg-[#f0fdf4] text-[#14532d]' : 'bg-red-50 text-red-700' }}">
                    <span aria-hidden="true">{{ $salesDelta >= 0 ? '▲' : '▼' }}</span>
                    <span>Penjualan {{ $salesDelta >= 0 ? 'naik' : 'turun' }} <span class="tabular-nums">{{ number_format(abs($salesDelta), 1, ',', '.') }}%</span> vs {{ $prevLabel }}</span>
                </p>
            @endif
        </header>
        @if ($hasData)
            @php
                $netMargin = abs((float) $now['sales']) >= 1 ? $now['net'] / $now['sales'] * 100 : null;
                $stats = [
                    ['Penjualan', $now['sales'], 'tanpa PPN', false],
                    ['Laba kotor', $now['gross'], $now['gross_margin'] !== null ? 'margin ' . $pct($now['gross_margin']) : null, false],
                    ['Laba bersih', $now['net'], $netMargin !== null ? 'margin ' . $pct($netMargin) : null, true],
                ];
            @endphp
            <dl class="grid grid-cols-1 sm:grid-cols-3 gap-px bg-gray-100 border-t border-gray-100 mt-3">
                @foreach ($stats as [$label, $value, $note, $main])
                    <div class="bg-white px-5 py-4">
                        <dt class="text-xs font-semibold text-gray-600">{{ $label }}</dt>
                        <dd class="mt-1 text-2xl font-bold tabular-nums {{ $value < 0 ? 'text-red-700' : ($main ? 'text-[#14532d]' : 'text-gray-900') }}">{{ $rp($value) }}</dd>
                        @if ($note)<dd class="mt-0.5 text-xs text-gray-600 tabular-nums">{{ $note }}</dd>@endif
                    </div>
                @endforeach
            </dl>
        @else
            <p class="px-5 pt-2 pb-5 text-sm text-gray-700">
                Belum ada jurnal penjualan atau beban pada {{ $monthLabel }}. Coba pilih bulan lain.
            </p>
        @endif
    </section>

    {{-- Laba rugi ringkas: tiga periode bersebelahan supaya perbandingan terbaca tanpa menghitung --}}
    <section aria-labelledby="lr" class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
        <header class="px-4 py-3 border-b border-gray-100 flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="lr" class="text-sm font-bold text-gray-900">Laba rugi ringkas</h2>
            @accessRoute('laporan.financial.income-statement')
                <a href="{{ route('laporan.financial.income-statement', ['start_date' => $month->startOfMonth()->toDateString(), 'end_date' => $month->endOfMonth()->toDateString()]) }}" class="text-xs font-bold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Buka laba rugi lengkap</a>
            @endaccessRoute
        </header>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-xs font-semibold text-gray-700">
                    <tr>
                        <th scope="col" class="px-4 py-2 text-left">Pos</th>
                        <th scope="col" class="px-4 py-2 text-right whitespace-nowrap">{{ $monthLabel }}</th>
                        <th scope="col" class="px-4 py-2 text-right whitespace-nowrap">{{ $prevLabel }}</th>
                        <th scope="col" class="px-4 py-2 text-right whitespace-nowrap">{{ $lastYearLabel }}</th>
                        <th scope="col" class="px-4 py-2 text-right whitespace-nowrap">Beda dgn bulan lalu</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($lines as [$label, $key, $strong])
                        @php $d = $delta($now[$key], $prev[$key]); @endphp
                        <tr class="{{ $strong ? 'bg-gray-50/60' : '' }}">
                            <th scope="row" class="px-4 py-2 text-left {{ $strong ? 'font-bold text-gray-900' : 'font-normal text-gray-800' }}">{{ $label }}</th>
                            <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap {{ $strong ? 'font-bold' : '' }} {{ $now[$key] < 0 && $strong ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($now[$key]) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap text-gray-700">{{ $rp($prev[$key]) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap text-gray-700">{{ $rp($lastYear[$key]) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap text-gray-700">{{ $d === null ? '-' : (($d >= 0 ? '+' : '') . number_format($d, 1, ',', '.') . '%') }}</td>
                        </tr>
                    @endforeach
                    <tr>
                        <th scope="row" class="px-4 py-2 text-left font-normal text-gray-700">Margin laba kotor</th>
                        <td class="px-4 py-2 text-right tabular-nums">{{ $pct($now['gross_margin']) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums text-gray-700">{{ $pct($prev['gross_margin']) }}</td>
                        <td class="px-4 py-2 text-right tabular-nums text-gray-700">{{ $pct($lastYear['gross_margin']) }}</td>
                        <td></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    {{-- Posisi uang: hanya untuk bulan berjalan, karena piutang/hutang/stok tidak disimpan per tanggal lampau --}}
    <section aria-labelledby="posisi" class="space-y-3">
        <h2 id="posisi" class="text-sm font-bold text-gray-900">Posisi uang usaha {{ $isCurrent ? 'hari ini' : '' }}</h2>
        @if ($position)
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-3">
                <div class="lg:row-span-2 bg-[#f0fdf4] rounded-2xl border border-[#86efac] p-5">
                    <p class="text-xs font-semibold text-[#14532d]">Kas & bank</p>
                    <p class="mt-1 text-3xl font-bold tabular-nums {{ $position['cash'] < 0 ? 'text-red-700' : 'text-[#14532d]' }}">{{ $rp($position['cash']) }}</p>
                    @if ($position['ap_due30'] >= 1)
                        <p class="mt-1 text-sm text-[#14532d]">
                            Hutang jatuh tempo 30 hari: <b class="tabular-nums">{{ $rp($position['ap_due30']) }}</b>
                            ({{ $position['cash'] >= $position['ap_due30'] ? 'tertutup saldo kas' : 'lebih besar dari saldo kas' }}).
                        </p>
                    @endif
                </div>
                <div class="bg-white rounded-2xl border border-gray-200 p-4">
                    <p class="text-xs font-semibold text-gray-600">Piutang customer</p>
                    <p class="mt-1 text-xl font-bold tabular-nums text-gray-900">{{ $rp($position['ar']) }}</p>
                    @if ($position['ar_overdue'] >= 1)
                        <p class="mt-1 text-sm text-amber-800"><b class="tabular-nums">{{ $rp($position['ar_overdue']) }}</b> lewat jatuh tempo, dari {{ $position['ar_overdue_customers'] }} customer.</p>
                    @else
                        <p class="mt-1 text-sm text-gray-700">Tidak ada piutang lewat jatuh tempo.</p>
                    @endif
                    @if ($position['ar_days'] !== null)<p class="mt-1 text-xs text-gray-600">Rata-rata tertagih sekitar {{ $position['ar_days'] }} hari setelah penjualan.</p>@endif
                    @accessRoute('reports.ageing-report.preview')
                        <a href="{{ route('reports.ageing-report.preview') }}" class="mt-2 inline-block text-xs font-bold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Lihat umur piutang</a>
                    @endaccessRoute
                </div>
                <div class="bg-white rounded-2xl border border-gray-200 p-4">
                    <p class="text-xs font-semibold text-gray-600">Hutang supplier</p>
                    <p class="mt-1 text-xl font-bold tabular-nums text-gray-900">{{ $rp($position['ap']) }}</p>
                    <p class="mt-1 text-sm text-gray-700"><b class="tabular-nums">{{ $rp($position['ap_due30']) }}</b> jatuh tempo dalam 30 hari (termasuk yang lewat).</p>
                    @accessRoute('pembelian.payments.index')
                        <a href="{{ route('pembelian.payments.index') }}" class="mt-2 inline-block text-xs font-bold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Buka pembayaran hutang</a>
                    @endaccessRoute
                </div>
                <div class="lg:col-span-2 bg-white rounded-2xl border border-gray-200 p-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                    <div>
                        <p class="text-xs font-semibold text-gray-600">Nilai stok (HPP rata-rata)</p>
                        <p class="mt-1 text-xl font-bold tabular-nums text-gray-900">{{ $rp($position['stock']) }}</p>
                        @if ($position['stock_days'] !== null)<p class="mt-1 text-sm text-gray-700">Cukup untuk sekitar {{ $position['stock_days'] }} hari penjualan (dasar 90 hari terakhir).</p>@endif
                    </div>
                    @accessRoute('laporan.stok-lambat.index')
                        <a href="{{ route('laporan.stok-lambat.index', ['cabang_id' => $cabangId]) }}" class="text-xs font-bold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Cek modal tertahan di stok</a>
                    @endaccessRoute
                </div>
            </div>
        @else
            <p class="bg-white rounded-2xl border border-gray-200 p-4 text-sm text-gray-700">
                Posisi kas, piutang, hutang dan stok hanya tersedia untuk bulan berjalan.
                <a href="{{ route('laporan.ringkasan-bisnis.index', ['cabang_id' => $cabangId]) }}" class="font-bold text-[#15803d] hover:underline underline-offset-2">Buka bulan ini</a>
            </p>
        @endif
    </section>

    {{-- Tren: tabel dengan batang, bukan grafik terpisah, supaya angka dan perbandingan terbaca di HP --}}
    <section aria-labelledby="tren" class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
        <header class="px-4 py-3 border-b border-gray-100">
            <h2 id="tren" class="text-sm font-bold text-gray-900">Penjualan dan laba kotor per bulan, 12 bulan terakhir</h2>
            <p class="text-xs text-gray-600">Batang hijau = penjualan, bagian gelap = laba kotor.</p>
        </header>
        <div class="hidden sm:grid grid-cols-[8rem_1fr_9rem_9rem_4.5rem] gap-x-3 px-4 py-2 bg-gray-50 text-xs font-semibold text-gray-700" aria-hidden="true">
            <span>Bulan</span><span></span><span class="text-right">Penjualan</span><span class="text-right">Laba kotor</span><span class="text-right">Margin</span>
        </div>
        <ul class="divide-y divide-gray-100">
            @foreach (array_reverse($trend) as $t)
                @php $isSel = $t['month']->isSameMonth($month); @endphp
                <li class="px-4 py-2.5 grid grid-cols-[6.5rem_1fr] sm:grid-cols-[8rem_1fr_9rem_9rem_4.5rem] gap-x-3 gap-y-1 items-center text-sm {{ $isSel ? 'bg-[#f0fdf4]' : '' }}">
                    <a href="{{ route('laporan.ringkasan-bisnis.index', ['bulan' => $t['month']->format('Y-m'), 'cabang_id' => $cabangId]) }}"
                       class="font-semibold {{ $isSel ? 'text-[#14532d]' : 'text-gray-800' }} hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded"
                       @if ($isSel) aria-current="page" @endif>{{ $t['month']->locale('id')->translatedFormat('M Y') }}</a>
                    <div class="h-3 rounded bg-gray-100 overflow-hidden" role="img" aria-label="Penjualan {{ $rp($t['sales']) }}, laba kotor {{ $rp($t['gross']) }}">
                        <div class="h-full bg-[#86efac] relative" style="width: {{ max(0, min(100, $t['sales'] / $trendMax * 100)) }}%">
                            <div class="absolute inset-y-0 left-0 bg-[#15803d]" style="width: {{ $t['sales'] > 0 ? max(0, min(100, $t['gross'] / $t['sales'] * 100)) : 0 }}%"></div>
                        </div>
                    </div>
                    {{-- HP: satu baris berlabel; layar lebar: kolom sesuai judul di atas --}}
                    <span class="col-span-2 sm:hidden text-xs text-gray-700 tabular-nums">Jual {{ $rp($t['sales']) }} · laba kotor {{ $rp($t['gross']) }}{{ $t['margin'] !== null ? ' (' . $pct($t['margin']) . ')' : '' }}</span>
                    <span class="hidden sm:block text-right tabular-nums text-gray-900">{{ $rp($t['sales']) }}</span>
                    <span class="hidden sm:block text-right tabular-nums text-gray-700">{{ $rp($t['gross']) }}</span>
                    <span class="hidden sm:block text-right tabular-nums text-gray-700">{{ $pct($t['margin']) }}</span>
                </li>
            @endforeach
        </ul>
    </section>
</div>
@endsection
