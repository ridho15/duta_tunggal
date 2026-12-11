<?php

namespace App\Services\Reports\Center;

use App\Http\Controllers\HelperController;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Detail Pembelian (Ko Handy 9 Des 2026, pasangan Detail Penjualan): satu baris per barang di PO yang sudah disetujui,
 * dengan supplier, harga, total (Rupiah), status terima (qty diterima baik vs dipesan) dan retur ke supplier. Tanggal = tanggal PO.
 */
class PurchaseDetailReport
{
    /** PO yang belum sah atau batal tidak dihitung sebagai pembelian. */
    public const EXCLUDED_PO_STATUSES = ['draft', 'request_approve', 'pending_approval', 'rejected', 'cancelled', 'canceled'];

    /** Retur yang belum diajukan atau ditolak tidak dihitung. */
    private const EXCLUDED_RETURN_STATUSES = ['draft', 'rejected'];

    /** Penerimaan barang yang masih draft/batal tidak dihitung diterima. */
    private const EXCLUDED_RECEIPT_STATUSES = ['draft', 'cancelled', 'void', 'rejected'];

    public function query(array $filters, ?User $user): Builder
    {
        $query = PurchaseOrderItem::query()
            ->select('purchase_order_items.*')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereNull('purchase_orders.deleted_at')
            ->whereNotIn('purchase_orders.status', self::EXCLUDED_PO_STATUSES)
            ->when($filters['date_from'] ?? null, fn ($q, $d) => $q->whereDate('purchase_orders.order_date', '>=', $d))
            ->when($filters['date_to'] ?? null, fn ($q, $d) => $q->whereDate('purchase_orders.order_date', '<=', $d))
            ->when($filters['cabang_id'] ?? null, fn ($q, $id) => $q->where('purchase_orders.cabang_id', $id))
            ->when($filters['supplier_id'] ?? null, fn ($q, $id) => $q->where('purchase_orders.supplier_id', $id))
            ->when(trim((string) ($filters['q'] ?? '')), function ($q, $term) {
                $like = '%' . $term . '%';
                $q->where(fn ($w) => $w->where('purchase_orders.po_number', 'like', $like)
                    ->orWhereIn('purchase_order_items.product_id', DB::table('products')->where('name', 'like', $like)->orWhere('sku', 'like', $like)->select('id')));
            })
            ->orderByDesc('purchase_orders.order_date')->orderByDesc('purchase_orders.id')->orderBy('purchase_order_items.id');

        if ($user && ! in_array('all', (array) ($user->manage_type ?? []), true) && $user->cabang_id) {
            $query->whereIn('purchase_orders.cabang_id', $user->cabangIds());
        }

        return $query;
    }

    /** @return array{orders: int, qty: float, total: float, returns: float} */
    public function summary(Builder $query): array
    {
        $summary = ['orders' => 0, 'qty' => 0.0, 'total' => 0.0, 'returns' => 0.0];
        $orders = [];
        (clone $query)->reorder()->orderBy('purchase_order_items.id')->chunk(1000, function (Collection $items) use (&$summary, &$orders) {
            foreach ($this->rows($items) as $r) {
                $orders[$r['po_id']] = true;
                $summary['qty'] += $r['qty'];
                $summary['total'] += $r['total'];
                $summary['returns'] += $r['return_total'];
            }
        });
        $summary['orders'] = count($orders);
        $summary['total'] = round($summary['total'], 2);
        $summary['returns'] = round($summary['returns'], 2);

        return $summary;
    }

    /**
     * @param  Collection<int, PurchaseOrderItem>  $items
     * @return array<int, array<string, mixed>>
     */
    public function rows(Collection $items): array
    {
        if ($items->isEmpty()) {
            return [];
        }
        $items->load([
            'product:id,name,sku',
            'currency:id,code',
            'purchaseOrder' => fn ($q) => $q->withoutGlobalScopes(),
            'purchaseOrder.supplier' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'code', 'perusahaan'),
            'purchaseOrder.cabang:id,nama',
        ]);
        $ids = $items->pluck('id');
        $poIds = $items->pluck('purchase_order_id')->unique();

        $rates = DB::table('purchase_order_currencies')->whereIn('purchase_order_id', $poIds)->whereNull('deleted_at')->where('nominal', '>', 0)
            ->get(['purchase_order_id', 'currency_id', 'nominal'])->keyBy(fn ($r) => $r->purchase_order_id . ':' . $r->currency_id);

        $received = DB::table('purchase_receipt_items as pri')
            ->join('purchase_receipts as pr', 'pr.id', '=', 'pri.purchase_receipt_id')
            ->whereIn('pri.purchase_order_item_id', $ids)
            ->whereNull('pri.deleted_at')
            ->whereNull('pr.deleted_at')
            ->whereNotIn('pr.status', self::EXCLUDED_RECEIPT_STATUSES)
            ->groupBy('pri.purchase_order_item_id')
            ->selectRaw('pri.purchase_order_item_id, SUM(pri.qty_accepted) AS qty')
            ->pluck('qty', 'pri.purchase_order_item_id');

        $returned = DB::table('purchase_return_items as ri')
            ->join('purchase_returns as r', 'r.id', '=', 'ri.purchase_return_id')
            ->join('purchase_receipt_items as pri', 'pri.id', '=', 'ri.purchase_receipt_item_id')
            ->whereIn('pri.purchase_order_item_id', $ids)
            ->whereNull('ri.deleted_at')->whereNull('r.deleted_at')
            ->whereNotIn('r.status', self::EXCLUDED_RETURN_STATUSES)
            ->groupBy('pri.purchase_order_item_id')->selectRaw('pri.purchase_order_item_id, SUM(ri.qty_returned) AS qty')->pluck('qty', 'purchase_order_item_id');

        return $items->map(function (PurchaseOrderItem $item) use ($rates, $received, $returned) {
            $po = $item->purchaseOrder;
            $qty = (float) $item->quantity;
            $rate = 1.0;
            if ($item->currency_id && $item->currency?->code !== 'IDR') {
                $rate = (float) ($rates->get($item->purchase_order_id . ':' . $item->currency_id)->nominal
                    ?? \App\Support\CurrencyConversionResolver::resolveRate($item->currency_id));
            }
            $lineTotal = (float) HelperController::hitungSubtotal($qty, (float) $item->unit_price, (float) $item->discount, (float) $item->tax, $item->tipe_pajak);
            $total = round($lineTotal * $rate, 2);
            $recQty = (float) ($received[$item->id] ?? 0);
            $retQty = (float) ($returned[$item->id] ?? 0);

            return [
                'po_id' => $item->purchase_order_id,
                'date' => $po?->order_date,
                'po_number' => $po?->po_number ?? '-',
                'branch' => $po?->cabang?->nama ?? '-',
                'supplier' => $po?->supplier?->perusahaan ?? '-',
                'supplier_code' => $po?->supplier?->code ?? '',
                'product' => $item->product?->name ?? '-',
                'sku' => $item->product?->sku ?? '-',
                'qty' => $qty,
                'currency' => $rate !== 1.0 ? ($item->currency?->code ?? '') : '',
                'price' => (float) $item->unit_price,
                'discount_pct' => (float) $item->discount,
                'total' => $total,
                'receipt' => $this->receiptStatus($qty, $recQty),
                'return_qty' => $retQty,
                'return_total' => $qty > 0 ? round($retQty * $total / $qty, 2) : 0.0,
            ];
        })->all();
    }

    /** @return array{key: string, label: string} */
    private function receiptStatus(float $ordered, float $received): array
    {
        $fmt = fn ($v) => rtrim(rtrim(number_format($v, 2, ',', '.'), '0'), ',');

        return match (true) {
            $ordered <= 0 => ['key' => 'na', 'label' => '-'],
            $received + 0.0001 >= $ordered => ['key' => 'done', 'label' => 'Diterima semua'],
            $received > 0 => ['key' => 'partial', 'label' => 'Diterima ' . $fmt($received) . ' dari ' . $fmt($ordered)],
            default => ['key' => 'none', 'label' => 'Belum diterima'],
        };
    }
}
