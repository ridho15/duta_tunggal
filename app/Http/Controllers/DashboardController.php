<?php

namespace App\Http\Controllers;

use App\Models\Cabang;
use App\Models\CustomerReceipt;
use App\Models\DeliveryOrder;
use App\Models\Invoice;
use App\Models\SaleOrder;
use App\Models\SuratJalan;
use App\Services\Dashboard\ExecutiveDashboardService;
use App\Support\Access;
use App\Support\MenuAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    public function __construct(
        protected ExecutiveDashboardService $executiveDashboardService
    ) {}

    /**
     * Tampilkan Beranda / Dashboard terpadu berbasis peran pengguna.
     * - Super Admin / Owner / Finance (OWN, FIN): Dashboard Owner (persetujuan, uang, laba, sinyal operasional).
     * - Staf Operasional (Kasir, Sales, Gudang, dll): Beranda Tugas Saya (Mockup E1).
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $isSuper = MenuAccess::isSuper($user);
        $userCodes = MenuAccess::codesFor($user);

        // Akses Dashboard Eksekutif: Super Admin, Owner, Finance (OWN / FIN) yang centang aksesnya masih memuat
        // data uang. Peran salinan Admin tanpa Kas & Bank / Laporan Keuangan mendapat Beranda Tugas Saya.
        $isExecutive = ($isSuper || in_array('OWN', $userCodes) || in_array('FIN', $userCodes))
            && (Access::allowsRoute('keuangan.cashbank.index', $user) || Access::allowsRoute('laporan.financial.index', $user));

        if ($isExecutive) {
            return $this->executiveDashboard($request, $user, $isSuper);
        }

        return $this->operationalDashboard($request, $user, $isSuper);
    }

    /**
     * Dashboard Owner / Eksekutif: persetujuan yang menunggu user ini, posisi uang, laba bulan ini, sinyal operasional.
     */
    protected function executiveDashboard(Request $request, $user, bool $isSuper)
    {
        $cabangId = $request->query('cabang_id');
        $cabangId = ($cabangId === null || $cabangId === '' || $cabangId === 'all') ? null : (int) $cabangId;

        // User eksekutif yang dibatasi cabang hanya melihat cabang penugasannya (default: cabang utama).
        $restricted = ! $isSuper && $user->cabang_id;
        if ($restricted && ! in_array((int) $cabangId, $user->cabangIds(), true)) {
            $cabangId = (int) $user->cabang_id;
        }

        $cabangs = Cabang::query()->when($restricted, fn ($q) => $q->whereIn('id', $user->cabangIds()))
            ->orderBy('kode')->get(['id', 'kode', 'nama']);
        if ($cabangId && ! $cabangs->contains('id', $cabangId)) {
            // cabang tidak dikenal / tidak terlihat: kembali ke semua cabang (user terbatas: cabang penugasan pertama)
            $cabangId = $restricted ? (int) ($cabangs->first()->id ?? $user->cabang_id) : null;
        }

        $data = $this->executiveDashboardService->getDashboardData($user, $cabangId, $request->has('refresh'));

        return view('dashboard', array_merge($data, [
            'isExecutive'      => true,
            'user'             => $user,
            'isSuper'          => $isSuper,
            'canChooseCabang'  => ! $restricted || count($user->cabangIds()) > 1,
            'canChooseAllCabang' => ! $restricted,
            'cabangs'          => $cabangs,
            'activeCabangName' => $cabangId ? ($cabangs->firstWhere('id', $cabangId)?->nama ?? 'Cabang') : 'Semua cabang',
        ]));
    }

    /**
     * Beranda Tugas Saya untuk Staf Operasional (Mockup E1).
     */
    protected function operationalDashboard(Request $request, $user, bool $isSuper)
    {
        $cabangId = $user->cabang_id;
        $today = Carbon::today();

        // Query Builder dasar untuk SO dengan filter cabang
        $soQuery = SaleOrder::query();
        $doQuery = DeliveryOrder::query();
        $sjQuery = SuratJalan::query();
        $receiptQuery = CustomerReceipt::query();
        $invoiceQuery = Invoice::query();

        if (! $isSuper && $cabangId) {
            foreach ([$soQuery, $doQuery, $sjQuery, $receiptQuery, $invoiceQuery] as $branchQuery) {
                $branchQuery->whereIn('cabang_id', $user->cabangIds());
            }
        }

        // 1. SO Menunggu Approve Kasir (Normal / Di Atas Batas Minimum)
        $soMenungguApprove = (clone $soQuery)
            ->where('status', 'request_approve')
            ->whereNull('cashier_approved_at')
            ->count();

        // 2. SO Khusus yang perlu tindakan atasan (misal kredit limit / diskon harga khusus / menunggu approve final)
        $soPerluAtasan = (clone $soQuery)
            ->where('status', 'request_approve')
            ->whereNotNull('cashier_approved_at')
            ->whereNull('approve_at')
            ->count();

        // 3. DO Menunggu Diproses Gudang
        $doMenungguGudang = (clone $doQuery)
            ->whereIn('status', ['draft', 'approved', 'request_approve'])
            ->count();

        // 4. Surat Jalan Siap Ditagih (Terbit tetapi belum punya Invoice)
        $sjSiapDitagih = (clone $sjQuery)
            ->where('status', SuratJalan::STATUS_ISSUED)
            ->get()
            ->filter(fn ($sj) => ! $sj->isInvoiced())
            ->count();

        // Ringkasan Selesai Hari Ini
        $soApprovedHariIni = (clone $soQuery)
            ->whereIn('status', ['approved', 'confirmed', 'partially_delivered', 'completed'])
            ->whereDate('updated_at', $today)
            ->count();

        $pembayaranHariIni = (clone $receiptQuery)
            ->whereDate('created_at', $today)
            ->count();

        $invoiceHariIni = (clone $invoiceQuery)
            ->whereDate('created_at', $today)
            ->count();

        // Total tugas aktif yang menunggu tindakan
        $tugasAktif = $soMenungguApprove + $soPerluAtasan + $doMenungguGudang + $sjSiapDitagih;

        // Ambil daftar SO teratas yang memerlukan tindakan untuk tabel / list preview
        $previewOrders = (clone $soQuery)
            ->with(['customer', 'createdBy'])
            ->whereIn('status', ['request_approve', 'draft'])
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return view('dashboard', [
            'isExecutive'        => false,
            'user'               => $user,
            'todayDateFormatted' => Carbon::now()->locale('id')->isoFormat('dddd, D MMMM Y'),
            'soMenungguApprove'  => $soMenungguApprove,
            'soPerluAtasan'      => $soPerluAtasan,
            'doMenungguGudang'   => $doMenungguGudang,
            'sjSiapDitagih'      => $sjSiapDitagih,
            'tugasAktif'         => $tugasAktif,
            'soApprovedHariIni'  => $soApprovedHariIni,
            'pembayaranHariIni'  => $pembayaranHariIni,
            'invoiceHariIni'     => $invoiceHariIni,
            'previewOrders'      => $previewOrders,
        ]);
    }
}
