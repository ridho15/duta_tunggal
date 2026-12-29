{{-- Jadwal khusus & lembur peran ($role, $work = WorkHours::config()). Form terpisah dari checklist akses. --}}
@php
    $rc = $work['roles'][$role->id] ?? null;
    $useCustom = (bool) old('use_custom', $rc['use_custom'] ?? false);
    $todayStr = now()->toDateString();
    $overtimeOn = (bool) old('overtime', ($rc['overtime_date'] ?? null) === $todayStr);
    $todayIso = now()->isoWeekday();
    $todayDay = ($useCustom && $rc ? $rc['days'] : $work['global']['days'])[$todayIso];
@endphp
<form id="jam-kerja" method="POST" action="{{ route('settings.roles.work-hours.update', $role) }}"
    class="bg-white rounded-2xl border border-gray-200 p-4 space-y-4 scroll-mt-20"
    x-data="{ custom: {{ $useCustom ? 'true' : 'false' }}, lembur: {{ $overtimeOn ? 'true' : 'false' }} }">
    @csrf
    @method('PUT')
    <div>
        <h2 class="text-base font-semibold text-gray-900">Jam kerja &amp; lembur</h2>
        <p class="mt-1 text-sm text-gray-700">
            @if ($work['global']['enabled'])
                Di luar jam kerja, user peran ini tidak bisa membuka sistem.
            @else
                Pembatasan jam kerja sedang <b>nonaktif</b>. Nyalakan di <a href="{{ route('settings.work-hours.edit') }}" class="font-semibold text-[#15803d] underline underline-offset-2">Jam Kerja Sistem</a>.
            @endif
        </p>
    </div>

    <label class="flex items-start gap-2 cursor-pointer min-h-11">
        <input type="checkbox" name="use_custom" value="1" x-model="custom" @checked($useCustom)
            class="mt-0.5 w-5 h-5 rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]/40">
        <span class="text-sm text-gray-900"><b>Jadwal khusus untuk peran ini</b><br><span class="text-gray-600">Tanpa centang, peran ini ikut jadwal umum.</span></span>
    </label>
    <div x-show="custom" x-cloak>
        @include('pengaturan.jam-kerja._days', ['days' => $rc && $rc['use_custom'] ? $rc['days'] : $work['global']['days']])
    </div>

    <div class="rounded-xl border border-gray-200 p-3 space-y-3">
        <label class="flex items-start gap-2 cursor-pointer min-h-11">
            <input type="checkbox" name="overtime" value="1" x-model="lembur" @checked($overtimeOn)
                class="mt-0.5 w-5 h-5 rounded border-gray-300 text-amber-600 focus:ring-amber-500/40">
            <span class="text-sm text-gray-900"><b>Lembur hari ini</b> ({{ \App\Support\WorkHours::DAY_NAMES[$todayIso] }}, {{ now()->format('d/m/Y') }})<br>
                <span class="text-gray-600">
                    @if ($todayDay['open'])
                        Jam kerja hari ini {{ $todayDay['start'] }}–{{ $todayDay['end'] }}. Lembur memperpanjang jam tutup dan berakhir otomatis besok.
                    @else
                        Hari ini libur, jadi lembur tidak berlaku.
                    @endif
                </span>
            </span>
        </label>
        <div x-show="lembur" x-cloak class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
                <label for="overtime-until" class="block text-xs font-semibold text-gray-700 mb-1">Lembur sampai jam</label>
                <input id="overtime-until" type="time" name="overtime_until" value="{{ old('overtime_until', ($rc['overtime_date'] ?? null) === $todayStr ? $rc['overtime_until'] : '') }}"
                    class="w-32 rounded-xl border border-gray-300 px-2 py-2 text-sm tabular-nums focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none">
                @error('overtime_until')<p class="mt-1 text-xs font-semibold text-red-700">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="overtime-note" class="block text-xs font-semibold text-gray-700 mb-1">Keterangan (opsional)</label>
                <input id="overtime-note" type="text" name="overtime_note" maxlength="200" value="{{ old('overtime_note', ($rc['overtime_date'] ?? null) === $todayStr ? ($rc['overtime_note'] ?? '') : '') }}"
                    placeholder="Stock opname akhir bulan"
                    class="w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none">
            </div>
        </div>
    </div>

    <div class="flex justify-end">
        <button type="submit" class="cursor-pointer min-h-11 inline-flex items-center justify-center px-5 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">
            Simpan jam kerja peran
        </button>
    </div>
</form>
