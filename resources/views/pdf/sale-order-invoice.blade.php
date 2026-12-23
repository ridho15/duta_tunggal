<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice {{ isset($replacement) ? $replacement['number'] : $invoice->invoice_number }}</title>
    @php
        // Kertas mengikuti isi (App\Support\AdaptivePaper): A5 landscape bila muat, selain itu A4 portrait (berlanjut).
        // Ramah dot matrix / kertas karbon: huruf hitam pekat DejaVu Sans, tanpa latar abu-abu, garis 1px hitam.
        $paper = $paper ?? 'a4';
        $isA5 = $paper === 'a5';
        $fs = $isA5 ? 8.5 : 9.5;
    @endphp
    <style>
        @page { margin: {{ $isA5 ? '7mm 8mm' : '10mm 11mm 14mm' }}; }
        body { font-family: "DejaVu Sans", Arial, sans-serif; margin: 0; padding: 0; font-size: {{ $fs }}pt; line-height: 1.25; color: #000; }
        table { border-collapse: collapse; }
        .kop td { vertical-align: top; padding: 0; border: none; }
        .kop .company { font-size: {{ $isA5 ? 11 : 13 }}pt; font-weight: bold; }
        .kop .title { font-size: {{ $isA5 ? 13 : 16 }}pt; font-weight: bold; letter-spacing: 1px; }
        .kop .number { font-size: {{ $fs + 1 }}pt; font-weight: bold; }
        .rule { border-bottom: 1.5px solid #000; margin: {{ $isA5 ? '3px 0 4px' : '5px 0 7px' }}; }
        .party td { vertical-align: top; padding: 0; border: none; }
        .meta td { padding: 0 4px 0 0; border: none; vertical-align: top; }
        .invoice-table { width: 100%; margin: {{ $isA5 ? '4px 0' : '7px 0' }}; }
        .invoice-table thead { display: table-header-group; }
        .invoice-table th { border-top: 1px solid #000; border-bottom: 1px solid #000; padding: {{ $isA5 ? '2px 3px' : '3px 4px' }}; font-weight: bold; text-align: left; }
        .invoice-table td { border-bottom: 0.5px solid #000; padding: {{ $isA5 ? '2px 3px' : '3px 4px' }}; vertical-align: top; }
        .invoice-table tr { page-break-inside: avoid; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .text-left { text-align: left; }
        .nowrap { white-space: nowrap; }
        .bottom td { vertical-align: top; padding: 0; border: none; }
        .totals-table { width: 100%; }
        .totals-table td { padding: 1px 0 1px 4px; border: none; }
        .totals-table .total-row td { border-top: 1.5px solid #000; font-weight: bold; font-size: {{ $fs + 1 }}pt; padding-top: 2px; }
        .small { font-size: {{ $fs - 1 }}pt; }
        .sign td { text-align: center; vertical-align: top; border: none; padding: 0 6px; }
        .sign .space { height: {{ $isA5 ? 26 : 30 }}mm; } /* ruang meterai tempel (40 x 25 mm) + tanda tangan, semua invoice (Ko Handy 18 Des 2026) */
        .sign .line { border-top: 1px solid #000; padding-top: 2px; }
        .bottom-block { page-break-inside: avoid; }
    </style>
</head>

<body>
    @php
        $customer = $invoice->customer;
        $effectivePpnRate = (float) ($invoice->effective_ppn_rate ?? 0);
        $ppnAmount = (float) ($invoice->ppn_amount ?? 0);
        $displayRate = $effectivePpnRate > 0 ? $effectivePpnRate : (float) ($invoice->tax ?? 0);
        // Invoice Pengganti (retur net sales): baris netto setelah retur, tanpa baris Nota Kredit
        $invoiceItems = isset($replacement) ? $replacement['items'] : ($invoice->invoiceItem ?? collect());
        $grandTotal = isset($replacement) ? (float) $replacement['total'] : (float) $invoice->total;
        $ppnMonetary = $invoiceItems->sum('tax_amount');

        if ($ppnMonetary <= 0 && $displayRate > 0) {
            $ppnMonetary = (float) $invoice->subtotal * ($displayRate / 100);
        }
    @endphp

    @php $doc = $doc ?? app(\App\Services\DocumentPrintBuilder::class)->invoice($invoice); @endphp
    @include('pdf.partials.watermark')
    @php $c = $doc['company']; @endphp
    <table class="kop" style="width: 100%;">
        <tr>
            <td style="width: 62%;">
                @if (!empty($c['logo']))
                    <img src="{{ $c['logo'] }}" alt="Logo" style="height: {{ $isA5 ? 26 : 34 }}px; float: left; margin-right: 8px;">
                @endif
                {{-- Logo sudah memuat nama perusahaan: nama teks hanya tampil bila logo tidak ada (Ko Handy 18 Des 2026). --}}
                @if (empty($c['logo']))<div class="company">{{ $c['name'] }}</div>@endif
                @if (!empty($c['branch']))<div>Cabang {{ $c['branch'] }}</div>@endif
                <div class="small">@foreach ($c['lines'] as $line)@if (!$loop->first) · @endif<span style="white-space: nowrap;">{{ $line }}</span>@endforeach</div>
            </td>
            <td class="text-right">
                <div class="title">{{ $doc['title'] }}</div>
                <div class="number">{{ $doc['number'] }}</div>
            </td>
        </tr>
    </table>
    <div class="rule"></div>

    <table class="party" style="width: 100%;">
        <tr>
            <td style="width: 55%; padding-right: 8px;">
                <strong>{{ $doc['party_title'] }}:</strong> <strong>{{ $doc['party']['name'] }}</strong>
                @if ($doc['party']['company'] && $doc['party']['company'] !== $doc['party']['name'])<br>{{ $doc['party']['company'] }}@endif
                @if ($doc['party']['address'])<br>{{ $doc['party']['address'] }}@endif
                @if ($doc['party']['phone'] || $doc['party']['npwp'])<br>@if ($doc['party']['phone'])Telp: {{ $doc['party']['phone'] }}@endif @if ($doc['party']['npwp'])&nbsp; NPWP/NIK: {{ $doc['party']['npwp'] }}@endif @endif
            </td>
            <td>
                <table class="meta" style="width: 100%;">
                    @foreach ($doc['meta'] as $row)
                        @continue($row['label'] === 'No. Invoice' || ($row['label'] === 'No. Surat Jalan' && !empty($doc['surat_jalan'])))
                        <tr><td style="width: 36%;"><strong>{{ $row['label'] }}</strong></td><td>: {{ $row['value'] }}</td></tr>
                    @endforeach
                    @if (!empty($doc['surat_jalan']))
                        <tr><td><strong>No. Surat Jalan</strong></td><td>: {{ $doc['surat_jalan'] }}</td></tr>
                    @endif
                    @if ($doc['source'])
                        <tr><td><strong>No. Sales Order</strong></td><td>: {{ $doc['source'] }}</td></tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    @php
        // Rincian baris baku (Fase 5B): Harga Satuan × Qty = Jumlah · Diskon (% dan Rp) · DPP · PPN (% dan Rp) · Total.
        // Satu sumber: InvoiceItem::breakdown() — sama dengan halaman Lihat Invoice, sehingga PDF = layar.
        $rows = $invoiceItems->map(function ($item) use ($invoice) {
            $item->setRelation('invoice', $invoice);

            return [$item, $item->breakdown()];
        });
        $sumGross = (float) $rows->sum(fn ($r) => $r[1]['gross']);
        $sumDiscount = (float) $rows->sum(fn ($r) => $r[1]['discount_amount']);
        $sumDpp = (float) $rows->sum(fn ($r) => $r[1]['dpp']);
        $sumPpn = (float) $rows->sum(fn ($r) => $r[1]['ppn']);
        $sumLines = (float) $rows->sum(fn ($r) => $r[1]['total']);
        // Ongkir faktur baru: baris tersendiri, masuk DPP & PPN
        $shipCredited = isset($replacement) && $replacement['shipping_credited'];
        $shipDpp = $shipCredited ? 0.0 : (float) ($invoice->shipping_dpp ?? 0);
        $shipPpn = $shipCredited ? 0.0 : (float) ($invoice->shipping_tax ?? 0);
        $sumGross += $shipDpp;
        $sumDpp += $shipDpp;
        $sumPpn += $shipPpn;
        $sumLines += $shipDpp + $shipPpn;
        $otherFees = round($grandTotal - $sumLines, 2);
        $money = fn ($amount) => \App\Support\LineAmounts::money($amount);
        // Versi "Cetak Tanpa PPN" (Ko Handy 21 Des 2026): DPP, DPP Nilai Lain & PPN disembunyikan; harga satuan & jumlah sudah termasuk pajak.
        $inklusif = $inklusif ?? false;
        $inclUnit = function (array $line) {
            $base = (float) $line['quantity'] * (1 - (float) $line['discount_pct'] / 100);

            return $base > 0 ? (float) $line['total'] / $base : (float) $line['total'];
        };
        if ($inklusif) {
            $sumGross = (float) $rows->sum(fn ($r) => $inclUnit($r[1]) * (float) $r[1]['quantity']) + $shipDpp + $shipPpn;
            $sumDiscount = max(0, round($sumGross - $sumLines, 2));
        }
    @endphp

    {{-- Kolom ringkas agar terbaca di dot matrix. Jumlah per baris = Harga × Qty − Diskon; DPP & PPN dirinci di bagian total. --}}
    <table class="invoice-table">
        <thead>
            <tr>
                <th class="text-center" style="width: 4%;">No</th>
                <th style="width: 13%;">Kode</th>
                <th>Nama Barang</th>
                <th class="text-right" style="width: 7%;">Qty</th>
                <th style="width: 7%;">Sat.</th>
                <th class="text-right" style="width: 13%;">Harga Satuan</th>
                <th class="text-right" style="width: 7%;">Disc</th>
                <th class="text-right" style="width: 15%;">Jumlah</th>
            </tr>
        </thead>
        <tbody>
            @foreach($rows as $index => [$item, $line])
            @php $product = $item->product; @endphp
            <tr>
                <td class="text-center">{{ $index + 1 }}</td>
                <td>{{ optional($product)->sku ?? '-' }}</td>
                <td>{{ optional($product)->name ?? '-' }}</td>
                <td class="text-right nowrap">{{ rtrim(rtrim(number_format($line['quantity'], 2, ',', '.'), '0'), ',') }}</td>
                <td>{{ optional(optional($product)->uom)->abbreviation ?? optional(optional($product)->uom)->name ?? '' }}</td>
                <td class="text-right nowrap">{{ $money($inklusif ? $inclUnit($line) : $line['unit_price']) }}</td>
                <td class="text-right nowrap">{{ (float) $line['discount_pct'] > 0 ? rtrim(rtrim(number_format($line['discount_pct'], 2, ',', '.'), '0'), ',') . '%' : '-' }}</td>
                <td class="text-right nowrap">{{ $money($inklusif ? $line['total'] : $line['gross'] - $line['discount_amount']) }}</td>
            </tr>
            @endforeach
            @if($shipDpp > 0)
            <tr>
                <td class="text-center">{{ $rows->count() + 1 }}</td>
                <td>-</td>
                <td>Ongkos Kirim</td>
                <td class="text-right">1</td>
                <td></td>
                <td class="text-right nowrap">{{ $money($inklusif ? $shipDpp + $shipPpn : $shipDpp) }}</td>
                <td class="text-right">-</td>
                <td class="text-right nowrap">{{ $money($inklusif ? $shipDpp + $shipPpn : $shipDpp) }}</td>
            </tr>
            @endif
        </tbody>
    </table>

    <div class="bottom-block">
    <table class="bottom" style="width: 100%;">
        <tr>
            <td style="width: 56%; padding-right: 10px;">
                @if (!empty($doc['company']['banks']))
                    <strong>Pembayaran ke rekening:</strong>
                    @foreach ($doc['company']['banks'] as $bank)
                        <br>{{ $bank['bank'] }}@if (!empty($bank['branch'])) ({{ $bank['branch'] }})@endif <strong>{{ $bank['number'] }}</strong>@if (!empty($bank['holder'])) a.n. {{ $bank['holder'] }}@endif
                    @endforeach
                @endif
                <div class="small" style="margin-top: 3px;">
                    <strong>Syarat dan Ketentuan:</strong>
                    @foreach ($doc['terms'] as $i => $term)
                        <br>{{ $i + 1 }}. {{ $term }}
                    @endforeach
                </div>
            </td>
            <td>
                <table class="totals-table">
                    <tr><td>Jumlah (Harga × Qty)</td><td class="text-right nowrap">{{ $money($sumGross) }}</td></tr>
                    @if($sumDiscount > 0)
                    <tr><td>Diskon</td><td class="text-right nowrap">- {{ $money($sumDiscount) }}</td></tr>
                    @endif
                    @php $dppNilaiLain = ($sumDpp > 0 ? $sumDpp : (float) $invoice->subtotal) * 11 / 12; @endphp
                    @unless($inklusif)
                    <tr><td>Subtotal (DPP)</td><td class="text-right nowrap">{{ $money($sumDpp > 0 ? $sumDpp : $invoice->subtotal) }}</td></tr>
                    @endunless
                    @if($displayRate > 0 && ! $inklusif)
                    {{-- DPP Nilai Lain = 11/12 × DPP; PPN 12% × Nilai Lain (efektif 11%), untuk Faktur Pajak --}}
                    <tr><td>DPP Nilai Lain (11/12)</td><td class="text-right nowrap">{{ $money($dppNilaiLain) }}</td></tr>
                    <tr><td>PPN (12% × DPP Nilai Lain)</td><td class="text-right nowrap">{{ $money($sumPpn > 0 ? $sumPpn : $ppnMonetary) }}</td></tr>
                    @endif
                    @if($otherFees > 0.005)
                    <tr><td>Biaya Lain</td><td class="text-right nowrap">{{ $money($otherFees) }}</td></tr>
                    @endif
                    <tr class="total-row"><td>TOTAL</td><td class="text-right nowrap">{{ $money($grandTotal) }}</td></tr>
                    @foreach ($doc['credit_notes'] as $creditNote)
                    <tr><td>Nota Kredit {{ $creditNote['number'] }}</td><td class="text-right nowrap">- {{ $money($creditNote['total']) }}</td></tr>
                    @endforeach
                    @if (!empty($doc['credit_notes']))
                    <tr class="total-row"><td>TOTAL SETELAH NOTA KREDIT</td><td class="text-right nowrap">{{ $money((float) $invoice->total - $doc['credit_total']) }}</td></tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    @php $signatures = $doc['signatures'] ?? []; $signCount = max(1, count($signatures)); @endphp
    <table class="sign" style="width: 100%; margin-top: {{ $isA5 ? 6 : 14 }}px;">
        <tr>
            @foreach ($signatures as $sig)
                <td style="width: {{ floor(100 / $signCount) }}%;">
                    <div>{{ $sig['role'] }}</div>
                    <div class="space"></div>
                    <div class="line">@if (!empty($sig['name']))<strong>{{ $sig['name'] }}</strong> · @endif<span class="small">{{ $sig['caption'] ?? 'Nama jelas / tanda tangan' }}</span></div>
                </td>
            @endforeach
        </tr>
    </table>
    <div class="small" style="margin-top: 3px; text-align: center;">
        Dicetak {{ $doc['printed_at'] }}@if ($doc['printed_by']) oleh {{ $doc['printed_by'] }}@endif
    </div>
    </div>
</body>

</html>