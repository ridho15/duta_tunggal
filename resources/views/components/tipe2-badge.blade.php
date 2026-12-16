@props(['customer' => null])
{{-- Penanda customer Tipe 2 (harga khusus: diskon kategori otomatis), dipakai di Penawaran & SO. --}}
@if ($customer?->is_tipe_2)
    <span {{ $attributes->merge(['class' => 'inline-flex items-center rounded-md border border-purple-200 bg-purple-50 px-1.5 py-0.5 text-[10px] font-bold text-purple-700 align-middle whitespace-nowrap']) }} title="Customer Tipe 2: diskon kategori produk terisi otomatis">Tipe 2</span>
@endif
