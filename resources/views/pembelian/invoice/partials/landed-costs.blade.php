{{-- Landed cost v2 (docs/sdlc/SPEC-landed-cost-v2.md): biaya pembelian invoice ini, 1 biaya = 1 REF, serapan averaging. --}}
@php
    $rp = fn ($v, $d = 0) => 'Rp ' . number_format((float) $v, $d, ',', '.');
    $num = fn ($v, $d = 2) => rtrim(rtrim(number_format((float) $v, $d, ',', '.'), '0'), ',');
    $field = 'w-full rounded-xl border border-gray-300 px-3 py-2 text-sm focus:border-[#15803d] focus:ring-2 focus:ring-[#15803d]/30 focus:outline-none';
    $costs = $landed['costs'];
    $hppCosts = $costs->where('status', 'posted')->where('masuk_hpp', true);
    $basis = $landed['basis'];
    $totalValue = (float) $basis->sum('value_idr');
    $totalHpp = (float) $hppCosts->sum('amount_idr');
    $allocs = $hppCosts->flatMap->allocations;
    $absorbedByItem = $allocs->groupBy('invoice_item_id')->map(fn ($g) => (float) $g->sum('absorbed_idr'));
    $avgByProduct = $allocs->sortBy('id')->groupBy('product_id')->map(fn ($g) => ['before' => $g->first()->cost_before, 'after' => $g->last()->cost_after]);
    $canAdd = ! $landed['block'] && \App\Support\Access::allowsRoute('pembelian.invoices.costs.store');
    $canCancel = ! $landed['block'] && \App\Support\Access::allowsRoute('pembelian.invoices.costs.cancel');
    $canBill = \App\Support\Access::allowsRoute('pembelian.cost-bills.create');
    $shares = $basis->map(fn ($r) => ['name' => $r['item']->product?->name ?? '-', 'qty' => $r['qty'], 'share' => $totalValue > 0 ? $r['value_idr'] / $totalValue : 0])->values();
    $errs = $errors->getBag('costs');
@endphp

<section id="biaya-pembelian" class="bg-white rounded-2xl border border-gray-200 overflow-hidden scroll-mt-6" aria-labelledby="biaya-pembelian-title">
    <header class="px-4 sm:px-6 py-4 border-b border-gray-100">
        <h2 id="biaya-pembelian-title" class="text-base font-bold text-gray-900">Biaya pembelian (landed cost)</h2>
        <p class="mt-1 text-sm text-gray-700 max-w-3xl">
            Biaya dari supplier barang (diisi di invoice) dan biaya pihak ke-3 (tambah di sini, tiap biaya dapat nomor REF) menaikkan HPP rata-rata stok barang invoice ini.
            Bila stok produk sudah habis, biayanya langsung ke HPP penjualan. Hutang ke vendor pihak ke-3 dibuat dari REF di menu Tagihan Biaya Vendor.
        </p>
    </header>

    {{-- Daftar REF --}}
    @if ($costs->isEmpty())
        <p class="px-4 sm:px-6 py-5 text-sm text-gray-700">
            Belum ada biaya pembelian untuk invoice ini.
            {{ $canAdd ? 'Tambahkan biaya pihak ke-3 (trucking, EMKL, notul) lewat formulir di bawah.' : '' }}
        </p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                    <tr>
                        <th scope="col" class="px-4 py-2.5">REF</th>
                        <th scope="col" class="px-4 py-2.5">Keterangan</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Nominal</th>
                        <th scope="col" class="px-4 py-2.5 text-right">Diserap ke HPP</th>
                        <th scope="col" class="px-4 py-2.5">Tagihan</th>
                        <th scope="col" class="px-4 py-2.5"><span class="sr-only">Aksi</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach ($costs as $c)
                        @php $off = $c->status !== 'posted'; @endphp
                        <tr class="{{ $off ? 'bg-gray-50 text-gray-500' : '' }}">
                            <td class="px-4 py-2.5 whitespace-nowrap">
                                <span class="font-bold {{ $off ? 'line-through' : 'text-gray-900' }}">{{ $c->number }}</span>
                                <span class="block text-xs text-gray-600">{{ $c->cost_date?->format('d/m/Y') }} · {{ $c->isThirdParty() ? 'Pihak ke-3' : 'Supplier barang' }}</span>
                            </td>
                            <td class="px-4 py-2.5 min-w-40 {{ $off ? '' : 'text-gray-900' }}">
                                {{ $c->description }}
                                @if ($off)<span class="block text-xs text-red-800">Dibatalkan: {{ $c->cancel_reason }}</span>@endif
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap">
                                {{ $rp($c->amount_idr, 2) }}
                                @if (($c->currency?->code ?? 'IDR') !== 'IDR')
                                    <span class="block text-xs text-gray-600">{{ $c->currency->code }} {{ number_format($c->amount, 2, ',', '.') }} × {{ $num($c->exchange_rate, 4) }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums whitespace-nowrap">
                                @if ($c->masuk_hpp)
                                    {{ $rp($c->amount_idr, 2) }}
                                @else
                                    <span class="text-xs">Tidak, beban {{ $c->expenseCoa?->code }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-sm">
                                @if (! $c->isThirdParty())
                                    <span class="text-gray-700">Ikut hutang supplier di invoice ini</span>
                                @elseif ($c->bill)
                                    <span class="text-gray-900">Ditagih ke {{ $c->bill->supplier?->perusahaan ?? '-' }}</span>
                                    @accessRoute('pembelian.cost-bills.show')
                                        <a href="{{ route('pembelian.cost-bills.show', $c->bill) }}" class="block text-xs font-bold text-[#15803d] hover:underline underline-offset-2 focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40 rounded">{{ $c->bill->number }}{{ $c->bill->supplier_ref ? ' · ' . $c->bill->supplier_ref : '' }}</a>
                                    @else
                                        <span class="block text-xs text-gray-600">{{ $c->bill->number }}</span>
                                    @endaccessRoute
                                @elseif (! $off)
                                    <span class="inline-flex px-2 py-0.5 rounded-md border border-amber-300 bg-amber-50 text-xs font-semibold text-amber-900">Belum ditagih</span>
                                @else
                                    <span class="text-xs">-</span>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-right whitespace-nowrap">
                                @if (! $off && $c->isThirdParty() && ! $c->bill)
                                    <div class="flex justify-end gap-1">
                                        @if ($canBill)
                                            <a href="{{ route('pembelian.cost-bills.create', ['ref_ids' => [$c->id]]) }}" class="min-h-10 inline-flex items-center px-3 py-1.5 rounded-lg border border-gray-300 bg-white text-xs font-bold text-gray-800 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-400">Tagihkan</a>
                                        @endif
                                        @if ($canCancel)
                                            <button type="button" class="cursor-pointer min-h-10 px-3 py-1.5 rounded-lg text-xs font-bold text-red-700 hover:bg-red-50 active:bg-red-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-300"
                                                    @click="$dispatch('open-modal-cancel-ref', { action: @js(route('pembelian.invoices.costs.cancel', [$invoice, $c])), title: @js('Batalkan ' . $c->number . '?') })">Batalkan</button>
                                        @endif
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- Tabel serapan seperti sketsa --}}
    @if ($totalHpp > 0 && $basis->isNotEmpty())
        <div class="border-t border-gray-100">
            <h3 class="px-4 sm:px-6 pt-4 text-sm font-bold text-gray-900">Serapan ke HPP: total biaya {{ $rp($totalHpp, 2) }}</h3>
            <p class="px-4 sm:px-6 text-xs text-gray-600">% serap = amount barang ÷ total amount invoice · per pcs = serapan ÷ qty · HPP setelah serapan = unit price + per pcs.</p>
            <div class="overflow-x-auto mt-2">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-semibold text-gray-700">
                        <tr>
                            <th scope="col" class="px-3 py-2">Barang</th>
                            <th scope="col" class="px-3 py-2 text-right">Qty</th>
                            <th scope="col" class="px-3 py-2 text-right">Unit price</th>
                            <th scope="col" class="px-3 py-2 text-right">Amount</th>
                            <th scope="col" class="px-3 py-2 text-right">% serap</th>
                            <th scope="col" class="px-3 py-2 text-right">Serapan</th>
                            <th scope="col" class="px-3 py-2 text-right">Per pcs</th>
                            <th scope="col" class="px-3 py-2 text-right">HPP setelah serapan</th>
                            <th scope="col" class="px-3 py-2 text-right">HPP rata-rata stok</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach ($basis as $r)
                            @php
                                $abs = $absorbedByItem[$r['item']->id] ?? 0;
                                $perPcs = $r['qty'] > 0 ? $abs / $r['qty'] : 0;
                                $avg = $avgByProduct[$r['item']->product_id] ?? null;
                            @endphp
                            <tr>
                                <td class="px-3 py-2 text-gray-900 min-w-40">{{ $r['item']->product?->name ?? '-' }}<span class="block text-xs text-gray-600">{{ $r['item']->product?->sku }}</span></td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $num($r['qty']) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $rp($r['unit_idr'], 2) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $rp($r['value_idr'], 2) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ number_format($totalValue > 0 ? $r['value_idr'] / $totalValue * 100 : 0, 2, ',', '.') }}%</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ $rp($abs, 2) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ number_format($perPcs, 4, ',', '.') }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap font-semibold text-gray-900">{{ $rp($r['unit_idr'] + $perPcs, 2) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">
                                    @if ($avg)
                                        <b>{{ $rp($avg['after'], 2) }}</b><span class="block text-xs text-gray-600">dari {{ $rp($avg['before'], 2) }}</span>
                                    @else
                                        <span class="text-xs text-gray-600">-</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="px-4 sm:px-6 py-2 text-xs text-gray-600">HPP rata-rata stok: sebelum biaya pertama → setelah biaya terakhir. Tidak berubah bila stok produk sudah habis (biaya langsung ke HPP penjualan).</p>
        </div>
    @endif

    {{-- Tambah biaya pihak ke-3 --}}
    <div class="border-t border-gray-100 px-4 sm:px-6 py-4">
        @if ($landed['block'])
            <p class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-sm text-amber-900" role="status">
                <b>Tambah biaya tidak tersedia.</b> {{ $landed['block'] }}
            </p>
        @elseif (! $canAdd)
            <p class="text-sm text-gray-700">Anda belum punya akses menambah biaya landed cost. Minta Owner / admin mencentang "Invoice Pembelian: Biaya landed cost" di Peran &amp; Hak Akses.</p>
        @else
            <form id="ref-form" method="POST" action="{{ route('pembelian.invoices.costs.store', $invoice) }}"
                  x-data="refCostForm(@js($shares), @js($landed['currencies']), @js(old('currency_id', $landed['currencies']->first()['id'] ?? null)))"
                  class="space-y-3" aria-labelledby="ref-form-title">
                @csrf
                <h3 id="ref-form-title" class="text-sm font-bold text-gray-900">Tambah biaya pihak ke-3</h3>
                <div class="grid grid-cols-1 sm:grid-cols-6 gap-3">
                    <label class="sm:col-span-3 text-xs font-semibold text-gray-700">Keterangan
                        <input type="text" name="description" required maxlength="255" value="{{ old('description') }}" placeholder="Mis. Trucking Priok ke gudang, Biaya notul" class="mt-1 {{ $field }}">
                        @if ($errs->has('description'))<span class="block mt-1 text-xs font-semibold text-red-700">{{ $errs->first('description') }}</span>@endif
                    </label>
                    <label class="sm:col-span-1 text-xs font-semibold text-gray-700">Mata uang
                        <select name="currency_id" x-model="currency" class="cursor-pointer mt-1 {{ $field }}">
                            @foreach ($landed['currencies'] as $cur)
                                <option value="{{ $cur['id'] }}">{{ $cur['code'] }}{{ $cur['code'] !== 'IDR' ? ' (kurs ' . $num($cur['rate'], 4) . ')' : '' }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="sm:col-span-2 text-xs font-semibold text-gray-700">Nominal
                        <input type="number" name="amount" required min="0.01" step="0.01" x-model.number="amount" value="{{ old('amount') }}" class="mt-1 {{ $field }} text-right tabular-nums">
                        @if ($errs->has('amount'))<span class="block mt-1 text-xs font-semibold text-red-700">{{ $errs->first('amount') }}</span>@endif
                    </label>
                    <label class="sm:col-span-2 text-xs font-semibold text-gray-700">Tanggal biaya
                        <input type="date" name="cost_date" required value="{{ old('cost_date', now()->toDateString()) }}" class="mt-1 {{ $field }}">
                    </label>
                    <fieldset class="sm:col-span-2 text-xs font-semibold text-gray-700">
                        <legend>Masuk HPP?</legend>
                        <div class="mt-2 flex gap-4">
                            <label class="inline-flex items-center gap-2 cursor-pointer min-h-10"><input type="radio" name="masuk_hpp" value="1" x-model="hpp" class="text-[#15803d] focus:ring-[#15803d]"> Ya, serap ke HPP</label>
                            <label class="inline-flex items-center gap-2 cursor-pointer min-h-10"><input type="radio" name="masuk_hpp" value="0" x-model="hpp" class="text-[#15803d] focus:ring-[#15803d]"> Tidak (beban)</label>
                        </div>
                    </fieldset>
                    <label class="sm:col-span-2 text-xs font-semibold text-gray-700" x-show="hpp === '0'" x-cloak>Akun beban
                        <select name="expense_coa_id" :required="hpp === '0'" :disabled="hpp !== '0'" class="cursor-pointer mt-1 {{ $field }}">
                            <option value="">Pilih akun beban</option>
                            @foreach ($landed['expenseAccounts'] as $a)
                                <option value="{{ $a->id }}" @selected((string) old('expense_coa_id') === (string) $a->id)>{{ $a->code }} · {{ $a->name }}</option>
                            @endforeach
                        </select>
                        @if ($errs->has('expense_coa_id'))<span class="block mt-1 text-xs font-semibold text-red-700">{{ $errs->first('expense_coa_id') }}</span>@endif
                    </label>
                </div>

                <div x-show="hpp === '1' && idr() > 0" x-cloak class="rounded-xl border border-gray-200 overflow-x-auto">
                    <table class="w-full text-xs">
                        <caption class="text-left px-3 py-2 font-bold text-gray-900">Pratinjau serapan <span x-text="fmt(idr(), 2)"></span></caption>
                        <thead class="bg-gray-50 text-left font-semibold text-gray-700">
                            <tr><th scope="col" class="px-3 py-1.5">Barang</th><th scope="col" class="px-3 py-1.5 text-right">% serap</th><th scope="col" class="px-3 py-1.5 text-right">Serapan</th><th scope="col" class="px-3 py-1.5 text-right">Per pcs</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <template x-for="row in rows" :key="row.name + row.qty">
                                <tr>
                                    <td class="px-3 py-1.5" x-text="row.name"></td>
                                    <td class="px-3 py-1.5 text-right tabular-nums" x-text="(row.share * 100).toLocaleString('id-ID', { maximumFractionDigits: 2 }) + '%'"></td>
                                    <td class="px-3 py-1.5 text-right tabular-nums" x-text="fmt(idr() * row.share, 2)"></td>
                                    <td class="px-3 py-1.5 text-right tabular-nums" x-text="(idr() * row.share / row.qty).toLocaleString('id-ID', { minimumFractionDigits: 4, maximumFractionDigits: 4 })"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                <div class="flex justify-end">
                    <button type="button" @click="$dispatch('open-modal-post-ref')"
                            class="cursor-pointer min-h-11 px-5 py-2 rounded-xl bg-[#15803d] text-white text-sm font-bold hover:bg-[#166534] active:bg-[#14532d] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#15803d]/40">Simpan &amp; posting REF</button>
                </div>
            </form>

            <x-confirmation-modal name="post-ref" title="Simpan biaya sebagai REF baru?" variant="success" :has-form="false">
                <p class="text-sm text-gray-700">Biaya langsung diposting: HPP rata-rata stok barang invoice {{ $invoice->invoice_number }} naik (atau ke akun beban bila tidak masuk HPP), dan tercatat sebagai biaya belum ditagih sampai vendor menagih lewat Tagihan Biaya Vendor.</p>
                <x-slot:footer>
                    <button type="submit" form="ref-form" class="cursor-pointer w-full sm:w-auto inline-flex justify-center rounded-xl px-4 py-2 text-xs font-bold shadow-sm bg-[#15803d] hover:bg-[#14532d] text-white focus:outline-none focus:ring-2 focus:ring-[#15803d]/30">Ya, simpan &amp; posting</button>
                </x-slot:footer>
            </x-confirmation-modal>
        @endif
    </div>

    @if ($canCancel)
        <x-confirmation-modal name="cancel-ref" title="Batalkan REF?" variant="danger" confirm-text="Ya, batalkan REF">
            <p class="text-sm text-gray-700 mb-2">Jurnal REF dibalik dan HPP rata-rata stok yang masih ada diturunkan kembali. Hanya untuk REF yang belum ditagih vendor.</p>
            <label class="block text-xs font-semibold text-gray-700">Alasan pembatalan
                <input type="text" name="cancel_reason" required maxlength="255" class="mt-1 {{ $field }}">
            </label>
        </x-confirmation-modal>
    @endif
</section>

@push('scripts')
<script>
    function refCostForm(rows, currencies, currency) {
        return {
            rows, currencies, currency: String(currency ?? ''), amount: @js(old('amount') ?? ''), hpp: @js((string) old('masuk_hpp', '1')),
            rate() { const c = this.currencies.find(c => String(c.id) === String(this.currency)); return c ? Number(c.rate) : 1; },
            idr() { return Math.round((parseFloat(this.amount) || 0) * this.rate() * 100) / 100; },
            fmt(v, d = 0) { return 'Rp ' + Number(v).toLocaleString('id-ID', { minimumFractionDigits: d, maximumFractionDigits: d }); },
        };
    }
</script>
@endpush
