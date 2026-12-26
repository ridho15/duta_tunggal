<section class="w-full">
    @include('partials.settings-heading')

    <x-settings.layout heading="Ubah Password" subheading="Gunakan password yang kuat dan tidak dipakai di aplikasi lain.">
        <form wire:submit="updatePassword" class="space-y-5">
            <div>
                <label for="current-password" class="block text-sm font-semibold text-gray-700 mb-1.5">Password Saat Ini</label>
                <input
                    id="current-password"
                    wire:model="current_password"
                    type="password"
                    required
                    autocomplete="current-password"
                    class="w-full rounded-xl border border-gray-300 bg-white px-3.5 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-500/20 transition"
                />
                @error('current_password')
                    <p class="mt-1.5 text-xs font-medium text-rose-600">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="new-password" class="block text-sm font-semibold text-gray-700 mb-1.5">Password Baru</label>
                <input
                    id="new-password"
                    wire:model="password"
                    type="password"
                    required
                    autocomplete="new-password"
                    class="w-full rounded-xl border border-gray-300 bg-white px-3.5 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-500/20 transition"
                />
                @error('password')
                    <p class="mt-1.5 text-xs font-medium text-rose-600">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="confirm-password" class="block text-sm font-semibold text-gray-700 mb-1.5">Konfirmasi Password Baru</label>
                <input
                    id="confirm-password"
                    wire:model="password_confirmation"
                    type="password"
                    required
                    autocomplete="new-password"
                    class="w-full rounded-xl border border-gray-300 bg-white px-3.5 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-500/20 transition"
                />
                @error('password_confirmation')
                    <p class="mt-1.5 text-xs font-medium text-rose-600">{{ $message }}</p>
                @enderror
            </div>

            <div class="flex items-center gap-3 pt-2">
                <button
                    type="submit"
                    class="inline-flex items-center justify-center rounded-xl bg-brand-700 hover:bg-brand-800 px-5 py-2.5 text-sm font-semibold text-white shadow-xs focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 transition cursor-pointer disabled:opacity-60"
                    wire:loading.attr="disabled"
                >
                    Simpan Password
                </button>

                <x-action-message class="text-sm font-medium text-emerald-700" on="password-updated">
                    Tersimpan.
                </x-action-message>
            </div>
        </form>
    </x-settings.layout>
</section>
