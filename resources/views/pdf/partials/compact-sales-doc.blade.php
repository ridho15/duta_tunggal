{{-- Kertas adaptif SO & Penawaran (Ko Handy 27 Des 2026): pendek muat A5 landscape, panjang A4 portrait dengan jarak rapat
     supaya sebanyak mungkin baris muat di satu halaman. Dipakai di dalam <style>. --}}
        .items-table td.right, .summary-row td { white-space: nowrap; }   /* nominal tetap satu baris */
@if (($paper ?? 'a4') === 'a5')
        @page { margin: 7mm 9mm; }
        body { font-size: 8.5px; line-height: 1.25; }
        .company-name { font-size: 12px; margin-bottom: 2px; }
        .company-info { font-size: 8px; }
        .logo { height: 32px; }
        .title-container { margin: 4px 0; }
        .title { font-size: 13px; }
        .info-table { margin-bottom: 5px; }
        .info-table td { padding: 1px 6px; }
        .items-table { margin-bottom: 6px; }
        .items-table th, .items-table td { padding: 2px 4px; }
        .items-table th { font-size: 7.5px; }
        .summary-row td { padding: 2px 4px; font-size: 8.5px; }
        .summary-row.total td { font-size: 9.5px; }
        .signature-section { margin-top: 8px; }
        .signature-box { width: 200px; }
@else
        @page { margin: 9mm 11mm 12mm; }
        body { font-size: 9.5px; line-height: 1.3; }
        .company-name { font-size: 14px; margin-bottom: 2px; }
        .company-info { font-size: 9px; }
        .logo { height: 40px; }
        .title-container { margin: 6px 0; }
        .title { font-size: 15px; }
        .info-table { margin-bottom: 7px; }
        .info-table td { padding: 1px 6px; }
        .items-table { margin-bottom: 8px; }
        .items-table th, .items-table td { padding: 3px 5px; }
        .items-table th { font-size: 8.5px; }
        .summary-row td { padding: 2px 5px; font-size: 9.5px; }
        .summary-row.total td { font-size: 10.5px; }
        .signature-section { margin-top: 14px; }
@endif
