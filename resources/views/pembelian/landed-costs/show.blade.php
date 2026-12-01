@extends('layouts.app')

@section('title', $cost->number . ' · Biaya Landed Cost · Duta Tunggal ERP')

@php
    $field = 'w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $rp = fn ($v, $d = 0) => 'Rp ' . number_format((float) $v, $d, ',', '.');
    $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', '.'), '0'), ',');
    $code = $cost->currency?->code ?? 'IDR';
    $money = fn ($v) => $code === 'IDR' ? $rp($v) : $code . ' ' . number_format((float) $v, 2, ',', '.');
    $tone = ['draft' => 'bg-gray-50 text-gray-700 border-gray-300', 'posted' => 'bg-[#f0fdf4] text-[#14532d] border-[#86efac]', 'cancelled' => 'bg-red-50 text-red-800 border-red-200'];
    $posted = $cost->status === \App\Models\LandedCost::STATUS_POSTED;
    // Rincian serapan: tersimpan (posting) atau pratinjau (draf)
    $rows = $posted || $cost->status === 'cancelled'
        ? $cost->allocations->map(fn ($a) => ['product' => $a->product, 'unit_idr' => $a->qty > 0 ? $a->goods_value_idr / $a->qty : 0] + $a->withoutRelations()->toArray())->all()
        : ($preview ?? []);
    $ap = $cost->invoice?->accountPayable;
@endphp

@section('content')
<div class="max-w-6xl mx-auto space-y-5">
    <nav class="flex items-center gap-2 text-xs font-semibold text-gray-600" aria-label="Breadcrumb">
        <a href="{{ route('pembelian.landed-costs.index') }}" class="hover:text-gray-900 hover:underline underline-offset-2">Biaya Landed Cost</a>
        <span aria-hidden="true">/</span>
        <span class="text-[#15803d] font-bold">{{ $cost->number }}</span>
    </nav>

    <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-4">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-2xl font-bold text-gray-900 tracking-tight">{{ $cost->number }}</h1>
                <span class="inline-flex px-2 py-0.5 rounded-md border text-xs font-semibold {{ $tone[$cost->status] ?? '' }}">{{ $cost->statusLabel() }}</span>
            </div>
            <p class="mt-1 text-sm text-gray-700">
                {{ $cost->supplier?->perusahaan ?? '-' }} · GR {{ $cost->purchaseReceipt?->receipt_number }} · PO {{ $cost->purchaseReceipt?->purchaseOrder?->po_number ?? '-' }}
                · {{ $cost->cost_date?->format('d M Y') }}{{ $cost->supplier_ref ? ' · Tagihan ' . $cost->supplier_ref : '' }}
            </p>
            @if ($cost->status === 'cancelled')
                <p class="mt-2 text-sm text-red-800">Dibatalkan {{ $cost->cancelled_at?->format('d M Y H:i') }}: {{ $cost->cancel_reason }}</p>
            @endif
        </div>
        <div class="flex flex-wrap gap-2">
            @if ($cost->isEditable())
                @accessRoute('pembelian.landed-costs.update')
                    <a href="{{ route('pembelian.landed-costs.edit', $cost) }}" class="min-h-11 inline-flex items-center px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-800 hover:bg-gray-50">Ubah</a>
                @endaccessRoute
                @accessRoute('pembelian.landed-costs.post')
                    <button type="button" @click="$dispatch('open-modal-post-lc')" @disabled($previewError) class="cursor-pointer min-h-11 px-5 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Posting</button>
                @endaccessRoute
            @endif
            @if ($cost->status !== 'cancelled')
                @accessRoute('pembelian.landed-costs.cancel')
                    <button type="button" @click="$dispatch('open-modal-cancel-lc')" class="cursor-pointer min-h-11 px-4 py-2 rounded-xl border border-red-300 bg-white text-sm font-bold text-red-700 hover:bg-red-50 active:bg-red-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-300">Batalkan</button>
                @endaccessRoute
            @endif
            @if ($posted && $ap && (float) $ap->remaining > 0)
                @accessRoute('pembelian.payments.create')
                    <a href="{{ route('pembelian.payments.create', ['supplier_id' => $cost->supplier_id, 'invoice_id' => $cost->invoice_id]) }}" class="min-h-11 inline-flex items-center px-4 py-2 rounded-xl border border-[#15803d] bg-white text-sm font-bold text-[#15803d] hover:bg-[#f0fdf4]">Bayar hutang</a>
                @endaccessRoute
            @endif
        </div>
    </div>

    <dl class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div class="bg-white rounded-2xl border border-gray-200 p-4"><dt class="text-xs font-semibold text-gray-600">Biaya (sebelum PPN)</dt><dd class="mt-1 text-lg font-bold tabular-nums text-gray-900">{{ $money($cost->subtotal) }}</dd></div>
        <div class="bg-white rounded-2xl border border-gray-200 p-4"><dt class="text-xs font-semibold text-gray-600">PPN Masukan</dt><dd class="mt-1 text-lg font-bold tabular-nums text-gray-900">{{ $money($cost->ppn_total) }}</dd></div>
        <div class="bg-white rounded-2xl border border-gray-200 p-4"><dt class="text-xs font-semibold text-gray-600">Masuk HPP</dt><dd class="mt-1 text-lg font-bold tabular-nums text-gray-900">{{ $rp($cost->hpp_total_idr) }}</dd></div>
        <div class="bg-[#f0fdf4] rounded-2xl border border-[#86efac] p-4"><dt class="text-xs font-semibold text-[#14532d]">Hutang vendor</dt>
            <dd class="mt-1 text-lg font-bold tabular-nums text-[#14532d]">{{ $rp($cost->total_idr) }}</dd>
            @if ($code !== 'IDR')<dd class="text-xs text-[#14532d]">{{ $money($cost->total) }} × kurs {{ number_format($cost->exchange_rate, 2, ',', '.') }}</dd>@endif
            @if ($ap)<dd class="text-xs text-[#14532d]">Sisa {{ $rp($ap->remaining) }}</dd>@endif
        </div>
    </dl>

    <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="baris">
        <h2 id="baris" class="px-4 py-3 border-b border-gray-100 text-sm font-bold text-gray-900">Rincian biaya</h2>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                    <tr><th scope="col" class="px-4 py-2">Keterangan</th><th scope="col" class="px-4 py-2 text-right">Nominal</th><th scope="col" class="px-4 py-2 text-right">PPN</th><th scope="col" class="px-4 py-2">Dicatat ke</th></tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($cost->lines as $l)
                        <tr>
                            <td class="px-4 py-2 text-gray-900">{{ $l->description }}</td>
                            <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap">{{ $money($l->amount) }}</td>
                            <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap">{{ $money($l->ppn_amount) }}</td>
                            <td class="px-4 py-2 text-gray-800">{{ $l->masuk_hpp ? 'HPP barang GR' : ($l->expenseCoa ? $l->expenseCoa->code . ' · ' . $l->expenseCoa->name : '-') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="serap">
        <header class="px-4 py-3 border-b border-gray-100">
            <h2 id="serap" class="text-sm font-bold text-gray-900">Serapan ke HPP {{ $posted ? '' : '(pratinjau)' }}</h2>
            <p class="text-xs text-gray-600">% serap = nilai barang ÷ total nilai GR · serapan per pcs = serapan ÷ qty · averaging: seluruh biaya menaikkan HPP rata-rata stok yang tersisa dan terasa di penjualan berikutnya; penjualan yang sudah lewat tidak diubah. Bila stok produk sudah habis, biayanya langsung ke HPP Penjualan.</p>
        </header>
        @if ($previewError)
            <p class="p-4 text-sm text-red-800 bg-red-50" role="alert">{{ $previewError }}</p>
        @elseif ($rows === [])
            <p class="p-4 text-sm text-gray-700">Tidak ada biaya yang masuk HPP.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                        <tr>
                            <th scope="col" class="px-3 py-2">Barang</th><th scope="col" class="px-3 py-2 text-right">Qty</th><th scope="col" class="px-3 py-2 text-right">Harga beli</th>
                            <th scope="col" class="px-3 py-2 text-right">% serap</th><th scope="col" class="px-3 py-2 text-right">Serapan</th><th scope="col" class="px-3 py-2 text-right">Per pcs</th>
                            <th scope="col" class="px-3 py-2 text-right">HPP GR baru</th><th scope="col" class="px-3 py-2 text-right">Ke stok</th><th scope="col" class="px-3 py-2 text-right">Ke HPP (stok habis)</th>
                            @if ($posted)<th scope="col" class="px-3 py-2 text-right">HPP rata-rata</th>@endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($rows as $r)
                            <tr>
                                <td class="px-3 py-2 text-gray-900">{{ $r['product']?->name ?? '-' }}<span class="block text-xs text-gray-600">{{ $r['product']?->sku }}</span></td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $qty($r['qty']) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $rp($r['unit_idr'], 2) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ number_format($r['share_pct'], 2, ',', '.') }}%</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $rp($r['absorbed_idr']) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $rp($r['per_unit_idr'], 2) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums font-semibold whitespace-nowrap">{{ $rp($r['unit_idr'] + $r['per_unit_idr'], 2) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $rp($r['stock_idr']) }}<span class="block text-xs text-gray-600">{{ $qty($r['stock_qty']) }} pcs</span></td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $rp($r['sold_idr']) }}</td>
                                @if ($posted)<td class="px-3 py-2 text-right tabular-nums whitespace-nowrap"><b>{{ $rp($r['cost_after'], 2) }}</b><span class="block text-xs text-gray-600">dari {{ $rp($r['cost_before'], 2) }}</span></td>@endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    @if ($cost->journalEntries->isNotEmpty())
        <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="jurnal">
            <h2 id="jurnal" class="px-4 py-3 border-b border-gray-100 text-sm font-bold text-gray-900">Jurnal</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                        <tr><th scope="col" class="px-4 py-2">Tanggal</th><th scope="col" class="px-4 py-2">Akun</th><th scope="col" class="px-4 py-2">Keterangan</th><th scope="col" class="px-4 py-2 text-right">Debit</th><th scope="col" class="px-4 py-2 text-right">Kredit</th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($cost->journalEntries as $e)
                            <tr>
                                <td class="px-4 py-2 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($e->date)->format('d/m/Y') }}</td>
                                <td class="px-4 py-2 whitespace-nowrap">{{ $e->coa?->code }} · {{ $e->coa?->name }}</td>
                                <td class="px-4 py-2 text-gray-800">{{ $e->description }}</td>
                                <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap">{{ (float) $e->debit > 0 ? $rp($e->debit, 2) : '' }}</td>
                                <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap">{{ (float) $e->credit > 0 ? $rp($e->credit, 2) : '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <x-confirmation-modal name="post-lc" title="Posting {{ $cost->number }}?" variant="success" confirm-text="Ya, posting" :action="route('pembelian.landed-costs.post', $cost)">
        <p class="text-sm text-gray-700">HPP barang di GR diperbarui sesuai tabel serapan, dan hutang {{ $rp($cost->total_idr) }} ke {{ $cost->supplier?->perusahaan }} tercatat. Setelah posting, dokumen tidak bisa diubah (hanya dibatalkan selama belum dibayar).</p>
    </x-confirmation-modal>
    <x-confirmation-modal name="cancel-lc" title="Batalkan {{ $cost->number }}?" variant="danger" confirm-text="Ya, batalkan" :action="route('pembelian.landed-costs.cancel', $cost)">
        <p class="text-sm text-gray-700 mb-2">{{ $posted ? 'Jurnal dibalik, HPP barang yang masih di stok diturunkan kembali, dan hutang ditutup. Hanya bisa bila hutang belum dibayar.' : 'Draf ditandai batal.' }}</p>
        <label class="block text-xs font-semibold text-gray-700">Alasan
            <input type="text" name="cancel_reason" required maxlength="255" class="mt-1 {{ $field }}">
        </label>
    </x-confirmation-modal>
</div>
@endsection
