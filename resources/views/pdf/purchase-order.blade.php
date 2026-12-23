<!DOCTYPE html>
<html lang="en">

<head>
    @php
        $purchaseOrder->loadMissing(['purchaseOrderItem.currency', 'purchaseOrderCurrency.currency']);

        $headerCurrencyId =
            $purchaseOrder->purchaseOrderCurrency->first()?->currency_id ??
            $purchaseOrder->purchaseOrderItem->first()?->currency_id;
        $isImport = (bool) ($purchaseOrder->is_import ?? false);

        $formatMoney = function (float $amount, ?int $currencyId) {
            $currency = $currencyId ? \App\Models\Currency::find($currencyId) : null;
            $symbol = $currency?->symbol ?: \App\Support\CurrencyConversionResolver::resolveSymbol($currencyId);
            $decimals = strtoupper((string) ($currency?->code ?? '')) === 'IDR' ? 0 : 2;

            return $symbol .
                ' ' .
                number_format($amount, $decimals, $decimals === 0 ? ',' : '.', $decimals === 0 ? '.' : ',');
        };

        // TOP / credit term is the payment term; expected date remains the logistics date.
        $topType = strtolower(trim((string) ($purchaseOrder->top_type ?? '')));
        $tempoHutang = (int) ($purchaseOrder->tempo_hutang ?? ($purchaseOrder->supplier->tempo_hutang ?? 0));
        if ($topType === '') {
            $topType = $tempoHutang > 0 ? 'credit_days' : 'cod';
        }
        $topLabel = match ($topType) {
            'advance_before_delivery' => 'Advance Before Delivery (Bayar di Muka)',
            'deposit_balance' => 'Deposit + Pelunasan',
            'credit_days' => 'Kredit ' . ($tempoHutang > 0 ? "{$tempoHutang} hari" : 'hari'),
            default => 'COD (Cash on Delivery)',
        };
        $jatuhTempoDate =
            $topType === 'credit_days' && $tempoHutang > 0
                ? \Carbon\Carbon::parse($purchaseOrder->order_date)->addDays($tempoHutang)->format('d/m/Y')
                : '-';
    @endphp
    @php
        // Kertas mengikuti isi (App\Support\AdaptivePaper, sama dengan Invoice & Surat Jalan): A5 landscape bila muat,
        // selain itu A4 portrait berlanjut dengan judul kolom berulang. Ramah dot matrix: hitam pekat, tanpa latar abu-abu.
        $paper = $paper ?? 'a4';
        $isA5 = $paper === 'a5';
        $fs = $isA5 ? 7.5 : 8.5;
    @endphp
    <style>
        @page { margin: {{ $isA5 ? '7mm 8mm' : '10mm 11mm 14mm' }}; }
        body { font-family: "DejaVu Sans", Arial, sans-serif; margin: 0; padding: 0; font-size: {{ $fs }}pt; line-height: 1.25; color: #000; }
        table { border-collapse: collapse; }
        .header-table { width: 100%; }
        .header-table td { border: none; padding: 0; vertical-align: top; }
        .company-name { font-size: {{ $isA5 ? 11 : 13 }}pt; font-weight: bold; }
        .company-info { font-size: {{ $fs - 0.5 }}pt; }
        .doc-title { font-size: {{ $isA5 ? 13 : 16 }}pt; font-weight: bold; letter-spacing: 1px; text-align: right; white-space: nowrap; }
        .doc-number { font-size: {{ $fs + 1 }}pt; font-weight: bold; text-align: right; }
        .rule { border-bottom: 1.5px solid #000; margin: {{ $isA5 ? '3px 0 4px' : '5px 0 7px' }}; }
        .info-table { width: 100%; margin-bottom: {{ $isA5 ? '4px' : '7px' }}; }
        .info-table td { border: none; padding: 0 4px 1px 0; vertical-align: top; }
        .info-table td.label { font-weight: bold; white-space: nowrap; width: 1%; }
        .items-table { width: 100%; margin-bottom: {{ $isA5 ? '4px' : '8px' }}; font-size: 7pt; }
        .items-table thead { display: table-header-group; }
        .items-table tr { page-break-inside: avoid; }
        .items-table th { border-top: 1px solid #000; border-bottom: 1px solid #000; padding: {{ $isA5 ? '2px 2px' : '3px 3px' }}; font-weight: bold; text-align: left; vertical-align: bottom; }
        .items-table td { border-bottom: 0.5px solid #000; padding: {{ $isA5 ? '2px 2px' : '3px 3px' }}; vertical-align: top; }
        .items-table td.right { white-space: nowrap; }
        .right { text-align: right !important; }
        .center { text-align: center !important; }
        .summary-row td { border-bottom: none; padding: 1px 2px; }
        .summary-row.total td { border-top: 1.5px solid #000; font-weight: bold; font-size: {{ $fs + 1 }}pt; }
        .asset-table { width: 100%; margin-top: 4px; }
        .asset-table th, .asset-table td { padding: 2px 3px; border-bottom: 0.5px solid #000; font-size: {{ $fs - 0.5 }}pt; }
        .asset-table th { border-top: 1px solid #000; border-bottom: 1px solid #000; text-align: left; }
        .signature-section { margin-top: {{ $isA5 ? '6px' : '12px' }}; width: 100%; page-break-inside: avoid; }
        .signature-table { width: 100%; }
        .signature-table td { border: none; text-align: center; width: 50%; vertical-align: bottom; padding: 0 6px; }
        .signature-img { height: {{ $isA5 ? 40 : 55 }}px; margin: 2px 0; }
        .signature-space { height: {{ $isA5 ? 40 : 55 }}px; }
        .signature-name { font-weight: bold; border-top: 1px solid #000; padding-top: 2px; margin: 0 20px; }
        .small { font-size: {{ $fs - 1 }}pt; }
    </style>
</head>

<body>

    <table class="header-table">
        <tr>
            <td style="width: 62%;">
                @php $kop = app(\App\Services\DocumentPrintBuilder::class)->company($purchaseOrder->cabang, false); @endphp
                <div class="company-name">{{ $kop['name'] }}</div>
                <div class="company-info">@foreach ($kop['lines'] as $kopLine)@if (! $loop->first) · @endif<span style="white-space: nowrap;">{{ $kopLine }}</span>@endforeach</div>
            </td>
            <td>
                <div class="doc-title">PURCHASE ORDER</div>
                <div class="doc-number">{{ $purchaseOrder->po_number }}</div>
            </td>
        </tr>
    </table>
    <div class="rule"></div>

    @if ($isImport)
        <div class="small" style="margin-bottom: 3px; font-style: italic;">
            * Transaksi impor diringkas pada PO. Breakdown fiskal lengkap ditampilkan pada dokumen Purchase Invoice.
        </div>
    @endif

    <table class="info-table">
        <tr>
            <td class="label">No. PO</td>
            <td>: <strong>{{ $purchaseOrder->po_number }}</strong></td>
            <td class="label">Tanggal PO</td>
            <td>: {{ \Carbon\Carbon::parse($purchaseOrder->order_date)->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <td class="label">Supplier</td>
            <td>: <strong>{{ $purchaseOrder->supplier->perusahaan }}</strong><br>
                <span style="padding-left: 8px;">{{ $purchaseOrder->supplier->address }}</span>
            </td>
            <td class="label">Tanggal Diharapkan</td>
            <td>: {{ $purchaseOrder->expected_date ? \Carbon\Carbon::parse($purchaseOrder->expected_date)->format('d/m/Y') : '-' }}</td>
        </tr>
        <tr>
            <td class="label">Term of Payment</td>
            <td>: {{ $topLabel }}</td>
            <td class="label">Cabang</td>
            <td>: {{ $purchaseOrder->cabang->nama ?? '-' }}</td>
        </tr>
        <tr>
            <td class="label">Tipe Order</td>
            <td>: {{ $purchaseOrder->is_asset ? 'Asset' : 'Non Asset' }}</td>
            <td class="label">Rekening Supplier</td>
            <td>: {{ ($purchaseOrder->supplier && ($purchaseOrder->supplier->nama_bank || $purchaseOrder->supplier->nomor_rekening)) ? trim(($purchaseOrder->supplier->nama_bank ?? '') . ' - ' . ($purchaseOrder->supplier->nomor_rekening ?? '') . ($purchaseOrder->supplier->nama_rekening ? ' (a/n ' . $purchaseOrder->supplier->nama_rekening . ')' : '')) : '-' }}</td>
        </tr>
        @if (filled($purchaseOrder->note))
        {{-- Keterangan (opsional) dari form PO ikut tercetak (Ko Handy 21 Des 2026) --}}
        <tr>
            <td class="label">Keterangan</td>
            <td colspan="3">: {!! nl2br(e($purchaseOrder->note)) !!}</td>
        </tr>
        @endif
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th class="center" style="width: 3%;">No</th>
                <th style="width: 18%;">Nama Barang</th>
                <th class="right" style="width: 5%;">Qty</th>
                <th style="width: 5%;">Sat.</th>
                <th class="right" style="width: 10%;">Harga Satuan</th>
                <th class="right" style="width: 9%;">Disc</th>
                @unless ($isImport)
                    <th style="width: 7%;">Pajak</th>
                    <th class="right" style="width: 10%;">Harga Jual (DPP)</th>
                    <th class="right" style="width: 10%;">DPP Nilai Lain</th>
                    <th class="right" style="width: 9%;">PPN</th>
                @endunless
                <th class="right" style="width: 11%;">Total</th>
            </tr>
        </thead>
        <tbody>
            @php
                $grandTotal = 0;
                $totalBruto = 0;
                $totalDiskon = 0;
                $totalAfterDiskon = 0;
                $totalDPP = 0;
                $totalDppNilaiLain = 0;
                $totalPPN = 0;
                $hasNilaiLain = false;
                $hasOtherTax = false;
                $taxTypesSeen = [];
            @endphp
            @foreach ($purchaseOrder->purchaseOrderItem as $index => $item)
                @php
                    $quantity = (float) $item->quantity;
                    $unitPrice = (float) $item->unit_price;
                    $discount = (float) $item->discount; // stored as %
                    $taxRate = (float) $item->tax; // stored as %
                    $taxType = \App\Services\TaxService::normalizeType($item->tipe_pajak);
                    $lineCurrencyId = $item->currency_id ?? $headerCurrencyId;

                    $bruto = $quantity * $unitPrice;
                    $discountAmount = $bruto * ($discount / 100.0);
                    $afterDiscount = $bruto - $discountAmount;

                    // Sama dengan total PO (hitungSubtotal → LineAmounts): tarif 12% atas DPP Nilai Lain 11/12 (PMK 131/2024)
                    $taxResult = \App\Support\LineAmounts::calculate(1, $afterDiscount, 0, $taxRate, $taxType);
                    $itemDPP = $taxResult['dpp'];
                    $itemPPN = $taxResult['ppn'];
                    $itemTotal = $taxResult['total'];
                    // PMK 131/2024: barang non-mewah (tarif 11% / 12%) disajikan seperti Faktur Pajak —
                    // Tax 12% × DPP Nilai Lain (11/12 × Harga Jual). Nilai PPN tidak berubah (= 11% × Harga Jual).
                    $isNilaiLain = $taxType !== 'Non Pajak' && in_array(round($taxRate, 2), [11.0, 12.0], true);
                    $displayRate = $isNilaiLain ? 12.0 : $taxRate;
                    $itemDppNilaiLain = $isNilaiLain ? round($itemDPP * 11 / 12, 2) : null;

                    $summaryBruto =
                        $headerCurrencyId && $lineCurrencyId !== $headerCurrencyId
                            ? (float) \App\Support\CurrencyConversionResolver::convertBetweenCurrencies(
                                $bruto,
                                $lineCurrencyId,
                                $headerCurrencyId,
                            )
                            : $bruto;
                    $summaryDiskon =
                        $headerCurrencyId && $lineCurrencyId !== $headerCurrencyId
                            ? (float) \App\Support\CurrencyConversionResolver::convertBetweenCurrencies(
                                $discountAmount,
                                $lineCurrencyId,
                                $headerCurrencyId,
                            )
                            : $discountAmount;
                    $summaryAfterDiskon =
                        $headerCurrencyId && $lineCurrencyId !== $headerCurrencyId
                            ? (float) \App\Support\CurrencyConversionResolver::convertBetweenCurrencies(
                                $afterDiscount,
                                $lineCurrencyId,
                                $headerCurrencyId,
                            )
                            : $afterDiscount;
                    $summaryDpp =
                        $headerCurrencyId && $lineCurrencyId !== $headerCurrencyId
                            ? (float) \App\Support\CurrencyConversionResolver::convertBetweenCurrencies(
                                $itemDPP,
                                $lineCurrencyId,
                                $headerCurrencyId,
                            )
                            : $itemDPP;
                    $summaryPpn =
                        $headerCurrencyId && $lineCurrencyId !== $headerCurrencyId
                            ? (float) \App\Support\CurrencyConversionResolver::convertBetweenCurrencies(
                                $itemPPN,
                                $lineCurrencyId,
                                $headerCurrencyId,
                            )
                            : $itemPPN;
                    $summaryTotal =
                        $headerCurrencyId && $lineCurrencyId !== $headerCurrencyId
                            ? (float) \App\Support\CurrencyConversionResolver::convertBetweenCurrencies(
                                $itemTotal,
                                $lineCurrencyId,
                                $headerCurrencyId,
                            )
                            : $itemTotal;

                    $totalBruto += $bruto;
                    $totalDiskon += $discountAmount;
                    $totalAfterDiskon += $afterDiscount;
                    $totalDPP += $itemDPP;
                    $totalDppNilaiLain += $itemDppNilaiLain ?? 0;
                    $hasOtherTax = ($hasOtherTax ?? false) || (! $isNilaiLain && $itemPPN > 0);
                    $hasNilaiLain = $hasNilaiLain || $isNilaiLain;
                    $taxTypesSeen[$taxType] = true;
                    $totalPPN += $itemPPN;
                    $grandTotal += $itemTotal;
                @endphp
                <tr>
                    <td class="center">{{ $index + 1 }}</td>
                    <td>({{ $item->product->sku }}) {{ $item->product->name }}</td>
                    <td class="right">{{ number_format($quantity, 0, ',', '.') }}</td>
                    <td>{{ $item->product->uom->name ?? '-' }}</td>
                    <td class="right">{{ $formatMoney($unitPrice, $lineCurrencyId) }}</td>
                    <td class="right">@if ($discount > 0){{ number_format($discount, 2, ',', '.') }}%<br>{{ $formatMoney($discountAmount, $lineCurrencyId) }}@else - @endif</td>
                    @unless ($isImport)
                        <td>{{ $taxType }}<br>{{ number_format($displayRate, 2, ',', '.') }}%</td>
                        <td class="right">{{ $formatMoney($itemDPP, $lineCurrencyId) }}</td>
                        <td class="right">{{ $itemDppNilaiLain !== null ? $formatMoney($itemDppNilaiLain, $lineCurrencyId) : '-' }}</td>
                        <td class="right">{{ $formatMoney($itemPPN, $lineCurrencyId) }}</td>
                    @endunless
                    <td class="right">{{ $formatMoney($itemTotal, $lineCurrencyId) }}</td>
                </tr>
            @endforeach

            {{-- Summary Breakdown --}}
            <tr class="summary-row">
                <td colspan="{{ $isImport ? 6 : 10 }}" class="right">Subtotal Bruto</td>
                <td class="right">{{ $formatMoney($totalBruto, $headerCurrencyId) }}</td>
            </tr>
            <tr class="summary-row">
                <td colspan="{{ $isImport ? 6 : 10 }}" class="right">Total Diskon</td>
                <td class="right">({{ $formatMoney($totalDiskon, $headerCurrencyId) }})</td>
            </tr>
            <tr class="summary-row">
                @php
                    $subLabel = match (true) {
                        $isImport => '',
                        array_keys($taxTypesSeen) === ['Inklusif'] => ' (termasuk PPN)',
                        array_keys($taxTypesSeen) === ['Eksklusif'] => ' (belum termasuk PPN)',
                        default => '',
                    };
                @endphp
                <td colspan="{{ $isImport ? 6 : 10 }}" class="right">Sub Total setelah diskon{{ $subLabel }}</td>
                <td class="right">{{ $formatMoney($totalAfterDiskon, $headerCurrencyId) }}</td>
            </tr>
            @unless ($isImport)
                {{-- Urutan seperti Faktur Pajak: Harga Jual (tanpa PPN) → DPP Nilai Lain → PPN 12% → Grand Total --}}
                <tr class="summary-row">
                    <td colspan="10" class="right">Harga Jual / DPP (tanpa PPN)</td>
                    <td class="right">{{ $formatMoney($totalDPP, $headerCurrencyId) }}</td>
                </tr>
                @if ($hasNilaiLain)
                    <tr class="summary-row">
                        <td colspan="10" class="right">DPP Nilai Lain (11/12 × Harga Jual{{ $hasOtherTax ? ', barang tarif 12%' : '' }})</td>
                        <td class="right">{{ $formatMoney($totalDppNilaiLain, $headerCurrencyId) }}</td>
                    </tr>
                @endif
                <tr class="summary-row">
                    <td colspan="10" class="right">{{ $hasNilaiLain && ! $hasOtherTax ? 'PPN 12% × DPP Nilai Lain' : 'PPN' }}</td>
                    <td class="right">{{ $formatMoney($totalPPN, $headerCurrencyId) }}</td>
                </tr>
            @endunless
            <tr class="summary-row total">
                <td colspan="{{ $isImport ? 6 : 10 }}" class="right">GRAND TOTAL</td>
                <td class="right">{{ $formatMoney($grandTotal, $headerCurrencyId) }}</td>
            </tr>
        </tbody>
    </table>

    @if ($purchaseOrder->is_asset)
        <div style="margin-top: 6px; page-break-inside: avoid;">
            <div style="font-weight: bold;">INFORMASI ASET</div>
            <table class="asset-table">
                <thead>
                    <tr>
                        <th class="center" style="width: 5%;">No</th>
                        <th>Nama Aset</th>
                        <th class="right">Nilai Perolehan</th>
                        <th class="center">Umur Manfaat (Thn)</th>
                        <th class="right">Nilai Sisa</th>
                        <th>COA Aset</th>
                        <th>COA Akumulasi Depresiasi</th>
                        <th>COA Beban Depresiasi</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($purchaseOrder->assets as $index => $asset)
                        <tr>
                            <td class="center">{{ $index + 1 }}</td>
                            <td>{{ $asset->name }}</td>
                            <td class="right">Rp.{{ number_format($asset->purchase_cost, 0, ',', '.') }}</td>
                            <td class="center">{{ $asset->useful_life_years }}</td>
                            <td class="right">Rp.{{ number_format($asset->salvage_value, 0, ',', '.') }}</td>
                            <td>({{ $asset->assetCoa->code }}) {{ $asset->assetCoa->name }}</td>
                            <td>({{ $asset->accumulatedDepreciationCoa->code }}) {{ $asset->accumulatedDepreciationCoa->name }}</td>
                            <td>({{ $asset->depreciationExpenseCoa->code }}) {{ $asset->depreciationExpenseCoa->name }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <div class="signature-section">
        @php
            // Tanda tangan digital tersimpan di dokumen; PO lama tanpa catatan memakai tanda tangan akun pembuat / penyetuju
            $poSig = function (string $role, $user) use ($purchaseOrder) {
                $sig = $purchaseOrder->signatureFor($role);
                $img = $sig?->imagePath();
                if (! $sig && $user?->signature && is_file($p = storage_path('app/public/' . ltrim($user->signature, '/')))) {
                    $img = $p;
                }

                return ['img' => $img, 'name' => $sig?->signer_name ?? $user?->name, 'at' => $sig?->signed_at];
            };
            $made = $poSig('created', $purchaseOrder->createdBy);
            $ok = $poSig('approved', $purchaseOrder->status === 'draft' ? null : $purchaseOrder->approvedBy);
        @endphp
        <table class="signature-table">
            <tr>
                @foreach ([['Dibuat Oleh,', $made, 'Staff Purchasing'], ['Disetujui Oleh,', $ok, 'Direktur']] as [$label, $s, $fallback])
                    <td>
                        <div>{{ $label }}</div>
                        @if ($s['img'])
                            <img src="{{ $s['img'] }}" class="signature-img" alt="">
                        @else
                            <div class="signature-space"></div>
                        @endif
                        <div class="signature-name">{{ $s['name'] ?? $fallback }}</div>
                        @if ($s['at'])
                            <div class="small">Ditandatangani digital {{ $s['at']->translatedFormat('d M Y H:i') }}</div>
                        @endif
                    </td>
                @endforeach
            </tr>
        </table>
    </div>

</body>

</html>
