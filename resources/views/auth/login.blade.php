@extends('layouts.auth', ['title' => 'Masuk'])

@section('content')
<div class="space-y-6">
    {{-- Header Logo & Brand --}}
    <div class="text-center space-y-2">
        <div class="inline-flex items-center gap-2">
            <img src="{{ asset('logo_starmed.png') }}" alt="Starmed" class="h-9 w-auto object-contain">
            <span class="text-[10px] font-bold text-[#0f766e] border border-[#5eead4] bg-[#f0fdfa] rounded px-1.5 py-0.5 tracking-wider">ERP</span>
        </div>
    </div>

    {{-- Form Card --}}
    <div class="bg-white border border-gray-200 rounded-2xl p-7 shadow-sm">
        <div class="mb-6">
            <h1 class="text-xl font-semibold text-gray-900">Masuk</h1>
        </div>

        {{-- Status Notification --}}
        @if (session('status'))
            <div class="mb-5 p-3.5 rounded-xl bg-blue-50 border border-blue-200 text-blue-800 text-sm flex items-center gap-2">
                <svg class="w-5 h-5 flex-shrink-0 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <circle cx="12" cy="12" r="9" stroke-width="1.8"></circle>
                    <path d="M12 8v4M12 16h.01" stroke-width="2" stroke-linecap="round"></path>
                </svg>
                <span>{{ session('status') }}</span>
            </div>
        @endif

        {{-- Error Validation Alert --}}
        @if ($errors->any())
            <div class="mb-5 p-3.5 rounded-xl bg-red-50 border border-red-200 text-red-800 text-sm flex items-start gap-2">
                <svg class="w-5 h-5 flex-shrink-0 text-red-600 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <circle cx="12" cy="12" r="9" stroke-width="1.8"></circle>
                    <path d="M12 8v4M12 16h.01" stroke-width="2" stroke-linecap="round"></path>
                </svg>
                <div class="flex-1">
                    <ul class="list-disc list-inside space-y-0.5">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endif

        <form action="{{ route('login') }}" method="POST" class="space-y-4">
            @csrf

            {{-- Input Email / Username --}}
            <div class="space-y-1.5">
                <label for="login" class="block text-xs font-bold text-gray-700">Email atau Username</label>
                <input
                    type="text"
                    id="login"
                    name="login"
                    value="{{ old('login', request()->cookie('dt_login_name')) }}"
                    required
                    @if (! request()->cookie('dt_login_name')) autofocus @endif
                    class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-gray-300 focus:outline-none focus:border-[#0f766e] focus:ring-2 focus:ring-[#0f766e]/20 transition text-gray-900 bg-white placeholder-gray-400"
                >
            </div>

            {{-- Input Password --}}
            <div class="space-y-1.5">
                <label for="password" class="block text-xs font-bold text-gray-700">Password</label>
                <input
                    type="password"
                    id="password"
                    name="password"
                    @if (request()->cookie('dt_login_name')) autofocus @endif
                    required
                    placeholder="••••••••"
                    class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-gray-300 focus:outline-none focus:border-[#0f766e] focus:ring-2 focus:ring-[#0f766e]/20 transition text-gray-900 bg-white placeholder-gray-400"
                >
            </div>

            {{-- Remember Me --}}
            <div class="flex items-center justify-between pt-1">
                <label class="flex items-center gap-2 cursor-pointer select-none">
                    <input
                        type="checkbox"
                        name="remember"
                        @checked(old('remember', request()->cookie('dt_login_name') !== null))
                        class="w-4 h-4 rounded border-gray-300 text-[#0f766e] focus:ring-[#0f766e] focus:ring-offset-0"
                    >
                    <span class="text-sm text-gray-600">Ingat saya</span>
                </label>
            </div>

            {{-- Submit Button --}}
            <div class="pt-2">
                <button
                    type="submit"
                    class="w-full py-3 px-4 rounded-xl bg-[#0f766e] hover:bg-[#134e4a] text-white font-bold text-sm tracking-wide shadow-sm hover:shadow transition flex items-center justify-center gap-2"
                >
                    <span>Masuk</span>
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M5 12h14M12 5l7 7-7 7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                </button>
            </div>
        </form>
    </div>

    {{-- Footer Info --}}
    <div class="text-center text-xs text-gray-400">
        &copy; {{ date('Y') }} PT. Starmed Tunggal Indonesia
    </div>
</div>
@endsection
