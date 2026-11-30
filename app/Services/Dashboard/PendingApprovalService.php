<?php

namespace App\Services\Dashboard;

use App\Http\Controllers\Gudang\DoReturnApprovalController;
use App\Http\Controllers\Gudang\StockTransferController;
use App\Models\AssetTransfer;
use App\Models\CustomerReturn;
use App\Models\DeliveryOrder;
use App\Models\ExpenseRequest;
use App\Models\OrderRequest;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\Quotation;
use App\Models\ReturnProduct;
use App\Models\SaleOrder;
use App\Models\StockAdjustment;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\ApprovalControlService;
use App\Services\CreditValidationService;
use App\Services\ExpenseRequestService;
use App\Support\Access;
use App\Support\MenuAccess;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Semua dokumen yang menunggu persetujuan DAN boleh disetujui oleh user ini (Dashboard Owner, "Menunggu keputusan Anda").
 *
 * Satu jenis hanya tampil bila user lolos (1) checklist akses route approve-nya (Access::allowsRoute) dan (2) aturan modul
 * yang sama dengan controller approve (peran, izin lama, pemisahan tugas, ambang nominal). Hasil per user: tidak di-cache.
 */
class PendingApprovalService
{
    /** Batas dokumen yang diperiksa per jenis (yang paling lama menunggu lebih dulu). */
    public const SCAN_LIMIT = 300;

    /** Baris yang ditampilkan per jenis di dashboard. */
    public const ROWS_PER_TYPE = 5;

    public function __construct(
        private ApprovalControlService $approvalControl,
        private ExpenseRequestService $expenseRequests,
        private CreditValidationService $creditValidation,
    ) {}

    /**
     * @return array{groups: array<int, array>, total_count: int, scan_limited: bool}
     */
    public function forUser(User $user, ?int $cabangId): array
    {
        $groups = array_values(array_filter([
            $this->saleOrders($user, $cabangId),
            $this->quotations($user, $cabangId),
            $this->purchaseOrders($user, $cabangId),
            $this->orderRequests($user),
            $this->expenseRequests($user, $cabangId),
            $this->customerReturns($user, $cabangId),
            $this->purchaseReturns($user, $cabangId),
            $this->doReturns($user, $cabangId),
            $this->stockAdjustments($user, $cabangId),
            $this->stockOpnames($user, $cabangId),
            $this->stockTransfers($user, $cabangId),
            $this->assetTransfers($user, $cabangId),
        ], fn ($g) => $g !== null && $g['count'] > 0));

        // Yang paling lama menunggu di atas: itu yang paling mendesak.
        usort($groups, fn ($a, $b) => $b['oldest_days'] <=> $a['oldest_days']);

        return [
            'groups' => $groups,
            'total_count' => array_sum(array_column($groups, 'count')),
            'scan_limited' => (bool) array_filter(array_column($groups, 'scan_limited')),
        ];
    }

    // ------------------------------------------------------------------ penjualan

    private function saleOrders(User $user, ?int $cabangId): ?array
    {
        if (! Access::allowsRoute('penjualan.so.approve', $user)) {
            return null;
        }

        $docs = $this->scan(SaleOrder::query()->with('customer')->where('status', 'request_approve')
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId)), 'created_at');

        $rows = $docs->filter(fn (SaleOrder $so) => $this->approvalControl->canApproveSaleOrder($user, $so)['allowed'])
            ->map(fn (SaleOrder $so) => $this->row(
                $so->so_number,
                $so->customer?->name,
                (float) $so->total_amount,
                $so->request_approve_at ?? $so->created_at,
                route('penjualan.so.show', $so),
                $this->saleOrderReason($so),
            ));

        return $this->group('so', 'Pesanan penjualan (SO)', $rows, $docs, route('penjualan.so.index', ['status' => 'request_approve']), 'Buka SO');
    }

    /** Alasan SO perlu keputusan, memakai aturan yang sama dengan approve SO (plafon kredit, batas harga, verifikasi kasir COD). */
    private function saleOrderReason(SaleOrder $so): string
    {
        $reasons = [];
        if ($so->customer && $so->customer->tipe_pembayaran === 'Kredit'
            && ! $this->creditValidation->canCustomerMakePurchase($so->customer, (float) $so->grandTotal())['can_purchase']) {
            $reasons[] = 'Plafon kredit terlampaui atau ada tagihan lewat jatuh tempo';
        }
        if ($so->priceLimitViolations() !== []) {
            $reasons[] = 'Harga di bawah batas minimum';
        }
        if ($so->isCod() && ! $so->isCashierApproved()) {
            $reasons[] = 'COD, perlu verifikasi kasir';
        }

        return $reasons === [] ? 'Persetujuan rutin' : implode('; ', $reasons);
    }

    private function quotations(User $user, ?int $cabangId): ?array
    {
        if (! Access::allowsRoute('penjualan.quotations.approve', $user)) {
            return null;
        }

        $docs = $this->scan(Quotation::query()->with('customer')->where('status', Quotation::STATUS_REQUEST_APPROVE)
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId)), 'created_at');

        $rows = $docs->filter(fn (Quotation $q) => Gate::forUser($user)->allows('approve', $q))
            ->map(fn (Quotation $q) => $this->row(
                $q->quotation_number,
                $q->customer?->name,
                (float) $q->total_amount,
                $q->request_approve_at ?? $q->created_at,
                route('penjualan.quotations.show', $q),
            ));

        return $this->group('quotation', 'Penawaran harga', $rows, $docs, route('penjualan.quotations.index', ['tab' => 'menunggu_approve']), 'Buka penawaran');
    }

    private function customerReturns(User $user, ?int $cabangId): ?array
    {
        if (! Access::allowsRoute('penjualan.returns.approve', $user)) {
            return null;
        }

        // Controller approve hanya menerima retur Inspeksi QC yang semua barisnya sudah punya hasil QC dan keputusan.
        $docs = $this->scan(CustomerReturn::query()->with(['customer', 'customerReturnItems'])
            ->where('status', CustomerReturn::STATUS_QC_INSPECTION)
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId)), 'created_at');

        $rows = $docs->filter(fn (CustomerReturn $r) => $r->customerReturnItems->isNotEmpty()
                && ! $r->customerReturnItems->contains(fn ($i) => empty($i->qc_result) || empty($i->decision)))
            ->map(fn (CustomerReturn $r) => $this->row(
                $r->return_number,
                $r->customer?->name,
                null,
                $r->qc_inspected_at ?? $r->created_at,
                route('penjualan.returns.show', $r),
            ));

        return $this->group('customer_return', 'Retur penjualan', $rows, $docs, route('penjualan.returns.index', ['tab' => 'qc_inspection']), 'Buka retur');
    }

    // ------------------------------------------------------------------ pembelian

    private function purchaseOrders(User $user, ?int $cabangId): ?array
    {
        if (! Access::allowsRoute('pembelian.po.approve', $user)) {
            return null;
        }

        $docs = $this->scan(PurchaseOrder::query()->with('supplier')->where('status', 'request_approve')
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId)), 'created_at');

        $rows = $docs->filter(fn (PurchaseOrder $po) => $user->canAccessCabang($po->cabang_id)
                && $this->approvalControl->canApprovePurchaseOrder($user, $po)['allowed'])
            ->map(fn (PurchaseOrder $po) => $this->row(
                $po->po_number,
                $po->supplier?->perusahaan,
                (float) $po->total_amount,
                $po->created_at,
                route('pembelian.po.show', $po),
                null,
                route('pembelian.po.approve', $po),
            ));

        return $this->group('po', 'Pesanan pembelian (PO)', $rows, $docs, route('pembelian.po.index', ['tab' => 'menunggu_approve']), 'Buka PO');
    }

    private function orderRequests(User $user): ?array
    {
        // Sama dengan OrderRequestController::approve: Owner/Super Admin/Admin, peran Purchasing Manager, atau izin "approve".
        if (! Access::allowsRoute('pembelian.or.approve', $user) || ! $this->passesRolesOrPermissions($user, ['Purchasing Manager'], ['approve'])) {
            return null;
        }

        $docs = $this->scan(OrderRequest::query()->with('createdBy')->where('status', 'request_approve'), 'created_at');

        $rows = $docs->map(fn (OrderRequest $or) => $this->row(
            $or->request_number,
            $or->createdBy?->name ? 'Diajukan ' . $or->createdBy->name : null,
            $this->approvalControl->resolveOrderRequestTotal($or),
            $or->created_at,
            route('pembelian.or.show', $or),
            null,
            route('pembelian.or.approve', $or),
        ));

        return $this->group('or', 'Permintaan pembelian (OR)', $rows, $docs, route('pembelian.or.index', ['tab' => 'menunggu_approve']), 'Buka OR');
    }

    private function purchaseReturns(User $user, ?int $cabangId): ?array
    {
        if (! Access::allowsRoute('pembelian.returns.approve', $user)) {
            return null;
        }

        $docs = $this->scan(PurchaseReturn::query()->with('purchaseReceipt.purchaseOrder.supplier')->where('status', 'pending_approval')
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId)), 'created_at');

        $rows = $docs->map(fn (PurchaseReturn $r) => $this->row(
            $r->nota_retur,
            $r->purchaseReceipt?->purchaseOrder?->supplier?->perusahaan,
            null,
            $r->created_at,
            route('pembelian.returns.show', $r),
        ));

        return $this->group('purchase_return', 'Retur pembelian', $rows, $docs, route('pembelian.returns.index', ['tab' => 'pending_approval']), 'Buka retur');
    }

    // ------------------------------------------------------------------ keuangan

    private function expenseRequests(User $user, ?int $cabangId): ?array
    {
        if (! Access::allowsRoute('keuangan.payment-requests.approve', $user)) {
            return null;
        }

        $docs = $this->scan(ExpenseRequest::query()->where('status', ExpenseRequest::STATUS_SUBMITTED)
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId)), 'created_at');

        $rows = $docs->map(fn (ExpenseRequest $r) => [$r, $this->expenseRequests->canApprove($r, $user)])
            ->filter(fn ($pair) => $pair[1]['allowed'])
            ->map(fn ($pair) => $this->row(
                $pair[0]->number,
                $pair[0]->payee,
                (float) $pair[0]->amount,
                $pair[0]->created_at,
                route('keuangan.payment-requests.show', $pair[0]),
                $pair[0]->description ? mb_strimwidth($pair[0]->description, 0, 60, '...') : null,
                // Menyetujui permintaan sendiri wajib beralasan: setujui di halaman dokumen, bukan dari dashboard.
                $pair[1]['self'] ? null : route('keuangan.payment-requests.approve', $pair[0]),
            ));

        return $this->group('expense_request', 'Permintaan bayar', $rows, $docs, route('keuangan.payment-requests.index', ['tab' => 'menunggu']), 'Buka permintaan');
    }

    private function assetTransfers(User $user, ?int $cabangId): ?array
    {
        if (! Access::allowsRoute('keuangan.asset.transfer.approve', $user)
            || ! $this->passesRolesOrPermissions($user, MenuAccess::FINANCE_WRITE_ROLES, ['update asset transfer'])) {
            return null;
        }

        $docs = $this->scan(AssetTransfer::query()->with(['asset', 'fromCabang', 'toCabang'])->where('status', 'pending')
            ->when($cabangId, fn ($q) => $q->where(fn ($w) => $w->where('from_cabang_id', $cabangId)->orWhere('to_cabang_id', $cabangId))), 'created_at');

        $rows = $docs->map(fn (AssetTransfer $t) => $this->row(
            $t->asset?->name ?? 'Aset #' . $t->asset_id,
            trim(($t->fromCabang?->nama ?? '?') . ' ke ' . ($t->toCabang?->nama ?? '?')),
            null,
            $t->created_at,
            route('keuangan.asset.transfer.show', $t),
        ));

        return $this->group('asset_transfer', 'Mutasi aset', $rows, $docs, route('keuangan.asset.transfer.index', ['status' => 'pending']), 'Buka mutasi');
    }

    // ------------------------------------------------------------------ gudang

    private function doReturns(User $user, ?int $cabangId): ?array
    {
        if (! Access::allowsRoute('gudang.retur-do.approve', $user) || ! DoReturnApprovalController::userMayApprove($user)) {
            return null;
        }

        $docs = $this->scan(ReturnProduct::query()->with(['warehouse', 'fromModel'])
            ->where('from_model_type', DeliveryOrder::class)->where('status', 'draft')
            ->when($cabangId, fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->where('cabang_id', $cabangId))), 'created_at');

        $rows = $docs->map(fn (ReturnProduct $r) => $this->row(
            $r->return_number,
            $r->fromModel?->do_number ? 'Dari ' . $r->fromModel->do_number : $r->warehouse?->name,
            null,
            $r->created_at,
            route('gudang.retur-do.index'),
        ));

        return $this->group('do_return', 'Retur DO', $rows, $docs, route('gudang.retur-do.index'), 'Buka daftar retur DO');
    }

    private function stockAdjustments(User $user, ?int $cabangId): ?array
    {
        // StockAdjustmentController::authorizeAccess: Owner/Super Admin/Admin, kelompok Gudang atau Finance.
        if (! Access::allowsRoute('gudang.adjustment.approve', $user) || ! $this->inCodes($user, ['GDG', 'FIN'])) {
            return null;
        }

        $docs = $this->scan($this->byWarehouseCabang(StockAdjustment::query()->with('warehouse')->where('status', 'draft'), $cabangId), 'created_at');

        $rows = $docs->map(fn (StockAdjustment $a) => $this->row(
            $a->adjustment_number,
            $a->warehouse?->name,
            null,
            $a->created_at,
            route('gudang.adjustment.show', $a),
        ));

        return $this->group('stock_adjustment', 'Penyesuaian stok', $rows, $docs, route('gudang.adjustment.index', ['status' => 'draft']), 'Buka penyesuaian');
    }

    private function stockOpnames(User $user, ?int $cabangId): ?array
    {
        // StockOpnameController::authorizeAccess('approve warehouse').
        if (! Access::allowsRoute('gudang.opname.approve', $user)
            || ! ($this->inCodes($user, ['GDG']) || $user->can('approve warehouse'))) {
            return null;
        }

        $docs = $this->scan($this->byWarehouseCabang(StockOpname::query()->with('warehouse')->where('status', 'completed'), $cabangId), 'created_at');

        $rows = $docs->map(fn (StockOpname $o) => $this->row(
            $o->opname_number,
            $o->warehouse?->name,
            null,
            $o->updated_at ?? $o->created_at,
            route('gudang.opname.show', $o),
        ));

        return $this->group('stock_opname', 'Stock opname', $rows, $docs, route('gudang.opname.index', ['status' => 'completed']), 'Buka opname');
    }

    private function stockTransfers(User $user, ?int $cabangId): ?array
    {
        if (! Access::allowsRoute('gudang.transfer.approve', $user) || ! StockTransferController::userMay($user, 'response stock transfer')) {
            return null;
        }

        $docs = $this->scan(StockTransfer::query()->with(['fromWarehouse', 'toWarehouse'])->where('status', 'Request')
            ->when($cabangId, fn ($q) => $q->whereHas('fromWarehouse', fn ($w) => $w->where('cabang_id', $cabangId))), 'created_at');

        $rows = $docs->map(fn (StockTransfer $t) => $this->row(
            $t->transfer_number,
            trim(($t->fromWarehouse?->name ?? '?') . ' ke ' . ($t->toWarehouse?->name ?? '?')),
            null,
            $t->created_at,
            route('gudang.transfer.show', $t),
        ));

        return $this->group('stock_transfer', 'Pindah stok', $rows, $docs, route('gudang.transfer.index', ['status' => 'Request']), 'Buka transfer');
    }

    // ------------------------------------------------------------------ helper

    private function scan(Builder $query, string $sinceColumn): Collection
    {
        return $query->orderBy($sinceColumn)->orderBy('id')->limit(self::SCAN_LIMIT + 1)->get();
    }

    private function byWarehouseCabang(Builder $query, ?int $cabangId): Builder
    {
        return $query->when($cabangId, fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->where('cabang_id', $cabangId)));
    }

    private function inCodes(User $user, array $codes): bool
    {
        return MenuAccess::isSuper($user) || (bool) array_intersect($codes, MenuAccess::codesFor($user));
    }

    /** Cermin MenuAccess::authorizeRolesOrPermissions tanpa abort. */
    private function passesRolesOrPermissions(User $user, array $roles, array $permissions): bool
    {
        if (MenuAccess::isSuper($user) || array_intersect(MenuAccess::roleNamesFor($user), $roles)) {
            return true;
        }
        foreach ($permissions as $permission) {
            if ($user->can($permission)) {
                return true;
            }
        }

        return false;
    }

    private function row(?string $number, ?string $party, ?float $amount, $since, string $url, ?string $note = null, ?string $approveUrl = null): array
    {
        $since = $since ? Carbon::parse($since) : null;

        return [
            'number' => $number ?: '(tanpa nomor)',
            'party' => $party,
            'amount' => $amount,
            'since' => $since?->toDateString(),
            'age_days' => $since ? (int) $since->copy()->startOfDay()->diffInDays(Carbon::today()) : 0,
            'url' => $url,
            'note' => $note,
            'approve_url' => $approveUrl,
        ];
    }

    private function group(string $key, string $label, Collection $rows, Collection $scanned, string $indexUrl, string $openLabel): array
    {
        $rows = $rows->values();
        $hasAmount = $rows->contains(fn ($r) => $r['amount'] !== null);

        return [
            'key' => $key,
            'label' => $label,
            'count' => $rows->count(),
            'total' => $hasAmount ? (float) $rows->sum('amount') : null,
            'oldest_days' => (int) ($rows->max('age_days') ?? 0),
            'rows' => $rows->sortByDesc('age_days')->take(self::ROWS_PER_TYPE)->values()->all(),
            'index_url' => $indexUrl,
            'open_label' => $openLabel,
            'scan_limited' => $scanned->count() > self::SCAN_LIMIT,
        ];
    }
}
