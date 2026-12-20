<?php

namespace App\Services\Reports\Center;

use App\Models\SuratJalan;
use Illuminate\Database\Eloquent\Builder;

/**
 * Surat Jalan Belum Diinvoice (Ko Handy 19 Des 2026): barang sudah terkirim (SJ terbit) tetapi belum ada faktur penjualan aktif.
 * Dipakai owner untuk memastikan semua pengiriman menjadi penjualan.
 */
class UninvoicedDeliveryReport
{
    public function query(array $filters): Builder
    {
        return SuratJalan::query()
            ->with(['cabang', 'deliveryOrder.salesOrders.customer', 'deliveryOrder.warehouse'])
            ->where('status', SuratJalan::STATUS_ISSUED)
            ->invoiced(false)
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('issued_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('issued_at', '<=', $v))
            ->when($filters['cabang_id'] ?? null, fn ($q, $v) => $q->where('cabang_id', $v))
            ->orderBy('issued_at')->orderBy('id');
    }

    /** @return array{customers: string, sos: string, dos: string, age: int|null} */
    public static function describe(SuratJalan $sj): array
    {
        $dos = $sj->deliveryOrder;
        $sos = $dos->flatMap->salesOrders->unique('id');

        return [
            'customers' => $sos->map(fn ($so) => $so->customer?->name)->filter()->unique()->implode(', '),
            'sos' => $sos->pluck('so_number')->filter()->implode(', '),
            'dos' => $dos->map(fn ($do) => $do->do_number . ($do->warehouse ? ' (' . $do->warehouse->name . ')' : ''))->implode(', '),
            'age' => $sj->issued_at ? (int) \Illuminate\Support\Carbon::parse($sj->issued_at)->startOfDay()->diffInDays(now()->startOfDay()) : null,
        ];
    }
}
