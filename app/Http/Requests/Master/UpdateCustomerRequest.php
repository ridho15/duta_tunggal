<?php

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $customerId = $this->route('customer') instanceof \App\Models\Customer
            ? $this->route('customer')->id
            : $this->route('customer');

        return [
            'code' => [
                'required',
                'string',
                'max:255',
                Rule::unique('customers', 'code')->ignore($customerId),
            ],
            'name' => 'required|string|max:255',
            'perusahaan' => 'required|string|max:255',
            'nik_npwp' => 'required|string|max:255',
            'cabang_id' => 'nullable|exists:cabangs,id',
            'address' => 'required|string|max:255',
            'telephone' => 'nullable|string|max:50',
            'phone' => 'required|string|max:50',
            'email' => 'nullable|email|max:255',
            'fax' => 'nullable|string|max:50',
            'tipe' => 'required|in:PKP,PRI',
            'tipe_pembayaran' => 'required|in:Bebas,COD (Bayar Lunas),Kredit',
            'tempo_kredit' => 'required|integer|min:1|max:3650',
            'kredit_limit' => 'required|numeric|min:1',
            'isSpecial' => 'nullable|boolean',
            'is_tipe_2' => 'nullable|boolean',
            'is_tipe_3' => ['nullable', 'boolean', function (string $attribute, mixed $value, \Closure $fail) {
                if ($this->boolean('is_tipe_3') && $this->boolean('is_tipe_2')) {
                    $fail(\App\Models\Customer::PESAN_SATU_TIPE);
                }
            }],
            'keterangan' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        // Keputusan Ko Handy 5 Des 2026: SEMUA customer wajib punya limit kredit (Rp) dan tempo kredit (hari).
        return [
            'tempo_kredit.required' => 'Tempo kredit wajib diisi. Solusi: isi jumlah hari tempo, minimal 1.',
            'tempo_kredit.min' => 'Tempo kredit wajib lebih dari 0 hari. Solusi: isi jumlah hari tempo yang disepakati, minimal 1.',
            'kredit_limit.required' => 'Limit kredit wajib diisi. Solusi: isi plafon kredit dalam rupiah.',
            'kredit_limit.min' => 'Limit kredit wajib lebih dari Rp 0. Solusi: isi plafon kredit yang disetujui untuk customer ini.',
        ];
    }

    public function attributes(): array
    {
        return [
            'code' => 'Kode Customer',
            'name' => 'Nama Customer',
            'perusahaan' => 'Nama Perusahaan',
            'nik_npwp' => 'NIK / NPWP',
            'cabang_id' => 'Cabang',
            'address' => 'Alamat',
            'telephone' => 'Nomor Telepon',
            'phone' => 'Nomor Handphone',
            'email' => 'Alamat Email',
            'fax' => 'Nomor Fax',
            'tipe' => 'Tipe Customer (PKP/PRI)',
            'tipe_pembayaran' => 'Tipe Pembayaran',
            'tempo_kredit' => 'Tempo Kredit (Hari)',
            'kredit_limit' => 'Kredit Limit (Rp)',
        ];
    }
}
