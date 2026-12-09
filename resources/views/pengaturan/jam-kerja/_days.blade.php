{{-- Jadwal per hari: $days (1..7 => open/start/end). Nama field days[N][open|start|end]. --}}
<div class="overflow-x-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-xs font-semibold text-gray-600 border-b border-gray-200">
                <th scope="col" class="py-2 pr-2 sm:pr-3">Hari</th>
                <th scope="col" class="py-2 pr-2 sm:pr-3">Buka</th>
                <th scope="col" class="py-2 pr-2 sm:pr-3">Jam buka</th>
                <th scope="col" class="py-2">Jam tutup</th>
            </tr>
        </thead>
        <tbody>
            @foreach (\App\Support\WorkHours::DAY_NAMES as $d => $name)
                @php $day = old("days.$d") ? array_merge($days[$d], ['open' => (bool) old("days.$d.open")]) : $days[$d]; @endphp
                <tr class="border-b border-gray-100 last:border-0" x-data="{ open: {{ $day['open'] ? 'true' : 'false' }} }">
                    <th scope="row" class="py-2 pr-2 sm:pr-3 font-semibold text-gray-900 whitespace-nowrap">{{ $name }}</th>
                    <td class="py-2 pr-2 sm:pr-3">
                        <label class="inline-flex items-center gap-2 cursor-pointer min-h-11">
                            <input type="checkbox" name="days[{{ $d }}][open]" value="1" x-model="open" @checked($day['open'])
                                class="w-5 h-5 rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]/40">
                            <span class="hidden sm:inline text-xs font-semibold" :class="open ? 'text-[#15803d]' : 'text-red-700'" x-text="open ? 'Buka' : 'Libur'">{{ $day['open'] ? 'Buka' : 'Libur' }}</span>
                        </label>
                    </td>
                    <td class="py-2 pr-2 sm:pr-3">
                        <input type="time" name="days[{{ $d }}][start]" value="{{ old("days.$d.start", $day['start']) }}" :disabled="!open" aria-label="Jam buka {{ $name }}"
                            class="w-[6.5rem] sm:w-28 rounded-xl border border-gray-300 px-1.5 sm:px-2 py-2 text-sm tabular-nums focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none disabled:bg-gray-100 disabled:text-gray-400">
                    </td>
                    <td class="py-2">
                        <input type="time" name="days[{{ $d }}][end]" value="{{ old("days.$d.end", $day['end']) }}" :disabled="!open" aria-label="Jam tutup {{ $name }}"
                            class="w-[6.5rem] sm:w-28 rounded-xl border border-gray-300 px-1.5 sm:px-2 py-2 text-sm tabular-nums focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none disabled:bg-gray-100 disabled:text-gray-400">
                        @error("days.$d.end")<p class="mt-1 text-xs font-semibold text-red-700">{{ $message }}</p>@enderror
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
