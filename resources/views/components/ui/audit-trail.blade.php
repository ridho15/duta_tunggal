@props([
    // Data yang riwayatnya ditampilkan di bagian bawah halaman detail / ubah
    'model',
])

@php
    use App\Http\Controllers\Pengaturan\AuditTrailController as Audit;
    use App\Support\AuditTrail;

    $history = AuditTrail::historyFor($model);
    $tz = config('app.timezone');
    $style = [
        'created' => ['Dibuat', 'text-[#14532d] bg-[#f0fdf4] border-[#bbf7d0]'],
        'updated' => ['Diubah', 'text-amber-900 bg-amber-50 border-amber-200'],
        'deleted' => ['Dihapus', 'text-red-800 bg-red-50 border-red-200'],
        'login' => ['Akun', 'text-sky-900 bg-sky-50 border-sky-200'],
        'other' => ['Lainnya', 'text-gray-700 bg-gray-50 border-gray-200'],
    ];
    $isSelf = fn ($a) => $a->subject_type === $model->getMorphClass() && (string) $a->subject_id === (string) $model->getKey();
    $canOpenDetail = \Illuminate\Support\Facades\Route::has('settings.audit-trail.show') && \App\Support\Access::allowsRoute('settings.audit-trail.show', auth()->user());
@endphp

<section id="audit-trail" aria-labelledby="audit-trail-title" class="mt-8 bg-white rounded-2xl border border-gray-200 overflow-hidden scroll-mt-6">
    <header class="px-4 py-3 border-b border-gray-100 flex flex-wrap items-baseline justify-between gap-2">
        <div>
            <h2 id="audit-trail-title" class="text-sm font-bold text-gray-900">Audit trail</h2>
            <p class="text-xs text-gray-600">Siapa membuat dan mengubah data ini, kapan, dari mana, dan nilai sebelum serta sesudahnya.</p>
        </div>
        <p class="text-xs text-gray-600 tabular-nums">{{ number_format($history['total'], 0, ',', '.') }} catatan</p>
    </header>

    @if ($history['items']->isEmpty())
        <p class="px-4 py-5 text-sm text-gray-700">Belum ada riwayat tercatat untuk data ini. Perubahan berikutnya akan muncul di sini.</p>
    @else
        <ol class="divide-y divide-gray-100">
            @foreach ($history['items'] as $activity)
                @php
                    $event = Audit::eventOf($activity);
                    [$actionLabel, $actionClass] = $style[$event];
                    $props = $activity->properties ? $activity->properties->toArray() : [];
                    $new = AuditTrail::clean((array) ($props['attributes'] ?? []));
                    $old = AuditTrail::clean((array) ($props['old'] ?? []));
                    $changes = $event === 'updated' ? collect($new)->except(AuditTrail::NOISE_FIELDS) : collect();
                    $ctx = (array) ($props['context'] ?? []);
                    $source = ($ctx['source'] ?? null) === 'console' ? 'Perintah server' : collect([$ctx['ip'] ?? null, AuditTrail::device($ctx['user_agent'] ?? null)])->filter()->implode(' · ');
                    $who = $activity->causer_id ? (AuditTrail::userName($activity->causer_id) ?? 'Pengguna #' . $activity->causer_id) : 'Sistem';
                    $at = $activity->created_at?->timezone($tz);
                    $self = $isSelf($activity);
                    $label = $props['label'] ?? AuditTrail::recordLabel($new) ?? AuditTrail::recordLabel($old);
                @endphp
                <li class="px-4 py-3 {{ $self ? '' : 'bg-gray-50/60' }}">
                    <div class="flex flex-wrap items-start gap-x-4 gap-y-1">
                        <time datetime="{{ $at?->toIso8601String() }}" class="w-36 shrink-0 text-xs text-gray-600 tabular-nums pt-0.5">{{ $at?->translatedFormat('d M Y, H:i:s') }}</time>
                        <div class="min-w-0 flex-1">
                            <p class="text-sm text-gray-900">
                                <span class="font-semibold">{{ $who }}</span>
                                <span class="inline-block mx-1 px-1.5 py-px rounded border text-[11px] font-semibold {{ $actionClass }}">{{ in_array($event, ['other', 'login'], true) ? rtrim($activity->description, '.') : $actionLabel }}</span>
                                @unless ($self)
                                    <span class="text-gray-700">{{ AuditTrail::moduleLabel($activity->subject_type) }}</span>
                                    @if ($label)<span class="font-semibold">{{ $label }}</span>@endif
                                    <span class="text-xs text-gray-600">(bagian dari simpan yang sama)</span>
                                @endunless
                            </p>
                            <p class="mt-0.5 flex flex-wrap gap-x-3 text-xs text-gray-600">
                                @if ($source)<span>{{ $source }}</span>@endif
                                @if ($canOpenDetail)
                                    <a href="{{ route('settings.audit-trail.show', $activity) }}" class="font-semibold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Detail lengkap<span class="sr-only"> catatan #{{ $activity->id }}</span></a>
                                @endif
                            </p>

                            @if ($changes->isNotEmpty())
                                <div class="mt-2 overflow-x-auto rounded-lg border border-gray-200 bg-white">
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
                                            @foreach ($changes as $key => $after)
                                                @php $before = $old[$key] ?? null; $diff = AuditTrail::difference($key, $before, $after); @endphp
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
                                    <summary class="cursor-pointer font-semibold text-gray-700 hover:text-gray-900">Lihat isi data saat {{ $event === 'created' ? 'dibuat' : 'dihapus' }}</summary>
                                    <dl class="mt-1.5 grid grid-cols-1 sm:grid-cols-[minmax(8rem,auto)_1fr] gap-x-3 gap-y-1">
                                        @foreach (collect($new)->except([...AuditTrail::NOISE_FIELDS, 'id']) as $key => $value)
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
        @if ($history['total'] > $history['items']->count() && \Illuminate\Support\Facades\Route::has('settings.audit-trail.index'))
            <div class="px-4 py-3 border-t border-gray-100 text-sm">
                <a href="{{ route('settings.audit-trail.index', ['subject_type' => $model->getMorphClass(), 'subject_id' => $model->getKey()]) }}" class="font-semibold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Tampilkan semua {{ number_format($history['total'], 0, ',', '.') }} catatan</a>
            </div>
        @endif
    @endif
</section>
