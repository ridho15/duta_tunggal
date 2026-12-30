<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Deposit;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Batal titip dana customer dengan approval (10 Des 2026).
 *
 * Alur: pengaju (kasir) mengajukan dengan alasan, lalu Owner / Super Admin / Finance Manager menyetujui.
 * Penyetuju bisa langsung membatalkan tanpa pengajuan. Saat disetujui, jurnal titip dana dibalik
 * (VOID: Dr Deposit Pelanggan / Cr Kas-Bank) dan deposit ditutup. Deposit tidak dihapus supaya jurnal asli
 * dan pembaliknya tetap terlihat di buku besar.
 */
class DepositCancellation
{
    public const APPROVER_ROLES = ['Super Admin', 'Owner', 'Finance Manager'];

    public function __construct(private readonly JournalReversalService $reversal) {}

    public static function isApprover(?User $user): bool
    {
        return $user !== null && $user->hasRole(self::APPROVER_ROLES);
    }

    /** Alasan titip dana ini tidak bisa dibatalkan, atau null bila bisa. */
    public function blocker(Deposit $deposit): ?string
    {
        if ($deposit->from_model_type !== Customer::class) {
            return 'Hanya titip dana customer yang bisa dibatalkan di sini.';
        }
        if ($deposit->cancelled_at) {
            return "{$deposit->deposit_number} sudah dibatalkan.";
        }
        if ($deposit->refunds()->where('status', \App\Models\DepositRefund::STATUS_PENDING)->exists()) {
            return "{$deposit->deposit_number} sedang memiliki pengajuan pengembalian dana (refund). Selesaikan atau tolak pengajuan refund terlebih dahulu.";
        }
        if ($deposit->sourceReceipt()->exists()) {
            return "{$deposit->deposit_number} berasal dari kelebihan bayar. Batalkan penerimaan asalnya, saldo ini ikut dibatalkan.";
        }
        if ((float) $deposit->used_amount > 0.004 || abs((float) $deposit->remaining_amount - (float) $deposit->amount) > 0.004) {
            return "{$deposit->deposit_number} sudah dipakai membayar invoice. Batalkan dulu penerimaan yang memakai saldo ini.";
        }
        $available = Deposit::availableForCustomer((int) $deposit->from_model_id);
        if ($available + 0.004 < (float) $deposit->remaining_amount) {
            return "Saldo titip customer sedang dipesan SO COD, sehingga {$deposit->deposit_number} belum bisa dibatalkan. Batalkan atau selesaikan SO tersebut dulu.";
        }

        return null;
    }

    public function request(Deposit $deposit, string $reason, User $actor): Deposit
    {
        return DB::transaction(function () use ($deposit, $reason, $actor) {
            $locked = Deposit::lockForUpdate()->findOrFail($deposit->getKey());
            $this->guard($locked);
            if ($locked->cancel_requested_at) {
                throw ValidationException::withMessages(['reason' => "{$locked->deposit_number} sudah diajukan batal dan menunggu approval."]);
            }
            $locked->forceFill([
                'cancel_reason' => $reason,
                'cancel_requested_by' => $actor->id,
                'cancel_requested_at' => now(),
            ])->save();

            return $locked;
        });
    }

    /** Menyetujui pengajuan, atau membatalkan langsung oleh penyetuju (alasan wajib bila belum ada pengajuan). */
    public function approve(Deposit $deposit, User $actor, ?string $reason = null): Deposit
    {
        if (! self::isApprover($actor)) {
            throw ValidationException::withMessages(['reason' => 'Persetujuan batal titip dana hanya oleh Owner, Super Admin, atau Finance Manager.']);
        }

        return DB::transaction(function () use ($deposit, $actor, $reason) {
            $locked = Deposit::lockForUpdate()->findOrFail($deposit->getKey());
            if ($locked->from_model_type === Customer::class && $locked->from_model_id) {
                Deposit::where('from_model_type', Customer::class)
                    ->where('from_model_id', $locked->from_model_id)
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->pluck('id');
            }
            $this->guard($locked);
            $finalReason = $locked->cancel_reason ?: $reason;
            if (mb_strlen(trim((string) $finalReason)) < 10) {
                throw ValidationException::withMessages(['reason' => 'Isi alasan pembatalan minimal 10 karakter.']);
            }

            // Tanggal pembalik mengikuti JournalReversalService: tanggal asli bila periodenya masih terbuka.
            $this->reversal->reverseSource($locked, "Batal titip dana {$locked->deposit_number}: {$finalReason}");

            $locked->forceFill([
                'cancel_reason' => $finalReason,
                'cancel_requested_by' => $locked->cancel_requested_by ?: $actor->id,
                'cancel_requested_at' => $locked->cancel_requested_at ?: now(),
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'remaining_amount' => 0,
                'status' => 'closed',
            ])->save();

            $locked->depositLog()->create([
                'type' => 'cancel',
                'amount' => $locked->amount,
                'note' => mb_substr("Dibatalkan: {$finalReason}", 0, 255),
                'created_by' => $actor->id,
            ]);

            return $locked;
        });
    }

    public function reject(Deposit $deposit, User $actor): Deposit
    {
        if (! self::isApprover($actor)) {
            throw ValidationException::withMessages(['reason' => 'Penolakan batal titip dana hanya oleh Owner, Super Admin, atau Finance Manager.']);
        }

        return DB::transaction(function () use ($deposit) {
            $locked = Deposit::lockForUpdate()->findOrFail($deposit->getKey());
            if ($locked->cancelled_at) {
                throw ValidationException::withMessages(['reason' => "{$locked->deposit_number} sudah dibatalkan, tidak bisa ditolak lagi."]);
            }
            if (! $locked->cancel_requested_at) {
                throw ValidationException::withMessages(['reason' => "{$locked->deposit_number} tidak sedang menunggu persetujuan batal."]);
            }
            $locked->forceFill(['cancel_reason' => null, 'cancel_requested_by' => null, 'cancel_requested_at' => null])->save();

            return $locked;
        });
    }

    private function guard(Deposit $deposit): void
    {
        if ($message = $this->blocker($deposit)) {
            throw ValidationException::withMessages(['reason' => $message]);
        }
    }
}
