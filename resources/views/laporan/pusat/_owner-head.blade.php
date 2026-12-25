{{-- Judul laporan Gambaran Usaha + catatan sumber singkat (opsional). Variabel: $title, $question, $excelRoute --}}
<div class="flex flex-wrap items-start justify-between gap-3">
<div class="min-w-0">
    <nav class="flex items-center gap-2 text-xs font-semibold text-gray-600" aria-label="Breadcrumb">
        <a href="{{ route('laporan.pusat.index') }}" class="hover:text-gray-900 hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#334155]/40 rounded">Pusat Laporan</a>
        <span aria-hidden="true">/</span>
        <span class="text-gray-700">Gambaran Usaha</span>
        <span aria-hidden="true">/</span>
        <span class="text-[#334155] font-bold">{{ $title }}</span>
    </nav>
    <h1 class="mt-1 text-xl font-semibold text-gray-900">{{ $title }}</h1>
    @if (!empty($question))<p class="mt-1 text-xs text-gray-600">{{ $question }}</p>@endif
</div>
@if (!empty($excelRoute))
    @include('partials.excel-button', ['route' => $excelRoute])
@endif
</div>
