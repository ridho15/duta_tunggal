<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerMerge;
use App\Services\CustomerMerger;
use App\Support\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Gabung customer dobel dari aplikasi (dan membatalkannya). Hanya Owner / Super Admin. */
class CustomerMergeController extends Controller
{
    public function create(Request $request, Customer $customer, CustomerMerger $merger): View
    {
        $this->authorizeSuper();
        abort_if($customer->merged_into, 404);

        $duplicate = $request->integer('merged_id') ? Customer::whereNull('merged_into')->find($request->integer('merged_id')) : null;

        return view('master.customer.merge', [
            'customer' => $customer,
            'duplicate' => $duplicate,
            'blocker' => $duplicate ? $merger->blocker($customer, $duplicate) : null,
            'snapshots' => $duplicate ? ['survivor' => $merger->snapshot($customer), 'merged' => $merger->snapshot($duplicate)] : null,
        ]);
    }

    public function store(Request $request, Customer $customer, CustomerMerger $merger): RedirectResponse
    {
        $this->authorizeSuper();
        $validated = $request->validate([
            'merged_id' => ['required', 'integer', 'exists:customers,id'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'merged_id.required' => 'Pilih customer dobel yang akan digabung.',
            'reason.required' => 'Alasan penggabungan wajib diisi.',
            'reason.min' => 'Alasan penggabungan minimal 10 karakter.',
        ]);
        $duplicate = Customer::findOrFail($validated['merged_id']);

        try {
            $merger->merge($customer, $duplicate, $validated['reason']);
        } catch (ValidationException $e) {
            return back()->withInput()->with('error', collect($e->errors())->flatten()->first());
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage() . ' Tidak ada data yang berubah.');
        }

        return redirect()->route('master.customers.show', $customer)
            ->with('success', "{$duplicate->name} (kode {$duplicate->getDisplayCode()}) sudah digabung ke customer ini. Semua dokumen dan titipan dana pindah ke sini; bisa dibatalkan dari Riwayat Penggabungan.");
    }

    public function revert(Request $request, CustomerMerge $merge, CustomerMerger $merger): RedirectResponse
    {
        $this->authorizeSuper();
        $validated = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.required' => 'Alasan pembatalan wajib diisi.',
            'reason.min' => 'Alasan pembatalan minimal 10 karakter.',
        ]);

        try {
            $merger->revert($merge, $validated['reason']);
        } catch (ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('master.customers.show', $merge->merged_id)
            ->with('success', 'Penggabungan dibatalkan. Customer ini aktif lagi dengan dokumen dan titipan dana miliknya; dokumen yang dibuat setelah penggabungan tetap di customer tujuan.');
    }

    private function authorizeSuper(): void
    {
        abort_unless(Access::isSuper(Auth::user()), 403, 'Gabung customer hanya untuk Owner atau Super Admin. Minta Owner melakukannya.');
    }
}
