<?php

namespace App\Services\Reports\Center;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Bypass / Pengecualian (Ko Handy 16 Des 2026): siapa melewati aturan persetujuan, kapan, di dokumen apa,
 * dan alasannya. Sumber: tabel approval_overrides (ditulis saat bypass terjadi).
 */
class OverrideReport
{
    public const KINDS = [
        'credit_limit' => 'Bypass SO (lewat limit / lewat tempo)',
        'below_floor_price' => 'Penawaran disetujui di bawah harga batas',
        'custom_tempo' => 'Penawaran disetujui dengan tempo di luar Master Customer',
        'cashier_deposit_shortfall' => 'SO COD disetujui walau titipan kurang',
        'self_approval' => 'Menyetujui dokumen buatan sendiri',
        'duplicate_customer' => 'Customer mirip tetap disimpan',
    ];

    private const DOC_LABELS = ['sale_order' => 'SO', 'quotation' => 'Penawaran', 'credit_note' => 'Nota Kredit', 'customer' => 'Customer'];

    public function query(array $filters): Builder
    {
        $kind = "JSON_UNQUOTE(JSON_EXTRACT(ao.context, '$.kind'))";
        $cabang = 'COALESCE(so.cabang_id, q.cabang_id, cn.cabang_id)';

        return DB::table('approval_overrides as ao')
            ->leftJoin('users as u', 'u.id', '=', 'ao.user_id')
            ->leftJoin('sale_orders as so', fn ($j) => $j->on('so.id', '=', 'ao.document_id')->where('ao.document_type', 'sale_order'))
            ->leftJoin('quotations as q', fn ($j) => $j->on('q.id', '=', 'ao.document_id')->where('ao.document_type', 'quotation'))
            ->leftJoin('credit_notes as cn', fn ($j) => $j->on('cn.id', '=', 'ao.document_id')->where('ao.document_type', 'credit_note'))
            ->leftJoin('customers as c', function ($j) {
                $j->on('c.id', '=', DB::raw("CASE ao.document_type WHEN 'sale_order' THEN so.customer_id WHEN 'quotation' THEN q.customer_id WHEN 'credit_note' THEN cn.customer_id WHEN 'customer' THEN ao.document_id END"));
            })
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->where('ao.created_at', '>=', $v . ' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->where('ao.created_at', '<=', $v . ' 23:59:59'))
            ->when($filters['user_id'] ?? null, fn ($q, $v) => $q->where('ao.user_id', $v))
            ->when($filters['jenis'] ?? null, fn ($q, $v) => $q->whereRaw("$kind = ?", [$v]))
            ->when($filters['cabang_id'] ?? null, fn ($q, $v) => $q->whereRaw("$cabang = ?", [$v]))
            ->orderByDesc('ao.created_at')->orderByDesc('ao.id')
            ->select([
                'ao.id', 'ao.created_at', 'ao.document_type', 'ao.document_id', 'ao.amount', 'ao.reason',
                DB::raw("$kind as kind"),
                DB::raw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(ao.context, '$.document_number')), so.so_number, q.quotation_number, cn.credit_note_number) as document_number"),
                DB::raw('COALESCE(u.name, "(user dihapus)") as user_name'),
                DB::raw('c.name as customer_name'),
            ]);
    }

    public static function kindLabel(?string $kind): string
    {
        return self::KINDS[$kind] ?? 'Pengecualian lain';
    }

    public static function docLabel(string $type): string
    {
        return self::DOC_LABELS[$type] ?? $type;
    }

    /** Link ke dokumen, atau null bila jenis dokumen tidak punya halaman detail. */
    public static function docUrl(object $row): ?string
    {
        return match ($row->document_type) {
            'sale_order' => route('penjualan.so.show', $row->document_id),
            'quotation' => route('penjualan.quotations.show', $row->document_id),
            'credit_note' => route('penjualan.credit-notes.show', $row->document_id),
            'customer' => route('master.customers.show', $row->document_id),
            default => null,
        };
    }
}
