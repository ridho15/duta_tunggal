{{--
    Dashboard Owner. Urutan = urutan keputusan pemilik usaha:
    1. Perlu Persetujuan (fokus utama, kolom lebar)  2. Keuangan: kas, piutang, hutang  3. Laba Rugi bulan ini  4. Perlu Dicek.
    Gaya: judul pendek, tanpa kalimat penjelas, tanpa badge; teks bantu hanya bila ada masalah (Des 2026, anti-slop).
    Semua angka dari data nyata (lihat App\Services\Dashboard\ExecutiveDashboardService); tanpa data tampil keterangan + langkah.
--}}
@php
    $cash = $money['cash'];
    $ar = $money['receivable'];
    $ap = $money['payable'];
    $groups = $approvals['groups'];
    $rp = fn ($v) => formatCurrencyNoDecimal(round((float) $v));
    $canApproveHere = collect($groups)->flatMap(fn ($g) => $g['rows'])->contains(fn ($r) => $r['approve_url'] !== null);
    $card = 'bg-white border border-gray-200 rounded-xl';
    $link = 'inline-flex items-center min-h-11 text-sm font-medium text-[#15803d] hover:text-[#14532d] underline-offset-2 hover:underline rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] cursor-pointer';
@endphp

<div class="flex flex-col gap-5 min-w-0">

    {{-- Kepala halaman + filter cabang --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0">
            <h1 class="text-xl font-semibold text-gray-900 m-0">Dashboard</h1>
            <p class="text-sm text-gray-600 m-0 tabular-nums">
                {{ $todayFormatted }} · data pukul {{ $computed_at }}
                · <a href="{{ route('dashboard', array_filter(['cabang_id' => $filterCabangId, 'refresh' => 1])) }}"
                    class="font-medium text-[#15803d] hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] rounded cursor-pointer">perbarui</a>
            </p>
        </div>
        @if ($canChooseCabang)
            <form method="GET" action="{{ route('dashboard') }}">
                <label for="dash-cabang" class="sr-only">Cabang</label>
                <select id="dash-cabang" name="cabang_id" onchange="this.form.submit()"
                    class="min-h-11 rounded-lg border-gray-300 text-sm text-gray-900 focus:border-[#15803d] focus:ring-[#15803d] cursor-pointer">
                    <option value="all" @selected(empty($filterCabangId))>Semua cabang</option>
                    @foreach ($cabangs as $cbg)
                        <option value="{{ $cbg->id }}" @selected((int) $filterCabangId === (int) $cbg->id)>{{ $cbg->nama }}</option>
                    @endforeach
                </select>
                <noscript><button type="submit" class="min-h-11 px-4 rounded-lg bg-[#15803d] text-white text-sm font-semibold">Tampilkan</button></noscript>
            </form>
        @else
            <p class="text-sm text-gray-700 m-0">{{ $activeCabangName }}</p>
        @endif
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start">

        {{-- 1. MENUNGGU KEPUTUSAN ANDA (fokus utama) --}}
        <section class="{{ $card }} lg:col-span-2 min-w-0" aria-labelledby="dash-approvals">
            <div class="px-5 pt-4 pb-3">
                <h2 id="dash-approvals" class="text-base font-semibold text-gray-900 m-0">
                    Perlu Persetujuan
                    @if ($approvals['total_count'] > 0)
                        <span class="text-gray-600 font-normal tabular-nums">({{ $approvals['total_count'] }}{{ $approvals['scan_limited'] ? '+' : '' }})</span>
                    @endif
                </h2>
            </div>

            @if ($groups === [])
                <p class="px-5 pb-5 text-sm text-gray-700 m-0">
                    Tidak ada dokumen yang perlu Anda setujui. Yang muncul di sini hanya dokumen sesuai hak akses Anda.
                </p>
            @else
                <div class="divide-y divide-gray-200 border-t border-gray-200">
                    @foreach ($groups as $g)
                        <div class="px-5 py-3">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                <h3 class="text-sm font-semibold text-gray-900 m-0">{{ $g['label'] }} <span class="text-gray-600 font-normal tabular-nums">({{ $g['count'] }}{{ $g['scan_limited'] ? '+' : '' }})</span></h3>
                                @if ($g['total'] !== null)
                                    <p class="text-sm text-gray-700 m-0 tabular-nums">{{ $rp($g['total']) }}</p>
                                @endif
                            </div>

                            <ul class="mt-1 flex flex-col list-none p-0 m-0">
                                @foreach ($g['rows'] as $row)
                                    <li class="flex flex-col sm:flex-row sm:items-center gap-x-4 gap-y-1 py-1.5 border-b border-gray-100 last:border-b-0 min-w-0">
                                        <div class="min-w-0 flex-1">
                                            <a href="{{ $row['url'] }}" class="inline-flex items-center min-h-11 sm:min-h-0 font-medium text-[#15803d] hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] rounded break-words">{{ $row['number'] }}</a>
                                            @if ($row['party'])
                                                <span class="text-sm text-gray-700 break-words"> · {{ $row['party'] }}</span>
                                            @endif
                                            @if ($row['note'] && $row['note'] !== 'Persetujuan rutin')
                                                <div class="text-sm {{ $g['key'] === 'so' ? 'text-amber-800' : 'text-gray-600' }} break-words">{{ $row['note'] }}</div>
                                            @endif
                                        </div>
                                        <div class="flex items-center justify-between sm:justify-end gap-3 shrink-0">
                                            <div class="flex items-baseline gap-2 sm:block sm:text-right">
                                                @if ($row['amount'] !== null)
                                                    <div class="text-sm font-semibold text-gray-900 tabular-nums">{{ $rp($row['amount']) }}</div>
                                                @endif
                                                <div class="text-xs tabular-nums {{ $row['age_days'] >= 3 ? 'text-amber-800' : 'text-gray-600' }}">{{ $row['age_days'] > 0 ? $row['age_days'] . ' hari' : 'hari ini' }}</div>
                                            </div>
                                            @if ($row['approve_url'])
                                                <button type="button"
                                                    data-action="{{ $row['approve_url'] }}" data-number="{{ $row['number'] }}" data-party="{{ $row['party'] }}" data-amount="{{ $row['amount'] !== null ? $rp($row['amount']) : '' }}"
                                                    @click="$dispatch('open-modal-dash-approve', { ...$el.dataset })"
                                                    aria-label="Setujui {{ $row['number'] }}"
                                                    class="min-h-11 px-4 rounded-lg bg-[#15803d] hover:bg-[#166534] active:bg-[#14532d] text-white text-sm font-semibold focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-[#15803d] cursor-pointer">
                                                    Setujui
                                                </button>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                            </ul>

                            @if ($g['count'] > count($g['rows']))
                                <a href="{{ $g['index_url'] }}" class="{{ $link }}">{{ $g['open_label'] }} ({{ $g['count'] }}{{ $g['scan_limited'] ? '+' : '' }})</a>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- 2. UANG --}}
        <section class="{{ $card }} p-5 min-w-0 flex flex-col gap-4" aria-labelledby="dash-money">
            <h2 id="dash-money" class="text-base font-semibold text-gray-900 m-0">Keuangan</h2>

            {{-- Kas & bank --}}
            <div>
                <p class="text-sm text-gray-700 m-0">Kas &amp; bank</p>
                @if (! $cash['has_accounts'])
                    <p class="text-sm text-gray-700 m-0 mt-1">Belum ada akun kas/bank aktif di Bagan Akun (COA).</p>
                    @accessRoute('master.coa.index')
                        <a href="{{ route('master.coa.index') }}" class="{{ $link }}">Bagan Akun</a>
                    @endaccessRoute
                @elseif (! $cash['has_entries'])
                    <p class="text-sm text-gray-700 m-0 mt-1">Belum ada saldo awal atau transaksi kas/bank{{ $filterCabangId ? ' di cabang ini' : '' }}.</p>
                    <a href="{{ route('keuangan.cashbank.index') }}" class="{{ $link }}">Kas &amp; Bank</a>
                @else
                    <p class="text-2xl font-semibold m-0 tabular-nums {{ $cash['balance'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cash['balance']) }}</p>
                    @if ($cash['balance'] < 0)
                        <p class="text-sm m-0 mt-1 text-red-700">Saldo minus. Cek saldo awal kas/bank dan penerimaan yang belum diposting.</p>
                    @endif
                    @if ($ap['due_soon'] > 0)
                        <p class="text-sm m-0 mt-1 {{ $cash['balance'] < $ap['due_soon'] ? 'text-red-700' : 'text-gray-700' }} tabular-nums">
                            @if ($cash['balance'] >= $ap['due_soon'])
                                Cukup untuk hutang 7 hari ke depan ({{ $rp($ap['due_soon']) }}).
                            @else
                                Kurang {{ $rp($ap['due_soon'] - $cash['balance']) }} untuk hutang 7 hari ke depan ({{ $rp($ap['due_soon']) }}).
                            @endif
                        </p>
                    @endif
                    <ul class="list-none p-0 m-0 mt-3 flex flex-col gap-1 text-sm">
                        @foreach (array_slice($cash['accounts'], 0, 4) as $acc)
                            <li class="flex justify-between gap-3 min-w-0">
                                <span class="text-gray-700 truncate" title="{{ $acc['code'] }} {{ $acc['name'] }}">{{ $acc['name'] }}</span>
                                <span class="text-gray-900 font-medium tabular-nums shrink-0">{{ $rp($acc['balance']) }}</span>
                            </li>
                        @endforeach
                        @if (count($cash['accounts']) > 4)
                            <li class="text-gray-600">dan {{ count($cash['accounts']) - 4 }} akun lain</li>
                        @endif
                    </ul>
                    <p class="text-sm text-gray-600 m-0 mt-2 tabular-nums">Bulan ini: masuk {{ $rp($cash['month_in']) }}, keluar {{ $rp($cash['month_out']) }}</p>
                    <a href="{{ route('keuangan.cashbank.index') }}" class="{{ $link }}">Kas &amp; Bank</a>
                @endif
            </div>

            {{-- Piutang --}}
            <div class="pt-4 border-t border-gray-200">
                <p class="text-sm text-gray-700 m-0">Piutang</p>
                <p class="text-lg font-semibold text-gray-900 m-0 tabular-nums">{{ $rp($ar['total']) }}</p>
                @if ($ar['overdue'] > 0)
                    <p class="text-sm text-amber-800 m-0 tabular-nums">{{ $rp($ar['overdue']) }} lewat jatuh tempo ({{ $ar['overdue_customers'] }} customer)</p>
                @else
                    <p class="text-sm text-gray-600 m-0">Tidak ada yang lewat jatuh tempo</p>
                @endif
                <a href="{{ route('penjualan.invoices.index', ['tab' => $ar['overdue'] > 0 ? 'overdue' : 'unpaid']) }}" class="{{ $link }}">
                    {{ $ar['overdue'] > 0 ? 'Invoice terlambat' : 'Invoice belum lunas' }}
                </a>
            </div>

            {{-- Hutang --}}
            <div class="pt-4 border-t border-gray-200">
                <p class="text-sm text-gray-700 m-0">Hutang</p>
                <p class="text-lg font-semibold text-gray-900 m-0 tabular-nums">{{ $rp($ap['total']) }}</p>
                @if ($ap['due_soon'] > 0)
                    <p class="text-sm text-amber-800 m-0 tabular-nums">
                        {{ $rp($ap['due_soon']) }} jatuh tempo 7 hari ({{ $ap['due_soon_suppliers'] }} supplier), paling awal {{ $ap['nearest_date'] }}
                    </p>
                @else
                    <p class="text-sm text-gray-600 m-0">Tidak ada yang jatuh tempo 7 hari ke depan</p>
                @endif
                @if ($ap['overdue'] > 0)
                    <p class="text-sm text-red-700 m-0 tabular-nums">{{ $rp($ap['overdue']) }} sudah lewat jatuh tempo</p>
                @endif
                <a href="{{ route('pembelian.invoices.index', ['tab' => $ap['overdue'] > 0 ? 'overdue' : 'unpaid']) }}" class="{{ $link }}">
                    {{ $ap['overdue'] > 0 ? 'Invoice pembelian terlambat' : 'Invoice pembelian belum lunas' }}
                </a>
            </div>
        </section>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start">

        {{-- 3. LABA BULAN INI --}}
        @php
            $cur = $profit['current'];
            $prev = $profit['previous_same'];
            $full = $profit['previous_full'];
            $pctText = fn ($v) => $v === null ? 'tanpa penjualan' : number_format($v, 1, ',', '.') . '%';
        @endphp
        <section class="{{ $card }} p-5 lg:col-span-2 min-w-0" aria-labelledby="dash-profit">
            <h2 id="dash-profit" class="text-base font-semibold text-gray-900 m-0">Laba Rugi {{ $profit['current_month_name'] }}</h2>

            @if (! $cur['has_data'] && ! $prev['has_data'] && ! $full['has_data'])
                <p class="text-sm text-gray-700 m-0 mt-3">Belum ada jurnal penjualan, HPP, atau biaya pada {{ $cur['label'] }} maupun {{ $full['label'] }}. Angka muncul setelah invoice penjualan diposting.</p>
            @else
                @if ($cur['has_data'])
                    <p class="text-sm text-gray-800 m-0 mt-2">
                        @if ($cur['gross_profit'] >= 0)
                            Laba kotor <strong class="tabular-nums">{{ $rp($cur['gross_profit']) }}</strong>
                        @else
                            <span class="text-red-700">Rugi kotor <strong class="tabular-nums">{{ $rp(abs($cur['gross_profit'])) }}</strong></span>
                        @endif
                        dari penjualan bersih <strong class="tabular-nums">{{ $rp($cur['sales']) }}</strong> ({{ $cur['label'] }}).
                        @if ($profit['sales_delta_pct'] !== null)
                            Penjualan {{ $profit['sales_delta_pct'] >= 0 ? 'naik' : 'turun' }}
                            <strong class="{{ $profit['sales_delta_pct'] >= 0 ? 'text-[#15803d]' : 'text-red-700' }} tabular-nums">{{ number_format(abs($profit['sales_delta_pct']), 1, ',', '.') }}%</strong>
                            dibanding {{ $prev['label'] }}.
                        @endif
                    </p>
                @else
                    <p class="text-sm text-gray-800 m-0 mt-2">Belum ada jurnal penjualan pada {{ $cur['label'] }}.</p>
                @endif

                <div class="mt-3 overflow-x-auto -mx-5 px-5">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-gray-700 border-b border-gray-200">
                                <th scope="col" class="py-2 pr-2 font-semibold"></th>
                                <th scope="col" class="py-2 px-2 font-semibold text-right">{{ $cur['label'] }}</th>
                                <th scope="col" class="py-2 pl-2 font-semibold text-right">{{ $prev['label'] }} <span class="sr-only">(periode yang sama bulan lalu)</span></th>
                            </tr>
                        </thead>
                        <tbody class="tabular-nums">
                            <tr class="border-b border-gray-100">
                                <th scope="row" class="py-2 pr-2 text-left font-medium text-gray-700">Penjualan bersih (DPP)</th>
                                <td class="py-2 px-2 text-right font-semibold text-gray-900">{{ $rp($cur['sales']) }}</td>
                                <td class="py-2 pl-2 text-right text-gray-700">{{ $rp($prev['sales']) }}</td>
                            </tr>
                            <tr class="border-b border-gray-100">
                                <th scope="row" class="py-2 pr-2 text-left font-medium text-gray-700">Laba kotor</th>
                                <td class="py-2 px-2 text-right font-semibold {{ $cur['gross_profit'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cur['gross_profit']) }}</td>
                                <td class="py-2 pl-2 text-right text-gray-700">{{ $rp($prev['gross_profit']) }}</td>
                            </tr>
                            <tr class="border-b border-gray-100">
                                <th scope="row" class="py-2 pr-2 text-left font-medium text-gray-700">Margin kotor</th>
                                <td class="py-2 px-2 text-right font-semibold text-gray-900">{{ $pctText($cur['margin']) }}</td>
                                <td class="py-2 pl-2 text-right text-gray-700">{{ $pctText($prev['margin']) }}</td>
                            </tr>
                            <tr>
                                <th scope="row" class="py-2 pr-2 text-left font-medium text-gray-700">Laba bersih</th>
                                <td class="py-2 px-2 text-right font-semibold {{ $cur['net_profit'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cur['net_profit']) }}</td>
                                <td class="py-2 pl-2 text-right text-gray-700">{{ $rp($prev['net_profit']) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="text-sm text-gray-600 m-0 mt-3 tabular-nums">
                    {{ ucfirst($full['label']) }} penuh: penjualan {{ $rp($full['sales']) }}, laba kotor {{ $rp($full['gross_profit']) }}
                </p>
            @endif
            <div class="flex flex-wrap gap-x-5 gap-y-2">
                @accessRoute('laporan.ringkasan-bisnis.index')
                    <a href="{{ route('laporan.ringkasan-bisnis.index') }}" class="{{ $link }}">Ringkasan Bisnis 12 bulan</a>
                @endaccessRoute
                @accessRoute('laporan.financial.income-statement')
                    <a href="{{ $profit['report_url'] }}" class="{{ $link }}">Laporan Laba Rugi</a>
                @endaccessRoute
            </div>
        </section>

        {{-- 4. PERLU DICEK --}}
        @php $s = $signals; @endphp
        <section class="{{ $card }} p-5 min-w-0" aria-labelledby="dash-signals">
            <h2 id="dash-signals" class="text-base font-semibold text-gray-900 m-0">Perlu Dicek</h2>
            <ul class="list-none p-0 m-0 mt-3 flex flex-col divide-y divide-gray-200">
                <li class="py-3 first:pt-0">
                    <p class="text-sm text-gray-900 m-0">
                        @if ($s['low_stock_products'] > 0)
                            <span class="tabular-nums">{{ $s['low_stock_products'] }}</span> produk di bawah stok minimum{{ $s['out_of_stock_products'] > 0 ? ', ' . $s['out_of_stock_products'] . ' di antaranya habis' : '' }}
                        @else
                            Tidak ada produk di bawah stok minimum
                        @endif
                    </p>
                    @accessRoute('gudang.stok.index')
                        @if ($s['low_stock_products'] > 0)
                            <a href="{{ route('gudang.stok.index', ['status' => 'low_stock']) }}" class="{{ $link }}">Stok menipis</a>
                        @endif
                    @endaccessRoute
                </li>
                <li class="py-3">
                    <p class="text-sm text-gray-900 m-0">
                        @if ($s['undelivered_so'] > 0)
                            <span class="tabular-nums">{{ $s['undelivered_so'] }}</span> SO disetujui belum dibuatkan DO
                        @else
                            Semua SO yang disetujui sudah dibuatkan DO
                        @endif
                    </p>
                    @if ($s['undelivered_so'] > 0 && $s['undelivered_oldest_days'] !== null)
                        <p class="text-sm {{ $s['undelivered_oldest_days'] >= 3 ? 'text-amber-800 font-medium' : 'text-gray-600' }} m-0">Terlama {{ $s['undelivered_oldest_days'] }} hari</p>
                    @endif
                    @if ($s['undelivered_so'] > 0)
                        <a href="{{ route('penjualan.so.index', ['tab' => 'perlu_tindakan']) }}" class="{{ $link }}">SO perlu tindakan</a>
                    @endif
                </li>
                <li class="py-3 last:pb-0">
                    <p class="text-sm text-gray-900 m-0">
                        @if ($s['unbilled_sj'] > 0)
                            <span class="tabular-nums">{{ $s['unbilled_sj'] }}</span> surat jalan terbit belum dibuatkan invoice
                        @else
                            Semua surat jalan terbit sudah ditagih
                        @endif
                    </p>
                    @if ($s['unbilled_sj'] > 0)
                        <a href="{{ route('penjualan.sj.index', ['tab' => 'terbit']) }}" class="{{ $link }}">Surat jalan terbit</a>
                    @endif
                </li>
            </ul>
        </section>
    </div>

    @if ($canApproveHere)
        <x-confirmation-modal name="dash-approve" title="Setujui dokumen ini?" variant="success" confirm-text="Ya, setujui" cancel-text="Batal">
            <p class="text-sm text-gray-700 m-0">
                <strong class="text-gray-900" x-text="data.number"></strong>
                <span x-show="data.party"> · <span x-text="data.party"></span></span>
                <span x-show="data.amount"> · <span class="tabular-nums" x-text="data.amount"></span></span>
            </p>
            <p class="text-sm text-gray-600 m-0">Tercatat atas nama Anda. Buka dokumennya dulu bila perlu cek isi.</p>
        </x-confirmation-modal>
    @endif
</div>
