@props([
    // Model Eloquent: tanggal & nama pembuat/pengubah dibaca dari created_at, created_by, updated_at, updated_by
    'model' => null,
    // Untuk baris non-model (array / query mentah): isi manual
    'at' => null,
    'by' => null,
    'updatedAt' => null,
    'updatedBy' => null,
    // 'cell' = ringkas untuk kolom tabel; 'line' = satu baris di bawah judul halaman detail/ubah, dengan tautan riwayat
    'variant' => 'cell',
])

@php
    use App\Support\AuditTrail;

    $tz = config('app.timezone');
    $read = fn ($key) => $model ? $model->getAttribute($key) : null;
    $created = ($model ? $read('created_at') : $at);
    $updated = ($model ? $read('updated_at') : $updatedAt);
    $created = $created ? \Illuminate\Support\Carbon::parse($created)->timezone($tz) : null;
    $updated = $updated ? \Illuminate\Support\Carbon::parse($updated)->timezone($tz) : null;
    $creator = $model ? AuditTrail::userName($read('created_by')) : $by;
    $editor = $model ? AuditTrail::userName($read('updated_by')) : $updatedBy;
    // "Diedit" hanya bila memang berubah setelah dibuat (lebih dari 1 menit), agar simpan pertama tidak terbaca sebagai edit
    $edited = $updated && (! $created || $updated->gt($created->copy()->addMinute()));
    // Halaman detail/ubah: riwayat data ini tampil di bagian paling bawah halaman (stack 'audit-trail' di layout)
    // Tidak di halaman daftar (route *.index): kartu per baris memakai variant line, riwayat hanya untuk halaman satu data
    $showAudit = $variant === 'line' && $model && $model->getKey()
        && ! str_ends_with((string) request()->route()?->getName(), '.index')
        && \App\Support\Access::allowsRoute('settings.audit-trail.index', auth()->user())
        && AuditTrail::claimSection($model);
    $historyUrl = $showAudit ? '#audit-trail' : null;
@endphp

@if ($variant === 'line')
    <p {{ $attributes->merge(['class' => 'flex flex-wrap items-baseline gap-x-3 gap-y-0.5 text-xs text-gray-600']) }}>
        @if ($created)
            <span>Dibuat <time datetime="{{ $created->toIso8601String() }}" class="tabular-nums">{{ $created->translatedFormat('d M Y, H:i') }}</time>@if ($creator) oleh <span class="font-semibold text-gray-800">{{ $creator }}</span>@endif</span>
        @else
            <span>Tanggal dibuat tidak tercatat</span>
        @endif
        @if ($edited)
            <span>Diedit <time datetime="{{ $updated->toIso8601String() }}" class="tabular-nums">{{ $updated->translatedFormat('d M Y, H:i') }}</time>@if ($editor) oleh <span class="font-semibold text-gray-800">{{ $editor }}</span>@endif</span>
        @endif
        @if ($historyUrl)
            <a href="{{ $historyUrl }}" class="font-semibold text-[#15803d] hover:text-[#166534] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Lihat audit trail</a>
        @endif
    </p>
    @if ($showAudit)
        @push('audit-trail')
            <x-ui.audit-trail :model="$model" />
        @endpush
    @endif
@else
    @if ($created)
        <div {{ $attributes->merge(['class' => 'text-xs leading-snug whitespace-nowrap']) }}>
            <p class="text-gray-800"><time datetime="{{ $created->toIso8601String() }}" class="tabular-nums">{{ $created->translatedFormat('d M Y, H:i') }}</time></p>
            @if ($creator)<p class="text-gray-600">{{ $creator }}</p>@endif
            @if ($edited)
                <p class="mt-0.5 text-gray-600">Diedit <time datetime="{{ $updated->toIso8601String() }}" class="tabular-nums">{{ $updated->translatedFormat('d M, H:i') }}</time>@if ($editor) · {{ $editor }}@endif</p>
            @endif
        </div>
    @else
        <span {{ $attributes->merge(['class' => 'text-xs text-gray-500']) }}>-</span>
    @endif
@endif
