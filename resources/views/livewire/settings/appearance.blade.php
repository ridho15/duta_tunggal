<section class="w-full">
    @include('partials.settings-heading')

    <x-settings.layout heading="Tampilan" subheading="Pilih preferensi tema tampilan untuk akun Anda.">
        <div
            x-data="{
                mode: ($flux && $flux.appearance) ? $flux.appearance : (localStorage.getItem('flux.appearance') || 'light'),
                choose(val) {
                    this.mode = val;
                    if (window.$flux) { window.$flux.appearance = val; }
                    else if (typeof $flux !== 'undefined') { $flux.appearance = val; }
                    localStorage.setItem('flux.appearance', val);
                }
            }"
            class="inline-flex flex-wrap gap-1.5 rounded-xl bg-gray-100 p-1.5 border border-gray-200"
            role="radiogroup"
            aria-label="Preferensi tema tampilan"
        >
            <button
                type="button"
                @click="choose('light')"
                :aria-checked="mode === 'light'"
                role="radio"
                :class="mode === 'light' ? 'bg-white text-brand-800 border-brand-200 shadow-xs font-semibold' : 'bg-transparent text-gray-600 border-transparent hover:text-gray-900 font-medium'"
                class="inline-flex items-center gap-2 rounded-lg border px-4 py-2 text-sm transition cursor-pointer"
            >
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
                <span>Terang</span>
            </button>
            <button
                type="button"
                @click="choose('dark')"
                :aria-checked="mode === 'dark'"
                role="radio"
                :class="mode === 'dark' ? 'bg-white text-brand-800 border-brand-200 shadow-xs font-semibold' : 'bg-transparent text-gray-600 border-transparent hover:text-gray-900 font-medium'"
                class="inline-flex items-center gap-2 rounded-lg border px-4 py-2 text-sm transition cursor-pointer"
            >
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></svg>
                <span>Gelap</span>
            </button>
            <button
                type="button"
                @click="choose('system')"
                :aria-checked="mode === 'system'"
                role="radio"
                :class="mode === 'system' ? 'bg-white text-brand-800 border-brand-200 shadow-xs font-semibold' : 'bg-transparent text-gray-600 border-transparent hover:text-gray-900 font-medium'"
                class="inline-flex items-center gap-2 rounded-lg border px-4 py-2 text-sm transition cursor-pointer"
            >
                <svg class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="3" width="20" height="14" rx="2"/><path d="M8 21h8m-4-4v4"/></svg>
                <span>Sistem</span>
            </button>
        </div>
    </x-settings.layout>
</section>
