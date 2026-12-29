@extends('layouts.app', ['title' => 'Piutang ' . $customer->name])

@section('content')
@php
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $today = now()->startOfDay();
    $hasLegacy = $invoices->contains(fn ($i) => str_starts_with((string) $i->invoice_number, 'LEGACY-'));
@endphp
<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-4">
        <div>
            <nav class="flex items-center gap-1.5 text-xs text-gray-500 mb-1">
                <span>Penjualan</span>
                <span class="text-gray-300">/</span>
                <a href="{{ route('penjualan.piutang.index') }}" class="hover:text-gray-800 underline-offset-2 hover:underline">Piutang Customer</a>
                <span class="text-gray-300">/</span>
                <span class="text-gray-700 font-semibold">{{ $customer->name }}</span>
            </nav>
            <h1 class="text-xl font-semibold text-gray-900">{{ $customer->name }}</h1>
            <p class="text-sm text-gray-600 mt-1">
                {{ $customer->tipe_pembayaran ?: '-' }}
                @if($customer->tempo_kredit) · tempo {{ $customer->tempo_kredit }} hari @endif
                · limit {{ (float) $customer->kredit_limit > 0 ? $rp($customer->kredit_limit) : 'belum diisi' }}
            </p>
        </div>
        @accessRoute('penjualan.receipts.create')
        <a href="{{ route('penjualan.receipts.create', ['customer_id' => $customer->id]) }}"
           class="inline-flex items-center justify-center bg-[#15803d] hover:bg-[#166534] text-white px-4 py-2.5 rounded-xl font-semibold text-sm min-h-[44px] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d] focus-visible:ring-offset-2">
            Catat Penerimaan
        </a>
        @endaccessRoute
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white border border-gray-200 rounded-2xl p-4">
            <span class="text-xs font-semibold text-gray-600 block">Sisa piutang</span>
            <div class="text-xl font-bold text-gray-900 mt-1 tabular-nums">{{ $rp($totals->sisa) }}</div>
            <span class="text-xs text-gray-600 mt-0.5 block">{{ number_format((int) $totals->invoice_count, 0, ',', '.') }} invoice terbuka</span>
        </div>
        <div class="bg-white border border-amber-300 rounded-2xl p-4">
            <span class="text-xs font-semibold text-amber-900 block">Lewat jatuh tempo</span>
            <div class="text-xl font-bold text-amber-900 mt-1 tabular-nums">{{ $rp($totals->lewat) }}</div>
            <span class="text-xs text-gray-600 mt-0.5 block">Menahan persetujuan SO baru</span>
        </div>
        <div class="bg-white border border-gray-200 rounded-2xl p-4">
            <span class="text-xs font-semibold text-gray-600 block">Belum jatuh tempo</span>
            <div class="text-xl font-bold text-gray-900 mt-1 tabular-nums">{{ $rp((float) $totals->sisa - (float) $totals->lewat) }}</div>
            <span class="text-xs text-gray-600 mt-0.5 block">Per {{ now()->format('d/m/Y') }}</span>
        </div>
    </div>

    @if($hasLegacy)
        <div class="bg-gray-50 border border-gray-300 rounded-2xl p-4 text-sm text-gray-800">
            Invoice berawalan <strong>LEGACY-</strong> dipindahkan dari V1. Kolom "Status di V1" menunjukkan status bayarnya di V1.
            Kalau di V1 tertulis Lunas tetapi di sini masih ada sisa, pembayarannya tidak ikut terpindah: cocokkan dengan bukti bayar, lalu catat lewat Catat Penerimaan.
        </div>
    @endif

    <div class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-gray-50 border-b border-gray-200 text-gray-700 text-xs font-semibold">
                    <tr>
                        <th class="py-3 px-4">Invoice</th>
                        <th class="py-3 px-4">Tanggal</th>
                        <th class="py-3 px-4">Jatuh tempo</th>
                        <th class="py-3 px-4 text-right">Total</th>
                        <th class="py-3 px-4 text-right">Dibayar</th>
                        <th class="py-3 px-4 text-right">Sisa</th>
                        <th class="py-3 px-4">Status di V1</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 text-gray-800">
                    @forelse($invoices as $inv)
                        @php
                            $due = $inv->due_date ? \Carbon\Carbon::parse($inv->due_date)->startOfDay() : null;
                            $late = $due && $due->lt($today) ? (int) $due->diffInDays($today) : 0;
                        @endphp
                        <tr class="hover:bg-gray-50">
                            <td class="py-3 px-4">
                                @accessRoute('penjualan.invoices.show')
                                    <a href="{{ route('penjualan.invoices.show', $inv->invoice_id) }}" class="font-semibold text-gray-900 hover:text-[#15803d] underline-offset-2 hover:underline">{{ $inv->invoice_number }}</a>
                                @else
                                    <span class="font-semibold text-gray-900">{{ $inv->invoice_number }}</span>
                                @endaccessRoute
                            </td>
                            <td class="py-3 px-4 tabular-nums">{{ $inv->invoice_date ? \Carbon\Carbon::parse($inv->invoice_date)->format('d/m/Y') : '-' }}</td>
                            <td class="py-3 px-4 tabular-nums">
                                {{ $due ? $due->format('d/m/Y') : '-' }}
                                @if($late > 0)
                                    <span class="block text-xs font-semibold text-amber-900">Telat {{ number_format($late, 0, ',', '.') }} hari</span>
                                @endif
                            </td>
                            <td class="py-3 px-4 text-right tabular-nums">{{ $rp($inv->total) }}</td>
                            <td class="py-3 px-4 text-right tabular-nums">{{ $rp($inv->paid) }}</td>
                            <td class="py-3 px-4 text-right tabular-nums font-semibold">{{ $rp($inv->remaining) }}</td>
                            <td class="py-3 px-4">
                                @if(str_starts_with((string) $inv->invoice_number, 'LEGACY-'))
                                    <span class="{{ $inv->v1_status === 'Lunas' ? 'font-semibold text-red-800' : 'text-gray-800' }}">{{ $inv->v1_status ?: 'Tidak tercatat' }}</span>
                                @else
                                    <span class="text-gray-500">Invoice V2</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="py-12 text-center text-sm text-gray-700">
                                Tidak ada piutang terbuka untuk customer ini.
                                <a href="{{ route('penjualan.piutang.index') }}" class="ml-1 font-semibold text-[#15803d] underline underline-offset-2">Kembali ke daftar</a>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if($invoices->hasPages())
            <div class="p-4 border-t border-gray-200 bg-gray-50">{{ $invoices->links() }}</div>
        @endif
    </div>
</div>
@endsection
