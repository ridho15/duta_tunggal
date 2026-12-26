<section class="w-full">
    @include('partials.settings-heading')

    <x-settings.layout heading="Informasi Profil" subheading="Perbarui nama dan alamat email akun Anda.">
        <form wire:submit="updateProfileInformation" class="space-y-5">
            <div>
                <label for="profile-name" class="block text-sm font-semibold text-gray-700 mb-1.5">Nama Lengkap</label>
                <input
                    id="profile-name"
                    wire:model="name"
                    type="text"
                    required
                    autofocus
                    autocomplete="name"
                    class="w-full rounded-xl border border-gray-300 bg-white px-3.5 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-500/20 transition"
                />
                @error('name')
                    <p class="mt-1.5 text-xs font-medium text-rose-600">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="profile-email" class="block text-sm font-semibold text-gray-700 mb-1.5">Alamat Email</label>
                <input
                    id="profile-email"
                    wire:model="email"
                    type="email"
                    required
                    autocomplete="email"
                    class="w-full rounded-xl border border-gray-300 bg-white px-3.5 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:border-brand-600 focus:outline-none focus:ring-2 focus:ring-brand-500/20 transition"
                />
                @error('email')
                    <p class="mt-1.5 text-xs font-medium text-rose-600">{{ $message }}</p>
                @enderror

                @if (auth()->user() instanceof \Illuminate\Contracts\Auth\MustVerifyEmail && ! auth()->user()->hasVerifiedEmail())
                    <div class="mt-3 rounded-xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-800">
                        <span>Alamat email Anda belum diverifikasi.</span>
                        <button type="button" wire:click.prevent="resendVerificationNotification" class="ml-1 font-semibold underline hover:text-amber-950 cursor-pointer">
                            Kirim ulang tautan verifikasi
                        </button>

                        @if (session('status') === 'verification-link-sent')
                            <p class="mt-1.5 font-semibold text-emerald-700">
                                Tautan verifikasi baru telah dikirim ke alamat email Anda.
                            </p>
                        @endif
                    </div>
                @endif
            </div>

            <div class="flex items-center gap-3 pt-2">
                <button
                    type="submit"
                    class="inline-flex items-center justify-center rounded-xl bg-brand-700 hover:bg-brand-800 px-5 py-2.5 text-sm font-semibold text-white shadow-xs focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 focus-visible:ring-offset-2 transition cursor-pointer disabled:opacity-60"
                    wire:loading.attr="disabled"
                >
                    Simpan Perubahan
                </button>

                <x-action-message class="text-sm font-medium text-emerald-700" on="profile-updated">
                    Tersimpan.
                </x-action-message>
            </div>
        </form>
    </x-settings.layout>
</section>
