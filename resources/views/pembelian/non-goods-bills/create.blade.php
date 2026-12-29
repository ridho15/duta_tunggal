@extends('layouts.app')

@section('title', 'Buat Tagihan Non-Barang · Duta Tunggal ERP')

@php
    $field = 'w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $accountOptions = $accounts->map(fn ($a) => ['id' => (string) $a->id, 'label' => $a->code . ' · ' . $a->name . ($a->type === 'Expense' ? '' : ' (aset)')])->values();
    $initialLines = collect(old('lines', [['coa_id' => '', 'description' => '', 'amount' => '']]))
        ->map(fn ($l) => ['coa_id' => (string) ($l['coa_id'] ?? ''), 'description' => (string) ($l['description'] ?? ''), 'amount' => $l['amount'] ?? ''])->values();
@endphp

@section('content')
<div class="max-w-5xl mx-auto space-y-5">
    <nav class="flex items-center gap-2 text-xs font-semibold text-gray-600" aria-label="Breadcrumb">
        <a href="{{ route('pembelian.non-goods-bills.index') }}" class="hover:text-gray-900 hover:underline underline-offset-2">Tagihan Non-Barang</a>
        <span aria-hidden="true">/</span>
        <span class="text-[#15803d] font-bold">Buat baru</span>
    </nav>

    <form id="ngb-form" method="POST" action="{{ route('pembelian.non-goods-bills.store') }}" x-data="nonGoodsBillForm(@js($kind), @js($initialLines), @js($accountOptions), {{ $ppnRate }}, @js(old('ppn_amount')))" class="space-y-5">
        @csrf
        <input type="hidden" name="kind" :value="kind">
        <div>
            <h1 class="text-xl font-semibold text-gray-900" x-text="kind === 'opening' ? 'Saldo awal hutang non-barang' : 'Buat tagihan non-barang'"></h1>
            <fieldset class="mt-3 inline-flex rounded-xl border border-gray-300 bg-white p-1 text-sm" aria-label="Jenis">
                <label class="cursor-pointer rounded-lg px-3 py-1.5 font-semibold" :class="kind === 'bill' ? 'bg-[#15803d] text-white' : 'text-gray-700 hover:bg-gray-50'">
                    <input type="radio" value="bill" x-model="kind" class="sr-only"> Tagihan baru
                </label>
                <label class="cursor-pointer rounded-lg px-3 py-1.5 font-semibold" :class="kind === 'opening' ? 'bg-[#15803d] text-white' : 'text-gray-700 hover:bg-gray-50'">
                    <input type="radio" value="opening" x-model="kind" class="sr-only"> Saldo awal
                </label>
            </fieldset>
            <p x-show="kind === 'bill'" class="mt-2 text-xs text-gray-700">Jurnal: Debit akun biaya/aset (+ PPN Masukan), Kredit {{ $apCode }} Hutang Pihak Ke Tiga.</p>
            <p x-show="kind === 'opening'" class="mt-2 text-xs text-gray-700">Sisa hutang lama per vendor, tanpa jurnal. Totalnya harus sama dengan saldo awal akun {{ $apCode }} di Bagan Akun.</p>
        </div>

        <section class="bg-white rounded-2xl border border-gray-200 p-4 grid grid-cols-1 sm:grid-cols-2 gap-4" aria-label="Data tagihan">
            <div class="sm:col-span-2">
                <x-searchable-select name="supplier_id" label="Vendor" :options="$supplierOptions" :value="(string) old('supplier_id')"
                    :remote-url="route('pembelian.non-goods-bills.supplier-search')" :remote-min="2" placeholder="Cari nama atau kode vendor" required
                    hint="Vendor belum ada? Tambahkan dulu di Master Supplier." />
                @error('supplier_id')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
            </div>
            <label class="text-xs font-semibold text-gray-700">No. tagihan vendor <span x-show="kind === 'opening'" class="font-normal text-gray-500">(opsional)</span>
                <input type="text" name="supplier_ref" :required="kind === 'bill'" maxlength="100" value="{{ old('supplier_ref') }}" class="mt-1 {{ $field }}">
                @error('supplier_ref')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
            </label>
            <label x-show="kind === 'bill'" class="text-xs font-semibold text-gray-700">No. faktur pajak vendor <span class="font-normal text-gray-500">(opsional)</span>
                <input type="text" name="tax_invoice_number" :disabled="kind !== 'bill'" maxlength="50" value="{{ old('tax_invoice_number') }}" class="mt-1 {{ $field }}">
            </label>
            <label class="text-xs font-semibold text-gray-700"><span x-text="kind === 'opening' ? 'Tanggal tagihan asli' : 'Tanggal tagihan'"></span>
                <input type="date" name="bill_date" required value="{{ old('bill_date', now()->toDateString()) }}" class="mt-1 {{ $field }}">
                @error('bill_date')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
            </label>
            <label class="text-xs font-semibold text-gray-700">Jatuh tempo
                <input type="date" name="due_date" required value="{{ old('due_date', now()->addDays(30)->toDateString()) }}" class="mt-1 {{ $field }}">
                @error('due_date')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
            </label>
            <label x-show="kind === 'opening'" class="text-xs font-semibold text-gray-700">Sisa hutang (Rp)
                <input type="number" name="amount" min="0" step="0.01" :disabled="kind !== 'opening'" :required="kind === 'opening'" value="{{ old('amount') }}" class="mt-1 {{ $field }} text-right tabular-nums">
                @error('amount')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
            </label>
        </section>

        <section x-show="kind === 'bill'" class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="rincian">
            <header class="flex items-center justify-between gap-2 px-4 py-3 border-b border-gray-100">
                <h2 id="rincian" class="text-sm font-bold text-gray-900">Rincian biaya</h2>
                <button type="button" @click="add()" class="cursor-pointer min-h-9 px-3 py-1.5 rounded-lg border border-gray-300 bg-white text-xs font-bold text-gray-800 hover:bg-gray-50 active:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Tambah baris</button>
            </header>
            <div class="divide-y divide-gray-100">
                <template x-for="(line, i) in lines" :key="line.key">
                    <div class="p-4 grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                        <label class="md:col-span-5 text-xs font-semibold text-gray-700">Akun biaya / aset
                            <select :name="`lines[${i}][coa_id]`" x-model="line.coa_id" :required="kind === 'bill'" :disabled="kind !== 'bill'" data-searchable class="cursor-pointer mt-1 bg-white {{ $field }}">
                                <option value="">Pilih akun</option>
                                <template x-for="a in accounts" :key="a.id"><option :value="a.id" x-text="a.label" :selected="a.id === line.coa_id"></option></template>
                            </select>
                        </label>
                        <label class="md:col-span-4 text-xs font-semibold text-gray-700">Keterangan
                            <input type="text" :name="`lines[${i}][description]`" x-model="line.description" :disabled="kind !== 'bill'" maxlength="255" placeholder="Contoh: servis AC gudang" class="mt-1 {{ $field }}">
                        </label>
                        <label class="md:col-span-2 text-xs font-semibold text-gray-700">Nominal (Rp)
                            <input type="number" min="0" step="0.01" :name="`lines[${i}][amount]`" x-model.number="line.amount" @input="syncPpn()" :required="kind === 'bill'" :disabled="kind !== 'bill'" class="mt-1 {{ $field }} text-right tabular-nums">
                        </label>
                        <div class="md:col-span-1 flex md:justify-end">
                            <button type="button" @click="remove(i)" x-show="lines.length > 1" :aria-label="`Hapus baris ${i + 1}`"
                                    class="cursor-pointer min-h-10 px-3 py-2 rounded-lg text-xs font-bold text-red-700 hover:bg-red-50 active:bg-red-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-300">Hapus</button>
                        </div>
                    </div>
                </template>
            </div>
            @error('lines')<p class="px-4 pb-3 text-xs font-semibold text-red-700" role="alert">{{ $message }}</p>@enderror
            <footer class="grid grid-cols-1 sm:grid-cols-3 gap-3 px-4 py-3 bg-gray-50 border-t border-gray-100 text-sm sm:items-end">
                <div><span class="text-gray-700">Jumlah biaya</span> <b class="block tabular-nums" x-text="fmt(subtotal())"></b></div>
                <div class="text-xs font-semibold text-gray-700">
                    <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" x-model="kenaPpn" @change="syncPpn()" class="rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]"> Kena PPN</label>
                    <label class="block mt-1">PPN Masukan
                        <input type="number" name="ppn_amount" min="0" step="0.01" x-model.number="ppn" :disabled="kind !== 'bill'" class="mt-1 {{ $field }} text-right tabular-nums">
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
            <a href="{{ route('pembelian.non-goods-bills.index') }}" class="min-h-11 inline-flex items-center justify-center px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-bold text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Batal</a>
            <button type="button" @click="$dispatch('open-modal-post-ngb')"
                    class="cursor-pointer min-h-11 px-5 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40"
                    x-text="kind === 'opening' ? 'Simpan saldo awal' : 'Posting tagihan'"></button>
        </div>
    </form>

    <x-confirmation-modal name="post-ngb" title="Simpan tagihan non-barang?" variant="success" :has-form="false">
        <p class="text-sm text-gray-700">Hutang ke vendor tercatat dan bisa dibayar di Pembayaran Hutang. Tagihan baru juga langsung dijurnal.</p>
        <x-slot:footer>
            <button type="submit" form="ngb-form" class="cursor-pointer w-full sm:w-auto inline-flex justify-center rounded-xl px-4 py-2 text-xs font-bold shadow-sm bg-[#15803d] hover:bg-[#14532d] text-white focus:outline-none focus:ring-2 focus:ring-[#15803d]/30">Ya, simpan</button>
        </x-slot:footer>
    </x-confirmation-modal>
</div>
@endsection

@push('scripts')
<script>
    function nonGoodsBillForm(kind, initial, accounts, ppnRate, oldPpn) {
        // PPN 12% × DPP Nilai Lain (11/12) = 11% efektif; tarif lain apa adanya
        const ppnOf = (v) => Math.round((ppnRate === 12 ? Math.round(v * 11 / 12) * 0.12 : v * ppnRate / 100) * 100) / 100;
        let seq = 0;
        return {
            kind, accounts, kenaPpn: false,
            ppn: oldPpn !== null && oldPpn !== '' ? Number(oldPpn) : 0,
            lines: initial.map(l => ({ ...l, key: ++seq })),
            add() { this.lines.push({ coa_id: '', description: '', amount: '', key: ++seq }); },
            remove(i) { this.lines.splice(i, 1); this.syncPpn(); },
            subtotal() { return this.lines.reduce((s, l) => s + (parseFloat(l.amount) || 0), 0); },
            syncPpn() { if (this.kenaPpn) this.ppn = ppnOf(this.subtotal()); },
            fmt(v) { return 'Rp ' + Number(v).toLocaleString('id-ID', { maximumFractionDigits: 2 }); },
        };
    }
</script>
@endpush
