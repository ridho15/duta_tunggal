@extends('layouts.app')

@section('title', 'Audit Trail · Duta Tunggal ERP')

@php
    use App\Http\Controllers\Pengaturan\AuditTrailController as Audit;
    use App\Support\AuditTrail;

    $field = 'mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $actionStyle = [
        'created' => ['Dibuat', 'text-[#14532d] bg-[#f0fdf4] border-[#bbf7d0]'],
        'updated' => ['Diubah', 'text-amber-900 bg-amber-50 border-amber-200'],
        'deleted' => ['Dihapus', 'text-red-800 bg-red-50 border-red-200'],
        'login' => ['Akun', 'text-sky-900 bg-sky-50 border-sky-200'],
        'other' => ['Lainnya', 'text-gray-700 bg-gray-50 border-gray-200'],
    ];
@endphp

@section('content')
<div class="space-y-5 max-w-6xl">
    <div>
        <p class="text-xs font-semibold text-gray-500 mb-1">Pengaturan</p>
        <h1 class="text-xl font-semibold text-gray-900">Audit Trail</h1>
        <p class="mt-1 text-sm text-gray-600">
            @if ($recordMode)
                Seluruh riwayat <b>{{ $recordTitle }}</b>.
                <a href="{{ route('settings.audit-trail.index') }}" class="font-semibold text-[#15803d] hover:underline underline-offset-2">Lihat semua data</a>
            @else
                Siapa membuat, mengubah, atau menghapus data, kapan, dan nilai sebelum serta sesudahnya.
            @endif
        </p>
    </div>

    @if (! $recordMode)
        <form method="GET" class="bg-white rounded-2xl border border-gray-200 p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end" aria-label="Saring riwayat">
            <label class="text-xs font-semibold text-gray-700">Dari
                <input type="date" name="dari" value="{{ $from->toDateString() }}" max="{{ now()->toDateString() }}" class="{{ $field }}">
            </label>
            <label class="text-xs font-semibold text-gray-700">Sampai
                <input type="date" name="sampai" value="{{ $to->toDateString() }}" max="{{ now()->toDateString() }}" class="{{ $field }}">
                @error('sampai')<span class="block mt-1 text-xs font-semibold text-red-700">{{ $message }}</span>@enderror
            </label>
            <div class="text-xs font-semibold text-gray-700">
                <span id="audit-user-label">Pengguna</span>
                <div class="mt-1"><x-searchable-select name="user_id" :options="$users" :value="$filters['user_id'] ?? null" placeholder="Semua pengguna" /></div>
            </div>
            <div class="text-xs font-semibold text-gray-700">
                <span>Modul</span>
                <div class="mt-1"><x-searchable-select name="modul" :options="$modules" :value="$filters['modul'] ?? null" placeholder="Semua modul" /></div>
            </div>
            <label class="text-xs font-semibold text-gray-700">Aksi
                <select name="aksi" class="cursor-pointer {{ $field }}">
                    <option value="">Semua aksi</option>
                    @foreach ($actions as $a)
                        <option value="{{ $a['id'] }}" @selected(($filters['aksi'] ?? '') === $a['id'])>{{ $a['label'] }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-xs font-semibold text-gray-700">Cari
                <input type="search" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="100" placeholder="No. dokumen, kode, ID" class="{{ $field }}">
            </label>
            <div class="sm:col-span-2 lg:col-span-6 flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs text-gray-600">Bawaan: 30 hari terakhir. Riwayat sebelum fitur ini aktif hanya berisi data yang sudah tercatat sistem.</p>
                <div class="flex gap-2">
                    <a href="{{ route('settings.audit-trail.index') }}" class="min-h-11 inline-flex items-center px-4 rounded-xl border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Hapus saringan</a>
                    <button type="submit" class="cursor-pointer min-h-11 px-5 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Tampilkan</button>
                </div>
            </div>
        </form>
    @endif

    <section aria-labelledby="riwayat" class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
        <header class="px-4 py-3 border-b border-gray-100 flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="riwayat" class="text-sm font-bold text-gray-900">Riwayat</h2>
            <p class="text-xs text-gray-600 tabular-nums">{{ number_format($activities->total(), 0, ',', '.') }} catatan</p>
        </header>

        @if ($activities->isEmpty())
            <div class="p-10 text-center">
                <p class="text-sm font-semibold text-gray-800">Tidak ada riwayat untuk saringan ini.</p>
                <p class="mt-1 text-sm text-gray-600">Perlebar rentang tanggal atau kosongkan saringan pengguna, modul, dan aksi.</p>
            </div>
        @else
            <ol class="divide-y divide-gray-100">
                @foreach ($activities as $activity)
                    @php
                        $event = Audit::eventOf($activity);
                        [$actionLabel, $actionClass] = $actionStyle[$event];
                        $props = $activity->properties ? $activity->properties->toArray() : [];
                        $new = AuditTrail::clean((array) ($props['attributes'] ?? []));
                        $old = AuditTrail::clean((array) ($props['old'] ?? []));
                        $changes = $event === 'updated'
                            ? collect($new)->except(AuditTrail::NOISE_FIELDS)->map(fn ($value, $key) => [$key, $old[$key] ?? null, $value])->values()
                            : collect();
                        $label = $props['label'] ?? AuditTrail::recordLabel($new) ?? AuditTrail::recordLabel($old);
                        $who = $activity->causer_id ? (AuditTrail::userName($activity->causer_id) ?? 'Pengguna #' . $activity->causer_id)
                            : ($activity->description === 'Login gagal' ? 'Tidak dikenal' : 'Sistem');
                        $at = $activity->created_at?->timezone(config('app.timezone'));
                        $ctx = (array) ($props['context'] ?? array_filter(['ip' => $props['ip'] ?? null, 'user_agent' => $props['user_agent'] ?? null]));
                        $source = ($ctx['source'] ?? null) === 'console' ? 'Perintah server' : collect([$ctx['ip'] ?? null, AuditTrail::device($ctx['user_agent'] ?? null)])->filter()->implode(' · ');
                    @endphp
                    <li class="px-4 py-3">
                        <div class="flex flex-wrap items-start gap-x-4 gap-y-1">
                            <time datetime="{{ $at?->toIso8601String() }}" class="w-36 shrink-0 text-xs text-gray-600 tabular-nums pt-0.5">{{ $at?->translatedFormat('d M Y, H:i:s') }}</time>
                            <div class="min-w-0 flex-1">
                                <p class="text-sm text-gray-900">
                                    <span class="font-semibold">{{ $who }}</span>
                                    <span class="inline-block mx-1 px-1.5 py-px rounded border text-[11px] font-semibold {{ $actionClass }}">{{ in_array($event, ['other', 'login'], true) ? rtrim($activity->description, '.') : $actionLabel }}</span>
                                    @if ($activity->subject_type)
                                        <span class="text-gray-700">{{ AuditTrail::moduleLabel($activity->subject_type) }}</span>
                                        @if ($label)<span class="font-semibold">{{ $label }}</span>@endif
                                        @unless ($recordMode)
                                            <a href="{{ route('settings.audit-trail.index', ['subject_type' => $activity->subject_type, 'subject_id' => $activity->subject_id]) }}" class="ml-1 text-xs font-semibold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">#{{ $activity->subject_id }}</a>
                                        @else
                                            <span class="text-xs text-gray-600">#{{ $activity->subject_id }}</span>
                                        @endunless
                                    @endif
                                </p>

                                <p class="mt-0.5 flex flex-wrap gap-x-3 text-xs text-gray-600">
                                    @if ($source)<span>{{ $source }}</span>@endif
                                    @if ($activity->description === 'Login gagal' && ! empty($props['login']))<span>mencoba akun {{ $props['login'] }}</span>@endif
                                    <a href="{{ route('settings.audit-trail.show', $activity) }}" class="font-semibold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Detail<span class="sr-only"> catatan #{{ $activity->id }}</span></a>
                                </p>

                                @if ($changes->isNotEmpty())
                                    <div class="mt-2 overflow-x-auto rounded-lg border border-gray-200">
                                        <table class="w-full text-xs">
                                            <thead class="bg-gray-50 text-gray-700">
                                                <tr>
                                                    <th scope="col" class="px-3 py-1.5 text-left font-semibold">Field</th>
                                                    <th scope="col" class="px-3 py-1.5 text-left font-semibold">Sebelum</th>
                                                    <th scope="col" class="px-3 py-1.5 text-left font-semibold">Sesudah</th>
                                                    <th scope="col" class="px-3 py-1.5 text-left font-semibold">Selisih</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-gray-100">
                                                @foreach ($changes as [$key, $before, $after])
                                                    @php $diff = AuditTrail::difference($key, $before, $after); @endphp
                                                    <tr>
                                                        <th scope="row" class="px-3 py-1.5 text-left font-normal text-gray-700 whitespace-nowrap">{{ AuditTrail::fieldLabel($key) }}</th>
                                                        <td class="px-3 py-1.5 text-gray-700 tabular-nums break-words">{{ AuditTrail::reference($key, $before) ?? AuditTrail::displayValue($before, $key) }}</td>
                                                        <td class="px-3 py-1.5 text-gray-900 font-semibold tabular-nums break-words">{{ AuditTrail::reference($key, $after) ?? AuditTrail::displayValue($after, $key) }}</td>
                                                        <td class="px-3 py-1.5 tabular-nums whitespace-nowrap {{ $diff ? ($diff['up'] ? 'text-[#14532d]' : 'text-red-700') : 'text-gray-500' }}">{{ $diff['text'] ?? '-' }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                @elseif (in_array($event, ['created', 'deleted'], true) && $new !== [])
                                    <details class="mt-1 text-xs">
                                        <summary class="cursor-pointer font-semibold text-gray-700 hover:text-gray-900">Lihat isi data ({{ formatNumber(count($new)) }} field)</summary>
                                        <dl class="mt-1.5 grid grid-cols-1 sm:grid-cols-[minmax(8rem,auto)_1fr] gap-x-3 gap-y-1">
                                            @foreach (collect($new)->except(AuditTrail::NOISE_FIELDS) as $key => $value)
                                                <dt class="text-gray-600">{{ AuditTrail::fieldLabel($key) }}</dt>
                                                <dd class="text-gray-900 break-words tabular-nums">{{ AuditTrail::reference($key, $value) ?? AuditTrail::displayValue($value, $key) }}</dd>
                                            @endforeach
                                        </dl>
                                    </details>
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
            </ol>
            @if ($activities->hasPages())
                <div class="px-4 py-3 border-t border-gray-100">{{ $activities->links() }}</div>
            @endif
        @endif
    </section>
</div>
@endsection
