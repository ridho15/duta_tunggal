@extends('errors.layout')

@section('title', 'Tidak punya akses')

@section('content')
    <h1>Tidak punya akses</h1>
    @php($accessMessage = isset($exception) ? (string) $exception->getMessage() : '')
    @if (str_starts_with($accessMessage, 'Anda tidak memiliki akses'))
        <p>{{ $accessMessage }}</p>
    @else
        <p>Minta Owner atau Super Admin menambah akses di Pengaturan → Peran &amp; Hak Akses.</p>
    @endif
@endsection
