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
        <h1 class="mt-1 text-xl font-semibold text-gray-900">Ekspor Faktur Pajak (Coretax)</h1>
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
                    @if ($allBranches ?? true)<option value="">Semua cabang</option>@endif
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
        @if ($excludedKeywords !== [])
            <label class="min-h-11 flex items-center gap-2 text-sm text-gray-800 cursor-pointer lg:col-span-4">
                <input type="checkbox" name="tampilkan_dikecualikan" value="1" @checked($filters['tampilkan_dikecualikan']) class="w-4 h-4 rounded border-gray-400 text-[#15803d] focus:ring-[#15803d]">
                <span>Tampilkan yang dikecualikan @if ($excludedCount > 0)<span class="text-xs text-gray-600">({{ $excludedCount }} invoice)</span>@endif</span>
            </label>
        @endif
        <button type="submit" class="{{ $btn }} bg-[#15803d] text-white hover:bg-[#166534] active:bg-[#14532d]">Tampilkan</button>
    </form>

    <details class="bg-white rounded-2xl border border-gray-200 p-4 group" @if (! $ongkirUnit) open @endif>
        <summary class="cursor-pointer text-sm font-semibold text-gray-900 min-h-11 flex items-center gap-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">
            Kode satuan ongkir:
            @if ($ongkirUnit)
                <span class="text-gray-800">{{ $ongkirUnit }} {{ config('coretax.units.' . $ongkirUnit) }}</span>
            @else
                <span class="text-amber-800">belum diatur</span>
            @endif
        </summary>
        <div class="mt-2 text-sm text-gray-700 space-y-2">
            <p class="text-gray-600">Wajib untuk invoice yang ada ongkirnya.
                @if (\App\Support\Access::allowsRoute('master.satuan.index'))
                    Kode satuan barang: <a href="{{ route('master.satuan.index') }}" class="font-medium text-[#15803d] hover:underline underline-offset-2">Master Satuan</a>.
                @endif
            </p>
            @if ($canSettings)
                <form method="POST" action="{{ route('penjualan.coretax.settings') }}" class="flex flex-col sm:flex-row sm:items-end gap-2">
                    @csrf
                    <label class="text-xs font-semibold text-gray-700 sm:w-56">Kode satuan ongkir
                        <select name="ongkir_unit_code" class="cursor-pointer {{ $field }}">
                            <option value="">Pilih kode Coretax</option>
                            @foreach (config('coretax.units') as $code => $name)
                                <option value="{{ $code }}" @selected(old('ongkir_unit_code', $ongkirUnit) === $code)>{{ $code }} {{ $name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button type="submit" class="{{ $btn }} bg-white border border-gray-300 text-gray-900 hover:bg-gray-50">Simpan</button>
                </form>
                @error('ongkir_unit_code')<p class="text-xs font-semibold text-red-700">{{ $message }}</p>@enderror
            @else
                <p class="text-gray-600">Belum ada akses untuk mengubah kode ini.</p>
            @endif
        </div>
    </details>

    <details class="bg-white rounded-2xl border border-gray-200 px-4 py-3" @if ($errors->has('facility.*')) open @endif>
        <summary class="cursor-pointer text-sm font-semibold text-gray-900">Kode PPN 0%</summary>
        <div class="mt-2 text-sm text-gray-700 space-y-2">
            <p class="text-gray-600">Untuk invoice PPN 0% (customer bebas PPN). Kode 07/08 wajib Keterangan Tambahan dan Cap Fasilitas dari daftar resmi Coretax.</p>
            @if ($canSettings)
                <form method="POST" action="{{ route('penjualan.coretax.facility') }}" class="space-y-2">
                    @csrf
                    @foreach ($facilityCodes as $reason => $row)
                        @php $i = $loop->index; @endphp
                        <div class="grid grid-cols-1 sm:grid-cols-4 gap-2 sm:items-end">
                            <span class="text-xs font-semibold text-gray-900 sm:pb-2">{{ $reason }}</span>
                            <label class="text-xs font-semibold text-gray-700">Kode transaksi
                                <select name="facility[{{ $i }}][kode_transaksi]" class="cursor-pointer {{ $field }}">
                                    <option value="">Belum diatur</option>
                                    @foreach (\App\Services\Coretax\CoretaxFakturExport::FACILITY_TRANSACTION_CODES as $code => $label)
                                        <option value="{{ $code }}" @selected(old("facility.{$i}.kode_transaksi", $row['kode_transaksi']) === $code)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="text-xs font-semibold text-gray-700">Keterangan Tambahan
                                <input type="text" name="facility[{{ $i }}][keterangan]" value="{{ old("facility.{$i}.keterangan", $row['keterangan']) }}" maxlength="20" class="{{ $field }}">
                            </label>
                            <label class="text-xs font-semibold text-gray-700">Cap Fasilitas
                                <input type="text" name="facility[{{ $i }}][cap]" value="{{ old("facility.{$i}.cap", $row['cap']) }}" maxlength="20" class="{{ $field }}">
                            </label>
                        </div>
                        @foreach (['kode_transaksi', 'keterangan', 'cap'] as $f)
                            @error("facility.{$i}.{$f}")<p class="text-xs font-semibold text-red-700">{{ $message }}</p>@enderror
                        @endforeach
                    @endforeach
                    <button type="submit" class="{{ $btn }} bg-white border border-gray-300 text-gray-900 hover:bg-gray-50">Simpan</button>
                </form>
            @else
                <p class="text-gray-600">Belum ada akses untuk mengubah kode ini.</p>
            @endif
        </div>
    </details>

    <details class="bg-white rounded-2xl border border-gray-200 px-4 py-3" @if ($errors->has('excluded_customers')) open @endif>
        <summary class="cursor-pointer text-sm font-semibold text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">
            Customer / Marketplace dikecualikan:
            @if ($excludedKeywords !== [])
                <span class="text-gray-800 font-normal">{{ implode(', ', $excludedKeywords) }}</span>
                @if ($excludedCount > 0)
                    <span class="text-xs font-medium text-amber-800">({{ $excludedCount }} invoice disembunyikan)</span>
                @endif
            @else
                <span class="text-gray-500 font-normal">tidak ada</span>
            @endif
        </summary>
        <div class="mt-2 text-sm text-gray-700 space-y-2">
            <p class="text-gray-600">Faktur yang nama/perusahaan/kode customernya mengandung kata kunci ini tidak ikut muncul atau terunduh di Ekspor Faktur Pajak. Invoice, stok, piutang, dan jurnal akuntansi tetap utuh dan tidak berubah.</p>
            @if ($canSettings)
                <form method="POST" action="{{ route('penjualan.coretax.exclusions') }}" class="space-y-2">
                    @csrf
                    <label class="block text-xs font-semibold text-gray-700">Kata kunci (pisahkan per baris atau koma, minimal 3 karakter; kosongkan untuk menonaktifkan)
                        <textarea name="excluded_customers" rows="3" placeholder="SHOPEE&#10;TOKOPEDIA&#10;TOKPED" class="{{ $field }} font-mono">{{ old('excluded_customers', implode("\n", $excludedKeywords)) }}</textarea>
                    </label>
                    @error('excluded_customers')<p class="text-xs font-semibold text-red-700">{{ $message }}</p>@enderror
                    <button type="submit" class="{{ $btn }} bg-white border border-gray-300 text-gray-900 hover:bg-gray-50">Simpan pengecualian</button>
                </form>
            @else
                <p class="text-gray-600">Belum ada akses untuk mengubah daftar pengecualian ini.</p>
            @endif
        </div>
    </details>

    @if ($total === 0)
        <div class="bg-white rounded-2xl border border-gray-200 p-6 text-sm text-gray-700">
            @if ($filters['belum'])
                Semua invoice kena PPN pada {{ $period }} sudah pernah diekspor. Hapus centang "Hanya yang belum diekspor" untuk unduh ulang.
            @elseif (! $filters['tampilkan_dikecualikan'] && $excludedCount > 0)
                Tidak ada invoice non-pengecualian pada {{ $period }}. Ada <b>{{ $excludedCount }}</b> invoice yang disembunyikan oleh pengecualian ({{ implode(', ', $excludedKeywords) }}).
            @else
                Tidak ada invoice penjualan kena PPN pada {{ $period }}. Coba ubah tanggal.
            @endif
        </div>
    @else
        <form method="POST" action="{{ route('penjualan.coretax.download') }}" data-allow-resubmit
              x-data="{ selected: [], pageReady: @js($readyOnPage), mode: @js($mode),
                        togglePage(on) { this.selected = on ? this.pageReady.map(String) : [] } }"
              class="space-y-3">
            @csrf
            <input type="hidden" name="date_from" value="{{ $filters['date_from'] }}">
            <input type="hidden" name="date_to" value="{{ $filters['date_to'] }}">
            @if ($filters['cabang_id'])<input type="hidden" name="cabang_id" value="{{ $filters['cabang_id'] }}">@endif
            @if ($filters['belum'])<input type="hidden" name="belum" value="1">@endif
            @if ($filters['tampilkan_dikecualikan'])<input type="hidden" name="tampilkan_dikecualikan" value="1">@endif

            <section class="bg-white rounded-2xl border border-gray-200 p-4 space-y-3" aria-labelledby="ringkas">
                <p id="ringkas" class="text-sm text-gray-800">
                    {{ $period }}: <b>{{ $total }}</b> invoice kena PPN,
                    <b class="text-[#14532d]">{{ $ready }} siap</b>@if ($total - $ready > 0), <b class="text-amber-800">{{ $total - $ready }} data kurang</b>@endif{!! (! $filters['tampilkan_dikecualikan'] && $excludedCount > 0) ? ' <span class="text-gray-600">(' . e($excludedCount) . ' invoice dikecualikan disembunyikan)</span>' : '' !!}.
                </p>
                <fieldset class="flex flex-col sm:flex-row gap-2 sm:gap-6">
                    <legend class="sr-only">Jenis file</legend>
                    <label class="min-h-11 flex items-center gap-2 text-sm text-gray-800 cursor-pointer">
                        <input type="radio" name="mode" value="multi" x-model="mode" @checked($mode === 'multi') class="w-4 h-4 text-[#15803d] focus:ring-[#15803d]">
                        <span><b>Multi</b> <span class="text-gray-600">(1 file gabungan)</span></span>
                    </label>
                    <label class="min-h-11 flex items-center gap-2 text-sm text-gray-800 cursor-pointer">
                        <input type="radio" name="mode" value="single" x-model="mode" @checked($mode === 'single') class="w-4 h-4 text-[#15803d] focus:ring-[#15803d]">
                        <span><b>Single</b> <span class="text-gray-600">(1 file per faktur, .zip)</span></span>
                    </label>
                </fieldset>
                <div class="flex flex-col sm:flex-row sm:items-center gap-2">
                    <button type="submit" class="{{ $btn }} bg-[#15803d] text-white hover:bg-[#166534] active:bg-[#14532d]" :disabled="selected.length === 0">
                        Unduh yang dipilih <span x-show="selected.length > 0" x-text="'(' + Number(selected.length).toLocaleString('id-ID') + ')'"></span>
                    </button>
                    @if ($ready > 0)
                        <button type="submit" name="all" value="1" class="{{ $btn }} bg-white border border-gray-300 text-gray-900 hover:bg-gray-50">
                            Unduh semua yang siap ({{ $ready }} faktur)
                        </button>
                    @endif
                </div>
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
                            <div class="text-sm md:text-right tabular-nums text-gray-800"><span class="md:hidden text-xs text-gray-600">DPP </span>{{ $rp($check['net']['dpp'] ?? (float) $invoice->subtotal + (float) $invoice->shipping_dpp) }}</div>
                            <div class="text-sm md:text-right tabular-nums text-gray-900 font-semibold"><span class="md:hidden text-xs font-normal text-gray-600">PPN </span>{{ $rp($check['net']['ppn'] ?? $invoice->tax) }}</div>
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
                                @if ($check['net'])
                                    <span class="block text-xs text-gray-800 mt-0.5">Nilai setelah retur{{ ! empty($check['net']['sources']) ? ' (' . implode(', ', $check['net']['sources']) . ')' : '' }}.</span>
                                    @if ($check['net']['exported_before'])
                                        <span class="block text-xs font-semibold text-amber-800 mt-0.5">Pernah diekspor sebelum retur. Kalau sudah diunggah ke Coretax, jangan unggah lagi: isi No. Faktur Pajak di invoice, lalu buat FP pengganti.</span>
                                    @endif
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
