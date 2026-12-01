<div class="flex flex-col gap-6">

    <div class="flex flex-col gap-1 pb-4 border-b border-gray-200">
        <h1 class="text-xl font-semibold text-gray-900 m-0">Halo, {{ $user->name }}</h1>
        <p class="text-sm text-gray-600 m-0">{{ $todayDateFormatted }}</p>
    </div>

    {{-- Section: Perlu Anda Kerjakan --}}
    <x-ui.card :title="'Perlu dikerjakan (' . $tugasAktif . ')'">

        <div class="divide-y divide-[#eef0f2]">

            {{-- 1. SO Menunggu Approve --}}
            <div class="py-3.5 flex flex-wrap items-center justify-between gap-4">
                <div class="flex items-center gap-4">
                    <span class="text-2xl font-extrabold w-10 text-[#15803d]">
                        {{ $soMenungguApprove }}
                    </span>
                    <div>
                        <div class="text-sm font-bold text-gray-900">SO menunggu approve</div>
                    </div>
                </div>
                <div>
                    <x-ui.button variant="primary" size="sm" :href="route('penjualan.so.index') ?? '#'">
                        Periksa
                    </x-ui.button>
                </div>
            </div>

            {{-- 2. SO Melewati Limit / Perlu Atasan --}}
            @if ($soPerluAtasan > 0)
                <div class="py-3.5 flex flex-wrap items-center justify-between gap-4 bg-[#fffbeb]/40 -mx-5 px-5 md:-mx-6 md:px-6">
                    <div class="flex items-center gap-4">
                        <span class="text-2xl font-extrabold w-10 text-[#b45309]">
                            {{ $soPerluAtasan }}
                        </span>
                        <div>
                            <div class="text-sm font-bold text-gray-900">SO melewati limit kredit / diskon khusus</div>
                            <div class="text-xs text-gray-600 mt-0.5">Butuh approval Sales Manager atau Owner sebelum DO.</div>
                        </div>
                    </div>
                    <div>
                        <x-ui.button variant="outline" size="sm" :href="route('penjualan.so.index') ?? '#'">
                            Lihat
                        </x-ui.button>
                    </div>
                </div>
            @endif

            {{-- 3. DO Gudang Menunggu Diproses --}}
            <div class="py-3.5 flex flex-wrap items-center justify-between gap-4">
                <div class="flex items-center gap-4">
                    <span class="text-2xl font-extrabold w-10 text-[#15803d]">
                        {{ $doMenungguGudang }}
                    </span>
                    <div>
                        <div class="text-sm font-bold text-gray-900">DO menunggu gudang</div>
                    </div>
                </div>
                <div>
                    <x-ui.button variant="outline" size="sm" :href="route('penjualan.do.index') ?? '#'">
                        Proses
                    </x-ui.button>
                </div>
            </div>

            {{-- 4. Surat Jalan Siap Ditagih --}}
            <div class="py-3.5 flex flex-wrap items-center justify-between gap-4">
                <div class="flex items-center gap-4">
                    <span class="text-2xl font-extrabold w-10 text-[#15803d]">
                        {{ $sjSiapDitagih }}
                    </span>
                    <div>
                        <div class="text-sm font-bold text-gray-900">Surat Jalan siap ditagih</div>
                    </div>
                </div>
                <div>
                    <x-ui.button variant="primary" size="sm" :href="route('penjualan.sj.index') ?? '#'">
                        Buat Invoice
                    </x-ui.button>
                </div>
            </div>

        </div>
    </x-ui.card>

    {{-- Section: Ringkasan Selesai Hari Ini --}}
    <x-ui.card title="Selesai hari ini">

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 md:gap-4">
            <x-ui.stat-box
                label="SO diapprove"
                :value="$soApprovedHariIni"
                variant="dashed"
            />
            <x-ui.stat-box
                label="Pembayaran dicatat"
                :value="$pembayaranHariIni"
                variant="dashed"
            />
            <x-ui.stat-box
                label="Invoice terbit"
                :value="$invoiceHariIni"
                variant="dashed"
            />
        </div>
    </x-ui.card>

    {{-- Section: Dokumen Pesanan Penjualan Terkini --}}
    @if ($previewOrders->count() > 0)
        <x-ui.card title="SO terbaru">
            <x-slot:headerAction>
                <x-ui.button variant="ghost" size="xs" :href="route('penjualan.so.index') ?? '#'">
                    Lihat semua
                </x-ui.button>
            </x-slot:headerAction>

            <div class="overflow-x-auto -mx-5 -mb-5 md:-mx-6 md:-mb-6">
                <table class="w-full border-collapse text-left text-sm">
                    <thead>
                        <tr class="text-xs font-semibold text-gray-500 bg-gray-50/70 border-y border-gray-200">
                            <th class="py-2.5 px-5">No. SO</th>
                            <th class="py-2.5 px-3">Customer</th>
                            <th class="py-2.5 px-3 text-right">Total</th>
                            <th class="py-2.5 px-3">Status</th>
                            <th class="py-2.5 px-5 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($previewOrders as $so)
                            <tr class="hover:bg-gray-50/60 transition">
                                <td class="py-3 px-5">
                                    <div class="font-bold text-gray-900">{{ $so->so_number }}</div>
                                    <div class="text-xs text-gray-400">
                                        {{ $so->order_date ? \Carbon\Carbon::parse($so->order_date)->format('d M') : '-' }} · {{ $so->createdBy?->name ?? 'Sales' }}
                                    </div>
                                </td>
                                <td class="py-3 px-3">
                                    <div class="font-semibold text-gray-800">{{ $so->customer?->name ?? '-' }}</div>
                                </td>
                                <td class="py-3 px-3 text-right font-bold text-gray-900">
                                    Rp{{ number_format($so->total_amount ?? 0, 0, ',', '.') }}
                                </td>
                                <td class="py-3 px-3">
                                    @php
                                        $badgeVariant = match ($so->status) {
                                            'request_approve' => 'warning',
                                            'approved' => 'success',
                                            'confirmed', 'partially_delivered' => 'info',
                                            'reject', 'canceled' => 'danger',
                                            default => 'neutral',
                                        };
                                        $badgeLabel = \App\Models\SaleOrder::STATUS_LABELS[$so->status] ?? ucfirst($so->status);
                                    @endphp
                                    <x-ui.badge :variant="$badgeVariant">
                                        {{ $badgeLabel }}
                                    </x-ui.badge>
                                </td>
                                <td class="py-3 px-5 text-right">
                                    <x-ui.button variant="outline" size="xs" :href="route('penjualan.so.index') ?? '#'">
                                        Detail
                                    </x-ui.button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ui.card>
    @endif

</div>
