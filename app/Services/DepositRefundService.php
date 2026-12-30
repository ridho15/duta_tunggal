<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\DepositRefund;
use App\Models\User;
use App\Support\CustomerReceiptAccounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pengembalian (refund) titip dana customer dengan alur approval:
 * - Mendukung refund sebagian (sisa setelah dipakai membayar invoice) maupun refund penuh.
 * - Mendukung refund ke akun Kas/Bank yang sama maupun berbeda (mis. masuk BCA, kembali via Panin).
 * - Saat disetujui: atomik memosting jurnal Dr Deposit Pelanggan / Cr Kas-Bank pada tanggal refund aktual,
 *   memperbarui deposits (used_amount, remaining_amount, status), dan mencatat deposit_logs (type=return).
 */
class DepositRefundService
{
    public const ALLOWED_METHODS = ['Cash', 'Transfer'];

    public const EPS = 0.004;

    public function __construct(private readonly LedgerPostingService $ledger) {}

    public static function isApprover(?User $user): bool
    {
        return DepositCancellation::isApprover($user);
    }

    /** Alasan titip dana ini tidak bisa diajukan/diproses refund, atau null bila bisa. */
    public function blocker(Deposit $deposit): ?string
    {
        if ($deposit->from_model_type !== Customer::class) {
            return 'Hanya titip dana customer yang bisa dikembalikan di sini.';
        }
        if ($deposit->cancelled_at) {
            return "{$deposit->deposit_number} sudah dibatalkan sehingga tidak bisa dikembalikan.";
        }
        if ($deposit->cancel_requested_at) {
            return "{$deposit->deposit_number} sedang diajukan batal. Selesaikan atau tolak pengajuan batal terlebih dahulu.";
        }
        if ($deposit->status !== 'active' || (float) $deposit->remaining_amount <= self::EPS) {
            return "{$deposit->deposit_number} sudah tidak memiliki sisa saldo untuk dikembalikan.";
        }
        if ($this->maxRefundable($deposit) <= self::EPS) {
            return "Sisa saldo {$deposit->deposit_number} sedang dipesan SO COD atau menunggu persetujuan refund lain.";
        }

        return null;
    }

    /**
     * Batas nominal maksimal yang aman untuk refund baru / persetujuan refund (selain $excludeRefundId).
     */
    public function maxRefundable(Deposit $deposit, ?int $excludeRefundId = null): float
    {
        $pendingOther = (float) DepositRefund::query()
            ->where('deposit_id', $deposit->id)
            ->where('status', DepositRefund::STATUS_PENDING)
            ->when($excludeRefundId, fn ($q) => $q->whereKeyNot($excludeRefundId))
            ->sum('amount');

        $customerPendingOther = (float) DepositRefund::query()
            ->join('deposits', 'deposits.id', '=', 'deposit_refunds.deposit_id')
            ->whereNull('deposits.deleted_at')
            ->where('deposits.from_model_type', Customer::class)
            ->where('deposits.from_model_id', $deposit->from_model_id)
            ->where('deposit_refunds.status', DepositRefund::STATUS_PENDING)
            ->when($excludeRefundId, fn ($q) => $q->where('deposit_refunds.id', '!=', $excludeRefundId))
            ->sum('deposit_refunds.amount');

        $depositFree = max(0.0, (float) $deposit->remaining_amount - $pendingOther);
        $customerFree = max(0.0, Deposit::availableForCustomer((int) $deposit->from_model_id) - $customerPendingOther);

        return round(min($depositFree, $customerFree), 2);
    }

    /**
     * Mengajukan refund baru. Jika diajukan oleh approver dan $autoApprove = true, langsung disetujui & dijurnal.
     *
     * @param  array{amount: numeric-string|float|int, refund_date: string, payment_method: string, coa_id: int|string, payment_reference?: ?string, reason: string}  $data
     */
    public function request(Deposit $deposit, array $data, User $actor, bool $autoApprove = false): DepositRefund
    {
        $amount = round((float) $data['amount'], 2);
        $method = trim((string) $data['payment_method']);
        $coaId = (int) $data['coa_id'];
        $refundDate = Carbon::parse((string) $data['refund_date'])->toDateString();
        $reason = trim((string) $data['reason']);
        $reference = isset($data['payment_reference']) && trim((string) $data['payment_reference']) !== ''
            ? mb_substr(trim((string) $data['payment_reference']), 0, 100)
            : null;

        if (! in_array($method, self::ALLOWED_METHODS, true)) {
            throw ValidationException::withMessages(['payment_method' => 'Pilih metode pengembalian Tunai atau Transfer.']);
        }
        if (! CustomerReceiptAccounts::isAllowed($coaId, $method)) {
            throw ValidationException::withMessages(['coa_id' => 'Pilih akun ' . ($method === 'Cash' ? 'Kas' : 'Bank') . ' pengembalian yang aktif (bukan akun induk/deposito).']);
        }
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Nominal pengembalian harus lebih besar dari Rp 0.']);
        }
        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages(['reason' => 'Isi alasan pengembalian minimal 10 karakter.']);
        }

        return DB::transaction(function () use ($deposit, $amount, $method, $coaId, $refundDate, $reason, $reference, $actor, $autoApprove) {
            $lockedDeposit = $this->lockDepositAndCustomerPool($deposit);
            $this->guardDepositState($lockedDeposit);
            $this->guardDate($lockedDeposit, $refundDate);

            $maxAllowed = $this->maxRefundable($lockedDeposit);
            if ($amount > $maxAllowed + self::EPS) {
                throw ValidationException::withMessages([
                    'amount' => 'Nominal pengembalian melebihi sisa saldo bebas yang bisa dikembalikan (maks. Rp '
                        . number_format($maxAllowed, 0, ',', '.') . ').',
                ]);
            }

            $refund = DepositRefund::create([
                'refund_number' => $this->nextNumber($refundDate),
                'deposit_id' => $lockedDeposit->id,
                'cabang_id' => $lockedDeposit->cabang_id ?? $actor->cabang_id,
                'amount' => $amount,
                'refund_date' => $refundDate,
                'payment_method' => $method,
                'coa_id' => $coaId,
                'payment_reference' => $reference,
                'reason' => $reason,
                'status' => DepositRefund::STATUS_PENDING,
                'requested_by' => $actor->id,
                'requested_at' => now(),
            ]);

            if ($autoApprove && self::isApprover($actor)) {
                return $this->finalizeApproval($refund, $lockedDeposit, $actor);
            }

            return $refund;
        });
    }

    public function approve(DepositRefund $refund, User $actor): DepositRefund
    {
        if (! self::isApprover($actor)) {
            throw ValidationException::withMessages(['reason' => 'Persetujuan pengembalian titip dana hanya oleh Owner, Super Admin, atau Finance Manager.']);
        }

        return DB::transaction(function () use ($refund, $actor) {
            $lockedRefund = DepositRefund::query()->lockForUpdate()->findOrFail($refund->getKey());
            if ($lockedRefund->isApproved()) {
                throw ValidationException::withMessages(['reason' => "Pengembalian {$lockedRefund->refund_number} sudah disetujui sebelumnya."]);
            }
            if (! $lockedRefund->isPending()) {
                throw ValidationException::withMessages(['reason' => "Pengembalian {$lockedRefund->refund_number} tidak sedang menunggu persetujuan."]);
            }

            $lockedDeposit = $this->lockDepositAndCustomerPool(Deposit::findOrFail($lockedRefund->deposit_id));
            $this->guardDepositState($lockedDeposit);
            $this->guardDate($lockedDeposit, $lockedRefund->refund_date->toDateString());

            return $this->finalizeApproval($lockedRefund, $lockedDeposit, $actor);
        });
    }

    public function reject(DepositRefund $refund, User $actor, ?string $rejectionReason = null): DepositRefund
    {
        if (! self::isApprover($actor)) {
            throw ValidationException::withMessages(['reason' => 'Penolakan pengembalian titip dana hanya oleh Owner, Super Admin, atau Finance Manager.']);
        }

        return DB::transaction(function () use ($refund, $actor, $rejectionReason) {
            $lockedRefund = DepositRefund::query()->lockForUpdate()->findOrFail($refund->getKey());
            if ($lockedRefund->isApproved()) {
                throw ValidationException::withMessages(['reason' => "Pengembalian {$lockedRefund->refund_number} sudah disetujui dan tidak bisa ditolak lagi."]);
            }
            if (! $lockedRefund->isPending()) {
                throw ValidationException::withMessages(['reason' => "Pengembalian {$lockedRefund->refund_number} tidak sedang menunggu persetujuan."]);
            }

            $cleanReason = $rejectionReason !== null && trim($rejectionReason) !== ''
                ? mb_substr(trim($rejectionReason), 0, 500)
                : null;

            $lockedRefund->forceFill([
                'status' => DepositRefund::STATUS_REJECTED,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $cleanReason,
            ])->save();

            return $lockedRefund;
        });
    }

    private function finalizeApproval(DepositRefund $refund, Deposit $deposit, User $actor): DepositRefund
    {
        $amount = round((float) $refund->amount, 2);
        $maxAllowed = $this->maxRefundable($deposit, $refund->id);
        if ($amount > $maxAllowed + self::EPS) {
            throw ValidationException::withMessages([
                'amount' => 'Sisa saldo bebas saat ini (Rp ' . number_format($maxAllowed, 0, ',', '.')
                    . ') tidak cukup untuk menyetujui pengembalian sebesar Rp ' . number_format($amount, 0, ',', '.') . '.',
            ]);
        }

        $liabilityCoa = Deposit::customerDepositAccount();
        if (! $liabilityCoa) {
            throw ValidationException::withMessages([
                'reason' => 'Akun Deposit Pelanggan (' . config('coa.customer_deposit') . ') belum tersedia di Bagan Akun.',
            ]);
        }

        if (! CustomerReceiptAccounts::isAllowed((int) $refund->coa_id, (string) $refund->payment_method)) {
            throw ValidationException::withMessages([
                'coa_id' => 'Akun Kas/Bank pengembalian sudah tidak aktif atau tidak valid.',
            ]);
        }

        $this->ledger->postDepositRefund($refund, $deposit, (int) $liabilityCoa->id);

        $newUsed = round((float) $deposit->used_amount + $amount, 2);
        $newRemaining = max(0.0, round((float) $deposit->remaining_amount - $amount, 2));
        $status = $newRemaining <= self::EPS ? 'closed' : 'active';
        if ($newRemaining <= self::EPS) {
            $newRemaining = 0.0;
        }

        $deposit->forceFill([
            'used_amount' => $newUsed,
            'remaining_amount' => $newRemaining,
            'status' => $status,
        ])->save();

        $coaLabel = $refund->coa?->name ?: 'Kas/Bank';
        $deposit->depositLog()->create([
            'type' => 'return',
            'reference_type' => DepositRefund::class,
            'reference_id' => $refund->id,
            'amount' => $amount,
            'note' => mb_substr("Refund {$refund->refund_number} via {$coaLabel}: {$refund->reason}", 0, 255),
            'created_by' => $actor->id,
        ]);

        $refund->forceFill([
            'status' => DepositRefund::STATUS_APPROVED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ])->save();

        return $refund;
    }

    private function lockDepositAndCustomerPool(Deposit $deposit): Deposit
    {
        $locked = Deposit::query()->lockForUpdate()->findOrFail($deposit->getKey());
        if ($locked->from_model_type === Customer::class && $locked->from_model_id) {
            Deposit::query()
                ->where('from_model_type', Customer::class)
                ->where('from_model_id', $locked->from_model_id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->pluck('id');
        }

        return $locked;
    }

    private function guardDepositState(Deposit $deposit): void
    {
        if ($deposit->from_model_type !== Customer::class) {
            throw ValidationException::withMessages(['reason' => 'Hanya titip dana customer yang bisa dikembalikan di sini.']);
        }
        if ($deposit->cancelled_at) {
            throw ValidationException::withMessages(['reason' => "{$deposit->deposit_number} sudah dibatalkan sehingga tidak bisa dikembalikan."]);
        }
        if ($deposit->cancel_requested_at) {
            throw ValidationException::withMessages(['reason' => "{$deposit->deposit_number} sedang diajukan batal. Selesaikan atau tolak pengajuan batal terlebih dahulu."]);
        }
        if ($deposit->status !== 'active' || (float) $deposit->remaining_amount <= self::EPS) {
            throw ValidationException::withMessages(['reason' => "{$deposit->deposit_number} sudah tidak memiliki sisa saldo untuk dikembalikan."]);
        }
    }

    private function guardDate(Deposit $deposit, string $refundDate): void
    {
        $received = $deposit->receivedDate();
        if ($received) {
            $receivedStr = Carbon::parse($received)->toDateString();
            if ($refundDate < $receivedStr) {
                throw ValidationException::withMessages([
                    'refund_date' => 'Tanggal pengembalian tidak boleh sebelum tanggal titip dana diterima ('
                        . Carbon::parse($receivedStr)->format('d/m/Y') . ').',
                ]);
            }
        }

        AccountingPeriod::ensureDateIsOpen($refundDate, $deposit->cabang_id);
    }

    private function nextNumber(string $date): string
    {
        $prefix = 'RFD-' . str_replace('-', '', substr($date, 0, 10)) . '-';
        $last = DepositRefund::withTrashed()
            ->where('refund_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('refund_number')
            ->value('refund_number');

        return $prefix . str_pad((string) ((int) substr((string) $last, -3) + 1), 3, '0', STR_PAD_LEFT);
    }
}
