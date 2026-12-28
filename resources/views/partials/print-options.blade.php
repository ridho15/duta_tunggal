{{-- Opsi cetak SO & Penawaran: sembunyikan DPP/PPN dan/atau diskon. Form GET supaya kombinasi pilihan jadi satu tautan. --}}
<div class="relative" x-data="{ open: false }" @keydown.escape.window="open = false" @click.outside="open = false">
    <button type="button" @click="open = !open" :aria-expanded="open.toString()" aria-haspopup="true"
            class="inline-flex items-center gap-1.5 px-3.5 py-2 min-h-[40px] text-xs font-semibold text-gray-700 bg-white border border-gray-300 rounded-xl hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#be123c] transition-colors">
        Opsi Cetak
        <svg class="w-3.5 h-3.5 text-gray-500" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.2 7.2a.75.75 0 011.06 0L10 10.94l3.74-3.74a.75.75 0 111.06 1.06l-4.27 4.27a.75.75 0 01-1.06 0L5.2 8.26a.75.75 0 010-1.06z" clip-rule="evenodd"/></svg>
    </button>
    <form x-show="open" x-cloak method="GET" action="{{ $action }}" target="_blank"
          class="absolute right-0 z-20 mt-1 w-64 max-w-[calc(100vw-2rem)] p-3 bg-white border border-gray-200 rounded-xl shadow-lg space-y-2 text-left">
        <label class="flex items-start gap-2 text-sm text-gray-700 cursor-pointer">
            <input type="checkbox" name="inklusif" value="1" class="mt-0.5 rounded border-gray-300 text-[#be123c] focus:ring-[#be123c]">
            <span>Tanpa DPP &amp; PPN<span class="block text-xs text-gray-500">Harga sudah termasuk pajak</span></span>
        </label>
        <label class="flex items-start gap-2 text-sm text-gray-700 cursor-pointer">
            <input type="checkbox" name="tanpa_diskon" value="1" class="mt-0.5 rounded border-gray-300 text-[#be123c] focus:ring-[#be123c]">
            <span>Tanpa kolom diskon<span class="block text-xs text-gray-500">Harga satuan sudah dipotong diskon</span></span>
        </label>
        <button type="submit" @click="open = false"
                class="w-full px-3 py-2 min-h-[40px] text-sm font-semibold text-white bg-[#be123c] hover:bg-[#9f1239] rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-[#be123c] transition-colors">
            Cetak
        </button>
    </form>
</div>
