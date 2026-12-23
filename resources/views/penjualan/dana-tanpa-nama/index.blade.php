@extends('layouts.app')

@section('title', 'Dana Belum Teridentifikasi · Duta Tunggal ERP')

@php
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $tabs = ['open' => 'Belum dialihkan', 'assigned' => 'Sudah dialihkan', 'all' => 'Semua'];
    $field = 'w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $openId = old('row_id');
    $formOpen = $errors->dana->any() && ! $openId;
@endphp

@section('content')
<div class="space-y-5" x-data="{ add: @js($formOpen), id: @js($openId ? (int) $openId : null), method: @js(old('payment_method', 'Transfer')) }">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="text-xs font-semibold text-gray-600">Penjualan · Terima Pembayaran</p>
            <h1 class="text-xl font-semibold text-gray-900">Dana Belum Teridentifikasi</h1>
            <p class="mt-1 text-sm text-gray-700 max-w-2xl">Dana masuk yang belum diketahui customernya. Dicatat dulu ke {{ config('coa.unidentified_deposit') }} Titipan Belum Teridentifikasi, lalu dialihkan ke customer sebagai titip dana setelah namanya diketahui.</p>
        </div>
        @if ($canAct)
            <button type="button" @click="add = true" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Catat dana masuk</button>
        @endif
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div class="bg-white rounded-2xl border {{ $openCount > 0 ? 'border-amber-300' : 'border-gray-200' }} p-4">
            <p class="text-xs font-semibold text-gray-600">Belum dialihkan</p>
            <p class="mt-1 text-xl font-bold tabular-nums text-gray-900">{{ $rp($openTotal) }}</p>
            <p class="text-xs text-gray-600">{{ formatNumber($openCount) }} dana{{ $oldestOpen ? ', paling lama sejak ' . \Illuminate\Support\Carbon::parse($oldestOpen)->format('d/m/Y') : '' }}</p>
        </div>
    </div>

    <nav class="flex gap-1 overflow-x-auto border-b border-gray-200" aria-label="Status dana">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('penjualan.receipts.unidentified', ['status' => $key, 'q' => $search ?: null]) }}"
               class="whitespace-nowrap px-3 py-2.5 text-sm border-b-2 -mb-px focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded-t {{ $status === $key ? 'border-[#15803d] text-[#14532d] font-bold' : 'border-transparent text-gray-700 hover:text-gray-900' }}"
               @if ($status === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    <form method="GET" class="flex gap-2" role="search">
        <input type="hidden" name="status" value="{{ $status }}">
        <label for="dana-q" class="sr-only">Cari dana</label>
        <input id="dana-q" type="search" name="q" value="{{ $search }}" placeholder="No. dana, berita transfer, atau customer" class="flex-1 {{ $field }}">
        <button type="submit" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Cari</button>
        @include('partials.excel-button', ['route' => 'penjualan.receipts.unidentified.excel', 'params' => ['status' => $status, 'q' => $search], 'label' => 'Ekspor Excel'])
    </form>

    @if ($errors->dana->any())
        <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-semibold text-red-800" role="alert">{{ $errors->dana->first() }}</div>
    @endif

    <div class="bg-white rounded-2xl border border-gray-200 overflow-x-auto">
        @if ($rows->isEmpty())
            <div class="p-10 text-center text-sm text-gray-700">Tidak ada dana{{ $search ? ' untuk "' . $search . '"' : '' }} di tab ini.@if ($status === 'open' && $canAct)<br><span class="text-gray-600">Klik "Catat dana masuk" bila ada transfer yang belum diketahui pengirimnya.</span>@endif</div>
        @else
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-xs text-gray-600">
                    <tr>
                        <th scope="col" class="px-4 py-2.5 text-left font-semibold">No. dana</th>
                        <th scope="col" class="px-4 py-2.5 text-left font-semibold">Berita / keterangan</th>
                        <th scope="col" class="px-4 py-2.5 text-left font-semibold">Masuk ke</th>
                        <th scope="col" class="px-4 py-2.5 text-right font-semibold">Nominal</th>
                        <th scope="col" class="px-4 py-2.5 text-left font-semibold">Customer</th>
                        <th scope="col" class="px-4 py-2.5 text-right font-semibold"><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($rows as $r)
                        <tr>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <p class="font-bold text-gray-900">{{ $r->number }}</p>
                                <p class="text-xs text-gray-600">{{ $r->payment_method === 'Cash' ? 'Tunai' : 'Transfer' }} · {{ $r->receipt_date->format('d/m/Y') }}</p>
                            </td>
                            <td class="px-4 py-3 text-gray-800">{{ $r->reference ?: '-' }}@if ($r->notes)<p class="text-xs text-gray-600">{{ $r->notes }}</p>@endif</td>
                            <td class="px-4 py-3 text-gray-800">{{ $r->coa?->name ?? '-' }}@if ($r->coa)<p class="text-xs text-gray-600 tabular-nums">{{ $r->coa->code }}</p>@endif</td>
                            <td class="px-4 py-3 text-right font-bold tabular-nums whitespace-nowrap">{{ $rp($r->amount) }}</td>
                            <td class="px-4 py-3">
                                @if ($r->isOpen())
                                    <span class="inline-block whitespace-nowrap rounded-lg border border-amber-300 bg-amber-50 px-2 py-0.5 text-xs font-bold text-amber-800">Belum diketahui</span>
                                @else
                                    <p class="font-semibold text-gray-900">{{ $r->customer?->name ?? '-' }}</p>
                                    <p class="text-xs text-gray-600">{{ $r->deposit?->deposit_number }} · {{ $r->assigned_date?->format('d/m/Y') }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-right whitespace-nowrap">
                                @if ($r->isOpen() && $canAct)
                                    <button type="button" @click="id = {{ $r->id }}" class="cursor-pointer min-h-9 px-3 py-1.5 rounded-lg bg-[#15803d] text-white text-xs font-bold hover:bg-[#166534] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Alihkan ke customer</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>
    {{ $rows->links() }}

    @if ($canAct)
        <div x-show="add" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4" role="dialog" aria-modal="true" aria-labelledby="dana-add-title" @keydown.escape.window="add = false">
            <form method="POST" action="{{ route('penjualan.receipts.unidentified-store') }}" class="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl space-y-3" @click.outside="add = false">
                @csrf
                <h2 id="dana-add-title" class="text-base font-bold text-gray-900">Catat dana masuk tanpa nama</h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <label class="block text-xs font-semibold text-gray-700">Tanggal masuk
                        <input type="date" name="receipt_date" required value="{{ old('receipt_date', now()->toDateString()) }}" max="{{ now()->toDateString() }}" class="mt-1 {{ $field }}">
                    </label>
                    <label class="block text-xs font-semibold text-gray-700">Metode
                        <select name="payment_method" x-model="method" class="cursor-pointer mt-1 {{ $field }}">
                            <option value="Transfer">Transfer</option>
                            <option value="Cash">Tunai</option>
                        </select>
                    </label>
                </div>
                @foreach ($accountsByMethod as $method => $accounts)
                    <label x-show="method === @js($method)" class="block text-xs font-semibold text-gray-700">{{ $method === 'Cash' ? 'Masuk ke kas' : 'Masuk ke bank' }}
                        <select name="coa_id" :disabled="method !== @js($method)" required class="cursor-pointer mt-1 {{ $field }}">
                            <option value="">Pilih akun</option>
                            @foreach ($accounts as $coaId => $label)
                                <option value="{{ $coaId }}" @selected((int) old('coa_id') === (int) $coaId)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
                <label class="block text-xs font-semibold text-gray-700">Nominal (Rp)
                    <input type="number" name="amount" required min="1" step="0.01" value="{{ old('amount') }}" class="mt-1 {{ $field }} text-right tabular-nums">
                </label>
                <label class="block text-xs font-semibold text-gray-700">Berita transfer
                    <input type="text" name="reference" maxlength="120" value="{{ old('reference') }}" placeholder="Sesuai mutasi rekening" class="mt-1 {{ $field }}">
                </label>
                <label class="block text-xs font-semibold text-gray-700">Catatan
                    <input type="text" name="notes" maxlength="255" value="{{ old('notes') }}" class="mt-1 {{ $field }}">
                </label>
                <p class="text-xs text-gray-600">Jurnal: Debit Kas/Bank, Kredit {{ config('coa.unidentified_deposit') }} Titipan Belum Teridentifikasi.</p>
                <div class="flex justify-end gap-2">
                    <button type="button" @click="add = false" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl border border-gray-200 text-sm font-bold text-gray-700 hover:bg-gray-50">Kembali</button>
                    <button type="submit" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534]">Simpan</button>
                </div>
            </form>
        </div>

        @foreach ($rows as $r)
            @continue(! $r->isOpen())
            <div x-show="id === {{ $r->id }}" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/60 p-4" role="dialog" aria-modal="true" aria-labelledby="dana-assign-{{ $r->id }}" @keydown.escape.window="id = null">
                <form method="POST" action="{{ route('penjualan.receipts.unidentified-assign', $r) }}" class="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl space-y-3" @click.outside="id = null">
                    @csrf
                    <input type="hidden" name="row_id" value="{{ $r->id }}">
                    <h2 id="dana-assign-{{ $r->id }}" class="text-base font-bold text-gray-900">Alihkan {{ $r->number }} ke customer</h2>
                    <p class="text-sm text-gray-700">{{ $rp($r->amount) }} · {{ $r->reference ?: 'tanpa berita' }} · masuk {{ $r->receipt_date->format('d/m/Y') }}</p>
                    <div class="text-xs font-semibold text-gray-700">Customer pemilik dana
                        <div class="mt-1">
                            <x-searchable-select name="customer_id" :id="'dana_customer_' . $r->id" :options="[]" :remote-url="route('penjualan.customers.search')"
                                :value="(int) $openId === $r->id ? old('customer_id') : null" placeholder="Cari nama customer" :required="true" size="sm" />
                        </div>
                    </div>
                    <label class="block text-xs font-semibold text-gray-700">Tanggal dialihkan
                        <input type="date" name="assigned_date" required value="{{ old('assigned_date', now()->toDateString()) }}" min="{{ $r->receipt_date->toDateString() }}" max="{{ now()->toDateString() }}" class="mt-1 {{ $field }}">
                    </label>
                    <p class="text-xs text-gray-600">Dana menjadi titip dana customer dan langsung bisa dipakai melunasi invoice. Jurnal: Debit {{ config('coa.unidentified_deposit') }}, Kredit {{ config('coa.customer_deposit') }} Deposit Pelanggan. Kas/Bank tidak berubah.</p>
                    <div class="flex justify-end gap-2">
                        <button type="button" @click="id = null" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl border border-gray-200 text-sm font-bold text-gray-700 hover:bg-gray-50">Kembali</button>
                        <button type="submit" class="cursor-pointer min-h-10 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534]">Alihkan</button>
                    </div>
                </form>
            </div>
        @endforeach
    @endif
</div>
@endsection
