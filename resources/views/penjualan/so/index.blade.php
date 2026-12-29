@extends('layouts.app')

@section('title', 'Pesanan Penjualan – ERP Duta Tunggal')

@section('content')
<div class="flex flex-col gap-5 max-w-[1180px] mx-auto w-full">
    <!-- Header Section -->
    <div class="flex flex-wrap justify-between items-end gap-3.5 pb-5 border-b border-gray-200">
        <div>
            <h1 class="text-xl font-semibold text-gray-900">Pesanan Penjualan</h1>
            <div class="text-sm text-gray-500 mt-1">Cabang {{ $cabangNama }}</div>
        </div>
        @accessRoute('penjualan.so.create')
        <a href="{{ route('penjualan.so.create') }}" class="bg-[#15803d] hover:bg-[#166534] text-white font-semibold text-xs sm:text-sm px-4 py-2.5 rounded-xl min-h-[44px] inline-flex items-center gap-2 shadow-sm transition active:scale-[0.98]">
            <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
            Buat SO
        </a>
        @endaccessRoute
    </div>

    <!-- Tab Filter Cepat -->
    <div role="tablist" aria-label="Filter cepat" class="flex flex-wrap gap-2 overflow-x-auto pb-1">
        @php
            $tabs = [
                'perlu_tindakan' => ['label' => 'Perlu tindakan', 'count' => $counts['perlu_tindakan'] ?? 0],
                'draft' => ['label' => 'Draft', 'count' => $counts['draft'] ?? 0],
                'menunggu_approve' => ['label' => 'Menunggu approve', 'count' => $counts['menunggu_approve'] ?? 0],
                'dalam_proses' => ['label' => 'Dalam proses', 'count' => $counts['dalam_proses'] ?? 0],
                'selesai' => ['label' => 'Selesai', 'count' => $counts['selesai'] ?? 0],
                'semua' => ['label' => 'Semua', 'count' => $counts['semua'] ?? 0],
            ];
        @endphp

        @foreach($tabs as $tabKey => $tab)
            @php $isSelected = ($activeTab === $tabKey); @endphp
            <a href="{{ route('penjualan.so.index', array_merge(request()->query(), ['tab' => $tabKey, 'page' => 1])) }}"
               class="text-xs sm:text-[13px] rounded-full px-3.5 py-2 whitespace-nowrap transition-all font-semibold flex items-center gap-1.5 {{ $isSelected ? 'bg-[#15803d] text-white border border-[#15803d] font-bold shadow-sm' : 'bg-white text-gray-700 border border-gray-200 hover:bg-gray-50' }}">
                <span>{{ $tab['label'] }}</span>
                @if($tab['count'] > 0)
                    <span>({{ formatNumber($tab['count']) }})</span>
                @endif
            </a>
        @endforeach
    </div>

    @if (! empty($searchAllTabs))
        <div class="text-xs text-gray-600 bg-sky-50 border border-sky-200 rounded-xl px-3 py-2">
            @if ($search !== '') Hasil "<strong>{{ $search }}</strong>" @else Hasil filter status @endif dari semua tab.
        </div>
    @endif

    <!-- Card Wrapper Tabel & Filter Bar -->
    <div class="bg-white border border-gray-100 rounded-2xl overflow-hidden shadow-sm">
        <!-- Filter Controls -->
        <form method="GET" action="{{ route('penjualan.so.index') }}" class="flex flex-wrap gap-2.5 items-center p-3.5 sm:p-4 border-b border-gray-100 bg-gray-50/50">
            <input type="hidden" name="tab" value="{{ $activeTab }}">

            <label class="flex-1 min-w-[240px] flex items-center gap-2 border border-gray-200 rounded-xl px-3 py-2 bg-white focus-within:border-[#15803d] focus-within:ring-1 focus-within:ring-[#15803d] transition-all">
                <svg class="w-4 h-4 text-gray-400 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input type="search" name="search" value="{{ $search }}" placeholder="No. SO, customer, produk" class="border-none outline-none text-sm w-full bg-transparent text-gray-800 placeholder-gray-400">
            </label>

            <!-- Filter Bulan / Tanggal -->
            <select name="date" onchange="this.form.submit()" class="text-xs sm:text-[13px] font-semibold border border-gray-200 rounded-xl px-3 py-2 bg-white text-gray-700 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] cursor-pointer">
                <option value="">Semua Periode</option>
                <option value="{{ now()->format('Y-m') }}" {{ request('date') === now()->format('Y-m') ? 'selected' : '' }}>Bulan Ini ({{ now()->translatedFormat('M Y') }})</option>
                <option value="{{ now()->subMonth()->format('Y-m') }}" {{ request('date') === now()->subMonth()->format('Y-m') ? 'selected' : '' }}>Bulan Lalu ({{ now()->subMonth()->translatedFormat('M Y') }})</option>
            </select>

            <!-- Filter Status (semua status, termasuk Ditolak & Dibatalkan) -->
            <select name="status" onchange="this.form.submit()" aria-label="Filter status SO" class="text-xs sm:text-[13px] font-semibold border border-gray-200 rounded-xl px-3 py-2 bg-white text-gray-700 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] cursor-pointer">
                <option value="">Semua Status</option>
                @foreach (\App\Models\SaleOrder::STATUS_LABELS as $statusKey => $statusText)
                    <option value="{{ $statusKey }}" {{ ($statusFilter ?? null) === $statusKey ? 'selected' : '' }}>{{ $statusText }}</option>
                @endforeach
            </select>

            <!-- Filter Sales -->
            <div class="min-w-[170px]">
                <x-searchable-select
                    name="sales"
                    :options="collect($salesUsers)->map(fn ($s) => ['id' => $s->id, 'label' => $s->name])->values()"
                    :value="(request('sales') && request('sales') !== 'semua') ? request('sales') : null"
                    placeholder="Sales: Semua"
                    :auto-submit="true"
                    size="sm"
                />
            </div>

            <button type="submit" class="hidden">Cari</button>
        </form>

        <!-- Desktop Table View -->
        <div class="hidden md:block overflow-x-auto">
            <table class="w-full border-collapse text-sm min-w-[860px]">
                <thead>
                    <tr class="text-left text-gray-500 text-[11px] font-semibold bg-gray-50/80 border-b border-gray-100">
                        <th class="py-2.5 px-4 font-semibold">No. SO</th>
                        <th class="py-2.5 px-3 font-semibold">Customer</th>
                        <th class="py-2.5 px-3 font-semibold text-right">Total</th>
                        <th class="py-2.5 px-3 font-semibold">Dibuat / Diedit</th>
                        <th class="py-2.5 px-3 font-semibold">Status</th>
                        <th class="py-2.5 px-3 font-semibold">Kirim</th>
                        <th class="py-2.5 px-4 font-semibold text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($saleOrders as $so)
                        @php
                            $prog = $progressSummary[$so->id] ?? ['ordered' => 0, 'delivered' => 0, 'available' => 0];
                            $ordered = (float) $prog['ordered'];
                            $delivered = (float) $prog['delivered'];
                            $available = (float) $prog['available'];
                            $pct = $ordered > 0 ? min(100, round(($ordered - $available) / $ordered * 100)) : 0;

                            // Tentukan status badge berstandar dot indicator
                            $statusConfig = match($so->status) {
                                'request_approve' => ['badge' => 'bg-amber-50 text-amber-700 border-amber-200', 'dot' => 'bg-amber-500', 'label' => 'Perlu Approval'],
                                'approved' => ['badge' => 'bg-emerald-50 text-[#15803d] border-[#15803d]/30', 'dot' => 'bg-[#15803d]', 'label' => 'Siap buat DO'],
                                'confirmed' => ['badge' => 'bg-emerald-50 text-[#15803d] border-[#15803d]/30', 'dot' => 'bg-[#15803d]', 'label' => 'Dikonfirmasi'],
                                'partially_delivered' => ['badge' => 'bg-blue-50 text-blue-700 border-blue-200', 'dot' => 'bg-blue-500', 'label' => 'Sebagian DO'],
                                'received' => ['badge' => 'bg-blue-50 text-blue-700 border-blue-200', 'dot' => 'bg-blue-500', 'label' => 'Diterima Customer'],
                                'completed' => ['badge' => 'bg-emerald-50 text-[#15803d] border-[#15803d]/30', 'dot' => 'bg-[#15803d]', 'label' => 'Selesai'],
                                'reject' => ['badge' => 'bg-rose-50 text-rose-700 border-rose-200', 'dot' => 'bg-rose-500', 'label' => 'Ditolak · Revisi'],
                                default => ['badge' => 'bg-gray-50 text-gray-700 border-gray-200', 'dot' => 'bg-gray-400', 'label' => ucfirst($so->status)],
                            };
                            // SO disetujui yang seluruh barangnya sudah ber-DO tidak lagi "Siap buat DO" (Ko Handy 20 Des 2026)
                            if ($so->status === 'approved' && $ordered > 0 && $available <= 0) {
                                $statusConfig['label'] = 'DO lengkap';
                            } elseif ($so->status === 'approved' && $ordered > 0 && $available < $ordered) {
                                $statusConfig['label'] = 'Sebagian DO';
                            }
                            // SO COD yang sudah disetujui tapi belum diverifikasi kasir: DO terkunci sampai kasir verifikasi.
                            $waitsCashier = in_array($so->status, \App\Models\SaleOrder::DELIVERABLE_STATUSES, true) && $so->isCod() && ! $so->isCashierApproved();
                            if ($waitsCashier) {
                                $statusConfig = ['badge' => 'bg-amber-50 text-amber-700 border-amber-200', 'dot' => 'bg-amber-500', 'label' => 'Tunggu kasir (COD)'];
                            }
                        @endphp
                        <tr class="hover:bg-gray-50/60 transition">
                            <td class="py-3 px-4">
                                <a href="{{ route('penjualan.so.show', $so->id) }}" class="font-bold font-mono text-gray-900 hover:text-[#15803d] transition-colors">
                                    {{ $so->so_number }}
                                </a>
                                <div class="text-xs text-gray-400 mt-0.5">
                                    <span class="font-mono">{{ $so->order_date ? $so->order_date->format('d M') : '-' }}</span> · {{ $so->createdBy->name ?? 'Sales' }}
                                </div>
                                @php $soDos = $so->deliveryOrder->whereNotIn('status', ['reject']); @endphp
                                @if ($soDos->isNotEmpty())
                                    {{-- Nomor DO terkait: SO yang sudah dibuatkan DO tetap mudah dicocokkan (Ko Handy 27 Nov 2026) --}}
                                    <div class="text-[11px] text-gray-500 mt-0.5 font-mono leading-snug">
                                        DO: {{ $soDos->take(2)->pluck('do_number')->implode(', ') }}@if ($soDos->count() > 2) <span class="font-sans">+{{ formatNumber($soDos->count() - 2) }} lagi</span>@endif
                                    </div>
                                @endif
                            </td>
                            <td class="py-3 px-3 font-medium text-gray-800">
                                {{ $so->customer?->name ?? '-' }} <x-tipe-harga-badge :customer="$so->customer" />
                            </td>
                            <td class="py-3 px-3 text-right font-semibold font-mono text-gray-900">
                                Rp {{ number_format($so->grandTotal(), 0, ',', '.') }}
                            </td>
                            <td class="py-3 px-3"><x-ui.created-at :model="$so" /></td>
                            <td class="py-3 px-3 whitespace-nowrap">
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold border {{ $statusConfig['badge'] }}">
                                    <span class="w-1.5 h-1.5 rounded-full {{ $statusConfig['dot'] }}"></span>
                                    {{ $statusConfig['label'] }}
                                </span>
                            </td>
                            <td class="py-3 px-3 text-xs text-gray-600 min-w-[110px]">
                                @if($ordered > 0)
                                    <div><span class="font-mono">{{ round($ordered - $available) }}/{{ round($ordered) }}</span> pcs</div>
                                    <div class="h-1.5 bg-gray-100 rounded-full mt-1 overflow-hidden w-24">
                                        <div class="h-full bg-[#15803d] rounded-full" style="width: {{ $pct }}%"></div>
                                    </div>
                                @else
                                    <span class="text-gray-400">–</span>
                                @endif
                            </td>
                            <td class="py-3 px-4 text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-1.5">
                                    @if($so->status === 'request_approve' && \App\Support\Access::allowsRoute('penjualan.so.approve', auth()->user()))
                                        <a href="{{ route('penjualan.so.show', $so->id) }}" class="text-xs font-bold px-3 py-1.5 bg-[#15803d] hover:bg-[#166534] text-white rounded-xl shadow-sm transition-colors">
                                            Approve
                                        </a>
                                    @elseif($so->status === 'draft')
                                        <a href="{{ \App\Http\Controllers\Penjualan\SaleOrderController::canEditDraftSaleOrder(auth()->user(), $so) ? route('penjualan.so.edit', $so->id) : route('penjualan.so.show', $so->id) }}" class="text-xs font-semibold px-3 py-1.5 bg-white border border-gray-200 text-gray-700 hover:bg-gray-50 rounded-xl shadow-sm transition-colors">
                                            Lanjutkan
                                        </a>
                                    @elseif($waitsCashier)
                                        <a href="{{ route('penjualan.so.show', $so->id) }}" class="text-xs font-bold px-3 py-1.5 bg-[#15803d] hover:bg-[#166534] text-white rounded-xl shadow-sm transition-colors">
                                            Verifikasi Kasir
                                        </a>
                                    @elseif(in_array($so->status, ['approved', 'confirmed', 'partially_delivered']) && $available > 0)
                                        @accessRoute('penjualan.do.create')
                                        <a href="{{ route('penjualan.do.create', ['so_id' => $so->id]) }}" class="text-xs font-bold px-3 py-1.5 bg-[#15803d] hover:bg-[#166534] text-white rounded-xl shadow-sm transition-colors">
                                            Buat DO
                                        </a>
                                        @endaccessRoute
                                    @elseif(isset($invoiceBySo[$so->id]))
                                        <a href="{{ route('penjualan.invoices.show', $invoiceBySo[$so->id]) }}" class="text-xs font-semibold px-3 py-1.5 bg-white border border-gray-200 text-gray-700 hover:bg-gray-50 rounded-xl shadow-sm transition-colors">
                                            Lihat Invoice
                                        </a>
                                    @elseif($so->status === 'received')
                                        <a href="{{ route('penjualan.invoices.index') }}" class="text-xs font-bold px-3 py-1.5 bg-[#15803d] hover:bg-[#166534] text-white rounded-xl shadow-sm transition-colors">
                                            Buat Invoice
                                        </a>
                                    @elseif($so->status === 'reject')
                                        <a href="{{ route('penjualan.so.show', $so->id) }}" class="text-xs font-semibold px-3 py-1.5 bg-white border border-red-200 text-red-700 hover:bg-red-50 rounded-xl shadow-sm transition-colors">
                                            Revisi
                                        </a>
                                    @else
                                        <a href="{{ route('penjualan.so.show', $so->id) }}" class="text-xs font-semibold px-3 py-1.5 bg-white border border-gray-200 text-gray-700 hover:bg-gray-50 rounded-xl shadow-sm transition-colors">
                                            Detail
                                        </a>
                                    @endif

                                    {{-- Tombol Selesai (Ko Handy 21 Nov): transaksi selesai saat sales menekannya --}}
                                    @if(\App\Http\Controllers\Penjualan\SaleOrderController::completionBlockReason(auth()->user(), $so) === null)
                                        @accessRoute('penjualan.so.complete')
                                        <button type="button"
                                                @click="$dispatch('open-modal-complete-so', { action: '{{ route('penjualan.so.complete', $so->id) }}', number: '{{ $so->so_number }}' })"
                                                class="text-xs font-bold px-3 py-1.5 bg-white border border-[#15803d] text-[#15803d] hover:bg-emerald-50 rounded-xl shadow-sm transition-colors">
                                            Selesai
                                        </button>
                                        @endaccessRoute
                                    @endif

                                    <!-- Dropdown Menu / PDF Link -->
                                    <a href="{{ route('pdf-stream', ['type' => 'sale-order', 'id' => $so->id]) }}" target="_blank" title="Cetak PDF SO" class="p-1.5 text-gray-500 hover:text-[#15803d] hover:bg-gray-100 rounded-xl transition-colors">
                                        <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="py-12 text-center text-gray-500">
                                <svg class="w-10 h-10 mx-auto text-gray-300 mb-2" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/></svg>
                                Tidak ada SO yang cocok. Coba ubah filter.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <!-- Mobile Card List View (B2_SO-List-HP.html) -->
        <div class="block md:hidden divide-y divide-gray-100">
            @forelse($saleOrders as $so)
                @php
                    $prog = $progressSummary[$so->id] ?? ['ordered' => 0, 'delivered' => 0, 'available' => 0];
                    $ordered = (float) $prog['ordered'];
                    $delivered = (float) $prog['delivered'];
                    $available = (float) $prog['available'];
                    $pct = $ordered > 0 ? min(100, round(($ordered - $available) / $ordered * 100)) : 0;

                    $statusConfigMob = match($so->status) {
                        'request_approve' => ['badge' => 'bg-amber-50 text-amber-700 border-amber-200', 'dot' => 'bg-amber-500', 'label' => 'Perlu atasan'],
                        'approved' => ['badge' => 'bg-emerald-50 text-[#15803d] border-[#15803d]/30', 'dot' => 'bg-[#15803d]', 'label' => 'Siap DO'],
                        'confirmed' => ['badge' => 'bg-emerald-50 text-[#15803d] border-[#15803d]/30', 'dot' => 'bg-[#15803d]', 'label' => 'Dikonfirmasi'],
                        'partially_delivered' => ['badge' => 'bg-blue-50 text-blue-700 border-blue-200', 'dot' => 'bg-blue-500', 'label' => 'Sebagian DO'],
                        'received' => ['badge' => 'bg-blue-50 text-blue-700 border-blue-200', 'dot' => 'bg-blue-500', 'label' => 'Diterima'],
                        'completed' => ['badge' => 'bg-emerald-50 text-[#15803d] border-[#15803d]/30', 'dot' => 'bg-[#15803d]', 'label' => 'Selesai'],
                        'reject' => ['badge' => 'bg-rose-50 text-rose-700 border-rose-200', 'dot' => 'bg-rose-500', 'label' => 'Ditolak'],
                        default => ['badge' => 'bg-gray-50 text-gray-700 border-gray-200', 'dot' => 'bg-gray-400', 'label' => ucfirst($so->status)],
                    };
                    if ($so->status === 'approved' && $ordered > 0 && $available <= 0) {
                        $statusConfigMob['label'] = 'DO lengkap';
                    } elseif ($so->status === 'approved' && $ordered > 0 && $available < $ordered) {
                        $statusConfigMob['label'] = 'Sebagian DO';
                    }
                @endphp
                <div class="p-4 hover:bg-gray-50/80 transition-colors">
                    <div class="flex justify-between items-center">
                        <div>
                            <a href="{{ route('penjualan.so.show', $so->id) }}" class="font-bold font-mono text-gray-900 text-base">
                                {{ $so->so_number }}
                            </a>
                            @php $soDosMob = $so->deliveryOrder->whereNotIn('status', ['reject']); @endphp
                            @if ($soDosMob->isNotEmpty())
                                <div class="text-[11px] text-gray-500 font-mono">DO: {{ $soDosMob->take(1)->pluck('do_number')->implode('') }}@if ($soDosMob->count() > 1) <span class="font-sans">+{{ formatNumber($soDosMob->count() - 1) }}</span>@endif</div>
                            @endif
                        </div>
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-semibold border {{ $statusConfigMob['badge'] }}">
                            <span class="w-1.5 h-1.5 rounded-full {{ $statusConfigMob['dot'] }}"></span>
                            {{ $statusConfigMob['label'] }}
                        </span>
                    </div>
                    <div class="text-xs text-gray-600 mt-1">
                        {{ $so->customer?->name ?? '-' }} <x-tipe-harga-badge :customer="$so->customer" />
                    </div>
                    <x-ui.created-at variant="line" class="mt-0.5" :model="$so" />

                    @if($ordered > 0)
                        <div class="text-xs text-gray-500 mt-2">
                            Terkirim <span class="font-mono">{{ round($ordered - $available) }}</span> dari <span class="font-mono">{{ round($ordered) }}</span> pcs
                        </div>
                        <div class="h-1.5 bg-gray-100 rounded-full mt-1 overflow-hidden">
                            <div class="h-full bg-[#15803d] rounded-full" style="width: {{ $pct }}%"></div>
                        </div>
                    @endif

                    <div class="flex justify-between items-center mt-3 pt-2 border-t border-gray-100">
                        <span class="text-sm font-extrabold font-mono text-gray-900">
                            Rp {{ number_format($so->grandTotal(), 0, ',', '.') }}
                        </span>
                        <a href="{{ route('penjualan.so.show', $so->id) }}" class="text-xs font-bold px-3 py-1.5 bg-[#15803d] hover:bg-[#166534] text-white rounded-xl shadow-sm transition-colors">
                            Lihat SO ›
                        </a>
                    </div>
                </div>
            @empty
                <div class="p-8 text-center text-gray-500">
                    Tidak ada SO yang cocok. Coba ubah filter.
                </div>
            @endforelse
        </div>

        <!-- Pagination Footer -->
        <div class="flex flex-wrap justify-between items-center gap-3 p-3.5 sm:p-4 border-t border-gray-100 text-xs sm:text-sm text-gray-500 bg-gray-50/50">
            <span>{{ formatNumber($counts[$activeTab] ?? $saleOrders->total()) }} SO {{ str_replace('_', ' ', $activeTab) }}</span>
            <div>
                {{ $saleOrders->links() }}
            </div>
        </div>
    </div>
</div>
@accessRoute('penjualan.so.complete')
<x-confirmation-modal name="complete-so" title="Tandai Transaksi Selesai" variant="success" confirm-text="Ya, Selesai" cancel-text="Batal" method="POST">
    <p class="text-sm text-gray-600">
        Tandai transaksi <span class="font-bold font-mono text-gray-900" x-text="data.number"></span> <strong>SELESAI</strong>?
        Sisa barang yang belum dikirim tidak dilanjutkan. Tidak bisa dibatalkan.
    </p>
</x-confirmation-modal>
@endaccessRoute
@endsection
