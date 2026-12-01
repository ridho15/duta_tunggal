@extends('layouts.app')

@section('title', $bill->number . ' · Tagihan Biaya Vendor · Duta Tunggal ERP')

@php
    $field = 'w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $rp = fn ($v, $d = 0) => 'Rp ' . number_format((float) $v, $d, ',', '.');
    $label = $bill->statusLabel();
    $tone = ['Belum dibayar' => 'bg-amber-50 text-amber-900 border-amber-300', 'Dibayar sebagian' => 'bg-amber-50 text-amber-900 border-amber-300',
        'Lunas' => 'bg-[#f0fdf4] text-[#14532d] border-[#86efac]', 'Dibatalkan' => 'bg-red-50 text-red-800 border-red-200'];
    $ap = $bill->invoice?->accountPayable;
    $paid = $bill->paidAmount() > 0.01;
@endphp

@section('content')
<div class="max-w-5xl mx-auto space-y-5">
    <nav class="flex items-center gap-2 text-xs font-semibold text-gray-600" aria-label="Breadcrumb">
        <a href="{{ route('pembelian.cost-bills.index') }}" class="hover:text-gray-900 hover:underline underline-offset-2">Tagihan Biaya Vendor</a>
        <span aria-hidden="true">/</span>
        <span class="text-[#15803d] font-bold">{{ $bill->number }}</span>
    </nav>

    <div class="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-4">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-2xl font-bold text-gray-900 tracking-tight">{{ $bill->number }}</h1>
                <span class="inline-flex px-2 py-0.5 rounded-md border text-xs font-semibold {{ $tone[$label] ?? '' }}">{{ $label }}</span>
            </div>
            <p class="mt-1 text-sm text-gray-700 break-words">
                {{ $bill->supplier?->perusahaan ?? '-' }} · Tagihan {{ $bill->supplier_ref }}{{ $bill->tax_invoice_number ? ' · Faktur pajak ' . $bill->tax_invoice_number : '' }}
                · {{ $bill->bill_date?->format('d/m/Y') }}, jatuh tempo {{ $bill->due_date?->format('d/m/Y') }}
            </p>
            @if ($bill->isCancelled())
                <p class="mt-2 text-sm text-red-800">Dibatalkan {{ $bill->cancelled_at?->format('d/m/Y H:i') }}: {{ $bill->cancel_reason }}</p>
            @endif
        </div>
        <div class="flex flex-wrap gap-2">
            @if (! $bill->isCancelled() && $ap && (float) $ap->remaining > 0.01)
                @accessRoute('pembelian.payments.create')
                    <a href="{{ route('pembelian.payments.create', ['supplier_id' => $bill->supplier_id, 'invoice_id' => $bill->invoice_id]) }}" class="min-h-11 inline-flex items-center px-4 py-2 rounded-xl bg-[#15803d] text-sm font-bold text-white hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Bayar hutang</a>
                @endaccessRoute
            @endif
            @if (! $bill->isCancelled())
                @accessRoute('pembelian.cost-bills.cancel')
                    @if ($paid)
                        <p class="text-xs text-gray-700 max-w-xs">Tidak bisa dibatalkan: sudah ada pembayaran. Batalkan pembayarannya dulu di Pembayaran Hutang.</p>
                    @else
                        <button type="button" @click="$dispatch('open-modal-cancel-bill')" class="cursor-pointer min-h-11 px-4 py-2 rounded-xl border border-red-300 bg-white text-sm font-bold text-red-700 hover:bg-red-50 active:bg-red-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-300">Batalkan</button>
                    @endif
                @endaccessRoute
            @endif
        </div>
    </div>

    <dl class="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <div class="bg-white rounded-2xl border border-gray-200 p-4"><dt class="text-xs font-semibold text-gray-600">Jumlah REF</dt><dd class="mt-1 text-lg font-bold tabular-nums text-gray-900">{{ $rp($bill->subtotal) }}</dd></div>
        <div class="bg-white rounded-2xl border border-gray-200 p-4"><dt class="text-xs font-semibold text-gray-600">PPN Masukan</dt><dd class="mt-1 text-lg font-bold tabular-nums text-gray-900">{{ $rp($bill->ppn_amount) }}</dd></div>
        <div class="col-span-2 bg-[#f0fdf4] rounded-2xl border border-[#86efac] p-4"><dt class="text-xs font-semibold text-[#14532d]">Hutang vendor</dt>
            <dd class="mt-1 text-xl font-bold tabular-nums text-[#14532d]">{{ $rp($bill->total) }}</dd>
            @if ($ap && ! $bill->isCancelled())<dd class="text-xs text-[#14532d]">Dibayar {{ $rp($ap->paid) }} · sisa {{ $rp($ap->remaining) }}. PPh 23 dipotong saat bayar.</dd>@endif
        </div>
    </dl>

    <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="ref-title">
        <h2 id="ref-title" class="px-4 py-3 border-b border-gray-100 text-sm font-bold text-gray-900">REF yang ditagih</h2>
        @if ($bill->costs->isEmpty())
            <p class="px-4 py-5 text-sm text-gray-700">{{ $bill->isCancelled() ? 'Tagihan dibatalkan; REF-nya sudah kembali "belum ditagih" dan bisa ditagih lagi.' : 'Tidak ada REF pada tagihan ini.' }}</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                        <tr><th scope="col" class="px-4 py-2">REF</th><th scope="col" class="px-4 py-2">Invoice pembelian</th><th scope="col" class="px-4 py-2">Keterangan</th><th scope="col" class="px-4 py-2 text-right">Nominal</th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($bill->costs as $c)
                            <tr>
                                <td class="px-4 py-2 font-bold text-gray-900 whitespace-nowrap">{{ $c->number }}</td>
                                <td class="px-4 py-2 whitespace-nowrap">
                                    @if ($c->invoice)
                                        @accessRoute('pembelian.invoices.show')
                                            <a href="{{ route('pembelian.invoices.show', $c->invoice_id) }}#biaya-pembelian" class="font-semibold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">{{ $c->invoice->invoice_number }}</a>
                                        @else
                                            {{ $c->invoice->invoice_number }}
                                        @endaccessRoute
                                    @else
                                        -
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-gray-800 min-w-40">{{ $c->description }}</td>
                                <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap">{{ $rp($c->amount_idr, 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    @if ($bill->journalEntries->isNotEmpty())
        <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="jurnal">
            <h2 id="jurnal" class="px-4 py-3 border-b border-gray-100 text-sm font-bold text-gray-900">Jurnal</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                        <tr><th scope="col" class="px-4 py-2">Tanggal</th><th scope="col" class="px-4 py-2">Akun</th><th scope="col" class="px-4 py-2">Keterangan</th><th scope="col" class="px-4 py-2 text-right">Debit</th><th scope="col" class="px-4 py-2 text-right">Kredit</th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($bill->journalEntries as $e)
                            <tr>
                                <td class="px-4 py-2 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($e->date)->format('d/m/Y') }}</td>
                                <td class="px-4 py-2 whitespace-nowrap">{{ $e->coa?->code }} · {{ $e->coa?->name }}</td>
                                <td class="px-4 py-2 text-gray-800 min-w-56">{{ $e->description }}</td>
                                <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap">{{ (float) $e->debit > 0 ? $rp($e->debit, 2) : '' }}</td>
                                <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap">{{ (float) $e->credit > 0 ? $rp($e->credit, 2) : '' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if (! $bill->isCancelled() && ! $paid)
        @accessRoute('pembelian.cost-bills.cancel')
            <x-confirmation-modal name="cancel-bill" title="Batalkan {{ $bill->number }}?" variant="danger" confirm-text="Ya, batalkan tagihan" :action="route('pembelian.cost-bills.cancel', $bill)">
                <p class="text-sm text-gray-700 mb-2">Jurnal dibalik, hutang ke {{ $bill->supplier?->perusahaan }} ditutup, dan REF kembali "belum ditagih". HPP barang tidak berubah.</p>
                <label class="block text-xs font-semibold text-gray-700">Alasan pembatalan
                    <input type="text" name="cancel_reason" required maxlength="255" class="mt-1 {{ $field }}">
                </label>
            </x-confirmation-modal>
        @endaccessRoute
    @endif
</div>
@endsection
