@extends('layouts.app')

@section('title', $saleOrder->so_number . ' – Detail Pesanan Penjualan')

@section('content')
<div class="max-w-[1080px] mx-auto w-full flex flex-col gap-5">
    <!-- Header Section -->
    <div class="flex flex-wrap justify-between items-end gap-3.5 pb-5 border-b border-gray-200">
        <div class="flex flex-col gap-1.5">
            <div class="flex items-center gap-2 text-xs sm:text-sm text-gray-500">
                <a href="{{ route('penjualan.so.index') }}" class="hover:text-emerald-700">Pesanan Penjualan</a>
                <span class="text-gray-300">/</span>
                <span class="font-bold text-gray-900">{{ $saleOrder->so_number }}</span>
            </div>

            @php
                $waitsCashier = in_array($saleOrder->status, \App\Models\SaleOrder::DELIVERABLE_STATUSES, true)
                    && $saleOrder->isCod()
                    && ! $saleOrder->isCashierApproved();
                $statusBadgeStyle = $waitsCashier
                    ? 'text-amber-800 bg-amber-50 border-amber-300'
                    : match($saleOrder->status) {
                        'request_approve' => 'text-amber-800 bg-amber-50 border-amber-300',
                        'approved', 'confirmed' => 'text-emerald-800 bg-emerald-50 border-emerald-300',
                        'partially_delivered' => 'text-blue-800 bg-blue-50 border-blue-300',
                        'received' => 'text-indigo-800 bg-indigo-50 border-indigo-300',
                        'completed' => 'text-emerald-900 bg-emerald-100 border-emerald-400',
                        'reject' => 'text-red-800 bg-red-50 border-red-300',
                        default => 'text-gray-700 bg-gray-100 border-gray-200',
                    };
            @endphp

            <div class="flex items-center gap-2.5 mt-1">
                <h1 class="text-xl font-semibold text-gray-900">{{ $saleOrder->so_number }}</h1>
                <span class="text-[11px] font-bold border rounded-md px-2.5 py-0.5 {{ $statusBadgeStyle }}">
                    {{ $waitsCashier ? 'Tunggu kasir (COD)' : ($statusText ?? \App\Models\SaleOrder::statusLabel($saleOrder->status)) }}
                </span>
            </div>

            <div class="text-xs sm:text-sm text-gray-500">
                <span class="font-semibold text-gray-700">{{ $saleOrder->customer?->name }}</span> <x-tipe2-badge :customer="$saleOrder->customer" />
                · {{ $saleOrder->tipe_pengiriman }}
                · {{ $saleOrder->order_date ? $saleOrder->order_date->translatedFormat('d F Y') : '-' }}
                · Cabang <span class="font-semibold text-gray-700">{{ $saleOrder->cabang?->nama ?? '-' }}</span>
                @if($saleOrder->quotation_id && $saleOrder->quotation)
                    · Penawaran <a href="{{ route('penjualan.quotations.show', $saleOrder->quotation_id) }}" class="font-semibold text-[#c2410c] hover:underline">{{ $saleOrder->quotation->quotation_number }}</a>
                @endif
            </div>
            <x-ui.created-at variant="line" class="mt-0.5" :model="$saleOrder" />
        </div>

        <div class="flex items-center gap-2">
            <a href="{{ route('pdf-stream', ['type' => 'sale-order', 'id' => $saleOrder->id]) }}" target="_blank" class="px-4 py-2 border border-gray-300 hover:bg-gray-50 text-gray-700 text-sm font-semibold rounded-xl inline-flex items-center gap-1.5 transition-colors">
                <svg class="w-4 h-4 text-gray-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                Cetak SO
            </a>
            <a href="{{ route('pdf-stream', ['type' => 'sale-order', 'id' => $saleOrder->id, 'inklusif' => 1]) }}" target="_blank" title="Harga sudah termasuk pajak, tanpa kolom DPP & PPN" class="px-4 py-2 border border-gray-300 hover:bg-gray-50 text-gray-700 text-sm font-semibold rounded-xl inline-flex items-center gap-1.5 transition-colors">
                <svg class="w-4 h-4 text-gray-500" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                Cetak Tanpa PPN
            </a>

            @if(in_array($saleOrder->status, ['reject', 'canceled'], true))
                @accessRoute('penjualan.so.create')
                <a href="{{ route('penjualan.so.create', ['copy_from' => $saleOrder->id]) }}" class="px-4 py-2 bg-[#c2410c] hover:bg-[#7c2d12] text-white text-sm font-semibold rounded-xl transition-colors">
                    Salin ke SO Baru
                </a>
                @endaccessRoute
            @endif

            @if(\App\Http\Controllers\Penjualan\SaleOrderController::completionBlockReason(auth()->user(), $saleOrder) === null)
                @accessRoute('penjualan.so.complete')
                <button type="button"
                        @click="$dispatch('open-modal-complete-so', { action: '{{ route('penjualan.so.complete', $saleOrder->id) }}', number: '{{ $saleOrder->so_number }}' })"
                        class="px-4 py-2 bg-[#c2410c] hover:bg-[#7c2d12] text-white text-sm font-semibold rounded-xl transition-colors">
                    Selesai
                </button>
                @endaccessRoute
            @endif

            @if($saleOrder->status === 'draft' && \App\Http\Controllers\Penjualan\SaleOrderController::canEditDraftSaleOrder(auth()->user(), $saleOrder))
                @accessRoute('penjualan.so.edit')
                <a href="{{ route('penjualan.so.edit', $saleOrder->id) }}" class="px-4 py-2 border border-gray-300 hover:bg-gray-50 text-gray-700 text-sm font-semibold rounded-xl transition-colors">
                    Ubah
                </a>
                @endaccessRoute
            @endif

            @if(in_array($saleOrder->status, ['draft', 'request_approve']))
                @can('reject', $saleOrder)
                @accessRoute('penjualan.so.reject')
                <button type="button" onclick="document.getElementById('rejectModal').classList.remove('hidden')" class="px-4 py-2 border border-red-200 hover:bg-red-50 text-red-700 text-sm font-semibold rounded-xl transition-colors cursor-pointer">
                    Tolak SO
                </button>
                @endaccessRoute
                @endcan
            @endif

            @php
                // Pembatalan SO (Ko Handy #4): Manager/Super Admin, hanya bila belum terminal dan tanpa DO aktif.
                $soHasActiveDo = $saleOrder->deliveryOrder()->whereNotIn('delivery_orders.status', ['closed', 'reject'])->exists();
                $canCancelSo = ! in_array($saleOrder->status, ['draft', 'request_approve', 'canceled', 'reject', 'closed'], true)
                    && \App\Http\Controllers\Penjualan\SaleOrderController::canCancelSaleOrder(auth()->user(), $saleOrder);
            @endphp
            @php
                $reviseBlock = $canCancelSo ? app(\App\Services\SaleOrderRevision::class)->blockReason($saleOrder) : 'n/a';
            @endphp
            @if($canCancelSo && $reviseBlock === null)
                @accessRoute('penjualan.so.revise')
                <button type="button" onclick="document.getElementById('reviseSoModal').classList.remove('hidden')" class="px-4 py-2 border border-amber-300 hover:bg-amber-50 text-amber-800 text-sm font-semibold rounded-xl transition-colors cursor-pointer">
                    Revisi SO
                </button>
                @endaccessRoute
            @endif
            @if($canCancelSo)
                @if($soHasActiveDo)
                    <span class="px-4 py-2 border border-gray-200 text-gray-400 text-sm font-semibold rounded-xl" title="Batalkan Perintah Kirim aktif lebih dulu">Batalkan SO (ada DO aktif)</span>
                @else
                    @accessRoute('penjualan.so.cancel')
                    <button type="button" onclick="document.getElementById('cancelSoModal').classList.remove('hidden')" class="px-4 py-2 border border-red-300 hover:bg-red-50 text-red-700 text-sm font-semibold rounded-xl transition-colors cursor-pointer">
                        Batalkan SO
                    </button>
                    @endaccessRoute
                @endif
            @endif
        </div>
    </div>

    <!-- Stepper Progres Pesanan (6 Langkah) -->
    <section class="bg-white border border-gray-200 rounded-2xl p-5 sm:p-6 flex flex-col gap-4 shadow-sm">
        <ol class="list-none m-0 p-0 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2 border-b border-gray-100 pb-4">
            @foreach($stepper as $stepKey => $step)
                @php
                    $borderColor = $step['done'] ? 'border-emerald-600' : ($step['active'] ? 'border-gray-900' : 'border-gray-200');
                    $textColor = $step['done'] ? 'text-emerald-900 font-bold' : ($step['active'] ? 'text-gray-900 font-bold' : 'text-gray-400');
                @endphp
                <li class="border-t-3 {{ $borderColor }} pt-2 flex flex-col">
                    <div class="text-xs sm:text-[13px] {{ $textColor }}">
                        {{ $step['done'] ? '✓ ' : '' }}{{ $step['title'] }}
                    </div>
                    <div class="text-[11px] text-gray-400 mt-0.5">
                        {{ $step['info'] }}
                    </div>
                </li>
            @endforeach
        </ol>

        <!-- Dynamic Action Banner ("Langkah Berikutnya") -->
        @if($nextStep)
            <div class="flex flex-wrap items-center justify-between gap-4 bg-emerald-50/80 border border-emerald-200 rounded-xl p-4 sm:p-5">
                <div class="flex-1 min-w-[280px]">
                    <div class="text-xs text-emerald-800 font-semibold">Langkah berikutnya</div>
                    <div class="text-base font-bold text-gray-900 mt-0.5">{{ $nextStep['title'] }}</div>
                    <div class="text-xs sm:text-sm text-gray-600 mt-0.5">{{ $nextStep['description'] }}</div>
                </div>

                @if(!empty($nextStep['is_approve']))
                    @if($canApprove)
                        @accessRoute('penjualan.so.approve')
                        <button type="button" onclick="document.getElementById('approveModal').classList.remove('hidden')" class="bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-sm px-5 py-2.5 rounded-xl min-h-[44px] shadow-sm transition-colors cursor-pointer">
                            Setujui SO
                        </button>
                        @endaccessRoute
                    @elseif($canCashierVerify)
                        @accessRoute('penjualan.so.cashier-verify')
                        <button type="button" onclick="document.getElementById('cashierVerifyModal').classList.remove('hidden')" class="bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-sm px-5 py-2.5 rounded-xl min-h-[44px] shadow-sm transition-colors cursor-pointer">
                            Verifikasi Kasir
                        </button>
                        @endaccessRoute
                    @else
                        <div class="text-xs font-semibold text-amber-800 bg-amber-100 border border-amber-300 rounded-lg px-3 py-2">
                            {{ $approveDenyReason ?? 'Menunggu persetujuan atasan' }}
                        </div>
                    @endif
                @elseif(!empty($nextStep['is_cashier_verify']))
                    @if($canCashierVerify)
                        @accessRoute('penjualan.so.cashier-verify')
                        <button type="button" onclick="document.getElementById('cashierVerifyModal').classList.remove('hidden')" class="bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-sm px-5 py-2.5 rounded-xl min-h-[44px] shadow-sm transition-colors cursor-pointer">
                            Verifikasi Kasir
                        </button>
                        @endaccessRoute
                    @else
                        <div class="text-xs font-semibold text-amber-800 bg-amber-100 border border-amber-300 rounded-lg px-3 py-2">Menunggu verifikasi kasir</div>
                    @endif
                @elseif(!empty($nextStep['action_url']))
                    <a href="{{ $nextStep['action_url'] }}" class="bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-sm px-5 py-2.5 rounded-xl min-h-[44px] inline-flex items-center shadow-sm transition-colors">
                        {{ $nextStep['action_label'] }}
                    </a>
                @endif
            </div>
        @endif
        @if($saleOrder->auto_approved_reason)
            <p class="mt-3 text-xs sm:text-sm text-emerald-900 bg-emerald-50 border border-emerald-200 rounded-xl px-4 py-2.5"><b>Disetujui otomatis oleh sistem.</b> {{ $saleOrder->auto_approved_reason }}</p>
        @endif
    </section>

    <!-- Grid Detail: Barang & Dokumen Terkait -->
    <div class="flex flex-wrap lg:flex-nowrap gap-5 items-start">
        <!-- Kolom Kiri: Rincian Barang -->
        <section class="w-full lg:flex-1 bg-white border border-gray-200 rounded-2xl p-5 sm:p-6 shadow-sm min-w-0">
            <h2 class="m-0 text-base font-bold text-gray-900 mb-3.5">Barang yang Dipesan</h2>

            <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr class="text-left text-gray-500 text-xs border-b border-gray-200">
                            <th class="pb-2.5 px-2 font-semibold">Produk</th>
                            <th class="pb-2.5 px-2 font-semibold text-right">Qty SO</th>
                            <th class="pb-2.5 px-2 font-semibold text-right">Sudah DO</th>
                            <th class="pb-2.5 px-2 font-semibold text-right">Sisa</th>
                            <th class="pb-2.5 px-2 font-semibold text-right">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($saleOrder->saleOrderItem as $item)
                            @php
                                $prog = $itemProgress[$item->id] ?? null;
                                // "Sudah DO" = qty yang sudah punya DO (terkirim + masih diproses), bukan hanya yang sudah dikirim.
                                $committed = $prog ? (float) $prog['delivered'] + (float) $prog['in_process'] : (float) $item->delivered_quantity;
                                $inProcess = $prog ? (float) $prog['in_process'] : 0.0;
                                $available = $prog ? (float) $prog['available'] : max(0, $item->quantity - $committed);
                            @endphp
                            <tr>
                                <td class="py-3 px-2 min-w-[11rem]">
                                    <div class="font-bold text-gray-900">{{ $item->product?->name }}</div>
                                    <div class="text-xs text-gray-500 mt-0.5">
                                        {{ $item->product?->sku }} · Rp {{ number_format($item->unit_price, 0, ',', '.') }} / {{ $item->product?->uom?->abbreviation ?? 'PCS' }}
                                        @if((float) $item->discount > 0) · Diskon {{ rtrim(rtrim(number_format((float) $item->discount, 2, ',', '.'), '0'), ',') }}% @endif
                                    </div>
                                </td>
                                <td class="py-3 px-2 text-right font-medium text-gray-800">
                                    {{ round($item->quantity) }}
                                </td>
                                <td class="py-3 px-2 text-right font-medium text-gray-800">
                                    {{ round($committed) }}@if($inProcess > 0)<span class="block text-[10px] font-normal text-amber-600">{{ round($inProcess) }} blm kirim</span>@endif
                                </td>
                                <td class="py-3 px-2 text-right font-bold {{ $available <= 0 ? 'text-emerald-700' : 'text-amber-700' }}">
                                    {{ round($available) }}{{ $available <= 0 ? ' ✓' : '' }}
                                </td>
                                <td class="py-3 px-2 text-right font-semibold text-gray-900">
                                    Rp {{ number_format($item->subtotal ?: ($item->quantity * $item->unit_price), 0, ',', '.') }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <!-- Total Ringkasan -->
            @php
                $taxLabel = ['none' => 'Non Pajak', 'eklusif' => 'PPN Eksklusif', 'eksklusif' => 'PPN Eksklusif', 'inklusif' => 'PPN Inklusif'];
                $soTaxType = strtolower((string) ($saleOrder->saleOrderItem->first()?->tipe_pajak ?? 'none'));
                $soHargaJual = 0.0; $soPpn = 0.0;
                foreach ($saleOrder->saleOrderItem as $taxItem) {
                    $amt = \App\Support\LineAmounts::calculate($taxItem->quantity, $taxItem->unit_price, $taxItem->discount, $taxItem->tax, $taxItem->tipe_pajak ?: 'none');
                    $soHargaJual += (float) $amt['dpp'];
                    $soPpn += (float) $amt['ppn'];
                }
            @endphp
            <div class="flex flex-col items-end gap-1.5 pt-4 border-t border-gray-100 text-sm mt-3">
                <div class="flex justify-between items-baseline gap-4 w-full sm:w-96 text-gray-600">
                    <span>Tipe pajak</span>
                    <span class="shrink-0 whitespace-nowrap tabular-nums font-semibold text-gray-900">{{ $taxLabel[$soTaxType] ?? ucfirst($soTaxType) }}</span>
                </div>
                @if($soPpn > 0)
                    <div class="flex justify-between items-baseline gap-4 w-full sm:w-96 text-gray-600">
                        <span>DPP Nilai Lain (11/12)</span>
                        <span class="shrink-0 whitespace-nowrap tabular-nums font-semibold text-gray-900">Rp {{ number_format($soHargaJual * 11 / 12, 0, ',', '.') }}</span>
                    </div>
                    <div class="flex justify-between items-baseline gap-4 w-full sm:w-96 text-gray-600">
                        <span>PPN (12% × DPP)</span>
                        <span class="shrink-0 whitespace-nowrap tabular-nums font-semibold text-gray-900">Rp {{ number_format($soPpn, 0, ',', '.') }}</span>
                    </div>
                @endif
                <div class="flex justify-between items-baseline gap-4 w-full sm:w-96 text-gray-600">
                    <span>Subtotal barang{{ $soPpn > 0 ? ' (termasuk PPN)' : '' }}</span>
                    <span class="shrink-0 whitespace-nowrap tabular-nums font-semibold text-gray-900">Rp {{ number_format($saleOrder->total_amount, 0, ',', '.') }}</span>
                </div>
                @if ((float) $saleOrder->shipping_cost > 0)
                    {{-- SO lama: ongkir dulu diisi di SO; kini ongkir diinput di Sales Invoice --}}
                    <div class="flex justify-between items-baseline gap-4 w-full sm:w-96 text-gray-600">
                        <span>Ongkos kirim (SO lama)</span>
                        <span class="shrink-0 whitespace-nowrap tabular-nums font-semibold text-gray-900">Rp {{ number_format($saleOrder->shipping_cost, 0, ',', '.') }}</span>
                    </div>
                @endif
                <div class="flex justify-between items-baseline gap-4 w-full sm:w-96 text-base font-extrabold text-gray-900 pt-2 border-t border-gray-200">
                    <span>Total</span>
                    <span class="shrink-0 whitespace-nowrap tabular-nums text-emerald-700">Rp {{ number_format($saleOrder->grandTotal(), 0, ',', '.') }}</span>
                </div>
            </div>
        </section>

        <!-- Kolom Kanan: Dokumen Terkait -->
        <aside class="w-full lg:w-[320px] shrink-0 flex flex-col gap-4">
            @if(($overrides ?? collect())->isNotEmpty())
                <section class="bg-amber-50 border border-amber-300 rounded-2xl p-5 flex flex-col gap-2.5 text-xs text-amber-950" aria-labelledby="so-bypass">
                    <h2 id="so-bypass" class="m-0 text-sm font-bold text-amber-950">Disetujui dengan pengecualian</h2>
                    @foreach($overrides as $ov)
                        <div class="{{ $loop->first ? '' : 'pt-2.5 border-t border-amber-200' }}">
                            <div class="font-semibold">{{ \App\Services\Reports\Center\OverrideReport::kindLabel($ov->context['kind'] ?? null) }}</div>
                            <div>oleh <span class="font-semibold">{{ $ov->user?->name ?? '(user dihapus)' }}</span>, {{ $ov->created_at?->translatedFormat('j M Y, H:i') }}</div>
                            <div class="mt-1 break-words">Alasan: {{ $ov->reason }}</div>
                        </div>
                    @endforeach
                    @accessRoute('laporan.bypass.index')
                        <a href="{{ route('laporan.bypass.index') }}" class="font-bold text-amber-900 underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-600/40 rounded">Lihat Laporan Bypass</a>
                    @endaccessRoute
                </section>
            @endif
            <!-- Card Dokumen Terkait -->
            <section class="bg-white border border-gray-200 rounded-2xl p-5 shadow-sm flex flex-col gap-3">
                <h2 class="m-0 text-base font-bold text-gray-900 border-b border-gray-100 pb-2.5">Dokumen Terkait</h2>

                <div class="flex flex-col gap-2.5">
                    @forelse($saleOrder->deliveryOrder as $do)
                        <div class="border border-gray-200 hover:border-emerald-600 rounded-xl p-3 bg-gray-50/50 transition-colors">
                            <div class="flex flex-wrap justify-between items-center gap-x-2 gap-y-1">
                                <a href="{{ route('penjualan.do.show', $do->id) }}" class="whitespace-nowrap font-bold text-sm text-gray-900 hover:text-emerald-700 transition">
                                    {{ $do->do_number }}
                                </a>
                                <span class="shrink-0 whitespace-nowrap text-[10px] font-bold px-1.5 py-0.5 rounded bg-blue-100 text-blue-800">
                                    {{ \App\Models\DeliveryOrder::statusLabel($do->status) }}
                                </span>
                            </div>
                            <div class="text-xs text-gray-500 mt-1">
                                Gudang: <span class="font-medium text-gray-700">{{ $do->warehouse?->name ?? '-' }}</span>
                            </div>

                            @if($do->suratJalan->isNotEmpty())
                                <div class="mt-2 pt-1.5 border-t border-gray-200 text-xs text-emerald-800 font-semibold flex items-center gap-1">
                                    <span>SJ: {{ $do->suratJalan->map(fn ($sj) => $sj->sj_number . ($sj->isCancelled() ? ' (dibatalkan)' : ''))->implode(', ') }}</span>
                                </div>
                            @endif
                        </div>
                    @empty
                        <div class="border border-dashed border-gray-300 rounded-xl p-4 text-center text-xs text-gray-400">
                            Belum ada DO.
                        </div>
                    @endforelse
                </div>
            </section>

            <!-- Card Informasi Customer & Ship-To -->
            <section class="bg-white border border-gray-200 rounded-2xl p-5 shadow-sm flex flex-col gap-2.5 text-xs text-gray-600">
                <h3 class="font-bold text-gray-900 text-sm border-b border-gray-100 pb-2">Pembeli & Pengiriman</h3>
                <div><span class="font-semibold text-gray-800">Pembeli:</span> {{ $saleOrder->customer?->name }}</div>
                <div><span class="font-semibold text-gray-800">Telepon:</span> {{ $saleOrder->customer?->telephone ?? ($saleOrder->customer?->phone ?? '-') }}</div>
                @if(filled($saleOrder->customer_po_number))
                    <div><span class="font-semibold text-gray-800">No. PO Customer:</span> {{ $saleOrder->customer_po_number }}</div>
                @endif
                <div><span class="font-semibold text-gray-800">Tipe Bayar:</span> {{ $saleOrder->customer?->tipe_pembayaran ?? 'Tunai' }} (Tempo: {{ $saleOrder->tempo_pembayaran }} hari)</div>
                <div class="pt-2 border-t border-gray-100 mt-1">
                    <span class="font-semibold text-gray-800 block text-[11px] text-gray-500 mb-1">Tujuan Kirim:</span>
                    @if(filled($saleOrder->shipping_recipient_name))
                        <div><span class="font-semibold text-gray-800">Proyek/Penerima:</span> {{ $saleOrder->shipping_recipient_name }}</div>
                    @endif
                    @if(filled($saleOrder->shipping_recipient_phone))
                        <div><span class="font-semibold text-gray-800">PIC Lapangan:</span> {{ $saleOrder->shipping_recipient_phone }}</div>
                    @endif
                    <div><span class="font-semibold text-gray-800">Alamat Kirim:</span> {{ $saleOrder->shippingAddress() ?? '-' }}</div>
                </div>
            </section>
        </aside>
    </div>
</div>

<!-- Modal Approve SO -->
@accessRoute('penjualan.so.approve')
@if($canCashierVerify)
<div id="cashierVerifyModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" role="dialog" aria-modal="true" aria-labelledby="cashierVerifyTitle">
    <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl flex flex-col gap-4">
        <h3 id="cashierVerifyTitle" class="text-lg font-bold text-gray-900 m-0">Verifikasi Kasir {{ $saleOrder->so_number }}</h3>
        <div class="text-sm text-gray-600 space-y-1">
            <p>Total SO <span class="font-bold text-gray-900">Rp {{ number_format($saleOrder->grandTotal(), 0, ',', '.') }}</span>, saldo titip customer <span class="font-bold text-gray-900">Rp {{ number_format((float) $titipBalance, 0, ',', '.') }}</span>.</p>
            <p>{{ config('sales.controls.cod_deposit_lock') ? 'Saldo titip dicadangkan untuk SO ini.' : 'Saldo titip tidak dikunci: pelunasan invoice tetap lewat Terima Pembayaran, metode Titipan.' }}{{ $saleOrder->status === 'request_approve' ? ' Setelah itu sistem mencoba approve otomatis.' : ' Setelah itu DO bisa dibuat.' }}</p>
            @if((float) $titipBalance + 0.005 < $saleOrder->grandTotal())
                <p role="alert" class="bg-amber-50 border border-amber-300 rounded-xl p-3 text-amber-900 text-xs">
                    Saldo titip kurang Rp {{ number_format($saleOrder->grandTotal() - (float) $titipBalance, 0, ',', '.') }}.
                    {{ $cashierOverride ? 'Isi alasan pengecualian, atau catat titip dana dulu di Terima Pembayaran.' : 'Catat titip dana customer dulu di Terima Pembayaran.' }}
                </p>
            @endif
        </div>
        <form method="POST" action="{{ route('penjualan.so.cashier-verify', $saleOrder->id) }}" class="flex flex-col gap-3">
            @csrf
            <div class="flex flex-col gap-1">
                <label for="cv_notes" class="text-xs font-semibold text-gray-700">Catatan kasir</label>
                <input id="cv_notes" type="text" name="notes" maxlength="255" class="border border-gray-300 rounded-xl px-3 py-2 text-sm">
            </div>
            @if($cashierOverride && (float) $titipBalance + 0.005 < $saleOrder->grandTotal())
                <div class="flex flex-col gap-1">
                    <label for="cv_override" class="text-xs font-semibold text-gray-700">Alasan pengecualian (min. 10 karakter)</label>
                    <textarea id="cv_override" name="override_reason" rows="2" maxlength="500" class="border border-gray-300 rounded-xl px-3 py-2 text-sm"></textarea>
                </div>
            @endif
            <div class="flex justify-end gap-2 mt-2">
                <button type="button" onclick="document.getElementById('cashierVerifyModal').classList.add('hidden')" class="px-4 py-2 border border-gray-300 rounded-xl text-sm font-semibold text-gray-700 hover:bg-gray-50 cursor-pointer">Batal</button>
                <button type="submit" class="px-4 py-2 bg-emerald-700 hover:bg-emerald-800 text-white rounded-xl text-sm font-bold shadow-sm cursor-pointer">Verifikasi</button>
            </div>
        </form>
    </div>
</div>
@endif

<div id="approveModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/40 backdrop-blur-xs p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl flex flex-col gap-4">
        <h3 class="text-lg font-bold text-gray-900 m-0">Setujui Sales Order {{ $saleOrder->so_number }}</h3>
        <p class="text-sm text-gray-600">
            Setelah disetujui, SO bisa dibuatkan DO.
        </p>

        <form method="POST" action="{{ route('penjualan.so.approve', $saleOrder->id) }}" class="flex flex-col gap-3">
            @csrf
            @if($saleOrder->isCod())
                <div class="bg-blue-50 border border-blue-200 rounded-xl p-3 text-xs text-blue-900">
                    <span class="font-bold">COD:</span> cek saldo titip customer.
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-xs font-semibold text-gray-700">Catatan Kasir / Pengecualian</label>
                    <input type="text" name="notes" placeholder="" class="border border-gray-300 rounded-xl px-3 py-2 text-sm">
                </div>
            @endif

            @if(!empty($creditBlock))
                <div role="alert" class="bg-amber-50 border border-amber-300 rounded-xl text-amber-950 divide-y divide-amber-200">
                    @if($od = $creditBlock['overdue'])
                        <div class="p-3 flex flex-col gap-2">
                            <p class="m-0 text-sm font-bold">Ada tagihan lewat jatuh tempo</p>
                            <dl class="m-0 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                                <dt class="text-amber-800">Tagihan</dt>
                                <dd class="m-0 font-semibold tabular-nums">{{ $od['count'] }}
                                    @if($od['legacy_count'] > 0)
                                        <span class="font-normal text-amber-800">({{ $od['legacy_count'] === $od['count'] ? 'semua' : $od['legacy_count'] }} dari sistem lama V1)</span>
                                    @endif
                                </dd>
                                <dt class="text-amber-800">Sisa</dt>
                                <dd class="m-0 font-semibold tabular-nums whitespace-nowrap">Rp {{ number_format($od['remaining'], 0, ',', '.') }}</dd>
                                <dt class="text-amber-800">Tertua</dt>
                                <dd class="m-0 min-w-0"><span class="font-semibold">lewat {{ $od['oldest_days'] }} hari</span><span class="block text-xs text-amber-800 break-all">{{ $od['oldest_number'] }}</span></dd>
                            </dl>
                            <p class="m-0 text-xs text-amber-800">Menaikkan limit tidak membuka blok ini. Catat pelunasannya di Penerimaan Customer{{ $od['legacy_count'] > 0 ? ', atau cocokkan dulu dengan V1' : '' }}.</p>
                        </div>
                    @endif
                    @if($creditBlock['limit'])
                        <div class="p-3 flex flex-col gap-1">
                            <p class="m-0 text-sm font-bold">Plafon kredit terlampaui</p>
                            <p class="m-0 text-sm">{{ $creditBlock['limit'] }}</p>
                        </div>
                    @endif
                    @if(! $creditBlock['overdue'] && ! $creditBlock['limit'])
                        <p class="m-0 p-3 text-sm">{{ $creditBlock['message'] }}</p>
                    @endif
                    @unless($creditBlock['may_override'])
                        <p class="m-0 p-3 text-sm">Hanya peran dengan wewenang "Bypass SO" yang bisa menyetujui SO ini, dengan alasan. Owner mengatur wewenang ini di Peran &amp; Hak Akses.</p>
                    @endunless
                </div>
                @if($creditBlock['may_override'])
                    <div class="flex flex-col gap-1">
                        <label for="credit_override_reason" class="text-sm font-semibold text-gray-800">Alasan tetap menyetujui</label>
                        <textarea id="credit_override_reason" name="credit_override_reason" rows="2" required minlength="10" maxlength="500"
                            placeholder="Mis. pelunasan V1 sedang dicocokkan akuntan"
                            class="border border-gray-300 rounded-xl px-3 py-2 text-sm focus:border-emerald-700 focus:ring-emerald-700"></textarea>
                        <p class="m-0 text-xs text-gray-500">Minimal 10 karakter. Alasan dan nama Anda tercatat di SO.</p>
                    </div>
                @endif
            @endif

            <div class="flex justify-end gap-2 mt-2">
                <button type="button" onclick="document.getElementById('approveModal').classList.add('hidden')" class="px-4 py-2 border border-gray-300 rounded-xl text-sm font-semibold text-gray-700 hover:bg-gray-50 cursor-pointer">
                    Batal
                </button>
                @if(empty($creditBlock) || $creditBlock['may_override'])
                <button type="submit" class="px-4 py-2 bg-emerald-700 hover:bg-emerald-800 text-white rounded-xl text-sm font-bold shadow-sm cursor-pointer">
                    Ya, Setujui SO
                </button>
                @endif
            </div>
        </form>
    </div>
</div>
@endaccessRoute

<!-- Modal Revisi SO -->
@accessRoute('penjualan.so.revise')
<div id="reviseSoModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/40 backdrop-blur-xs p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl flex flex-col gap-4">
        <h3 class="text-lg font-bold text-gray-900 m-0">Revisi {{ $saleOrder->so_number }}</h3>
        <p class="text-sm text-gray-600">
            SO ini dan Perintah Kirim-nya yang belum ber-Surat Jalan akan dibatalkan, reservasi stok dilepas.
            Setelah itu form SO baru terbuka dengan isi yang sama untuk diperbaiki dan diajukan approve lagi.
        </p>
        <form method="POST" action="{{ route('penjualan.so.revise', $saleOrder->id) }}" class="flex flex-col gap-3">
            @csrf
            <div class="flex flex-col gap-1">
                <label class="text-xs font-semibold text-gray-700">Alasan Revisi <span class="text-red-500">*</span></label>
                <textarea name="reason" rows="3" required minlength="5" placeholder="Salah tipe barang" class="border border-gray-300 rounded-xl p-3 text-sm focus:outline-none focus:border-amber-500"></textarea>
            </div>
            <div class="flex justify-end gap-2 mt-2">
                <button type="button" onclick="document.getElementById('reviseSoModal').classList.add('hidden')" class="px-4 py-2 border border-gray-300 rounded-xl text-sm font-semibold text-gray-700 hover:bg-gray-50 cursor-pointer">Batal</button>
                <button type="submit" class="px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white rounded-xl text-sm font-bold shadow-sm cursor-pointer">Ya, Revisi SO</button>
            </div>
        </form>
    </div>
</div>
@endaccessRoute

<!-- Modal Batalkan SO -->
@accessRoute('penjualan.so.cancel')
<div id="cancelSoModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/40 backdrop-blur-xs p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl flex flex-col gap-4">
        <h3 class="text-lg font-bold text-red-900 m-0">Batalkan Sales Order {{ $saleOrder->so_number }}</h3>
        <p class="text-sm text-gray-600">
            Reservasi stok dilepas dan saldo titip COD dikembalikan.
        </p>
        <form method="POST" action="{{ route('penjualan.so.cancel', $saleOrder->id) }}" class="flex flex-col gap-3">
            @csrf
            <div class="flex flex-col gap-1">
                <label class="text-xs font-semibold text-gray-700">Alasan Pembatalan <span class="text-red-500">*</span></label>
                <textarea name="reason" rows="3" required minlength="5" placeholder="Customer membatalkan pesanan" class="border border-gray-300 rounded-xl p-3 text-sm focus:outline-none focus:border-red-500"></textarea>
            </div>
            <div class="flex justify-end gap-2 mt-2">
                <button type="button" onclick="document.getElementById('cancelSoModal').classList.add('hidden')" class="px-4 py-2 border border-gray-300 rounded-xl text-sm font-semibold text-gray-700 hover:bg-gray-50 cursor-pointer">Batal</button>
                <button type="submit" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white rounded-xl text-sm font-bold shadow-sm cursor-pointer">Ya, Batalkan SO</button>
            </div>
        </form>
    </div>
</div>
@endaccessRoute

<!-- Modal Reject SO -->
@accessRoute('penjualan.so.reject')
<div id="rejectModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/40 backdrop-blur-xs p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl flex flex-col gap-4">
        <h3 class="text-lg font-bold text-red-900 m-0">Tolak Sales Order {{ $saleOrder->so_number }}</h3>
        <p class="text-sm text-gray-600">
            Alasan ini dikirim ke sales untuk revisi.
        </p>

        <form method="POST" action="{{ route('penjualan.so.reject', $saleOrder->id) }}" class="flex flex-col gap-3">
            @csrf
            <div class="flex flex-col gap-1">
                <label class="text-xs font-semibold text-gray-700">Alasan Penolakan <span class="text-red-500">*</span></label>
                <textarea name="reason" rows="3" required placeholder="Harga di bawah ketentuan cabang" class="border border-gray-300 rounded-xl p-3 text-sm focus:outline-none focus:border-red-500"></textarea>
            </div>

            <div class="flex justify-end gap-2 mt-2">
                <button type="button" onclick="document.getElementById('rejectModal').classList.add('hidden')" class="px-4 py-2 border border-gray-300 rounded-xl text-sm font-semibold text-gray-700 hover:bg-gray-50 cursor-pointer">
                    Batal
                </button>
                <button type="submit" class="px-4 py-2 bg-red-600 hover:bg-red-700 text-white rounded-xl text-sm font-bold shadow-sm cursor-pointer">
                    Tolak SO
                </button>
            </div>
        </form>
    </div>
</div>
@endaccessRoute
@accessRoute('penjualan.so.complete')
<x-confirmation-modal name="complete-so" title="Tandai Transaksi Selesai" variant="success" confirm-text="Ya, Selesai" cancel-text="Batal" method="POST">
    <p class="text-sm text-gray-600">
        Tandai transaksi <span class="font-bold font-mono text-gray-900" x-text="data.number"></span> <strong>SELESAI</strong>?
        Sisa barang yang belum dikirim tidak dilanjutkan. Tidak bisa dibatalkan.
    </p>
</x-confirmation-modal>
@endaccessRoute
@endsection
