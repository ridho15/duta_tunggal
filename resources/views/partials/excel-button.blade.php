{{-- Tombol Ekspor Excel standar: ikut centang Export (Access) dan filter halaman yang sedang dipakai. --}}
@accessRoute($route)
<a href="{{ route($route, array_merge(request()->query(), $params ?? [])) }}"
   class="inline-flex shrink-0 items-center gap-2 px-3.5 py-2 bg-[#334155] hover:bg-[#1e293b] text-white text-xs font-semibold rounded-lg shadow-sm transition active:scale-[0.98]">
    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" /></svg>
    <span>{{ $label ?? 'Ekspor Excel' }}</span>
</a>
@endaccessRoute
