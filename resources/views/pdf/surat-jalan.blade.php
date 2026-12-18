<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Surat Jalan {{ $doc['number'] }}</title>
    {{-- Format Surat Jalan (Ko Handy, Des 2026): kop + kotak "via ekspedisi", customer vs dikirim ke, ringkasan, barang per DO,
         kolom kuning diisi penerima, 3 tanda tangan, keterangan driver/resi. Tanpa harga. --}}
    @php
        // Kertas mengikuti isi (App\Support\AdaptivePaper): A5 landscape bila muat, selain itu A4 portrait (berlanjut).
        // Ramah dot matrix / kertas karbon: huruf hitam pekat, kolom isian penerima ditandai kotak bergaris (tanpa warna).
        $paper = $paper ?? 'a4';
        $isA5 = $paper === 'a5';
    @endphp
    <style>
        @page { margin: {{ $isA5 ? '7mm 8mm' : '10mm 11mm 14mm' }}; }
        body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: {{ $isA5 ? '8.5pt' : '9.5pt' }}; line-height: {{ $isA5 ? '1.15' : '1.25' }}; color: #000; }
        table { width: 100%; border-collapse: collapse; }
        .box { border: 1px solid #000; }
        .box-strong { border: 1.5px solid #000; }
        .pad { padding: {{ $isA5 ? '3px 6px' : '6px 8px' }}; }
        .company { font-size: {{ $isA5 ? '11pt' : '13pt' }}; font-weight: bold; letter-spacing: .3px; }
        .doc-title { font-size: {{ $isA5 ? '13pt' : '16pt' }}; font-weight: bold; }
        .doc-number { font-size: {{ $isA5 ? '9.5pt' : '10.5pt' }}; font-weight: bold; margin-top: 1px; }
        .via { border: 1.5px solid #000; padding: {{ $isA5 ? '2px 5px' : '4px 7px' }}; margin-top: {{ $isA5 ? '3px' : '6px' }}; font-weight: bold; }
        .label { font-size: {{ $isA5 ? '7.5pt' : '8pt' }}; font-weight: bold; letter-spacing: .3px; }
        .line { line-height: 1.35; }
        .info-value { font-size: {{ $isA5 ? '9pt' : '10pt' }}; font-weight: bold; margin-top: 1px; }
        .blank { display: inline-block; border-bottom: 1px solid #000; min-width: 90px; height: 11px; }
        .items thead { display: table-header-group; }
        .items th { border-top: 1px solid #000; border-bottom: 1px solid #000; padding: {{ $isA5 ? '2px 5px' : '4px 6px' }}; text-align: left; }
        .items td { padding: {{ $isA5 ? '2px 5px' : '3px 6px' }}; vertical-align: top; border-bottom: 0.5px solid #000; }
        .items tr { page-break-inside: avoid; }
        .items .do-row td { font-weight: bold; padding-top: {{ $isA5 ? '3px' : '6px' }}; }
        .items .fill { border: 1px solid #000; }
        .note { border: 1px solid #000; padding: {{ $isA5 ? '2px 6px' : '4px 8px' }}; font-size: {{ $isA5 ? '7.5pt' : '8.5pt' }}; }
        .sign td { width: 33.33%; vertical-align: top; padding: 0 {{ $isA5 ? '10px' : '18px' }}; }
        .sign .role { font-weight: bold; }
        .sign .hint { font-weight: normal; }
        .sign .hint { font-size: {{ $isA5 ? '7.5pt' : '8pt' }}; }
        .sign .space { height: {{ $isA5 ? '24px' : '50px' }}; }
        .sign .rule { border-top: 1px solid #000; padding-top: 2px; font-size: {{ $isA5 ? '7.5pt' : '8pt' }}; }
        .footer { border-top: 1px solid #000; margin-top: {{ $isA5 ? '5px' : '12px' }}; padding-top: 3px; font-size: {{ $isA5 ? '7.5pt' : '8pt' }}; line-height: 1.45; }
        .muted { color: #000; }
        .banner { border: 2px solid #000; text-align: center; font-weight: bold; padding: 3px; margin: 5px 0; }
        .banner.draft { border-style: dashed; }
        .num { text-align: right; }
        .end-block { page-break-inside: avoid; }
    </style>
</head>

<body>
    @php
        $phone = $doc['company']['phone'];
        $kop = trim(($doc['company']['address'] ?? '') . ($phone ? ' - Telp ' . $phone : ''), ' -');
        $isEkspedisi = $doc['delivery']['is_third_party'];
        $via = $doc['delivery']['method_label'] . ($isEkspedisi && filled($doc['delivery']['sender_name']) && $doc['delivery']['sender_name'] !== '-' ? ' / ' . $doc['delivery']['sender_name'] : '');
        $customerName = implode(', ', $doc['customers']) ?: '-';
        $receiver = trim(implode(', ', $doc['recipient_names']) . (! empty($doc['recipient_phones']) ? ' - ' . implode(', ', $doc['recipient_phones']) : ''), ' -');
        $driverName = $doc['delivery']['scheduled'] && $doc['delivery']['sender_name'] !== '-' && ! $isEkspedisi ? $doc['delivery']['sender_name'] : null;
        $plate = $doc['delivery']['scheduled'] && $doc['delivery']['vehicle'] !== '-' ? $doc['delivery']['vehicle'] : null;
        $no = 0;
    @endphp

    {{-- Kop --}}
    <table class="box-strong">
        <tr>
            <td class="pad" style="width: 62%; vertical-align: top;">
                <div class="company">{{ strtoupper($doc['company']['name']) }}</div>
                @if ($doc['company']['branch'])<div style="margin-top: 2px;">{{ $doc['company']['branch'] }}</div>@endif
                @if ($kop)<div style="margin-top: 2px;">{{ $kop }}</div>@endif
            </td>
            <td class="pad" style="vertical-align: top;">
                <div class="doc-title">SURAT JALAN</div>
                <div class="doc-number">{{ $doc['number'] }}</div>
                <div class="via">VIA {{ $isEkspedisi ? 'EKSPEDISI' : 'PENGIRIMAN' }} : &nbsp;{{ $via }}</div>
            </td>
        </tr>
    </table>

    @if ($doc['is_cancelled'])
        <div class="banner">
            DIBATALKAN, dokumen ini tidak berlaku
            @if ($doc['cancelled_at'])
                <br><span style="font-weight: normal;">Dibatalkan {{ $doc['cancelled_at'] }}@if ($doc['cancelled_by']) oleh {{ $doc['cancelled_by'] }}@endif @if ($doc['cancel_reason']) ({{ $doc['cancel_reason'] }})@endif</span>
            @endif
        </div>
    @elseif ($doc['is_draft'])
        <div class="banner draft">DRAFT, belum diterbitkan</div>
    @endif

    {{-- Customer vs dikirim ke --}}
    <table class="box" style="margin-top: {{ $isA5 ? 4 : 8 }}px;">
        <tr>
            <td class="pad line" style="width: 50%; vertical-align: top; border-right: 1px solid #000;">
                <div class="label">CUSTOMER</div>
                Nama : {{ $customerName }}<br>
                Alamat : {{ implode(' | ', $doc['customer_addresses']) ?: '-' }}
            </td>
            <td class="pad line" style="vertical-align: top;">
                <div class="label">DIKIRIM KE</div>
                Nama : {{ $customerName }}<br>
                Alamat : {{ implode(' | ', $doc['addresses']) ?: '-' }}<br>
                Penerima : {{ $receiver ?: '-' }}
            </td>
        </tr>
    </table>

    {{-- Ringkasan --}}
    <table class="box" style="margin-top: {{ $isA5 ? 4 : 8 }}px;">
        <tr>
            <td class="pad" style="width: 22%;"><div class="label">TANGGAL</div><div class="info-value">{{ $doc['issued_date'] ?? '-' }}</div></td>
            <td class="pad" style="width: 22%;"><div class="label">NO. SO</div><div class="info-value">{{ implode(', ', $doc['sales_order_numbers']) ?: '-' }}</div></td>
            <td class="pad" style="width: 30%;"><div class="label">PO CUSTOMER</div><div class="info-value">{!! ! empty($doc['customer_po_numbers'] ?? []) ? e(implode(', ', $doc['customer_po_numbers'])) : '<span class="blank" style="min-width: 150px;"></span>' !!}</div></td>
            <td class="pad"><div class="label">JUMLAH PAKET</div><div class="info-value">{!! ($doc['package_count'] ?? null) ? e($doc['package_count']) : '<span class="blank" style="min-width: 40px;"></span>' !!} Koli</div></td>
        </tr>
    </table>

    {{-- Barang per DO, nomor berurutan --}}
    <table class="box items" style="margin-top: {{ $isA5 ? 4 : 8 }}px;">
        <thead>
            <tr>
                <th style="width: 5%;">No</th>
                <th style="width: 40%;">Nama Barang</th>
                <th style="width: 17%;">SKU</th>
                <th style="width: 8%;" class="num">Qty</th>
                <th style="width: 10%;">Satuan</th>
                <th>Keterangan</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($doc['groups'] as $group)
                <tr class="do-row"><td colspan="6">{{ $group['do_number'] }}@if (count($doc['addresses']) > 1 && count($group['addresses'])) <span style="font-weight: normal;">({{ implode(' | ', $group['addresses']) }})</span>@endif</td></tr>
                @forelse ($group['items'] as $item)
                    <tr>
                        <td>{{ ++$no }}</td>
                        <td>{{ $item['name'] }}</td>
                        <td>{{ $item['sku'] }}</td>
                        <td class="num">{{ $item['quantity'] }}</td>
                        <td>{{ $item['unit'] }}</td>
                        <td class="fill">{{ $item['note'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="muted">Tidak ada barang pada Delivery Order ini.</td></tr>
                @endforelse
            @empty
                <tr><td colspan="6" class="muted">Belum ada Delivery Order yang tercantum pada Surat Jalan ini.</td></tr>
            @endforelse
            @unless ($isA5)<tr><td colspan="6" style="height: 4px;"></td></tr>@endunless
        </tbody>
    </table>

    <div class="end-block">
    @php
        $packageLine = 'Jumlah paket diterima lengkap: '
            . (($doc['package_count'] ?? null) ? e($doc['package_count']) : '<span class="blank" style="min-width: 40px;"></span>') . ' Koli ('
            . (($doc['package_note'] ?? null) ? e($doc['package_note']) : '<span class="blank" style="min-width: ' . ($isA5 ? 80 : 160) . 'px;"></span>') . ')';
    @endphp
    @if ($isA5)
        <table style="margin-top: 3px;">
            <tr>
                <td class="note" style="width: 52%;">Kotak Keterangan diisi penerima bila jumlah berbeda / barang rusak, sebelum tanda tangan.</td>
                <td style="padding-left: 8px;">{!! $packageLine !!}</td>
            </tr>
        </table>
    @else
        <div class="note" style="margin-top: 8px;">Kolom Keterangan (kotak) diisi penerima. Bila jumlah berbeda / barang rusak, tulis di Keterangan sebelum tanda tangan.</div>
        <p style="margin: 8px 10px 0;">{!! $packageLine !!}</p>
    @endif

    {{-- Tanda tangan --}}
    <table class="sign" style="margin-top: {{ $isA5 ? 5 : 22 }}px;">
        <tr>
            <td>
                <div><span class="role">Penerima</span>{!! $isA5 ? ' &middot; ' : '<br>' !!}<span class="hint">nama jelas, tanggal, stempel</span></div>
                <div class="space"></div>
                <div class="rule">Tgl ___ / ___ / ___</div>
            </td>
            <td>
                <div><span class="role">{{ $isEkspedisi ? 'Ekspedisi / Kurir' : 'Driver' }}</span>{!! $isA5 ? ' &middot; ' : '<br>' !!}<span class="hint">{{ $isEkspedisi ? ($doc['delivery']['sender_name'] !== '-' ? $doc['delivery']['sender_name'] : 'Ekspedisi / Kurir') : 'Ekspedisi / Kurir' }}</span></div>
                <div class="space"></div>
                <div class="rule">{{ $doc['signatures']['driver_name'] && ! $isEkspedisi ? $doc['signatures']['driver_name'] : 'Nama jelas / tanda tangan' }}</div>
            </td>
            <td>
                <div><span class="role">Pengirim</span>{!! $isA5 ? ' &middot; ' : '<br>' !!}<span class="hint">Gudang / Sales</span></div>
                <div class="space"></div>
                <div class="rule">Nama jelas / tanda tangan</div>
            </td>
        </tr>
    </table>

    <div class="footer">
        <b>Keterangan Driver :</b>{!! $isA5 ? ' ' : '<br>' !!}
        Nama Driver : {!! $driverName ? e($driverName) : '<span class="blank"></span>' !!}
        &nbsp;&nbsp;|&nbsp;&nbsp; Plat : {!! $plate ? e($plate) : '<span class="blank"></span>' !!}
        &nbsp;&nbsp;|&nbsp;&nbsp; No. HP Driver : {!! $doc['delivery']['driver_phone'] ?? null ? e($doc['delivery']['driver_phone']) : '<span class="blank"></span>' !!}<br>
        No. Resi : {!! $doc['delivery']['tracking_number'] ? e($doc['delivery']['tracking_number']) : '<span class="blank" style="min-width: 180px;"></span>' !!}
        @if ($doc['delivery']['schedule_number']) &nbsp;&nbsp;|&nbsp;&nbsp; No. Jadwal : {{ $doc['delivery']['schedule_number'] }}@endif<br>
        <span class="muted">Diisi setelah dapat resi dari pihak ekspedisi.</span>{!! $isA5 ? ' &middot; ' : '<br>' !!}
        <span class="muted">Dicetak {{ $doc['printed_at'] }}@if ($doc['printed_by']) oleh {{ $doc['printed_by'] }}@endif · Status: {{ $doc['status_label'] }}</span>
    </div>
    </div>
</body>

</html>
