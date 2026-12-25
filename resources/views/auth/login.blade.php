@extends('layouts.auth', ['title' => 'Masuk'])

@section('content')
<div class="space-y-6">
    {{-- Header Logo & Brand --}}
    <div class="text-center space-y-2">
        <div class="inline-flex flex-col items-center gap-1">
            <div class="inline-flex items-center gap-2">
                <span class="text-2xl font-extrabold tracking-tight text-slate-900">Lima<span class="text-slate-500">5C</span></span>
                <span class="text-[10px] font-bold text-[#334155] border border-[#cbd5e1] bg-[#f8fafc] rounded px-1.5 py-0.5 tracking-wider">ERP</span>
            </div>
            <span class="text-xs font-medium text-slate-500">PT Daya Teknik Unggul</span>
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
                    class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-gray-300 focus:outline-none focus:border-[#334155] focus:ring-2 focus:ring-[#334155]/20 transition text-gray-900 bg-white placeholder-gray-400"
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
                    class="w-full px-3.5 py-2.5 text-sm rounded-xl border border-gray-300 focus:outline-none focus:border-[#334155] focus:ring-2 focus:ring-[#334155]/20 transition text-gray-900 bg-white placeholder-gray-400"
                >
            </div>

            {{-- Remember Me --}}
            <div class="flex items-center justify-between pt-1">
                <label class="flex items-center gap-2 cursor-pointer select-none">
                    <input
                        type="checkbox"
                        name="remember"
                        @checked(old('remember', request()->cookie('dt_login_name') !== null))
                        class="w-4 h-4 rounded border-gray-300 text-[#334155] focus:ring-[#334155] focus:ring-offset-0"
                    >
                    <span class="text-sm text-gray-600">Ingat saya</span>
                </label>
            </div>

            {{-- Submit Button --}}
            <div class="pt-2">
                <button
                    type="submit"
                    class="w-full py-3 px-4 rounded-xl bg-[#334155] hover:bg-[#0f172a] text-white font-bold text-sm tracking-wide shadow-sm hover:shadow transition flex items-center justify-center gap-2"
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
        &copy; {{ date('Y') }} PT. Daya Teknik Unggul
    </div>
</div>
@endsection
