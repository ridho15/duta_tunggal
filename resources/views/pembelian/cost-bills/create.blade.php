@extends('layouts.app')

@section('title', 'Buat Tagihan Biaya Vendor · Duta Tunggal ERP')

@php
    $field = 'w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
@endphp

@section('content')
<div class="max-w-5xl mx-auto space-y-5">
    <nav class="flex items-center gap-2 text-xs font-semibold text-gray-600" aria-label="Breadcrumb">
        <a href="{{ route('pembelian.cost-bills.index') }}" class="hover:text-gray-900 hover:underline underline-offset-2">Tagihan Biaya Vendor</a>
        <span aria-hidden="true">/</span>
        <span class="text-[#15803d] font-bold">Buat baru</span>
    </nav>
    <div>
        <h1 class="text-2xl font-bold text-gray-900 tracking-tight">Buat tagihan biaya vendor</h1>
        <p class="mt-1 text-sm text-gray-700">Pilih vendor dan REF yang ia tagih (boleh lebih dari satu, dari invoice pembelian mana saja). Nominal REF ditarik otomatis dan tidak bisa diubah; isi PPN bila vendor mengenakan PPN.</p>
    </div>

    @if ($unbilledCount === 0 && $selected->isEmpty())
        <div class="bg-white rounded-2xl border border-gray-200 p-6 text-sm text-gray-700 space-y-2">
            <p><b>Belum ada REF yang bisa ditagih.</b> REF dibuat dari halaman Invoice Pembelian, bagian "Biaya pembelian (landed cost)", tombol "Simpan &amp; posting REF".</p>
            @accessRoute('pembelian.invoices.index')
                <a href="{{ route('pembelian.invoices.index') }}" class="inline-flex min-h-10 items-center font-bold text-[#15803d] hover:underline underline-offset-2">Buka Invoice Pembelian</a>
            @endaccessRoute
        </div>
    @else
        <form id="bill-form" method="POST" action="{{ route('pembelian.cost-bills.store') }}" x-data="costBillForm(@js($selected), {{ $ppnRate }}, @js(old('ppn_amount')))" class="space-y-5">
            @csrf
            <section class="bg-white rounded-2xl border border-gray-200 p-4 grid grid-cols-1 sm:grid-cols-2 gap-4" aria-label="Data tagihan">
                <div class="sm:col-span-2">
                    <x-searchable-select name="supplier_id" label="Vendor penagih" :options="$supplierOptions" :value="(string) old('supplier_id')"
                        :remote-url="route('pembelian.cost-bills.supplier-search')" :remote-min="2" placeholder="Cari nama atau kode vendor" required
                        hint="Vendor pihak ke-3 yang menagih (trucking, EMKL, asuransi). Ketik minimal 2 huruf." />
                </div>
                <label class="text-xs font-semibold text-gray-700">No. tagihan vendor
                    <input type="text" name="supplier_ref" required maxlength="100" value="{{ old('supplier_ref') }}" class="mt-1 {{ $field }}">
                    @error('supplier_ref')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
                </label>
                <label class="text-xs font-semibold text-gray-700">No. faktur pajak vendor (bila ada PPN)
                    <input type="text" name="tax_invoice_number" maxlength="50" value="{{ old('tax_invoice_number') }}" class="mt-1 {{ $field }}">
                </label>
                <label class="text-xs font-semibold text-gray-700">Tanggal tagihan
                    <input type="date" name="bill_date" required value="{{ old('bill_date', now()->toDateString()) }}" class="mt-1 {{ $field }}">
                    @error('bill_date')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
                </label>
                <label class="text-xs font-semibold text-gray-700">Jatuh tempo
                    <input type="date" name="due_date" required value="{{ old('due_date', now()->addDays(30)->toDateString()) }}" class="mt-1 {{ $field }}">
                    @error('due_date')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
                </label>
            </section>

            <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="ref-title">
                <header class="px-4 py-3 border-b border-gray-100 space-y-2">
                    <h2 id="ref-title" class="text-sm font-bold text-gray-900">REF yang ditagih</h2>
                    <div @option-selected="add($event.detail)">
                        <x-searchable-select name="ref_lookup" label="Cari REF belum ditagih" :options="[]" :remote-url="route('pembelian.cost-bills.ref-search')" :remote-min="1"
                            placeholder="No. REF, no. invoice pembelian, atau keterangan" hint="Pilih satu per satu; REF yang dipilih masuk ke tabel di bawah." />
                    </div>
                </header>
                <p x-show="refs.length === 0" class="px-4 py-5 text-sm text-gray-700">Belum ada REF dipilih. Cari REF di atas (ketik minimal 1 karakter).</p>
                <div x-show="refs.length > 0" class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                            <tr><th scope="col" class="px-4 py-2">REF</th><th scope="col" class="px-4 py-2">Invoice pembelian</th><th scope="col" class="px-4 py-2">Keterangan</th><th scope="col" class="px-4 py-2 text-right">Nominal</th><th scope="col" class="px-4 py-2"><span class="sr-only">Aksi</span></th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <template x-for="(r, i) in refs" :key="r.id">
                                <tr>
                                    <td class="px-4 py-2 font-bold text-gray-900 whitespace-nowrap"><span x-text="r.number"></span><input type="hidden" name="ref_ids[]" :value="r.id"></td>
                                    <td class="px-4 py-2 whitespace-nowrap" x-text="r.invoice"></td>
                                    <td class="px-4 py-2" x-text="r.description"></td>
                                    <td class="px-4 py-2 text-right tabular-nums whitespace-nowrap" x-text="fmt(r.amount)"></td>
                                    <td class="px-4 py-2 text-right"><button type="button" @click="refs.splice(i, 1); syncPpn()" :aria-label="`Hapus ${r.number}`" class="cursor-pointer min-h-10 px-3 rounded-lg text-xs font-bold text-red-700 hover:bg-red-50 active:bg-red-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-300">Hapus</button></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
                @error('ref_ids')<p class="px-4 py-2 text-xs font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
                <footer class="grid grid-cols-1 sm:grid-cols-3 gap-3 px-4 py-3 bg-gray-50 border-t border-gray-100 text-sm sm:items-end">
                    <div><span class="text-gray-700">Jumlah REF</span> <b class="block tabular-nums" x-text="fmt(subtotal())"></b></div>
                    <div class="text-xs font-semibold text-gray-700">
                        <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" x-model="kenaPpn" @change="syncPpn()" class="rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]"> Kena PPN (hitung otomatis)</label>
                        <label class="block mt-1">PPN Masukan
                            <input type="number" name="ppn_amount" min="0" step="0.01" x-model.number="ppn" class="mt-1 {{ $field }} text-right tabular-nums">
                        </label>
                        @error('ppn_amount')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
                    </div>
                    <div class="sm:text-right"><span class="text-gray-700">Hutang vendor</span> <b class="block text-lg tabular-nums text-[#14532d]" x-text="fmt(subtotal() + (parseFloat(ppn) || 0))"></b></div>
                </footer>
            </section>

            <label class="block bg-white rounded-2xl border border-gray-200 p-4 text-xs font-semibold text-gray-700">Catatan
                <textarea name="notes" rows="2" maxlength="1000" class="mt-1 {{ $field }}">{{ old('notes') }}</textarea>
            </label>

            <div class="flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                <a href="{{ route('pembelian.cost-bills.index') }}" class="min-h-11 inline-flex items-center justify-center px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Batal</a>
                <button type="button" @click="$dispatch('open-modal-post-bill')" :disabled="refs.length === 0"
                        class="cursor-pointer disabled:cursor-not-allowed disabled:opacity-50 min-h-11 px-5 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Posting tagihan</button>
            </div>
        </form>

        <x-confirmation-modal name="post-bill" title="Posting tagihan biaya vendor?" variant="success" :has-form="false">
            <p class="text-sm text-gray-700">Hutang ke vendor tercatat (jumlah REF + PPN) dan REF yang dipilih berubah menjadi "ditagih". Tagihan bisa dibatalkan selama belum dibayar.</p>
            <x-slot:footer>
                <button type="submit" form="bill-form" class="cursor-pointer w-full sm:w-auto inline-flex justify-center rounded-xl px-4 py-2 text-xs font-bold shadow-sm bg-[#15803d] hover:bg-[#14532d] text-white focus:outline-none focus:ring-2 focus:ring-[#15803d]/30">Ya, posting</button>
            </x-slot:footer>
        </x-confirmation-modal>
    @endif
</div>
@endsection

@push('scripts')
<script>
    function costBillForm(selected, ppnRate, oldPpn) {
        // PPN 12% × DPP Nilai Lain (11/12) = 11% efektif; tarif lain apa adanya
        const ppnOf = (v) => Math.round((ppnRate === 12 ? Math.round(v * 11 / 12) * 0.12 : v * ppnRate / 100) * 100) / 100;
        return {
            refs: selected, ppn: oldPpn !== null && oldPpn !== '' ? Number(oldPpn) : 0, kenaPpn: false,
            add(opt) {
                if (!opt || !opt.id || this.refs.some(r => String(r.id) === String(opt.id))) return;
                this.refs.push({ id: String(opt.id), number: opt.number, invoice: opt.invoice, description: opt.description, amount: Number(opt.amount) });
                this.syncPpn();
            },
            subtotal() { return this.refs.reduce((s, r) => s + (Number(r.amount) || 0), 0); },
            syncPpn() { if (this.kenaPpn) this.ppn = ppnOf(this.subtotal()); },
            fmt(v) { return 'Rp ' + Number(v).toLocaleString('id-ID', { maximumFractionDigits: 2 }); },
        };
    }
</script>
@endpush
