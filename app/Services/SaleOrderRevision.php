<?php

namespace App\Services;

use App\Models\DeliveryOrder;
use App\Models\SaleOrder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Revisi SO yang sudah disetujui (permintaan Ko Handy 8 Des 2026, kasus salah tipe barang): Perintah Kirim yang belum
 * ber-Surat Jalan dibatalkan, SO dibatalkan, lalu sales membuat SO baru dari salinannya ("Salin ke SO Baru").
 * Ditolak bila ada barang yang sudah dikirim atau DO-nya juga memuat SO lain.
 */
class SaleOrderRevision
{
    public const BLOCKED_STATUSES = ['draft', 'request_approve', 'reject', 'canceled', 'closed', 'completed'];

    public function __construct(
        private DeliveryOrderService $deliveryOrders,
        private SalesOrderService $salesOrders,
    ) {}

    /** Alasan SO ini tidak bisa direvisi, atau null bila boleh. */
    public function blockReason(SaleOrder $saleOrder): ?string
    {
        if (in_array($saleOrder->status, self::BLOCKED_STATUSES, true)) {
            return $saleOrder->status === 'draft'
                ? "SO {$saleOrder->so_number} masih Draft. Solusi: pakai tombol Ubah."
                : "SO {$saleOrder->so_number} berstatus ".SaleOrder::statusLabel($saleOrder->status).' sehingga tidak dapat direvisi.';
        }

        foreach ($this->openDeliveryOrders($saleOrder) as $do) {
            if ($do->hasIssuedSuratJalan() || in_array($do->status, ['sent', 'received', 'completed', 'returned'], true)) {
                return "Perintah Kirim {$do->do_number} sudah ber-Surat Jalan atau sudah dikirim, jadi SO tidak dapat direvisi. "
                    .'Solusi: barang yang sudah dikirim diselesaikan lewat retur; untuk sisanya buat SO baru.';
            }
            if ($do->isCheckerConfirmed()) {
                return "Perintah Kirim {$do->do_number} sudah dikonfirmasi checker, jadi SO tidak dapat direvisi. "
                    .'Solusi: kirim barang sesuai DO, lalu bila perlu proses Retur Penjualan dan buat SO baru.';
            }
            $others = $do->salesOrders->where('id', '!=', $saleOrder->id)->pluck('so_number');
            if ($others->isNotEmpty()) {
                return "Perintah Kirim {$do->do_number} juga memuat {$others->implode(', ')}. "
                    .'Solusi: batalkan DO tersebut manual di menu Perintah Kirim, lalu ulangi Revisi SO.';
            }
        }

        return null;
    }

    /** @return array<int, string> nomor DO yang ikut dibatalkan */
    public function revise(SaleOrder $saleOrder, User $user, string $reason): array
    {
        return DB::transaction(function () use ($saleOrder, $user, $reason) {
            $saleOrder = SaleOrder::query()->lockForUpdate()->findOrFail($saleOrder->getKey());

            if ($block = $this->blockReason($saleOrder)) {
                throw ValidationException::withMessages(['status' => $block]);
            }

            $note = "Revisi SO {$saleOrder->so_number}: {$reason}";
            $canceled = [];
            foreach ($this->openDeliveryOrders($saleOrder) as $do) {
                $this->deliveryOrders->cancelUnshipped($do, $note);
                $canceled[] = $do->do_number;
            }

            $saleOrder->update([
                'notes' => trim((string) $saleOrder->notes."\n[Dibatalkan untuk revisi: ".now()->format('d/m/Y H:i')." oleh {$user->name}]: ".$reason),
            ]);
            $this->salesOrders->cancel($saleOrder->fresh());

            return $canceled;
        });
    }

    /** @return \Illuminate\Support\Collection<int, DeliveryOrder> */
    private function openDeliveryOrders(SaleOrder $saleOrder)
    {
        return $saleOrder->deliveryOrder()
            ->whereNotIn('delivery_orders.status', ['closed', 'reject'])
            ->with('salesOrders:id,so_number')
            ->get();
    }
}
