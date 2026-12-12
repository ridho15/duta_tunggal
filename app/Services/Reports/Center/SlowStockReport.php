<?php

namespace App\Services\Reports\Center;

use App\Models\Invoice;
use App\Services\Reports\SalesReportService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Modal tertahan di stok: stok yang ada sekarang (qty × HPP rata-rata) dikelompokkan menurut kapan terakhir terjual
 * (tanggal faktur penjualan terakhir untuk produk itu, semua cabang).
 */
class SlowStockReport
{
    /** Kelompok umur sejak terakhir terjual. */
    public const BUCKETS = [
        'never' => 'Belum pernah terjual',
        'gt180' => 'Tidak terjual lebih dari 180 hari',
        '91_180' => 'Terakhir terjual 91 sampai 180 hari lalu',
        '31_90' => 'Terakhir terjual 31 sampai 90 hari lalu',
        'le30' => 'Terjual dalam 30 hari terakhir',
    ];

    /** Periode pilihan untuk daftar penjualan terbesar (hari ke belakang). */
    public const SALES_PERIODS = [30 => '30 hari terakhir', 90 => '90 hari terakhir', 180 => '180 hari terakhir', 365 => '1 tahun terakhir'];

    /** Baris faktur penjualan yang dihitung sebagai penjualan (sumber sama dengan Detail Penjualan). */
    private function salesLines(): Builder
    {
        return DB::table('invoice_items as ii')->join('invoices as i', 'i.id', '=', 'ii.invoice_id')
            ->whereNull('ii.deleted_at')->whereNull('i.deleted_at')
            ->where(fn ($q) => $q->whereIn('i.from_model_type', Invoice::SALES_SOURCE_TYPES)->orWhereNotNull('i.surat_jalan_ids'))
            ->whereNotIn('i.status', SalesReportService::EXCLUDED_INVOICE_STATUSES);
    }

    private function lastSold(): Builder
    {
        return $this->salesLines()->groupBy('ii.product_id')->selectRaw('ii.product_id, MAX(i.invoice_date) AS last_sold');
    }

    /**
     * Produk dengan penjualan terbesar dalam N hari terakhir (nilai faktur, cabang = cabang faktur),
     * beserta porsi dari total penjualan periode itu dan stok yang tersisa sekarang.
     */
    public function topSales(?int $cabangId, int $days): Builder
    {
        $from = now()->subDays($days - 1)->toDateString();
        $sales = $this->salesLines()
            ->where('i.invoice_date', '>=', $from)
            ->when($cabangId, fn ($q) => $q->where('i.cabang_id', $cabangId))
            ->groupBy('ii.product_id')
            ->selectRaw('ii.product_id, SUM(ii.total) AS sales, SUM(ii.quantity) AS qty_sold, MAX(i.invoice_date) AS last_sold');
        $stock = DB::table('inventory_stocks as s')->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->whereNull('s.deleted_at')->whereNull('w.deleted_at')
            ->when($cabangId, fn ($q) => $q->where('w.cabang_id', $cabangId))
            ->groupBy('s.product_id')->selectRaw('s.product_id, SUM(s.qty_available) AS qty');

        return DB::query()->fromSub($sales, 'x')
            ->join('products as p', 'p.id', '=', 'x.product_id')
            ->leftJoinSub($stock, 'st', 'st.product_id', '=', 'x.product_id')
            ->where('x.sales', '>', 0)
            ->selectRaw('p.id, p.sku, p.name, x.sales, x.qty_sold, x.last_sold, COALESCE(st.qty, 0) AS stock_qty')
            ->orderByDesc('x.sales')->orderBy('p.name');
    }

    private const BUCKET_SQL = "CASE WHEN ls.last_sold IS NULL THEN 'never'
        WHEN DATEDIFF(CURDATE(), ls.last_sold) > 180 THEN 'gt180'
        WHEN DATEDIFF(CURDATE(), ls.last_sold) > 90 THEN '91_180'
        WHEN DATEDIFF(CURDATE(), ls.last_sold) > 30 THEN '31_90' ELSE 'le30' END";

    /** Stok per produk (cabang opsional lewat gudang). */
    private function stock(?int $cabangId): Builder
    {
        return DB::table('inventory_stocks as s')->join('products as p', 'p.id', '=', 's.product_id')
            ->join('warehouses as w', 'w.id', '=', 's.warehouse_id')
            ->whereNull('s.deleted_at')->whereNull('p.deleted_at')->whereNull('w.deleted_at')->where('s.qty_available', '>', 0)
            ->when($cabangId, fn ($q) => $q->where('w.cabang_id', $cabangId))
            ->leftJoinSub($this->lastSold(), 'ls', 'ls.product_id', '=', 'p.id')
            ->groupBy('p.id', 'p.sku', 'p.name', 'p.cost_price', 'ls.last_sold');
    }

    /** Nilai & jumlah produk per kelompok umur. */
    public function summary(?int $cabangId): array
    {
        $rows = DB::query()->fromSub(
            $this->stock($cabangId)->selectRaw('p.id, ls.last_sold, SUM(s.qty_available) * COALESCE(p.cost_price, 0) AS value'), 'x')
            ->selectRaw("CASE WHEN x.last_sold IS NULL THEN 'never' WHEN DATEDIFF(CURDATE(), x.last_sold) > 180 THEN 'gt180'
                WHEN DATEDIFF(CURDATE(), x.last_sold) > 90 THEN '91_180' WHEN DATEDIFF(CURDATE(), x.last_sold) > 30 THEN '31_90' ELSE 'le30' END AS bucket,
                COUNT(*) AS products, COALESCE(SUM(x.value),0) AS value")
            ->groupBy('bucket')->get()->keyBy('bucket');

        $out = [];
        foreach (array_keys(self::BUCKETS) as $b) {
            $out[$b] = ['products' => (int) ($rows[$b]->products ?? 0), 'value' => (float) ($rows[$b]->value ?? 0)];
        }

        return $out;
    }

    /** Baris produk untuk kelompok terpilih ('slow' = belum pernah + lebih dari 90 hari), urut nilai terbesar. */
    public function rows(?int $cabangId, string $bucket): Builder
    {
        $buckets = $bucket === 'slow' ? ['never', 'gt180', '91_180'] : [$bucket];

        return DB::query()->fromSub(
            $this->stock($cabangId)->selectRaw('p.id, p.sku, p.name, COALESCE(p.cost_price,0) AS cost_price, SUM(s.qty_available) AS qty, '
                . 'SUM(s.qty_available) * COALESCE(p.cost_price, 0) AS value, ls.last_sold, ' . self::BUCKET_SQL . ' AS bucket, '
                . 'CASE WHEN ls.last_sold IS NULL THEN NULL ELSE DATEDIFF(CURDATE(), ls.last_sold) END AS days'), 'x')
            ->whereIn('x.bucket', $buckets)
            ->orderByDesc('x.value')->orderBy('x.name');
    }
}
