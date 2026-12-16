@extends('layouts.app')

@section('title', $breakdown->breakdown_number . ' – Pecah Satuan')

@section('content')
<div class="max-w-4xl mx-auto space-y-6">
    <div class="flex items-center justify-between gap-3">
        <div>
            <div class="flex items-center gap-2 text-xs font-semibold text-gray-500 mb-1">
                <a href="{{ route('manufaktur.pecah-satuan.index') }}" class="hover:text-gray-700">Pecah Satuan</a>
                <span class="text-gray-300">/</span>
                <span class="text-[#15803d] font-bold">{{ $breakdown->breakdown_number }}</span>
            </div>
            <h1 class="text-xl font-semibold text-gray-900">{{ $breakdown->breakdown_number }}</h1>
            <p class="text-xs text-gray-500 mt-1">{{ $breakdown->date?->format('d/m/Y') }} · dibuat {{ $breakdown->creator->name }}</p>
        </div>
        <a href="{{ route('manufaktur.pecah-satuan.index') }}" class="px-4 py-2 bg-white border border-gray-200 hover:bg-gray-50 text-gray-700 text-xs sm:text-sm font-semibold rounded-xl shadow-sm transition">Kembali</a>
    </div>

    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 space-y-5">
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
            <div class="rounded-xl border border-gray-200 p-4">
                <div class="text-[11px] font-bold text-gray-500 mb-1">Keluar (barang asal)</div>
                <div class="font-semibold text-gray-900">{{ $breakdown->fromProduct->name }}</div>
                <div class="text-xs text-gray-500">{{ $breakdown->fromProduct->sku }} · {{ $breakdown->warehouse->name }}{{ $breakdown->from_rak_id ? ' · Rak '.$breakdown->fromRak->name : '' }}</div>
                <div class="mt-2 text-lg font-bold text-rose-600 tabular-nums">-{{ formatNumber($breakdown->from_qty) }}</div>
            </div>
            <div class="rounded-xl border border-gray-200 p-4">
                <div class="text-[11px] font-bold text-gray-500 mb-1">Masuk (barang hasil)</div>
                <div class="font-semibold text-gray-900">{{ $breakdown->toProduct->name }}</div>
                <div class="text-xs text-gray-500">{{ $breakdown->toProduct->sku }} · {{ $breakdown->toWarehouse->name }}{{ $breakdown->to_rak_id ? ' · Rak '.$breakdown->toRak->name : '' }}</div>
                <div class="mt-2 text-lg font-bold text-[#15803d] tabular-nums">+{{ formatNumber($breakdown->to_qty) }}</div>
            </div>
        </div>

        <dl class="grid grid-cols-2 sm:grid-cols-4 gap-3 rounded-xl bg-gray-50 p-4 text-xs">
            <div><dt class="text-gray-500">Nilai barang asal</dt><dd class="font-semibold text-gray-900 tabular-nums">Rp {{ formatNumber($breakdown->value) }}</dd></div>
            <div>
                <dt class="text-gray-500">Biaya produksi</dt>
                <dd class="font-semibold text-gray-900 tabular-nums">Rp {{ formatNumber($breakdown->production_cost) }}</dd>
                @if ($breakdown->production_cost > 0)
                    <dd class="text-gray-500">{{ $breakdown->cost_mode === 'per_unit' ? 'Rp '.formatNumber($breakdown->cost_input).' x '.formatNumber($breakdown->to_qty) : 'Total' }} · {{ $breakdown->costCoa->code }} {{ $breakdown->costCoa->name }}</dd>
                @endif
            </div>
            <div><dt class="text-gray-500">Nilai barang hasil</dt><dd class="font-semibold text-gray-900 tabular-nums">Rp {{ formatNumber($breakdown->totalValue()) }}</dd></div>
            <div><dt class="text-gray-500">HPP per unit hasil (transaksi ini)</dt><dd class="font-bold text-[#15803d] tabular-nums">Rp {{ formatNumber($breakdown->totalValue() / max($breakdown->to_qty, 0.01)) }}</dd></div>
        </dl>

        @if ($breakdown->notes)
            <div>
                <div class="text-[11px] font-bold text-gray-500 mb-1">Keterangan</div>
                <p class="text-sm text-gray-800 whitespace-pre-line">{{ $breakdown->notes }}</p>
            </div>
        @endif

        <div>
            <div class="text-[11px] font-bold text-gray-500 mb-2">Jurnal</div>
            @if ($breakdown->journalEntries->isEmpty())
                <p class="text-xs text-gray-500">Tidak ada jurnal: akun persediaan kedua barang sama dan tidak ada biaya produksi, jadi nilainya hanya berpindah antar barang.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="text-gray-500 text-[11px]"><tr><th scope="col" class="py-2 pr-4 font-bold">Akun</th><th scope="col" class="py-2 pr-4 font-bold text-right">Debit</th><th scope="col" class="py-2 font-bold text-right">Kredit</th></tr></thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($breakdown->journalEntries as $je)
                                <tr>
                                    <td class="py-2 pr-4 text-gray-800">{{ $je->coa?->code }} {{ $je->coa?->name }}</td>
                                    <td class="py-2 pr-4 text-right">{{ $je->debit > 0 ? 'Rp '.formatNumber($je->debit) : '' }}</td>
                                    <td class="py-2 text-right">{{ $je->credit > 0 ? 'Rp '.formatNumber($je->credit) : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
