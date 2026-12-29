@php
    $user = auth()->user();
    $codes = \App\Support\MenuAccess::codesFor($user);
    $isSuper = \App\Support\MenuAccess::isSuper($user);

    // Menu tampil sesuai checklist "Lihat (menu)" di Pengaturan → Peran & Hak Akses (Owner / Super Admin selalu tampil)
    // User tanpa peran tidak melihat menu (sama seperti sebelum checklist)
    $managed = $user && ! \App\Support\Access::unmanaged($user);
    $can = fn (string $routeName) => $managed && \Illuminate\Support\Facades\Route::has($routeName) && \App\Support\Access::allowsRoute($routeName, $user);
    $canAny = function (array $routeNames) use ($can) {
        foreach ($routeNames as $routeName) {
            if ($can($routeName)) return true;
        }
        return false;
    };

    // Helper untuk route yang aman
    $to = function (string $name, string $fallback = '#') {
        return \Illuminate\Support\Facades\Route::has($name) ? route($name) : $fallback;
    };

    $activeRoute = request()->route() ? request()->route()->getName() : '';
    $currentPath = request()->path();

    $itemClass = function (bool $isActive) {
        if ($isActive) {
            return 'nav-active flex items-center gap-3 px-2.5 py-2 min-h-11 xl:min-h-0 rounded-xl bg-[#f1f5f9] border border-[#cbd5e1] text-[#0f172a] font-bold text-sm tracking-tight transition';
        }
        return 'flex items-center gap-3 px-2.5 py-2 min-h-11 xl:min-h-0 rounded-xl border border-transparent text-gray-700 hover:text-gray-900 hover:bg-gray-100/80 font-medium text-sm tracking-tight transition';
    };
@endphp

<aside
    id="sidebar"
    class="fixed inset-y-0 left-0 z-40 w-60 bg-white border-r border-gray-200 flex flex-col transition-transform duration-200 -translate-x-full xl:translate-x-0"
    aria-label="Menu navigasi utama"
>
    {{-- Header Logo --}}
    <div class="h-[50px] flex items-center justify-between px-4 border-b border-[#eef0f2] flex-shrink-0">
        <a href="{{ route('dashboard') }}" class="flex items-center gap-2 no-underline">
            <span class="text-lg font-extrabold tracking-tight text-slate-900">Lima<span class="text-slate-500">5C</span></span>
            <span class="text-[9px] font-bold text-[#334155] border border-[#cbd5e1] bg-[#f8fafc] rounded px-1.5 py-0.2">ERP</span>
        </a>

        {{-- Mobile Close Button --}}
        <button
            type="button"
            onclick="toggleSidebar()"
            class="xl:hidden p-1.5 rounded-lg text-gray-500 hover:bg-gray-100"
            aria-label="Tutup menu"
        >
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path d="M6 18L18 6M6 6l12 12" stroke-width="2" stroke-linecap="round"></path>
            </svg>
        </button>
    </div>

    {{-- Cari Menu: saran sebelum mengetik, toleran salah ketik, singkatan, dan aksi "Buat ..." --}}
    @php
        $searchActions = collect([
            ['penjualan.so.create', 'Buat Pesanan Penjualan (SO)'], ['penjualan.quotations.create', 'Buat Penawaran Harga'],
            ['penjualan.do.create', 'Buat Perintah Kirim (DO)'], ['penjualan.sj.create', 'Buat Surat Jalan'],
            ['penjualan.invoices.create', 'Buat Invoice Penjualan'], ['penjualan.receipts.create', 'Terima Pembayaran Customer'],
            ['penjualan.returns.create', 'Buat Retur Penjualan'], ['penjualan.credit-notes.create', 'Buat Nota Kredit'],
            ['pembelian.or.create', 'Buat Permintaan Pembelian (OR)'], ['pembelian.po.create', 'Buat Pesanan Pembelian (PO)'],
            ['pembelian.receipts.create', 'Catat Terima Barang (GR)'], ['pembelian.invoices.create', 'Buat Invoice Pembelian'],
            ['pembelian.payments.create', 'Bayar Supplier'], ['pembelian.returns.create', 'Buat Retur Pembelian'],
            ['gudang.transfer.create', 'Buat Pindah Stok'], ['gudang.adjustment.create', 'Buat Penyesuaian Stok'],
            ['gudang.opname.create', 'Buat Stock Opname'], ['keuangan.cashbank.create', 'Catat Kas & Bank'],
            ['keuangan.journal.create', 'Buat Jurnal Umum'], ['keuangan.payment-requests.create', 'Buat Permintaan Bayar'],
            ['master.customers.create', 'Tambah Customer'], ['master.suppliers.create', 'Tambah Supplier'],
            ['master.products.create', 'Tambah Produk'], ['settings.users.create', 'Tambah Pengguna'],
        ])->filter(fn ($a) => $can($a[0]))->map(fn ($a) => ['label' => $a[1], 'url' => route($a[0])])->values();
    @endphp
    <div class="px-3 pt-3 flex-shrink-0 relative" id="menuSearchBox">
        <label for="menuSearch" class="sr-only">Cari menu atau aksi</label>
        <div class="relative">
            <svg class="w-4 h-4 absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                <circle cx="11" cy="11" r="7" stroke-width="1.8"></circle>
                <path d="m20 20-3.5-3.5" stroke-width="1.8" stroke-linecap="round"></path>
            </svg>
            <input
                id="menuSearch"
                type="search"
                autocomplete="off"
                placeholder="Cari menu..."
                role="combobox"
                aria-autocomplete="list"
                aria-expanded="false"
                aria-controls="menuSearchList"
                class="w-full rounded-lg border border-gray-200 bg-gray-50 pl-8 pr-12 py-1.5 text-sm text-gray-900 placeholder:text-gray-500 focus:bg-white focus:border-[#cbd5e1] focus:ring-2 focus:ring-[#cbd5e1] focus:outline-none"
                aria-describedby="menuSearchHint"
            >
            <kbd id="menuSearchHint" class="hidden lg:inline absolute right-2 top-1/2 -translate-y-1/2 text-[10px] font-semibold text-gray-500 border border-gray-200 rounded px-1">Ctrl K</kbd>
        </div>
        <div id="menuSearchPanel" hidden
            class="absolute left-3 right-3 lg:right-auto lg:w-[26rem] top-full mt-1 z-50 bg-white border border-gray-200 rounded-lg shadow-lg overflow-hidden">
            <ul id="menuSearchList" role="listbox" aria-label="Hasil pencarian menu" class="list-none p-0 m-0 max-h-[60vh] overflow-y-auto py-1"></ul>
            <p class="m-0 px-3 py-2 border-t border-gray-100 text-xs text-gray-600">&uarr; &darr; pilih &middot; Enter buka &middot; Esc tutup</p>
        </div>
        <script type="application/json" id="menuSearchActions">@json($searchActions)</script>
    </div>

    {{-- Menu Scroll Container --}}
    <div id="sidebarMenu" class="flex-1 overflow-y-auto px-2 py-3 space-y-1 custom-scrollbar">

        {{-- BERANDA / DASHBOARD --}}
        @php
            $isExecutiveNav = $isSuper || in_array('OWN', $codes) || in_array('FIN', $codes);
        @endphp
        <div class="space-y-0.5">
            <a href="{{ route('dashboard') }}" class="{{ $itemClass(request()->routeIs('dashboard')) }}">
                @if ($isExecutiveNav)
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M3 3v18h18" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                        <path d="M7 15l4-4 3 3 5-6" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span class="flex-1">Dashboard</span>
                @else
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M3 10.5 12 3l9 7.5V21h-6v-6H9v6H3z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span class="flex-1">Beranda</span>
                @endif
                @if (isset($tugasCount) && $tugasCount > 0)
                    <span class="text-[11px] font-bold bg-[#334155] text-white rounded-full px-2 py-0.2">
                        {{ number_format((int) $tugasCount, 0, ',', '.') }}
                    </span>
                @endif
            </a>
        </div>

        {{-- MODUL PENJUALAN --}}
        @if ($canAny(['penjualan.quotations.index', 'penjualan.so.index', 'penjualan.do.index', 'penjualan.sj.index', 'penjualan.schedules.index', 'penjualan.invoices.index', 'penjualan.coretax.index', 'penjualan.piutang.index', 'penjualan.receipts.index', 'penjualan.returns.index', 'penjualan.credit-notes.index', 'penjualan.laporan.index']))
            <div class="space-y-0.5">
                <button type="button" data-nav-group="penjualan" aria-expanded="true" aria-controls="nav-group-penjualan"
                    class="w-full flex items-center justify-between gap-2 px-2.5 min-h-11 xl:min-h-9 rounded-lg text-[13px] font-semibold text-gray-700 hover:text-gray-900 hover:bg-gray-100 active:bg-gray-200 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#334155]">
                    <span>Penjualan</span>
                    <svg class="w-4 h-4 shrink-0 text-gray-500 transition-transform motion-reduce:transition-none" data-nav-chevron viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                </button>
                <div id="nav-group-penjualan" data-nav-items class="space-y-0.5">


                    @if ($can('penjualan.quotations.index'))
                    <a href="{{ route('penjualan.quotations.index') ?? '#' }}" class="{{ $itemClass(request()->is('penjualan/penawaran*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M3 12V3h9l9 9-9 9z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                            <circle cx="7.5" cy="7.5" r="1.5"></circle>
                        </svg>
                        <span>Penawaran Harga</span>
                    </a>
                    @endif

                @if ($can('penjualan.so.index'))
                <a href="{{ route('penjualan.so.index') ?? '#' }}" class="{{ $itemClass(request()->is('penjualan/so*') || request()->is('penjualan/pesanan*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                        <path d="M14 3v6h6M8 13h8M8 17h5" stroke-width="1.8" stroke-linecap="round"></path>
                    </svg>
                    <span>Pesanan Penjualan</span>
                </a>
                @endif

                    @if ($can('penjualan.do.index'))
                    <a href="{{ route('penjualan.do.index') ?? '#' }}" class="{{ $itemClass(request()->is('pengiriman/do*') || request()->is('penjualan/do*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M3 6h11v10H3zM14 9h4l3 3v4h-7" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                            <circle cx="7" cy="18" r="2" stroke-width="1.8"></circle>
                            <circle cx="17" cy="18" r="2" stroke-width="1.8"></circle>
                        </svg>
                        <span>Perintah Kirim (DO)</span>
                    </a>
                    @endif

                    @if ($can('penjualan.sj.index'))
                    <a href="{{ route('penjualan.sj.index') ?? '#' }}" class="{{ $itemClass(request()->is('pengiriman/surat-jalan*') || request()->is('penjualan/sj*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2" stroke-width="1.8"></path>
                            <rect x="9" y="3" width="6" height="4" rx="1" stroke-width="1.8"></rect>
                            <path d="m9 14 2 2 4-4" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Surat Jalan</span>
                    </a>
                    @endif

                    @if ($can('penjualan.schedules.index'))
                    <a href="{{ route('penjualan.schedules.index') ?? '#' }}" class="{{ $itemClass(request()->is('penjualan/jadwal-kirim*') || request()->is('penjualan/delivery-schedules*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <rect x="3" y="4" width="18" height="18" rx="2" stroke-width="1.8"></rect>
                            <path d="M16 2v4M8 2v4M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Jadwal Kirim</span>
                    </a>
                    @endif


                    @if ($can('penjualan.invoices.index'))
                    <a href="{{ route('penjualan.invoices.index') ?? '#' }}" class="{{ $itemClass(request()->is('penjualan/invoice*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2z" stroke-width="1.8" stroke-linecap="round"></path>
                            <path d="M9 8h6M9 12h6" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Invoice Penjualan</span>
                    </a>
                    @endif

                    @if ($can('penjualan.coretax.index'))
                    <a href="{{ route('penjualan.coretax.index') }}" class="{{ $itemClass(request()->is('penjualan/faktur-pajak-coretax*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M6 3h9l4 4v14H6z" stroke-width="1.8" stroke-linejoin="round"></path>
                            <path d="M12 10v7m-3-3 3 3 3-3" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                        </svg>
                        <span>Ekspor Faktur Pajak</span>
                    </a>
                    @endif

                    @if ($can('penjualan.piutang.index'))
                    <a href="{{ route('penjualan.piutang.index') }}" class="{{ $itemClass(request()->is('penjualan/piutang*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M7 3h10v18l-2.5-1.5L12 21l-2.5-1.5L7 21z" stroke-width="1.8" stroke-linejoin="round"></path>
                            <path d="M10 8h4M10 12h4" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Piutang Customer</span>
                    </a>
                    @endif

                    @if ($can('penjualan.receipts.index'))
                    <a href="{{ route('penjualan.receipts.index') ?? '#' }}" class="{{ $itemClass(request()->is('penjualan/terima-pembayaran*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <rect x="3" y="6" width="18" height="14" rx="2" stroke-width="1.8"></rect>
                            <path d="M3 10h18M16 15h2" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Terima Pembayaran</span>
                    </a>
                    <a href="{{ route('penjualan.receipts.giro') }}" class="{{ $itemClass(request()->is('penjualan/giro-masuk*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <rect x="3" y="7" width="18" height="11" rx="1.5" stroke-width="1.8"></rect>
                            <path d="M7 11h6M7 14h3M16 13h1" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Giro Masuk</span>
                    </a>
                    <a href="{{ route('penjualan.receipts.unidentified') }}" class="{{ $itemClass(request()->is('penjualan/dana-tanpa-nama*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <rect x="3" y="6" width="18" height="13" rx="2" stroke-width="1.8"></rect>
                            <path d="M10 11a2 2 0 1 1 2.5 1.9c-.4.1-.5.4-.5.8V14M12 16.5v.01" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Dana Belum Teridentifikasi</span>
                    </a>
                    @endif

                    @if ($can('penjualan.returns.index'))
                    <a href="{{ route('penjualan.returns.index') ?? '#' }}" class="{{ $itemClass(request()->is('penjualan/retur*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M9 14 4 9l5-5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                            <path d="M4 9h10a6 6 0 0 1 0 12h-3" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Retur Penjualan</span>
                    </a>
                    @endif

                    @if ($can('penjualan.credit-notes.index'))
                    <a href="{{ route('penjualan.credit-notes.index') ?? '#' }}" class="{{ $itemClass(request()->is('penjualan/nota-kredit*') || request()->is('penjualan/credit-notes*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M16 15v-1a4 4 0 0 0-4-4H4m0 0l3-3m-3 3l3 3" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                            <rect x="2" y="4" width="20" height="16" rx="2" stroke-width="1.8"></rect>
                        </svg>
                        <span>Nota Kredit</span>
                    </a>
                    @endif

                    @if ($can('penjualan.laporan.index'))
                    <a href="{{ route('penjualan.laporan.index') ?? '#' }}" class="{{ $itemClass(request()->is('penjualan/laporan*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                        </svg>
                        <span>Laporan Penjualan</span>
                    </a>
                    @endif
                </div>
            </div>
        @endif

        {{-- MODUL GUDANG --}}
        @if ($canAny(['gudang.kiriman.index', 'gudang.retur-do.index', 'gudang.penerimaan.index', 'gudang.stok.index', 'gudang.transfer.index', 'gudang.opname.index', 'gudang.adjustment.index', 'gudang.laporan.index']))
            <div class="space-y-0.5">
                <button type="button" data-nav-group="gudang-stok" aria-expanded="true" aria-controls="nav-group-gudang-stok"
                    class="w-full flex items-center justify-between gap-2 px-2.5 min-h-11 xl:min-h-9 rounded-lg text-[13px] font-semibold text-gray-700 hover:text-gray-900 hover:bg-gray-100 active:bg-gray-200 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#334155]">
                    <span>Gudang & Stok</span>
                    <svg class="w-4 h-4 shrink-0 text-gray-500 transition-transform motion-reduce:transition-none" data-nav-chevron viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                </button>
                <div id="nav-group-gudang-stok" data-nav-items class="space-y-0.5">

                    @if ($can('gudang.kiriman.index'))
                    <a href="{{ route('gudang.kiriman.index') ?? '#' }}" class="{{ $itemClass(request()->is('gudang/kiriman*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M3 6h11v10H3zM14 9h4l3 3v4h-7" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                            <circle cx="7" cy="18" r="2" stroke-width="1.8"></circle>
                            <circle cx="17" cy="18" r="2" stroke-width="1.8"></circle>
                        </svg>
                        <span>Siapkan & Kirim</span>
                    </a>
                    @endif

                    @php
                        $pendingDoReturns = \App\Models\ReturnProduct::query()
                            ->where('from_model_type', \App\Models\DeliveryOrder::class)->where('status', 'draft')->count();
                    @endphp
                    @if ($can('gudang.retur-do.index'))
                    <a href="{{ route('gudang.retur-do.index') }}" class="{{ $itemClass(request()->is('gudang/retur-do*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M9 14 4 9l5-5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                            <path d="M4 9h11a5 5 0 0 1 0 10h-3" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                        </svg>
                        <span class="flex-1">Persetujuan Retur DO</span>
                        @if ($pendingDoReturns > 0)
                            <span class="min-w-[20px] h-5 px-1.5 inline-flex items-center justify-center rounded-full bg-amber-100 text-amber-800 text-[11px] font-bold">{{ number_format($pendingDoReturns, 0, ',', '.') }}</span>
                        @endif
                    </a>
                    @endif

                    @if ($can('gudang.penerimaan.index'))
                    <a href="{{ route('gudang.penerimaan.index') ?? '#' }}" class="{{ $itemClass(request()->is('gudang/penerimaan*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M22 12h-6l-2 3h-4l-2-3H2" stroke-width="1.8" stroke-linecap="round"></path>
                            <path d="M5.5 5h13L22 12v6a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-6z" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Terima Barang</span>
                    </a>
                    @endif

                @if ($can('gudang.stok.index'))
                <a href="{{ route('gudang.stok.index') ?? '#' }}" class="{{ $itemClass(request()->is('gudang/stok*') || request()->is('gudang/cek-stok*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M21 8 12 3 3 8v8l9 5 9-5z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                        <path d="M3 8l9 5 9-5M12 13v8" stroke-width="1.8" stroke-linecap="round"></path>
                    </svg>
                    <span>Cek Stok</span>
                </a>
                @endif

                    @if ($can('gudang.transfer.index'))
                    <a href="{{ route('gudang.transfer.index') ?? '#' }}" class="{{ $itemClass(request()->is('gudang/transfer*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M7 7h13l-3-3M17 17H4l3 3" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                        </svg>
                        <span>Pindah Stok</span>
                    </a>
                    @endif

                    @if ($can('gudang.opname.index'))
                    <a href="{{ route('gudang.opname.index') ?? '#' }}" class="{{ $itemClass(request()->is('gudang/opname*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2" stroke-width="1.8"></path>
                            <rect x="9" y="3" width="6" height="4" rx="1" stroke-width="1.8"></rect>
                            <path d="M9 12h6M9 16h4" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Stock Opname</span>
                    </a>
                    @endif

                    @if ($can('gudang.adjustment.index'))
                    <a href="{{ route('gudang.adjustment.index') }}" class="{{ $itemClass(request()->is('gudang/penyesuaian*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M10.5 6h9.75M10.5 6a1.5 1.5 0 1 1-3 0m3 0a1.5 1.5 0 1 0-3 0M3.75 6H7.5m3 12h9.75m-9.75 0a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m-3.75 0H7.5m9-6h3.75m-3.75 0a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m-9.75 0h9.75"></path>
                        </svg>
                        <span>Penyesuaian Stok</span>
                    </a>
                    @endif

                    @if ($can('gudang.laporan.index'))
                    <a href="{{ route('gudang.laporan.index') ?? '#' }}" class="{{ $itemClass(request()->is('gudang/laporan*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                        </svg>
                        <span>Laporan Stok & Mutasi</span>
                    </a>
                    @endif
                </div>
            </div>
        @endif

        {{-- MODUL PRODUKSI & MANUFAKTUR --}}
        @if ($canAny(['manufaktur.bom.index', 'manufaktur.spk.index', 'manufaktur.material-issue.index', 'manufaktur.production.index', 'manufaktur.qc.index', 'manufaktur.pecah-satuan.index']))
            <div class="space-y-0.5">
                <button type="button" data-nav-group="produksi-manufaktur" aria-expanded="true" aria-controls="nav-group-produksi-manufaktur"
                    class="w-full flex items-center justify-between gap-2 px-2.5 min-h-11 xl:min-h-9 rounded-lg text-[13px] font-semibold text-gray-700 hover:text-gray-900 hover:bg-gray-100 active:bg-gray-200 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#334155]">
                    <span>Produksi & Manufaktur</span>
                    <svg class="w-4 h-4 shrink-0 text-gray-500 transition-transform motion-reduce:transition-none" data-nav-chevron viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                </button>
                <div id="nav-group-produksi-manufaktur" data-nav-items class="space-y-0.5">

                @if ($can('manufaktur.bom.index'))
                <a href="{{ route('manufaktur.bom.index') }}" class="{{ $itemClass(request()->is('manufaktur/bom*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Resep Produksi (BOM)</span>
                </a>
                @endif

                @if ($can('manufaktur.spk.index'))
                <a href="{{ route('manufaktur.spk.index') }}" class="{{ $itemClass(request()->is('manufaktur/spk*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Perintah Kerja (SPK)</span>
                </a>
                @endif

                @if ($can('manufaktur.material-issue.index'))
                <a href="{{ route('manufaktur.material-issue.index') }}" class="{{ $itemClass(request()->is('manufaktur/material-issue*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Pengeluaran Bahan</span>
                </a>
                @endif

                @if ($can('manufaktur.production.index'))
                <a href="{{ route('manufaktur.production.index') }}" class="{{ $itemClass(request()->is('manufaktur/production*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Hasil Produksi</span>
                </a>
                @endif

                @if ($can('manufaktur.pecah-satuan.index'))
                <a href="{{ route('manufaktur.pecah-satuan.index') }}" class="{{ $itemClass(request()->is('manufaktur/pecah-satuan*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path d="M4 6h16M4 6v4h16V6M6 14h4v4H6zM14 14h4v4h-4zM12 10v2m-4 0h8m-8 0v2m8-2v2" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Pecah Satuan (Ecer)</span>
                </a>
                @endif

                @if ($can('manufaktur.qc.index'))
                <a href="{{ route('manufaktur.qc.index') }}" class="{{ $itemClass(request()->is('manufaktur/qc*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>QC Pabrik</span>
                </a>
                @endif
                </div>
            </div>
        @endif

        {{-- MODUL PEMBELIAN --}}
        @if ($canAny(['pembelian.or.index', 'pembelian.po.index', 'pembelian.invoices.index', 'pembelian.cost-bills.index', 'pembelian.non-goods-bills.index', 'pembelian.payments.index', 'pembelian.returns.index', 'pembelian.laporan.index']))
            <div class="space-y-0.5">
                <button type="button" data-nav-group="pembelian" aria-expanded="true" aria-controls="nav-group-pembelian"
                    class="w-full flex items-center justify-between gap-2 px-2.5 min-h-11 xl:min-h-9 rounded-lg text-[13px] font-semibold text-gray-700 hover:text-gray-900 hover:bg-gray-100 active:bg-gray-200 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#334155]">
                    <span>Pembelian</span>
                    <svg class="w-4 h-4 shrink-0 text-gray-500 transition-transform motion-reduce:transition-none" data-nav-chevron viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                </button>
                <div id="nav-group-pembelian" data-nav-items class="space-y-0.5">

                    @if ($can('pembelian.or.index'))
                    <a href="{{ route('pembelian.or.index') ?? '#' }}" class="{{ $itemClass(request()->is('pembelian/permintaan*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                            <path d="M14 3v6h6M12 12v6M9 15h6" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Permintaan (OR)</span>
                    </a>
                    @endif

                    @if ($can('pembelian.po.index'))
                    <a href="{{ route('pembelian.po.index') ?? '#' }}" class="{{ $itemClass(request()->is('pembelian/po*') || request()->is('pembelian/pesanan*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <rect x="2" y="4" width="20" height="16" rx="2" stroke-width="1.8"></rect>
                            <path d="M7 15h10M7 9h10" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Pesanan (PO)</span>
                    </a>
                    @endif

                    @if ($can('pembelian.invoices.index'))
                    <a href="{{ route('pembelian.invoices.index') ?? '#' }}" class="{{ $itemClass(request()->is('pembelian/invoice*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2z" stroke-width="1.8" stroke-linecap="round"></path>
                            <path d="M9 8h6M9 12h6" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Invoice Pembelian</span>
                    </a>
                    @endif

                    @if ($can('pembelian.cost-bills.index'))
                    <a href="{{ route('pembelian.cost-bills.index') }}" class="{{ $itemClass(request()->is('pembelian/tagihan-biaya-vendor*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M3 7h11v10H3zM14 10h4l3 3v4h-7" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                            <circle cx="7" cy="18" r="1.5" stroke-width="1.8"></circle><circle cx="17" cy="18" r="1.5" stroke-width="1.8"></circle>
                        </svg>
                        <span>Tagihan Biaya Vendor</span>
                    </a>
                    @endif

                    @if ($can('pembelian.non-goods-bills.index'))
                    <a href="{{ route('pembelian.non-goods-bills.index') }}" class="{{ $itemClass(request()->is('pembelian/tagihan-non-barang*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M7 3h10v18l-2.5-1.5L12 21l-2.5-1.5L7 21V3zM10 8h4M10 12h4" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                        </svg>
                        <span>Tagihan Non-Barang</span>
                    </a>
                    @endif

                    @if ($can('pembelian.payments.index'))
                    <a href="{{ route('pembelian.payments.index') ?? '#' }}" class="{{ $itemClass(request()->is('pembelian/pembayaran*') || request()->is('pembelian/vendor-payments*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <rect x="3" y="6" width="18" height="14" rx="2" stroke-width="1.8"></rect>
                            <path d="M3 10h18M16 15h2" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Pembayaran Hutang</span>
                    </a>
                    @endif

                    @if ($can('pembelian.returns.index'))
                    <a href="{{ route('pembelian.returns.index') ?? '#' }}" class="{{ $itemClass(request()->is('pembelian/retur*') || request()->is('pembelian/purchase-returns*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M9 14 4 9l5-5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                            <path d="M4 9h10a6 6 0 0 1 0 12h-3" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Retur Pembelian</span>
                    </a>
                    @endif

                    @if ($can('pembelian.laporan.index'))
                    <a href="{{ route('pembelian.laporan.index') ?? '#' }}" class="{{ $itemClass(request()->is('pembelian/laporan*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                        </svg>
                        <span>Laporan Pembelian</span>
                    </a>
                    @endif
                </div>
            </div>
        @endif

        {{-- MODUL KEUANGAN & LAPORAN --}}
        @if ($canAny(['keuangan.payment-requests.index', 'keuangan.cashbank.index', 'keuangan.journal.index', 'keuangan.period.index', 'master.coa.index', 'keuangan.asset.index', 'laporan.financial.index']))
            <div class="space-y-0.5">
                <button type="button" data-nav-group="keuangan" aria-expanded="true" aria-controls="nav-group-keuangan"
                    class="w-full flex items-center justify-between gap-2 px-2.5 min-h-11 xl:min-h-9 rounded-lg text-[13px] font-semibold text-gray-700 hover:text-gray-900 hover:bg-gray-100 active:bg-gray-200 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#334155]">
                    <span>Keuangan</span>
                    <svg class="w-4 h-4 shrink-0 text-gray-500 transition-transform motion-reduce:transition-none" data-nav-chevron viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                </button>
                <div id="nav-group-keuangan" data-nav-items class="space-y-0.5">

                @if ($can('keuangan.payment-requests.index'))
                <a href="{{ route('keuangan.payment-requests.index') }}" class="{{ $itemClass(request()->is('keuangan/permintaan-bayar*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path d="M9 7h6M9 11h6M9 15h3M6 3h12a1 1 0 0 1 1 1v16l-3-2-2 2-2-2-2 2-2-2-3 2V4a1 1 0 0 1 1-1Z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Permintaan Bayar</span>
                </a>
                @endif

                @if ($can('keuangan.cashbank.index'))
                <a href="{{ route('keuangan.cashbank.index') ?? '#' }}" class="{{ $itemClass(request()->is('keuangan/kas-bank*') || request()->is('keuangan/transfer*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M3 10 12 4l9 6M5 10v8M19 10v8M9 10v8M15 10v8M3 20h18" stroke-width="1.8"></path>
                    </svg>
                    <span>Kas & Bank</span>
                </a>
                @endif

                    @if ($can('keuangan.journal.index'))
                    <a href="{{ route('keuangan.journal.index') ?? '#' }}" class="{{ $itemClass(request()->is('keuangan/jurnal*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M4 19.5v-15A2.5 2.5 0 0 1 6.5 2H20v20H6.5a2.5 2.5 0 0 1-2.5-2.5Z" stroke-width="1.8"></path>
                            <path d="M6 6h10M6 10h10" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Buku Besar & Jurnal</span>
                    </a>
                    @endif

                    @if ($can('keuangan.period.index'))
                    <a href="{{ route('keuangan.period.index') }}" class="{{ $itemClass(request()->is('keuangan/tutup-buku*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M16.5 10.5V6.75a4.5 4.5 0 1 0-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 0 0 2.25-2.25v-6.75a2.25 2.25 0 0 0-2.25-2.25H6.75a2.25 2.25 0 0 0-2.25 2.25v6.75a2.25 2.25 0 0 0 2.25 2.25Z"></path>
                        </svg>
                        <span>Tutup Buku</span>
                    </a>
                    @endif

                    @if ($can('master.coa.index'))
                    <a href="{{ route('master.coa.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/coa*') || request()->is('keuangan/coa*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Bagan Akun (COA)</span>
                    </a>
                    @endif

                    @if ($can('keuangan.asset.index'))
                    <a href="{{ route('keuangan.asset.index') ?? '#' }}" class="{{ $itemClass(request()->is('keuangan/aset*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                        </svg>
                        <span>Aset Tetap</span>
                    </a>
                    @endif

                    @if ($can('laporan.financial.index'))
                    <a href="{{ route('laporan.financial.index') ?? '#' }}" class="{{ $itemClass(request()->is('laporan/keuangan*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M3 3v18h18" stroke-width="1.8" stroke-linecap="round"></path>
                            <path d="m19 9-5 5-4-4-3 3" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Laporan Keuangan</span>
                    </a>
                    @endif
                </div>
            </div>
        @endif

        {{-- PUSAT LAPORAN: satu pintu untuk semua laporan; Audit Trail di sini (Rey 6 Des: bukan di Pengaturan) --}}
        @if ($canAny(['laporan.pusat.index', 'settings.audit-trail.index']))
            <div class="space-y-0.5">
                <p class="px-2.5 pt-1 pb-0.5 text-[13px] font-semibold text-gray-700">Laporan</p>
                @if ($can('laporan.pusat.index'))
                <a href="{{ route('laporan.pusat.index') }}" class="{{ $itemClass(request()->routeIs('laporan.pusat.*', 'laporan.penjualan-detail.*', 'laporan.stok-terjual.*', 'laporan.cetak-produk.*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path d="M9 17v-6M13 17V7M17 17v-3M4 21h16a1 1 0 0 0 1-1V4a1 1 0 0 0-1-1H4a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1Z" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Pusat Laporan</span>
                </a>
                @endif
                @if ($can('settings.audit-trail.index'))
                <a href="{{ route('settings.audit-trail.index') }}" class="{{ $itemClass(request()->routeIs('settings.audit-trail.*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path d="M12 8v4l3 2M3.05 11a9 9 0 1 1 .5 4M3 4v5h5" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Audit Trail</span>
                </a>
                @endif
            </div>
        @endif

        {{-- MASTER DATA --}}
        @if ($canAny(['master.products.index', 'master.customers.index', 'master.suppliers.index', 'master.cabang.index', 'master.gudang.index', 'master.kategori.index', 'master.satuan.index', 'master.kendaraan.index', 'master.mata-uang.index', 'master.pajak.index']))
            <div class="space-y-0.5">
                <button type="button" data-nav-group="master-data" aria-expanded="true" aria-controls="nav-group-master-data"
                    class="w-full flex items-center justify-between gap-2 px-2.5 min-h-11 xl:min-h-9 rounded-lg text-[13px] font-semibold text-gray-700 hover:text-gray-900 hover:bg-gray-100 active:bg-gray-200 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#334155]">
                    <span>Master Data</span>
                    <svg class="w-4 h-4 shrink-0 text-gray-500 transition-transform motion-reduce:transition-none" data-nav-chevron viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                </button>
                <div id="nav-group-master-data" data-nav-items class="space-y-0.5">

                    @if ($can('master.products.index'))
                    <a href="{{ route('master.products.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/produk*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="m20.5 8.5-8.5-5-8.5 5 8.5 5 8.5-5Z" stroke-width="1.8" stroke-linecap="round"></path>
                            <path d="M3.5 8.5v7l8.5 5 8.5-5v-7" stroke-width="1.8" stroke-linecap="round"></path>
                        </svg>
                        <span>Produk</span>
                    </a>
                    @endif

                    @if ($can('master.customers.index'))
                    <a href="{{ route('master.customers.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/customer*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <circle cx="9" cy="8" r="3.5" stroke-width="1.8"></circle>
                            <path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M18 14a6 6 0 0 1 3.5 6" stroke-width="1.8"></path>
                        </svg>
                        <span>Customer</span>
                    </a>
                    @endif

                    @if ($can('master.suppliers.index'))
                    <a href="{{ route('master.suppliers.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/supplier*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" stroke-width="1.8"></path>
                            <circle cx="9" cy="7" r="4" stroke-width="1.8"></circle>
                            <path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75" stroke-width="1.8"></path>
                        </svg>
                        <span>Supplier</span>
                    </a>
                    @endif

                    @if ($can('master.cabang.index'))
                    <a href="{{ route('master.cabang.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/cabang*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path d="M3 21h18M3 7v14M21 7v14M6 7V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v3M9 11h2M13 11h2M9 15h2M13 15h2" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"></path>
                        </svg>
                        <span>Cabang</span>
                    </a>
                    @endif

                    @if ($can('master.gudang.index'))
                    <a href="{{ route('master.gudang.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/gudang*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path>
                        </svg>
                        <span>Gudang & Rak</span>
                    </a>
                    @endif

                    @if ($can('master.kategori.index'))
                    <a href="{{ route('master.kategori.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/kategori*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"></path>
                        </svg>
                        <span>Kategori</span>
                    </a>
                    @endif

                    @if ($can('master.satuan.index'))
                    <a href="{{ route('master.satuan.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/satuan*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"></path>
                        </svg>
                        <span>Satuan</span>
                    </a>
                    @endif

                    @if ($can('master.kendaraan.index'))
                    <a href="{{ route('master.kendaraan.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/kendaraan*') || request()->is('master/driver*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M8 7h8m-8 4h8m-8 4h4M5 3h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2z"></path>
                        </svg>
                        <span>Armada & Driver</span>
                    </a>
                    @endif

                    @if ($can('master.mata-uang.index'))
                    <a href="{{ route('master.mata-uang.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/mata-uang*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                        <span>Mata Uang & Kurs</span>
                    </a>
                    @endif

                    @if ($can('master.pajak.index'))
                    <a href="{{ route('master.pajak.index') ?? '#' }}" class="{{ $itemClass(request()->is('master/pajak*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 14l6-6m-5.5.5h.01m4.99 5h.01M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16l3.5-2 3.5 2 3.5-2 3.5 2z"></path>
                        </svg>
                        <span>Tarif Pajak</span>
                    </a>
                    @endif
                </div>
            </div>
        @endif

        {{-- PENGATURAN --}}
        @if ($canAny(['settings.users.index', 'settings.approval-rules.index']))
            <div class="space-y-0.5">
                <button type="button" data-nav-group="pengaturan" aria-expanded="true" aria-controls="nav-group-pengaturan"
                    class="w-full flex items-center justify-between gap-2 px-2.5 min-h-11 xl:min-h-9 rounded-lg text-[13px] font-semibold text-gray-700 hover:text-gray-900 hover:bg-gray-100 active:bg-gray-200 cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-[#334155]">
                    <span>Pengaturan</span>
                    <svg class="w-4 h-4 shrink-0 text-gray-500 transition-transform motion-reduce:transition-none" data-nav-chevron viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd"/></svg>
                </button>
                <div id="nav-group-pengaturan" data-nav-items class="space-y-0.5">

                @if ($can('settings.users.index'))
                <a href="{{ route('settings.users.index') ?? '#' }}" class="{{ $itemClass(request()->is('pengaturan/pengguna*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <circle cx="12" cy="12" r="3" stroke-width="1.8"></circle>
                        <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z" stroke-width="1.8"></path>
                    </svg>
                    <span>Pengguna</span>
                </a>
                @endif

                @if (\App\Support\Access::canManageRoles($user))
                <a href="{{ route('settings.roles.index') }}" class="{{ $itemClass(request()->is('pengaturan/peran*') || request()->is('pengaturan/pengguna/*/akses*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z"></path>
                    </svg>
                    <span>Peran &amp; Hak Akses</span>
                </a>
                <a href="{{ route('settings.work-hours.edit') }}" class="{{ $itemClass(request()->is('pengaturan/jam-kerja*')) }}">
                    <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <circle cx="12" cy="12" r="9" stroke-width="1.8"></circle>
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 7v5l3 2"></path>
                    </svg>
                    <span>Jam Kerja Sistem</span>
                </a>
                @endif

                    @if ($can('settings.approval-rules.index'))
                    <a href="{{ route('settings.approval-rules.index') }}" class="{{ $itemClass(request()->is('pengaturan/aturan-persetujuan*')) }}">
                        <svg class="w-4 h-4 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"></path>
                        </svg>
                        <span>Aturan Persetujuan</span>
                    </a>
                    @endif
                </div>
            </div>
        @endif

    </div>

    {{-- Footer Info --}}
    <div class="p-3 border-t border-[#eef0f2] text-xs text-gray-600 flex items-center justify-between gap-2">
        <span>&copy; {{ date('Y') }} PT. Daya Teknik Unggul</span>
        <span>v2.0</span>
    </div>
</aside>

{{-- Mobile Backdrop --}}
<div
    id="sidebarBackdrop"
    onclick="toggleSidebar()"
    class="fixed inset-0 z-30 bg-gray-900/40 backdrop-blur-xs hidden xl:hidden transition-opacity"
></div>

<script>
    (function () {
        const input = document.getElementById('menuSearch');
        const menu = document.getElementById('sidebarMenu');
        if (!input || !menu) return;

        const groups = Array.from(menu.children).filter(el => el.tagName === 'DIV');
        const items = [];

        // Grup menu bisa dilipat. Saat halaman dibuka hanya grup halaman aktif yang terbuka; membuka satu grup menutup
        // grup lain, jadi daftar tetap pendek tanpa perlu scroll. Tanpa JavaScript semua grup tetap terbuka.
        const toggles = Array.from(menu.querySelectorAll('[data-nav-group]'));
        const panelOf = btn => document.getElementById(btn.getAttribute('aria-controls'));
        const setOpen = (btn, open) => {
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            btn.querySelector('[data-nav-chevron]')?.classList.toggle('rotate-180', open);
            const panel = panelOf(btn);
            if (panel) panel.hidden = !open;
        };
        const activeLink = menu.querySelector('a.nav-active');
        if (activeLink) activeLink.setAttribute('aria-current', 'page');
        const activePanel = activeLink ? activeLink.closest('[data-nav-items]') : null;
        let openGroup = activePanel ? toggles.find(btn => panelOf(btn) === activePanel) || null : null;
        const applyAccordion = () => toggles.forEach(btn => setOpen(btn, btn === openGroup));
        applyAccordion();
        toggles.forEach(btn => btn.addEventListener('click', () => {
            openGroup = btn.getAttribute('aria-expanded') === 'true' ? null : btn;
            applyAccordion();
        }));

        groups.forEach(group => {
            const header = group.querySelector(':scope > [data-nav-group] span, :scope > p, :scope > div.text-xs');
            const section = header ? header.textContent.trim() : '';
            group.querySelectorAll('a[href]').forEach(link => {
                const label = link.textContent.replace(/\s+/g, ' ').trim();
                if (label) items.push({ kind: 'menu', label, url: link.href, section });
            });
        });
        let actions = [];
        try { actions = JSON.parse(document.getElementById('menuSearchActions')?.textContent || '[]').map(a => ({ kind: 'action', label: a.label, url: a.url, section: 'aksi' })); } catch (e) { actions = []; }

        // Riwayat halaman menu yang dibuka (per browser). Gagal baca/tulis (mode privat) cukup diabaikan.
        const RECENT_KEY = 'dt_recent_menu_v1';
        const readRecent = () => { try { return JSON.parse(localStorage.getItem(RECENT_KEY) || '[]'); } catch (e) { return []; } };
        if (activeLink) {
            const url = activeLink.href;
            const next = [url, ...readRecent().filter(u => u !== url)].slice(0, 5);
            try { localStorage.setItem(RECENT_KEY, JSON.stringify(next)); } catch (e) { /* abaikan */ }
        }

        // Saran antrean kerja dari server, dimuat sekali saat kolom pertama kali dibuka.
        let suggestions = null;
        const loadSuggestions = () => {
            if (suggestions !== null) return;
            suggestions = [];
            fetch(@json(route('dashboard.suggestions')), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then(r => r.ok ? r.json() : { items: [] })
                .then(d => { suggestions = (d.items || []).map(i => ({ kind: 'task', label: i.label, url: i.url, section: 'dari Beranda' })); if (!input.value.trim()) render(); })
                .catch(() => { suggestions = []; });
        };

        // Kata sehari-hari dan singkatan -> kata yang ada di nama menu
        const synonyms = {
            faktur: ['invoice'], piutang: ['piutang customer', 'terima pembayaran', 'invoice penjualan'], ar: ['piutang customer'], hutang: ['hutang', 'invoice pembelian', 'tagihan', 'bayar supplier'],
            utang: ['hutang', 'invoice pembelian', 'bayar supplier'], tagihan: ['invoice', 'tagihan'], so: ['pesanan penjualan'], po: ['pesanan pembelian', 'pesanan (po)'],
            or: ['permintaan'], do: ['perintah kirim'], sj: ['surat jalan'], gr: ['terima barang'], penerimaan: ['terima barang', 'terima pembayaran'],
            mutasi: ['pindah stok'], transfer: ['pindah stok'], opname: ['stock opname'], barang: ['produk', 'stok', 'barang'], item: ['produk'],
            masuk: ['terima barang'], user: ['pengguna'], role: ['peran'], akses: ['peran'], coa: ['bagan akun'], akun: ['bagan akun'],
            jurnal: ['jurnal', 'buku besar'], pajak: ['pajak', 'coretax'], coretax: ['faktur pajak'], quotation: ['penawaran'], retur: ['retur'],
            customer: ['customer'], pelanggan: ['customer'], vendor: ['supplier'], kurs: ['mata uang'], bom: ['resep produksi'], spk: ['perintah kerja'],
            kas: ['kas & bank'], bank: ['kas & bank'], approval: ['persetujuan'], kendaraan: ['armada'], sopir: ['driver'], cn: ['nota kredit'],
            bayar: ['bayar', 'pembayaran'], laba: ['laba', 'ringkasan bisnis'], rugi: ['laba rugi'], neraca: ['neraca'], stock: ['stok'],
        };
        const norm = t => t.toLowerCase().replace(/[^a-z0-9& ]+/g, ' ').replace(/\s+/g, ' ').trim();
        // Jarak edit (dengan tukar dua huruf berdampingan) untuk toleransi salah ketik: "invioce" tetap "invoice".
        const editDistance = (a, b) => {
            const d = Array.from({ length: a.length + 1 }, (_, i) => [i, ...Array(b.length).fill(0)]);
            for (let j = 1; j <= b.length; j++) d[0][j] = j;
            for (let i = 1; i <= a.length; i++) for (let j = 1; j <= b.length; j++) {
                d[i][j] = Math.min(d[i - 1][j] + 1, d[i][j - 1] + 1, d[i - 1][j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
                if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) d[i][j] = Math.min(d[i][j], d[i - 2][j - 2] + 1);
            }
            return d[a.length][b.length];
        };
        // Skor satu kata terhadap teks: 3 = awal kata, 2 = di tengah, 1 = salah ketik kecil, 0 = tidak cocok
        const wordScore = (text, word) => {
            const words = text.split(' ');
            if (words.some(w => w.startsWith(word))) return 3;
            if (word.length >= 3 && text.includes(word)) return 2;
            const allowed = word.length >= 7 ? 2 : (word.length >= 4 ? 1 : 0);
            if (allowed && words.some(w => editDistance(word, w.slice(0, word.length + 1)) <= allowed || editDistance(word, w) <= allowed)) return 1;
            return 0;
        };
        const scoreItem = (item, words) => {
            // Cocok di nama menu lebih kuat daripada cocok di nama grupnya ("stok" -> "Cek Stok" sebelum menu lain di Gudang & Stok)
            const label = norm(item.label);
            const section = item.kind === 'menu' ? norm(item.section) : '';
            let total = 0;
            for (const word of words) {
                let best = wordScore(label, word);
                for (const syn of synonyms[word] || []) if (label.includes(syn)) best = Math.max(best, 3);
                if (!best && section && (wordScore(section, word) >= 2 || (synonyms[word] || []).some(syn => section.includes(syn)))) best = 0.5;
                if (!best) return 0;
                total += best;
            }
            return total;
        };

        const panel = document.getElementById('menuSearchPanel');
        const list = document.getElementById('menuSearchList');
        let results = [];
        let active = -1;

        const escapeHtml = t => t.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        function render() {
            const words = norm(input.value).split(' ').filter(Boolean);
            document.getElementById('menuSearchHint')?.classList.toggle('lg:inline', !input.value);
            const sections = [];
            if (!words.length) {
                const recent = readRecent().map(u => items.find(i => i.url === u)).filter(Boolean).slice(0, 4);
                if (recent.length) sections.push(['Terakhir dibuka', recent]);
                const sug = (suggestions || []).slice(0, 4);
                const quick = actions.slice(0, sug.length ? 1 : 3);
                if (sug.length || quick.length) sections.push(['Saran untuk Anda', [...sug, ...quick]]);
            } else {
                const rank = arr => arr.map(i => [i, scoreItem(i, words)]).filter(x => x[1] > 0).sort((a, b) => b[1] - a[1]).map(x => x[0]);
                const menus = rank(items).slice(0, 6);
                const acts = rank([...actions, ...(suggestions || [])]).slice(0, 4);
                if (menus.length) sections.push(['Menu', menus]);
                if (acts.length) sections.push(['Aksi', acts]);
            }
            results = sections.flatMap(s => s[1]);
            active = results.length ? 0 : -1;
            let idx = 0;
            list.innerHTML = sections.map(([title, rows]) =>
                `<li role="presentation" class="px-3 pt-2 pb-1 text-xs font-semibold uppercase tracking-wide text-gray-600">${title}</li>` +
                rows.map(r => { const i = idx++; return `<li role="option" id="menuSearchOpt${i}" data-index="${i}" aria-selected="false" class="flex items-center justify-between gap-3 px-3 min-h-10 py-1.5 text-sm text-gray-900 cursor-pointer"><span class="min-w-0">${escapeHtml(r.label)}</span><span class="shrink-0 text-xs text-gray-600">${escapeHtml(r.kind === 'menu' ? r.section : (r.kind === 'action' ? 'aksi' : 'dari Beranda'))}</span></li>`; }).join('')
            ).join('') || (words.length ? '<li role="presentation" class="px-3 py-3 text-sm text-gray-700">Tidak ditemukan. Coba kata lain, mis. "invoice", "stok", "hutang".</li>' : '');
            setActive(active);
            open(list.innerHTML !== '');
        }
        function setActive(i) {
            list.querySelectorAll('[role=option]').forEach(el => {
                const on = Number(el.dataset.index) === i;
                el.setAttribute('aria-selected', on ? 'true' : 'false');
                el.classList.toggle('bg-[#f8fafc]', on);
                if (on) el.scrollIntoView({ block: 'nearest' });
            });
            active = i;
            if (i >= 0) input.setAttribute('aria-activedescendant', 'menuSearchOpt' + i); else input.removeAttribute('aria-activedescendant');
        }
        function open(show) {
            panel.hidden = !show;
            input.setAttribute('aria-expanded', show ? 'true' : 'false');
        }
        const go = i => { if (results[i]) window.location.href = results[i].url; };

        input.addEventListener('focus', () => { loadSuggestions(); render(); });
        input.addEventListener('input', render);
        input.addEventListener('blur', () => setTimeout(() => open(false), 150));
        list.addEventListener('mousedown', event => {
            const opt = event.target.closest('[role=option]');
            if (opt) { event.preventDefault(); go(Number(opt.dataset.index)); }
        });
        input.addEventListener('keydown', event => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (panel.hidden) render();
                if (!results.length) return;
                event.preventDefault();
                setActive((active + (event.key === 'ArrowDown' ? 1 : -1) + results.length) % results.length);
            } else if (event.key === 'Enter') {
                if (active >= 0) { event.preventDefault(); go(active); }
            } else if (event.key === 'Escape') {
                input.value = '';
                open(false);
                input.blur();
            }
        });
        document.addEventListener('keydown', event => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                const sidebar = document.getElementById('sidebar');
                if (sidebar && sidebar.classList.contains('-translate-x-full')) toggleSidebar();
                input.focus();
                input.select();
            }
        });
    })();

    function toggleSidebar() {
        const sidebar = document.getElementById('sidebar');
        const backdrop = document.getElementById('sidebarBackdrop');
        if (sidebar && backdrop) {
            const isHidden = sidebar.classList.contains('-translate-x-full');
            if (isHidden) {
                sidebar.classList.remove('-translate-x-full');
                backdrop.classList.remove('hidden');
            } else {
                sidebar.classList.add('-translate-x-full');
                backdrop.classList.add('hidden');
            }
        }
    }
</script>
