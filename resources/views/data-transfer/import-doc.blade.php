@extends('layouts.app')

@section('title', 'Import ' . $def['label'] . ' · Duta Tunggal ERP')

@section('content')
@php
    $errorsList = session('import_errors', []);
    $created = session('import_created', []);
@endphp
<div class="space-y-5 max-w-4xl mx-auto w-full">
    <nav class="flex items-center gap-2 text-xs font-semibold text-gray-600" aria-label="Breadcrumb">
        @if (Route::has($listRoute))
            <a href="{{ route($listRoute) }}" class="hover:text-gray-900 hover:underline underline-offset-2">{{ $def['label'] }}</a>
            <span aria-hidden="true">/</span>
        @endif
        <span class="text-[#15803d] font-bold">Import Excel</span>
    </nav>

    <div>
        <h1 class="text-xl font-semibold text-gray-900">Import {{ $def['label'] }}</h1>
        <p class="text-sm text-gray-700 mt-1">Setiap No. Ref di file menjadi satu {{ $def['label'] }} baru berstatus <b>Draft</b>. Dokumen yang sudah ada tidak diubah.</p>
    </div>

    @if ($created !== [])
        <section class="bg-white rounded-2xl border border-gray-200 p-5" aria-labelledby="hasil">
            <h2 id="hasil" class="text-sm font-bold text-gray-900">Dokumen yang dibuat</h2>
            <ul class="mt-2 divide-y divide-gray-100 text-sm">
                @foreach ($created as $doc)
                    <li class="py-2 flex flex-wrap justify-between gap-2">
                        <span class="text-gray-700">No. Ref {{ $doc['ref'] }}</span>
                        <a href="{{ $doc['url'] }}" class="font-semibold text-[#15803d] underline underline-offset-2 hover:text-[#14532d]">{{ $doc['number'] }}</a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($errorsList !== [])
        <section class="bg-red-50 rounded-2xl border border-red-200 p-5" aria-labelledby="salah" role="alert">
            <h2 id="salah" class="text-sm font-bold text-red-900">{{ count($errorsList) }} baris perlu diperbaiki</h2>
            <ul class="mt-2 list-disc pl-5 space-y-1 text-sm text-red-900">
                @foreach (array_slice($errorsList, 0, 50) as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
            @if (count($errorsList) > 50)
                <p class="mt-2 text-xs text-red-800">Dan {{ count($errorsList) - 50 }} lainnya. Perbaiki yang di atas dulu lalu unggah ulang.</p>
            @endif
        </section>
    @endif

    <section class="bg-white rounded-2xl border border-gray-200 p-5 space-y-4" aria-labelledby="langkah">
        <h2 id="langkah" class="text-sm font-bold text-gray-900">Cara mengisi</h2>
        <ol class="text-sm text-gray-800 list-decimal pl-5 space-y-1">
            <li><a href="{{ route('data-transfer.import-doc-template', $page) }}" class="font-semibold text-[#15803d] underline underline-offset-2 hover:text-[#14532d]">Unduh template</a>. Jangan ubah baris judul.</li>
            <li>Satu baris = satu barang. Barang dalam satu dokumen memakai <b>No. Ref</b> yang sama (kode bebas, mis. PNW-1).</li>
            <li>Data dokumen (customer, tanggal, catatan) cukup diisi di baris pertama tiap No. Ref.</li>
            <li>Wajib: {{ implode(', ', $def['required']) }}. Tanggal ditulis dd/mm/yyyy. Kode Cabang kosong = cabang Anda.</li>
            <li>Harga mengikuti aturan yang sama dengan form, termasuk batas harga. Kalau satu dokumen salah, seluruh file dibatalkan.</li>
        </ol>

        <form method="POST" action="{{ route('data-transfer.import-doc-store', $page) }}" enctype="multipart/form-data" class="flex flex-col sm:flex-row sm:items-end gap-3 pt-3 border-t border-gray-100">
            @csrf
            <div class="flex-1 min-w-0">
                <label for="file" class="block text-xs font-semibold text-gray-700">File Excel</label>
                <input id="file" type="file" name="file" accept=".xlsx,.xls,.csv" required
                       class="mt-1 block w-full text-sm text-gray-800 file:mr-3 file:rounded-lg file:border-0 file:bg-gray-100 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-gray-800 hover:file:bg-gray-200">
                @error('file')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="cursor-pointer min-h-10 px-4 py-2 rounded-lg bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">
                Unggah &amp; buat Draft
            </button>
        </form>
    </section>
</div>
@endsection
