@extends('layouts.app')

@section('title', 'Gabung Customer Dobel: ' . $customer->name . ' – Duta Tunggal ERP')

@section('content')
@php
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $docLabels = [
        'quotations' => 'Penawaran', 'sale_orders' => 'Sales Order', 'account_receivables' => 'Invoice / piutang',
        'customer_receipts' => 'Penerimaan', 'customer_returns' => 'Retur', 'credit_notes' => 'Nota kredit', 'other_sales' => 'Penjualan lain',
    ];
    $docTotal = fn (array $snap) => array_sum($snap['documents']);
@endphp
<div class="max-w-4xl mx-auto space-y-6">
    <div>
        <nav class="flex items-center gap-1.5 text-xs text-gray-500 mb-1">
            <a href="{{ route('master.customers.index') }}" class="hover:text-gray-800 underline-offset-2 hover:underline">Master Customer</a>
            <span class="text-gray-300">/</span>
            <a href="{{ route('master.customers.show', $customer) }}" class="hover:text-gray-800 underline-offset-2 hover:underline">{{ $customer->name }}</a>
            <span class="text-gray-300">/</span>
            <span class="text-gray-700 font-semibold">Gabung customer dobel</span>
        </nav>
        <h1 class="text-xl font-semibold text-gray-900">Gabung customer dobel ke {{ $customer->name }}</h1>
        <p class="text-sm text-gray-600 mt-1">Semua penawaran, SO, invoice, piutang, penerimaan, retur, dan titipan dana customer dobel dipindah ke customer ini. Customer dobel lalu disembunyikan. Bisa dibatalkan dari halaman profil customer.</p>
    </div>

    <form method="GET" action="{{ route('master.customers.merge.create', $customer) }}" class="bg-white border border-gray-200 rounded-2xl p-4">
        <x-searchable-select name="merged_id" label="Customer dobel yang akan digabung" :options="$duplicate ? [['id' => $duplicate->id, 'label' => $duplicate->name, 'subtext' => $duplicate->getDisplayCode()]] : []"
            :value="$duplicate?->id" :remote-url="route('penjualan.customers.search')" :auto-submit="true" placeholder="Ketik nama atau kode customer" />
    </form>

    @if ($duplicate)
        @if ($duplicate->is($customer))
            <div role="alert" class="bg-amber-50 border border-amber-300 rounded-2xl p-4 text-sm text-amber-900">Customer dobel tidak boleh sama dengan customer ini. Pilih customer yang lain.</div>
        @else
            <div class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-gray-50 border-b border-gray-200 text-gray-700 text-xs font-semibold">
                            <tr>
                                <th class="py-3 px-4"></th>
                                <th class="py-3 px-4">Dipertahankan</th>
                                <th class="py-3 px-4">Digabung (disembunyikan)</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 text-gray-800">
                            <tr>
                                <td class="py-2.5 px-4 text-gray-600">Customer</td>
                                <td class="py-2.5 px-4 font-semibold">{{ $customer->name }}</td>
                                <td class="py-2.5 px-4 font-semibold">{{ $duplicate->name }}</td>
                            </tr>
                            <tr>
                                <td class="py-2.5 px-4 text-gray-600">Kode</td>
                                <td class="py-2.5 px-4 font-mono text-xs">{{ $customer->getDisplayCode() }}</td>
                                <td class="py-2.5 px-4 font-mono text-xs">{{ $duplicate->getDisplayCode() }}</td>
                            </tr>
                            <tr>
                                <td class="py-2.5 px-4 text-gray-600">NIK/NPWP</td>
                                <td class="py-2.5 px-4 font-mono text-xs">{{ $customer->nik_npwp ?: '-' }}</td>
                                <td class="py-2.5 px-4 font-mono text-xs">{{ $duplicate->nik_npwp ?: '-' }}</td>
                            </tr>
                            <tr>
                                <td class="py-2.5 px-4 text-gray-600">Cabang</td>
                                <td class="py-2.5 px-4">{{ $customer->cabang?->nama ?? 'Pusat' }}</td>
                                <td class="py-2.5 px-4">{{ $duplicate->cabang?->nama ?? 'Pusat' }}</td>
                            </tr>
                            @foreach ($docLabels as $table => $label)
                                <tr>
                                    <td class="py-2.5 px-4 text-gray-600">{{ $label }}</td>
                                    <td class="py-2.5 px-4 tabular-nums">{{ formatNumber($snapshots['survivor']['documents'][$table] ?? 0) }}</td>
                                    <td class="py-2.5 px-4 tabular-nums">{{ formatNumber($snapshots['merged']['documents'][$table] ?? 0) }}</td>
                                </tr>
                            @endforeach
                            <tr>
                                <td class="py-2.5 px-4 text-gray-600">Sisa piutang</td>
                                <td class="py-2.5 px-4 tabular-nums">{{ $rp($snapshots['survivor']['receivables']) }}</td>
                                <td class="py-2.5 px-4 tabular-nums">{{ $rp($snapshots['merged']['receivables']) }}</td>
                            </tr>
                            <tr>
                                <td class="py-2.5 px-4 text-gray-600">Saldo titipan dana</td>
                                <td class="py-2.5 px-4 tabular-nums">{{ $rp($snapshots['survivor']['deposit']) }}</td>
                                <td class="py-2.5 px-4 tabular-nums">{{ $rp($snapshots['merged']['deposit']) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            @if ($blocker)
                <div role="alert" class="bg-amber-50 border border-amber-300 rounded-2xl p-4 text-sm text-amber-900">
                    <p class="font-semibold">Belum bisa digabung</p>
                    <p class="mt-1">{{ $blocker }}</p>
                </div>
            @else
                @if ($docTotal($snapshots['merged']) > $docTotal($snapshots['survivor']))
                    <div class="bg-gray-50 border border-gray-300 rounded-2xl p-4 text-sm text-gray-800">
                        Customer dobel punya dokumen lebih banyak. Biasanya yang dipertahankan adalah yang paling banyak dipakai.
                        <a href="{{ route('master.customers.merge.create', ['customer' => $duplicate->id, 'merged_id' => $customer->id]) }}" class="font-semibold text-[#15803d] underline underline-offset-2">Tukar: pertahankan {{ $duplicate->name }} ({{ $duplicate->getDisplayCode() }})</a>
                    </div>
                @endif
                <div class="flex flex-col sm:flex-row sm:justify-end gap-2">
                    <a href="{{ route('master.customers.show', $customer) }}" class="inline-flex items-center justify-center px-4 py-2.5 text-sm font-semibold text-gray-700 bg-white border border-gray-300 rounded-xl hover:bg-gray-50 min-h-[44px]">Batal</a>
                    <button type="button" @click="$dispatch('open-modal-merge-customer')"
                        class="inline-flex items-center justify-center px-4 py-2.5 text-sm font-semibold text-white bg-[#15803d] hover:bg-[#166534] rounded-xl min-h-[44px] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] focus-visible:ring-offset-2">
                        Gabungkan
                    </button>
                </div>

                <x-confirmation-modal name="merge-customer" variant="warning" title="Gabungkan customer?" confirm-text="Ya, gabungkan"
                    :action="route('master.customers.merge.store', $customer)">
                    <p class="text-sm text-gray-600">Semua dokumen dan titipan dana {{ $duplicate->name }} ({{ $duplicate->getDisplayCode() }}) pindah ke {{ $customer->name }} ({{ $customer->getDisplayCode() }}).</p>
                    <input type="hidden" name="merged_id" value="{{ $duplicate->id }}">
                    <label for="merge-reason" class="block text-xs font-semibold text-gray-700 mt-3">Alasan (wajib, minimal 10 karakter)</label>
                    <textarea id="merge-reason" name="reason" rows="2" required minlength="10" maxlength="500"
                        class="mt-1 w-full px-3 py-2 text-sm border border-gray-300 rounded-xl focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]"
                        placeholder="Contoh: customer dobel, NPWP sama">{{ old('reason') }}</textarea>
                </x-confirmation-modal>
            @endif
        @endif
    @endif
</div>
@endsection
