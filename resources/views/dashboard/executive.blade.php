{{--
    Dashboard Owner. Urutan = urutan keputusan pemilik usaha:
    1. Menunggu keputusan Anda (fokus utama, kolom lebar)  2. Uang: kas, piutang, hutang  3. Laba bulan ini  4. Perlu dicek.
    Semua angka dari data nyata (lihat App\Services\Dashboard\ExecutiveDashboardService); tanpa data tampil keterangan + langkah.
--}}
@php
    $cash = $money['cash'];
    $ar = $money['receivable'];
    $ap = $money['payable'];
    $groups = $approvals['groups'];
    $rp = fn ($v) => formatCurrencyNoDecimal(round((float) $v));
    $canApproveHere = collect($groups)->flatMap(fn ($g) => $g['rows'])->contains(fn ($r) => $r['approve_url'] !== null);
    $card = 'bg-white border border-gray-200 rounded-2xl';
    $link = 'inline-flex items-center min-h-11 text-sm font-semibold text-[#15803d] hover:text-[#14532d] underline-offset-2 hover:underline rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] cursor-pointer';
@endphp

<div class="flex flex-col gap-6 min-w-0">

    {{-- Kepala halaman + filter cabang --}}
    <div class="flex flex-wrap items-end justify-between gap-4 pb-4 border-b border-gray-200">
        <div class="min-w-0">
            <p class="text-sm text-gray-600 m-0">{{ $todayFormatted }} · {{ $activeCabangName }}</p>
            <h1 class="text-2xl sm:text-3xl font-extrabold text-gray-900 tracking-tight m-0 mt-1">Ringkasan usaha</h1>
            <p class="text-sm text-gray-600 m-0 mt-1">
                Persetujuan selalu terbaru. Angka uang dan laba dihitung ulang tiap 2 menit (terakhir pukul {{ $computed_at }}).
            </p>
        </div>

        <div class="flex flex-wrap items-end gap-2">
            @if ($canChooseCabang)
                <form method="GET" action="{{ route('dashboard') }}" class="flex items-end gap-2">
                    <div class="flex flex-col gap-1">
                        <label for="dash-cabang" class="text-xs font-semibold text-gray-700">Cabang</label>
                        <select id="dash-cabang" name="cabang_id" onchange="this.form.submit()"
                            class="min-h-11 rounded-xl border-gray-300 text-sm text-gray-900 focus:border-[#15803d] focus:ring-[#15803d] cursor-pointer">
                            <option value="all" @selected(empty($filterCabangId))>Semua cabang</option>
                            @foreach ($cabangs as $cbg)
                                <option value="{{ $cbg->id }}" @selected((int) $filterCabangId === (int) $cbg->id)>{{ $cbg->nama }}</option>
                            @endforeach
                        </select>
                    </div>
                    <noscript><button type="submit" class="min-h-11 px-4 rounded-xl bg-[#15803d] text-white text-sm font-semibold">Tampilkan</button></noscript>
                </form>
            @endif
            <a href="{{ route('dashboard', array_filter(['cabang_id' => $filterCabangId, 'refresh' => 1])) }}"
                class="inline-flex items-center min-h-11 px-4 rounded-xl border border-gray-300 bg-white text-sm font-semibold text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] cursor-pointer">
                Hitung ulang angka
            </a>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">

        {{-- 1. MENUNGGU KEPUTUSAN ANDA (fokus utama) --}}
        <section class="{{ $card }} lg:col-span-2 min-w-0" aria-labelledby="dash-approvals">
            <div class="px-5 pt-5 pb-3 flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="dash-approvals" class="text-lg font-bold text-gray-900 m-0">Menunggu keputusan Anda</h2>
                @if ($approvals['total_count'] > 0)
                    <p class="text-sm text-gray-700 m-0">
                        <span class="font-bold text-gray-900 tabular-nums">{{ $approvals['total_count'] }}{{ $approvals['scan_limited'] ? '+' : '' }}</span> dokumen,
                        yang paling lama menunggu di atas
                    </p>
                @endif
            </div>

            @if ($groups === [])
                <div class="mx-5 mb-5 rounded-xl border border-dashed border-gray-300 px-4 py-6 text-center">
                    <p class="text-sm font-semibold text-gray-900 m-0">Tidak ada yang menunggu persetujuan Anda.</p>
                    <p class="text-sm text-gray-600 m-0 mt-1">
                        Daftar ini hanya memuat dokumen yang boleh Anda setujui (sesuai Peran &amp; Hak Akses dan aturan nominal).
                        Dokumen baru muncul di sini begitu staf mengajukannya.
                    </p>
                </div>
            @else
                <div class="divide-y divide-gray-200 border-t border-gray-200">
                    @foreach ($groups as $g)
                        <div class="px-5 py-4">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                <h3 class="text-base font-bold text-gray-900 m-0">
                                    {{ $g['label'] }}
                                    <span class="ml-1 inline-flex items-center rounded-md bg-gray-100 px-2 py-0.5 text-sm font-bold text-gray-800 tabular-nums">{{ $g['count'] }}{{ $g['scan_limited'] ? '+' : '' }}</span>
                                </h3>
                                <p class="text-sm text-gray-700 m-0 tabular-nums">
                                    @if ($g['total'] !== null)
                                        Total {{ $rp($g['total']) }} ·
                                    @endif
                                    @if ($g['oldest_days'] > 0)
                                        <span class="{{ $g['oldest_days'] >= 3 ? 'font-semibold text-amber-800' : '' }}">terlama {{ $g['oldest_days'] }} hari</span>
                                    @else
                                        diajukan hari ini
                                    @endif
                                </p>
                            </div>

                            <ul class="mt-2 flex flex-col gap-1 list-none p-0 m-0">
                                @foreach ($g['rows'] as $row)
                                    <li class="flex flex-col sm:flex-row sm:items-center gap-x-4 gap-y-1 py-2 border-b border-gray-100 last:border-b-0 min-w-0">
                                        <div class="min-w-0 flex-1">
                                            <a href="{{ $row['url'] }}" class="font-semibold text-gray-900 hover:text-[#15803d] hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] rounded break-words">{{ $row['number'] }}</a>
                                            @if ($row['party'])
                                                <span class="text-sm text-gray-700 break-words"> · {{ $row['party'] }}</span>
                                            @endif
                                            @if ($row['note'])
                                                <div class="text-sm {{ $g['key'] === 'so' && $row['note'] !== 'Persetujuan rutin' ? 'text-amber-800 font-medium' : 'text-gray-600' }} break-words">{{ $row['note'] }}</div>
                                            @endif
                                        </div>
                                        <div class="flex items-center justify-between sm:justify-end gap-3 shrink-0">
                                            <div class="text-right">
                                                @if ($row['amount'] !== null)
                                                    <div class="text-sm font-semibold text-gray-900 tabular-nums">{{ $rp($row['amount']) }}</div>
                                                @endif
                                                <div class="text-xs text-gray-600 tabular-nums">{{ $row['age_days'] > 0 ? $row['age_days'] . ' hari' : 'hari ini' }}</div>
                                            </div>
                                            @if ($row['approve_url'])
                                                <button type="button"
                                                    data-action="{{ $row['approve_url'] }}" data-number="{{ $row['number'] }}" data-party="{{ $row['party'] }}" data-amount="{{ $row['amount'] !== null ? $rp($row['amount']) : '' }}"
                                                    @click="$dispatch('open-modal-dash-approve', { ...$el.dataset })"
                                                    aria-label="Setujui {{ $row['number'] }}"
                                                    class="min-h-11 px-4 rounded-xl bg-[#15803d] hover:bg-[#166534] active:bg-[#14532d] text-white text-sm font-semibold focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-[#15803d] cursor-pointer">
                                                    Setujui
                                                </button>
                                            @endif
                                            <a href="{{ $row['url'] }}"
                                                class="inline-flex items-center min-h-11 px-4 rounded-xl border border-gray-300 bg-white text-sm font-semibold text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] cursor-pointer">
                                                {{ $g['open_label'] }}
                                            </a>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>

                            @if ($g['count'] > count($g['rows']))
                                <a href="{{ $g['index_url'] }}" class="{{ $link }}">Buka daftar lengkap ({{ $g['count'] }}{{ $g['scan_limited'] ? '+' : '' }} dokumen)</a>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </section>

        {{-- 2. UANG --}}
        <section class="{{ $card }} p-5 min-w-0 flex flex-col gap-5" aria-labelledby="dash-money">
            <h2 id="dash-money" class="text-lg font-bold text-gray-900 m-0">Uang</h2>

            {{-- Kas & bank --}}
            <div>
                <p class="text-sm font-semibold text-gray-700 m-0">Kas &amp; bank hari ini</p>
                @if (! $cash['has_accounts'])
                    <p class="text-sm text-gray-700 m-0 mt-1">
                        Belum ada akun kas/bank aktif di Bagan Akun, jadi saldo tidak bisa dihitung.
                        Tandai akun kas dan bank di Bagan Akun (COA).
                    </p>
                    @accessRoute('master.coa.index')
                        <a href="{{ route('master.coa.index') }}" class="{{ $link }}">Buka Bagan Akun</a>
                    @endaccessRoute
                @elseif (! $cash['has_entries'])
                    <p class="text-sm text-gray-700 m-0 mt-1">
                        Belum ada saldo awal atau jurnal pada akun kas/bank{{ $filterCabangId ? ' cabang ini' : '' }}.
                        Saldo muncul setelah penerimaan atau pembayaran diposting.
                    </p>
                    <a href="{{ route('keuangan.cashbank.index') }}" class="{{ $link }}">Buka Kas &amp; Bank</a>
                @else
                    <p class="text-3xl font-extrabold tracking-tight m-0 mt-1 tabular-nums {{ $cash['balance'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $rp($cash['balance']) }}</p>
                    @if ($cash['balance'] < 0)
                        <p class="text-sm m-0 mt-1 text-red-700 font-semibold">
                            Saldo minus: pengeluaran yang tercatat lebih besar dari saldo awal dan penerimaan.
                            Periksa saldo awal akun kas/bank di Bagan Akun dan penerimaan yang belum diposting.
                        </p>
                    @endif
                    <p class="text-sm m-0 mt-1 {{ $ap['due_soon'] > 0 && $cash['balance'] < $ap['due_soon'] ? 'text-red-700 font-semibold' : 'text-gray-700' }}">
                        @if ($ap['due_soon'] <= 0)
                            Tidak ada hutang jatuh tempo dalam 7 hari ke depan.
                        @elseif ($cash['balance'] >= $ap['due_soon'])
                            Cukup untuk hutang jatuh tempo 7 hari ke depan ({{ $rp($ap['due_soon']) }}), sisa {{ $rp($cash['balance'] - $ap['due_soon']) }}.
                        @else
                            Kurang {{ $rp($ap['due_soon'] - $cash['balance']) }} untuk hutang jatuh tempo 7 hari ke depan ({{ $rp($ap['due_soon']) }}).
                        @endif
                    </p>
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
                    <p class="text-sm text-gray-600 m-0 mt-2 tabular-nums">
                        Bulan ini masuk {{ $rp($cash['month_in']) }}, keluar {{ $rp($cash['month_out']) }} (termasuk pindah dana antar rekening).
                    </p>
                    <a href="{{ route('keuangan.cashbank.index') }}" class="{{ $link }}">Buka Kas &amp; Bank</a>
                @endif
            </div>

            {{-- Piutang --}}
            <div class="pt-4 border-t border-gray-200">
                <p class="text-sm font-semibold text-gray-700 m-0">Piutang customer</p>
                <p class="text-xl font-bold text-gray-900 m-0 mt-1 tabular-nums">{{ $rp($ar['total']) }}</p>
                @if ($ar['overdue'] > 0)
                    <p class="text-sm text-amber-800 font-semibold m-0 mt-1 tabular-nums">{{ $rp($ar['overdue']) }} lewat jatuh tempo, dari {{ $ar['overdue_customers'] }} customer</p>
                @elseif ($ar['total'] > 0)
                    <p class="text-sm text-gray-700 m-0 mt-1">Tidak ada piutang terlambat. Semua masih dalam tempo.</p>
                @else
                    <p class="text-sm text-gray-700 m-0 mt-1">Tidak ada piutang terlambat. Belum ada invoice penjualan yang belum lunas.</p>
                @endif
                <a href="{{ route('penjualan.invoices.index', ['tab' => $ar['overdue'] > 0 ? 'overdue' : 'unpaid']) }}" class="{{ $link }}">
                    {{ $ar['overdue'] > 0 ? 'Buka invoice terlambat' : 'Buka invoice belum lunas' }}
                </a>
            </div>

            {{-- Hutang --}}
            <div class="pt-4 border-t border-gray-200">
                <p class="text-sm font-semibold text-gray-700 m-0">Hutang supplier</p>
                <p class="text-xl font-bold text-gray-900 m-0 mt-1 tabular-nums">{{ $rp($ap['total']) }}</p>
                @if ($ap['due_soon'] > 0)
                    <p class="text-sm text-amber-800 font-semibold m-0 mt-1 tabular-nums">
                        {{ $rp($ap['due_soon']) }} jatuh tempo dalam 7 hari, ke {{ $ap['due_soon_suppliers'] }} supplier
                    </p>
                    <p class="text-sm text-gray-700 m-0 tabular-nums">
                        Paling awal {{ $ap['nearest_date'] }}{{ $ap['overdue'] > 0 ? '; ' . $rp($ap['overdue']) . ' sudah lewat jatuh tempo' : '' }}.
                    </p>
                @else
                    <p class="text-sm text-gray-700 m-0 mt-1">Tidak ada hutang jatuh tempo dalam 7 hari ke depan.</p>
                @endif
                <a href="{{ route('pembelian.invoices.index', ['tab' => $ap['overdue'] > 0 ? 'overdue' : 'unpaid']) }}" class="{{ $link }}">
                    {{ $ap['overdue'] > 0 ? 'Buka invoice pembelian terlambat' : 'Buka invoice pembelian belum lunas' }}
                </a>
            </div>
        </section>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">

        {{-- 3. LABA BULAN INI --}}
        @php
            $cur = $profit['current'];
            $prev = $profit['previous_same'];
            $full = $profit['previous_full'];
            $pctText = fn ($v) => $v === null ? 'tanpa penjualan' : number_format($v, 1, ',', '.') . '%';
        @endphp
        <section class="{{ $card }} p-5 lg:col-span-2 min-w-0" aria-labelledby="dash-profit">
            <h2 id="dash-profit" class="text-lg font-bold text-gray-900 m-0">Untung atau rugi {{ $profit['current_month_name'] }}?</h2>
            <p class="text-sm text-gray-600 m-0 mt-1">Dari buku besar, sama dengan Laporan Laba Rugi. Dibandingkan dengan tanggal yang sama bulan lalu.</p>

            @if (! $cur['has_data'] && ! $prev['has_data'] && ! $full['has_data'])
                <div class="mt-4 rounded-xl border border-dashed border-gray-300 px-4 py-5">
                    <p class="text-sm font-semibold text-gray-900 m-0">Belum ada jurnal penjualan, HPP, atau biaya pada {{ $cur['label'] }} maupun {{ $full['label'] }}.</p>
                    <p class="text-sm text-gray-600 m-0 mt-1">Angka laba muncul setelah invoice penjualan diterbitkan dan jurnalnya terposting.</p>
                </div>
            @else
                @if ($cur['has_data'])
                    <p class="text-base text-gray-900 m-0 mt-4">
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
                    <p class="text-base text-gray-900 m-0 mt-4">Belum ada jurnal penjualan pada {{ $cur['label'] }}.</p>
                @endif

                <div class="mt-4 overflow-x-auto -mx-5 px-5">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-gray-700 border-b border-gray-200">
                                <th scope="col" class="py-2 pr-2 font-semibold"></th>
                                <th scope="col" class="py-2 px-2 font-semibold text-right">{{ $cur['label'] }}</th>
                                <th scope="col" class="py-2 pl-2 font-semibold text-right">{{ $prev['label'] }}</th>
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
                    {{ ucfirst($full['label']) }} sebulan penuh: penjualan bersih {{ $rp($full['sales']) }}, laba kotor {{ $rp($full['gross_profit']) }}.
                </p>
            @endif
            <div class="flex flex-wrap gap-x-5 gap-y-2">
                @accessRoute('laporan.ringkasan-bisnis.index')
                    <a href="{{ route('laporan.ringkasan-bisnis.index') }}" class="{{ $link }}">Buka Ringkasan Bisnis (tren 12 bulan)</a>
                @endaccessRoute
                @accessRoute('laporan.financial.income-statement')
                    <a href="{{ $profit['report_url'] }}" class="{{ $link }}">Buka Laporan Laba Rugi</a>
                @endaccessRoute
            </div>
        </section>

        {{-- 4. PERLU DICEK --}}
        @php $s = $signals; @endphp
        <section class="{{ $card }} p-5 min-w-0" aria-labelledby="dash-signals">
            <h2 id="dash-signals" class="text-lg font-bold text-gray-900 m-0">Perlu dicek</h2>
            <ul class="list-none p-0 m-0 mt-3 flex flex-col divide-y divide-gray-200">
                <li class="py-3 first:pt-0">
                    <p class="text-sm font-semibold text-gray-900 m-0">
                        @if ($s['low_stock_products'] > 0)
                            <span class="tabular-nums">{{ $s['low_stock_products'] }}</span> produk di bawah stok minimum{{ $s['out_of_stock_products'] > 0 ? ', ' . $s['out_of_stock_products'] . ' di antaranya habis' : '' }}
                        @else
                            Tidak ada produk di bawah stok minimum
                        @endif
                    </p>
                    <p class="text-sm text-gray-600 m-0">Hanya produk yang stok minimumnya sudah diisi di Cek Stok.</p>
                    @accessRoute('gudang.stok.index')
                        @if ($s['low_stock_products'] > 0)
                            <a href="{{ route('gudang.stok.index', ['status' => 'low_stock']) }}" class="{{ $link }}">Buka stok menipis</a>
                        @endif
                    @endaccessRoute
                </li>
                <li class="py-3">
                    <p class="text-sm font-semibold text-gray-900 m-0">
                        @if ($s['undelivered_so'] > 0)
                            <span class="tabular-nums">{{ $s['undelivered_so'] }}</span> SO disetujui tapi belum semua barangnya dibuatkan DO
                        @else
                            Semua SO yang disetujui sudah dibuatkan DO
                        @endif
                    </p>
                    @if ($s['undelivered_so'] > 0 && $s['undelivered_oldest_days'] !== null)
                        <p class="text-sm {{ $s['undelivered_oldest_days'] >= 3 ? 'text-amber-800 font-medium' : 'text-gray-600' }} m-0">Terlama disetujui {{ $s['undelivered_oldest_days'] }} hari lalu.</p>
                    @endif
                    @if ($s['undelivered_so'] > 0)
                        <a href="{{ route('penjualan.so.index', ['tab' => 'perlu_tindakan']) }}" class="{{ $link }}">Buka SO perlu tindakan</a>
                    @endif
                </li>
                <li class="py-3 last:pb-0">
                    <p class="text-sm font-semibold text-gray-900 m-0">
                        @if ($s['unbilled_sj'] > 0)
                            <span class="tabular-nums">{{ $s['unbilled_sj'] }}</span> surat jalan terbit belum ditagih
                        @else
                            Semua surat jalan terbit sudah ditagih
                        @endif
                    </p>
                    @if ($s['unbilled_sj'] > 0)
                        <p class="text-sm text-gray-600 m-0">Barang sudah dikirim tapi invoice penjualannya belum dibuat.</p>
                        <a href="{{ route('penjualan.sj.index', ['tab' => 'terbit']) }}" class="{{ $link }}">Buka surat jalan terbit</a>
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
            <p class="text-sm text-gray-600 m-0">Persetujuan dicatat atas nama Anda dan tidak bisa dibatalkan dari dashboard. Buka dokumennya dulu bila perlu memeriksa isi.</p>
        </x-confirmation-modal>
    @endif
</div>
