<?php

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('coretax_code')) {
            $code = trim((string) $this->input('coretax_code', ''));
            $this->merge(['coretax_code' => $code === '' ? null : $code]);
        }
    }

    public function rules(): array
    {
        $category = $this->route('kategori') ?? $this->route('product_category');
        $categoryId = is_object($category) ? $category->id : $category;

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('product_categories', 'name')->ignore($categoryId),
            ],
            'kode' => [
                'required',
                'string',
                'max:50',
                Rule::unique('product_categories', 'kode')->ignore($categoryId),
            ],
            'coretax_code' => ['nullable', 'regex:/^\d{6}$/'],
            'kenaikan_harga' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'diskon_tipe_2' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'diskon_tipe_3' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Nama kategori wajib diisi.',
            'name.unique' => 'Nama kategori sudah digunakan oleh kategori lain.',
            'kode.required' => 'Kode kategori wajib diisi.',
            'kode.unique' => 'Kode kategori sudah digunakan oleh kategori lain.',
            'coretax_code.regex' => 'Kode Barang Coretax harus 6 angka (contoh 741100). Kosongkan bila belum ada.',
            'kenaikan_harga.numeric' => 'Persentase kenaikan harga harus berupa angka.',
            'kenaikan_harga.min' => 'Kenaikan harga minimal 0%.',
            'kenaikan_harga.max' => 'Kenaikan harga maksimal 100%.',
        ];
    }
}
