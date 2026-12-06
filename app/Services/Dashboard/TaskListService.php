<?php

namespace App\Services\Dashboard;

use App\Models\AccountPayable;
use App\Models\AccountReceivable;
use App\Models\CustomerReceipt;
use App\Models\DeliveryOrder;
use App\Models\InventoryStock;
use App\Models\Invoice;
use App\Models\SaleOrder;
use App\Models\SuratJalan;
use App\Models\User;
use App\Services\SaleOrderDeliveryProgress;
use App\Support\Access;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Beranda semua peran: "apa yang harus saya kerjakan sekarang".
 *
 * Satu daftar tugas, tiap tugas = jumlah dokumen nyata + satu tombol ke antrean kerjanya. Tugas hanya muncul bila user
 * punya akses ke tombolnya (Access::allowsRoute), jadi Sales, Gudang, Kasir, Finance dan Owner memakai halaman yang sama
 * dan masing-masing hanya melihat pekerjaannya. Persetujuan (Setujui / Tolak) dari PendingApprovalService ada di atas.
 */
class TaskListService
{
    /** Hitungan antrean di-cache singkat per lingkup cabang (bukan per user); filter akses dilakukan sesudahnya. */
    public const CACHE_TTL_SECONDS = 120;

    public function __construct(private PendingApprovalService $pendingApprovals) {}

    /**
     * @param  array<int>|null  $cabangIds  null = semua cabang
     * @return array{approvals: array, tasks: array<int, array>, today: array<int, array>, computed_at: string}
     */
    public function forUser(User $user, ?array $cabangIds, bool $forceRefresh = false): array
    {
        $today = Carbon::today();
        $scope = $cabangIds === null ? 'all' : implode('-', $cabangIds);
        $key = sprintf('dashboard_tasks_v1_%s_%s', $scope, $today->toDateString());
        if ($forceRefresh) {
            Cache::forget($key);
        }
        $counts = Cache::remember($key, self::CACHE_TTL_SECONDS, fn () => $this->counts($cabangIds, $today) + [
            'computed_at' => Carbon::now()->format('H:i'),
        ]);

        // Satu cabang dipilih: persetujuan cabang itu saja. Lebih dari satu / semua: PendingApprovalService + scope cabang
        // model yang menyaring dokumen yang boleh dilihat user.
        $approvals = $this->pendingApprovals->forUser($user, $cabangIds !== null && count($cabangIds) === 1 ? $cabangIds[0] : null);

        return [
            'approvals' => $approvals,
            'tasks' => $this->tasks($user, $counts),
            'today' => $this->doneToday($user, $counts),
            'computed_at' => $counts['computed_at'],
        ];
    }

    private function tasks(User $user, array $c): array
    {
        $can = fn (string $route) => Access::allowsRoute($route, $user);
        $n = fn ($v) => number_format((int) $v, 0, ',', '.');
        $rp = fn ($v) => formatCurrencyNoDecimal(round((float) $v));
        $tasks = [];

        if ($c['ar_overdue_count'] > 0 && $can('penjualan.receipts.create')) {
            $tasks[] = [
                'key' => 'ar_overdue', 'urgent' => true, 'count' => $c['ar_overdue_count'],
                'title' => $n($c['ar_overdue_count']) . ' invoice penjualan lewat jatuh tempo',
                'detail' => $rp($c['ar_overdue_amount']) . ' dari ' . $n($c['ar_overdue_customers']) . ' customer',
                'action' => 'Tagih', 'url' => route('penjualan.invoices.index', ['tab' => 'overdue']),
            ];
        }
        if (($c['ap_overdue_count'] + $c['ap_due_soon_count']) > 0 && $can('pembelian.payments.create')) {
            $overdue = $c['ap_overdue_count'] > 0;
            $tasks[] = [
                'key' => 'ap_due', 'urgent' => $overdue, 'count' => $overdue ? $c['ap_overdue_count'] : $c['ap_due_soon_count'],
                'title' => $overdue
                    ? $n($c['ap_overdue_count']) . ' tagihan supplier lewat jatuh tempo'
                    : $n($c['ap_due_soon_count']) . ' tagihan supplier jatuh tempo dalam 7 hari',
                'detail' => $overdue
                    ? $rp($c['ap_overdue_amount']) . ($c['ap_due_soon_count'] > $c['ap_overdue_count'] ? ', ditambah ' . $n($c['ap_due_soon_count'] - $c['ap_overdue_count']) . ' tagihan jatuh tempo 7 hari ke depan' : '')
                    : $rp($c['ap_due_soon_amount']),
                'action' => 'Bayar', 'url' => route('pembelian.invoices.index', ['tab' => $overdue ? 'overdue' : 'unpaid']),
            ];
        }
        if ($c['do_waiting'] > 0 && $can('gudang.kiriman.index')) {
            $tasks[] = [
                'key' => 'do_waiting', 'urgent' => false, 'count' => $c['do_waiting'],
                'title' => $n($c['do_waiting']) . ' DO menunggu disiapkan gudang',
                'detail' => 'Cek stok, siapkan barang, lalu terbitkan surat jalan',
                'action' => 'Siapkan', 'url' => route('gudang.kiriman.index'),
            ];
        }
        if ($c['so_without_do'] > 0 && $can('penjualan.do.create')) {
            $tasks[] = [
                'key' => 'so_without_do', 'urgent' => ($c['so_without_do_days'] ?? 0) >= 3, 'count' => $c['so_without_do'],
                'title' => $n($c['so_without_do']) . ' SO disetujui belum dibuatkan DO',
                'detail' => $c['so_without_do_days'] !== null ? 'Terlama ' . $n($c['so_without_do_days']) . ' hari' : null,
                'action' => 'Buat DO', 'url' => route('penjualan.so.index', ['tab' => 'perlu_tindakan']),
            ];
        }
        if ($c['sj_unbilled'] > 0 && $can('penjualan.invoices.create')) {
            $tasks[] = [
                'key' => 'sj_unbilled', 'urgent' => false, 'count' => $c['sj_unbilled'],
                'title' => $n($c['sj_unbilled']) . ' surat jalan belum dibuatkan invoice',
                'detail' => 'Barang sudah dikirim, tagihannya belum terbit',
                'action' => 'Buat invoice', 'url' => route('penjualan.sj.index', ['tab' => 'terbit']),
            ];
        }
        if ($c['low_stock'] > 0 && ($can('gudang.stok.index') || $can('pembelian.po.create'))) {
            $tasks[] = [
                'key' => 'low_stock', 'urgent' => false, 'count' => $c['low_stock'],
                'title' => $n($c['low_stock']) . ' produk di bawah stok minimum',
                'detail' => $c['out_of_stock'] > 0 ? $n($c['out_of_stock']) . ' di antaranya habis' : null,
                'action' => 'Cek stok',
                'url' => $can('gudang.stok.index') ? route('gudang.stok.index', ['status' => 'low_stock']) : route('pembelian.po.create'),
            ];
        }

        // Yang lewat tempo / terlambat lebih dulu, urutan lain tetap (uang, kirim, tagih, stok).
        usort($tasks, fn ($a, $b) => $b['urgent'] <=> $a['urgent']);

        return $tasks;
    }

    private function doneToday(User $user, array $c): array
    {
        $can = fn (string $route) => Access::allowsRoute($route, $user);
        $items = [];
        if ($can('penjualan.so.index')) {
            $items[] = ['label' => 'SO disetujui', 'count' => $c['today_so'], 'url' => route('penjualan.so.index')];
        }
        if ($can('penjualan.invoices.index')) {
            $items[] = ['label' => 'invoice terbit', 'count' => $c['today_invoices'], 'url' => route('penjualan.invoices.index')];
        }
        if ($can('penjualan.receipts.index')) {
            $items[] = ['label' => 'pembayaran diterima', 'count' => $c['today_receipts'], 'url' => route('penjualan.receipts.index')];
        }

        return $items;
    }

    /** @param array<int>|null $cabangIds */
    private function counts(?array $cabangIds, Carbon $today): array
    {
        $inCabang = fn ($q) => $cabangIds === null ? $q : $q->whereIn('cabang_id', $cabangIds);

        $ar = $inCabang(AccountReceivable::query())->where('status', '!=', 'Lunas')->where('remaining', '>', 0)
            ->whereHas('invoice', fn ($q) => $q->whereDate('due_date', '<', $today));

        $ap = $inCabang(AccountPayable::query())->where('status', '!=', 'Lunas')->where('remaining', '>', 0);
        $apOverdue = (clone $ap)->whereHas('invoice', fn ($q) => $q->whereDate('due_date', '<', $today));
        $apDueSoon = (clone $ap)->whereHas('invoice', fn ($q) => $q->whereDate('due_date', '<=', $today->copy()->addDays(7)));

        $undelivered = $inCabang(SaleOrder::query())->whereIn('status', SaleOrder::DELIVERABLE_STATUSES)
            ->whereHas('saleOrderItem', fn ($i) => $i->whereRaw(SaleOrderDeliveryProgress::availableQuantitySql('sale_order_items') . ' > 0'));
        $oldestUndelivered = (clone $undelivered)->min('approve_at');

        $doWaiting = DeliveryOrder::query()->whereNull('returned_at')
            ->whereIn('status', ['request_stock', 'request_approve', 'approved', 'confirmed'])->whereDoesntHave('suratJalan')
            ->when($cabangIds !== null, fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->whereIn('cabang_id', $cabangIds)));

        $unbilled = $inCabang(SuratJalan::query())->where('status', SuratJalan::STATUS_ISSUED)
            ->get()->reject(fn (SuratJalan $sj) => $sj->isInvoiced())->count();

        $low = InventoryStock::query()->where('qty_min', '>', 0)->whereColumn('qty_available', '<=', 'qty_min')
            ->when($cabangIds !== null, fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->whereIn('cabang_id', $cabangIds)));

        return [
            'ar_overdue_count' => (clone $ar)->count(),
            'ar_overdue_amount' => (float) (clone $ar)->sum('remaining'),
            'ar_overdue_customers' => (clone $ar)->distinct('customer_id')->count('customer_id'),
            'ap_overdue_count' => (clone $apOverdue)->count(),
            'ap_overdue_amount' => (float) (clone $apOverdue)->sum('remaining'),
            'ap_due_soon_count' => (clone $apDueSoon)->count(),
            'ap_due_soon_amount' => (float) (clone $apDueSoon)->sum('remaining'),
            'so_without_do' => (clone $undelivered)->count(),
            'so_without_do_days' => $oldestUndelivered ? (int) Carbon::parse($oldestUndelivered)->startOfDay()->diffInDays($today) : null,
            'do_waiting' => $doWaiting->count(),
            'sj_unbilled' => $unbilled,
            'low_stock' => (clone $low)->distinct('product_id')->count('product_id'),
            'out_of_stock' => (clone $low)->where('qty_available', '<=', 0)->distinct('product_id')->count('product_id'),
            'today_so' => $inCabang(SaleOrder::query())->whereDate('approve_at', $today)->count(),
            'today_invoices' => $inCabang(Invoice::query())->where('from_model_type', SaleOrder::class)->whereDate('created_at', $today)->count(),
            'today_receipts' => $inCabang(CustomerReceipt::query())->whereDate('created_at', $today)->count(),
        ];
    }
}
