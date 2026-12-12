<?php

namespace App\Http\Controllers\Penjualan;

use App\Http\Controllers\Controller;
use App\Models\AccountReceivable;
use App\Models\Cabang;
use App\Models\Customer;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Piutang Customer: sisa tagihan terbuka per customer dan per invoice, termasuk invoice hasil migrasi V1. */
class ReceivableController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));
        $cabangId = $request->integer('cabang_id') ?: null;
        $onlyOverdue = $request->boolean('lewat');
        $today = now()->toDateString();

        $base = self::openReceivables()
            ->when($cabangId, fn (Builder $q) => $q->where('account_receivables.cabang_id', $cabangId))
            ->when($search !== '', fn (Builder $q) => $q->where('customers.name', 'like', '%' . $search . '%'));

        $totals = (clone $base)->selectRaw(
            'COALESCE(SUM(account_receivables.remaining), 0) AS sisa,
             COALESCE(SUM(CASE WHEN invoices.due_date < ? THEN account_receivables.remaining ELSE 0 END), 0) AS lewat,
             COUNT(DISTINCT account_receivables.customer_id) AS customers,
             COUNT(DISTINCT CASE WHEN invoices.due_date < ? THEN account_receivables.customer_id END) AS customers_lewat',
            [$today, $today]
        )->toBase()->first();

        $rows = (clone $base)
            ->selectRaw(
                'account_receivables.customer_id, customers.name AS customer_name, customers.kredit_limit,
                 COUNT(*) AS invoice_count,
                 SUM(account_receivables.remaining) AS sisa,
                 SUM(CASE WHEN invoices.due_date < ? THEN account_receivables.remaining ELSE 0 END) AS lewat,
                 MIN(CASE WHEN invoices.due_date < ? THEN invoices.due_date END) AS oldest_due,
                 SUM(CASE WHEN invoices.invoice_number LIKE ? THEN 1 ELSE 0 END) AS legacy_count',
                [$today, $today, 'LEGACY-%']
            )
            ->groupBy('account_receivables.customer_id', 'customers.name', 'customers.kredit_limit')
            ->when($onlyOverdue, fn (Builder $q) => $q->havingRaw('lewat > 0'))
            ->orderByDesc('lewat')->orderByDesc('sisa')
            ->toBase()
            ->paginate(25)
            ->withQueryString();

        return view('penjualan.piutang.index', [
            'rows' => $rows,
            'totals' => $totals,
            'search' => $search,
            'cabangId' => $cabangId,
            'onlyOverdue' => $onlyOverdue,
            'cabangs' => Cabang::where('status', true)->orderBy('nama')->get(['id', 'nama']),
        ]);
    }

    public function show(Request $request, Customer $customer): View
    {
        $today = now()->toDateString();
        $base = self::openReceivables()->where('account_receivables.customer_id', $customer->id);

        $totals = (clone $base)->selectRaw(
            'COALESCE(SUM(account_receivables.remaining), 0) AS sisa,
             COALESCE(SUM(CASE WHEN invoices.due_date < ? THEN account_receivables.remaining ELSE 0 END), 0) AS lewat,
             COUNT(*) AS invoice_count',
            [$today]
        )->toBase()->first();

        $invoices = (clone $base)
            ->leftJoin('sale_orders', 'sale_orders.id', '=', 'invoices.sale_order_id')
            ->leftJoin('legacy_transaction_archives as v1', function ($join) {
                $join->on('v1.source_name', '=', 'sale_orders.legacy_source_name')
                    ->on('v1.legacy_id', '=', 'sale_orders.legacy_legacy_id')
                    ->where('v1.table_name', 'sales')
                    ->where('v1.row_kind', 'document');
            })
            ->select([
                'invoices.id as invoice_id', 'invoices.invoice_number', 'invoices.invoice_date', 'invoices.due_date',
                'account_receivables.total', 'account_receivables.paid', 'account_receivables.remaining',
                'v1.payment_status as v1_status',
            ])
            ->orderBy('invoices.due_date')
            ->toBase()
            ->paginate(50)
            ->withQueryString();

        return view('penjualan.piutang.show', compact('customer', 'totals', 'invoices'));
    }

    /** Piutang dengan sisa > 0 dari invoice yang tidak dibatalkan; scope cabang user ikut dari model. */
    public static function openReceivables(): Builder
    {
        return AccountReceivable::query()
            ->join('invoices', 'invoices.id', '=', 'account_receivables.invoice_id')
            ->join('customers', 'customers.id', '=', 'account_receivables.customer_id')
            ->whereNull('invoices.deleted_at')
            ->whereNotIn('invoices.status', [Invoice::STATUS_CANCELLED, 'canceled'])
            ->where('account_receivables.remaining', '>', 0)
            ->whereNull('account_receivables.deleted_at');
    }
}
