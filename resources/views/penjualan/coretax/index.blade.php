@extends('layouts.app')

@section('title', 'Ekspor Faktur Pajak (Coretax) · Duta Tunggal ERP')

@php
    $rp = fn ($v) => 'Rp ' . number_format(round((float) $v), 0, ',', '.');
    $field = 'mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $period = \Illuminate\Support\Carbon::parse($filters['date_from'])->translatedFormat('j M Y') . ' sampai ' . \Illuminate\Support\Carbon::parse($filters['date_to'])->translatedFormat('j M Y');
    $readyOnPage = collect($checks)->filter(fn ($c) => $c['faktur'] !== null)->keys()->values();
    $btn = 'cursor-pointer min-h-11 px-4 py-2 rounded-xl text-sm font-bold focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 disabled:cursor-not-allowed disabled:opacity-50';
    $grid = 'md:grid md:grid-cols-[2rem_minmax(0,1.3fr)_minmax(0,1.2fr)_7.5rem_7rem_minmax(0,1.7fr)] md:gap-3';
@endphp

@section('content')
<div class="space-y-5 max-w-6xl">
    <div>
        <nav class="flex items-center gap-2 text-xs font-semibold text-gray-600" aria-label="Breadcrumb">
            <span>Penjualan</span>
            <span aria-hidden="true">/</span>
            <span class="text-[#15803d] font-bold">Ekspor Faktur Pajak</span>
        </nav>
        <h1 class="mt-1 text-2xl font-bold text-gray-900 tracking-tight">Ekspor Faktur Pajak (Coretax)</h1>
        <p class="mt-1 text-sm text-gray-700 max-w-3xl">
            Unduh file impor Faktur Pajak Keluaran untuk Coretax dari invoice penjualan kena PPN. DPP, DPP Nilai Lain dan PPN sama dengan invoice; data akuntansi tidak berubah.
        </p>
    </div>

    <form method="GET" class="bg-white rounded-2xl border border-gray-200 p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 items-end" aria-label="Filter faktur">
        <input type="hidden" name="mode" value="{{ $mode }}">
        <label class="text-xs font-semibold text-gray-700">Tanggal faktur dari
            <input type="date" name="date_from" value="{{ $filters['date_from'] }}" class="{{ $field }}">
            @error('date_from')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
        </label>
        <label class="text-xs font-semibold text-gray-700">Sampai
            <input type="date" name="date_to" value="{{ $filters['date_to'] }}" class="{{ $field }}">
            @error('date_to')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
        </label>
        @if ($branches->isNotEmpty())
            <label class="text-xs font-semibold text-gray-700">Cabang
                <select name="cabang_id" class="cursor-pointer {{ $field }}">
                    <option value="">Semua cabang</option>
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}" @selected((string) $filters['cabang_id'] === (string) $b->id)>{{ $b->nama }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <label class="min-h-11 flex items-center gap-2 text-sm text-gray-800 cursor-pointer">
            <input type="checkbox" name="belum" value="1" @checked($filters['belum']) class="w-4 h-4 rounded border-gray-400 text-[#15803d] focus:ring-[#15803d]">
            Hanya yang belum diekspor
        </label>
        <button type="submit" class="{{ $btn }} bg-[#15803d] text-white hover:bg-[#166534] active:bg-[#14532d]">Tampilkan</button>
    </form>

    <details class="bg-white rounded-2xl border border-gray-200 p-4 group" @if (! $ongkirUnit) open @endif>
        <summary class="cursor-pointer text-sm font-semibold text-gray-900 min-h-11 flex items-center gap-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">
            Kode satuan ongkir:
            @if ($ongkirUnit)
                <span class="font-mono text-gray-800">{{ $ongkirUnit }}</span>
            @else
                <span class="text-amber-800">belum diatur</span>
            @endif
        </summary>
        <div class="mt-2 text-sm text-gray-700 space-y-2">
            <p>Ongkos kirim pada invoice ditulis sebagai baris jasa "Ongkos Kirim". Coretax butuh kode satuannya (UM.xxxx); sistem tidak mengarang kode, jadi invoice berongkir diblokir sampai kode ini diisi. Kode satuan barang diisi per satuan di
                @if (\App\Support\Access::allowsRoute('master.satuan.index'))
                    <a href="{{ route('master.satuan.index') }}" class="font-bold text-[#15803d] hover:underline underline-offset-2">Master Satuan</a>.
                @else
                    Master Satuan.
                @endif
            </p>
            @if ($canSettings)
                <form method="POST" action="{{ route('penjualan.coretax.settings') }}" class="flex flex-col sm:flex-row sm:items-end gap-2">
                    @csrf
                    <label class="text-xs font-semibold text-gray-700 sm:w-56">Kode satuan Coretax untuk ongkir
                        <input type="text" name="ongkir_unit_code" value="{{ old('ongkir_unit_code', $ongkirUnit) }}" maxlength="10" placeholder="Contoh: UM.0030" class="font-mono uppercase {{ $field }}">
                    </label>
                    <button type="submit" class="{{ $btn }} bg-white border border-gray-300 text-gray-900 hover:bg-gray-50">Simpan kode ongkir</button>
                </form>
                @error('ongkir_unit_code')<p class="text-xs font-semibold text-red-700">{{ $message }}</p>@enderror
            @else
                <p class="text-gray-600">Hanya peran dengan akses "Atur kode satuan ongkir" yang dapat mengubahnya.</p>
            @endif
        </div>
    </details>

    @if ($total === 0)
        <div class="bg-white rounded-2xl border border-gray-200 p-6 text-sm text-gray-700">
            @if ($filters['belum'])
                Semua invoice kena PPN pada {{ $period }} sudah pernah diekspor. Hapus centang "Hanya yang belum diekspor" untuk mengunduh ulang.
            @else
                Tidak ada invoice penjualan kena PPN pada {{ $period }}. Ubah tanggal di atas, atau pastikan invoice sudah diterbitkan (draf, batal, dan invoice tanpa PPN tidak ikut).
            @endif
        </div>
    @else
        <form method="POST" action="{{ route('penjualan.coretax.download') }}"
              x-data="{ selected: [], pageReady: @js($readyOnPage), mode: @js($mode),
                        togglePage(on) { this.selected = on ? this.pageReady.map(String) : [] } }"
              class="space-y-3">
            @csrf
            <input type="hidden" name="date_from" value="{{ $filters['date_from'] }}">
            <input type="hidden" name="date_to" value="{{ $filters['date_to'] }}">
            @if ($filters['cabang_id'])<input type="hidden" name="cabang_id" value="{{ $filters['cabang_id'] }}">@endif
            @if ($filters['belum'])<input type="hidden" name="belum" value="1">@endif

            <section class="bg-white rounded-2xl border border-gray-200 p-4 space-y-3" aria-labelledby="ringkas">
                <p id="ringkas" class="text-sm text-gray-800">
                    {{ $period }}: <b>{{ $total }}</b> invoice kena PPN,
                    <b class="text-[#14532d]">{{ $ready }} siap</b>@if ($total - $ready > 0), <b class="text-amber-800">{{ $total - $ready }} data kurang</b>@endif.
                </p>
                <fieldset class="flex flex-col sm:flex-row gap-2 sm:gap-6">
                    <legend class="sr-only">Jenis file</legend>
                    <label class="min-h-11 flex items-start gap-2 text-sm text-gray-800 cursor-pointer">
                        <input type="radio" name="mode" value="multi" x-model="mode" @checked($mode === 'multi') class="mt-0.5 w-4 h-4 text-[#15803d] focus:ring-[#15803d]">
                        <span><b>Multi (gabungan)</b><span class="block text-xs text-gray-600">Satu file .xlsx berisi semua faktur terpilih.</span></span>
                    </label>
                    <label class="min-h-11 flex items-start gap-2 text-sm text-gray-800 cursor-pointer">
                        <input type="radio" name="mode" value="single" x-model="mode" @checked($mode === 'single') class="mt-0.5 w-4 h-4 text-[#15803d] focus:ring-[#15803d]">
                        <span><b>Single</b><span class="block text-xs text-gray-600">Satu file per faktur; lebih dari satu faktur diunduh sebagai .zip.</span></span>
                    </label>
                </fieldset>
                <div class="flex flex-col sm:flex-row sm:items-center gap-2">
                    <button type="submit" class="{{ $btn }} bg-[#15803d] text-white hover:bg-[#166534] active:bg-[#14532d]" :disabled="selected.length === 0">
                        Unduh yang dipilih <span x-show="selected.length > 0" x-text="'(' + selected.length + ')'"></span>
                    </button>
                    @if ($ready > 0)
                        <button type="submit" name="all" value="1" class="{{ $btn }} bg-white border border-gray-300 text-gray-900 hover:bg-gray-50">
                            Unduh semua yang siap ({{ $ready }} faktur)
                        </button>
                    @endif
                </div>
                <p class="text-xs text-gray-600">Nama file: Faktur_SL{tanggal unduh TTTTBBHH}-{no. invoice}.xlsx (Single) atau Faktur_SL{tanggal unduh}-{jumlah}faktur.xlsx (Multi). Faktur berstatus "Data kurang" tidak ikut.</p>
            </section>

            <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-label="Daftar invoice kena PPN">
                <div class="hidden {{ $grid }} px-4 py-2 bg-gray-50 text-xs font-semibold text-gray-700">
                    <label class="flex items-center cursor-pointer">
                        <input type="checkbox" class="w-4 h-4 rounded border-gray-400 text-[#15803d] focus:ring-[#15803d]"
                               @change="togglePage($event.target.checked)" :checked="pageReady.length > 0 && selected.length === pageReady.length"
                               aria-label="Pilih semua faktur siap di halaman ini" @disabled($readyOnPage->isEmpty())>
                    </label>
                    <span>Invoice</span>
                    <span>Customer</span>
                    <span class="text-right">DPP</span>
                    <span class="text-right">PPN</span>
                    <span>Status</span>
                </div>
                <ul class="divide-y divide-gray-100">
                    @foreach ($invoices as $invoice)
                        @php $check = $checks[$invoice->id]; $ok = $check['faktur'] !== null; $customer = \App\Services\Coretax\CoretaxFakturExport::customerOf($invoice); @endphp
                        <li class="px-4 py-3 grid grid-cols-[2rem_minmax(0,1fr)] gap-x-2 gap-y-1 {{ $grid }} {{ $ok ? '' : 'bg-amber-50/40' }}">
                            <div class="row-span-4 md:row-span-1 pt-0.5">
                                @if ($ok)
                                    <input type="checkbox" name="ids[]" value="{{ $invoice->id }}" x-model="selected" id="inv-{{ $invoice->id }}"
                                           class="w-5 h-5 rounded border-gray-400 text-[#15803d] focus:ring-[#15803d] cursor-pointer" aria-label="Pilih {{ $invoice->invoice_number }}">
                                @else
                                    <input type="checkbox" disabled class="w-5 h-5 rounded border-gray-300 cursor-not-allowed" aria-label="{{ $invoice->invoice_number }} belum bisa diekspor">
                                @endif
                            </div>
                            <div class="min-w-0">
                                <a href="{{ route('penjualan.invoices.show', $invoice->id) }}" class="font-semibold text-gray-900 hover:text-[#15803d] hover:underline underline-offset-2 break-all">{{ $invoice->invoice_number }}</a>
                                <span class="block text-xs text-gray-600">{{ $invoice->invoice_date?->format('d/m/Y') }}@if ($branches->isNotEmpty() && ! $filters['cabang_id']) · {{ $invoice->cabang?->nama }}@endif</span>
                            </div>
                            <div class="min-w-0 text-sm text-gray-800 break-words">{{ $customer ? (trim((string) $customer->perusahaan) ?: $customer->name) : ($invoice->customer_name ?: '-') }}</div>
                            <div class="text-sm md:text-right tabular-nums text-gray-800"><span class="md:hidden text-xs text-gray-600">DPP </span>{{ $rp((float) $invoice->subtotal + (float) $invoice->shipping_dpp) }}</div>
                            <div class="text-sm md:text-right tabular-nums text-gray-900 font-semibold"><span class="md:hidden text-xs font-normal text-gray-600">PPN </span>{{ $rp($invoice->tax) }}</div>
                            <div class="col-start-2 md:col-start-auto min-w-0 text-sm">
                                @if ($ok)
                                    <span class="inline-flex items-center gap-1 font-semibold text-[#14532d]">Siap</span>
                                @else
                                    <span class="font-semibold text-amber-800">Data kurang</span>
                                    <ul class="mt-1 space-y-1 text-xs text-gray-800">
                                        @foreach ($check['reasons'] as $r)
                                            <li>{{ $r['text'] }} {{ $r['fix'] }}
                                                @if ($r['url'])<a href="{{ $r['url'] }}" class="font-bold text-[#15803d] hover:underline underline-offset-2">{{ $r['label'] }}</a>@endif
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                                <span class="block text-xs text-gray-600 mt-0.5">
                                    {{ $invoice->coretax_exported_at ? 'Diekspor ' . \Illuminate\Support\Carbon::parse($invoice->coretax_exported_at)->format('d/m/Y H:i') : 'Belum diekspor' }}
                                </span>
                            </div>
                        </li>
                    @endforeach
                </ul>
                @if ($invoices->hasPages())
                    <div class="px-4 py-3 border-t border-gray-100">{{ $invoices->links() }}</div>
                @endif
            </section>
        </form>
    @endif
</div>
@endsection
