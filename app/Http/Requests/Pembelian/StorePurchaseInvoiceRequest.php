<?php

namespace App\Http\Requests\Pembelian;

use Illuminate\Foundation\Http\FormRequest;

class StorePurchaseInvoiceRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => 'required|exists:suppliers,id',
            'purchase_receipts' => 'required|array|min:1',
            'purchase_receipts.*' => 'exists:purchase_receipts,id',
            'invoice_date' => 'required|date',
            'due_date' => 'required|date|after_or_equal:invoice_date',
            'supplier_invoice_number' => 'nullable|string|max:100',
            'tax_invoice_number' => 'nullable|string|max:100',
            'cabang_id' => 'nullable|exists:cabangs,id',
            'other_fee' => 'nullable|numeric|min:0',
            // Biaya dari supplier barang per baris (landed cost v2 Step 1); masuk_hpp 1 = diserap ke HPP, 0 = beban
            'fees' => 'nullable|array|max:20',
            'fees.*.name' => 'nullable|string|max:100',
            'fees.*.amount' => 'nullable|numeric|min:0',
            'fees.*.masuk_hpp' => 'nullable|boolean',
            'expense_coa_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:1000',
            'action' => 'nullable|string|in:save_draft,save_and_post',
            'items' => 'nullable|array',
            'items.*.purchase_receipt_item_id' => 'nullable|integer',
            'items.*.product_id' => 'required_with:items|exists:products,id',
            'items.*.quantity' => 'required_with:items|numeric|min:0.001',
            'items.*.price' => 'required_with:items|numeric|min:0',
            'items.*.po_price' => 'nullable|numeric|min:0',
            'items.*.tax_rate' => 'nullable|numeric|min:0|max:100',
            // DPP/PPN sesuai Faktur Pajak supplier (kosong = hitungan sistem) — PurchaseInvoiceTaxAdjustment
            'faktur_dpp' => 'nullable|numeric|min:0',
            'faktur_ppn' => 'nullable|numeric|min:0',
        ];
    }

    /**
     * Custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'supplier_id.required' => 'Pemasok (Supplier) wajib dipilih.',
            'supplier_id.exists' => 'Pemasok yang dipilih tidak ditemukan.',
            'purchase_receipts.required' => 'Minimal satu Penerimaan Barang (GRN) wajib dipilih.',
            'purchase_receipts.min' => 'Minimal satu Penerimaan Barang (GRN) wajib dipilih.',
            'invoice_date.required' => 'Tanggal Faktur wajib diisi.',
            'invoice_date.date' => 'Format Tanggal Faktur tidak valid.',
            'due_date.required' => 'Tanggal Jatuh Tempo wajib diisi.',
            'due_date.after_or_equal' => 'Tanggal Jatuh Tempo harus sama atau setelah Tanggal Faktur.',
            'other_fee.numeric' => 'Biaya lain / pengiriman harus berupa angka.',
            'other_fee.min' => 'Biaya lain / pengiriman tidak boleh bernilai negatif.',
            'fees.*.amount.numeric' => 'Nominal biaya supplier harus berupa angka.',
            'fees.*.amount.min' => 'Nominal biaya supplier tidak boleh negatif.',
        ];
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'supplier_id' => 'Pemasok',
            'purchase_receipts' => 'Penerimaan Barang (GRN)',
            'invoice_date' => 'Tanggal Faktur',
            'due_date' => 'Tanggal Jatuh Tempo',
            'supplier_invoice_number' => 'Nomor Faktur Pemasok',
            'tax_invoice_number' => 'Nomor Faktur Pajak',
            'other_fee' => 'Biaya Lain / Ongkir',
        ];
    }
}
