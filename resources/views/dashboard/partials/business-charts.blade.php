{{--
    Kolom "Kondisi bisnis" di Beranda Owner / Finance (opsi A, disetujui Des 2026). Semua angka dari data nyata:
    - Penjualan per bulan: BusinessSummaryReport::trend (jurnal akun 4, sama dengan Ringkasan Bisnis), 6 bulan terakhir.
    - Umur piutang: AR terbuka dibagi belum jatuh tempo / telat 1-30 hari / telat lebih dari 30 hari.
    - Kas bulan ini: debit dan kredit akun kas/bank bulan berjalan.
    Satu seri per grafik, jadi tanpa legenda warna; angka ditulis sebagai teks di samping tanda warna.
--}}
@php
    $trend = $sales_trend ?? [];
    $trendMax = max(1, ...array_map(fn ($t) => (float) $t['sales'], $trend ?: [['sales' => 0]]));
    $trendHasData = collect($trend)->contains(fn ($t) => (float) $t['sales'] > 0);
    $short = function (float $v): string {
        $a = abs($v);
        if ($a >= 1e9) return number_format($v / 1e9, 1, ',', '.') . ' M';
        if ($a >= 1e6) return number_format($v / 1e6, 1, ',', '.') . ' jt';
        if ($a >= 1e3) return number_format($v / 1e3, 0, ',', '.') . ' rb';
        return number_format($v, 0, ',', '.');
    };
    $peakIndex = $trendHasData ? array_search($trendMax, array_map(fn ($t) => (float) $t['sales'], $trend), true) : null;
    $lastIndex = count($trend) - 1;

    $arNotDue = max(0, $ar['total'] - $ar['overdue']);
    $arLate30 = max(0, $ar['overdue'] - $ar['overdue_over_30']);
    $arOver30 = $ar['overdue_over_30'];
    $aging = [
        ['label' => 'Belum jatuh tempo', 'value' => $arNotDue, 'bar' => 'bg-[#15803d]'],
        ['label' => 'Telat 1-30 hari', 'value' => $arLate30, 'bar' => 'bg-amber-500'],
        ['label' => 'Telat lebih dari 30 hari', 'value' => $arOver30, 'bar' => 'bg-red-700'],
    ];
    $cashMax = max(1, $cash['month_in'], $cash['month_out']);
    $card = 'bg-white border border-gray-200 rounded-xl px-5 py-4 min-w-0';
@endphp

<section aria-labelledby="dash-biz" class="min-w-0 flex flex-col gap-4">
    <h2 id="dash-biz" class="text-lg font-semibold text-gray-900 m-0">Kondisi bisnis</h2>

    {{-- Penjualan per bulan --}}
    <div class="{{ $card }}">
        <h3 class="text-base font-semibold text-gray-900 m-0">Penjualan per bulan</h3>
        <p class="text-sm text-gray-600 m-0 mt-0.5">6 bulan terakhir, bulan ini s.d. tanggal {{ now()->day }}</p>
        @if (! $trendHasData)
            <p class="text-sm text-gray-700 m-0 mt-4">Belum ada jurnal penjualan dalam 6 bulan terakhir. Grafik terisi setelah invoice penjualan diposting.</p>
        @else
            <ol class="list-none p-0 m-0 mt-6 flex items-end gap-2 h-32 border-b border-gray-300" aria-label="Penjualan per bulan">
                @foreach ($trend as $i => $t)
                    @php
                        $sales = (float) $t['sales'];
                        $h = $sales > 0 ? max(4, round($sales / $trendMax * 100)) : 0;
                        $isNow = $i === $lastIndex;
                        $full = formatCurrencyNoDecimal(round($sales));
                        $monthName = $t['month']->locale('id')->isoFormat('MMMM Y');
                    @endphp
                    <li class="group relative flex-1 h-full flex flex-col justify-end items-center min-w-0">
                        @if ($i === $peakIndex || $isNow)
                            <span class="text-xs font-semibold text-gray-800 tabular-nums mb-1 whitespace-nowrap" aria-hidden="true">{{ $short($sales) }}</span>
                        @endif
                        <span tabindex="0" role="img" aria-label="{{ $monthName }}: {{ $full }}"
                            class="block w-full max-w-10 rounded-t {{ $isNow ? 'bg-[#15803d]' : 'bg-[#15803d]/30' }} hover:bg-[#15803d]/60 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] focus-visible:ring-offset-1 cursor-default"
                            style="height: {{ $h }}%"></span>
                        <span class="pointer-events-none absolute bottom-full mb-1 left-1/2 -translate-x-1/2 z-10 hidden group-hover:block group-focus-within:block whitespace-nowrap rounded bg-gray-900 px-2 py-1 text-xs text-white tabular-nums" aria-hidden="true">{{ $monthName }}: {{ $full }}</span>
                    </li>
                @endforeach
            </ol>
            <ol class="list-none p-0 m-0 mt-1 flex gap-2" aria-hidden="true">
                @foreach ($trend as $t)
                    <li class="flex-1 text-center text-xs text-gray-600">{{ $t['month']->locale('id')->isoFormat('MMM') }}</li>
                @endforeach
            </ol>
            <p class="text-sm text-gray-600 m-0 mt-3">
                Batang hijau tua = bulan berjalan. Arahkan kursor ke batang untuk angka lengkap.
                @accessRoute('laporan.ringkasan-bisnis.index')
                    <a href="{{ route('laporan.ringkasan-bisnis.index', array_filter(['cabang_id' => $filterCabangId])) }}" class="{{ $link }}">Tren 12 bulan</a>
                @endaccessRoute
            </p>
        @endif
    </div>

    {{-- Umur piutang --}}
    <div class="{{ $card }}">
        <h3 class="text-base font-semibold text-gray-900 m-0">Umur piutang</h3>
        <p class="text-sm text-gray-600 m-0 mt-0.5 tabular-nums">Total {{ $rp($ar['total']) }}</p>
        @if ($ar['total'] <= 0)
            <p class="text-sm text-gray-700 m-0 mt-3">Tidak ada piutang terbuka.</p>
        @else
            <div class="mt-4 flex h-3 gap-0.5 rounded overflow-hidden" aria-hidden="true">
                @foreach ($aging as $seg)
                    @if ($seg['value'] > 0)
                        <span class="{{ $seg['bar'] }}" style="width: {{ max(1, $seg['value'] / $ar['total'] * 100) }}%"></span>
                    @endif
                @endforeach
            </div>
            <ul class="list-none p-0 m-0 mt-3 text-sm divide-y divide-gray-100">
                @foreach ($aging as $seg)
                    <li class="flex items-center justify-between gap-3 py-1.5">
                        <span class="flex items-center gap-2 text-gray-800 min-w-0"><span class="w-2.5 h-2.5 rounded-sm shrink-0 {{ $seg['bar'] }}" aria-hidden="true"></span>{{ $seg['label'] }}</span>
                        <span class="font-medium text-gray-900 tabular-nums shrink-0">{{ $rp($seg['value']) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    {{-- Kas bulan ini --}}
    <div class="{{ $card }}">
        <h3 class="text-base font-semibold text-gray-900 m-0">Kas bulan ini</h3>
        <p class="text-sm text-gray-600 m-0 mt-0.5">Masuk dan keluar, {{ $cur['label'] }}</p>
        @if (! $cash['has_accounts'])
            <p class="text-sm text-gray-700 m-0 mt-3">Belum ada akun kas/bank di Bagan Akun.</p>
        @elseif ($cash['month_in'] <= 0 && $cash['month_out'] <= 0)
            <p class="text-sm text-gray-700 m-0 mt-3">Belum ada kas masuk atau keluar bulan ini.</p>
        @else
            <dl class="m-0 mt-3 grid grid-cols-[auto_1fr_auto] items-center gap-x-3 gap-y-2 text-sm">
                @foreach ([['Masuk', $cash['month_in'], 'bg-[#15803d]'], ['Keluar', $cash['month_out'], 'bg-gray-500']] as [$label, $value, $bar])
                    <dt class="text-gray-800">{{ $label }}</dt>
                    <dd class="m-0 h-2.5 bg-gray-100 rounded" aria-hidden="true"><span class="block h-full rounded {{ $bar }}" style="width: {{ $value > 0 ? max(2, $value / $cashMax * 100) : 0 }}%"></span></dd>
                    <dd class="m-0 font-medium text-gray-900 tabular-nums text-right">{{ $rp($value) }}</dd>
                @endforeach
            </dl>
        @endif
    </div>
</section>
