<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Delivery Order - PT. Starmed Tunggal Indonesia</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            font-size: 12px;
            color: #000;
        }

        .header {
            text-align: center;
        }

        .logo {
            height: 60px;
        }

        .title {
            font-size: 18px;
            font-weight: bold;
            text-decoration: underline;
            margin-top: 5px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
        }

        th,
        td {
            border: 1px solid #333;
            padding: 5px;
            text-align: left;
        }

        .sign {
            text-align: center;
            margin-top: 50px;
        }
    </style>
</head>

<body>

    @php $doc = $doc ?? app(\App\Services\DocumentPrintBuilder::class)->deliveryOrder($deliveryOrder); @endphp
    @include('pdf.partials.watermark')
    @include('pdf.partials.company-header')
    @include('pdf.partials.doc-meta')

    <br>

    <h4>Detail Barang:</h4>
    {{-- Dokumen gudang/pengiriman: tanpa harga, diskon, pajak atau total (Ko Handy 9 Des 2026). Nilai uang hanya di SO & invoice. --}}
    <table>
        <thead>
            <tr>
                <th>No</th>
                <th>Nama Barang</th>
                <th>Qty</th>
                <th>Satuan</th>
                <th>Keterangan</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($deliveryOrder->deliveryOrderItem as $index => $item)
            <tr>
                <td>{{ $index + 1 }}</td>
                <td>({{ $item->product->sku }}) {{ $item->product->name }}</td>
                <td>{{ rtrim(rtrim(number_format((float) $item->quantity, 4, ',', '.'), '0'), ',') }}</td>
                <td>{{ $item->product->uom->abbreviation ?? $item->product->uom->name ?? '-' }}</td>
                <td>{{ $item->reason }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    @include('pdf.partials.signature-block')

    <div style="margin-top: 16px; font-size: 9px; color: #666; text-align: center;">
        Dicetak {{ $doc['printed_at'] }}@if ($doc['printed_by']) oleh {{ $doc['printed_by'] }}@endif
    </div>

</body>

</html>