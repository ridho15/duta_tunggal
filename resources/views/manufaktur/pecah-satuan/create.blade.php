@extends('layouts.app')

@section('title', 'Buat Pecah Satuan – Duta Tunggal ERP')

@php
    $inputClass = 'w-full px-3 py-2 text-xs sm:text-sm border rounded-xl focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] outline-none transition border-gray-200';
    $labelFor = fn ($id) => $id ? \App\Models\Product::query()->whereKey($id)->get(['id', 'sku', 'name', 'cost_price'])->map(fn ($p) => ['id' => $p->id, 'label' => trim(($p->sku ? "[{$p->sku}] " : '').$p->name), 'cost_price' => (float) $p->cost_price])->first() : null;
@endphp

@section('content')
<div class="max-w-4xl mx-auto space-y-6">
    <div class="flex items-center justify-between gap-3">
        <div>
            <div class="flex items-center gap-2 text-xs font-semibold text-gray-500 mb-1">
                <a href="{{ route('manufaktur.pecah-satuan.index') }}" class="hover:text-gray-700">Pecah Satuan</a>
                <span class="text-gray-300">/</span>
                <span class="text-[#15803d] font-bold">Baru</span>
            </div>
            <h1 class="text-xl font-semibold text-gray-900">Buat Pecah Satuan</h1>
        </div>
        <a href="{{ route('manufaktur.pecah-satuan.index') }}" class="px-4 py-2 bg-white border border-gray-200 hover:bg-gray-50 text-gray-700 text-xs sm:text-sm font-semibold rounded-xl shadow-sm transition">Kembali</a>
    </div>

    @if ($errors->any())
        <div role="alert" class="p-4 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 text-sm shadow-sm space-y-1">
            <div class="font-bold">Belum tersimpan. Periksa isian berikut:</div>
            <ul class="list-disc list-inside text-xs space-y-0.5 text-rose-700">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('manufaktur.pecah-satuan.store') }}"
          x-data="unitBreakdownForm({
              warehouseId: @js((string) old('warehouse_id', $warehouses->count() === 1 ? $warehouses->first()->id : '')),
              toWarehouseId: @js((string) old('to_warehouse_id', old('warehouse_id', $warehouses->count() === 1 ? $warehouses->first()->id : ''))),
              warehouses: @js($warehouses->map(fn ($w) => ['id' => (string) $w->id, 'cabang' => (string) $w->cabang_id, 'label' => "({$w->kode}) {$w->name}"])->values()),
              from: @js($labelFor(old('from_product_id'))), fromRak: @js((string) old('from_rak_id', '')), fromQty: @js(old('from_qty', '')),
              to: @js($labelFor(old('to_product_id'))), toRak: @js((string) old('to_rak_id', '')), toQty: @js(old('to_qty', '')),
              costMode: @js(old('cost_mode', '')), costInput: @js(old('cost_input', '')),
              urls: { products: @js(route('manufaktur.pecah-satuan.products')), raks: @js(route('manufaktur.pecah-satuan.raks')), stock: @js(route('manufaktur.pecah-satuan.stock')) },
          })" x-init="init()" @submit="submitting = true" class="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 sm:p-8 space-y-6">
        @csrf

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
            <div>
                <label for="date" class="block text-xs font-bold text-gray-700 mb-2">Tanggal <span class="text-rose-500">*</span></label>
                <input id="date" type="date" name="date" required value="{{ old('date', now()->format('Y-m-d')) }}" class="{{ $inputClass }}">
            </div>
        </div>
        @if ($warehouses->isEmpty())
            <p class="text-xs text-rose-600">Akun Anda belum punya gudang aktif. Minta admin menambahkan cabang/gudang di pengaturan user.</p>
        @endif

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
            @foreach (['from' => ['Barang asal', 'Dipecah (keluar)', 'beras karung'], 'to' => ['Barang hasil', 'Hasil (masuk)', 'beras 1 kg']] as $side => [$sideTitle, $qtyLabel, $hint])
                <fieldset class="rounded-xl border border-gray-200 p-4 space-y-3">
                    <legend class="px-1 text-xs font-bold text-gray-700">{{ $sideTitle }}</legend>
                    @if ($side === 'from')
                        <div>
                            <label for="warehouse_id" class="block text-[11px] font-bold text-gray-600 mb-1">Gudang asal <span class="text-rose-500">*</span></label>
                            <select id="warehouse_id" name="warehouse_id" required x-model="warehouseId" @change="warehouseChanged()" class="{{ $inputClass }}">
                                <option value="">Pilih gudang</option>
                                @foreach ($warehouses as $warehouse)
                                    <option value="{{ $warehouse->id }}">({{ $warehouse->kode }}) {{ $warehouse->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @else
                        <div>
                            <label for="to_warehouse_id" class="block text-[11px] font-bold text-gray-600 mb-1">Gudang tujuan <span class="text-rose-500">*</span></label>
                            <select id="to_warehouse_id" name="to_warehouse_id" required x-model="toWarehouseId" @change="toWarehouseChanged()" class="{{ $inputClass }}">
                                <option value="">Pilih gudang asal dulu</option>
                                <template x-for="w in toWarehouseOptions()" :key="w.id"><option :value="w.id" x-text="w.label" :selected="w.id === toWarehouseId"></option></template>
                            </select>
                            <p class="text-[11px] text-gray-500 mt-1">Otomatis sama dengan gudang asal, bisa diganti gudang lain di cabang yang sama.</p>
                        </div>
                    @endif
                    <div class="relative">
                        <label for="{{ $side }}_q" class="block text-[11px] font-bold text-gray-600 mb-1">Barang <span class="text-rose-500">*</span></label>
                        <input id="{{ $side }}_q" type="text" autocomplete="off" x-model="{{ $side }}.label" @input.debounce.300ms="search('{{ $side }}')" @keydown.escape="{{ $side }}.results = []"
                               placeholder="Nama atau SKU, mis. {{ $hint }}" class="{{ $inputClass }}">
                        <input type="hidden" name="{{ $side }}_product_id" :value="{{ $side }}.id">
                        <ul x-show="{{ $side }}.results.length" x-cloak class="absolute z-20 mt-1 w-full max-h-56 overflow-auto bg-white border border-gray-200 rounded-xl shadow-lg text-xs">
                            <template x-for="r in {{ $side }}.results" :key="r.id">
                                <li><button type="button" @click="pick('{{ $side }}', r)" class="w-full text-left px-3 py-2 hover:bg-[#f0fdf4]" x-text="r.label + (r.uom ? ' · ' + r.uom : '')"></button></li>
                            </template>
                        </ul>
                        <p x-show="{{ $side }}.empty" x-cloak class="text-[11px] text-gray-500 mt-1">Barang tidak ditemukan. Cek ejaan atau SKU.</p>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label for="{{ $side }}_rak_id" class="block text-[11px] font-bold text-gray-600 mb-1">Rak</label>
                            <select id="{{ $side }}_rak_id" name="{{ $side }}_rak_id" x-model="{{ $side }}.rak" @change="loadStock()" class="{{ $inputClass }}">
                                <option value="">Tanpa rak</option>
                                <template x-for="r in {{ $side }}Raks" :key="r.id"><option :value="r.id" x-text="r.name" :selected="String(r.id) === String({{ $side }}.rak)"></option></template>
                            </select>
                        </div>
                        <div>
                            <label for="{{ $side }}_qty" class="block text-[11px] font-bold text-gray-600 mb-1">{{ $qtyLabel }} <span class="text-rose-500">*</span></label>
                            <input id="{{ $side }}_qty" type="number" step="0.01" min="0.01" required name="{{ $side }}_qty" x-model.number="{{ $side }}.qty" class="{{ $inputClass }}">
                        </div>
                    </div>
                    @if ($side === 'from')
                        <p class="text-[11px] text-gray-500" x-show="from.id" x-cloak>
                            Stok tersedia: <span class="font-semibold text-gray-800 tabular-nums" x-text="fmt(stock)"></span> · HPP: <span class="font-semibold text-gray-800 tabular-nums" x-text="'Rp ' + fmt(from.cost)"></span>
                        </p>
                        <p class="text-xs text-rose-600" x-show="from.id && from.qty > stock" x-cloak>Qty melebihi stok tersedia di gudang asal.</p>
                        <p class="text-xs text-rose-600" x-show="from.id && from.cost <= 0" x-cloak>HPP barang ini masih 0. Isi HPP di Master Produk dulu.</p>
                    @else
                        <p class="text-xs text-rose-600" x-show="to.id && from.id && String(to.id) === String(from.id)" x-cloak>Barang hasil harus berbeda dari barang asal.</p>
                    @endif
                </fieldset>
            @endforeach
        </div>

        <fieldset class="rounded-xl border border-gray-200 p-4 space-y-3">
            <legend class="px-1 text-xs font-bold text-gray-700">Biaya produksi (opsional)</legend>
            <p class="text-[11px] text-gray-500">Kemasan, plastik, atau ongkos kerja. Biaya ini ditambahkan ke HPP barang hasil dan dicatat keluar dari Kas/Bank.</p>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                    <label for="cost_mode" class="block text-[11px] font-bold text-gray-600 mb-1">Cara hitung</label>
                    <select id="cost_mode" name="cost_mode" x-model="costMode" class="{{ $inputClass }}">
                        <option value="">Tanpa biaya</option>
                        @foreach ($costModes as $value => $text)
                            <option value="{{ $value }}">{{ $text }}</option>
                        @endforeach
                    </select>
                </div>
                <div x-show="costMode" x-cloak>
                    <label for="cost_input" class="block text-[11px] font-bold text-gray-600 mb-1" x-text="costMode === 'per_unit' ? 'Biaya per unit hasil (Rp)' : 'Biaya total (Rp)'"></label>
                    <input id="cost_input" type="number" step="0.01" min="0" name="cost_input" x-model.number="costInput" :required="!!costMode" class="{{ $inputClass }}">
                </div>
                <div x-show="costMode" x-cloak>
                    <label for="cost_coa_id" class="block text-[11px] font-bold text-gray-600 mb-1">Dibayar dari</label>
                    <select id="cost_coa_id" name="cost_coa_id" :required="!!costMode" class="{{ $inputClass }}">
                        <option value="">Pilih Kas/Bank</option>
                        @foreach ($cashBankAccounts as $coa)
                            <option value="{{ $coa->id }}" @selected((string) old('cost_coa_id') === (string) $coa->id)>{{ $coa->code }} {{ $coa->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </fieldset>

        <div>
            <label for="notes" class="block text-xs font-bold text-gray-700 mb-2">Keterangan</label>
            <textarea id="notes" name="notes" rows="3" maxlength="2000" placeholder="Mis. repack untuk pesanan toko, nama petugas" class="{{ $inputClass }}">{{ old('notes') }}</textarea>
        </div>

        <dl class="grid grid-cols-2 sm:grid-cols-4 gap-3 rounded-xl bg-gray-50 p-4 text-xs">
            <div><dt class="text-gray-500">Nilai barang asal</dt><dd class="font-semibold text-gray-900 tabular-nums" x-text="'Rp ' + fmt(fromValue())"></dd></div>
            <div><dt class="text-gray-500">Biaya produksi</dt><dd class="font-semibold text-gray-900 tabular-nums" x-text="'Rp ' + fmt(cost())"></dd></div>
            <div><dt class="text-gray-500">Nilai barang hasil</dt><dd class="font-semibold text-gray-900 tabular-nums" x-text="'Rp ' + fmt(fromValue() + cost())"></dd></div>
            <div><dt class="text-gray-500">HPP per unit hasil</dt><dd class="font-bold text-[#15803d] tabular-nums" x-text="to.qty > 0 ? 'Rp ' + fmt((fromValue() + cost()) / to.qty) : '-'"></dd></div>
        </dl>

        <div class="flex items-center justify-end gap-3 pt-6 border-t border-gray-100">
            <a href="{{ route('manufaktur.pecah-satuan.index') }}" class="px-5 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs sm:text-sm font-semibold rounded-xl transition">Batal</a>
            <button type="submit" :disabled="submitting" class="px-6 py-2.5 bg-[#15803d] hover:bg-[#166534] disabled:opacity-60 text-white text-xs sm:text-sm font-semibold rounded-xl shadow-sm transition">
                <span x-text="submitting ? 'Menyimpan…' : 'Simpan & Pecah Stok'"></span>
            </button>
        </div>
    </form>
</div>

<script>
    function unitBreakdownForm(cfg) {
        const side = (p, rak, qty) => ({ id: p?.id ?? null, label: p?.label ?? '', cost: p?.cost_price ?? 0, rak, qty, results: [], empty: false });
        const json = async (url) => (await fetch(url, { headers: { Accept: 'application/json' } })).json();
        return {
            warehouseId: cfg.warehouseId, toWarehouseId: cfg.toWarehouseId, fromRaks: [], toRaks: [], stock: 0, submitting: false,
            from: side(cfg.from, cfg.fromRak, cfg.fromQty), to: side(cfg.to, cfg.toRak, cfg.toQty),
            costMode: cfg.costMode, costInput: cfg.costInput,
            fmt: (n) => new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 }).format(Number(n) || 0),
            fromValue() { return (Number(this.from.qty) || 0) * (Number(this.from.cost) || 0); },
            cost() {
                const v = Number(this.costInput) || 0;
                return this.costMode === 'per_unit' ? v * (Number(this.to.qty) || 0) : (this.costMode === 'total' ? v : 0);
            },
            cabangOf(id) { return cfg.warehouses.find(w => w.id === String(id))?.cabang ?? null; },
            toWarehouseOptions() { const c = this.cabangOf(this.warehouseId); return c === null ? [] : cfg.warehouses.filter(w => w.cabang === c); },
            raksFor: async (id) => id ? await json(`${cfg.urls.raks}?warehouse_id=${id}`) : [],
            async init() {
                if (this.warehouseId) { this.fromRaks = await this.raksFor(this.warehouseId); this.loadStock(); }
                if (this.toWarehouseId) { this.toRaks = await this.raksFor(this.toWarehouseId); }
            },
            async warehouseChanged() {
                const previousTo = this.toWarehouseId;
                // Gudang tujuan ikut gudang asal, kecuali user sudah memilih gudang lain di cabang yang sama.
                if (!previousTo || this.cabangOf(previousTo) !== this.cabangOf(this.warehouseId)) this.toWarehouseId = this.warehouseId;
                this.from.rak = '';
                this.fromRaks = await this.raksFor(this.warehouseId);
                if (this.toWarehouseId !== previousTo) await this.toWarehouseChanged();
                this.loadStock();
            },
            async toWarehouseChanged() { this.to.rak = ''; this.toRaks = await this.raksFor(this.toWarehouseId); },
            async search(key) {
                const s = this[key];
                s.id = null; s.empty = false;
                const q = s.label.trim();
                if (q.length < 2) { s.results = []; return; }
                s.results = await json(`${cfg.urls.products}?q=${encodeURIComponent(q)}`);
                s.empty = s.results.length === 0;
            },
            pick(key, r) { Object.assign(this[key], { id: r.id, label: r.label, cost: r.cost_price, results: [] }); if (key === 'from') this.loadStock(); },
            async loadStock() {
                if (!this.from.id || !this.warehouseId) { this.stock = 0; return; }
                this.stock = (await json(`${cfg.urls.stock}?warehouse_id=${this.warehouseId}&product_id=${this.from.id}&rak_id=${this.from.rak || ''}`)).qty;
            },
        };
    }
</script>
@endsection
