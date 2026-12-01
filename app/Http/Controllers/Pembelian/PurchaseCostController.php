<?php

namespace App\Http\Controllers\Pembelian;

use App\Exceptions\ClosedPeriodException;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\PurchaseCost;
use App\Services\PurchaseCostService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Landed cost v2 Step 2: biaya pihak ke-3 (REF) pada Invoice Pembelian. Akses: pembelian.invoices.costs. */
class PurchaseCostController extends Controller
{
    public function __construct(private PurchaseCostService $service) {}

    public function store(Request $request, Invoice $invoice): RedirectResponse
    {
        $data = $request->validate([
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency_id' => ['required', 'integer'],
            'cost_date' => ['required', 'date'],
            'masuk_hpp' => ['required', 'boolean'],
            'expense_coa_id' => ['nullable', 'integer'],
        ], [
            'description.required' => 'Isi keterangan biaya (mis. Trucking Priok, Biaya notul).',
            'amount.required' => 'Isi nominal biaya.',
            'amount.gt' => 'Nominal biaya harus lebih dari 0.',
            'cost_date.required' => 'Isi tanggal biaya.',
        ]);

        return $this->run(function () use ($invoice, $data) {
            $cost = $this->service->addThirdPartyCost($invoice, $data, Auth::user());

            return "{$cost->number} tersimpan dan diposting" . ($cost->masuk_hpp ? ': HPP barang invoice ini sudah diperbarui.' : ' ke akun beban.')
                . ' Hutang vendor dibuat nanti di Tagihan Biaya Vendor.';
        }, $invoice, 'Biaya gagal disimpan');
    }

    public function cancel(Request $request, Invoice $invoice, PurchaseCost $purchaseCost): RedirectResponse
    {
        abort_unless((int) $purchaseCost->invoice_id === (int) $invoice->id, 404);

        return $this->run(function () use ($request, $purchaseCost) {
            $this->service->cancelCost($purchaseCost, Auth::user(), (string) $request->input('cancel_reason', ''));

            return "{$purchaseCost->number} dibatalkan: jurnal dibalik dan HPP stok yang masih ada diturunkan kembali.";
        }, $invoice, 'REF gagal dibatalkan');
    }

    private function run(callable $fn, Invoice $invoice, string $failed): RedirectResponse
    {
        $back = redirect()->to(route('pembelian.invoices.show', $invoice) . '#biaya-pembelian');
        try {
            return $back->with('success', $fn());
        } catch (ValidationException $e) {
            return $back->withErrors($e->errors(), 'costs')->withInput()->with('error', collect($e->errors())->flatten()->first());
        } catch (ClosedPeriodException $e) {
            return $back->withInput()->with('error', "{$failed}: {$e->getMessage()} Solusi: pakai tanggal di periode yang masih terbuka, atau minta Finance membuka periode tersebut.");
        } catch (Throwable $e) {
            Log::error('Biaya landed cost invoice gagal', ['invoice_id' => $invoice->id, 'error' => $e->getMessage()]);

            return $back->withInput()->with('error', "{$failed}: {$e->getMessage()}. Solusi: periksa isian lalu coba lagi; bila berulang hubungi tim IT.");
        }
    }
}
