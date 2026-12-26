<?php

namespace App\Livewire\Settings;

use App\Livewire\Actions\Logout;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class DeleteUserForm extends Component
{
    public string $password = '';

    /**
     * Delete the currently authenticated user.
     */
    public function deleteUser(Logout $logout): void
    {
        // Akun ERP tidak boleh menghapus dirinya sendiri: jejak transaksi & audit menunjuk ke user, dan Owner terakhir bisa hilang.
        // Penghapusan/penonaktifan lewat Pengaturan > Pengguna oleh Owner/admin (audit keamanan 24 Des 2026).
        $this->addError('password', 'Akun tidak dapat dihapus sendiri. Solusi: minta Owner atau admin menonaktifkan akun Anda di Pengaturan > Pengguna.');
    }
}
