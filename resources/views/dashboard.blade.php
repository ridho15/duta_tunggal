@extends('layouts.app', ['title' => 'Beranda'])

@section('breadcrumbs')
    <div class="flex items-center gap-2 text-sm">
        <span class="text-gray-500">Daya Teknik Medika</span>
        <span class="text-gray-300">/</span>
        <span class="font-bold text-gray-900">Beranda</span>
    </div>
@endsection

@section('content')
    @include('dashboard.home')
@endsection
