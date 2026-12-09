@extends('layouts.app')

@section('title', 'Jam Kerja Sistem · Duta Tunggal ERP')

@section('content')
<div class="space-y-5 max-w-4xl mx-auto">
    <div>
        <h1 class="text-xl font-semibold text-gray-900">Jam Kerja Sistem</h1>
        <p class="mt-1 text-sm text-gray-700">Di luar jam kerja, user tidak bisa membuka sistem dan langsung dikeluarkan. Hari libur tertutup penuh. Owner dan Super Admin tidak dibatasi.</p>
    </div>

    <form method="POST" action="{{ route('settings.work-hours.update') }}" class="space-y-4">
        @csrf
        @method('PUT')

        <section class="bg-white rounded-2xl border border-gray-200 p-4 space-y-4" aria-labelledby="jk-global">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <h2 id="jk-global" class="text-base font-semibold text-gray-900">Jadwal umum (semua peran)</h2>
                <label class="inline-flex items-center gap-2 cursor-pointer min-h-11">
                    <input type="checkbox" name="enabled" value="1" @checked(old('enabled', $enabled))
                        class="w-5 h-5 rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]/40">
                    <span class="text-sm font-bold text-gray-900">Aktifkan jam kerja</span>
                </label>
            </div>
            @unless ($enabled)
                <p class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="status">Pembatasan sedang <b>nonaktif</b>: sistem bisa dibuka kapan saja.</p>
            @endunless
            @include('pengaturan.jam-kerja._days', ['days' => $days])
        </section>

        <div class="flex justify-end">
            <button type="submit" class="cursor-pointer min-h-11 inline-flex items-center justify-center px-5 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">
                Simpan jam kerja
            </button>
        </div>
    </form>

    <section class="bg-white rounded-2xl border border-gray-200 p-4" aria-labelledby="jk-roles">
        <h2 id="jk-roles" class="text-base font-semibold text-gray-900">Jadwal khusus &amp; lembur per peran</h2>
        <p class="mt-1 text-sm text-gray-700">Peran tanpa jadwal khusus mengikuti jadwal umum. Atur jadwal khusus dan lembur di halaman peran.</p>
        <ul class="mt-3 divide-y divide-gray-100">
            @foreach ($roles as $r)
                @php
                    $rc = $roleCfg[$r->id] ?? null;
                    $isSuper = in_array($r->name, $superRoles, true);
                    $lembur = $rc && $rc['overtime_date'] === $today ? $rc['overtime_until'] : null;
                @endphp
                <li class="py-2 flex flex-wrap items-center justify-between gap-2">
                    <div class="text-sm">
                        <span class="font-semibold text-gray-900">{{ $r->name }}</span>
                        <span class="text-gray-600">·
                            @if ($isSuper) tidak dibatasi
                            @elseif ($rc && $rc['use_custom']) jadwal khusus
                            @else ikut jadwal umum
                            @endif
                        </span>
                        @if ($lembur)
                            <span class="ml-1 inline-block rounded-md bg-amber-100 px-1.5 py-0.5 text-xs font-bold text-amber-900">Lembur hari ini s/d {{ $lembur }}</span>
                        @endif
                    </div>
                    @unless ($isSuper)
                        <a href="{{ route('settings.roles.edit', $r) }}#jam-kerja" class="min-h-11 inline-flex items-center text-sm font-semibold text-[#15803d] underline underline-offset-2 hover:text-[#14532d]">Atur jadwal / lembur</a>
                    @endunless
                </li>
            @endforeach
        </ul>
    </section>
</div>
@endsection
