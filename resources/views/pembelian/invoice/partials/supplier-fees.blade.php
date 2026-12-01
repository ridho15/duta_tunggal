{{-- Landed cost v2 Step 1: biaya dari supplier barang per baris (other_fee JSON + masuk_hpp). Induk x-data: fees, addFee(), removeFee(). --}}
<div class="md:col-span-2 lg:col-span-4 rounded-xl border border-gray-200 p-3 space-y-2">
    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-2">
        <div>
            <p class="text-xs font-semibold text-gray-700">Biaya dari supplier ini (ongkos kirim, handling, sea freight)</p>
            <p class="text-[11px] text-gray-600">Ikut hutang supplier di invoice ini, nominal dalam mata uang invoice. Centang "Masuk HPP" agar biaya diserap ke HPP barang invoice; tanpa centang dicatat sebagai beban.</p>
        </div>
        <button type="button" @click="addFee()" class="cursor-pointer shrink-0 min-h-9 px-3 py-1.5 rounded-lg border border-gray-300 bg-white text-xs font-bold text-gray-800 hover:bg-gray-50 active:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Tambah biaya</button>
    </div>
    <input type="hidden" name="other_fee" value="0">
    <p x-show="fees.length === 0" class="text-[11px] text-gray-600">Tidak ada biaya dari supplier pada invoice ini.</p>
    <template x-for="(fee, i) in fees" :key="fee.key">
        <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 sm:items-center">
            <label class="sm:col-span-5">
                <span class="sr-only" x-text="`Keterangan biaya ${i + 1}`"></span>
                <input type="text" :name="`fees[${i}][name]`" x-model="fee.name" maxlength="100" placeholder="Keterangan, mis. Handling"
                       class="w-full px-3 py-2 border border-gray-200 rounded-lg text-xs focus:outline-none focus:ring-2 focus:ring-[#15803d] focus:border-transparent">
            </label>
            <label class="sm:col-span-3">
                <span class="sr-only" x-text="`Nominal biaya ${i + 1}`"></span>
                <input type="number" min="0" step="0.01" :name="`fees[${i}][amount]`" x-model.number="fee.amount" placeholder="0"
                       class="w-full px-3 py-2 border border-gray-200 rounded-lg text-xs text-right font-mono focus:outline-none focus:ring-2 focus:ring-[#15803d] focus:border-transparent">
            </label>
            <label class="sm:col-span-3 inline-flex items-center gap-2 text-xs font-semibold text-gray-700 cursor-pointer min-h-10">
                <input type="checkbox" x-model="fee.masuk_hpp" class="rounded border-gray-300 text-[#15803d] focus:ring-[#15803d]">
                Masuk HPP
            </label>
            <input type="hidden" :name="`fees[${i}][masuk_hpp]`" :value="fee.masuk_hpp ? 1 : 0">
            <button type="button" @click="removeFee(i)" :aria-label="`Hapus biaya ${i + 1}`"
                    class="sm:col-span-1 cursor-pointer min-h-10 px-2 rounded-lg text-xs font-bold text-red-700 hover:bg-red-50 active:bg-red-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-300">Hapus</button>
        </div>
    </template>
    @foreach ($errors->get('fees.*') as $messages)
        <p class="text-xs text-red-600">{{ $messages[0] }}</p>
    @endforeach
</div>
