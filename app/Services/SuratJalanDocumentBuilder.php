<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Cabang;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\SuratJalan;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Menyusun data cetak Surat Jalan (header perusahaan/cabang, pengiriman, barang per DO, tanda tangan)
 * dari satu sumber, sehingga template PDF hanya menampilkan dan dapat diuji tanpa merender PDF.
 *
 * Surat Jalan adalah dokumen serah-terima: TANPA harga, diskon, pajak, maupun subtotal.
 */
class SuratJalanDocumentBuilder
{
    public const COMPANY_NAME = 'PT. Starmed Tunggal Indonesia';

    public const DEFAULT_COMPANY_EMAIL = '';

    public const NOT_SCHEDULED_LABEL = 'Belum dijadwalkan';

    /** Relasi yang perlu dimuat agar penyusunan data tidak N+1 dan tidak error. */
    public const RELATIONS = [
        'cabang',
        'createdBy',
        'cancelledBy',
        'deliveryOrder.cabang',
        'deliveryOrder.driver',
        'deliveryOrder.vehicle',
        'deliveryOrder.salesOrders.customer',
        'deliveryOrder.deliveryOrderItem.product.uom',
        'deliveryOrder.deliveryOrderItem.warehouseSources.warehouse',
        'deliveryOrder.warehouse',
        'deliverySchedules.driver',
        'deliverySchedules.vehicle',
    ];

    public function build(SuratJalan $suratJalan): array
    {
        $suratJalan->loadMissing(self::RELATIONS);

        $groups = $suratJalan->deliveryOrder
            ->sortBy('do_number')
            ->map(fn (DeliveryOrder $deliveryOrder) => $this->group($deliveryOrder))
            ->values();

        $delivery = $this->delivery($suratJalan);

        $recipientNames = $groups->flatMap(fn ($g) => $g['recipient_names'])->unique()->values()->all();
        $recipientPhones = $groups->flatMap(fn ($g) => $g['recipient_phones'])->unique()->values()->all();
        $addresses = $groups->flatMap(fn ($g) => $g['addresses'])->unique()->values()->all();
        // Alamat kirim yang diisi saat membuat SJ menggantikan alamat dari SO (Ko Handy 15 Des 2026)
        if (filled($suratJalan->ship_to_address)) {
            $addresses = [trim($suratJalan->ship_to_address)];
        }
        if (filled($suratJalan->ship_to_recipient) || filled($suratJalan->ship_to_phone)) {
            $recipientNames = filled($suratJalan->ship_to_recipient) ? [trim($suratJalan->ship_to_recipient)] : [];
            $recipientPhones = filled($suratJalan->ship_to_phone) ? [trim($suratJalan->ship_to_phone)] : [];
        }
        $customers = $groups->flatMap(fn ($g) => $g['customers'])->unique()->values()->all();

        $destName = ! empty($recipientNames) ? implode(', ', $recipientNames) : (implode(', ', $customers) ?: '-');
        if (! empty($recipientPhones)) {
            $destName .= ' (PIC: ' . implode(', ', $recipientPhones) . ')';
        }
        $delivery['destination_name'] = $destName;
        $delivery['destination_address'] = implode(' | ', $addresses) ?: '-';

        return [
            'company' => $this->company($suratJalan),
            'number' => $suratJalan->sj_number,
            'issued_date' => $this->formatDate($suratJalan->issued_at),
            'status' => $suratJalan->status,
            'status_label' => $suratJalan->status_label,
            'is_draft' => $suratJalan->isDraft(),
            'is_cancelled' => $suratJalan->isCancelled(),
            'cancelled_at' => $suratJalan->cancelled_at?->copy()->locale('id')->translatedFormat('d F Y H:i'),
            'cancelled_by' => $suratJalan->cancelled_by ? $suratJalan->cancelledBy->name : null,
            'cancel_reason' => $suratJalan->cancel_reason,
            'branch' => $this->issuingBranch($suratJalan)->nama ?: null,
            'customers' => $customers,
            'recipient_names' => $recipientNames,
            'recipient_phones' => $recipientPhones,
            'addresses' => $addresses,
            'customer_addresses' => $groups->flatMap(fn ($g) => $g['customer_addresses'])->unique()->values()->all(),
            'delivery_order_numbers' => $groups->pluck('do_number')->all(),
            'sales_order_numbers' => $groups->flatMap(fn ($g) => $g['sales_orders'])->unique()->values()->all(),
            'customer_po_numbers' => $suratJalan->deliveryOrder->flatMap->salesOrders->pluck('customer_po_number')->filter()->map(fn ($v) => trim((string) $v))->unique()->values()->all(),
            'package_count' => $suratJalan->package_count ?: null,
            'package_note' => $suratJalan->package_note ?: null,
            'delivery' => $delivery,
            'groups' => $groups->all(),
            'total_lines' => $groups->sum(fn ($g) => count($g['items'])),
            'signatures' => [
                'driver_name' => ($delivery['sender_name'] !== '-' && filled($delivery['sender_name'])) ? $delivery['sender_name'] : null,
                'driver_role' => $delivery['is_third_party'] ? 'Ekspedisi / Kurir' : 'Driver',
            ],
            'printed_at' => now()->locale('id')->translatedFormat('d F Y H:i'),
            'printed_by' => auth()->user()?->name,
        ];
    }

    /**
     * Kop: nama perusahaan + data cabang penerbit. Alamat/telepon diambil dari master cabang; bila
     * kosong DIKOSONGKAN (tidak diisi placeholder) supaya tidak ada alamat palsu pada dokumen resmi.
     */
    protected function company(SuratJalan $suratJalan): array
    {
        $cabang = $this->issuingBranch($suratJalan);

        return [
            'name' => ($cabang->nama_legal ?: AppSetting::get('company_legal_name', self::COMPANY_NAME)),
            'branch' => $cabang->nama ?: null,
            'address' => $cabang->alamat ?: null,
            'phone' => $cabang->telepon ?: null,
            'email' => AppSetting::get('company_email') ?: null,
        ];
    }

    /** Cabang penerbit: cabang Surat Jalan; data lama tanpa cabang memakai cabang DO pertama. */
    protected function issuingBranch(SuratJalan $suratJalan): Cabang
    {
        if ($suratJalan->cabang_id && $suratJalan->cabang->exists) {
            return $suratJalan->cabang;
        }

        return $suratJalan->deliveryOrder->first(fn (DeliveryOrder $d) => $d->cabang_id && $d->cabang->exists)?->cabang
            ?? $suratJalan->cabang;
    }

    protected function delivery(SuratJalan $suratJalan): array
    {
        $schedule = $suratJalan->primaryDeliverySchedule();

        if (! $schedule) {
            $firstDo = $suratJalan->deliveryOrder->first(fn (DeliveryOrder $d) => $d->driver_id || $d->vehicle_id);

            $driverName = $firstDo?->driver?->name;
            $vehiclePlate = $firstDo?->vehicle?->plate;
            if ($vehiclePlate && $firstDo?->vehicle?->type) {
                $vehiclePlate .= " ({$firstDo->vehicle->type})";
            }

            $hasLogistics = filled($driverName) || filled($vehiclePlate);

            return [
                'scheduled' => $hasLogistics,
                'is_third_party' => false,
                'schedule_number' => null,
                'departure' => $firstDo?->delivery_date ? $this->formatDate($firstDo->delivery_date) : null,
                'method_label' => $hasLogistics ? 'Pengiriman Langsung' : self::NOT_SCHEDULED_LABEL,
                'sender_name' => $driverName ?: '-',
                'driver_phone' => $firstDo?->driver?->phone ?: null,
                'vehicle' => $vehiclePlate ?: '-',
                'tracking_number' => null,
            ];
        }

        return [
            'scheduled' => true,
            'is_third_party' => $schedule->delivery_method === 'ekspedisi',
            'schedule_number' => $schedule->schedule_number,
            'departure' => $this->formatDate($schedule->scheduled_date),
            'method_label' => $schedule->delivery_method_label,
            'sender_name' => $schedule->senderName(),
            'driver_phone' => $schedule->delivery_method === 'ekspedisi' ? null : ($schedule->driver?->phone ?: null),
            'vehicle' => $schedule->vehicleLabel(),
            'tracking_number' => $schedule->tracking_number ?: null,
        ];
    }

    protected function group(DeliveryOrder $deliveryOrder): array
    {
        $salesOrders = $deliveryOrder->salesOrders;

        $itemsList = $deliveryOrder->deliveryOrderItem
            ->filter(fn (DeliveryOrderItem $item) => (float) $item->quantity > 0)
            ->values();

        $saleOrderItemIds = $itemsList->pluck('sale_order_item_id')->filter()->unique()->all();
        $progress = ! empty($saleOrderItemIds)
            ? app(SaleOrderDeliveryProgress::class)->forItems($saleOrderItemIds, excludeDeliveryOrderId: $deliveryOrder->id)
            : [];

        $items = $itemsList
            ->map(function (DeliveryOrderItem $item, int $index) use ($progress) {
                $prog = $item->sale_order_item_id ? ($progress[$item->sale_order_item_id] ?? null) : null;
                $ordered = $prog ? (float) $prog['ordered'] : (float) $item->quantity;
                $deliveredPrior = $prog ? (float) $prog['delivered'] : 0.0;
                $sendNow = (float) $item->quantity;
                $remaining = max(0.0, $ordered - $deliveredPrior - $sendNow);

                return [
                    'no' => $index + 1,
                    'sku' => $item->product->sku ?: '-',
                    'name' => $item->product->name ?: '-',
                    'ordered_quantity' => $this->formatQuantity($ordered),
                    'delivered_quantity' => $this->formatQuantity($deliveredPrior),
                    'quantity' => $this->formatQuantity($sendNow),
                    'remaining_quantity' => $this->formatQuantity($remaining),
                    'unit' => $item->product->uom->abbreviation ?: ($item->product->uom->name ?: '-'),
                    'warehouse' => $this->warehouseLabel($item),
                    'note' => $item->reason ?: '',
                ];
            })
            ->all();

        $recipientNames = $salesOrders->map(function ($so) {
            return filled($so->shipping_recipient_name) ? trim($so->shipping_recipient_name) : null;
        })->filter()->unique()->values()->all();

        $recipientPhones = $salesOrders->map(function ($so) {
            return filled($so->shipping_recipient_phone) ? trim($so->shipping_recipient_phone) : null;
        })->filter()->unique()->values()->all();

        return [
            'do_number' => $deliveryOrder->do_number,
            'do_status' => DeliveryOrder::statusLabel($deliveryOrder->status),
            'sales_orders' => $salesOrders->pluck('so_number')->filter()->unique()->values()->all(),
            'customers' => $this->customerNames($salesOrders),
            'recipient_names' => $recipientNames,
            'recipient_phones' => $recipientPhones,
            'addresses' => $salesOrders->map(function ($so) {
                    $addr = filled($so->shipped_to) ? $so->shipped_to : ($so->customer?->address ?? null);
                    return DeliveryOrderSourceValidator::normalizeAddress($addr) === '' ? null : trim((string) $addr);
                })
                ->filter()->unique()->values()->all(),
            'customer_addresses' => $salesOrders->map(fn ($so) => filled($so->customer?->address) ? trim((string) $so->customer->address) : null)
                ->filter()->unique()->values()->all(),
            'items' => $items,
        ];
    }

    /**
     * B23: gudang asal tiap barang. Satu gudang → nama gudang; beberapa gudang → "Gudang A (6), Gudang B (4)";
     * tanpa sumber gudang → gudang header DO bila ada.
     */
    protected function warehouseLabel(DeliveryOrderItem $item): string
    {
        $sources = $item->warehouseSources->filter(fn ($source) => (float) $source->quantity > 0);

        if ($sources->isEmpty()) {
            return $item->deliveryOrder?->warehouse?->name ?: '-';
        }

        $byWarehouse = $sources->groupBy('warehouse_id');
        $labels = $byWarehouse->map(function ($rows) {
            $name = $rows->first()->warehouse?->name ?: '-';
            $qty = $this->formatQuantity((float) $rows->sum('quantity'));

            return $name.' ('.$qty.')';
        })->values();

        return $byWarehouse->count() === 1 ? (string) ($sources->first()->warehouse?->name ?: '-') : $labels->implode(', ');
    }

    protected function customerNames(Collection $salesOrders): array
    {
        return $salesOrders
            ->map(fn ($salesOrder) => $salesOrder->customer?->name ?: $salesOrder->customer?->perusahaan)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    protected function formatDate(mixed $date): ?string
    {
        if (! $date) {
            return null;
        }

        return Carbon::parse($date)->locale('id')->translatedFormat('l, d F Y');
    }

    /** 12 → "12", 12.5 → "12,5", 1200 → "1.200". */
    protected function formatQuantity(mixed $quantity): string
    {
        $formatted = number_format((float) $quantity, 2, ',', '.');

        return rtrim(rtrim($formatted, '0'), ',');
    }
}
