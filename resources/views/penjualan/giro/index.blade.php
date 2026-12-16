@extends('layouts.app')

@section('title', 'Giro Masuk · Duta Tunggal ERP')

@php
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $tabs = ['pending' => 'Belum cair', 'cleared' => 'Sudah cair', 'bounced' => 'Ditolak', 'all' => 'Semua'];
    $badge = [
        'pending' => ['Belum cair', 'bg-amber-50 text-amber-800 border-amber-300'],
        'cleared' => ['Cair', 'bg-[#f0fdf4] text-[#14532d] border-[#86efac]'],
        'bounced' => ['Ditolak', 'bg-red-50 text-red-800 border-red-200'],
    ];
    $field = 'w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $openId = old('giro_id');
    $openAction = old('giro_action');
@endphp

@section('content')
<div class="space-y-5" x-data="{ act: @js($openAction), id: @js($openId ? (int) $openId : null) }">
    <div>
        <p class="text-xs font-semibold text-gray-600">Penjualan · Terima Pembayaran</p>
        <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
        <h1 class="text-xl font-semibold text-gray-900">Giro Masuk</h1>
        <p class="mt-1 text-sm text-gray-700">Giro dan cek mundur dari customer. Tagihan sudah lunas, dana tercatat di 1122 Piutang Giro Mundur sampai dicairkan.</p>
        </div>
            @accessRoute('penjualan.receipts.giro.excel')
            <a href="{{ route('penjualan.receipts.giro.excel', array_merge(request()->query(), ['status' => $status])) }}"
               class="inline-flex shrink-0 items-center gap-2 px-3.5 py-2 bg-[#15803d] hover:bg-[#166534] text-white text-xs font-semibold rounded-xl shadow-sm transition active:scale-[0.98]">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" /></svg>
                <span>Ekspor Excel</span>
            </a>
            @endaccessRoute
        </div>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div class="bg-white rounded-2xl border border-gray-200 p-4">
            <p class="text-xs font-semibold text-gray-600">Belum cair</p>
            <p class="mt-1 text-xl font-bold tabular-nums text-gray-900">{{ $rp($pendingTotal) }}</p>
            <p class="text-xs text-gray-600">{{ formatNumber($pendingCount) }} giro, tetap dihitung di plafon kredit customer</p>
        </div>
        <div class="bg-white rounded-2xl border {{ $dueSoonCount > 0 ? 'border-amber-300' : 'border-gray-200' }} p-4">
            <p class="text-xs font-semibold text-gray-600">Jatuh tempo ≤ 3 hari</p>
            <p class="mt-1 text-xl font-bold tabular-nums {{ $dueSoonCount > 0 ? 'text-amber-800' : 'text-gray-900' }}">{{ formatNumber($dueSoonCount) }} giro</p>
            <p class="text-xs text-gray-600">Termasuk yang sudah lewat jatuh tempo</p>
        </div>
    </div>

    <nav class="flex gap-1 overflow-x-auto border-b border-gray-200" aria-label="Status giro">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('penjualan.receipts.giro', ['status' => $key, 'q' => $search ?: null]) }}"
               class="whitespace-nowrap px-3 py-2.5 text-sm border-b-2 -mb-px focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded-t {{ $status === $key ? 'border-[#15803d] text-[#14532d] font-bold' : 'border-transparent text-gray-700 hover:text-gray-900' }}"
               @if ($status === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    <form method="GET" class="flex gap-2" role="search">
        <input type="hidden" name="status" value="{{ $status }}">
        <label for="giro-q" class="sr-only">Cari giro</label>
        <input id="giro-q" type="search" name="q" value="{{ $search }}" placeholder="No. giro atau nama customer" class="flex-1 {{ $field }}">
        <button type="submit" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Cari</button>
    </form>

    @if ($errors->giro->any())
        <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-semibold text-red-800" role="alert">{{ $errors->giro->first() }}</div>
    @endif

    <div class="bg-white rounded-2xl border border-gray-200 overflow-x-auto">
        @if ($giros->isEmpty())
            <div class="p-10 text-center text-sm text-gray-700">Tidak ada giro{{ $search ? ' untuk "' . $search . '"' : '' }} di tab ini.<br><span class="text-gray-600">Giro dicatat dari Terima Pembayaran dengan metode Giro atau Cek.</span></div>
        @else
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-xs text-gray-600">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 text-left font-semibold">No. giro / cek</th>
                        <th scope="col" class="px-4 py-2.5 text-left font-semibold">Customer</th>
                        <th scope="col" class="px-4 py-2.5 text-left font-semibold whitespace-nowrap">Jatuh tempo</th>
                        <th scope="col" class="px-4 py-2.5 text-right font-semibold">Nominal</th>
                        <th scope="col" class="px-4 py-2.5 text-left font-semibold">Status</th>
                        <th scope="col" class="px-4 py-2.5 text-right font-semibold"><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($giros as $g)
                        @php
                            $isPending = $g->giro_status === 'pending' && strtolower((string) $g->status) !== 'cancelled';
                            $days = $g->giro_due_date ? today()->diffInDays($g->giro_due_date, false) : null;
                        @endphp
                        <tr>
                            <td class="px-4 py-3">
                                <a href="{{ route('penjualan.receipts.show', $g) }}" class="font-bold text-[#14532d] hover:underline whitespace-nowrap">{{ $g->payment_reference ?: 'REC-' . $g->id }}</a>
                                <p class="text-xs text-gray-600">{{ $g->payment_method === 'Cheque' ? 'Cek' : 'Giro' }}{{ $g->bank_name ? ' · ' . $g->bank_name : '' }} · diterima {{ \Illuminate\Support\Carbon::parse($g->payment_date)->format('d/m/Y') }}</p>
                            </td>
                            <td class="px-4 py-3 text-gray-800">{{ $g->customer?->name ?? '-' }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="tabular-nums text-gray-800">{{ $g->giro_due_date?->format('d/m/Y') ?? '-' }}</span>
                                @if ($isPending && $days !== null)
                                    <p class="text-xs font-semibold {{ $days < 0 ? 'text-red-700' : ($days <= 3 ? 'text-amber-800' : 'text-gray-600') }}">
                                        {{ $days < 0 ? 'Lewat ' . abs($days) . ' hari' : ($days === 0 ? 'Hari ini' : $days . ' hari lagi') }}
                                    </p>
                                @elseif ($g->giro_settled_date)
                                    <p class="text-xs text-gray-600">{{ $g->giro_status === 'cleared' ? 'Cair' : 'Ditolak' }} {{ $g->giro_settled_date->format('d/m/Y') }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right font-bold tabular-nums whitespace-nowrap">{{ $rp($g->total_payment_idr) }}</td>
                            <td class="px-4 py-3">
                                @php [$label, $tone] = $badge[$g->giro_status] ?? ['-', 'bg-gray-50 text-gray-700 border-gray-300']; @endphp
                                <span class="inline-block whitespace-nowrap rounded-lg border px-2 py-0.5 text-xs font-bold {{ $tone }}">{{ $label }}</span>
                                @if ($g->giro_status === 'cleared' && $g->giroBankCoa)<p class="text-xs text-gray-600">{{ $g->giroBankCoa->name }}</p>@endif
                                @if ($g->giro_bounce_fee)<p class="text-xs text-gray-600">Biaya tolak {{ $rp($g->giro_bounce_fee) }}</p>@endif
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                @if ($isPending && $canAct)
                                    <button type="button" @click="act = 'clear'; id = {{ $g->id }}" class="cursor-pointer min-h-9 px-3 py-1.5 rounded-lg bg-[#15803d] text-white text-xs font-bold hover:bg-[#166534] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Cairkan</button>
                                    <button type="button" @click="act = 'bounce'; id = {{ $g->id }}" class="cursor-pointer min-h-9 px-3 py-1.5 rounded-lg border border-red-200 bg-white text-red-700 text-xs font-bold hover:bg-red-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-300">Tolak</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
    {{ $giros->links() }}

    @if ($canAct)
        @foreach ($giros as $g)
            @continue($g->giro_status !== 'pending' || strtolower((string) $g->status) === 'cancelled')
            <div x-show="id === {{ $g->id }} && act" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4" role="dialog" aria-modal="true" @keydown.escape.window="act = null">
                <div class="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl space-y-4" @click.outside="act = null">
                    <h2 class="text-base font-bold text-gray-900"><span x-text="act === 'clear' ? 'Cairkan' : 'Tolak'"></span> {{ $g->payment_method === 'Cheque' ? 'cek' : 'giro' }} {{ $g->payment_reference }}</h2>
                    <p class="text-sm text-gray-700">{{ $g->customer?->name }} · {{ $rp($g->total_payment_idr) }}</p>

                    <form x-show="act === 'clear'" method="POST" action="{{ route('penjualan.receipts.giro-clear', $g) }}" class="space-y-3">
                        @csrf
                        <input type="hidden" name="giro_id" value="{{ $g->id }}"><input type="hidden" name="giro_action" value="clear">
                        <label class="block text-xs font-semibold text-gray-700">Dana masuk ke bank
                            <select name="bank_coa_id" required class="cursor-pointer mt-1 {{ $field }}">
                                @foreach ($banks as $b)
                                    <option value="{{ $b->id }}" @selected((int) old('bank_coa_id', $g->giro_bank_coa_id) === $b->id)>{{ $b->code }} · {{ $b->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="block text-xs font-semibold text-gray-700">Tanggal cair
                            <input type="date" name="settle_date" required value="{{ old('settle_date', now()->toDateString()) }}" max="{{ now()->toDateString() }}" class="mt-1 {{ $field }}">
                        </label>
                        <p class="text-xs text-gray-600">Jurnal: Debit Bank, Kredit 1122 Piutang Giro Mundur.</p>
                        <div class="flex justify-end gap-2">
                            <button type="button" @click="act = null" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl border border-gray-200 text-sm font-bold text-gray-700 hover:bg-gray-50">Kembali</button>
                            <button type="submit" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534]">Cairkan</button>
                        </div>
                    </form>

                    <form x-show="act === 'bounce'" method="POST" action="{{ route('penjualan.receipts.giro-bounce', $g) }}" class="space-y-3">
                        @csrf
                        <input type="hidden" name="giro_id" value="{{ $g->id }}"><input type="hidden" name="giro_action" value="bounce">
                        <label class="block text-xs font-semibold text-gray-700">Alasan ditolak
                            <input type="text" name="reason" required minlength="5" maxlength="300" value="{{ old('reason') }}" placeholder="Saldo tidak cukup" class="mt-1 {{ $field }}">
                        </label>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <label class="block text-xs font-semibold text-gray-700">Biaya tolak bank (Rp)
                                <input type="number" name="fee" min="0" step="1" value="{{ old('fee') }}" placeholder="0" class="mt-1 {{ $field }} text-right tabular-nums">
                            </label>
                            <label class="block text-xs font-semibold text-gray-700">Tanggal ditolak
                                <input type="date" name="settle_date" required value="{{ old('settle_date', now()->toDateString()) }}" max="{{ now()->toDateString() }}" class="mt-1 {{ $field }}">
                            </label>
                        </div>
                        <label class="block text-xs font-semibold text-gray-700">Biaya dipotong dari bank
                            <select name="bank_coa_id" class="cursor-pointer mt-1 {{ $field }}">
                                @foreach ($banks as $b)
                                    <option value="{{ $b->id }}" @selected((int) old('bank_coa_id', $g->giro_bank_coa_id) === $b->id)>{{ $b->code }} · {{ $b->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <p class="text-xs text-gray-600">Tagihan customer dibuka lagi (Debit Piutang Dagang, Kredit 1122). Biaya tolak jadi beban perusahaan (8000.01 Biaya Administrasi Bank), tidak ditagih ke customer.</p>
                        <div class="flex justify-end gap-2">
                            <button type="button" @click="act = null" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl border border-gray-200 text-sm font-bold text-gray-700 hover:bg-gray-50">Kembali</button>
                            <button type="submit" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl bg-red-700 text-white text-sm font-bold hover:bg-red-800">Tolak giro</button>
                        </div>
                    </form>
                </div>
            </div>
        @endforeach
    @endif
</div>
@endsection
