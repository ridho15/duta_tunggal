@extends('layouts.app')

@section('title', 'Edit Kategori Produk – Duta Tunggal ERP')

@section('content')
<div class="max-w-2xl mx-auto space-y-6">
    <div class="flex items-center justify-between">
        <div>
            <div class="flex items-center gap-2 text-xs font-semibold text-gray-500 mb-1">
                <a href="{{ route('master.kategori.index') }}" class="hover:text-gray-700">Master Kategori</a>
                <span class="text-gray-300">/</span>
                <span class="text-[#15803d] font-bold">Edit Kategori</span>
            </div>
            <h1 class="text-xl font-semibold text-gray-900">Edit Kategori: {{ $kategori->name }}</h1>
            <x-ui.created-at variant="line" class="mt-0.5" :model="$kategori" />
        </div>
        <a
            href="{{ route('master.kategori.index') }}"
            class="px-4 py-2 bg-white border border-gray-200 hover:bg-gray-50 text-gray-700 text-xs sm:text-sm font-semibold rounded-xl shadow-sm transition"
        >
            Kembali
        </a>
    </div>

    @if ($errors->any())
        <div class="p-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-sm shadow-sm space-y-1">
            <div class="flex items-center gap-2 font-bold">
                <svg class="w-5 h-5 text-rose-600 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                </svg>
                <span>Periksa isian berikut:</span>
            </div>
            <ul class="list-disc list-inside text-xs space-y-0.5 pl-6 text-rose-700">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 sm:p-8">
        <form method="POST" action="{{ route('master.kategori.update', $kategori) }}" class="space-y-6">
            @csrf
            @method('PUT')

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-6">
                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-2">
                        Kode Kategori <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="text"
                        name="kode"
                        value="{{ old('kode', $kategori->kode) }}"
                        required
                        class="w-full px-4 py-2.5 text-xs sm:text-sm font-mono uppercase border rounded-xl focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] outline-none transition @error('kode') border-rose-300 bg-rose-50/30 @else border-gray-200 @enderror"
                    >
                    @error('kode')
                        <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label class="block text-xs font-bold text-gray-700 mb-2">
                        Kenaikan Harga (%)
                    </label>
                    <div class="relative">
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            max="100"
                            name="kenaikan_harga"
                            value="{{ old('kenaikan_harga', $kategori->kenaikan_harga ?? '0') }}"
                            class="w-full pl-4 pr-8 py-2.5 text-xs sm:text-sm border rounded-xl focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] outline-none transition @error('kenaikan_harga') border-rose-300 bg-rose-50/30 @else border-gray-200 @enderror"
                        >
                        <span class="absolute right-3.5 top-3 text-xs text-gray-400 font-bold">%</span>
                    </div>
                    @error('kenaikan_harga')
                        <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="diskon_tipe_2" class="block text-xs font-bold text-gray-700 mb-2">
                        Diskon Tipe 2 (%)
                    </label>
                    <div class="relative">
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            max="100"
                            id="diskon_tipe_2"
                            name="diskon_tipe_2"
                            value="{{ old('diskon_tipe_2', $kategori->diskon_tipe_2 ?? '0') }}"
                            placeholder="0"
                            class="w-full pl-4 pr-8 py-2.5 text-xs sm:text-sm border rounded-xl focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] outline-none transition @error('diskon_tipe_2') border-rose-300 bg-rose-50/30 @else border-gray-200 @enderror"
                        >
                        <span class="absolute right-3.5 top-3 text-xs text-gray-400 font-bold">%</span>
                    </div>
                    <p class="text-[11px] text-gray-500 mt-1">Otomatis jadi diskon di SO dan Penawaran untuk customer Tipe 2.</p>
                    @error('diskon_tipe_2')
                        <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="diskon_tipe_3" class="block text-xs font-bold text-gray-700 mb-2">
                        Diskon Tipe 3 (%)
                    </label>
                    <div class="relative">
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            max="100"
                            id="diskon_tipe_3"
                            name="diskon_tipe_3"
                            value="{{ old('diskon_tipe_3', $kategori->diskon_tipe_3 ?? '0') }}"
                            placeholder="0"
                            class="w-full pl-4 pr-8 py-2.5 text-xs sm:text-sm border rounded-xl focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] outline-none transition @error('diskon_tipe_3') border-rose-300 bg-rose-50/30 @else border-gray-200 @enderror"
                        >
                        <span class="absolute right-3.5 top-3 text-xs text-gray-400 font-bold">%</span>
                    </div>
                    <p class="text-[11px] text-gray-500 mt-1">Otomatis jadi diskon di SO dan Penawaran untuk customer Tipe 3.</p>
                    @error('diskon_tipe_3')
                        <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-xs font-bold text-gray-700 mb-2">
                        Nama Kategori <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="text"
                        name="name"
                        value="{{ old('name', $kategori->name) }}"
                        required
                        class="w-full px-4 py-2.5 text-xs sm:text-sm border rounded-xl focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] outline-none transition @error('name') border-rose-300 bg-rose-50/30 @else border-gray-200 @enderror"
                    >
                    @error('name')
                        <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="coretax_code" class="block text-xs font-bold text-gray-700 mb-2">
                        Kode Barang Coretax
                    </label>
                    <input
                        type="text"
                        id="coretax_code"
                        name="coretax_code"
                        value="{{ old('coretax_code', $kategori->coretax_code) }}"
                        maxlength="6"
                        inputmode="numeric"
                        placeholder="741100"
                        class="w-full px-4 py-2.5 text-xs sm:text-sm font-mono border rounded-xl focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] outline-none transition @error('coretax_code') border-rose-300 bg-rose-50/30 @else border-gray-200 @enderror"
                    >
                    <p class="text-[11px] text-gray-500 mt-1">6 angka kode barang Coretax. Produk baru & produk belum berkode di kategori ini otomatis memakai kode ini.</p>
                    @error('coretax_code')
                        <p class="text-xs text-rose-600 mt-1">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-6 border-t border-gray-100">
                <a
                    href="{{ route('master.kategori.index') }}"
                    class="px-5 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs sm:text-sm font-semibold rounded-xl transition"
                >
                    Batal
                </a>
                <button
                    type="submit"
                    class="px-6 py-2.5 bg-[#15803d] hover:bg-[#166534] text-white text-xs sm:text-sm font-semibold rounded-xl shadow-sm transition active:scale-[0.98]"
                >
                    Simpan Perubahan
                </button>
            </div>
        </form>
    </div>
</div>
@endsection
