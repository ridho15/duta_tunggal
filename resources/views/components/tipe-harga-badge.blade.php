@props(['customer' => null])
{{-- Penanda customer Tipe 2 / Tipe 3 (harga khusus: diskon kategori otomatis), dipakai di Penawaran & SO. --}}
@if ($tipe = $customer?->tipeHarga())
    <span {{ $attributes->merge(['class' => 'inline-flex items-center rounded-md border px-1.5 py-0.5 text-[10px] font-bold align-middle whitespace-nowrap ' . ($tipe === 3 ? 'border-sky-200 bg-sky-50 text-sky-700' : 'border-purple-200 bg-purple-50 text-purple-700')]) }} title="Customer Tipe {{ $tipe }}: diskon kategori produk terisi otomatis">Tipe {{ $tipe }}</span>
@endif
