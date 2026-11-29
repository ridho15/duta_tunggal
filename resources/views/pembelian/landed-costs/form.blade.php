@extends('layouts.app')

@section('title', ($cost ? 'Ubah ' . $cost->number : 'Catat Biaya Landed Cost') . ' · Duta Tunggal ERP')

@php
    $field = 'w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $rp = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $service = app(\App\Services\LandedCostService::class);
    $currencies = $receipt ? $service->currencyOptions($receipt) : collect();
    $items = $receipt ? $service->receiptItems($receipt) : collect();
    $goodsSupplier = $receipt?->purchaseOrder?->supplier;
    $supplierOptions = collect([$cost?->supplier, $goodsSupplier])->filter()->unique('id')
        ->map(fn ($s) => ['id' => (string) $s->id, 'label' => $s->perusahaan, 'subtext' => $s->code])->values()->all();
    $initialLines = old('lines', $cost
        ? $cost->lines->map(fn ($l) => ['description' => $l->description, 'amount' => (float) $l->amount, 'ppn_amount' => (float) $l->ppn_amount, 'masuk_hpp' => $l->masuk_hpp, 'expense_coa_id' => (string) ($l->expense_coa_id ?? '')])->all()
        : [['description' => '', 'amount' => '', 'ppn_amount' => 0, 'masuk_hpp' => true, 'expense_coa_id' => '']]);
    $initialLines = collect($initialLines)->map(fn ($l) => array_merge($l, ['masuk_hpp' => filter_var($l['masuk_hpp'] ?? false, FILTER_VALIDATE_BOOLEAN)]))->values();
    $defaultCurrency = old('currency_id', $cost?->currency_id ?? $currencies->last()['id'] ?? null);
@endphp

@section('content')
<div class="max-w-5xl mx-auto space-y-5">
    <nav class="flex items-center gap-2 text-xs font-semibold text-gray-600" aria-label="Breadcrumb">
        <a href="{{ route('pembelian.landed-costs.index') }}" class="hover:text-gray-900 hover:underline underline-offset-2">Biaya Landed Cost</a>
        <span aria-hidden="true">/</span>
        <span class="text-[#15803d] font-bold">{{ $cost ? $cost->number : 'Catat baru' }}</span>
    </nav>
    <div>
        <h1 class="text-2xl font-bold text-gray-900 tracking-tight">{{ $cost ? 'Ubah ' . $cost->number : 'Catat biaya landed cost' }}</h1>
        <p class="mt-1 text-sm text-gray-700">Satu dokumen = satu tagihan dari satu vendor untuk satu GR. Handling / sea freight dari supplier barang dicatat di sini juga dengan vendor = supplier barang.</p>
    </div>

    @unless ($receipt)
        <form method="GET" action="{{ route('pembelian.landed-costs.create') }}" class="bg-white rounded-2xl border border-gray-200 p-4 space-y-2" aria-label="Pilih GR">
            <x-searchable-select name="receipt_id" label="1. Pilih Penerimaan Barang (GR) yang menanggung biaya" :options="[]"
                :remote-url="route('pembelian.landed-costs.receipt-search')" :remote-min="1" placeholder="Cari no. GR, no. PO, atau supplier" :auto-submit="true" required />
            <p class="text-xs text-gray-600">Setelah GR dipilih, barang di GR tersebut tampil sebagai dasar pembagian biaya.</p>
        </form>
    @else
        <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="gr-title">
            <header class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 border-b border-gray-100">
                <h2 id="gr-title" class="text-sm font-bold text-gray-900">GR {{ $receipt->receipt_number }} · PO {{ $receipt->purchaseOrder?->po_number ?? '-' }} · {{ $goodsSupplier?->perusahaan ?? '-' }}</h2>
                @unless ($cost)<a href="{{ route('pembelian.landed-costs.create') }}" class="text-xs font-bold text-gray-700 hover:text-gray-900 hover:underline underline-offset-2">Ganti GR</a>@endunless
            </header>
            @if ($items->isEmpty())
                <p class="p-4 text-sm text-red-800 bg-red-50" role="alert">GR ini belum punya barang diterima yang bernilai. Biaya yang masuk HPP tidak bisa dibagi. Solusi: selesaikan QC / penerimaan, atau pilih GR lain.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                            <tr><th scope="col" class="px-4 py-2">Barang</th><th scope="col" class="px-4 py-2 text-right">Qty diterima</th><th scope="col" class="px-4 py-2 text-right">Harga beli (DPP)</th><th scope="col" class="px-4 py-2 text-right">Nilai</th><th scope="col" class="px-4 py-2 text-right">% serap</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @php $tv = (float) $items->sum('value_idr'); @endphp
                            @foreach ($items as $r)
                                <tr>
                                    <td class="px-4 py-2 text-gray-900">{{ $r['item']->product?->name }}<span class="block text-xs text-gray-600">{{ $r['item']->product?->sku }}</span></td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ rtrim(rtrim(number_format($r['qty'], 2, ',', '.'), '0'), ',') }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ $rp($r['unit_idr']) }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ $rp($r['value_idr']) }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ number_format($tv > 0 ? $r['value_idr'] / $tv * 100 : 0, 2, ',', '.') }}%</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <form method="POST" action="{{ $cost ? route('pembelian.landed-costs.update', $cost) : route('pembelian.landed-costs.store') }}"
              x-data="landedCostForm(@js($initialLines), {{ $ppnRate }})" class="space-y-5">
            @csrf
            @if ($cost) @method('PUT') @endif
            <input type="hidden" name="purchase_receipt_id" value="{{ $receipt->id }}">

            <section class="bg-white rounded-2xl border border-gray-200 p-4 grid grid-cols-1 sm:grid-cols-2 gap-4" aria-label="Data tagihan">
                <div class="sm:col-span-2">
                    <x-searchable-select name="supplier_id" label="Vendor penagih" :options="$supplierOptions" :value="(string) old('supplier_id', $cost?->supplier_id ?? $goodsSupplier?->id)"
                        :remote-url="route('pembelian.landed-costs.supplier-search')" :remote-min="2" placeholder="Supplier barang atau pihak ke-3" required
                        hint="Supplier barang untuk handling / sea freight; pihak ke-3 (trucking, EMKL, asuransi) untuk biayanya sendiri." />
                </div>
                <label class="text-xs font-semibold text-gray-700">No. tagihan vendor
                    <input type="text" name="supplier_ref" maxlength="100" value="{{ old('supplier_ref', $cost?->supplier_ref) }}" class="mt-1 {{ $field }}">
                </label>
                <label class="text-xs font-semibold text-gray-700">No. faktur pajak vendor
                    <input type="text" name="tax_invoice_number" maxlength="50" value="{{ old('tax_invoice_number', $cost?->tax_invoice_number) }}" class="mt-1 {{ $field }}">
                </label>
                <label class="text-xs font-semibold text-gray-700">Tanggal biaya
                    <input type="date" name="cost_date" required value="{{ old('cost_date', $cost?->cost_date?->toDateString() ?? now()->toDateString()) }}" class="mt-1 {{ $field }}">
                    @error('cost_date')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
                </label>
                <label class="text-xs font-semibold text-gray-700">Jatuh tempo
                    <input type="date" name="due_date" required value="{{ old('due_date', $cost?->due_date?->toDateString() ?? now()->addDays(30)->toDateString()) }}" class="mt-1 {{ $field }}">
                    @error('due_date')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
                </label>
                <label class="text-xs font-semibold text-gray-700 sm:col-span-2">Mata uang tagihan (kurs = kurs transaksi barang di PO)
                    <select name="currency_id" required class="cursor-pointer mt-1 {{ $field }}">
                        @foreach ($currencies as $c)
                            <option value="{{ $c['id'] }}" @selected((string) $defaultCurrency === (string) $c['id'])>{{ $c['code'] }}{{ $c['code'] !== 'IDR' ? ' · kurs ' . number_format($c['rate'], 2, ',', '.') : '' }}</option>
                        @endforeach
                    </select>
                    @error('currency_id')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
                </label>
            </section>

            <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="rincian">
                <header class="flex items-center justify-between gap-2 px-4 py-3 border-b border-gray-100">
                    <h2 id="rincian" class="text-sm font-bold text-gray-900">Rincian biaya</h2>
                    <button type="button" @click="add()" class="cursor-pointer min-h-9 px-3 py-1.5 rounded-lg border border-gray-300 bg-white text-xs font-bold text-gray-800 hover:bg-gray-50 active:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Tambah baris</button>
                </header>
                <div class="divide-y divide-gray-100">
                    <template x-for="(line, i) in lines" :key="line.key">
                        <div class="p-4 grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                            <label class="md:col-span-4 text-xs font-semibold text-gray-700">Keterangan
                                <input type="text" :name="`lines[${i}][description]`" x-model="line.description" maxlength="255" required placeholder="Mis. Sea freight, Handling, Trucking" class="mt-1 {{ $field }}">
                            </label>
                            <label class="md:col-span-2 text-xs font-semibold text-gray-700">Nominal (sebelum PPN)
                                <input type="number" min="0" step="0.01" :name="`lines[${i}][amount]`" x-model.number="line.amount" @input="syncPpn(line)" required class="mt-1 {{ $field }} text-right tabular-nums">
                            </label>
                            <div class="md:col-span-2 text-xs font-semibold text-gray-700">
                                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" x-model="line.kena_ppn" @change="syncPpn(line)" class="rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]"> Kena PPN</label>
                                <input type="number" min="0" step="0.01" :name="`lines[${i}][ppn_amount]`" x-model.number="line.ppn_amount" :readonly="!line.kena_ppn" :aria-label="`PPN baris ${i + 1}`" class="mt-1 {{ $field }} text-right tabular-nums read-only:bg-gray-50">
                            </div>
                            <div class="md:col-span-3 text-xs font-semibold text-gray-700">
                                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" x-model="line.masuk_hpp" class="rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]"> Masuk HPP</label>
                                <input type="hidden" :name="`lines[${i}][masuk_hpp]`" :value="line.masuk_hpp ? 1 : 0">
                                <select x-show="!line.masuk_hpp" :name="`lines[${i}][expense_coa_id]`" x-model="line.expense_coa_id" :required="!line.masuk_hpp" :aria-label="`Akun beban baris ${i + 1}`" class="cursor-pointer mt-1 {{ $field }}">
                                    <option value="">Pilih akun beban</option>
                                    @foreach ($expenseAccounts as $a)<option value="{{ $a->id }}">{{ $a->code }} · {{ $a->name }}</option>@endforeach
                                </select>
                                <p x-show="line.masuk_hpp" class="mt-1 text-xs font-normal text-gray-600">Dibagi ke barang GR sesuai % nilai.</p>
                            </div>
                            <div class="md:col-span-1 flex md:justify-end">
                                <button type="button" @click="remove(i)" x-show="lines.length > 1" :aria-label="`Hapus baris ${i + 1}`"
                                        class="cursor-pointer min-h-10 px-3 py-2 rounded-lg text-xs font-bold text-red-700 hover:bg-red-50 active:bg-red-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-300">Hapus</button>
                            </div>
                        </div>
                    </template>
                </div>
                <footer class="grid grid-cols-1 sm:grid-cols-3 gap-2 px-4 py-3 bg-gray-50 border-t border-gray-100 text-sm">
                    <div><span class="text-gray-700">Masuk HPP</span> <b class="tabular-nums" x-text="fmt(sum(l => l.masuk_hpp ? l.amount : 0))"></b></div>
                    <div><span class="text-gray-700">PPN Masukan</span> <b class="tabular-nums" x-text="fmt(sum(l => l.ppn_amount))"></b></div>
                    <div class="sm:text-right"><span class="text-gray-700">Hutang vendor</span> <b class="text-lg tabular-nums text-[#14532d]" x-text="fmt(sum(l => (parseFloat(l.amount) || 0) + (parseFloat(l.ppn_amount) || 0)))"></b></div>
                </footer>
                @error('lines')<p class="px-4 pb-3 text-xs font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
            </section>

            <label class="block bg-white rounded-2xl border border-gray-200 p-4 text-xs font-semibold text-gray-700">Catatan
                <textarea name="notes" rows="2" maxlength="1000" class="mt-1 {{ $field }}">{{ old('notes', $cost?->notes) }}</textarea>
            </label>

            <div class="sticky bottom-0 z-10 -mx-4 px-4 py-3 bg-white/95 border-t border-gray-200 flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                <a href="{{ $cost ? route('pembelian.landed-costs.show', $cost) : route('pembelian.landed-costs.index') }}" class="min-h-11 inline-flex items-center justify-center px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-800 hover:bg-gray-50">Batal</a>
                <button type="submit" name="action" value="draft" class="cursor-pointer min-h-11 px-5 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Simpan &amp; lihat serapan HPP</button>
            </div>
        </form>
    @endunless
</div>
@endsection

@push('scripts')
<script>
    function landedCostForm(initial, ppnRate) {
        let seq = 0;
        // PPN 12% × DPP Nilai Lain (11/12) = 11% efektif; tarif lain apa adanya
        const ppnOf = (amount) => Math.round((ppnRate === 12 ? Math.round(amount * 11 / 12) * 0.12 : amount * ppnRate / 100) * 100) / 100;
        return {
            lines: initial.map(l => ({ ...l, expense_coa_id: String(l.expense_coa_id ?? ''), kena_ppn: (parseFloat(l.ppn_amount) || 0) > 0, key: ++seq })),
            add() { this.lines.push({ description: '', amount: '', ppn_amount: 0, masuk_hpp: true, expense_coa_id: '', kena_ppn: false, key: ++seq }); },
            remove(i) { this.lines.splice(i, 1); },
            syncPpn(line) { line.ppn_amount = line.kena_ppn ? ppnOf(parseFloat(line.amount) || 0) : 0; },
            sum(fn) { return this.lines.reduce((s, l) => s + (parseFloat(fn(l)) || 0), 0); },
            fmt(v) { return v.toLocaleString('id-ID', { maximumFractionDigits: 2 }); },
        };
    }
</script>
@endpush
