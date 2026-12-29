<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>SALES ORDER</title>
    @php
        $formatMoney = function (float $amount) {
            return \App\Support\LineAmounts::money($amount);
        };
        // Versi "tanpa PPN": DPP/PPN/Tipe Pajak/Tax% disembunyikan; harga satuan ditampilkan inklusif
        // (harga inklusif × qty × (1 − disc) = subtotal inklusif, cocok untuk semua tipe pajak & diskon).
        $inklusif = $inklusif ?? false;
        // Versi "tanpa diskon": kolom Disc disembunyikan dan harga satuan ditampilkan sudah dipotong diskon,
        // sehingga harga × qty tetap sama dengan subtotal.
        $hideDisc = $hideDisc ?? false;
        $inclusiveUnit = function ($qty, $disc, $total) {
            $den = (float) $qty * (1 - (float) $disc / 100.0);
            return $den > 0 ? (float) $total / $den : 0.0;
        };
    @endphp
    <style>
        @page {
            margin: 15mm 20mm;
            @bottom-right {
                content: "Hal. " counter(page) " dari " counter(pages);
                font-size: 9pt;
                color: #666;
            }
        }

        body {
            font-family: "Helvetica Neue", Helvetica, Arial, sans-serif;
            font-size: 11px;
            color: #333;
            line-height: 1.4;
        }

        .header-table {
            width: 100%;
            border: none;
            margin-bottom: 5px;
        }

        .header-table td {
            border: none;
            padding: 0;
            vertical-align: top;
        }

        .company-name {
            font-size: 16px;
            font-weight: bold;
            margin-bottom: 5px;
            color: #222;
        }

        .company-info {
            font-size: 11px;
            color: #555;
        }

        .logo {
            height: 50px;
            object-fit: contain;
        }

        .title-container {
            text-align: center;
            margin: 15px 0;
        }

        .title {
            font-size: 18px;
            font-weight: bold;
            text-transform: uppercase;
            letter-spacing: 2px;
            display: inline-block;
            border-bottom: 2px solid #222;
            padding-bottom: 3px;
        }

        .info-table {
            width: 100%;
            border: none;
            margin-bottom: 15px;
        }

        .info-table td {
            border: none;
            padding: 4px 8px;
            vertical-align: top;
        }

        .info-table td.label {
            font-weight: bold;
            width: 130px;
            color: #555;
            white-space: nowrap;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }

        .items-table th,
        .items-table td {
            padding: 8px;
            border: 1px solid #ddd;
            text-align: left;
            vertical-align: middle;
        }

        .items-table th {
            background-color: #f4f6f8;
            font-weight: bold;
            color: #444;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .right {
            text-align: right !important;
        }

        .center {
            text-align: center !important;
        }

        .summary-row td {
            border-top: none;
            border-bottom: none;
            padding: 5px 8px;
            font-size: 11px;
        }

        .summary-row.total td {
            border-top: 1px solid #222;
            border-bottom: 2px solid #222;
            background-color: #f4f6f8;
            font-size: 12px;
            font-weight: bold;
            color: #111;
        }

        .signature-section {
            margin-top: 40px;
            width: 100%;
            page-break-inside: avoid;   /* tanda tangan tidak terpisah ke halaman berikutnya */
        }

        .signature-table {
            width: 100%;
            border: none;
        }

        .signature-table td {
            border: none;
            text-align: center;
            width: 50%;
            vertical-align: bottom;
            padding: 0;
        }

        .signature-box {
            display: inline-block;
            width: 250px;
        }

        .signature-name {
            font-weight: bold;
            border-top: 1px solid #888;
            padding-top: 5px;
            width: 80%;
            margin: 0 auto;
        }

        @include('pdf.partials.compact-sales-doc')
    </style>
</head>

<body>

    <table class="header-table">
        <tr>
            <td style="width: 70%;">
                @php $kop = app(\App\Services\DocumentPrintBuilder::class)->company($saleOrder->cabang, true); @endphp
                <div class="company-name">{{ $kop['name'] }}</div>
                <div class="company-info">
                    @foreach ($kop['lines'] as $kopLine){{ $kopLine }}<br>@endforeach
                </div>
            </td>
            <td class="right">
                <div class="logo" style="font-size:18px;font-weight:800;letter-spacing:-0.02em;color:#0f172a;">Lima<span style="color:#64748b;">5C</span> <span style="font-size:9px;font-weight:700;color:#334155;border:1px solid #cbd5e1;padding:1px 4px;border-radius:3px;">ERP</span></div>
            </td>
        </tr>
    </table>

    <div class="title-container">
        <div class="title">SALES ORDER</div>
    </div>

    <table class="info-table">
        <tr>
            <td class="label">No. SO</td>
            <td>: <strong>{{ $saleOrder->so_number }}</strong></td>
            <td class="label">Tanggal SO</td>
            <td>: {{ \Carbon\Carbon::parse($saleOrder->order_date)->locale('id')->format('d M Y') }}</td>
        </tr>
        <tr>
            <td class="label">Customer</td>
            <td>: <strong>{{ $saleOrder->customer->name ?? '-' }}</strong></td>
            <td class="label">Cabang</td>
            <td>: {{ $saleOrder->cabang->nama ?? '-' }}</td>
        </tr>
        <tr>
            <td class="label">TOP</td>
            <td>: {{ ($saleOrder->customer->tempo_kredit ?? 30) . ' hari' }}</td>
            <td class="label">Delivery</td>
            <td>: {{ \Carbon\Carbon::parse($saleOrder->delivery_date)->locale('id')->format('d M Y') }}</td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th class="center" style="width: 4%;">No</th>
                <th>Nama Barang</th>
                <th class="center" style="width: 7%;">Satuan</th>
                <th class="center" style="width: 6%;">Qty</th>
                <th class="right" style="width: 11%;">Harga Satuan</th>
                @unless ($hideDisc)
                <th class="right" style="width: 7%;">Disc (%)</th>
                @endunless
                @unless ($inklusif)
                <th class="center" style="width: 9%;">Tipe Pajak</th>
                <th class="right" style="width: 7%;">Tax (%)</th>
                <th class="right" style="width: 10%;">DPP</th>
                <th class="right" style="width: 8%;">PPN</th>
                @endunless
                <th class="right" style="width: 12%;">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @php
                $total = 0;
                $totalDpp = 0;
                $totalPpn = 0;
            @endphp
            @foreach ($saleOrder->saleOrderItem as $index => $item)
                @php
                    // Perhitungan baris tunggal (LineAmounts, kebijakan pembulatan D6) — sama dengan layar dan invoice
                    $taxType = \App\Services\TaxService::normalizeType($item->tipe_pajak ?? 'PPN Excluded');
                    $taxResult = \App\Support\LineAmounts::calculate($item->quantity, $item->unit_price, $item->discount, (float) $item->tax, $taxType);
                    $itemDpp = $taxResult['dpp'];
                    $taxAmount = $taxResult['ppn'];
                    $subtotal = $taxResult['total'];

                    $total += $subtotal;
                    $totalDpp += $itemDpp;
                    $totalPpn += $taxAmount;
                @endphp
                <tr>
                    <td class="center">{{ $index + 1 }}</td>
                    <td>({{ $item->product->sku }}) {{ $item->product->name }}</td>
                    <td class="center">{{ $item->product->uom->name ?? '-' }}</td>
                    <td class="center">{{ number_format($item->quantity, 0, ',', '.') }}</td>
                    <td class="right">{{ $formatMoney($inklusif ? $inclusiveUnit($item->quantity, $hideDisc ? 0 : $item->discount, $subtotal) : ($hideDisc ? (float) $item->unit_price * (1 - (float) $item->discount / 100) : $item->unit_price)) }}</td>
                    @unless ($hideDisc)
                    <td class="right">{{ number_format($item->discount, 2, ',', '.') }}%</td>
                    @endunless
                    @unless ($inklusif)
                    <td class="center">{{ $taxType }}</td>
                    <td class="right">{{ number_format($item->tax, 2, ',', '.') }}%</td>
                    <td class="right">{{ $formatMoney($itemDpp) }}</td>
                    <td class="right">{{ $formatMoney($taxAmount) }}</td>
                    @endunless
                    <td class="right">{{ $formatMoney($subtotal) }}</td>
                </tr>
            @endforeach

            {{-- Summary Rows --}}
            @php $sumSpan = ($inklusif ? 6 : 10) - ($hideDisc ? 1 : 0); @endphp
            @unless ($inklusif)
            <tr class="summary-row">
                <td colspan="{{ $sumSpan }}" class="right"><strong>DPP (Dasar Pengenaan Pajak)</strong></td>
                <td class="right"><strong>{{ $formatMoney($totalDpp) }}</strong></td>
            </tr>
            <tr class="summary-row">
                <td colspan="{{ $sumSpan }}" class="right"><strong>PPN (Pajak Pertambahan Nilai)</strong></td>
                <td class="right"><strong>{{ $formatMoney($totalPpn) }}</strong></td>
            </tr>
            @endunless
            @php
                $shippingCost = (float) ($saleOrder->shipping_cost ?? 0);
                $grandTotal = $total + $shippingCost;
            @endphp
            @if ($shippingCost > 0)
                <tr class="summary-row">
                    <td colspan="{{ $sumSpan }}" class="right"><strong>Ongkos Kirim</strong></td>
                    <td class="right"><strong>{{ $formatMoney($shippingCost) }}</strong></td>
                </tr>
            @endif
            <tr class="summary-row total">
                <td colspan="{{ $sumSpan }}" class="right">GRAND TOTAL{{ $shippingCost > 0 ? ' (termasuk Ongkos Kirim)' : '' }}</td>
                <td class="right">{{ $formatMoney($grandTotal) }}</td>
            </tr>
        </tbody>
    </table>

    <div style="margin-top: {{ ($paper ?? 'a4') === 'a5' ? '4px; font-size: 8.5px' : '6px; font-size: 9.5px' }};">
        <strong>Terbilang:</strong> <em>{{ \App\Http\Controllers\HelperController::terbilang($grandTotal) }} Rupiah</em>
    </div>

    <div class="signature-section">
        <table class="signature-table">
            <tr>
                <td>
                    <div class="signature-box">
                        <p style="margin-bottom: 10px;">
                            Jakarta, {{ \Carbon\Carbon::parse($saleOrder->approve_at ?? now())->locale('id')->format('d M Y') }}<br>
                            Hormat kami,
                        </p>
                        <div style="height: {{ ($paper ?? 'a4') === 'a5' ? '36px; margin: 4px 0' : '48px; margin: 6px 0' }};"></div>
                        <div class="signature-name">
                            {{ $kop['name'] }}
                        </div>
                    </div>
                </td>
                <td>
                    <div class="signature-box">
                        <p style="margin-bottom: 10px;">Disetujui Oleh,</p>
                        <div style="height: {{ ($paper ?? 'a4') === 'a5' ? '36px; margin: 4px 0' : '48px; margin: 6px 0' }};"></div>
                        <div class="signature-name">
                            {{ $saleOrder->customer->name ?? 'Customer' }}
                        </div>
                    </div>
                </td>
            </tr>
        </table>
    </div>

</body>

</html>