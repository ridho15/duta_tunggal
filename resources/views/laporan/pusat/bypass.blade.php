@extends('layouts.app')

@section('title', 'Laporan Bypass · Duta Tunggal ERP')

@php
    use App\Services\Reports\Center\OverrideReport as OR_;
    $rp = fn ($v) => 'Rp ' . number_format(round((float) $v), 0, ',', '.');
    $field = 'mt-1 w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $seesBranches = in_array('all', (array) (auth()->user()->manage_type ?? []), true) || \App\Support\Access::isSuper(auth()->user());
@endphp

@section('content')
<div class="space-y-5 max-w-6xl">
    @include('laporan.pusat._owner-head', [
        'excelRoute' => 'laporan.bypass.excel',
        'title' => 'Laporan Bypass / Pengecualian',
        'question' => 'Setiap kali aturan persetujuan dilewati: siapa, kapan, di dokumen apa, dan alasannya.',
    ])

    <form method="GET" class="bg-white rounded-2xl border border-gray-200 p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end" aria-label="Filter laporan">
        <label class="text-xs font-semibold text-gray-700">Dari
            <input type="date" name="dari" value="{{ $filters['from'] }}" class="{{ $field }}">
        </label>
        <label class="text-xs font-semibold text-gray-700">Sampai
            <input type="date" name="sampai" value="{{ $filters['to'] }}" class="{{ $field }}">
        </label>
        <label class="text-xs font-semibold text-gray-700">User
            <select name="user_id" class="cursor-pointer {{ $field }}">
                <option value="">Semua user</option>
                @foreach ($users as $u)
                    <option value="{{ $u->id }}" @selected((string) $filters['user_id'] === (string) $u->id)>{{ $u->name }}</option>
                @endforeach
            </select>
        </label>
        <label class="text-xs font-semibold text-gray-700">Jenis
            <select name="jenis" class="cursor-pointer {{ $field }}">
                <option value="">Semua jenis</option>
                @foreach (OR_::KINDS as $key => $label)
                    <option value="{{ $key }}" @selected($filters['jenis'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        @if ($seesBranches)
            <label class="text-xs font-semibold text-gray-700">Cabang
                <select name="cabang_id" class="cursor-pointer {{ $field }}">
                    @if ($allBranches)<option value="">Semua cabang</option>@endif
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}" @selected((string) $filters['cabang_id'] === (string) $b->id)>{{ $b->nama }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <button type="submit" class="cursor-pointer min-h-11 px-4 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Tampilkan</button>
    </form>

    @if ($errors->any())
        <p class="bg-red-50 border border-red-200 text-red-800 rounded-2xl p-4 text-sm" role="alert">{{ $errors->first() }}</p>
    @endif

    <section class="bg-white rounded-2xl border border-gray-200 overflow-hidden" aria-labelledby="daftar">
        <h2 id="daftar" class="px-4 py-3 border-b border-gray-100 text-sm font-bold text-gray-900">
            {{ $rows->total() }} pengecualian, {{ \Illuminate\Support\Carbon::parse($filters['from'])->translatedFormat('j M Y') }} s.d. {{ \Illuminate\Support\Carbon::parse($filters['to'])->translatedFormat('j M Y') }}
        </h2>
        @if ($rows->isEmpty())
            <p class="p-6 text-sm text-gray-700">Tidak ada bypass pada periode dan filter ini. Ubah tanggal atau pilih "Semua" untuk melihat lebih banyak.</p>
        @else
            {{-- HP: satu kartu per bypass; layar lebar: tabel --}}
            <ul class="sm:hidden divide-y divide-gray-100">
                @foreach ($rows as $r)
                    @php $url = OR_::docUrl($r); $doc = OR_::docLabel($r->document_type) . ' ' . ($r->document_number ?? '#' . $r->document_id); @endphp
                    <li class="px-4 py-3 text-sm space-y-1">
                        <div class="flex justify-between gap-3">
                            <span class="font-semibold text-gray-900">{{ $r->user_name }}</span>
                            <span class="tabular-nums text-gray-700 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($r->created_at)->translatedFormat('j M Y, H:i') }}</span>
                        </div>
                        <div class="text-gray-800">{{ OR_::kindLabel($r->kind) }}</div>
                        <div class="flex justify-between gap-3">
                            @if ($url)
                                <a href="{{ $url }}" class="font-semibold text-[#15803d] hover:underline underline-offset-2">{{ $doc }}</a>
                            @else
                                <span class="font-semibold text-gray-900">{{ $doc }}</span>
                            @endif
                            <span class="tabular-nums text-gray-900 whitespace-nowrap">{{ $r->amount !== null ? $rp($r->amount) : '-' }}</span>
                        </div>
                        @if ($r->customer_name)<div class="text-xs text-gray-600">{{ $r->customer_name }}</div>@endif
                        <p class="text-gray-800 break-words">Alasan: {{ $r->reason }}</p>
                    </li>
                @endforeach
            </ul>
            <div class="hidden sm:block overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-xs font-semibold text-gray-700">
                        <tr>
                            <th scope="col" class="px-4 py-2 text-left whitespace-nowrap">Tanggal &amp; jam</th>
                            <th scope="col" class="px-4 py-2 text-left">User</th>
                            <th scope="col" class="px-4 py-2 text-left">Jenis</th>
                            <th scope="col" class="px-4 py-2 text-left">Dokumen</th>
                            <th scope="col" class="px-4 py-2 text-right">Nilai</th>
                            <th scope="col" class="px-4 py-2 text-left min-w-64">Alasan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 align-top">
                        @foreach ($rows as $r)
                            @php $url = OR_::docUrl($r); $doc = OR_::docLabel($r->document_type) . ' ' . ($r->document_number ?? '#' . $r->document_id); @endphp
                            <tr>
                                <td class="px-4 py-2.5 whitespace-nowrap tabular-nums text-gray-800">{{ \Illuminate\Support\Carbon::parse($r->created_at)->translatedFormat('j M Y, H:i') }}</td>
                                <td class="px-4 py-2.5 font-semibold text-gray-900">{{ $r->user_name }}</td>
                                <td class="px-4 py-2.5 text-gray-800">{{ OR_::kindLabel($r->kind) }}</td>
                                <td class="px-4 py-2.5 whitespace-nowrap">
                                    @if ($url)
                                        <a href="{{ $url }}" class="font-semibold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">{{ $doc }}</a>
                                    @else
                                        <span class="font-semibold text-gray-900">{{ $doc }}</span>
                                    @endif
                                    @if ($r->customer_name)<span class="block text-xs text-gray-600">{{ $r->customer_name }}</span>@endif
                                </td>
                                <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap text-gray-900">{{ $r->amount !== null ? $rp($r->amount) : '-' }}</td>
                                <td class="px-4 py-2.5 text-gray-800 break-words">{{ $r->reason }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($rows->hasPages())
                <div class="px-4 py-3 border-t border-gray-100">{{ $rows->links() }}</div>
            @endif
        @endif
    </section>
</div>
@endsection
