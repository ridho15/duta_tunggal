<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice {{ $invoice->invoice_number }}</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 15mm 20mm;
            @bottom-right {
                content: "Hal. " counter(page) " dari " counter(pages);
                font-size: 9pt;
                color: #666;
            }
        }

        body {
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 20px;
            font-size: 12px;
            line-height: 1.4;
        }

        .header {
            border-bottom: 2px solid #333;
            padding-bottom: 20px;
            margin-bottom: 30px;
        }

        .company-info {
            float: left;
            width: 50%;
        }

        .invoice-title {
            float: right;
            width: 50%;
            text-align: right;
        }

        .invoice-title h1 {
            color: #333;
            font-size: 32px;
            margin: 0;
        }

        .invoice-details {
            clear: both;
            margin: 30px 0;
        }

        .customer-info {
            float: left;
            width: 50%;
        }

        .invoice-info {
            float: right;
            width: 50%;
            text-align: right;
        }

        .invoice-table {
            width: 100%;
            border-collapse: collapse;
            margin: 30px 0;
            clear: both;
        }

        .invoice-table th,
        .invoice-table td {
            border: 1px solid #ddd;
            padding: 8px;
            text-align: left;
        }

        .invoice-table th {
            background-color: #f5f5f5;
            font-weight: bold;
        }

        .text-right {
            text-align: right;
        }

        .text-center {
            text-align: center;
        }

        .totals-section {
            float: right;
            width: 40%;
            margin-top: 20px;
        }

        .totals-table {
            width: 100%;
            border-collapse: collapse;
        }

        .totals-table td {
            padding: 8px;
            border-bottom: 1px solid #ddd;
        }

        .totals-table .total-row {
            font-weight: bold;
            border-top: 2px solid #333;
            background-color: #f5f5f5;
        }

        .footer {
            clear: both;
            margin-top: 50px;
            padding-top: 20px;
            border-top: 1px solid #ddd;
            font-size: 10px;
            text-align: center;
        }

        .clearfix::after {
            content: "";
            display: table;
            clear: both;
        }

        .rupiah {
            font-family: monospace;
        }
    </style>
</head>

<body>
    @php
        $supplier = $invoice->supplier ?? $invoice->fromModel->supplier;
        $effectivePpnRate = (float) ($invoice->effective_ppn_rate ?? $invoice->ppn_rate ?? 0);
        $ppnAmount = (float) ($invoice->ppn_amount ?? (($invoice->dpp ?? $invoice->subtotal) * $effectivePpnRate / 100));
        $isImport = (bool) ($invoice->fromModel->is_import ?? false);

        $importFeeTotals = [
            'pph' => (float) ($invoice->pph22_amount ?? 0),
            'bea_masuk' => (float) ($invoice->bea_masuk_amount ?? 0),
            'other' => 0.0,
        ];

        foreach ((array) ($invoice->other_fee ?? []) as $fee) {
            $name = strtolower(trim((string) ($fee['name'] ?? '')));
            $amount = (float) ($fee['amount'] ?? 0);

            if ($amount <= 0) {
                continue;
            }

            if (preg_match('/\bpph\b|pph\s*22/', $name) || preg_match('/bea masuk|customs|bm|import duty|cukai/', $name)) {
                continue;
            }

            $importFeeTotals['other'] += $amount;
        }

        $importTotal = (float) ($invoice->dpp ?? $invoice->subtotal ?? 0)
            + $ppnAmount
            + $importFeeTotals['pph']
            + $importFeeTotals['bea_masuk']
            + $importFeeTotals['other'];
    @endphp

    <div class="header clearfix">
        <div class="company-info">
            @php $kop = app(\App\Services\DocumentPrintBuilder::class)->company($invoice->cabang, true); @endphp
            <h2>{{ $kop['name'] }}</h2>
            <p>@foreach ($kop['lines'] as $kopLine){{ $kopLine }}<br>@endforeach</p>
            @if($kop['branch'])
            <p style="margin-top: 10px; font-size: 11px; color: #666;">
                <strong>Cabang: {{ $kop['branch'] }}</strong>
            </p>
            @endif
        </div>
        <div class="invoice-title">
            <h1>INVOICE PEMBELIAN</h1>
            <p><strong>No. Invoice:</strong> {{ $invoice->invoice_number }}</p>
            <p><strong>Tanggal:</strong> {{ \Carbon\Carbon::parse($invoice->invoice_date)->locale('id')->format('d M Y') }}</p>
        </div>
    </div>

    <div class="invoice-details clearfix">
        <div class="customer-info">
            <h3>Supplier:</h3>
            <p><strong>{{ $invoice->supplier_name ?? $supplier?->perusahaan ?? 'N/A' }}</strong><br>
                @if($supplier?->perusahaan)
                {{ $supplier->perusahaan }}<br>
                @endif
                {{ $supplier?->address ?? '' }}<br>
                @if($supplier?->phone)
                Telp: {{ $supplier->phone }}<br>
                @endif
                @if($supplier?->email)
                Email: {{ $supplier->email }}
                @endif
            </p>
        </div>
        <div class="invoice-info">
            <table>
                <tr>
                    <td><strong>No. PO:</strong></td>
                    <td>{{ $invoice->fromModel->po_number ?? 'N/A' }}</td>
                </tr>
                <tr>
                    <td><strong>Tanggal Invoice:</strong></td>
                    <td>{{ \Carbon\Carbon::parse($invoice->invoice_date)->locale('id')->format('d M Y') }}</td>
                </tr>
                <tr>
                    <td><strong>Jatuh Tempo:</strong></td>
                    <td>{{ \Carbon\Carbon::parse($invoice->due_date)->locale('id')->format('d M Y') }}</td>
                </tr>
                <tr>
                    <td><strong>Status:</strong></td>
                    <td>{{ \App\Models\Invoice::STATUS_LABELS[$invoice->status] ?? ucfirst($invoice->status) }}</td>
                </tr>
            </table>
        </div>
    </div>

    <table class="invoice-table">
        <thead>
            <tr>
                <th class="text-left">SKU</th>
                <th class="text-left">Produk</th>
                <th class="text-center">Qty</th>
                <th class="text-right">Harga Satuan</th>
                <th class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoice->invoiceItem as $item)
            <tr>
                <td class="text-left">{{ $item->product->sku ?? 'N/A' }}</td>
                <td class="text-left">{{ $item->product->name ?? 'N/A' }}</td>
                <td class="text-center">{{ number_format($item->quantity, 2, ',', '.') }}</td>
                <td class="text-right rupiah">Rp {{ number_format($item->price, 0, ',', '.') }}</td>
                <td class="text-right rupiah">Rp {{ number_format($item->total, 0, ',', '.') }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    {{-- Purchase Receipts Information --}}
    @if($invoice->purchase_receipts && is_array($invoice->purchase_receipts) && count($invoice->purchase_receipts) > 0)
    <div style="margin: 20px 0; clear: both;">
        <h4 style="margin-bottom: 10px; color: #333;">Purchase Receipts Terkait:</h4>
        <div style="font-size: 11px; color: #666;">
            @php
                $receipts = \App\Models\PurchaseReceipt::whereIn('id', $invoice->purchase_receipts)->get();
            @endphp
            @foreach($receipts as $receipt)
            <div style="margin-bottom: 5px;">
                • {{ $receipt->receipt_number }} - {{ \Carbon\Carbon::parse($receipt->receipt_date)->format('d/m/Y') }}
            </div>
            @endforeach
        </div>
    </div>
    @endif

    @if($isImport)
    <div style="margin: 20px 0; clear: both;">
        <h4 style="margin-bottom: 10px; color: #333;">Breakdown Impor</h4>
        <table class="totals-table">
            <tr>
                <td>DPP:</td>
                <td class="text-right rupiah">Rp {{ number_format($invoice->dpp ?? $invoice->subtotal, 0, ',', '.') }}</td>
            </tr>
            <tr>
                <td>PPN {{ number_format($effectivePpnRate, 2, ',', '.') }}%:</td>
                <td class="text-right rupiah">Rp {{ number_format($ppnAmount, 0, ',', '.') }}</td>
            </tr>
            <tr>
                <td>PPh 22:</td>
                <td class="text-right rupiah">Rp {{ number_format($importFeeTotals['pph'], 0, ',', '.') }}</td>
            </tr>
            <tr>
                <td>BEA MASUK:</td>
                <td class="text-right rupiah">Rp {{ number_format($importFeeTotals['bea_masuk'], 0, ',', '.') }}</td>
            </tr>
            @if($importFeeTotals['other'] > 0)
            <tr>
                <td>Biaya Impor Lainnya:</td>
                <td class="text-right rupiah">Rp {{ number_format($importFeeTotals['other'], 0, ',', '.') }}</td>
            </tr>
            @endif
            <tr class="total-row">
                <td><strong>TOTAL IMPOR:</strong></td>
                <td class="text-right rupiah"><strong>Rp {{ number_format($importTotal, 0, ',', '.') }}</strong></td>
            </tr>
        </table>
    </div>
    @endif

    <div class="totals-section">
        <table class="totals-table">
            <tr>
                <td>Subtotal:</td>
                <td class="text-right rupiah">Rp {{ number_format($invoice->subtotal, 0, ',', '.') }}</td>
            </tr>
            
            {{-- Biaya lain dari invoice --}}
            @if(!$isImport && $invoice->other_fee && is_array($invoice->other_fee))
                @foreach($invoice->other_fee as $fee)
                @php
                    $feeName = strtolower(trim((string) ($fee['name'] ?? '')));
                    if (preg_match('/\bpph\b|pph\s*22/', $feeName) || preg_match('/bea masuk|customs|bm|import duty|cukai/', $feeName)) {
                        continue;
                    }
                @endphp
                <tr>
                    <td>{{ $fee['name'] ?? 'Biaya Lain' }}:</td>
                    <td class="text-right rupiah">Rp {{ number_format($fee['amount'] ?? 0, 0, ',', '.') }}</td>
                </tr>
                @endforeach
            @endif
            
            {{-- PPN --}}
            @if(!$isImport && $invoice->ppn_rate > 0)
            <tr>
                <td>DPP:</td>
                <td class="text-right rupiah">Rp {{ number_format($invoice->dpp ?? $invoice->subtotal, 0, ',', '.') }}</td>
            </tr>
            {{-- DPP Nilai Lain = 11/12 × DPP; PPN 12% × Nilai Lain (efektif 11%), untuk Faktur Pajak --}}
            <tr>
                <td>DPP Nilai Lain (11/12):</td>
                <td class="text-right rupiah">Rp {{ number_format(($invoice->dpp ?? $invoice->subtotal) * 11 / 12, 0, ',', '.') }}</td>
            </tr>
            <tr>
                <td>PPN (12% × DPP Nilai Lain):</td>
                <td class="text-right rupiah">Rp {{ number_format($ppnAmount, 0, ',', '.') }}</td>
            </tr>
            @endif
            
            <tr class="total-row">
                <td><strong>TOTAL:</strong></td>
                <td class="text-right rupiah"><strong>Rp {{ number_format($isImport ? $importTotal : $invoice->total, 0, ',', '.') }}</strong></td>
            </tr>
        </table>
    </div>

    <div class="footer">
        <div style="text-align: left; margin-bottom: 20px;">
            <p><strong>Catatan:</strong></p>
            <p style="font-size: 11px; line-height: 1.5;">
                • Invoice ini dibuat berdasarkan Purchase Order No: {{ $invoice->fromModel->po_number ?? 'N/A' }}<br>
                • Pembayaran mohon ditransfer ke rekening:<br>
                  &nbsp;&nbsp;&nbsp;BCA: 123-456-7890 a/n PT. STARMED TUNGGAL INDONESIA<br>
                  &nbsp;&nbsp;&nbsp;BRI: 098-765-4321 a/n PT. STARMED TUNGGAL INDONESIA<br>
                • Pembayaran dianggap sah setelah diterima konfirmasi dari pihak kami
            </p>
        </div>

        <div style="text-align: center; margin-top: 30px;">
            <p><strong>Terima kasih atas kepercayaan Anda berbisnis dengan kami!</strong></p>
            <p style="margin-top: 20px;">
                Hormat kami,<br>
                <strong>PT. STARMED TUNGGAL INDONESIA</strong>
            </p>
        </div>
        
        <div style="text-align: center; margin-top: 40px; font-size: 10px; color: #666;">
            <p>Invoice ini dicetak otomatis dari sistem pada {{ \Carbon\Carbon::now()->format('d M Y H:i:s') }}</p>
        </div>
    </div>
</body>

</html>