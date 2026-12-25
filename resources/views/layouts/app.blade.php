<!doctype html>
<html lang="id" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ $title ?? 'ERP' }} – Duta Tunggal ERP</title>

    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">

    {{-- Typography: Plus Jakarta Sans --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    {{-- Tailwind & App Styles --}}
    @vite(['resources/css/app.css', 'resources/js/app.js'])

    {{-- Alpine.js Plugins & Core --}}
    <style>[x-cloak] { display: none !important; }</style>
    <script defer src="https://cdn.jsdelivr.net/npm/@alpinejs/collapse@3.14.3/dist/cdn.min.js"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.14.3/dist/cdn.min.js"></script>

    @stack('styles')
    {{-- Escape teks dari server sebelum disisipkan lewat innerHTML (cegah XSS dari nama customer/produk, audit 24 Des 2026) --}}
    <script>window.esc = v => v == null ? '' : String(v).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));</script>
</head>
<body class="bg-[#f6f7f8] text-[#111827] min-h-full font-sans antialiased">
    <div class="min-h-screen flex flex-col">
        {{-- Sidebar Navigasi --}}
        @include('layouts.partials.sidebar')

        {{-- Area Konten Utama --}}
        <div class="xl:pl-60 flex-1 flex flex-col min-w-0">
            {{-- Topbar Header --}}
            @include('layouts.partials.topbar')

            {{-- Main Shell. x-data: scope Alpine untuk tombol halaman yang memakai @click="$dispatch('open-modal-…')" di luar komponen; tanpa scope, klik tidak diproses (temuan UAT: tombol Setujui Penawaran tidak merespons). --}}
            {{-- *:w-full *:min-w-0: isi halaman (sering ber-mx-auto) tidak boleh melebar mengikuti tabel; tabel menggulir di wadahnya sendiri di HP --}}
            <main x-data class="flex-1 w-full max-w-[1180px] mx-auto px-4 sm:px-6 md:px-7 py-6 md:py-8 flex flex-col gap-5 *:w-full *:min-w-0">
                {{-- Flash Notifications --}}
                @include('layouts.partials.flash')
                @include('layouts.partials.data-transfer-bar')

                {{-- Page Content --}}
                @yield('content')
                @stack('audit-trail')
            </main>
        </div>
    </div>

    {{-- Dropdown ber-pencarian untuk <select data-searchable> (baris item / dibuat lewat JS) --}}
    @include('layouts.partials.select-enhancer')

    {{-- Pemformat Mata Uang Rupiah (Pemisah ribuan & Masking) --}}
    @include('layouts.partials.currency-enhancer')

    {{-- Proteksi Double-Submit Global pada Form POST --}}
    <script>
        document.addEventListener('submit', function (e) {
            const form = e.target;
            if (!form || form.tagName !== 'FORM' || e.defaultPrevented) return;
            const method = (form.getAttribute('method') || 'GET').toUpperCase();
            if (method === 'GET' || form.target === '_blank' || form.hasAttribute('data-no-disable')) return;
            if (form.dataset.submitting === '1') {
                e.preventDefault();
                return;
            }
            form.dataset.submitting = '1';
            const btn = e.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
            if (btn) {
                setTimeout(function () {
                    btn.disabled = true;
                    btn.classList.add('opacity-60', 'cursor-wait');
                }, 0);
            }
            setTimeout(function () {
                delete form.dataset.submitting;
                if (btn) {
                    btn.disabled = false;
                    btn.classList.remove('opacity-60', 'cursor-wait');
                }
            }, 8000);
        });
    </script>

    @stack('scripts')
</body>
</html>
