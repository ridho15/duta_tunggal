<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Hanya membaca. Piutang terbuka dari faktur migrasi V1 dibandingkan dengan payment_status V1,
 * supaya saldo awal piutang bisa dicocokkan sebelum ada yang dikoreksi.
 */
class LegacyCheckOpenReceivables extends Command
{
    protected $signature = 'legacy:check-open-receivables
        {--customer= : Sebagian nama customer}
        {--overdue : Hanya yang sudah lewat jatuh tempo}';

    protected $description = 'Cek piutang terbuka hasil migrasi V1 terhadap status pembayaran V1 (hanya membaca)';

    public function handle(): int
    {
        $rows = DB::table('invoices as i')
            ->join('account_receivables as ar', 'ar.invoice_id', '=', 'i.id')
            ->join('customers as c', 'c.id', '=', 'ar.customer_id')
            ->join('sale_orders as so', 'so.id', '=', 'i.sale_order_id')
            ->leftJoin('transaction_archives as a', function ($join) {
                $join->on('a.source_name', '=', 'so.legacy_source_name')
                    ->on('a.legacy_id', '=', 'so.legacy_legacy_id')
                    ->where('a.table_name', 'sales')
                    ->where('a.row_kind', 'document');
            })
            ->where(function ($q) {
                foreach (\App\Models\Invoice::migratedNumberPrefixes() as $prefix) {
                    $q->orWhere('i.invoice_number', 'like', $prefix . 'INV-SO-%');
                }
            })
            ->whereNull('i.deleted_at')
            ->whereNull('ar.deleted_at')
            ->where('ar.remaining', '>', 0)
            ->when($this->option('customer'), fn ($q, $name) => $q->where('c.name', 'like', '%' . $name . '%'))
            ->when($this->option('overdue'), fn ($q) => $q->where('i.due_date', '<', now()->toDateString()))
            ->orderBy('c.name')->orderBy('i.due_date')
            ->get(['c.name as customer', 'i.invoice_number', 'i.due_date', 'ar.total', 'ar.paid', 'ar.remaining', 'a.payment_status as v1_status']);

        if ($rows->isEmpty()) {
            $this->info('Tidak ada piutang terbuka dari faktur migrasi V1 untuk filter ini.');

            return self::SUCCESS;
        }

        $this->table(
            ['Customer', 'Invoice', 'Jatuh tempo', 'Total', 'Dibayar', 'Sisa', 'Status V1'],
            $rows->map(fn ($r) => [
                $r->customer, $r->invoice_number, $r->due_date,
                number_format((float) $r->total, 0, ',', '.'),
                number_format((float) $r->paid, 0, ',', '.'),
                number_format((float) $r->remaining, 0, ',', '.'),
                $r->v1_status ?: '-',
            ])->all()
        );

        $paidInV1 = $rows->where('v1_status', 'Lunas')->count();
        $this->line(sprintf('%d faktur, sisa Rp %s.', $rows->count(), number_format((float) $rows->sum('remaining'), 0, ',', '.')));
        if ($paidInV1 > 0) {
            $this->warn("{$paidInV1} faktur berstatus Lunas di V1 tetapi pembayarannya tidak ada di arsip V1. Cek pelunasannya di V1, lalu catat di Penerimaan Customer V2.");
        }

        return self::SUCCESS;
    }
}
