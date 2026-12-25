{{-- Export / Import di setiap halaman daftar data: Owner / Super Admin, atau peran dengan centang Export / Import Excel --}}
@php
    $dtRoute = request()->route()?->getName();
    $dtPage = null;
    if ($dtRoute && str_ends_with($dtRoute, '.index') && \App\Support\Access::canExportImport()) {
        $dtKey = \App\Support\Access::keyForRoute($dtRoute);
        $dtCandidate = $dtKey && ! in_array($dtKey, ['export', 'import'], true) ? \App\Support\Access::split($dtKey)[0] : null;
        $dtPage = $dtCandidate && isset(\App\Support\DataTransfer::datasets()[$dtCandidate]) ? $dtCandidate : null;
    }
@endphp
@if ($dtPage)
    @php
        $dtHasDate = ! empty(\App\Support\DataTransfer::datasets()[$dtPage]['date']);
        $dtImportable = \App\Support\DataTransfer::importable($dtPage) && \App\Support\Access::canImport();
        $dtCanExport = \App\Support\Access::canExport();
        $dtDocImport = \App\Support\TransactionImport::supports($dtPage) && \App\Support\Access::canImport()
            && \App\Support\Access::allowsRoute(\App\Support\TransactionImport::definition($dtPage)['store_route']);
    @endphp
    <details class="group rounded-xl border border-gray-200 bg-white text-sm">
        <summary class="cursor-pointer list-none flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 rounded-xl hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#334155]/40">
            <span class="font-bold text-gray-800">Export / Import data</span>
            <span class="text-xs font-semibold text-[#334155]">
                <span class="group-open:hidden">Buka</span><span class="hidden group-open:inline">Tutup</span>
            </span>
        </summary>
        <div class="px-4 pb-4 pt-1 flex flex-col lg:flex-row lg:items-end gap-4 border-t border-gray-100">
            @if ($dtCanExport)
            <form method="GET" action="{{ route('data-transfer.export', $dtPage) }}" class="flex flex-wrap items-end gap-2" data-no-disable>
                @if ($dtHasDate)
                    <label class="text-xs font-semibold text-gray-700">
                        Dari tanggal
                        <input type="date" name="from" value="{{ request('from', request('start_date', request('date_from'))) }}" class="mt-1 block rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:border-[#334155] focus:ring-2 focus:ring-[#334155]/30 focus:outline-none">
                    </label>
                    <label class="text-xs font-semibold text-gray-700">
                        Sampai
                        <input type="date" name="to" value="{{ request('to', request('end_date', request('date_to'))) }}" class="mt-1 block rounded-lg border border-gray-300 px-2 py-1.5 text-sm focus:border-[#334155] focus:ring-2 focus:ring-[#334155]/30 focus:outline-none">
                    </label>
                @endif
                <button type="submit" name="format" value="xlsx" class="cursor-pointer min-h-10 px-3 py-2 rounded-lg bg-[#334155] text-white text-xs font-bold hover:bg-[#1e293b] active:bg-[#0f172a] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#334155]/40">
                    Export Excel
                </button>
                <button type="submit" name="format" value="csv" class="cursor-pointer min-h-10 px-3 py-2 rounded-lg border border-gray-300 bg-white text-xs font-bold text-gray-800 hover:bg-gray-50 active:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">
                    Export CSV
                </button>
            </form>
            @endif
            @if ($dtCanExport && $dtHasDate)
                <p class="text-xs text-gray-600 lg:flex-1">Kosongkan tanggal untuk semua data.</p>
            @else
                <span class="lg:flex-1"></span>
            @endif
            @if ($dtDocImport)
                <a href="{{ route('data-transfer.import-doc', $dtPage) }}" class="min-h-10 inline-flex items-center justify-center px-3 py-2 rounded-lg border border-gray-300 bg-white text-xs font-bold text-gray-800 hover:bg-gray-50 active:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">
                    Import Excel (dokumen baru)
                </a>
            @endif
            @if ($dtImportable)
                <a href="{{ route('data-transfer.import', $dtPage) }}" class="min-h-10 inline-flex items-center justify-center px-3 py-2 rounded-lg border border-gray-300 bg-white text-xs font-bold text-gray-800 hover:bg-gray-50 active:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">
                    Import Excel / CSV
                </a>
            @endif
        </div>
    </details>
@endif
