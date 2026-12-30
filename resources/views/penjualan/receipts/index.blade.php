@extends('layouts.app', ['title' => 'Terima Pembayaran Customer'])

@section('content')
<div class="space-y-6">

    {{-- Breadcrumbs & Header --}}
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <nav class="flex items-center gap-1.5 text-xs text-gray-400 mb-1">
                <span>Penjualan</span>
                <span class="text-gray-300">/</span>
                <span class="text-gray-700 font-semibold">Terima Pembayaran</span>
            </nav>
            <h1 class="text-xl font-semibold text-gray-900">Terima Pembayaran Customer</h1>
        </div>

        <div>
            @accessRoute('penjualan.receipts.create')
            <a
                href="{{ route('penjualan.receipts.create') }}"
                class="inline-flex items-center gap-2 bg-[#be123c] hover:bg-[#9f1239] text-white px-4 py-2.5 rounded-xl font-semibold text-xs sm:text-sm shadow-sm transition active:scale-[0.98]"
            >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path d="M12 4v16m8-8H4" stroke-width="2.2" stroke-linecap="round"></path>
                </svg>
                <span>Catat Penerimaan Baru</span>
            </a>
            @endaccessRoute
        </div>
    </div>


    {{-- KPI Cards Summary --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white border border-gray-100 rounded-2xl p-4 shadow-sm">
            <span class="text-[11px] font-bold text-gray-400 block">Total Penerimaan</span>
            <div class="text-xl font-black text-gray-900 mt-1">
                Rp {{ number_format($totalReceived, 0, ',', '.') }}
            </div>
            <span class="text-[11px] text-gray-500 mt-0.5 block">Semua periode</span>
        </div>

        <div class="bg-white border border-gray-100 rounded-2xl p-4 shadow-sm">
            <span class="text-[11px] font-bold text-gray-400 block">Penerimaan Bulan Ini</span>
            <div class="text-xl font-black text-[#be123c] mt-1">
                Rp {{ number_format($thisMonthReceived, 0, ',', '.') }}
            </div>
            <span class="text-[11px] text-gray-500 mt-0.5 block">Periode {{ now()->isoFormat('MMMM Y') }}</span>
        </div>

        <div class="bg-white border border-gray-100 rounded-2xl p-4 shadow-sm">
            <span class="text-[11px] font-bold text-gray-400 block">Piutang Tertagih (AR)</span>
            <div class="text-xl font-black text-blue-900 mt-1">
                Rp {{ number_format($totalArPaid, 0, ',', '.') }}
            </div>
            <span class="text-[11px] text-gray-500 mt-0.5 block">AR terbayar</span>
        </div>

        <div class="bg-white border border-gray-100 rounded-2xl p-4 shadow-sm">
            <span class="text-[11px] font-bold text-gray-400 block">Sisa Piutang Berjalan</span>
            <div class="text-xl font-black text-amber-900 mt-1">
                Rp {{ number_format($totalArRemaining, 0, ',', '.') }}
            </div>
            <span class="text-[11px] text-gray-500 mt-0.5 block">Menunggu pembayaran</span>
        </div>
    </div>

    {{-- Filter Status Tabs --}}
    <div class="flex items-center gap-2 overflow-x-auto pb-1 scrollbar-none text-xs font-semibold">
        @php
            $tabClass = function(bool $active) {
                return $active
                    ? 'px-3.5 py-1.5 rounded-full bg-[#be123c] text-white flex items-center gap-2 shadow-sm'
                    : 'px-3.5 py-1.5 rounded-full bg-white border border-gray-200 text-gray-600 hover:bg-gray-50 flex items-center gap-2 transition';
            };
        @endphp

        <a href="{{ route('penjualan.receipts.index', ['tab' => 'semua', 'q' => $search, 'cabang_id' => $cabangId, 'payment_method' => $paymentMethod]) }}"
           class="{{ $tabClass($tab === 'semua') }}">
            <span>Semua</span>
            <span>({{ formatNumber($counts['semua']) }})</span>
        </a>

        <a href="{{ route('penjualan.receipts.index', ['tab' => 'paid', 'q' => $search, 'cabang_id' => $cabangId, 'payment_method' => $paymentMethod]) }}"
           class="{{ $tabClass($tab === 'paid') }}">
            <span>Lunas Penuh</span>
            <span>({{ formatNumber($counts['paid']) }})</span>
        </a>

        <a href="{{ route('penjualan.receipts.index', ['tab' => 'partial', 'q' => $search, 'cabang_id' => $cabangId, 'payment_method' => $paymentMethod]) }}"
           class="{{ $tabClass($tab === 'partial') }}">
            <span>Sebagian (Partial)</span>
            <span>({{ formatNumber($counts['partial']) }})</span>
        </a>

        <a href="{{ route('penjualan.receipts.index', ['tab' => 'draft', 'q' => $search, 'cabang_id' => $cabangId, 'payment_method' => $paymentMethod]) }}"
           class="{{ $tabClass($tab === 'draft') }}">
            <span>Draft</span>
            <span>({{ formatNumber($counts['draft']) }})</span>
        </a>

        <a href="{{ route('penjualan.receipts.index', ['tab' => 'cancelled', 'q' => $search, 'cabang_id' => $cabangId, 'payment_method' => $paymentMethod]) }}"
           class="{{ $tabClass($tab === 'cancelled') }}">
            <span>Dibatalkan</span>
            <span>({{ formatNumber($counts['cancelled']) }})</span>
        </a>

        <a href="{{ route('penjualan.receipts.index', ['tab' => 'titip', 'q' => $search, 'cabang_id' => $cabangId]) }}"
           class="{{ $tabClass($tab === 'titip') }}">
            <span>Titip Dana</span>
            <span>({{ formatNumber($counts['titip'] ?? 0) }})</span>
        </a>
    </div>

    {{-- Filter Bar --}}
    <div class="bg-white border border-gray-100 rounded-2xl p-3 shadow-sm">
        <form method="GET" action="{{ route('penjualan.receipts.index') }}" class="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
            <input type="hidden" name="tab" value="{{ $tab }}">

            <div class="flex-1 relative">
                <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-gray-400">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <circle cx="11" cy="11" r="8" stroke-width="2"></circle>
                        <path d="M21 21l-4.35-4.35" stroke-width="2" stroke-linecap="round"></path>
                    </svg>
                </div>
                <input
                    type="text"
                    name="q"
                    value="{{ $search }}"
                    placeholder="No. kwitansi, customer, invoice"
                    class="w-full pl-9 pr-3 py-2 text-xs border border-gray-300 rounded-xl focus:ring-2 focus:ring-[#be123c] focus:border-[#be123c]"
                >
            </div>

            <div class="w-full sm:w-48">
                <x-searchable-select name="cabang_id" :options="collect($cabangs)->map(fn ($c) => ['id' => $c->id, 'label' => $c->nama])->values()" :value="$cabangId" placeholder="Semua Cabang" size="sm" :auto-submit="true" />
            </div>

            @if ($tab === 'titip')
            <div class="w-full sm:w-52">
                <select name="sisa" onchange="this.form.submit()" class="w-full py-2 px-3 text-xs border border-gray-300 rounded-xl focus:ring-2 focus:ring-[#be123c]">
                    <option value="">Semua titip dana</option>
                    <option value="ada" {{ $sisa === 'ada' ? 'selected' : '' }}>Masih ada sisa (belum terpakai)</option>
                    <option value="habis" {{ $sisa === 'habis' ? 'selected' : '' }}>Sudah terpakai habis / batal</option>
                </select>
            </div>
            @else
            <div class="w-full sm:w-44">
                <select name="payment_method" class="w-full py-2 px-3 text-xs border border-gray-300 rounded-xl focus:ring-2 focus:ring-[#be123c]">
                    <option value="">Semua Metode</option>
                    <option value="Cash" {{ $paymentMethod === 'Cash' ? 'selected' : '' }}>Tunai (Cash)</option>
                    <option value="Transfer" {{ $paymentMethod === 'Transfer' ? 'selected' : '' }}>Transfer Bank</option>
                    <option value="Giro" {{ $paymentMethod === 'Giro' ? 'selected' : '' }}>Giro</option>
                    <option value="Cheque" {{ $paymentMethod === 'Cheque' ? 'selected' : '' }}>Cek</option>
                    <option value="Deposit" {{ $paymentMethod === 'Deposit' ? 'selected' : '' }}>Deposit Pelanggan</option>
                </select>
            </div>
            @endif

            <div class="flex items-center gap-2">
                <button type="submit" class="px-4 py-2 bg-gray-900 hover:bg-black text-white text-xs font-bold rounded-xl transition">
                    Filter
                </button>
                @if ($tab === 'titip')
                    @include('partials.excel-button', ['route' => 'penjualan.receipts.titip.excel'])
                @endif
                @if($search || $cabangId || $paymentMethod || $tab !== 'semua')
                    <a href="{{ route('penjualan.receipts.index') }}" class="px-3 py-2 text-gray-500 hover:text-gray-800 text-xs font-medium">
                        Reset
                    </a>
                @endif
            </div>
        </form>
    </div>

    @if ($tab === 'titip')
    {{-- Titip Dana customer (deposit): uang titipan sebelum ada invoice / kelebihan bayar --}}
    @php
        $depositCancellation = app(\App\Services\DepositCancellation::class);
        $depositRefundService = app(\App\Services\DepositRefundService::class);
        $isDepositApprover = \App\Services\DepositCancellation::isApprover(auth()->user());
        $refundAccountsJson = collect($refundAccountsByMethod ?? [])->map(function ($opts) {
            return collect($opts)->map(fn ($label, $id) => ['id' => (string) $id, 'label' => $label])->values()->all();
        })->all();
    @endphp
    <p class="text-xs text-gray-600">Total sisa titip dana belum terpakai (sesuai filter): <span class="font-bold text-[#be123c]">{{ \App\Helpers\MoneyHelper::rupiah($depositRemainingTotal ?? 0) }}</span></p>
    <div x-data="{
            cancelDep: null,
            refundDep: null,
            refundApprove: null,
            refundSubmitting: false,
            refundAccounts: @js($refundAccountsJson),
            refundMethod: 'Transfer',
            refundCoaId: '',
            refundAmount: '',
            refundDate: '{{ now()->toDateString() }}',
            openRefund(data) {
                this.refundDep = data;
                this.refundMethod = 'Transfer';
                this.refundAmount = data.maxAmount;
                this.refundDate = data.defaultDate;
                this.refundSubmitting = false;
                const opts = this.refundAccounts['Transfer'] || [];
                this.refundCoaId = opts.length === 1 ? opts[0].id : '';
            },
            switchRefundMethod(m) {
                this.refundMethod = m;
                const opts = this.refundAccounts[m] || [];
                this.refundCoaId = opts.length === 1 ? opts[0].id : '';
            }
        }"
         class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-gray-50/80 border-b border-gray-100 text-gray-500 font-semibold text-[11px]">
                    <tr>
                        <th class="py-3 px-2.5">No. Titip</th>
                        <th class="py-3 px-2">Tanggal</th>
                        <th class="py-3 px-2">Customer</th>
                        <th class="py-3 px-2">Metode &amp; Akun</th>
                        <th class="py-3 px-2 text-right">Nominal</th>
                        <th class="py-3 px-2 text-right">Sisa Saldo</th>
                        <th class="py-3 px-2">Dicatat</th>
                        <th class="py-3 px-2.5 text-right w-56">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse ($deposits as $dep)
                        @php
                            $depReceived = $dep->receivedDate();
                            $depReceivedStr = $depReceived ? \Carbon\Carbon::parse($depReceived)->toDateString() : now()->toDateString();
                            $depMaxRefund = $dep->status === 'active' ? $depositRefundService->maxRefundable($dep) : 0.0;
                            $approvedRefunds = $dep->refunds->where('status', \App\Models\DepositRefund::STATUS_APPROVED);
                            $pendingRefunds = $dep->refunds->where('status', \App\Models\DepositRefund::STATUS_PENDING);
                            $rejectedRefunds = $dep->refunds->where('status', \App\Models\DepositRefund::STATUS_REJECTED);
                        @endphp
                        <tr class="hover:bg-gray-50/60 align-top">
                            <td class="py-3 px-2.5 font-bold text-gray-900 whitespace-nowrap">{{ $dep->deposit_number }}</td>
                            <td class="py-3 px-2 text-gray-700 whitespace-nowrap">{{ $depReceived ? \Carbon\Carbon::parse($depReceived)->format('d/m/Y') : '-' }}</td>
                            <td class="py-3 px-2 text-gray-900">{{ $dep->fromModel?->name ?? '-' }}</td>
                            <td class="py-3 px-2 text-gray-700 max-w-44">
                                <div class="truncate" title="{{ $dep->payment_method ?: 'Titip Dana' }}{{ $dep->payment_reference ? ' · ' . $dep->payment_reference : '' }}">{{ $dep->payment_method ?: 'Titip Dana' }}{{ $dep->payment_reference ? ' · ' . $dep->payment_reference : '' }}</div>
                                <div class="text-[11px] text-gray-500">{{ $dep->paymentCoa?->code ? $dep->paymentCoa->code . ' ' . $dep->paymentCoa->name : '' }}</div>
                            </td>
                            <td class="py-3 px-2 text-right font-semibold text-gray-900 whitespace-nowrap">{{ \App\Helpers\MoneyHelper::rupiah($dep->amount) }}</td>
                            <td class="py-3 px-2 text-right whitespace-nowrap {{ (float) $dep->remaining_amount > 0 ? 'text-[#be123c] font-semibold' : 'text-gray-500' }}">
                                {{ \App\Helpers\MoneyHelper::rupiah($dep->remaining_amount) }}
                                @if ((float) $dep->used_amount > 0 && ! $dep->cancelled_at)
                                    <div class="text-[10px] text-gray-500 font-normal whitespace-normal">Terpakai/refund:<br>{{ \App\Helpers\MoneyHelper::rupiah($dep->used_amount) }}</div>
                                @endif
                            </td>
                            <td class="py-3 px-2 text-xs leading-snug max-w-44"><x-ui.created-at :model="$dep" /></td>
                            <td class="py-3 px-2.5 text-right space-y-1.5">
                                @if ($dep->sourceReceipt)
                                    <a href="{{ route('penjualan.receipts.show', $dep->sourceReceipt) }}" class="text-[11px] font-semibold text-[#be123c] underline underline-offset-2" title="Kelebihan bayar: uangnya sudah tercantum di voucher penerimaan ini">
                                        Ikut voucher KW-{{ str_pad((string) $dep->sourceReceipt->id, 6, '0', STR_PAD_LEFT) }}
                                    </a>
                                @elseif ($dep->canPrintVoucher(auth()->user()))
                                    <a href="{{ route('penjualan.receipts.deposit-voucher', $dep) }}" target="_blank"
                                       class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-800 font-semibold text-[11px] focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">
                                        Cetak Voucher
                                    </a>
                                @else
                                    <span class="text-[11px] text-gray-500" title="Voucher dicetak oleh pencatatnya atau Finance Manager / Owner">Voucher oleh pencatat</span>
                                @endif

                                {{-- Riwayat refund yang sudah disetujui --}}
                                @foreach ($approvedRefunds as $rfd)
                                    <div class="text-[11px] text-sky-800 bg-sky-50 border border-sky-200 rounded-lg px-2 py-1 text-left w-52 ml-auto whitespace-normal break-words">
                                        <span class="font-bold">Refund {{ $rfd->refund_number }}</span>
                                        · {{ \App\Helpers\MoneyHelper::rupiah($rfd->amount) }}
                                        <div class="text-sky-700">
                                            {{ $rfd->refund_date?->format('d/m/Y') }} · {{ $rfd->payment_method }}
                                            {{ $rfd->coa?->name ? '(' . $rfd->coa->name . ')' : '' }}
                                        </div>
                                        @if ($rfd->approvedBy)
                                            <div class="text-sky-600 text-[10px]">Disetujui {{ $rfd->approvedBy->name }}</div>
                                        @endif
                                    </div>
                                @endforeach

                                {{-- Pengajuan refund yang masih menunggu approval --}}
                                @foreach ($pendingRefunds as $rfd)
                                    <div class="text-[11px] text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-2 py-1.5 text-left w-52 ml-auto space-y-1">
                                        <div class="font-bold">Diajukan refund {{ $rfd->refund_number }}</div>
                                        <div class="whitespace-normal">
                                            <span class="font-semibold">{{ \App\Helpers\MoneyHelper::rupiah($rfd->amount) }}</span>
                                            · {{ $rfd->refund_date?->format('d/m/Y') }} · {{ $rfd->coa?->code ? $rfd->coa->code . ' ' . $rfd->coa->name : $rfd->payment_method }}
                                        </div>
                                        <div class="text-gray-600 whitespace-normal">{{ $rfd->reason }}</div>
                                        @if ($rfd->requestedBy)
                                            <div class="text-[10px] text-amber-700">Oleh {{ $rfd->requestedBy->name }}</div>
                                        @endif
                                        @if ($isDepositApprover)
                                            @accessRoute('penjualan.receipts.deposit-refund-approve')
                                                <div class="pt-1 flex flex-wrap justify-end gap-1.5">
                                                    <form method="POST" action="{{ route('penjualan.receipts.deposit-refund-reject', $rfd) }}">
                                                        @csrf
                                                        <button type="submit" class="px-2 py-1 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 font-semibold text-[11px]">Tolak</button>
                                                    </form>
                                                    <button type="button"
                                                            @click="refundApprove = { number: @js($rfd->refund_number), depositNumber: @js($dep->deposit_number), amount: @js(\App\Helpers\MoneyHelper::rupiah($rfd->amount)), customer: @js($dep->fromModel?->name), bank: @js(trim(($rfd->coa?->code ? $rfd->coa->code . ' ' : '') . ($rfd->coa?->name ?? $rfd->payment_method))), date: @js($rfd->refund_date?->format('d/m/Y')), reason: @js($rfd->reason), url: @js(route('penjualan.receipts.deposit-refund-approve', $rfd)) }"
                                                            class="px-2 py-1 rounded-lg bg-[#be123c] hover:bg-[#9f1239] text-white font-semibold text-[11px] whitespace-nowrap">Setujui refund</button>
                                                </div>
                                            @endaccessRoute
                                        @endif
                                    </div>
                                @endforeach

                                {{-- Catatan singkat pengajuan refund yang ditolak --}}
                                @foreach ($rejectedRefunds->take(1) as $rfd)
                                    <div class="text-[10px] text-gray-500">Refund {{ $rfd->refund_number }} ditolak{{ $rfd->rejectedBy ? ' oleh ' . $rfd->rejectedBy->name : '' }}</div>
                                @endforeach

                                @if ($dep->cancelled_at)
                                    <div class="text-[11px] text-rose-700 font-semibold">Dibatalkan {{ $dep->cancelled_at->format('d/m/Y') }}{{ $dep->cancelledBy ? ' oleh ' . $dep->cancelledBy->name : '' }}</div>
                                    <div class="text-[11px] text-gray-500 whitespace-normal max-w-56 ml-auto">{{ $dep->cancel_reason }}</div>
                                @elseif ($dep->cancel_requested_at)
                                    <div class="text-[11px] text-amber-700 font-semibold">Diajukan batal{{ $dep->cancelRequestedBy ? ' oleh ' . $dep->cancelRequestedBy->name : '' }}</div>
                                    <div class="text-[11px] text-gray-500 whitespace-normal max-w-56 ml-auto">{{ $dep->cancel_reason }}</div>
                                    @if ($isDepositApprover)
                                        @accessRoute('penjualan.receipts.deposit-cancel-approve')
                                            <div class="inline-flex gap-1.5">
                                                <form method="POST" action="{{ route('penjualan.receipts.deposit-cancel-reject', $dep) }}">
                                                    @csrf
                                                    <button type="submit" class="px-2.5 py-1.5 rounded-lg border border-gray-300 bg-white hover:bg-gray-50 text-gray-700 font-semibold text-[11px]">Tolak</button>
                                                </form>
                                                <button type="button"
                                                        @click="cancelDep = { number: @js($dep->deposit_number), amount: @js(\App\Helpers\MoneyHelper::rupiah($dep->amount)), customer: @js($dep->fromModel?->name), url: @js(route('penjualan.receipts.deposit-cancel-approve', $dep)), approve: true }"
                                                        class="px-2.5 py-1.5 rounded-lg bg-rose-600 hover:bg-rose-700 text-white font-semibold text-[11px]">Setujui batal</button>
                                            </div>
                                        @endaccessRoute
                                    @endif
                                @else
                                    @if ($dep->status === 'active' && ! $depositRefundService->blocker($dep))
                                        @accessRoute('penjualan.receipts.deposit-refund-request')
                                            <button type="button"
                                                    @click="openRefund({ number: @js($dep->deposit_number), customer: @js($dep->fromModel?->name), maxAmount: @js(number_format($depMaxRefund, 2, '.', '')), maxFormatted: @js(\App\Helpers\MoneyHelper::rupiah($depMaxRefund)), minDate: @js($depReceivedStr), defaultDate: @js(max(now()->toDateString(), $depReceivedStr)), originAccount: @js(trim(($dep->paymentCoa?->code ? $dep->paymentCoa->code . ' ' : '') . ($dep->paymentCoa?->name ?? '-'))), url: @js(route('penjualan.receipts.deposit-refund-request', $dep)) })"
                                                    class="block ml-auto text-[11px] font-semibold text-sky-700 hover:text-sky-800 underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-sky-500 rounded">{{ $isDepositApprover ? 'Kembalikan dana' : 'Ajukan refund' }}</button>
                                        @endaccessRoute
                                    @endif
                                    @if ($dep->status === 'active' && ! $depositCancellation->blocker($dep))
                                        @accessRoute('penjualan.receipts.deposit-cancel-request')
                                            <button type="button"
                                                    @click="cancelDep = { number: @js($dep->deposit_number), amount: @js(\App\Helpers\MoneyHelper::rupiah($dep->amount)), customer: @js($dep->fromModel?->name), url: @js(route('penjualan.receipts.deposit-cancel-request', $dep)), approve: false }"
                                                    class="block ml-auto text-[11px] font-semibold text-rose-700 underline underline-offset-2">{{ $isDepositApprover ? 'Batalkan' : 'Ajukan batal' }}</button>
                                        @endaccessRoute
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="py-12 text-center text-sm text-gray-700">
                                Belum ada titip dana customer{{ $search ? ' yang cocok dengan "' . $search . '"' : '' }}.
                                @accessRoute('penjualan.receipts.create')
                                    <a href="{{ route('penjualan.receipts.create') }}" class="ml-1 font-semibold text-[#be123c] underline underline-offset-2">Catat titip dana</a>
                                @endaccessRoute
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($deposits->hasPages())
            <div class="p-4 border-t border-gray-100 bg-gray-50/50">{{ $deposits->links() }}</div>
        @endif

        {{-- Modal pengajuan / proses refund titip dana (bank sama maupun berbeda) --}}
        <div x-show="refundDep" x-cloak @keydown.escape.window="refundDep = null"
             class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="dep-refund-title">
            <div @click.outside="refundDep = null" class="bg-white rounded-2xl max-w-lg w-full p-5 space-y-4 shadow-xl border border-gray-100 max-h-[90vh] overflow-y-auto">
                <h3 id="dep-refund-title" class="font-extrabold text-base text-gray-900"
                    x-text="({{ $isDepositApprover ? 'true' : 'false' }} ? 'Kembalikan Dana ' : 'Ajukan Refund ') + (refundDep?.number || '')"></h3>
                <p class="text-xs text-gray-600">
                    Customer: <span class="font-bold text-gray-900" x-text="refundDep?.customer"></span> ·
                    Saldo bebas maksimal: <span class="font-bold text-[#be123c]" x-text="refundDep?.maxFormatted"></span> ·
                    Asal dana: <span class="font-semibold text-gray-800" x-text="refundDep?.originAccount"></span>.
                    <span class="block mt-1">Akun Kas/Bank pengembalian boleh sama atau berbeda dari bank asal (mis. masuk BCA, kembali via Bank Panin).
                    @unless ($isDepositApprover)
                        Pengembalian diposting ke jurnal setelah disetujui Owner atau Finance Manager.
                    @endunless
                    </span>
                </p>
                <form method="POST" :action="refundDep?.url" @submit="refundSubmitting = true" class="space-y-3">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="space-y-1">
                            <label for="dep-refund-amount" class="block text-xs font-bold text-gray-700">Nominal Refund (Rp)</label>
                            <input id="dep-refund-amount" name="amount" type="number" step="0.01" min="0.01"
                                   :max="refundDep?.maxAmount" x-model="refundAmount" required
                                   class="w-full text-xs p-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-sky-500 focus:border-sky-500">
                        </div>
                        <div class="space-y-1">
                            <label for="dep-refund-date" class="block text-xs font-bold text-gray-700">Tanggal Pengembalian</label>
                            <input id="dep-refund-date" name="refund_date" type="date"
                                   :min="refundDep?.minDate" x-model="refundDate" required
                                   class="w-full text-xs p-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-sky-500 focus:border-sky-500">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="space-y-1">
                            <label for="dep-refund-method" class="block text-xs font-bold text-gray-700">Metode Pengembalian</label>
                            <select id="dep-refund-method" name="payment_method" x-model="refundMethod" @change="switchRefundMethod($event.target.value)" required
                                    class="w-full text-xs p-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-sky-500 focus:border-sky-500 bg-white">
                                <option value="Transfer">Transfer Bank</option>
                                <option value="Cash">Tunai (Kas)</option>
                            </select>
                        </div>
                        <div class="space-y-1">
                            <label for="dep-refund-coa" class="block text-xs font-bold text-gray-700">Akun Kas / Bank Pengembalian</label>
                            <select id="dep-refund-coa" name="coa_id" x-model="refundCoaId" required
                                    class="w-full text-xs p-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-sky-500 focus:border-sky-500 bg-white">
                                <option value="">-- Pilih akun --</option>
                                <template x-for="opt in (refundAccounts[refundMethod] || [])" :key="opt.id">
                                    <option :value="opt.id" x-text="opt.label"></option>
                                </template>
                            </select>
                        </div>
                    </div>
                    <div class="space-y-1">
                        <label for="dep-refund-ref" class="block text-xs font-bold text-gray-700">No. Referensi Transfer / Bukti <span class="font-normal text-gray-500">(opsional)</span></label>
                        <input id="dep-refund-ref" name="payment_reference" type="text" maxlength="100"
                               placeholder="Contoh: TRF-PANIN-001"
                               class="w-full text-xs p-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-sky-500 focus:border-sky-500">
                    </div>
                    <div class="space-y-1">
                        <label for="dep-refund-reason" class="block text-xs font-bold text-gray-700">Alasan Pengembalian <span class="font-normal text-gray-500">(min. 10 karakter)</span></label>
                        <textarea id="dep-refund-reason" name="reason" rows="2" required minlength="10" maxlength="500"
                                  placeholder="Sisa titip dana dikembalikan ke rekening customer via Bank Panin"
                                  class="w-full text-xs p-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-sky-500 focus:border-sky-500"></textarea>
                    </div>
                    <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                        <button type="button" @click="refundDep = null" class="px-4 py-2 text-xs font-bold text-gray-600 hover:bg-gray-100 rounded-xl">Tutup</button>
                        <button type="submit" :disabled="refundSubmitting"
                                class="px-4 py-2 text-xs font-extrabold text-white bg-[#be123c] hover:bg-[#9f1239] disabled:opacity-60 rounded-xl focus:outline-none focus-visible:ring-2 focus-visible:ring-[#be123c]"
                                x-text="refundSubmitting ? 'Memproses...' : '{{ $isDepositApprover ? 'Proses & Jurnal Refund' : 'Kirim Pengajuan Refund' }}'"></button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Modal konfirmasi persetujuan refund --}}
        <div x-show="refundApprove" x-cloak @keydown.escape.window="refundApprove = null"
             class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="dep-refund-approve-title">
            <div @click.outside="refundApprove = null" class="bg-white rounded-2xl max-w-md w-full p-5 space-y-4 shadow-xl border border-gray-100">
                <h3 id="dep-refund-approve-title" class="font-extrabold text-base text-gray-900"
                    x-text="'Setujui Refund ' + (refundApprove?.number || '')"></h3>
                <p class="text-xs text-gray-600">
                    Anda akan menyetujui pengembalian titip dana <span class="font-bold text-gray-900" x-text="refundApprove?.depositNumber"></span>
                    milik <span class="font-bold text-gray-900" x-text="refundApprove?.customer"></span> sebesar
                    <span class="font-bold text-[#be123c]" x-text="refundApprove?.amount"></span> melalui
                    <span class="font-bold text-gray-900" x-text="refundApprove?.bank"></span> pada tanggal
                    <span class="font-bold text-gray-900" x-text="refundApprove?.date"></span>.
                    <span class="block mt-1">Saldo titip customer akan berkurang dan jurnal (Dr Deposit Pelanggan / Cr Kas-Bank) langsung diposting.</span>
                </p>
                <div class="text-xs text-gray-700 bg-gray-50 rounded-xl p-2.5 border border-gray-100">
                    <span class="font-semibold">Alasan:</span> <span x-text="refundApprove?.reason"></span>
                </div>
                <form method="POST" :action="refundApprove?.url" class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                    @csrf
                    <button type="button" @click="refundApprove = null" class="px-4 py-2 text-xs font-bold text-gray-600 hover:bg-gray-100 rounded-xl">Tutup</button>
                    <button type="submit" class="px-4 py-2 text-xs font-extrabold text-white bg-[#be123c] hover:bg-[#9f1239] rounded-xl focus:outline-none focus-visible:ring-2 focus-visible:ring-[#be123c]">Setujui &amp; Jurnal Refund</button>
                </form>
            </div>
        </div>

        {{-- Konfirmasi batal titip dana: jurnal dibalik (Dr Deposit Pelanggan / Cr Kas-Bank) setelah disetujui --}}
        <div x-show="cancelDep" x-cloak @keydown.escape.window="cancelDep = null"
             class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="dep-cancel-title">
            <div @click.outside="cancelDep = null" class="bg-white rounded-2xl max-w-md w-full p-5 space-y-4 shadow-xl border border-gray-100">
                <h3 id="dep-cancel-title" class="font-extrabold text-base text-gray-900"
                    x-text="cancelDep?.approve ? 'Setujui batal ' + cancelDep?.number : ({{ $isDepositApprover ? 'true' : 'false' }} ? 'Batalkan ' : 'Ajukan batal ') + cancelDep?.number"></h3>
                <p class="text-xs text-gray-600">
                    Titip dana <span class="font-bold text-gray-900" x-text="cancelDep?.customer"></span> sebesar
                    <span class="font-bold text-gray-900" x-text="cancelDep?.amount"></span> dibatalkan dan jurnalnya dibalik otomatis.
                    Saldo titip customer berkurang sebesar nominal itu. Untuk salah metode, catat ulang titip dananya setelah batal.
                    @unless ($isDepositApprover)
                        <span class="block mt-1">Pembatalan berlaku setelah disetujui Owner atau Finance Manager.</span>
                    @endunless
                </p>
                <form method="POST" :action="cancelDep?.url" class="space-y-3">
                    @csrf
                    <template x-if="!cancelDep?.approve">
                        <div class="space-y-1.5">
                            <label for="dep-cancel-reason" class="block text-xs font-bold text-gray-700">Alasan <span class="font-normal text-gray-500">(min. 10 karakter)</span></label>
                            <textarea id="dep-cancel-reason" name="reason" rows="3" required minlength="10" maxlength="500"
                                      placeholder="Salah metode, seharusnya Transfer"
                                      class="w-full text-xs p-3 border border-gray-300 rounded-xl focus:ring-2 focus:ring-rose-500 focus:border-rose-500"></textarea>
                        </div>
                    </template>
                    <div class="flex justify-end gap-2 pt-2 border-t border-gray-100">
                        <button type="button" @click="cancelDep = null" class="px-4 py-2 text-xs font-bold text-gray-600 hover:bg-gray-100 rounded-xl">Tutup</button>
                        <button type="submit" class="px-4 py-2 text-xs font-extrabold text-white bg-rose-600 hover:bg-rose-700 rounded-xl"
                                x-text="cancelDep?.approve ? 'Setujui batal' : '{{ $isDepositApprover ? 'Batalkan' : 'Kirim pengajuan' }}'"></button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @else
    {{-- Receipts Table --}}
    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead class="bg-gray-50/80 border-b border-gray-100 text-gray-500 font-semibold text-[11px]">
                    <tr>
                        <th class="py-3 px-4">No. Kwitansi</th>
                        <th class="py-3 px-4">Tanggal</th>
                        <th class="py-3 px-4">Customer</th>
                        <th class="py-3 px-4">Metode & Akun Kas/Bank</th>
                        <th class="py-3 px-4">Invoice Terbayar</th>
                        <th class="py-3 px-4 text-right">Total Penerimaan</th>
                        <th class="py-3 px-4">Dibuat / Diedit</th>
                        <th class="py-3 px-4 text-center">Status</th>
                        <th class="py-3 px-4 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 font-medium text-gray-700">
                    @forelse($receipts as $receipt)
                        @php
                            $st = strtolower((string)$receipt->status);
                            $badgeClass = match($st) {
                                'paid' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                                'partial' => 'bg-amber-50 text-amber-700 border-amber-200',
                                'cancelled' => 'bg-rose-50 text-rose-700 border-rose-200',
                                default => 'bg-gray-50 text-gray-700 border-gray-200',
                            };
                            $dotClass = match($st) {
                                'paid' => 'bg-emerald-500',
                                'partial' => 'bg-amber-500',
                                'cancelled' => 'bg-rose-500',
                                default => 'bg-gray-400',
                            };
                            $badgeLabel = match($st) {
                                'paid' => 'Lunas',
                                'partial' => 'Sebagian',
                                'cancelled' => 'Dibatalkan',
                                default => ucfirst($receipt->status ?? 'Draft'),
                            };
                            $kwNumber = 'KW-' . str_pad((string)$receipt->id, 6, '0', STR_PAD_LEFT);
                        @endphp
                        <tr class="hover:bg-gray-50/60 transition">
                            <td class="py-3.5 px-4">
                                <a href="{{ route('penjualan.receipts.show', $receipt->id) }}" class="font-bold text-[#be123c] hover:underline flex items-center gap-1.5">
                                    <span>{{ $kwNumber }}</span>
                                    @if($receipt->proof_path)
                                        <span title="Bukti transfer terunggah" class="inline-flex p-0.5 rounded text-blue-600 bg-blue-50">
                                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"></path>
                                            </svg>
                                        </span>
                                    @endif
                                </a>
                                <span class="text-[10px] text-gray-400 block mt-0.5">{{ $receipt->cabang?->nama ?? '-' }}</span>
                            </td>

                            <td class="py-3.5 px-4 text-gray-600 whitespace-nowrap">
                                {{ $receipt->payment_date ? \Carbon\Carbon::parse($receipt->payment_date)->format('d/m/Y') : '-' }}
                            </td>

                            <td class="py-3.5 px-4">
                                <div class="font-bold text-gray-900">{{ $receipt->customer?->name ?? '-' }}</div>
                                <div class="text-[11px] text-gray-400">{{ $receipt->customer?->phone ?? '-' }}</div>
                            </td>

                            <td class="py-3.5 px-4">
                                <div class="font-semibold text-gray-900 flex items-center gap-1.5">
                                    <span>{{ $receipt->payment_method }}</span>
                                    @if($receipt->payment_reference)
                                        <span class="text-[11px] text-gray-500 font-normal">({{ $receipt->payment_reference }})</span>
                                    @endif
                                </div>
                                <div class="text-[11px] text-gray-500 font-mono">
                                    {{ $receipt->coa ? "({$receipt->coa->code}) {$receipt->coa->name}" : '-' }}
                                </div>
                            </td>

                            <td class="py-3.5 px-4">
                                <div class="flex flex-wrap gap-1 max-w-xs">
                                    @forelse($receipt->customerReceiptItem as $item)
                                        @if($item->invoice)
                                            <a href="{{ route('penjualan.invoices.show', $item->invoice->id) }}" class="inline-flex items-center px-1.5 py-0.5 rounded bg-gray-100 hover:bg-gray-200 text-gray-700 text-[10px] font-mono transition">
                                                {{ $item->invoice->invoice_number }}
                                            </a>
                                        @endif
                                    @empty
                                        <span class="text-gray-400 italic text-[11px]">Tidak ada rincian item</span>
                                    @endforelse
                                </div>
                            </td>

                            <td class="py-3.5 px-4 text-right">
                                <div class="font-black text-gray-900 text-sm">
                                    Rp {{ number_format((float)$receipt->total_payment, 0, ',', '.') }}
                                </div>
                                @if((float)$receipt->overpayment_amount > 0)
                                    <span class="inline-flex items-center text-[10px] font-semibold text-amber-700 bg-amber-50 px-1.5 py-0.2 rounded border border-amber-200 mt-0.5" title="Kelebihan dicatat sebagai deposit">
                                        +Deposit Rp {{ number_format((float)$receipt->overpayment_amount, 0, ',', '.') }}
                                    </span>
                                @endif
                            </td>

                            <td class="py-3.5 px-4"><x-ui.created-at :model="$receipt" /></td>

                            <td class="py-3.5 px-4 text-center">
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[11px] font-semibold {{ $badgeClass }}">
                                    <span class="w-1.5 h-1.5 rounded-full {{ $dotClass }}"></span>
                                    {{ $badgeLabel }}
                                </span>
                            </td>

                            <td class="py-3.5 px-4 text-right">
                                <div class="flex items-center justify-end gap-1.5">
                                    <a
                                        href="{{ route('penjualan.receipts.show', $receipt->id) }}"
                                        class="px-2.5 py-1.5 rounded-lg border border-gray-200 bg-white hover:bg-gray-50 text-gray-700 font-semibold text-[11px] transition inline-flex items-center gap-1 shadow-xs"
                                        title="Lihat Detail Kwitansi"
                                    >
                                        <span>Detail</span>
                                    </a>

                                    @accessRoute('penjualan.receipts.pdf')
                                    <a
                                        href="{{ route('penjualan.receipts.pdf', $receipt->id) }}"
                                        target="_blank"
                                        class="p-1.5 rounded-lg border border-gray-200 bg-white hover:bg-gray-50 text-gray-600 hover:text-gray-900 transition shadow-xs"
                                        title="Cetak Kwitansi PDF"
                                    >
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" stroke-width="1.8"></path>
                                            <rect x="6" y="14" width="12" height="8" rx="1" stroke-width="1.8"></rect>
                                        </svg>
                                    </a>
                                    @endaccessRoute
                                    @if ($receipt->canPrintVoucher(auth()->user()))
                                    <a
                                        href="{{ route('penjualan.receipts.voucher', $receipt->id) }}"
                                        target="_blank"
                                        class="p-1.5 rounded-lg border border-gray-200 bg-white hover:bg-gray-50 text-gray-600 hover:text-gray-900 transition shadow-xs"
                                        title="Cetak Voucher Penerimaan Kas/Bank (PDF)"
                                        aria-label="Cetak Voucher Penerimaan Kas/Bank"
                                    >
                                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                        </svg>
                                    </a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="py-12 text-center">
                                <div class="flex flex-col items-center justify-center">
                                    <div class="w-12 h-12 rounded-full bg-gray-100 flex items-center justify-center text-gray-400 mb-3">
                                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 14l6-6m-5.5.5h.01m4.99 5h.01M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16l3.5-2 3.5 2 3.5-2 3.5 2zM10 8.5a.5.5 0 11-1 0 .5.5 0 011 0zm5 5a.5.5 0 11-1 0 .5.5 0 011 0z"></path>
                                        </svg>
                                    </div>
                                    <span class="text-sm text-gray-600">Belum ada penerimaan yang cocok. Coba ubah filter.</span>
                                    @accessRoute('penjualan.receipts.create')
                                    <a
                                        href="{{ route('penjualan.receipts.create') }}"
                                        class="mt-4 px-4 py-2 bg-[#be123c] hover:bg-[#14532d] text-white text-xs font-bold rounded-xl transition shadow-xs"
                                    >
                                        Catat Penerimaan
                                    </a>
                                    @endaccessRoute
                                </div>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($receipts->hasPages())
            <div class="p-4 border-t border-gray-100 bg-gray-50/50">
                {{ $receipts->links() }}
            </div>
        @endif
    </div>
    @endif

</div>
@endsection
