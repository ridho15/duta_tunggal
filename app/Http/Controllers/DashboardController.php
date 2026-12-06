<?php

namespace App\Http\Controllers;

use App\Models\Cabang;
use App\Services\Dashboard\ExecutiveDashboardService;
use App\Services\Dashboard\TaskListService;
use App\Support\Access;
use App\Support\MenuAccess;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    public function __construct(
        protected ExecutiveDashboardService $executiveDashboardService,
        protected TaskListService $taskList,
    ) {}

    /**
     * Satu beranda untuk semua peran (Des 2026): "apa yang harus saya kerjakan".
     * - Semua user: persetujuan yang menunggu dia + antrean kerja sesuai hak aksesnya (TaskListService).
     * - Super Admin / Owner / Finance yang punya akses Kas & Bank atau Laporan Keuangan: ditambah posisi uang dan laba.
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $isSuper = MenuAccess::isSuper($user);
        $userCodes = MenuAccess::codesFor($user);

        $isExecutive = ($isSuper || in_array('OWN', $userCodes) || in_array('FIN', $userCodes))
            && (Access::allowsRoute('keuangan.cashbank.index', $user) || Access::allowsRoute('laporan.financial.index', $user));

        // Cabang: Super Admin bebas memilih (bawaan semua). User lain: cabang penugasannya; pilihan muncul bila lebih dari satu.
        $restricted = ! $isSuper && $user->cabang_id;
        $allowedIds = $restricted ? array_map('intval', $user->cabangIds()) : null;
        $cabangs = Cabang::query()->when($restricted, fn ($q) => $q->whereIn('id', $allowedIds))
            ->orderBy('kode')->get(['id', 'kode', 'nama']);

        $picked = $request->query('cabang_id');
        $picked = ($picked === null || $picked === '' || $picked === 'all') ? null : (int) $picked;
        if ($picked !== null && ! $cabangs->contains('id', $picked)) {
            $picked = null;
        }
        // Angka uang hanya per satu cabang atau semua perusahaan: eksekutif terbatas cabang selalu melihat satu cabangnya.
        if ($picked === null && $restricted && $isExecutive) {
            $picked = in_array((int) $user->cabang_id, $allowedIds, true) ? (int) $user->cabang_id : ($allowedIds[0] ?? null);
        }
        $scopeIds = $picked !== null ? [$picked] : $allowedIds;
        $refresh = $request->has('refresh');

        $data = $this->taskList->forUser($user, $scopeIds, $refresh);
        if ($isExecutive) {
            $data += $this->executiveDashboardService->getDashboardData($user, $picked, $refresh);
        }

        return view('dashboard', $data + [
            'isExecutive' => $isExecutive,
            'user' => $user,
            'todayFormatted' => Carbon::now()->locale('id')->isoFormat('dddd, D MMMM Y'),
            'filterCabangId' => $picked,
            'cabangs' => $cabangs,
            'canChooseCabang' => $cabangs->count() > 1,
            'canChooseAllCabang' => ! $restricted || ! $isExecutive,
            'activeCabangName' => $picked !== null ? ($cabangs->firstWhere('id', $picked)?->nama ?? 'Cabang') : ($restricted && $cabangs->count() === 1 ? $cabangs->first()->nama : 'Semua cabang'),
        ]);
    }

    /**
     * Saran untuk kolom "Cari menu" (dimuat saat kolom pertama kali dibuka): antrean kerja user dari TaskListService,
     * cabang sesuai penugasan, memakai cache yang sama dengan Beranda. Persetujuan cukup satu baris ringkas.
     */
    public function suggestions(Request $request): JsonResponse
    {
        $user = Auth::user();
        $restricted = ! MenuAccess::isSuper($user) && $user->cabang_id;
        $data = $this->taskList->forUser($user, $restricted ? array_map('intval', $user->cabangIds()) : null);

        $items = [];
        $approvalCount = collect($data['approvals']['groups'] ?? [])->sum('count');
        if ($approvalCount > 0) {
            $items[] = ['label' => 'Periksa ' . formatNumber($approvalCount) . ' dokumen yang menunggu persetujuan', 'url' => route('dashboard')];
        }
        foreach ($data['tasks'] as $task) {
            $items[] = ['label' => $task['action'] . ': ' . $task['title'], 'url' => $task['url']];
        }

        return response()->json(['items' => array_slice($items, 0, 5)]);
    }
}
