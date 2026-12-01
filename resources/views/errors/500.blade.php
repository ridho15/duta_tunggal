@extends('errors.layout')

@php($errorCode = $errorCode ?? \App\Support\ErrorCode::make($status ?? 500))

@section('title', 'Terjadi kesalahan sistem')
@section('error_code', $errorCode)

@section('content')
    <h1>Terjadi kesalahan sistem</h1>
    <p>Data belum tersimpan. Coba lagi; jika masih gagal, kirim kode ini ke admin.</p>
    <div class="code">{{ $errorCode }}</div>
@endsection
