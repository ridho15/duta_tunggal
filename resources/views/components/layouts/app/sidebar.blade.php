<!DOCTYPE html>
<html lang="id">
    <head>
        @include('partials.head', ['title' => ($title ?? 'Pengaturan Akun') . ' – ' . config('app.name')])
    </head>
    <body class="min-h-screen bg-[#f6f7f8] text-[#111827] font-sans antialiased">
        <div class="min-h-screen flex flex-col lg:flex-row">
            {{-- Sidebar kiri bergaya ERP --}}
            <aside class="w-full lg:w-60 lg:fixed lg:inset-y-0 lg:left-0 z-30 bg-white border-b lg:border-b-0 lg:border-r border-gray-200 flex flex-col">
                <div class="h-[54px] flex items-center justify-between px-4 border-b border-gray-100 shrink-0">
                    <a href="{{ route('dashboard') }}" class="flex items-center gap-2 no-underline">
                        <x-app-logo />
                    </a>
                </div>

                <nav class="flex-1 p-3 flex flex-row lg:flex-col gap-1 overflow-x-auto lg:overflow-visible" aria-label="Menu pengaturan akun">
                    <a href="{{ route('dashboard') }}"
                       class="flex items-center gap-2.5 px-3 py-2 rounded-xl text-sm font-medium text-gray-700 hover:text-gray-900 hover:bg-gray-100/80 whitespace-nowrap transition">
                        <svg class="w-4 h-4 text-gray-500 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                        <span>Kembali ke Beranda</span>
                    </a>

                    <div class="hidden lg:block pt-3 pb-1 px-3 text-[11px] font-semibold uppercase tracking-wider text-gray-400">
                        Pengaturan Akun
                    </div>

                    <a href="{{ route('settings.profile') }}" wire:navigate
                       class="flex items-center gap-2.5 px-3 py-2 rounded-xl text-sm whitespace-nowrap transition {{ request()->routeIs('settings.profile') ? 'bg-brand-50 border border-brand-200 text-brand-900 font-semibold' : 'border border-transparent text-gray-700 hover:text-gray-900 hover:bg-gray-100/80 font-medium' }}">
                        <svg class="w-4 h-4 shrink-0 {{ request()->routeIs('settings.profile') ? 'text-brand-700' : 'text-gray-500' }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 20c1.8-4 14.2-4 16 0"/></svg>
                        <span>Profil</span>
                    </a>

                    <a href="{{ route('settings.password') }}" wire:navigate
                       class="flex items-center gap-2.5 px-3 py-2 rounded-xl text-sm whitespace-nowrap transition {{ request()->routeIs('settings.password') ? 'bg-brand-50 border border-brand-200 text-brand-900 font-semibold' : 'border border-transparent text-gray-700 hover:text-gray-900 hover:bg-gray-100/80 font-medium' }}">
                        <svg class="w-4 h-4 shrink-0 {{ request()->routeIs('settings.password') ? 'text-brand-700' : 'text-gray-500' }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
                        <span>Password</span>
                    </a>

                    <a href="{{ route('settings.appearance') }}" wire:navigate
                       class="flex items-center gap-2.5 px-3 py-2 rounded-xl text-sm whitespace-nowrap transition {{ request()->routeIs('settings.appearance') ? 'bg-brand-50 border border-brand-200 text-brand-900 font-semibold' : 'border border-transparent text-gray-700 hover:text-gray-900 hover:bg-gray-100/80 font-medium' }}">
                        <svg class="w-4 h-4 shrink-0 {{ request()->routeIs('settings.appearance') ? 'text-brand-700' : 'text-gray-500' }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
                        <span>Tampilan</span>
                    </a>
                </nav>

                <div class="hidden lg:block p-3 border-t border-gray-100">
                    <div class="flex items-center gap-2.5 px-2 py-2 mb-2 rounded-xl bg-gray-50">
                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-gray-900 text-white text-xs font-bold">
                            {{ auth()->user()->initials() }}
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="text-xs font-semibold text-gray-900 truncate">{{ auth()->user()->name }}</p>
                            <p class="text-[11px] text-gray-500 truncate">{{ auth()->user()->email }}</p>
                        </div>
                    </div>

                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit"
                                class="w-full flex items-center justify-center gap-2 px-3 py-2 rounded-xl border border-gray-200 bg-white text-xs font-semibold text-gray-700 hover:bg-gray-50 hover:text-gray-900 transition cursor-pointer">
                            <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                            <span>Keluar</span>
                        </button>
                    </form>
                </div>
            </aside>

            {{-- Konten utama --}}
            <div class="flex-1 lg:pl-60 flex flex-col min-w-0">
                <header class="h-[54px] bg-white border-b border-gray-200 px-4 sm:px-6 flex items-center justify-between gap-4">
                    <div class="text-sm text-gray-500 truncate">
                        <a href="{{ route('dashboard') }}" class="hover:text-gray-800 transition">{{ config('app.name') }}</a>
                        <span class="mx-1.5 text-gray-300">/</span>
                        <span class="font-semibold text-gray-900">Pengaturan Akun</span>
                    </div>
                    <form method="POST" action="{{ route('logout') }}" class="lg:hidden">
                        @csrf
                        <button type="submit" class="px-3 py-1.5 rounded-lg border border-gray-200 text-xs font-semibold text-gray-700 hover:bg-gray-50">
                            Keluar
                        </button>
                    </form>
                </header>

                <main class="flex-1 w-full max-w-4xl mx-auto px-4 sm:px-6 py-6 md:py-8">
                    {{ $slot }}
                </main>
            </div>
        </div>

        @fluxScripts
    </body>
</html>
