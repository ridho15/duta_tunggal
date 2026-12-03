{{--
    Dashboard Owner. Urutan = urutan keputusan pemilik usaha:
    1. Angka kunci satu baris (kas, piutang, hutang, laba kotor bulan ini)  2. Perlu Persetujuan: Setujui / Tolak langsung,
    daftar bergulir di dalam kotaknya sendiri agar halaman tidak panjang  3. Perlu Dicek + saldo rekening  4. Laba Rugi bulan ini.
    Semua angka dari data nyata (App\Services\Dashboard\ExecutiveDashboardService); tanpa data tampil keterangan + langkah.
    Gaya: judul pendek, tanpa kalimat penjelas, tanpa badge; teks bantu hanya bila ada masalah (Des 2026, anti-slop).
    Setujui / Tolak memakai route approve/reject yang sudah ada + return_to=dashboard (App\Http\Middleware\ReturnToDashboard).
--}}
@php
    $cash = $money['cash'];
    $ar = $money['receivable'];
    $ap = $money['payable'];
    $groups = $approvals['groups'];
    $cur = $profit['current'];
    $prev = $profit['previous_same'];
    $full = $profit['previous_full'];
    $s = $signals;
    $rp = fn ($v) => formatCurrencyNoDecimal(round((float) $v));
    $pctText = fn ($v) => $v === null ? 'tanpa penjualan' : number_format($v, 1, ',', '.') . '%';
    $hasActions = collect($groups)->flatMap(fn ($g) => $g['rows'])->contains(fn ($r) => $r['approve_url'] !== null || $r['reject_url'] !== null);
    $card = 'bg-white border border-gray-200 rounded-xl';
    $link = 'inline-flex items-center min-h-11 text-sm font-medium text-[#15803d] hover:text-[#14532d] hover:underline rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] cursor-pointer';
    $cell = 'block min-w-0 px-4 py-3 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-[#15803d] cursor-pointer';
    $cabangParam = $filterCabangId ? (string) $filterCabangId : '';
@endphp

<div class="flex flex-col gap-4 min-w-0">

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
                    @if ($canChooseAllCabang ?? true)
                        <option value="all" @selected(empty($filterCabangId))>Semua cabang</option>
                    @endif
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

    {{-- 1. ANGKA KUNCI: satu baris, tiap sel menuju halaman asalnya --}}
    <section class="{{ $card }} grid grid-cols-2 lg:grid-cols-4 overflow-hidden" aria-label="Angka kunci">
        <a href="{{ route('keuangan.cashbank.index') }}" class="{{ $cell }} border-gray-200 border-b lg:border-b-0">
            <span class="block text-xs text-gray-600">Kas &amp; bank</span>
            @if (! $cash['has_accounts'])
                <span class="block text-sm text-gray-800 mt-1">Belum ada akun kas/bank di COA</span>
            @elseif (! $cash['has_entries'])
                <span class="block text-sm text-gray-800 mt-1">Belum ada saldo/transaksi</span>
            @else
                <span class="block text-lg font-semibold tabular-nums {{ $cash['balance'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cash['balance']) }}</span>
                <span class="block text-xs tabular-nums {{ $ap['due_soon'] > 0 && $cash['balance'] < $ap['due_soon'] ? 'text-red-700' : 'text-gray-600' }}">
                    @if ($cash['balance'] < 0)
                        Saldo minus, cek saldo awal
                    @elseif ($ap['due_soon'] > 0 && $cash['balance'] < $ap['due_soon'])
                        Kurang {{ $rp($ap['due_soon'] - $cash['balance']) }} untuk hutang 7 hari
                    @else
                        Masuk {{ $rp($cash['month_in']) }} bln ini
                    @endif
                </span>
            @endif
        </a>
        <a href="{{ route('penjualan.invoices.index', ['tab' => $ar['overdue'] > 0 ? 'overdue' : 'unpaid']) }}" class="{{ $cell }} border-gray-200 border-l border-b lg:border-b-0">
            <span class="block text-xs text-gray-600">Piutang</span>
            <span class="block text-lg font-semibold text-gray-900 tabular-nums">{{ $rp($ar['total']) }}</span>
            <span class="block text-xs tabular-nums {{ $ar['overdue'] > 0 ? 'text-amber-800' : 'text-gray-600' }}">
                {{ $ar['overdue'] > 0 ? $rp($ar['overdue']) . ' telat (' . $ar['overdue_customers'] . ' customer)' : 'Tidak ada yang telat' }}
            </span>
        </a>
        <a href="{{ route('pembelian.invoices.index', ['tab' => $ap['overdue'] > 0 ? 'overdue' : 'unpaid']) }}" class="{{ $cell }} border-gray-200 lg:border-l">
            <span class="block text-xs text-gray-600">Hutang</span>
            <span class="block text-lg font-semibold text-gray-900 tabular-nums">{{ $rp($ap['total']) }}</span>
            <span class="block text-xs tabular-nums {{ $ap['overdue'] > 0 ? 'text-red-700' : ($ap['due_soon'] > 0 ? 'text-amber-800' : 'text-gray-600') }}">
                @if ($ap['overdue'] > 0)
                    {{ $rp($ap['overdue']) }} lewat tempo
                @elseif ($ap['due_soon'] > 0)
                    {{ $rp($ap['due_soon']) }} tempo 7 hari ({{ $ap['due_soon_suppliers'] }} supplier)
                @else
                    Tidak ada tempo 7 hari
                @endif
            </span>
        </a>
        <a href="{{ $profit['report_url'] }}" class="{{ $cell }} border-gray-200 border-l">
            <span class="block text-xs text-gray-600">Laba kotor {{ $cur['label'] }}</span>
            @if ($cur['has_data'])
                <span class="block text-lg font-semibold tabular-nums {{ $cur['gross_profit'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cur['gross_profit']) }}</span>
                <span class="block text-xs text-gray-600 tabular-nums">
                    Margin {{ $pctText($cur['margin']) }}@if ($profit['sales_delta_pct'] !== null), jual <span class="{{ $profit['sales_delta_pct'] >= 0 ? 'text-[#15803d]' : 'text-red-700' }}">{{ $profit['sales_delta_pct'] >= 0 ? 'naik' : 'turun' }} {{ number_format(abs($profit['sales_delta_pct']), 1, ',', '.') }}%</span>@endif
                </span>
            @else
                <span class="block text-sm text-gray-800 mt-1">Belum ada jurnal penjualan</span>
            @endif
        </a>
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 items-start">

        <div class="lg:col-span-2 flex flex-col gap-4 min-w-0">

            {{-- 2. PERLU PERSETUJUAN (fokus utama) --}}
            <section class="{{ $card }} min-w-0" aria-labelledby="dash-approvals">
                <div class="px-4 py-3 border-b border-gray-200">
                    <h2 id="dash-approvals" class="text-base font-semibold text-gray-900 m-0">
                        Perlu Persetujuan
                        @if ($approvals['total_count'] > 0)
                            <span class="text-gray-600 font-normal tabular-nums">({{ $approvals['total_count'] }}{{ $approvals['scan_limited'] ? '+' : '' }})</span>
                        @endif
                    </h2>
                </div>

                @if ($groups === [])
                    <p class="px-4 py-4 text-sm text-gray-700 m-0">
                        Tidak ada dokumen yang perlu Anda setujui. Yang muncul di sini hanya dokumen sesuai hak akses Anda.
                    </p>
                @else
                    {{-- Bergulir di dalam kotak: halaman tetap pendek, info lain langsung terlihat di bawahnya. --}}
                    <div class="max-h-[26rem] overflow-y-auto overscroll-contain" tabindex="0" aria-label="Daftar dokumen menunggu persetujuan">
                        @foreach ($groups as $g)
                            <div class="sticky top-0 z-10 flex items-baseline justify-between gap-3 px-4 py-1.5 bg-gray-50 border-b border-gray-200">
                                <h3 class="text-sm font-semibold text-gray-900 m-0">{{ $g['label'] }} <span class="text-gray-600 font-normal tabular-nums">({{ $g['count'] }}{{ $g['scan_limited'] ? '+' : '' }})</span></h3>
                                <span class="text-xs text-gray-700 tabular-nums shrink-0">
                                    @if ($g['total'] !== null){{ $rp($g['total']) }}@endif
                                    @if ($g['count'] > count($g['rows']))
                                        · <a href="{{ $g['index_url'] }}" class="font-medium text-[#15803d] hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] rounded">semua</a>
                                    @endif
                                </span>
                            </div>
                            <ul class="list-none p-0 m-0 divide-y divide-gray-100">
                                @foreach ($g['rows'] as $row)
                                    @php
                                        $warn = $row['note'] && $row['note'] !== 'Persetujuan rutin' ? $row['note'] : null;
                                        $payload = [
                                            'number' => $row['number'], 'party' => (string) $row['party'],
                                            'amount' => $row['amount'] !== null ? $rp($row['amount']) : '',
                                        ];
                                    @endphp
                                    <li class="flex items-center gap-3 px-4 py-1.5 min-w-0">
                                        <div class="min-w-0 flex-1">
                                            <div class="flex items-baseline gap-2 min-w-0">
                                                <a href="{{ $row['url'] }}" class="text-sm font-medium text-[#15803d] hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] rounded shrink-0">{{ $row['number'] }}</a>
                                                @if ($row['party'])
                                                    <span class="text-sm text-gray-700 truncate">{{ $row['party'] }}</span>
                                                @endif
                                            </div>
                                            <div class="text-xs text-gray-600 tabular-nums truncate">
                                                @if ($row['amount'] !== null)<span class="font-medium text-gray-900">{{ $rp($row['amount']) }}</span> · @endif<span class="{{ $row['age_days'] >= 3 ? 'text-amber-800' : '' }}">{{ $row['age_days'] > 0 ? $row['age_days'] . ' hari' : 'hari ini' }}</span>@if ($warn) · <span class="text-amber-800" title="{{ $warn }}">{{ $warn }}</span>@endif
                                            </div>
                                        </div>
                                        <div class="flex items-center gap-1.5 shrink-0">
                                            @if ($row['approve_url'])
                                                <button type="button"
                                                    data-action="{{ $row['approve_url'] }}" data-number="{{ $payload['number'] }}" data-party="{{ $payload['party'] }}" data-amount="{{ $payload['amount'] }}"
                                                    data-needs-reason="{{ $row['approve_needs_reason'] ? '1' : '' }}" data-warn="{{ $warn }}" data-title="Setujui {{ $row['number'] }}?"
                                                    @click="$dispatch('open-modal-dash-approve', { ...$el.dataset })"
                                                    aria-label="Setujui {{ $row['number'] }}"
                                                    class="min-h-11 px-3 rounded-lg bg-[#15803d] hover:bg-[#166534] active:bg-[#14532d] text-white text-sm font-semibold focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-[#15803d] cursor-pointer">
                                                    Setujui
                                                </button>
                                            @endif
                                            @if ($row['reject_url'])
                                                <button type="button"
                                                    data-action="{{ $row['reject_url'] }}" data-number="{{ $payload['number'] }}" data-party="{{ $payload['party'] }}" data-amount="{{ $payload['amount'] }}"
                                                    data-field="{{ $row['reject_field'] }}" data-cancels="{{ in_array($g['key'], ['po', 'asset_transfer'], true) ? '1' : '' }}" data-title="Tolak {{ $row['number'] }}?"
                                                    @click="$dispatch('open-modal-dash-reject', { ...$el.dataset })"
                                                    aria-label="Tolak {{ $row['number'] }}"
                                                    class="min-h-11 px-3 rounded-lg border border-gray-300 bg-white hover:bg-red-50 text-red-700 text-sm font-semibold focus:outline-none focus-visible:ring-2 focus-visible:ring-red-600 cursor-pointer">
                                                    Tolak
                                                </button>
                                            @endif
                                            @if (! $row['approve_url'] && ! $row['reject_url'])
                                                <a href="{{ $row['url'] }}" class="inline-flex items-center min-h-11 px-3 rounded-lg border border-gray-300 bg-white text-sm font-medium text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] cursor-pointer">Buka</a>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endforeach
                    </div>
                @endif
            </section>

            {{-- 4. LABA RUGI BULAN INI --}}
            <section class="{{ $card }} px-4 py-3 min-w-0" aria-labelledby="dash-profit">
                <div class="flex flex-wrap items-baseline justify-between gap-x-4">
                    <h2 id="dash-profit" class="text-base font-semibold text-gray-900 m-0">Laba Rugi {{ $profit['current_month_name'] }}</h2>
                    <div class="flex flex-wrap gap-x-4">
                        @accessRoute('laporan.ringkasan-bisnis.index')
                            <a href="{{ route('laporan.ringkasan-bisnis.index') }}" class="{{ $link }}">Tren 12 bulan</a>
                        @endaccessRoute
                        @accessRoute('laporan.financial.income-statement')
                            <a href="{{ $profit['report_url'] }}" class="{{ $link }}">Laporan Laba Rugi</a>
                        @endaccessRoute
                    </div>
                </div>

                @if (! $cur['has_data'] && ! $prev['has_data'] && ! $full['has_data'])
                    <p class="text-sm text-gray-700 m-0 mt-1">Belum ada jurnal penjualan, HPP, atau biaya pada {{ $cur['label'] }} maupun {{ $full['label'] }}. Angka muncul setelah invoice penjualan diposting.</p>
                @else
                    <div class="mt-1 overflow-x-auto -mx-4 px-4">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-left text-gray-700 border-b border-gray-200">
                                    <th scope="col" class="py-1.5 pr-2 font-semibold"></th>
                                    <th scope="col" class="py-1.5 px-2 font-semibold text-right">{{ $cur['label'] }}</th>
                                    <th scope="col" class="py-1.5 pl-2 font-semibold text-right">{{ $prev['label'] }} <span class="sr-only">(periode yang sama bulan lalu)</span></th>
                                </tr>
                            </thead>
                            <tbody class="tabular-nums">
                                <tr class="border-b border-gray-100">
                                    <th scope="row" class="py-1.5 pr-2 text-left font-normal text-gray-700">Penjualan bersih</th>
                                    <td class="py-1.5 px-2 text-right font-semibold text-gray-900">{{ $rp($cur['sales']) }}</td>
                                    <td class="py-1.5 pl-2 text-right text-gray-700">{{ $rp($prev['sales']) }}</td>
                                </tr>
                                <tr class="border-b border-gray-100">
                                    <th scope="row" class="py-1.5 pr-2 text-left font-normal text-gray-700">Laba kotor</th>
                                    <td class="py-1.5 px-2 text-right font-semibold {{ $cur['gross_profit'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cur['gross_profit']) }}</td>
                                    <td class="py-1.5 pl-2 text-right text-gray-700">{{ $rp($prev['gross_profit']) }}</td>
                                </tr>
                                <tr class="border-b border-gray-100">
                                    <th scope="row" class="py-1.5 pr-2 text-left font-normal text-gray-700">Margin kotor</th>
                                    <td class="py-1.5 px-2 text-right font-semibold text-gray-900">{{ $pctText($cur['margin']) }}</td>
                                    <td class="py-1.5 pl-2 text-right text-gray-700">{{ $pctText($prev['margin']) }}</td>
                                </tr>
                                <tr>
                                    <th scope="row" class="py-1.5 pr-2 text-left font-normal text-gray-700">Laba bersih</th>
                                    <td class="py-1.5 px-2 text-right font-semibold {{ $cur['net_profit'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cur['net_profit']) }}</td>
                                    <td class="py-1.5 pl-2 text-right text-gray-700">{{ $rp($prev['net_profit']) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="text-xs text-gray-600 m-0 mt-2 tabular-nums">
                        {{ ucfirst($full['label']) }} penuh: penjualan {{ $rp($full['sales']) }}, laba kotor {{ $rp($full['gross_profit']) }}
                    </p>
                @endif
            </section>
        </div>

        {{-- 3. PERLU DICEK + REKENING --}}
        <div class="flex flex-col gap-4 min-w-0">
            <section class="{{ $card }} px-4 py-3 min-w-0" aria-labelledby="dash-signals">
                <h2 id="dash-signals" class="text-base font-semibold text-gray-900 m-0">Perlu Dicek</h2>
                <ul class="list-none p-0 m-0 mt-1 divide-y divide-gray-100 text-sm">
                    <li class="flex items-center justify-between gap-3 py-1.5">
                        <span class="text-gray-900 min-w-0">
                            @if ($s['low_stock_products'] > 0)
                                <span class="tabular-nums font-semibold">{{ $s['low_stock_products'] }}</span> produk di bawah stok min.{{ $s['out_of_stock_products'] > 0 ? ' (' . $s['out_of_stock_products'] . ' habis)' : '' }}
                            @else
                                Stok aman (di atas minimum)
                            @endif
                        </span>
                        @accessRoute('gudang.stok.index')
                            @if ($s['low_stock_products'] > 0)
                                <a href="{{ route('gudang.stok.index', ['status' => 'low_stock']) }}" class="{{ $link }} shrink-0">Lihat</a>
                            @endif
                        @endaccessRoute
                    </li>
                    <li class="flex items-center justify-between gap-3 py-1.5">
                        <span class="text-gray-900 min-w-0">
                            @if ($s['undelivered_so'] > 0)
                                <span class="tabular-nums font-semibold">{{ $s['undelivered_so'] }}</span> SO belum dibuatkan DO @if ($s['undelivered_oldest_days'] !== null) <span class="{{ $s['undelivered_oldest_days'] >= 3 ? 'text-amber-800' : 'text-gray-600' }}">(terlama {{ $s['undelivered_oldest_days'] }} hari)</span>@endif
                            @else
                                Semua SO sudah dibuatkan DO
                            @endif
                        </span>
                        @if ($s['undelivered_so'] > 0)
                            <a href="{{ route('penjualan.so.index', ['tab' => 'perlu_tindakan']) }}" class="{{ $link }} shrink-0">Lihat</a>
                        @endif
                    </li>
                    <li class="flex items-center justify-between gap-3 py-1.5">
                        <span class="text-gray-900 min-w-0">
                            @if ($s['unbilled_sj'] > 0)
                                <span class="tabular-nums font-semibold">{{ $s['unbilled_sj'] }}</span> surat jalan belum dibuatkan invoice
                            @else
                                Semua surat jalan sudah ditagih
                            @endif
                        </span>
                        @if ($s['unbilled_sj'] > 0)
                            <a href="{{ route('penjualan.sj.index', ['tab' => 'terbit']) }}" class="{{ $link }} shrink-0">Lihat</a>
                        @endif
                    </li>
                </ul>
            </section>

            @if ($cash['has_entries'] && count($cash['accounts']) > 0)
                <section class="{{ $card }} px-4 py-3 min-w-0" aria-labelledby="dash-accounts">
                    <h2 id="dash-accounts" class="text-base font-semibold text-gray-900 m-0">Saldo Rekening</h2>
                    <ul class="list-none p-0 m-0 mt-1 divide-y divide-gray-100 text-sm">
                        @foreach (array_slice($cash['accounts'], 0, 5) as $acc)
                            <li class="flex justify-between gap-3 py-1.5 min-w-0">
                                <span class="text-gray-700 truncate" title="{{ $acc['code'] }} {{ $acc['name'] }}">{{ $acc['name'] }}</span>
                                <span class="font-medium tabular-nums shrink-0 {{ $acc['balance'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($acc['balance']) }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <p class="text-xs text-gray-600 m-0 mt-1 tabular-nums">
                        @if (count($cash['accounts']) > 5)dan {{ count($cash['accounts']) - 5 }} rekening lain · @endif
                        Bulan ini masuk {{ $rp($cash['month_in']) }}, keluar {{ $rp($cash['month_out']) }}
                    </p>
                </section>
            @endif
        </div>
    </div>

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
                        <label for="dash-approve-note" class="block text-xs font-semibold text-gray-700">Alasan menyetujui (min. 10 karakter)</label>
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
                        <label for="dash-reject-reason" class="block text-xs font-semibold text-gray-700">Alasan penolakan</label>
                        <textarea id="dash-reject-reason" :name="data.field" rows="2" required minlength="5" maxlength="500"
                            class="mt-1 w-full rounded-lg border-gray-300 text-sm focus:border-red-600 focus:ring-red-600"></textarea>
                    </div>
                </template>
            </div>
        </x-confirmation-modal>
    @endif
</div>
