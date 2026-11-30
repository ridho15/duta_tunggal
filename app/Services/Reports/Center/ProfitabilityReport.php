<?php

namespace App\Services\Reports\Center;

use App\Models\Invoice;
use App\Services\Reports\SalesReportService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Laba kotor per produk / per customer dari baris faktur penjualan (semua sumber: SO, Surat Jalan, DO).
 * Penjualan = DPP baris (tanpa PPN, tanpa ongkir). HPP = snapshot HPP saat posting; bila belum ada, qty × HPP master (ditandai perkiraan).
 */
class ProfitabilityReport
{
    public const BY = ['produk', 'customer'];

    private function base(array $f): Builder
    {
        $soId = Invoice::saleOrderIdSql('i');

        return DB::table('invoice_items as ii')
            ->join('invoices as i', 'i.id', '=', 'ii.invoice_id')
            ->join('products as p', 'p.id', '=', 'ii.product_id')
            ->leftJoin('sale_orders as so', 'so.id', '=', DB::raw($soId))
            ->leftJoin('customers as c', 'c.id', '=', 'so.customer_id')
            ->whereNull('ii.deleted_at')->whereNull('i.deleted_at')
            ->where(fn ($q) => $q->whereIn('i.from_model_type', Invoice::SALES_SOURCE_TYPES)->orWhereNotNull('i.surat_jalan_ids'))
            ->whereNotIn('i.status', SalesReportService::EXCLUDED_INVOICE_STATUSES)
            ->whereDate('i.invoice_date', '>=', $f['date_from'])->whereDate('i.invoice_date', '<=', $f['date_to'])
            ->when($f['cabang_id'] ?? null, fn ($q, $id) => $q->where('i.cabang_id', $id));
    }

    private const HPP = 'COALESCE(ii.cogs_amount, ii.quantity * COALESCE(p.cost_price, 0))';

    public function totals(array $f): array
    {
        $r = $this->base($f)->selectRaw('COALESCE(SUM(ii.subtotal),0) AS sales, COALESCE(SUM(' . self::HPP . '),0) AS hpp, '
            . 'COUNT(DISTINCT i.id) AS invoices, SUM(CASE WHEN ii.cogs_amount IS NULL THEN 1 ELSE 0 END) AS estimated')->first();
        $sales = (float) $r->sales;
        $gross = $sales - (float) $r->hpp;

        return [
            'sales' => $sales, 'hpp' => (float) $r->hpp, 'gross' => $gross,
            'margin' => $sales > 0 ? round($gross / $sales * 100, 1) : null,
            'invoices' => (int) $r->invoices, 'estimated' => (int) $r->estimated,
        ];
    }

    /** Baris teragregasi (per produk atau customer), urut laba tertinggi atau terendah. */
    public function grouped(array $f, string $by, string $sort): Builder
    {
        $q = $this->base($f);
        $q = $by === 'customer'
            ? $q->groupBy('c.id', 'c.code', 'c.name')->selectRaw("c.id AS id, COALESCE(c.code, '-') AS code, COALESCE(c.name, 'Tanpa customer (faktur lama)') AS name, COUNT(DISTINCT i.id) AS qty")
            : $q->groupBy('p.id', 'p.sku', 'p.name')->selectRaw('p.id AS id, p.sku AS code, p.name AS name, SUM(ii.quantity) AS qty');

        return $q->selectRaw('SUM(ii.subtotal) AS sales, SUM(' . self::HPP . ') AS hpp, SUM(ii.subtotal) - SUM(' . self::HPP . ') AS gross, '
            . 'SUM(CASE WHEN ii.cogs_amount IS NULL THEN 1 ELSE 0 END) AS estimated')
            ->orderBy('gross', $sort === 'terendah' ? 'asc' : 'desc')->orderBy('name');
    }

    /** Berapa banyak baris teratas yang menghasilkan 80% laba kotor (hanya baris berlaba). */
    public function pareto(array $f, string $by): array
    {
        $gross = $this->grouped($f, $by, 'tertinggi')->get()->pluck('gross')->map(fn ($g) => (float) $g);
        $positive = $gross->filter(fn ($g) => $g > 0)->values();
        $sum = $positive->sum();
        $count = 0;
        $acc = 0.0;
        foreach ($positive as $g) {
            $acc += $g;
            $count++;
            if ($sum > 0 && $acc >= 0.8 * $sum) {
                break;
            }
        }

        return ['rows' => $gross->count(), 'top80' => $sum > 0 ? $count : 0, 'losing' => $gross->filter(fn ($g) => $g < 0)->count()];
    }
}
