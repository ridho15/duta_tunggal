{{--
    Beranda semua peran (Des 2026): satu fokus, "apa yang harus saya kerjakan".
    1. Perlu Anda kerjakan: persetujuan (Setujui / Tolak di tempat) lalu antrean kerja sesuai hak akses (TaskListService).
       Tiap baris = kalimat dengan jumlah nyata + satu tombol ke antreannya. Kosong = keterangan, bukan angka karangan.
    2. Uang & laba: hanya untuk Owner / Finance (ExecutiveDashboardService). Rincian rekening dan laba rugi dilipat.
    3. Selesai hari ini: satu baris kecil.
    Arah visual: gaya aplikasi yang sudah ada (hijau #15803d di atas putih). Aksen hijau hanya untuk tombol aksi utama.
--}}
@php
    $groups = $approvals['groups'];
    $rp = fn ($v) => formatCurrencyNoDecimal(round((float) $v));
    $n = fn ($v) => number_format((int) $v, 0, ',', '.');
    $hasActions = collect($groups)->flatMap(fn ($g) => $g['rows'])->contains(fn ($r) => $r['approve_url'] !== null || $r['reject_url'] !== null);
    $todoCount = count($groups) + count($tasks);
    $focus = 'focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] focus-visible:ring-offset-1';
    $link = 'font-medium text-[#15803d] hover:text-[#14532d] hover:underline underline-offset-2 rounded cursor-pointer ' . $focus;
    $btnPrimary = 'inline-flex items-center justify-center min-h-11 px-4 rounded-lg bg-[#15803d] hover:bg-[#166534] active:bg-[#14532d] text-white text-sm font-semibold whitespace-nowrap cursor-pointer ' . $focus;
    $btnQuiet = 'inline-flex items-center justify-center min-h-11 px-4 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 active:bg-gray-100 text-sm font-semibold text-gray-900 whitespace-nowrap cursor-pointer ' . $focus;
    $sectionHead = 'px-5 pt-4 pb-2 bg-gray-50 text-xs font-semibold uppercase tracking-wide text-gray-700';
    $cabangParam = $filterCabangId ? (string) $filterCabangId : '';
    $hour = (int) now()->format('H');
    $greeting = $hour < 11 ? 'Selamat pagi' : ($hour < 15 ? 'Selamat siang' : ($hour < 18 ? 'Selamat sore' : 'Selamat malam'));
@endphp

<div class="{{ $isExecutive ? 'max-w-7xl' : 'max-w-5xl' }} flex flex-col gap-8 min-w-0">

    {{-- Kepala: siapa, kapan, cabang --}}
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div class="min-w-0">
            <p class="text-sm text-gray-600 m-0">{{ $greeting }}, {{ $todayFormatted }}</p>
            <h1 class="text-2xl font-semibold text-gray-900 m-0 mt-0.5">Halo, {{ $user->name }}</h1>
        </div>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
            <p class="text-sm text-gray-600 m-0 tabular-nums">
                Data pukul {{ $computed_at }} ·
                <a href="{{ route('dashboard', array_filter(['cabang_id' => $filterCabangId, 'refresh' => 1])) }}" class="{{ $link }}">perbarui</a>
            </p>
            @if ($canChooseCabang)
                <form method="GET" action="{{ route('dashboard') }}">
                    <label for="dash-cabang" class="sr-only">Cabang</label>
                    <select id="dash-cabang" name="cabang_id" onchange="this.form.submit()"
                        class="min-h-11 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-[#15803d] focus:ring-[#15803d] cursor-pointer">
                        @if ($canChooseAllCabang)
                            <option value="all" @selected(empty($filterCabangId))>Semua cabang</option>
                        @endif
                        @foreach ($cabangs as $cbg)
                            <option value="{{ $cbg->id }}" @selected((int) $filterCabangId === (int) $cbg->id)>{{ $cbg->nama }}</option>
                        @endforeach
                    </select>
                    <noscript><button type="submit" class="{{ $btnQuiet }}">Tampilkan</button></noscript>
                </form>
            @else
                <p class="text-sm text-gray-700 m-0">{{ $activeCabangName }}</p>
            @endif
        </div>
    </header>

    {{-- 1. UANG & LABA (Owner / Finance): ringkasan di paling atas --}}
    @if ($isExecutive)
        @php
            $cash = $money['cash'];
            $ar = $money['receivable'];
            $ap = $money['payable'];
            $cur = $profit['current'];
            $prev = $profit['previous_same'];
            $full = $profit['previous_full'];
            $pctText = fn ($v) => $v === null ? 'tanpa penjualan' : number_format($v, 1, ',', '.') . '%';
            $cell = 'block min-w-0 px-5 py-4 bg-white hover:bg-gray-50 cursor-pointer ' . $focus . ' focus-visible:ring-inset';
        @endphp
        <section aria-labelledby="dash-money" class="min-w-0">
            <h2 id="dash-money" class="sr-only">Uang &amp; laba</h2>

            <div class="bg-white border border-gray-200 rounded-xl overflow-hidden">
                {{-- Garis antar sel = celah 1px di atas latar abu, rapi di 1, 2, dan 4 kolom. --}}
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-px bg-gray-200">
                    <a href="{{ route('keuangan.cashbank.index') }}" class="{{ $cell }}">
                        <span class="block text-sm text-gray-600">Kas &amp; bank</span>
                        @if (! $cash['has_accounts'])
                            <span class="block text-sm text-gray-800 mt-1">Belum ada akun kas/bank di COA</span>
                        @elseif (! $cash['has_entries'])
                            <span class="block text-sm text-gray-800 mt-1">Belum ada saldo/transaksi</span>
                        @else
                            <span class="block text-xl font-semibold tabular-nums mt-0.5 {{ $cash['balance'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cash['balance']) }}</span>
                            <span class="block text-sm tabular-nums mt-0.5 {{ $ap['due_soon'] > 0 && $cash['balance'] < $ap['due_soon'] ? 'text-red-700' : 'text-gray-600' }}">
                                @if ($cash['balance'] < 0)
                                    Saldo minus, cek saldo awal
                                @elseif ($ap['due_soon'] > 0 && $cash['balance'] < $ap['due_soon'])
                                    Kurang {{ $rp($ap['due_soon'] - $cash['balance']) }} untuk hutang 7 hari
                                @else
                                    Masuk {{ $rp($cash['month_in']) }} bulan ini
                                @endif
                            </span>
                        @endif
                    </a>
                    {{-- Piutang dan hutang: yang sudah lewat jatuh tempo jadi angka utama (permintaan Ko Handy), total di bawahnya. --}}
                    <a href="{{ route('penjualan.invoices.index', ['tab' => $ar['overdue'] > 0 ? 'overdue' : 'unpaid']) }}" class="{{ $cell }}">
                        <span class="block text-sm text-gray-600">Piutang lewat jatuh tempo</span>
                        <span class="block text-xl font-semibold tabular-nums mt-0.5 {{ $ar['overdue'] > 0 ? 'text-amber-800' : 'text-gray-900' }}">{{ $rp($ar['overdue']) }}</span>
                        <span class="block text-sm text-gray-600 tabular-nums mt-0.5">
                            @if ($ar['overdue'] > 0)
                                {{ $n($ar['overdue_count']) }} invoice, {{ $n($ar['overdue_customers']) }} customer{{ $ar['oldest_overdue_days'] ? ', terlama ' . $n($ar['oldest_overdue_days']) . ' hari' : '' }}
                            @else
                                Tidak ada yang telat
                            @endif
                        </span>
                        <span class="block text-sm text-gray-600 tabular-nums">Total piutang {{ $rp($ar['total']) }}</span>
                    </a>
                    <a href="{{ route('pembelian.invoices.index', ['tab' => $ap['overdue'] > 0 ? 'overdue' : 'unpaid']) }}" class="{{ $cell }}">
                        <span class="block text-sm text-gray-600">Hutang lewat jatuh tempo</span>
                        <span class="block text-xl font-semibold tabular-nums mt-0.5 {{ $ap['overdue'] > 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($ap['overdue']) }}</span>
                        <span class="block text-sm text-gray-600 tabular-nums mt-0.5">
                            @if ($ap['overdue'] > 0)
                                {{ $n($ap['overdue_count']) }} tagihan, {{ $n($ap['overdue_suppliers']) }} supplier
                            @else
                                Tidak ada yang telat
                            @endif
                            @if ($ap['due_soon'] > $ap['overdue'])
                                <span class="block">Ditambah {{ $rp($ap['due_soon'] - $ap['overdue']) }} jatuh tempo 7 hari</span>
                            @endif
                        </span>
                        <span class="block text-sm text-gray-600 tabular-nums">Total hutang {{ $rp($ap['total']) }}</span>
                    </a>
                    <a href="{{ $profit['report_url'] }}" class="{{ $cell }}">
                        <span class="block text-sm text-gray-600">Laba kotor {{ $cur['label'] }}</span>
                        @if ($cur['has_data'])
                            <span class="block text-xl font-semibold tabular-nums mt-0.5 {{ $cur['gross_profit'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cur['gross_profit']) }}</span>
                            <span class="block text-sm text-gray-600 tabular-nums mt-0.5">
                                Margin {{ $pctText($cur['margin']) }}@if ($profit['sales_delta_pct'] !== null), jual <span class="{{ $profit['sales_delta_pct'] >= 0 ? 'text-[#15803d]' : 'text-red-700' }}">{{ $profit['sales_delta_pct'] >= 0 ? 'naik' : 'turun' }} {{ number_format(abs($profit['sales_delta_pct']), 1, ',', '.') }}%</span>@endif
                            </span>
                        @else
                            <span class="block text-sm text-gray-800 mt-1">Belum ada jurnal penjualan</span>
                        @endif
                    </a>
                </div>

                {{-- Rincian dilipat: laba rugi dibanding bulan lalu, saldo per rekening --}}
                <details class="group border-t border-gray-200">
                    <summary class="list-none [&::-webkit-details-marker]:hidden flex items-center justify-between gap-3 px-5 min-h-12 text-sm font-semibold text-gray-800 cursor-pointer hover:bg-gray-50 {{ $focus }} focus-visible:ring-inset">
                        <span>Laba Rugi {{ $profit['current_month_name'] }} dan saldo rekening</span>
                        <svg class="w-4 h-4 shrink-0 group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                    </summary>
                    <div class="grid grid-cols-1 lg:grid-cols-5 gap-6 px-5 pb-5 pt-1">
                        <div class="lg:col-span-3 min-w-0">
                            @if (! $cur['has_data'] && ! $prev['has_data'] && ! $full['has_data'])
                                <p class="text-sm text-gray-700 m-0">Belum ada jurnal penjualan, HPP, atau biaya pada {{ $cur['label'] }} maupun {{ $full['label'] }}. Angka muncul setelah invoice penjualan diposting.</p>
                            @else
                                <div class="overflow-x-auto">
                                    <table class="w-full text-sm">
                                        <thead>
                                            <tr class="text-left text-gray-700 border-b border-gray-200">
                                                <th scope="col" class="py-2 pr-2 font-semibold"><span class="sr-only">Pos</span></th>
                                                <th scope="col" class="py-2 px-2 font-semibold text-right">{{ $cur['label'] }}</th>
                                                <th scope="col" class="py-2 pl-2 font-semibold text-right">{{ $prev['label'] }}</th>
                                            </tr>
                                        </thead>
                                        <tbody class="tabular-nums divide-y divide-gray-100">
                                            <tr><th scope="row" class="py-2 pr-2 text-left font-normal text-gray-700">Penjualan bersih</th><td class="py-2 px-2 text-right font-semibold text-gray-900">{{ $rp($cur['sales']) }}</td><td class="py-2 pl-2 text-right text-gray-700">{{ $rp($prev['sales']) }}</td></tr>
                                            <tr><th scope="row" class="py-2 pr-2 text-left font-normal text-gray-700">Laba kotor</th><td class="py-2 px-2 text-right font-semibold {{ $cur['gross_profit'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cur['gross_profit']) }}</td><td class="py-2 pl-2 text-right text-gray-700">{{ $rp($prev['gross_profit']) }}</td></tr>
                                            <tr><th scope="row" class="py-2 pr-2 text-left font-normal text-gray-700">Margin kotor</th><td class="py-2 px-2 text-right font-semibold text-gray-900">{{ $pctText($cur['margin']) }}</td><td class="py-2 pl-2 text-right text-gray-700">{{ $pctText($prev['margin']) }}</td></tr>
                                            <tr><th scope="row" class="py-2 pr-2 text-left font-normal text-gray-700">Laba bersih</th><td class="py-2 px-2 text-right font-semibold {{ $cur['net_profit'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cur['net_profit']) }}</td><td class="py-2 pl-2 text-right text-gray-700">{{ $rp($prev['net_profit']) }}</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                                <p class="text-sm text-gray-600 m-0 mt-2 tabular-nums">{{ ucfirst($full['label']) }} penuh: penjualan {{ $rp($full['sales']) }}, laba kotor {{ $rp($full['gross_profit']) }}</p>
                            @endif
                            <p class="text-sm m-0 mt-3 flex flex-wrap gap-x-4 gap-y-1">
                                @accessRoute('laporan.financial.income-statement')
                                    <a href="{{ $profit['report_url'] }}" class="{{ $link }}">Laporan Laba Rugi</a>
                                @endaccessRoute
                                @accessRoute('laporan.ringkasan-bisnis.index')
                                    <a href="{{ route('laporan.ringkasan-bisnis.index') }}" class="{{ $link }}">Tren 12 bulan</a>
                                @endaccessRoute
                            </p>
                        </div>
                        <div class="lg:col-span-2 min-w-0">
                            <h3 class="text-sm font-semibold text-gray-900 m-0">Saldo Rekening</h3>
                            @if ($cash['has_entries'] && count($cash['accounts']) > 0)
                                <ul class="list-none p-0 m-0 mt-1 divide-y divide-gray-100 text-sm">
                                    @foreach (array_slice($cash['accounts'], 0, 6) as $acc)
                                        <li class="flex justify-between gap-3 py-2 min-w-0">
                                            <span class="text-gray-700 truncate" title="{{ $acc['code'] }} {{ $acc['name'] }}">{{ $acc['name'] }}</span>
                                            <span class="font-medium tabular-nums shrink-0 {{ $acc['balance'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($acc['balance']) }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                                <p class="text-sm text-gray-600 m-0 mt-1 tabular-nums">
                                    @if (count($cash['accounts']) > 6)dan {{ $n(count($cash['accounts']) - 6) }} rekening lain. @endif
                                    Bulan ini masuk {{ $rp($cash['month_in']) }}, keluar {{ $rp($cash['month_out']) }}.
                                </p>
                            @else
                                <p class="text-sm text-gray-700 m-0 mt-1">Belum ada saldo di akun kas/bank. Isi saldo awal di Bagan Akun atau catat transaksi di Kas &amp; Bank.</p>
                            @endif
                        </div>
                    </div>
                </details>
            </div>
        </section>
    @endif


    <div class="grid grid-cols-1 {{ $isExecutive ? 'lg:grid-cols-3' : '' }} gap-8 min-w-0">
    <div class="{{ $isExecutive ? 'lg:col-span-2' : '' }} min-w-0">
    {{-- 2. PERLU ANDA KERJAKAN (fokus halaman) --}}
    <section aria-labelledby="dash-todo" class="min-w-0">
        <h2 id="dash-todo" class="text-lg font-semibold text-gray-900 m-0">
            Perlu Anda kerjakan
            @if ($todoCount > 0)<span class="font-normal text-gray-600 tabular-nums">({{ $n($todoCount) }})</span>@endif
        </h2>

        @if ($todoCount === 0)
            <div class="mt-3 bg-white border border-gray-200 rounded-xl px-5 py-6">
                <p class="text-base font-semibold text-gray-900 m-0">Tidak ada yang menunggu Anda.</p>
                <p class="text-sm text-gray-700 m-0 mt-1">Persetujuan, DO, invoice, tagihan, dan stok yang perlu ditangani akan muncul di sini sesuai hak akses Anda.</p>
            </div>
        @else
            <ul class="list-none p-0 m-0 mt-3 bg-white border border-gray-200 rounded-xl divide-y divide-gray-200 overflow-hidden">
                @if (count($groups) > 0)
                    <li class="{{ $sectionHead }}" aria-hidden="true">Persetujuan</li>
                @endif

                {{-- Persetujuan: dibuka untuk melihat dokumennya dan Setujui / Tolak di tempat. Yang paling lama menunggu di atas. --}}
                @foreach ($groups as $gi => $g)
                    @php $late = $g['oldest_days'] >= 3; @endphp
                    <li>
                        <details class="group" @if ($gi === 0) open @endif>
                            <summary class="list-none [&::-webkit-details-marker]:hidden flex items-center gap-4 px-5 py-4 cursor-pointer hover:bg-gray-50 {{ $focus }} focus-visible:ring-inset">
                                <div class="min-w-0 flex-1">
                                    <p class="text-base text-gray-900 m-0">
                                        <span class="font-semibold tabular-nums">{{ $n($g['count']) }}{{ $g['scan_limited'] ? '+' : '' }}</span>
                                        {{ $g['label'] }} menunggu persetujuan Anda
                                    </p>
                                    <p class="text-sm text-gray-600 m-0 mt-0.5 tabular-nums">
                                        @if ((float) $g['total'] > 0){{ $rp($g['total']) }} · @endif
                                        <span class="{{ $late ? 'text-amber-800 font-medium' : '' }}">terlama {{ $g['oldest_days'] > 0 ? $n($g['oldest_days']) . ' hari' : 'hari ini' }}</span>
                                    </p>
                                </div>
                                <span class="shrink-0 inline-flex items-center gap-1 text-sm font-semibold text-gray-700">
                                    <span class="group-open:hidden">Tampilkan</span><span class="hidden group-open:inline">Tutup</span>
                                    <svg class="w-4 h-4 group-open:rotate-180" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                                </span>
                            </summary>

                            <ul class="list-none p-0 m-0 border-t border-gray-100 bg-gray-50/60 divide-y divide-gray-100">
                                @foreach ($g['rows'] as $row)
                                    @php
                                        $warn = $row['note'] && $row['note'] !== 'Persetujuan rutin' ? $row['note'] : null;
                                        $amount = $row['amount'] !== null ? $rp($row['amount']) : '';
                                    @endphp
                                    <li class="flex flex-wrap sm:flex-nowrap items-center gap-x-4 gap-y-2 px-5 py-3 min-w-0">
                                        <div class="min-w-0 flex-1 basis-full sm:basis-auto">
                                            <p class="text-sm m-0 flex flex-wrap items-baseline gap-x-2 min-w-0">
                                                <a href="{{ $row['url'] }}" class="{{ $link }}">{{ $row['number'] }}</a>
                                                @if ($row['party'])<span class="text-gray-800 truncate">{{ $row['party'] }}</span>@endif
                                            </p>
                                            <p class="text-sm text-gray-600 m-0 mt-0.5 tabular-nums">
                                                @if ($amount)<span class="font-medium text-gray-900">{{ $amount }}</span> · @endif{{ $row['age_days'] > 0 ? $n($row['age_days']) . ' hari' : 'hari ini' }}@if ($warn) · <span class="text-amber-800">{{ $warn }}</span>@endif
                                            </p>
                                        </div>
                                        <div class="flex items-center gap-2 shrink-0">
                                            @if ($row['approve_url'])
                                                <button type="button"
                                                    data-action="{{ $row['approve_url'] }}" data-number="{{ $row['number'] }}" data-party="{{ (string) $row['party'] }}" data-amount="{{ $amount }}"
                                                    data-needs-reason="{{ $row['approve_needs_reason'] ? '1' : '' }}" data-warn="{{ $warn }}" data-title="Setujui {{ $row['number'] }}?"
                                                    @click="$dispatch('open-modal-dash-approve', { ...$el.dataset })"
                                                    aria-label="Setujui {{ $row['number'] }}" class="{{ $btnPrimary }}">Setujui</button>
                                            @endif
                                            @if ($row['reject_url'])
                                                <button type="button"
                                                    data-action="{{ $row['reject_url'] }}" data-number="{{ $row['number'] }}" data-party="{{ (string) $row['party'] }}" data-amount="{{ $amount }}"
                                                    data-field="{{ $row['reject_field'] }}" data-cancels="{{ in_array($g['key'], ['po', 'asset_transfer'], true) ? '1' : '' }}" data-title="Tolak {{ $row['number'] }}?"
                                                    @click="$dispatch('open-modal-dash-reject', { ...$el.dataset })"
                                                    aria-label="Tolak {{ $row['number'] }}"
                                                    class="inline-flex items-center justify-center min-h-11 px-4 rounded-lg border border-gray-300 bg-white hover:bg-red-50 active:bg-red-100 text-sm font-semibold text-red-700 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-red-600 focus-visible:ring-offset-1">Tolak</button>
                                            @endif
                                            @if (! $row['approve_url'] && ! $row['reject_url'])
                                                <a href="{{ $row['url'] }}" class="{{ $btnQuiet }}">Buka</a>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                                @if ($g['count'] > count($g['rows']))
                                    <li class="px-5 py-3 text-sm">
                                        <a href="{{ $g['index_url'] }}" class="{{ $link }}">Lihat semua {{ $n($g['count']) }} {{ $g['label'] }}</a>
                                    </li>
                                @endif
                            </ul>
                        </details>
                    </li>
                @endforeach

                {{-- Antrean kerja: satu kalimat, satu tombol, dikelompokkan per bagian. --}}
                @foreach ($tasks as $task)
                    @php $section = in_array($task['key'], ['ar_overdue', 'ap_due'], true) ? 'Uang' : 'Kirim & gudang'; @endphp
                    @if ($loop->first || $section !== ($prevSection ?? null))
                        <li class="{{ $sectionHead }}" aria-hidden="true">{{ $section }}</li>
                    @endif
                    @php $prevSection = $section; @endphp
                    <li class="flex flex-wrap sm:flex-nowrap items-center gap-x-4 gap-y-3 px-5 py-4">
                        <div class="min-w-0 flex-1 basis-full sm:basis-auto">
                            <p class="text-base text-gray-900 m-0">
                                @if ($task['urgent'])<span class="inline-block mr-1 px-1.5 rounded border border-amber-300 bg-amber-50 text-sm font-semibold text-amber-900">Telat</span> @endif{{ $task['title'] }}
                            </p>
                            @if ($task['detail'])
                                <p class="text-sm text-gray-600 m-0 mt-0.5 tabular-nums">{{ $task['detail'] }}</p>
                            @endif
                        </div>
                        <a href="{{ $task['url'] }}" class="{{ $task['urgent'] ? $btnPrimary : $btnQuiet }} shrink-0">{{ $task['action'] }}</a>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    </div>

    @if ($isExecutive)
        @include('dashboard.partials.business-charts')
    @endif
    </div>

    {{-- 3. SELESAI HARI INI --}}
    @if (count($today) > 0)
        <p class="text-sm text-gray-700 m-0 tabular-nums">
            <span class="font-semibold text-gray-900">Selesai hari ini:</span>
            @foreach ($today as $i => $item)
                <a href="{{ $item['url'] }}" class="{{ $link }}">{{ $n($item['count']) }} {{ $item['label'] }}</a>@if (! $loop->last)<span aria-hidden="true"> · </span>@endif
            @endforeach
        </p>
    @endif

    @if ($hasActions)
        <x-confirmation-modal name="dash-approve" title="Setujui dokumen ini?" variant="success" confirm-text="Setujui" cancel-text="Batal">
            <div x-data="{ note: '' }" @open-modal-dash-approve.window="note = ''" class="space-y-2">
                <p class="text-sm text-gray-800 m-0">
                    <strong x-text="data.number"></strong><span x-show="data.party"> · <span x-text="data.party"></span></span><span x-show="data.amount"> · <span class="tabular-nums" x-text="data.amount"></span></span>
                </p>
                <p x-show="data.warn" class="text-sm text-amber-800 m-0" x-text="data.warn"></p>
                <input type="hidden" name="return_to" value="dashboard">
                <input type="hidden" name="return_cabang_id" value="{{ $cabangParam }}">
                <template x-if="data.needsReason">
                    <div>
                        <label for="dash-approve-note" class="block text-sm font-semibold text-gray-800">Alasan menyetujui (min. 10 karakter)</label>
                        <textarea id="dash-approve-note" x-model="note" rows="2" required minlength="10" maxlength="500"
                            class="mt-1 w-full rounded-lg border-gray-300 text-sm focus:border-[#15803d] focus:ring-[#15803d]"></textarea>
                        <input type="hidden" name="credit_override_reason" :value="note">
                        <input type="hidden" name="override_reason" :value="note">
                    </div>
                </template>
            </div>
        </x-confirmation-modal>

        <x-confirmation-modal name="dash-reject" title="Tolak dokumen ini?" variant="danger" confirm-text="Tolak" cancel-text="Batal">
            <div class="space-y-2">
                <p class="text-sm text-gray-800 m-0">
                    <strong x-text="data.number"></strong><span x-show="data.party"> · <span x-text="data.party"></span></span><span x-show="data.amount"> · <span class="tabular-nums" x-text="data.amount"></span></span>
                </p>
                <p x-show="data.cancels" class="text-sm text-gray-700 m-0">Dokumen ini akan dibatalkan.</p>
                <input type="hidden" name="return_to" value="dashboard">
                <input type="hidden" name="return_cabang_id" value="{{ $cabangParam }}">
                <template x-if="data.field">
                    <div>
                        <label for="dash-reject-reason" class="block text-sm font-semibold text-gray-800">Alasan penolakan</label>
                        <textarea id="dash-reject-reason" :name="data.field" rows="2" required minlength="5" maxlength="500"
                            class="mt-1 w-full rounded-lg border-gray-300 text-sm focus:border-red-600 focus:ring-red-600"></textarea>
                    </div>
                </template>
            </div>
        </x-confirmation-modal>
    @endif
</div>
