<div class="bg-white rounded-2xl border border-gray-200 shadow-xs overflow-hidden">
    <div class="border-b border-gray-100 px-6 py-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
        <div>
            <h2 class="text-base font-bold text-gray-900">{{ $heading ?? '' }}</h2>
            @if (!empty($subheading))
                <p class="text-sm text-gray-500 mt-0.5">{{ $subheading }}</p>
            @endif
        </div>
        <div class="flex items-center gap-1.5 text-xs">
            <a href="{{ route('settings.profile') }}" wire:navigate
               class="px-3 py-1.5 rounded-lg transition {{ request()->routeIs('settings.profile') ? 'bg-brand-50 text-brand-800 font-semibold border border-brand-200' : 'text-gray-600 hover:bg-gray-100 border border-transparent' }}">
                Profil
            </a>
            <a href="{{ route('settings.password') }}" wire:navigate
               class="px-3 py-1.5 rounded-lg transition {{ request()->routeIs('settings.password') ? 'bg-brand-50 text-brand-800 font-semibold border border-brand-200' : 'text-gray-600 hover:bg-gray-100 border border-transparent' }}">
                Password
            </a>
            <a href="{{ route('settings.appearance') }}" wire:navigate
               class="px-3 py-1.5 rounded-lg transition {{ request()->routeIs('settings.appearance') ? 'bg-brand-50 text-brand-800 font-semibold border border-brand-200' : 'text-gray-600 hover:bg-gray-100 border border-transparent' }}">
                Tampilan
            </a>
        </div>
    </div>

    <div class="p-6 max-w-xl">
        {{ $slot }}
    </div>
</div>
