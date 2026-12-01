@extends('layouts.app')

@section('title', 'Catat Hasil Produksi – Duta Tunggal ERP')

@section('content')
<div class="space-y-6 max-w-5xl mx-auto">
    {{-- Header --}}
    <div class="flex items-center justify-between">
        <div>
            <div class="flex items-center gap-2 text-xs font-semibold text-gray-500 mb-1">
                <a href="{{ route('manufaktur.production.index') }}" class="hover:text-gray-700">Hasil Produksi</a>
                <span class="text-gray-300">/</span>
                <span class="text-[#15803d] font-bold">Catat Baru</span>
            </div>
            <h1 class="text-xl font-semibold text-gray-900">Catat Hasil Produksi</h1>
        </div>
        <a
            href="{{ route('manufaktur.production.index') }}"
            class="px-4 py-2 border border-gray-200 hover:bg-gray-50 text-gray-700 text-xs font-semibold rounded-xl transition"
        >
            Kembali
        </a>
    </div>

    {{-- Error validation alerts --}}
    @if ($errors->any())
        <div class="p-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-xs space-y-1">
            <div class="font-bold flex items-center gap-1.5 text-sm">
                <svg class="w-4 h-4 text-rose-600 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                Periksa isian berikut:
            </div>
            <ul class="list-disc pl-5 space-y-0.5 text-rose-700">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @php
        $spkOptions = $availableSpk->map(fn($spk) => [
            'id' => $spk->id,
            'label' => $spk->mo_number . ' · ' . ($spk->productionPlan?->product?->name ?? 'Produk'),
            'subtext' => 'Target: ' . number_format((float)($spk->productionPlan?->quantity ?? 0), 2) . ' ' . ($spk->productionPlan?->product?->uom?->name ?? 'Pcs') . ' • Gudang: ' . ($spk->productionPlan?->warehouse?->name ?? 'Gudang Utama'),
            'badge' => strtoupper($spk->status),
        ])->values()->all();

        $availableSpkMap = $availableSpk->keyBy('id')->map(function($spk) {
            $plan = $spk->productionPlan;
            $prod = $plan?->product;
            return [
                'id' => $spk->id,
                'product_name' => $prod?->name ?? '-',
                'product_sku' => $prod?->sku ?? '-',
                'product_uom' => $prod?->uom?->name ?? 'Pcs',
                'planned_qty' => (float) ($plan?->quantity ?? 0),
                'warehouse_name' => $plan?->warehouse?->name ?? 'Gudang Utama',
            ];
        })->all();
    @endphp

    <form method="POST" action="{{ route('manufaktur.production.store') }}" id="productionForm" class="space-y-6">
        @csrf

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            {{-- Left Column: Main Form Inputs --}}
            <div class="lg:col-span-2 space-y-6">
                {{-- Document Identity Card --}}
                <div class="bg-white p-6 rounded-2xl border border-gray-100 shadow-sm space-y-4">
                    <h3 class="text-sm font-bold text-gray-900 border-b border-gray-100 pb-2">
                        1. Identitas Dokumen & Referensi SPK
                    </h3>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 mb-1">
                                Nomor Bukti Produksi <span class="text-rose-500">*</span>
                            </label>
                            <input
                                type="text"
                                name="production_number"
                                id="production_number"
                                value="{{ old('production_number', $defaultNumber) }}"
                                required
                                class="w-full px-3 py-2.5 bg-gray-50 border border-gray-300 rounded-lg text-sm font-mono font-bold text-gray-800 focus:bg-white focus:border-[#15803d] focus:outline-none focus:ring-2 focus:ring-[#15803d]/20 transition"
                            >
                            <p class="text-[11px] text-gray-400 mt-1">Otomatis</p>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-gray-700 mb-1">
                                Tanggal Produksi <span class="text-rose-500">*</span>
                            </label>
                            <input
                                type="date"
                                name="production_date"
                                id="production_date"
                                value="{{ old('production_date', now()->toDateString()) }}"
                                required
                                class="w-full px-3 py-2.5 bg-white border border-gray-300 rounded-lg text-sm text-gray-800 focus:border-[#15803d] focus:outline-none focus:ring-2 focus:ring-[#15803d]/20 transition"
                            >
                        </div>
                    </div>

                    <div>
                        <x-searchable-select
                            name="manufacturing_order_id"
                            id="manufacturing_order_id"
                            label="Pilih Surat Perintah Kerja (SPK)"
                            :options="$spkOptions"
                            :value="old('manufacturing_order_id', $selectedSpkId)"
                            placeholder="Pilih SPK berjalan"
                            :required="true"
                            hint="Hanya SPK dengan status In Progress yang dapat dicatat hasil akhirnya."
                        />
                    </div>
                </div>

                {{-- Output Detail Card --}}
                <div class="bg-white p-6 rounded-2xl border border-gray-100 shadow-sm space-y-4">
                    <h3 class="text-sm font-bold text-gray-900 border-b border-gray-100 pb-2">
                        2. Rincian Output Produk Jadi
                    </h3>

                    <div class="p-4 bg-emerald-50/60 rounded-xl border border-emerald-100 space-y-2" id="spkInfoBox">
                        <div class="flex items-center justify-between">
                            <span class="text-xs text-emerald-800 font-bold">Produk jadi</span>
                            <span class="text-xs font-mono font-bold text-emerald-900" id="infoSku">-</span>
                        </div>
                        <div class="text-sm font-bold text-gray-900" id="infoProductName">
                            Pilih SPK dulu
                        </div>
                        <div class="grid grid-cols-2 gap-2 text-xs text-emerald-900/80 pt-1 border-t border-emerald-200/50">
                            <div>Target: <span class="font-bold font-mono" id="infoPlannedQty">0</span> <span id="infoUom">Pcs</span></div>
                            <div>Gudang: <span class="font-bold" id="infoWarehouse">-</span></div>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-2">
                        <div>
                            <label class="block text-xs font-semibold text-gray-700 mb-1">
                                Kuantitas Hasil Produksi Selesai <span class="text-rose-500">*</span>
                            </label>
                            <div class="relative">
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0.01"
                                    name="quantity_produced"
                                    id="quantity_produced"
                                    value="{{ old('quantity_produced') }}"
                                    required
                                    placeholder="0.00"
                                    class="w-full px-3 py-2.5 bg-white border border-gray-300 rounded-lg text-sm font-mono font-bold text-gray-900 focus:border-[#15803d] focus:outline-none focus:ring-2 focus:ring-[#15803d]/20 transition"
                                >
                                <div class="absolute inset-y-0 right-0 pr-3 flex items-center pointer-events-none text-xs text-gray-400 font-bold" id="inputUom">
                                    Pcs
                                </div>
                            </div>
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-gray-700 mb-1">
                                Status Saat Disimpan <span class="text-rose-500">*</span>
                            </label>
                            <select
                                name="status"
                                id="status"
                                required
                                class="w-full px-3 py-2.5 bg-white border border-gray-300 rounded-lg text-sm font-medium text-gray-800 focus:border-[#15803d] focus:outline-none focus:ring-2 focus:ring-[#15803d]/20 transition"
                            >
                                <option value="finished" {{ old('status', 'finished') === 'finished' ? 'selected' : '' }}>
                                    Selesai (Finished)
                                </option>
                                <option value="draft" {{ old('status') === 'draft' ? 'selected' : '' }}>
                                    Draft
                                </option>
                            </select>
                            <p class="text-[11px] text-gray-400 mt-1">Selesai langsung membuat dokumen QC.</p>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Right Column: Guidance & Confirmation --}}
            <div class="space-y-6">
                <div class="bg-white p-6 rounded-2xl border border-gray-100 shadow-sm space-y-4">
                    <div>
                        <button
                            type="submit"
                            class="w-full py-3 bg-[#15803d] hover:bg-[#166534] text-white text-xs font-bold rounded-xl shadow-sm transition active:scale-[0.98] flex items-center justify-center gap-2"
                        >
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                            </svg>
                            Simpan
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const AVAILABLE_SPK = @json($availableSpkMap);

    const spkSelect = document.getElementById('manufacturing_order_id');
    const infoProductName = document.getElementById('infoProductName');
    const infoSku = document.getElementById('infoSku');
    const infoPlannedQty = document.getElementById('infoPlannedQty');
    const infoUom = document.getElementById('infoUom');
    const inputUom = document.getElementById('inputUom');
    const infoWarehouse = document.getElementById('infoWarehouse');
    const qtyInput = document.getElementById('quantity_produced');

    function updateSpkDisplay() {
        const spkId = spkSelect ? spkSelect.value : '';
        const spk = spkId ? AVAILABLE_SPK[spkId] : null;

        if (!spk) {
            infoProductName.textContent = 'Pilih SPK dulu';
            infoSku.textContent = '-';
            infoPlannedQty.textContent = '0';
            infoUom.textContent = 'Pcs';
            inputUom.textContent = 'Pcs';
            infoWarehouse.textContent = '-';
            return;
        }

        infoProductName.textContent = spk.product_name;
        infoSku.textContent = 'SKU: ' + spk.product_sku;
        infoPlannedQty.textContent = spk.planned_qty.toLocaleString('id-ID');
        infoUom.textContent = spk.product_uom;
        inputUom.textContent = spk.product_uom;
        infoWarehouse.textContent = spk.warehouse_name;

        if (!qtyInput.value || parseFloat(qtyInput.value) <= 0) {
            qtyInput.value = spk.planned_qty;
        }
    }

    if (spkSelect) {
        spkSelect.addEventListener('change', updateSpkDisplay);
        if (spkSelect.value) {
            updateSpkDisplay();
        }
    }
});
</script>
@endsection
