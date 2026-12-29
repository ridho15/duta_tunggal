<?php

namespace App\Policies;

use App\Models\Quotation;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class QuotationPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->hasPermissionTo('view any quotation');
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Quotation $quotation): bool
    {
        if (! $user->canAccessCabang($quotation->cabang_id)) {
            return false;
        }

        return $user->hasPermissionTo('view quotation');
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->hasPermissionTo('create quotation');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Quotation $quotation): bool
    {
        if (! $user->canAccessCabang($quotation->cabang_id)) {
            return false;
        }

        // Hanya Draft / Ditolak yang boleh diubah; selebihnya terkunci (revisi lewat versi baru).
        return $quotation->isEditable() && $user->hasPermissionTo('update quotation');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Quotation $quotation): bool
    {
        if (! $user->canAccessCabang($quotation->cabang_id)) {
            return false;
        }

        return $quotation->isEditable() && $user->hasPermissionTo('delete quotation');
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Quotation $quotation): bool
    {
        if (! $user->canAccessCabang($quotation->cabang_id)) {
            return false;
        }

        return $user->hasPermissionTo('restore quotation');
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Quotation $quotation): bool
    {
        if (! $user->canAccessCabang($quotation->cabang_id)) {
            return false;
        }

        return $user->hasPermissionTo('force-delete quotation');
    }

    /**
     * Buat revisi (versi baru) dari quotation yang terkunci: Disetujui / Kedaluwarsa dan belum digantikan.
     */
    public function revise(User $user, Quotation $quotation): bool
    {
        if (! $user->canAccessCabang($quotation->cabang_id)) {
            return false;
        }

        return in_array($quotation->status, [Quotation::STATUS_APPROVE, Quotation::STATUS_EXPIRED], true)
            && $quotation->superseded_at === null
            && $user->hasPermissionTo('create quotation');
    }

    public function requestApprove(User $user, ?Quotation $quotation = null): bool
    {
        if ($quotation && ! $user->canAccessCabang($quotation->cabang_id)) {
            return false;
        }

        return $user->hasPermissionTo('request-approve quotation');
    }

    public function approve(User $user, Quotation $quotation): bool
    {
        if (! $user->canAccessCabang($quotation->cabang_id)) {
            return false;
        }

        // Leveling harga (Ko Handy, 14 Des): penawaran dengan harga di bawah harga batas hanya boleh di-approve
        // Owner/Super Admin atau penyetuju yang ditunjuk (permission "approve below-floor quotation"). Sales Manager
        // biasa (hanya punya "approve quotation") boleh menyetujui penawaran harga normal, tapi tidak yang di bawah batas.
        // Tempo berbeda dari Master Customer diperlakukan sama (29 Des 2026).
        $designated = $this->mayApproveBelowFloor($user);
        if (! $designated && $quotation->needsSpecialApproval()) {
            return false;
        }

        // T3.1 (flag sales.controls.approval_rules): pemisahan tugas + ambang nominal juga berlaku untuk Quotation (D6/D26).
        if (config('sales.controls.approval_rules', false)) {
            return app(\App\Services\ApprovalControlService::class)->canApprove($user, $quotation)['allowed'];
        }

        return $designated || $user->hasPermissionTo('approve quotation');
    }

    /**
     * Siapa yang boleh menyetujui penawaran di bawah harga batas atau dengan tempo di luar Master Customer: Owner/Super Admin/Admin (super),
     * atau user yang diberi izin khusus "approve below-floor quotation" lewat Peran & Hak Akses.
     */
    public function mayApproveBelowFloor(User $user): bool
    {
        if (\App\Support\MenuAccess::isSuper($user)) {
            return true;
        }
        // Centang "Penawaran Harga > Setujui harga / tempo di luar batas" di Peran & Hak Akses
        if (! \App\Support\Access::unmanaged($user) && \App\Support\Access::allows('penjualan.quotations.approve-below-floor', $user)) {
            return true;
        }

        // Permission belum tentu ada di DB (mis. sebelum migrasi jalan); jangan sampai melempar — anggap tak berizin.
        try {
            return $user->hasPermissionTo('approve below-floor quotation');
        } catch (\Spatie\Permission\Exceptions\PermissionDoesNotExist $e) {
            return false;
        }
    }

    public function reject(User $user, Quotation $quotation): bool
    {
        if (! $user->canAccessCabang($quotation->cabang_id)) {
            return false;
        }

        return $user->hasPermissionTo('reject quotation') || $this->mayApproveBelowFloor($user);
    }
}
