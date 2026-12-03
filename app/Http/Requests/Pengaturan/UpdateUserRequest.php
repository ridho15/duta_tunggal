<?php

namespace App\Http\Requests\Pengaturan;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $user = $this->route('user');
        $userId = $user instanceof User ? $user->id : $user;

        return [
            'first_name' => 'required|string|max:50',
            'last_name' => 'nullable|string|max:50',
            'username' => 'required|string|max:50|unique:users,username,' . $userId,
            'email' => 'required|email|max:255|unique:users,email,' . $userId,
            'telepon' => 'nullable|string|max:50',
            'password' => 'nullable|string|min:6|confirmed',
            'roles' => [\Illuminate\Validation\Rule::requiredIf(fn () => \App\Support\Access::canManageRoles()), 'nullable', 'array'],
            'roles.*' => 'string|exists:roles,name',
            'manage_type' => 'required|array|min:1',
            'manage_type.*' => 'string|in:all,cabang,warehouse',
            'cabang_id' => 'nullable|exists:cabangs,id',
            'warehouse_id' => 'nullable|exists:warehouses,id',
            'extra_cabang_ids' => 'nullable|array',
            'extra_cabang_ids.*' => 'integer|exists:cabangs,id',
            'extra_warehouse_ids' => 'nullable|array',
            'extra_warehouse_ids.*' => 'integer|exists:warehouses,id',
            'posisi' => 'required|string|max:50',
            'status' => 'nullable|boolean',
        ];
    }

    public function attributes(): array
    {
        return [
            'first_name' => 'Nama Depan',
            'last_name' => 'Nama Belakang',
            'username' => 'Username',
            'email' => 'Alamat Email',
            'telepon' => 'Nomor Telepon',
            'password' => 'Password Baru',
            'roles' => 'Peran / Level',
            'manage_type' => 'Akses Kelola Cabang/Gudang',
            'cabang_id' => 'Cabang',
            'warehouse_id' => 'Gudang',
            'extra_cabang_ids.*' => 'Cabang Tambahan',
            'extra_warehouse_ids.*' => 'Gudang Tambahan',
            'posisi' => 'Posisi / Jabatan',
            'status' => 'Status Pengguna',
        ];
    }

    public function messages(): array
    {
        return [
            'first_name.required' => 'Nama depan wajib diisi.',
            'username.required' => 'Username wajib diisi.',
            'username.unique' => 'Username ini sudah digunakan oleh akun lain.',
            'email.required' => 'Alamat email wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'email.unique' => 'Email ini sudah terdaftar untuk pengguna lain.',
            'password.min' => 'Password baru minimal terdiri dari 6 karakter.',
            'password.confirmed' => 'Konfirmasi password baru tidak cocok.',
            'roles.required' => 'Pilih setidaknya satu peran (role) untuk pengguna ini.',
            'manage_type.required' => 'Pilih setidaknya satu cakupan kelola (Semua / Cabang / Gudang).',
            'posisi.required' => 'Posisi / jabatan kerja wajib diisi.',
        ];
    }
}
