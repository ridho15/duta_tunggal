@extends('layouts.app')

@section('title', 'Aturan Persetujuan – Duta Tunggal ERP')

@section('content')
@php
    $types = \App\Models\ApprovalRule::TYPES;
@endphp
<div class="space-y-6">
    <div class="flex items-center justify-between gap-4">
        <div>
            <div class="text-xs font-semibold text-gray-500 mb-1">Pengaturan</div>
            <h1 class="text-xl font-semibold text-gray-900">Aturan Persetujuan</h1>
        </div>
        @accessRoute('settings.approval-rules.create')
        <a href="{{ route('settings.approval-rules.create') }}"
           class="px-4 py-2.5 bg-[#15803d] hover:bg-[#166534] text-white text-xs sm:text-sm font-semibold rounded-xl shadow-sm transition whitespace-nowrap">Tambah Aturan</a>
        @endaccessRoute
    </div>

    <form method="POST" action="{{ route('settings.approval-rules.auto-so') }}" class="bg-white rounded-2xl border border-gray-200 p-4 sm:p-5 space-y-4" aria-labelledby="auto-so-title">
        @csrf
        @method('PUT')
        <div>
            <h2 id="auto-so-title" class="text-base font-semibold text-gray-900">Approve otomatis Sales Order</h2>
            <p class="mt-1 text-sm text-gray-700">SO yang diajukan langsung Disetujui tanpa menunggu approval bila semua harga item sesuai batas harga master dan customer Kredit tidak melewati plafon atau punya tagihan lewat jatuh tempo. Selain itu SO tetap menunggu approval seperti biasa.</p>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label for="auto_max" class="block text-xs font-bold text-gray-700 mb-2">Batas grand total SO (Rp)</label>
                <input id="auto_max" type="text" inputmode="numeric" data-currency name="auto_max" value="{{ old('auto_max', $autoMax > 0 ? (int) round($autoMax) : '') }}"
                       placeholder="0 = nonaktif"
                       class="w-full rounded-xl border px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-[#15803d]/30 @error('auto_max') border-rose-300 bg-rose-50/30 @else border-gray-200 @enderror">
                @error('auto_max') <p class="text-xs text-rose-600 mt-1">{{ $message }}</p> @enderror
                <p class="text-xs text-gray-600 mt-1">SO sampai nilai ini langsung Disetujui. Kosong atau 0 = semua SO tetap lewat approval.</p>
            </div>
            <label class="flex items-start gap-2 cursor-pointer min-h-11 md:pt-6">
                <input type="checkbox" name="auto_from_quotation" value="1" @checked(old('auto_from_quotation', $autoFromQuotation))
                       class="mt-0.5 w-5 h-5 rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]/40">
                <span class="text-sm text-gray-900"><b>SO dari Penawaran yang sudah di-approve langsung Disetujui</b><br>
                    <span class="text-gray-600">Berapa pun nilainya. Plafon kredit customer tetap dicek.</span></span>
            </label>
        </div>
        <div class="border-t border-gray-100 pt-4">
            <h3 class="text-sm font-semibold text-gray-900">Approve otomatis Penawaran</h3>
            <p class="mt-1 text-sm text-gray-700">Penawaran yang diajukan langsung Disetujui bila semua harga tidak di bawah batas (customer Tipe 2 / Tipe 3: harga tipenya). Penawaran dengan harga di bawah batas tetap menunggu approval.</p>
        </div>
        <input type="hidden" name="quote_auto_present" value="1">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <label class="flex items-start gap-2 cursor-pointer min-h-11">
                <input type="checkbox" name="quote_auto" value="1" @checked(old('quote_auto', $quoteAutoEnabled))
                       class="mt-0.5 w-5 h-5 rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]/40">
                <span class="text-sm text-gray-900"><b>Aktifkan approve otomatis Penawaran</b></span>
            </label>
            <div>
                <label for="quote_auto_max" class="block text-xs font-bold text-gray-700 mb-2">Batas nilai penawaran (Rp)</label>
                <input id="quote_auto_max" type="text" inputmode="numeric" data-currency name="quote_auto_max" value="{{ old('quote_auto_max', $quoteAutoMax > 0 ? (int) round($quoteAutoMax) : '') }}"
                       placeholder="Kosong = tanpa batas"
                       class="w-full rounded-xl border px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-[#15803d]/30 @error('quote_auto_max') border-rose-300 bg-rose-50/30 @else border-gray-200 @enderror">
                @error('quote_auto_max') <p class="text-xs text-rose-600 mt-1">{{ $message }}</p> @enderror
                <p class="text-xs text-gray-600 mt-1">Penawaran di atas nilai ini tetap lewat approval. Kosong atau 0 = tanpa batas nilai.</p>
            </div>
        </div>
        <div class="flex justify-end">
            <button type="submit" class="cursor-pointer min-h-11 px-5 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Simpan approve otomatis</button>
        </div>
    </form>

    <form method="POST" action="{{ route('settings.approval-rules.receipt-rounding') }}" class="bg-white rounded-2xl border border-gray-200 p-4 sm:p-5 space-y-4" aria-labelledby="rounding-title">
        @csrf
        @method('PUT')
        <div>
            <h2 id="rounding-title" class="text-base font-semibold text-gray-900">Selisih pembayaran ke Pembulatan</h2>
            <p class="mt-1 text-sm text-gray-700">Di Terima Pembayaran, kasir bisa mencentang "Selesaikan selisih ke Pembulatan". Selisih per invoice sampai batas ini masuk akun 9000.02 Pembulatan: kurang bayar jadi biaya, lebih bayar jadi pendapatan. Di atas batas, kurang bayar tetap jadi sisa tagihan dan lebih bayar jadi titip dana.</p>
        </div>
        <div class="max-w-sm">
            <label for="rounding_limit" class="block text-xs font-bold text-gray-700 mb-2">Batas selisih per invoice (Rp)</label>
            <input id="rounding_limit" type="text" inputmode="numeric" data-currency name="rounding_limit" value="{{ old('rounding_limit', (int) round($roundingLimit)) }}"
                   class="w-full rounded-xl border px-3 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-[#15803d]/30 @error('rounding_limit') border-rose-300 bg-rose-50/30 @else border-gray-200 @enderror">
            @error('rounding_limit') <p class="text-xs text-rose-600 mt-1">{{ $message }}</p> @enderror
            <p class="text-xs text-gray-600 mt-1">Isi 0 untuk mematikan (hanya selisih Rp 1 yang otomatis dibulatkan).</p>
        </div>
        <div class="flex justify-end">
            <button type="submit" class="cursor-pointer min-h-11 px-5 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Simpan batas selisih</button>
        </div>
    </form>

    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-hidden">
        @if ($rules->isEmpty())
            <div class="p-10 text-center">
                <p class="text-sm font-semibold text-gray-700">Belum ada aturan persetujuan. Klik Tambah Aturan.</p>
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs sm:text-sm">
                    <thead class="bg-gray-50 text-gray-500 text-[11px]">
                        <tr>
                            <th scope="col" class="px-4 py-3 font-bold">Dokumen</th>
                            <th scope="col" class="px-4 py-3 font-bold">Aturan</th>
                            <th scope="col" class="px-4 py-3 font-bold text-right">Di atas</th>
                            <th scope="col" class="px-4 py-3 font-bold text-right">Sampai</th>
                            <th scope="col" class="px-4 py-3 font-bold">Peran penyetuju</th>
                            <th scope="col" class="px-4 py-3 font-bold">Dibuat / Diedit</th>
                            <th scope="col" class="px-4 py-3 font-bold">Status</th>
                            <th scope="col" class="px-4 py-3"><span class="sr-only">Aksi</span></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($rules as $rule)
                            <tr class="hover:bg-gray-50/60">
                                <td class="px-4 py-3 font-semibold text-gray-800 whitespace-nowrap">{{ $types[$rule->document_type] ?? $rule->document_type }}</td>
                                <td class="px-4 py-3 text-gray-700">{{ $rule->label }}</td>
                                <td class="px-4 py-3 text-right whitespace-nowrap text-gray-700">{{ $rule->above_amount !== null ? \App\Helpers\MoneyHelper::rupiah($rule->above_amount) : 'Dari Rp 0' }}</td>
                                <td class="px-4 py-3 text-right whitespace-nowrap text-gray-700">{{ $rule->up_to_amount !== null ? \App\Helpers\MoneyHelper::rupiah($rule->up_to_amount) : 'Tanpa batas' }}</td>
                                <td class="px-4 py-3 text-gray-700">{{ implode(', ', $rule->roles ?? []) }}</td>
                                <td class="px-4 py-3"><x-ui.created-at :model="$rule" /></td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <span class="inline-flex items-center gap-1.5 text-xs font-semibold {{ $rule->is_active ? 'text-[#15803d]' : 'text-gray-500' }}">
                                        <span class="w-2 h-2 rounded-full {{ $rule->is_active ? 'bg-[#15803d]' : 'bg-gray-300' }}" aria-hidden="true"></span>
                                        {{ $rule->is_active ? 'Aktif' : 'Nonaktif' }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-right whitespace-nowrap">
                                    @accessRoute('settings.approval-rules.edit')
                                    <a href="{{ route('settings.approval-rules.edit', $rule) }}" class="text-xs font-semibold text-[#15803d] hover:text-[#166534] underline-offset-2 hover:underline">Ubah<span class="sr-only"> {{ $rule->label }}</span></a>
                                    @endaccessRoute
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>
@endsection
