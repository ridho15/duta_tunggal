@extends('layouts.app')

@section('title', 'Detail Audit Trail · Duta Tunggal ERP')

@php
    use App\Http\Controllers\Pengaturan\AuditTrailController as Audit;
    use App\Support\AuditTrail;

    $actionStyle = [
        'created' => ['Dibuat', 'text-[#14532d] bg-[#f0fdf4] border-[#bbf7d0]'],
        'updated' => ['Diubah', 'text-amber-900 bg-amber-50 border-amber-200'],
        'deleted' => ['Dihapus', 'text-red-800 bg-red-50 border-red-200'],
        'login' => [rtrim($activity->description, '.'), 'text-sky-900 bg-sky-50 border-sky-200'],
        'other' => [rtrim($activity->description, '.'), 'text-gray-700 bg-gray-50 border-gray-200'],
    ];
    [$actionLabel, $actionClass] = $actionStyle[$event];
    $at = $activity->created_at?->timezone(config('app.timezone'));
    $who = $causer?->name ?? ($activity->causer_id ? 'Pengguna #' . $activity->causer_id . ' (sudah dihapus)' : ($activity->description === 'Login gagal' ? 'Tidak dikenal' : 'Sistem'));
    $changedCount = $fields->where('changed', true)->count();
    $showBefore = in_array($event, ['updated', 'deleted'], true);
    $showAfter = in_array($event, ['created', 'updated'], true);
    $value = function ($raw, $ref, $key) {
        $text = AuditTrail::displayValue($raw, $key);
        return $ref ? [$ref, $text] : [$text, null];
    };
@endphp

@section('content')
<div class="space-y-5 max-w-5xl">
    <div>
        <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('settings.audit-trail.index') }}" class="text-xs font-semibold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Kembali ke Audit Trail</a>
        <h1 class="mt-2 text-xl font-semibold text-gray-900">
            {{ $activity->subject_type ? AuditTrail::moduleLabel($activity->subject_type) : 'Aktivitas akun' }}
            @if ($label)<span class="text-gray-700">{{ $label }}</span>@endif
        </h1>
        <p class="mt-1 flex flex-wrap items-center gap-2 text-sm text-gray-700">
            <span class="inline-block px-1.5 py-px rounded border text-xs font-semibold {{ $actionClass }}">{{ $actionLabel }}</span>
            <span>oleh <b class="text-gray-900">{{ $who }}</b></span>
            <span>pada <time datetime="{{ $at?->toIso8601String() }}" class="tabular-nums">{{ $at?->translatedFormat('l, d F Y, H:i:s') }}</time></span>
        </p>
    </div>

    {{-- Siapa & dari mana --}}
    <section aria-labelledby="sumber" class="bg-white rounded-2xl border border-gray-200">
        <h2 id="sumber" class="px-4 pt-3 text-sm font-bold text-gray-900">Pelaku & sumber</h2>
        <dl class="px-4 py-3 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3 text-sm">
            <div>
                <dt class="text-xs font-semibold text-gray-600">Pengguna</dt>
                <dd class="text-gray-900">{{ $who }}@if ($causer?->email) <span class="text-gray-600">· {{ $causer->email }}</span>@endif</dd>
            </div>
            <div>
                <dt class="text-xs font-semibold text-gray-600">Peran saat ini</dt>
                <dd class="text-gray-900">{{ $causer && $causer->roles->isNotEmpty() ? $causer->roles->pluck('name')->implode(', ') : '-' }}</dd>
            </div>
            @if (($context['source'] ?? null) === 'console')
                <div class="sm:col-span-2">
                    <dt class="text-xs font-semibold text-gray-600">Dijalankan dari</dt>
                    <dd class="text-gray-900">Perintah server{{ ! empty($context['command']) ? ': ' . $context['command'] : '' }}</dd>
                </div>
            @else
                <div>
                    <dt class="text-xs font-semibold text-gray-600">Alamat IP</dt>
                    <dd class="text-gray-900 tabular-nums">{{ $context['ip'] ?? 'Tidak tercatat' }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-semibold text-gray-600">Perangkat</dt>
                    <dd class="text-gray-900">
                        {{ AuditTrail::device($context['user_agent'] ?? null) ?? 'Tidak tercatat' }}
                        @if (! empty($context['user_agent']))
                            <details class="text-xs text-gray-600"><summary class="cursor-pointer font-semibold">Teks lengkap</summary><p class="mt-1 break-all">{{ $context['user_agent'] }}</p></details>
                        @endif
                    </dd>
                </div>
                <div>
                    <dt class="text-xs font-semibold text-gray-600">Aksi sistem</dt>
                    <dd class="text-gray-900 break-all">{{ trim(($context['method'] ?? '') . ' ' . ($context['route'] ?? '')) ?: 'Tidak tercatat' }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-semibold text-gray-600">Alamat halaman</dt>
                    <dd class="text-gray-900 break-all">{{ $context['url'] ?? 'Tidak tercatat' }}</dd>
                </div>
                @if (! empty($context['referer']))
                    <div class="sm:col-span-2">
                        <dt class="text-xs font-semibold text-gray-600">Dibuka dari halaman</dt>
                        <dd class="text-gray-900 break-all">{{ $context['referer'] }}</dd>
                    </div>
                @endif
            @endif
            @if (! empty($props['login']))
                <div>
                    <dt class="text-xs font-semibold text-gray-600">Akun yang dicoba</dt>
                    <dd class="text-gray-900">{{ $props['login'] }}@if (! empty($props['account_user_id']) && AuditTrail::userName($props['account_user_id'])) <span class="text-gray-600">· milik {{ AuditTrail::userName($props['account_user_id']) }}</span>@endif</dd>
                </div>
            @endif
            <div>
                <dt class="text-xs font-semibold text-gray-600">No. catatan</dt>
                <dd class="text-gray-900 tabular-nums">#{{ $activity->id }}@if ($activity->subject_id) · data #{{ $activity->subject_id }}@endif</dd>
            </div>
        </dl>
        @if ($activity->subject_type && $activity->subject_id)
            <div class="px-4 py-3 border-t border-gray-100">
                <a href="{{ route('settings.audit-trail.index', ['subject_type' => $activity->subject_type, 'subject_id' => $activity->subject_id]) }}" class="text-sm font-semibold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Lihat seluruh riwayat data ini</a>
            </div>
        @endif
    </section>

    {{-- Isi data --}}
    @if ($fields->isNotEmpty())
        <section aria-labelledby="isi" class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
            <header class="px-4 py-3 border-b border-gray-100 flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="isi" class="text-sm font-bold text-gray-900">
                    @if ($event === 'updated') Isi data sebelum dan sesudah @elseif ($event === 'deleted') Isi data yang dihapus @else Isi data saat dibuat @endif
                </h2>
                <p class="text-xs text-gray-600">
                    @if ($event === 'updated'){{ formatNumber($changedCount) }} dari {{ formatNumber($fields->count()) }} field berubah @else {{ formatNumber($fields->count()) }} field @endif
                </p>
            </header>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-xs font-semibold text-gray-700">
                        <tr>
                            <th scope="col" class="px-4 py-2 text-left w-1/4">Field</th>
                            @if ($showBefore)<th scope="col" class="px-4 py-2 text-left">{{ $event === 'deleted' ? 'Nilai' : 'Sebelum' }}</th>@endif
                            @if ($showAfter)<th scope="col" class="px-4 py-2 text-left">{{ $event === 'created' ? 'Nilai' : 'Sesudah' }}</th>@endif
                            @if ($event === 'updated')<th scope="col" class="px-4 py-2 text-left">Selisih</th>@endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($fields as $f)
                            @if ($event === 'updated' && ! $f['changed'] && $loop->index === $changedCount)
                                <tr>
                                    <td colspan="4" class="px-4 py-2 bg-gray-50">
                                        <button type="button" class="cursor-pointer text-xs font-semibold text-gray-700 hover:text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded"
                                            aria-expanded="false" aria-controls="audit-unchanged"
                                            onclick="const rows=document.querySelectorAll('[data-unchanged]');const open=this.getAttribute('aria-expanded')==='true';rows.forEach(r=>r.classList.toggle('hidden',open));this.setAttribute('aria-expanded',String(!open));this.querySelector('span').textContent=open?'Tampilkan':'Sembunyikan';">
                                            <span>Tampilkan</span> {{ $fields->count() - $changedCount }} field lain yang tidak berubah
                                        </button>
                                    </td>
                                </tr>
                            @endif
                            <tr class="{{ $f['changed'] ? 'bg-amber-50' : '' }} {{ $event === 'updated' && ! $f['changed'] ? 'hidden' : '' }}" @if ($event === 'updated' && ! $f['changed']) data-unchanged @endif>
                                <th scope="row" class="px-4 py-2 text-left align-top font-normal">
                                    <span class="{{ $f['changed'] ? 'font-semibold text-gray-900' : 'text-gray-700' }}">{{ $f['label'] }}</span>
                                    @if ($f['changed'])<span class="ml-1 text-[11px] font-semibold text-amber-900">berubah</span>@endif
                                    <span class="block text-[11px] text-gray-500">{{ $f['key'] }}</span>
                                </th>
                                @if ($showBefore)
                                    @php [$main, $sub] = $value($f['before'], $f['before_ref'], $f['key']); @endphp
                                    <td class="px-4 py-2 align-top break-words tabular-nums {{ $f['changed'] ? 'text-gray-700' : 'text-gray-900' }}">
                                        {{ $main }}@if ($sub)<span class="block text-[11px] text-gray-500 no-underline">id {{ $sub }}</span>@endif
                                    </td>
                                @endif
                                @if ($showAfter)
                                    @php [$main, $sub] = $value($f['after'], $f['after_ref'], $f['key']); @endphp
                                    <td class="px-4 py-2 align-top break-words tabular-nums text-gray-900 {{ $f['changed'] ? 'font-semibold' : '' }}">
                                        {{ $main }}@if ($sub)<span class="block text-[11px] font-normal text-gray-500">id {{ $sub }}</span>@endif
                                    </td>
                                @endif
                                @if ($event === 'updated')
                                    @php $diff = $f['changed'] ? AuditTrail::difference($f['key'], $f['before'], $f['after']) : null; @endphp
                                    <td class="px-4 py-2 align-top tabular-nums whitespace-nowrap {{ $diff ? ($diff['up'] ? 'text-[#14532d] font-semibold' : 'text-red-700 font-semibold') : 'text-gray-500' }}">{{ $diff['text'] ?? ($f['changed'] ? 'berubah' : '') }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @elseif ($event !== 'login')
        <section class="bg-white rounded-2xl border border-gray-200 p-5">
            <p class="text-sm text-gray-700">Catatan ini tidak menyimpan isi data (dicatat sebelum fitur rincian aktif).</p>
        </section>
    @endif

    {{-- Perubahan lain dalam simpan yang sama --}}
    @if ($related->isNotEmpty())
        <section aria-labelledby="terkait" class="bg-white rounded-2xl border border-gray-200 overflow-hidden">
            <header class="px-4 py-3 border-b border-gray-100">
                <h2 id="terkait" class="text-sm font-bold text-gray-900">Perubahan lain dalam simpan yang sama ({{ formatNumber($related->count()) }})</h2>
                <p class="text-xs text-gray-600">Data yang ikut tersimpan pada klik yang sama, mis. barang-barang dalam satu dokumen.</p>
            </header>
            <ul class="divide-y divide-gray-100">
                @foreach ($related as $r)
                    @php
                        $rEvent = Audit::eventOf($r);
                        $rProps = $r->properties ? $r->properties->toArray() : [];
                        $rLabel = $rProps['label'] ?? AuditTrail::recordLabel((array) ($rProps['attributes'] ?? []));
                        $rChanges = $rEvent === 'updated' ? count(array_diff_key((array) ($rProps['attributes'] ?? []), array_flip(AuditTrail::NOISE_FIELDS))) : null;
                    @endphp
                    <li class="px-4 py-2 flex flex-wrap items-center justify-between gap-2 text-sm">
                        <span>
                            <span class="inline-block px-1.5 py-px rounded border text-[11px] font-semibold {{ $actionStyle[$rEvent][1] }}">{{ $rEvent === 'other' || $rEvent === 'login' ? rtrim($r->description, '.') : $actionStyle[$rEvent][0] }}</span>
                            <span class="text-gray-800">{{ AuditTrail::moduleLabel($r->subject_type) }}</span>
                            @if ($rLabel)<b>{{ $rLabel }}</b>@endif
                            <span class="text-xs text-gray-600">#{{ $r->subject_id }}@if ($rChanges) · {{ $rChanges }} field berubah @endif</span>
                        </span>
                        <a href="{{ route('settings.audit-trail.show', $r) }}" class="text-xs font-semibold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">Detail<span class="sr-only"> catatan #{{ $r->id }}</span></a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
@endsection
