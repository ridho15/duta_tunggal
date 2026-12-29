@extends('layouts.app')

@section('title', 'Edit Customer: ' . $customer->name . ' – Duta Tunggal ERP')

@section('content')
<div class="max-w-4xl mx-auto space-y-6">
    {{-- Header & Breadcrumb --}}
    <div class="flex items-center justify-between">
        <div>
            <div class="flex items-center gap-2 text-xs font-semibold text-gray-500 mb-1">
                <a href="{{ route('master.customers.index') }}" class="hover:text-gray-700">Master Customer</a>
                <span class="text-gray-300">/</span>
                <span class="text-gray-500 font-mono">{{ $customer->getDisplayCode() }}</span>
                <span class="text-gray-300">/</span>
                <span class="text-[#15803d] font-bold">Edit</span>
            </div>
            <h1 class="text-xl font-semibold text-gray-900">Edit Data Customer</h1>
            <x-ui.created-at variant="line" class="mt-0.5" :model="$customer" />
        </div>
        <div class="flex items-center gap-2">
            <a
                href="{{ route('master.customers.show', $customer) }}"
                class="inline-flex items-center gap-2 px-3.5 py-2 text-sm font-semibold text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition"
            >
                Lihat Profil
            </a>
            <a
                href="{{ route('master.customers.index') }}"
                class="inline-flex items-center gap-2 px-3.5 py-2 text-sm font-semibold text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition"
            >
                Kembali
            </a>
        </div>
    </div>

    {{-- Alert Errors --}}
    @if ($errors->any())
        <div class="p-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-sm shadow-sm space-y-1">
            <div class="flex items-center gap-2 font-bold">
                <svg class="w-5 h-5 text-rose-600 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                <span>Periksa isian berikut:</span>
            </div>
            <ul class="list-disc list-inside text-xs pl-6 space-y-0.5">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('master.customers.update', $customer) }}" class="space-y-6">
        @csrf
        @method('PUT')

        {{-- Seksi 1: Identitas & Legalitas --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-5">
            <div class="border-b border-gray-100 pb-3 flex items-center justify-between">
                <div>
                    <h2 class="text-base font-bold text-gray-900">1. Identitas</h2>
                </div>
                <div class="flex flex-wrap items-center justify-end gap-x-4 gap-y-2">
                    <label class="flex items-center gap-2 text-sm font-medium text-gray-700 cursor-pointer">
                        <input type="checkbox" name="isSpecial" value="1" {{ old('isSpecial', $customer->isSpecial) ? 'checked' : '' }} class="w-4 h-4 text-amber-600 rounded border-gray-300 focus:ring-amber-500">
                        <span class="font-bold text-amber-800">Customer Spesial</span>
                    </label>
                    <label class="flex items-center gap-2 text-sm font-medium text-gray-700 cursor-pointer" title="Mendapat Diskon Tipe 2 sesuai kategori produk">
                        <input type="checkbox" name="is_tipe_2" value="1" onchange="if (this.checked) this.form.elements['is_tipe_3'].checked = false" {{ old('is_tipe_2', $customer->is_tipe_2) ? 'checked' : '' }} class="w-4 h-4 text-emerald-700 rounded border-gray-300 focus:ring-emerald-600">
                        <span class="font-bold text-emerald-800">Tipe 2 (harga khusus)</span>
                    </label>
                    <label class="flex items-center gap-2 text-sm font-medium text-gray-700 cursor-pointer" title="Mendapat Diskon Tipe 3 sesuai kategori produk">
                        <input type="checkbox" name="is_tipe_3" value="1" onchange="if (this.checked) this.form.elements['is_tipe_2'].checked = false" {{ old('is_tipe_3', $customer->is_tipe_3) ? 'checked' : '' }} class="w-4 h-4 text-emerald-700 rounded border-gray-300 focus:ring-emerald-600">
                        <span class="font-bold text-emerald-800">Tipe 3 (harga khusus)</span>
                    </label>
                    @error('is_tipe_3')
                        <p class="basis-full text-right text-xs text-rose-600">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                {{-- Kode Customer --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Kode Customer <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="text"
                        name="code"
                        id="customer_code"
                        value="{{ old('code', $customer->code) }}"
                        required
                        class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d] font-mono uppercase bg-gray-50/50"
                    >
                </div>

                {{-- Cabang --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Cabang Pendaftaran
                    </label>
                    <x-searchable-select name="cabang_id" :options="collect($cabangs)->map(fn ($cb) => ['id' => $cb->id, 'label' => '(' . $cb->kode . ') ' . $cb->nama])->values()" :value="old('cabang_id', $customer->cabang_id)" placeholder="Semua cabang" />
                </div>

                {{-- Nama Customer --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Nama Customer (PIC / Kontak Utama) <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="text"
                        name="name"
                        id="customer_name"
                        value="{{ old('name', $customer->name) }}"
                        required
                        placeholder="Bpk. Hendra Gunawan"
                        class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]"
                    >
                </div>

                {{-- Nama Perusahaan --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Nama Perusahaan / Instansi <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="text"
                        name="perusahaan"
                        id="customer_perusahaan"
                        value="{{ old('perusahaan', $customer->perusahaan) }}"
                        required
                        placeholder="PT Daya Teknik Medika"
                        class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]"
                    >
                </div>

                {{-- NIK / NPWP --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        NIK / NPWP <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="text"
                        name="nik_npwp"
                        id="customer_nik"
                        value="{{ old('nik_npwp', $customer->nik_npwp) }}"
                        required
                        placeholder="16 digit"
                        class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d] font-mono"
                    >
                </div>

                {{-- Tipe Legalitas Customer --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Tipe Customer <span class="text-rose-500">*</span>
                    </label>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="flex items-center justify-center p-2.5 text-xs font-medium border rounded-lg cursor-pointer transition bg-white border-gray-200 text-gray-700 hover:bg-gray-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-offset-1 has-[:focus-visible]:ring-purple-400 has-[:checked]:bg-purple-50 has-[:checked]:border-purple-400 has-[:checked]:text-purple-700 has-[:checked]:font-bold">
                            <input type="radio" name="tipe" value="PKP" {{ old('tipe', $customer->tipe) === 'PKP' ? 'checked' : '' }} class="sr-only">
                            <span>PKP (Perusahaan / Kena Pajak)</span>
                        </label>
                        <label class="flex items-center justify-center p-2.5 text-xs font-medium border rounded-lg cursor-pointer transition bg-white border-gray-200 text-gray-700 hover:bg-gray-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-offset-1 has-[:focus-visible]:ring-purple-400 has-[:checked]:bg-purple-50 has-[:checked]:border-purple-400 has-[:checked]:text-purple-700 has-[:checked]:font-bold">
                            <input type="radio" name="tipe" value="PRI" {{ old('tipe', $customer->tipe) === 'PRI' ? 'checked' : '' }} class="sr-only">
                            <span>PRI (Pribadi / Perorangan)</span>
                        </label>
                    </div>
                </div>
            </div>
        </div>

        {{-- Seksi 2: Kontak & Alamat --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-5">
            <div class="border-b border-gray-100 pb-3">
                <h2 class="text-base font-bold text-gray-900">2. Alamat &amp; Kontak</h2>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                {{-- Alamat --}}
                <div class="md:col-span-2">
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Alamat Lengkap <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="text"
                        name="address"
                        value="{{ old('address', $customer->address) }}"
                        required
                        class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]"
                    >
                </div>

                {{-- Handphone --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Nomor Handphone (WhatsApp) <span class="text-rose-500">*</span>
                    </label>
                    <input
                        type="text"
                        name="phone"
                        id="customer_phone"
                        value="{{ old('phone', $customer->phone) }}"
                        required
                        class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d] font-mono"
                    >
                </div>

                {{-- Telepon Kantor --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Telepon Kantor <span class="text-xs text-gray-400 font-normal">(Opsional)</span>
                    </label>
                    <input
                        type="text"
                        name="telephone"
                        value="{{ old('telephone', $customer->telephone) }}"
                        class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d] font-mono"
                    >
                </div>

                {{-- Email --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Alamat Email <span class="text-xs text-gray-400 font-normal">(Opsional)</span>
                    </label>
                    <input
                        type="email"
                        name="email"
                        value="{{ old('email', $customer->email) }}"
                        class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]"
                    >
                </div>

                {{-- Fax --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Nomor Fax <span class="text-xs text-gray-400 font-normal">(Opsional)</span>
                    </label>
                    <input
                        type="text"
                        name="fax"
                        value="{{ old('fax', $customer->fax) }}"
                        class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d] font-mono"
                    >
                </div>
            </div>
        </div>

        {{-- Seksi 3: Syarat Pembayaran & Plafon Kredit --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-5">
            <div class="border-b border-gray-100 pb-3">
                <h2 class="text-base font-bold text-gray-900">3. Pembayaran &amp; Kredit</h2>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                {{-- Tipe Pembayaran --}}
                <div class="md:col-span-3">
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Tipe Pembayaran <span class="text-rose-500">*</span>
                    </label>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        @foreach (['Bebas', 'COD (Bayar Lunas)', 'Kredit'] as $tb)
                            <label class="flex items-center justify-center p-2.5 text-xs font-medium border rounded-lg cursor-pointer transition bg-white border-gray-200 text-gray-700 hover:bg-gray-50 has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-offset-1 has-[:focus-visible]:ring-[#15803d] has-[:checked]:bg-emerald-50 has-[:checked]:border-[#15803d] has-[:checked]:text-[#15803d] has-[:checked]:font-bold">
                                <input type="radio" name="tipe_pembayaran" value="{{ $tb }}" {{ old('tipe_pembayaran', $customer->tipe_pembayaran) === $tb ? 'checked' : '' }} class="sr-only">
                                <span>{{ $tb }}</span>
                            </label>
                        @endforeach
                    </div>
                </div>

                {{-- Tempo Kredit --}}
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Tempo Kredit (Hari) <span class="text-rose-500">*</span>
                    </label>
                    <div class="relative">
                        <input
                            type="number"
                            name="tempo_kredit"
                            value="{{ old('tempo_kredit', $customer->tempo_kredit) }}"
                            required
                            min="1"
                            class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]"
                        >
                        <span class="absolute right-3 top-2.5 text-xs text-gray-400">Hari</span>
                    </div>
                </div>

                {{-- Kredit Limit --}}
                <div class="md:col-span-2">
                    <label class="block text-xs font-semibold text-gray-700 mb-1">
                        Plafon Kredit Limit (Rp) <span class="text-rose-500">*</span>
                    </label>
                    <div class="relative">
                        <span class="absolute left-3 top-2.5 text-xs font-bold text-gray-400 pointer-events-none">Rp</span>
                        <input
                            type="text"
                            id="display_kredit_limit"
                            value="{{ old('kredit_limit', $customer->kredit_limit) > 0 ? number_format(old('kredit_limit', $customer->kredit_limit), 0, ',', '.') : '' }}"
                            oninput="handleKreditLimitInput(this.value)"
                            required
                            placeholder="0"
                            class="w-full pl-9 pr-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d] font-bold text-gray-900 font-mono"
                        >
                        <input
                            type="hidden"
                            name="kredit_limit"
                            id="kredit_limit"
                            value="{{ old('kredit_limit', $customer->kredit_limit) }}"
                        >
                    </div>
                </div>
            </div>
        </div>

        {{-- Seksi 4: Catatan --}}
        <div class="bg-white rounded-xl border border-gray-200 p-6 shadow-sm space-y-3">
            <h2 class="text-base font-bold text-gray-900">4. Keterangan</h2>
            <textarea
                name="keterangan"
                rows="2"
                class="w-full px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-[#15803d] focus:border-[#15803d]"
            >{{ old('keterangan', $customer->keterangan) }}</textarea>
        </div>

        {{-- Tombol Aksi --}}
        <div class="flex items-center justify-end gap-3 pt-4">
            <a
                href="{{ route('master.customers.index') }}"
                class="px-5 py-2.5 text-sm font-semibold text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50 transition"
            >
                Batal
            </a>
            <button
                type="submit"
                class="px-6 py-2.5 text-sm font-semibold text-white bg-[#15803d] hover:bg-[#166534] rounded-lg shadow-sm transition active:scale-[0.98]"
            >
                Simpan Perubahan
            </button>
        </div>
    </form>
</div>

<script>
    function handleKreditLimitInput(rawVal) {
        const clean = String(rawVal).replace(/\D/g, '');
        const num = clean ? parseFloat(clean) : 0;
        document.getElementById('kredit_limit').value = num;
        document.getElementById('display_kredit_limit').value = num > 0 ? Number(num).toLocaleString('id-ID') : '';
    }
</script>
@endsection
