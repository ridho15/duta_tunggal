<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <title>Surat Jalan {{ $doc['number'] }}</title>
    {{-- Format Surat Jalan (Ko Handy, Des 2026): kop + kotak "via ekspedisi", customer vs dikirim ke, ringkasan, barang per DO,
         kolom kuning diisi penerima, 3 tanda tangan, keterangan driver/resi. Tanpa harga. --}}
    <style>
        @page { margin: 28px 34px; }
        body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 10.5px; color: #000; }
        table { width: 100%; border-collapse: collapse; }
        .box { border: 1px solid #000; }
        .box-strong { border: 1.5px solid #000; }
        .pad { padding: 8px 10px; }
        .company { font-size: 19px; font-weight: bold; letter-spacing: .3px; }
        .doc-title { font-size: 21px; font-weight: bold; }
        .doc-number { font-size: 12.5px; margin-top: 2px; }
        .via { background: #fff2cc; border: 1px solid #000; padding: 5px 8px; margin-top: 8px; font-weight: bold; }
        .label { font-size: 9px; font-weight: bold; letter-spacing: .3px; }
        .line { line-height: 1.55; }
        .info-value { font-size: 12px; font-weight: bold; margin-top: 3px; }
        .blank { display: inline-block; border-bottom: 1px solid #000; min-width: 90px; height: 12px; }
        .items th { background: #dde3f3; border-top: 1px solid #000; border-bottom: 1px solid #000; padding: 7px 8px; text-align: left; font-size: 11px; }
        .items td { padding: 5px 8px; vertical-align: top; }
        .items .do-row td { font-weight: bold; padding-top: 9px; font-size: 10px; }
        .items .fill { background: #fff2cc; }
        .note { background: #fff2cc; border: 1px solid #000; padding: 6px 10px; font-size: 9.5px; }
        .sign td { width: 33.33%; vertical-align: top; padding: 0 22px; }
        .sign .role { font-weight: bold; font-size: 11px; }
        .sign .hint { font-size: 9px; }
        .sign .space { height: 62px; }
        .sign .rule { border-top: 1px solid #000; padding-top: 3px; font-size: 9px; }
        .footer { border-top: 1px solid #888; margin-top: 18px; padding-top: 6px; font-size: 8.5px; color: #333; line-height: 1.7; }
        .muted { color: #555; }
        .banner { border: 2px solid #b91c1c; color: #b91c1c; text-align: center; font-weight: bold; padding: 5px; margin: 8px 0; }
        .banner.draft { border-color: #6b7280; color: #6b7280; }
        .num { text-align: right; }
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
    <table class="box" style="margin-top: 12px;">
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
    <table class="box" style="margin-top: 12px;">
        <tr>
            <td class="pad" style="width: 22%;"><div class="label">TANGGAL</div><div class="info-value">{{ $doc['issued_date'] ?? '-' }}</div></td>
            <td class="pad" style="width: 22%;"><div class="label">NO. SO</div><div class="info-value">{{ implode(', ', $doc['sales_order_numbers']) ?: '-' }}</div></td>
            <td class="pad" style="width: 30%;"><div class="label">PO CUSTOMER</div><div class="info-value">{!! ! empty($doc['customer_po_numbers'] ?? []) ? e(implode(', ', $doc['customer_po_numbers'])) : '<span class="blank" style="min-width: 150px;"></span>' !!}</div></td>
            <td class="pad"><div class="label">JUMLAH PAKET</div><div class="info-value">{!! ($doc['package_count'] ?? null) ? e($doc['package_count']) : '<span class="blank" style="min-width: 40px;"></span>' !!} Koli</div></td>
        </tr>
    </table>

    {{-- Barang per DO, nomor berurutan --}}
    <table class="box items" style="margin-top: 12px;">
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
                <tr class="do-row"><td colspan="6">{{ $group['do_number'] }}@if (count($doc['groups']) > 1 && count($group['addresses'])) <span style="font-weight: normal;">({{ implode(' | ', $group['addresses']) }})</span>@endif</td></tr>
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
            <tr><td colspan="6" style="height: 4px;"></td></tr>
        </tbody>
    </table>

    <div class="note" style="margin-top: 12px;">Kolom kuning diisi penerima. Bila jumlah berbeda / barang rusak, tulis di Keterangan sebelum tanda tangan.</div>
    <p style="margin: 10px 20px 0;">Jumlah paket diterima lengkap:
        {!! ($doc['package_count'] ?? null) ? e($doc['package_count']) : '<span class="blank" style="min-width: 40px;"></span>' !!} Koli
        ({!! ($doc['package_note'] ?? null) ? e($doc['package_note']) : '<span class="blank" style="min-width: 160px;"></span>' !!})</p>

    {{-- Tanda tangan --}}
    <table class="sign" style="margin-top: 34px;">
        <tr>
            <td>
                <div class="role">Penerima</div>
                <div class="hint">nama jelas, tanggal, stempel</div>
                <div class="space"></div>
                <div class="rule">Tgl ___ / ___ / ___</div>
            </td>
            <td>
                <div class="role">{{ $isEkspedisi ? 'Ekspedisi / Kurir' : 'Driver' }}</div>
                <div class="hint">{{ $isEkspedisi ? ($doc['delivery']['sender_name'] !== '-' ? $doc['delivery']['sender_name'] : 'Ekspedisi / Kurir') : 'Ekspedisi / Kurir' }}</div>
                <div class="space"></div>
                <div class="rule">{{ $doc['signatures']['driver_name'] && ! $isEkspedisi ? $doc['signatures']['driver_name'] : 'Nama jelas / tanda tangan' }}</div>
            </td>
            <td>
                <div class="role">Pengirim</div>
                <div class="hint">Gudang / Sales</div>
                <div class="space"></div>
                <div class="rule">Nama jelas / tanda tangan</div>
            </td>
        </tr>
    </table>

    <div class="footer">
        <b>Keterangan Driver :</b><br>
        Nama Driver : {!! $driverName ? e($driverName) : '<span class="blank"></span>' !!}
        &nbsp;&nbsp;|&nbsp;&nbsp; Plat : {!! $plate ? e($plate) : '<span class="blank"></span>' !!}
        &nbsp;&nbsp;|&nbsp;&nbsp; No. HP Driver : {!! $doc['delivery']['driver_phone'] ?? null ? e($doc['delivery']['driver_phone']) : '<span class="blank"></span>' !!}<br>
        No. Resi : {!! $doc['delivery']['tracking_number'] ? e($doc['delivery']['tracking_number']) : '<span class="blank" style="min-width: 180px;"></span>' !!}
        @if ($doc['delivery']['schedule_number']) &nbsp;&nbsp;|&nbsp;&nbsp; No. Jadwal : {{ $doc['delivery']['schedule_number'] }}@endif<br>
        <span class="muted">Diisi setelah dapat resi dari pihak ekspedisi.</span><br>
        <span class="muted">Dicetak {{ $doc['printed_at'] }}@if ($doc['printed_by']) oleh {{ $doc['printed_by'] }}@endif · Status: {{ $doc['status_label'] }}</span>
    </div>
</body>

</html>
