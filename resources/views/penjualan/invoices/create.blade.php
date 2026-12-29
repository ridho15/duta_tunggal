@extends('layouts.app', ['title' => 'Buat Faktur Penjualan'])

@section('content')
<div class="space-y-6">

    {{-- Breadcrumbs & Header --}}
    <div>
        <nav class="flex items-center gap-1.5 text-xs text-gray-400 mb-1">
            <a href="{{ route('penjualan.invoices.index') }}" class="hover:text-gray-600 transition">Invoice Penjualan</a>
            <span class="text-gray-300">/</span>
            <span class="text-gray-700 font-semibold">Buat Baru</span>
        </nav>
        <h1 class="text-xl font-semibold text-gray-900">Terbitkan Faktur Penjualan</h1>
    </div>

    {{-- Filter Nama Konsumen: kontrol Manager/Direktur atas SJ terkirim yang belum jadi Invoice (Ko Handy 10 Nov) --}}
    @if(!empty($customerFilterOptions) && count($customerFilterOptions))
        <form method="GET" action="{{ route('penjualan.invoices.create') }}" class="bg-white border border-gray-200 rounded-2xl p-4 mb-4 flex flex-wrap items-end gap-3">
            <div class="flex-1 min-w-[220px]">
                <label class="block text-xs font-semibold text-gray-700 mb-1.5">Customer</label>
                <select name="customer_id" data-searchable onchange="this.form.submit()"
                    class="w-full py-2 px-3 text-sm rounded-xl border border-gray-200 focus:outline-none focus:ring-1 focus:ring-[#15803d] focus:border-[#15803d] bg-white">
                    <option value="">Semua customer</option>
                    @foreach($customerFilterOptions as $opt)
                        <option value="{{ $opt['id'] }}" {{ (string)($customerId ?? '') === (string)$opt['id'] ? 'selected' : '' }}>{{ $opt['name'] }}</option>
                    @endforeach
                </select>
            </div>
            @if($customerId)
                <a href="{{ route('penjualan.invoices.create') }}" class="text-xs font-semibold text-gray-500 hover:text-gray-800 py-2">Reset</a>
            @endif
        </form>
    @endif

    @if(empty($groupedSJs))
        <div class="bg-amber-50 border border-amber-200 rounded-2xl p-6 text-center space-y-3">
            <div class="w-12 h-12 bg-amber-100 text-amber-700 rounded-full flex items-center justify-center mx-auto">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" stroke-width="2"></path>
                </svg>
            </div>
            <p class="text-sm text-gray-700">Belum ada SJ terbit yang siap ditagih.</p>
            <div class="pt-2">
                <a href="{{ route('penjualan.sj.index') }}" class="inline-flex items-center gap-2 bg-[#15803d] text-white px-4 py-2 rounded-xl text-xs font-bold hover:bg-[#14532d] transition">
                    Lihat Surat Jalan
                </a>
            </div>
        </div>
    @else
        <form method="POST" action="{{ route('penjualan.invoices.store') }}" id="invoiceForm" class="space-y-6">
            @csrf

            {{-- Cabang dokumen mengikuti DO/SJ yang dipilih (server). Dulu cadangan "1" ditolak bila cabang id 1 tidak ada (9 Des 2026). --}}

            {{-- SECTION 1: Pilih SO & Customer --}}
            <div class="bg-white border border-gray-200 rounded-2xl p-5 sm:p-6 shadow-xs space-y-4">
                <div class="flex items-center gap-3 pb-3 border-b border-gray-100">
                    <span class="w-7 h-7 rounded-full bg-emerald-100 text-[#15803d] font-black text-xs flex items-center justify-center">1</span>
                    <div>
                        <h2 class="text-base font-bold text-gray-900">Pilih Pesanan Penjualan (SO)</h2>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 mb-1.5">
                            SO <span class="text-red-500">*</span>
                        </label>
                        <select data-searchable
                            id="soSelect"
                            class="w-full px-3 py-2.5 border border-gray-300 rounded-xl text-sm font-semibold text-gray-800 focus:outline-none focus:border-[#15803d] focus:ring-1 focus:ring-[#15803d] bg-white"
                            onchange="selectSO(this.value)"
                        >
                            <option value="">-- Pilih Pesanan Penjualan --</option>
                            @foreach($groupedSJs as $soData)
                                <option value="{{ $soData['so_id'] }}" {{ (string)$soId === (string)$soData['so_id'] ? 'selected' : '' }}>
                                    {{ $soData['so_number'] }} · {{ $soData['customer']->name ?? 'Customer' }} ({{ formatNumber(count($soData['surat_jalans'])) }} SJ Terbit)
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div id="customerInfoBox" class="p-3 bg-gray-50 border border-gray-200 rounded-xl flex items-center justify-between text-xs">
                        <div>
                            <span class="text-gray-400 block text-[11px]">Customer & Termin Pembayaran:</span>
                            <span id="custName" class="font-bold text-gray-800 text-sm block">-</span>
                            <span id="custTerms" class="text-gray-500 text-[11px] block mt-0.5">Pilih SO dulu</span>
                        </div>
                    </div>
                </div>
            </div>

            {{-- SECTION 2: Centang Surat Jalan --}}
            <div class="bg-white border border-gray-200 rounded-2xl p-5 sm:p-6 shadow-xs space-y-4">
                <div class="flex items-center justify-between pb-3 border-b border-gray-100">
                    <div class="flex items-center gap-3">
                        <span class="w-7 h-7 rounded-full bg-emerald-100 text-[#15803d] font-black text-xs flex items-center justify-center">2</span>
                        <div>
                            <h2 class="text-base font-bold text-gray-900">SJ yang Ditagih</h2>
                            <p class="text-xs text-gray-400">Harga diambil dari SO.</p>
                        </div>
                    </div>
                    <span id="sjCountBadge" class="text-xs font-bold px-2.5 py-1 bg-gray-100 text-gray-600 rounded-lg">
                        0 SJ dipilih
                    </span>
                </div>

                {{-- Container SJ Cards --}}
                <div id="sjListContainer" class="space-y-3">
                    @foreach($groupedSJs as $soData)
                        <div class="so-sj-group space-y-3" id="so-sj-group-{{ $soData['so_id'] }}" style="display: none;">
                            @foreach($soData['surat_jalans'] as $sj)
                                <label
                                    class="flex items-start gap-4 p-4 rounded-xl border border-gray-200 hover:border-emerald-500 hover:bg-emerald-50/20 cursor-pointer transition has-[:checked]:border-emerald-600 has-[:checked]:bg-emerald-50/40"
                                >
                                    <input
                                        type="checkbox"
                                        name="surat_jalan_ids[]"
                                        value="{{ $sj->id }}"
                                        class="sj-checkbox w-5 h-5 mt-0.5 rounded text-[#15803d] focus:ring-[#15803d]"
                                        onchange="updateSelectedCount()"
                                    >
                                    <div class="flex-1 space-y-2">
                                        <div class="flex items-center justify-between">
                                            <div class="flex items-center gap-2">
                                                <span class="font-extrabold text-gray-900 text-sm">{{ $sj->sj_number }}</span>
                                                <span class="text-xs font-semibold px-2 py-0.5 bg-emerald-50 text-emerald-800 rounded border border-emerald-200">
                                                    Status: Terbit
                                                </span>
                                            </div>
                                            <span class="text-xs text-gray-400">{{ $sj->issued_at ? $sj->issued_at->format('d M Y') : '' }}</span>
                                        </div>

                                        {{-- DOs & Items Summary --}}
                                        <div class="bg-white rounded-lg p-2.5 border border-gray-100 text-xs divide-y divide-gray-50">
                                            @foreach($sj->deliveryOrder as $do)
                                                @foreach($do->deliveryOrderItem as $item)
                                                    <div class="flex justify-between py-1">
                                                        <span class="text-gray-700 font-medium">
                                                            {{ $item->product->name ?? 'Produk' }}
                                                            <span class="text-gray-400 text-[11px]">({{ $do->do_number }} · {{ $do->warehouse->name ?? 'Gudang' }})</span>
                                                        </span>
                                                        <span class="font-bold text-gray-900">
                                                            {{ (int)$item->quantity }} {{ $item->product->uom->abbreviation ?? 'pcs' }}
                                                        </span>
                                                    </div>
                                                @endforeach
                                            @endforeach
                                        </div>
                                    </div>
                                </label>
                            @endforeach
                        </div>
                    @endforeach
                    <div id="noSoSelectedHint" class="py-8 text-center text-gray-400 text-xs">
                        Pilih SO di atas untuk melihat SJ-nya.
                    </div>
                </div>
            </div>

            {{-- SECTION 3: Ketentuan Pembayaran & Biaya --}}
            <div class="bg-white border border-gray-200 rounded-2xl p-5 sm:p-6 shadow-xs space-y-4">
                <div class="flex items-center gap-3 pb-3 border-b border-gray-100">
                    <span class="w-7 h-7 rounded-full bg-emerald-100 text-[#15803d] font-black text-xs flex items-center justify-center">3</span>
                    <div>
                        <h2 class="text-base font-bold text-gray-900">Jatuh Tempo & Ongkir</h2>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 mb-1.5">
                            Tanggal Faktur <span class="text-red-500">*</span>
                        </label>
                        <input
                            type="date"
                            name="invoice_date"
                            id="invoiceDateInput"
                            onchange="invoiceDateChanged()"
                            value="{{ date('Y-m-d') }}"
                            required
                            class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-medium text-gray-800 focus:outline-none focus:border-[#15803d]"
                        >
                    </div>

                    <div>
                        <label class="block text-xs font-semibold text-gray-700 mb-1.5">
                            Tanggal Jatuh Tempo <span class="text-red-500">*</span>
                        </label>
                        <input
                            type="date"
                            name="due_date"
                            id="dueDateInput"
                            value="{{ date('Y-m-d', strtotime('+'.\App\Services\SalesOrderService::DEFAULT_TEMPO_PEMBAYARAN.' days')) }}"
                            required
                            onchange="dueDateManual = true; showTempoHint()"
                            aria-describedby="tempoHint"
                            class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-medium text-gray-800 focus:outline-none focus:border-[#15803d]"
                        >
                        <p id="tempoHint" class="text-xs text-gray-600 mt-1" aria-live="polite"></p>
                    </div>

                    <div>
                        <label for="otherFeeDisplay" class="block text-xs font-semibold text-gray-700 mb-1.5">
                            Ongkos Kirim (sebelum PPN)
                        </label>
                        <div class="relative">
                            <span class="absolute inset-y-0 left-0 pl-3 flex items-center text-xs font-semibold text-gray-400 pointer-events-none">Rp</span>
                            <input
                                type="text"
                                id="otherFeeDisplay"
                                value="0"
                                oninput="handleOtherFeeInput(this.value)"
                                placeholder="0"
                                class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-xl text-sm font-mono font-medium text-gray-800 text-right focus:outline-none focus:border-[#15803d]"
                            >
                            <input type="hidden" name="other_fee" id="otherFeeInput" value="{{ (float) old('other_fee', 0) }}">
                        </div>
                        <p class="mt-1 text-xs text-gray-600">Masuk DPP dan kena PPN.</p>
                        @error('other_fee')<p class="mt-1 text-xs font-semibold text-red-700">{{ $message }}</p>@enderror
                    </div>

                    @if($canEditPpn)
                        <div>
                            <label for="ppnModeSelect" class="block text-xs font-semibold text-gray-700 mb-1.5">PPN</label>
                            <select name="ppn_mode" id="ppnModeSelect" onchange="togglePpnExempt()"
                                class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-medium text-gray-800 bg-white focus:outline-none focus:border-[#15803d]">
                                <option value="so" @selected(old('ppn_mode', 'so') === 'so')>Sesuai SO</option>
                                <option value="zero" @selected(old('ppn_mode') === 'zero')>0% (customer bebas PPN)</option>
                            </select>
                        </div>
                        <div id="ppnExemptFields" class="sm:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-4" @if(old('ppn_mode') !== 'zero') style="display: none;" @endif>
                            <div>
                                <label for="ppnExemptReason" class="block text-xs font-semibold text-gray-700 mb-1.5">Alasan PPN 0% <span class="text-red-500">*</span></label>
                                <select name="ppn_exempt_reason" id="ppnExemptReason" onchange="togglePpnExempt()"
                                    class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm font-medium text-gray-800 bg-white focus:outline-none focus:border-[#15803d]">
                                    <option value="">-- Pilih alasan --</option>
                                    @foreach($ppnExemptReasons as $reason)
                                        <option value="{{ $reason }}" @selected(old('ppn_exempt_reason') === $reason)>{{ $reason }}</option>
                                    @endforeach
                                </select>
                                @error('ppn_exempt_reason')<p class="mt-1 text-xs font-semibold text-red-700">{{ $message }}</p>@enderror
                            </div>
                            <div id="ppnExemptNoteBox" @if(old('ppn_exempt_reason') !== 'Lainnya') style="display: none;" @endif>
                                <label for="ppnExemptNote" class="block text-xs font-semibold text-gray-700 mb-1.5">Keterangan <span class="text-red-500">*</span></label>
                                <input type="text" name="ppn_exempt_note" id="ppnExemptNote" maxlength="200" value="{{ old('ppn_exempt_note') }}"
                                    class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm text-gray-800 focus:outline-none focus:border-[#15803d]">
                                @error('ppn_exempt_note')<p class="mt-1 text-xs font-semibold text-red-700">{{ $message }}</p>@enderror
                            </div>
                        </div>
                    @endif

                    <div class="sm:col-span-3">
                        <label class="block text-xs font-semibold text-gray-700 mb-1.5">Catatan Faktur</label>
                        <textarea
                            name="notes"
                            rows="2"
                            placeholder=""
                            class="w-full px-3 py-2 border border-gray-300 rounded-xl text-sm text-gray-800 focus:outline-none focus:border-[#15803d]"
                        ></textarea>
                    </div>
                </div>
            </div>

            {{-- Submit Actions Bar --}}
            <div class="flex items-center justify-between bg-white border border-gray-200 rounded-2xl p-4 shadow-xs">
                <a href="{{ route('penjualan.invoices.index') }}" class="text-xs font-bold text-gray-500 hover:text-gray-800 px-3 py-2">
                    Batal
                </a>

                <button
                    type="submit"
                    id="submitBtn"
                    disabled
                    class="bg-[#15803d] hover:bg-[#14532d] disabled:bg-gray-300 disabled:cursor-not-allowed text-white px-6 py-2.5 rounded-xl font-bold text-sm shadow-sm transition flex items-center gap-2"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path d="M5 13l4 4L19 7" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"></path>
                    </svg>
                    <span>Terbitkan Faktur Penjualan</span>
                </button>
            </div>
        </form>
    @endif

</div>

@push('scripts')
<script>
    const soDataMap = @json($groupedSJs);

    // Jatuh tempo bawaan = tanggal faktur + Tempo Kredit di Master Customer (Ko Handy 29 Des 2026).
    const DEFAULT_TEMPO = {{ \App\Services\SalesOrderService::DEFAULT_TEMPO_PEMBAYARAN }};
    let masterTempo = null;      // null = belum pilih SO, 0 = belum diisi di master
    let dueDateManual = false;

    function toUtcDay(value) {
        const [y, m, d] = String(value).split('-').map(Number);
        return y && m && d ? Date.UTC(y, m - 1, d) / 86400000 : null;
    }

    function applyMasterTempo() {
        const start = toUtcDay(document.getElementById('invoiceDateInput').value);
        if (masterTempo !== null && start !== null) {
            const due = new Date((start + (masterTempo || DEFAULT_TEMPO)) * 86400000);
            document.getElementById('dueDateInput').value = due.toISOString().slice(0, 10);
        }
        showTempoHint();
    }

    function invoiceDateChanged() {
        dueDateManual ? showTempoHint() : applyMasterTempo();
    }

    function showTempoHint() {
        const hint = document.getElementById('tempoHint');
        const start = toUtcDay(document.getElementById('invoiceDateInput').value);
        const due = toUtcDay(document.getElementById('dueDateInput').value);
        if (masterTempo === null || start === null || due === null) {
            hint.innerText = '';
            return;
        }
        const days = due - start;
        const differs = masterTempo > 0 && days !== masterTempo;
        hint.innerText = masterTempo === 0
            ? `Tempo Kredit customer ini belum diisi di Master Customer. Jatuh tempo sekarang ${days} hari.`
            : (differs
                ? `Jatuh tempo ${days} hari, berbeda dari Master Customer (${masterTempo} hari).`
                : `Tempo ${days} hari, sesuai Master Customer.`);
        hint.className = 'text-xs mt-1 ' + (differs || masterTempo === 0 ? 'text-amber-800 font-semibold' : 'text-gray-600');
    }

    function selectSO(soId) {
        document.querySelectorAll('.so-sj-group').forEach(el => el.style.display = 'none');
        document.querySelectorAll('.sj-checkbox').forEach(cb => cb.checked = false);

        const hint = document.getElementById('noSoSelectedHint');
        const custName = document.getElementById('custName');
        const custTerms = document.getElementById('custTerms');

        if (!soId || !soDataMap[soId]) {
            if (hint) hint.style.display = 'block';
            custName.innerText = '-';
            custTerms.innerText = 'Pilih SO dulu';
            masterTempo = null;
            showTempoHint();
            updateSelectedCount();
            return;
        }

        if (hint) hint.style.display = 'none';

        const data = soDataMap[soId];
        custName.innerText = data.customer ? data.customer.name : 'Customer';
        custTerms.innerText = `Tipe: ${data.customer ? (data.customer.tipe_pembayaran || 'Kredit') : 'Kredit'} · Pajak: ${data.tipe_pajak}`;
        masterTempo = Math.max(0, parseInt(data.customer?.tempo_kredit, 10) || 0);
        dueDateManual = false;
        applyMasterTempo();

        const targetGroup = document.getElementById(`so-sj-group-${soId}`);
        if (targetGroup) {
            targetGroup.style.display = 'block';
            targetGroup.querySelectorAll('.sj-checkbox').forEach(cb => cb.checked = true);
        }

        updateSelectedCount();
    }

    function handleOtherFeeInput(rawVal) {
        const cleanDigits = String(rawVal).replace(/\D/g, '');
        const numVal = parseFloat(cleanDigits) || 0;
        document.getElementById('otherFeeInput').value = numVal;
        document.getElementById('otherFeeDisplay').value = numVal > 0 ? Number(numVal).toLocaleString('id-ID') : '0';
    }

    function togglePpnExempt() {
        const mode = document.getElementById('ppnModeSelect');
        if (!mode) return;
        const zero = mode.value === 'zero';
        const reason = document.getElementById('ppnExemptReason');
        document.getElementById('ppnExemptFields').style.display = zero ? '' : 'none';
        reason.required = zero;
        const other = zero && reason.value === 'Lainnya';
        document.getElementById('ppnExemptNoteBox').style.display = other ? '' : 'none';
        document.getElementById('ppnExemptNote').required = other;
    }

    function updateSelectedCount() {
        const checked = document.querySelectorAll('.sj-checkbox:checked').length;
        const badge = document.getElementById('sjCountBadge');
        const btn = document.getElementById('submitBtn');

        if (badge) {
            badge.innerText = `${checked} SJ dipilih`;
            if (checked > 0) {
                badge.className = 'text-xs font-bold px-2.5 py-1 bg-emerald-100 text-emerald-800 rounded-lg';
            } else {
                badge.className = 'text-xs font-bold px-2.5 py-1 bg-gray-100 text-gray-600 rounded-lg';
            }
        }

        if (btn) {
            btn.disabled = checked === 0;
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        const initialSo = document.getElementById('soSelect')?.value;
        if (initialSo) {
            selectSO(initialSo);
        }
        togglePpnExempt();
    });
</script>
@endpush
@endsection
