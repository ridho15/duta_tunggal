<?php

namespace App\Http\Requests\Master;

use Illuminate\Foundation\Http\FormRequest;

class StoreUnitOfMeasureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Kode satuan Coretax ditulis seragam huruf besar tanpa spasi (um.0021 -> UM.0021)
        $code = strtoupper(trim((string) $this->input('coretax_code', '')));
        $this->merge(['coretax_code' => $code === '' ? null : $code]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', 'unique:unit_of_measures,name'],
            'abbreviation' => ['required', 'string', 'max:50', 'unique:unit_of_measures,abbreviation'],
            'coretax_code' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(config('coretax.units')))],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Nama satuan wajib diisi.',
            'name.unique' => 'Nama satuan sudah terdaftar.',
            'abbreviation.required' => 'Singkatan / simbol satuan wajib diisi.',
            'abbreviation.unique' => 'Singkatan satuan sudah terdaftar.',
            'coretax_code.in' => 'Kode satuan Coretax tidak ada di daftar resmi Coretax. Pilih dari daftar.',
        ];
    }
}
