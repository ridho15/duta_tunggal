<?php

namespace App\Http\Controllers\Pengaturan;

use App\Helpers\MoneyHelper;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRule;
use App\Support\MenuAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

/**
 * Aturan Persetujuan (T3.1, D6): ambang nominal dan peran penyetuju Quotation / Sales Order / Nota Kredit.
 * Hanya Owner / Super Admin / Admin (Spesifikasi UI/UX 5.2); perubahan tercatat lewat activity log model.
 */
class ApprovalRuleController extends Controller
{
    private function authorizeAccess(): void
    {
        abort_unless(MenuAccess::isSuper(Auth::user()), 403, 'Aturan Persetujuan hanya untuk Owner, Super Admin, dan Admin.');
    }

    public function index(): View
    {
        $this->authorizeAccess();

        $rules = ApprovalRule::query()->orderBy('document_type')->orderBy('above_amount')->get();

        return view('pengaturan.approval-rules.index', [
            'rules' => $rules,
            'autoMax' => \App\Services\SaleOrderAutoApproval::maxAmount(),
            'autoFromQuotation' => \App\Services\SaleOrderAutoApproval::fromQuotationEnabled(),
            'quoteAutoEnabled' => \App\Services\QuotationAutoApproval::enabled(),
            'quoteAutoMax' => \App\Services\QuotationAutoApproval::maxAmount(),
            'roundingLimit' => \App\Services\CustomerReceiptAllocator::roundingLimit(),
        ]);
    }

    /** Approve otomatis SO: batas grand total & SO dari Penawaran yang sudah di-approve. */
    public function updateAutoSaleOrder(Request $request): RedirectResponse
    {
        $this->authorizeAccess();
        $request->merge(['auto_max' => filled($request->input('auto_max')) ? MoneyHelper::safeParse($request->input('auto_max')) : 0]);
        $data = $request->validate([
            'auto_max' => ['required', 'numeric', 'min:0', 'max:999999999999'],
        ], [
            'auto_max.numeric' => 'Batas approve otomatis harus angka rupiah, misalnya 50.000.000.',
            'auto_max.min' => 'Batas approve otomatis tidak boleh minus. Isi 0 untuk mematikan.',
        ]);

        \App\Models\AppSetting::set(\App\Services\SaleOrderAutoApproval::KEY_MAX, (string) (float) $data['auto_max'], 'Batas grand total SO yang disetujui otomatis (0 = nonaktif)');
        \App\Models\AppSetting::set(\App\Services\SaleOrderAutoApproval::KEY_FROM_QUOTATION, $request->boolean('auto_from_quotation') ? '1' : '0', 'SO dari Penawaran yang sudah di-approve langsung disetujui');
        if ($request->has('quote_auto_present')) {
            $quoteMax = filled($request->input('quote_auto_max')) ? (float) MoneyHelper::safeParse($request->input('quote_auto_max')) : 0.0;
            if ($quoteMax < 0) {
                return back()->withInput()->withErrors(['quote_auto_max' => 'Batas penawaran tidak boleh minus. Kosongkan atau isi 0 untuk tanpa batas.']);
            }
            \App\Models\AppSetting::set(\App\Services\QuotationAutoApproval::KEY_ENABLED, $request->boolean('quote_auto') ? '1' : '0', 'Penawaran yang semua harganya sesuai batas langsung disetujui');
            \App\Models\AppSetting::set(\App\Services\QuotationAutoApproval::KEY_MAX, (string) $quoteMax, 'Batas nilai penawaran yang disetujui otomatis (0 = tanpa batas)');
        }

        return redirect()->route('settings.approval-rules.index')->with('success', 'Pengaturan approve otomatis SO & Penawaran tersimpan. Berlaku untuk dokumen yang diajukan setelah ini.');
    }

    /** Batas selisih pembayaran per invoice yang boleh diselesaikan ke akun Pembulatan di Terima Pembayaran. */
    public function updateReceiptRounding(Request $request): RedirectResponse
    {
        $this->authorizeAccess();
        $request->merge(['rounding_limit' => filled($request->input('rounding_limit')) ? MoneyHelper::safeParse($request->input('rounding_limit')) : 0]);
        $data = $request->validate([
            'rounding_limit' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ], [
            'rounding_limit.numeric' => 'Batas selisih harus angka rupiah, misalnya 100.000.',
            'rounding_limit.min' => 'Batas selisih tidak boleh minus. Isi 0 untuk mematikan.',
        ]);

        \App\Models\AppSetting::set(\App\Services\CustomerReceiptAllocator::LIMIT_SETTING, (string) (float) $data['rounding_limit'], 'Batas selisih pembayaran per invoice ke akun Pembulatan (0 = hanya selisih Rp 1)');

        return redirect()->route('settings.approval-rules.index')->with('success', 'Batas selisih pembayaran tersimpan: ' . MoneyHelper::rupiah($data['rounding_limit']) . ' per invoice.');
    }

    public function create(): View
    {
        $this->authorizeAccess();

        return view('pengaturan.approval-rules.create', ['rule' => new ApprovalRule(['is_active' => true]), 'roles' => $this->roleNames()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAccess();

        $rule = ApprovalRule::create($this->validated($request));

        return redirect()->route('settings.approval-rules.index')->with('success', "Aturan '{$rule->label}' berhasil ditambahkan.");
    }

    public function edit(ApprovalRule $approvalRule): View
    {
        $this->authorizeAccess();

        return view('pengaturan.approval-rules.edit', ['rule' => $approvalRule, 'roles' => $this->roleNames()]);
    }

    public function update(Request $request, ApprovalRule $approvalRule): RedirectResponse
    {
        $this->authorizeAccess();

        $approvalRule->update($this->validated($request));

        return redirect()->route('settings.approval-rules.index')->with('success', "Aturan '{$approvalRule->label}' berhasil diperbarui.");
    }

    private function roleNames(): array
    {
        return Role::query()->orderBy('name')->pluck('name')->all();
    }

    private function validated(Request $request): array
    {
        // Input rupiah bertopeng ("1.000.000") diubah ke angka; kosong tetap null (= tanpa batas).
        foreach (['above_amount', 'up_to_amount'] as $field) {
            $request->merge([$field => filled($request->input($field)) ? MoneyHelper::safeParse($request->input($field)) : null]);
        }

        $data = $request->validate([
            'document_type' => ['required', 'in:'.implode(',', array_keys(ApprovalRule::TYPES))],
            'label' => ['required', 'string', 'max:120'],
            'above_amount' => ['nullable', 'numeric', 'min:0'],
            // Rentang terbalik membuat aturan tidak pernah cocok tanpa pesan apa pun.
            'up_to_amount' => ['nullable', 'numeric', 'min:0', 'gt:above_amount'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['string', 'exists:roles,name'],
            'approver_label' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
        ], [
            'up_to_amount.gt' => 'Batas atas harus lebih besar dari batas bawah.',
            'roles.required' => 'Pilih minimal satu peran penyetuju.',
        ]);

        $data['is_active'] = $request->boolean('is_active');

        return $data;
    }
}
