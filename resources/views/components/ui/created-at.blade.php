@props([
    // Tanggal pembuatan data (created_at). Kosong = "-".
    'at' => null,
    // Nama pembuat (opsional), mis. $so->createdBy?->name
    'by' => null,
    // 'cell' = dua baris kecil untuk kolom tabel; 'line' = satu kalimat untuk halaman detail
    'variant' => 'cell',
])

@php
    $date = $at ? \Illuminate\Support\Carbon::parse($at)->timezone(config('app.timezone')) : null;
@endphp

@if ($variant === 'line')
    <p {{ $attributes->merge(['class' => 'text-xs text-gray-500']) }}>
        @if ($date)
            Dibuat <time datetime="{{ $date->toIso8601String() }}" class="tabular-nums">{{ $date->translatedFormat('d M Y, H:i') }}</time>@if ($by) oleh <span class="font-medium text-gray-700">{{ $by }}</span>@endif
        @else
            Tanggal pembuatan tidak tercatat
        @endif
    </p>
@else
    @if ($date)
        <time datetime="{{ $date->toIso8601String() }}" {{ $attributes->merge(['class' => 'block whitespace-nowrap tabular-nums text-xs text-gray-700']) }}>
            {{ $date->translatedFormat('d M Y') }}
            <span class="block text-gray-500">{{ $date->format('H:i') }}@if ($by) · {{ $by }}@endif</span>
        </time>
    @else
        <span {{ $attributes->merge(['class' => 'text-xs text-gray-400']) }}>-</span>
    @endif
@endif
