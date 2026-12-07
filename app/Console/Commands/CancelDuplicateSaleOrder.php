<?php

namespace App\Console\Commands;

use App\Models\SaleOrder;
use App\Services\SalesOrderService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Membatalkan SO dobel (nomor sama) dari server dengan logika pembatalan aplikasi yang sama (reservasi stok dilepas,
 * saldo titip COD dikembalikan, alasan dicatat). Tanpa --execute hanya menampilkan daftar dan SO yang akan dibatalkan.
 */
class CancelDuplicateSaleOrder extends Command
{
    protected $signature = 'sales:cancel-duplicate-so
        {so_number : Nomor SO yang dobel, mis. SO-00033}
        {--id= : ID SO yang dibatalkan (kosong = yang dibuat paling akhir dan belum punya DO aktif)}
        {--reason= : Alasan pembatalan (wajib saat --execute)}
        {--execute : Benar-benar membatalkan}';

    protected $description = 'Batalkan SO dobel dengan nomor yang sama (keputusan Owner), aman dan tercatat';

    public function handle(SalesOrderService $service): int
    {
        $rows = SaleOrder::withoutGlobalScopes()->where('so_number', $this->argument('so_number'))->orderBy('id')
            ->withCount(['deliveryOrder as active_do' => fn ($q) => $q->whereNotIn('delivery_orders.status', ['closed', 'reject'])])
            ->with('customer:id,name')->get();

        if ($rows->count() < 2) {
            $this->error("Nomor {$this->argument('so_number')} tidak dobel (ditemukan {$rows->count()} SO). Tidak ada yang dibatalkan.");

            return self::FAILURE;
        }

        $this->table(['ID', 'Customer', 'Status', 'DO aktif', 'Penawaran', 'Dibuat'], $rows->map(fn ($so) => [
            $so->id, $so->customer?->name, $so->status, $so->active_do, $so->quotation_id ?: '-', $so->created_at,
        ])->all());

        $target = $this->option('id')
            ? $rows->firstWhere('id', (int) $this->option('id'))
            : $rows->reverse()->first(fn ($so) => $so->active_do === 0 && ! in_array($so->status, ['canceled', 'reject', 'closed'], true));

        if (! $target) {
            $this->error('Tidak ada SO yang bisa dibatalkan otomatis (semua punya DO aktif atau sudah batal). Pilih dengan --id setelah DO-nya dibatalkan.');

            return self::FAILURE;
        }
        if ($rows->where('id', '!=', $target->id)->whereNotIn('status', ['canceled', 'reject', 'closed'])->isEmpty()) {
            $this->error("SO ID {$target->id} adalah satu-satunya yang masih aktif. Tidak dibatalkan agar pesanan tidak hilang.");

            return self::FAILURE;
        }

        $this->info("Akan dibatalkan: SO ID {$target->id} ({$target->so_number}, {$target->customer?->name}, dibuat {$target->created_at}).");
        if (! $this->option('execute')) {
            $this->line('Mode cek. Jalankan lagi dengan --execute --reason="..." untuk membatalkan.');

            return self::SUCCESS;
        }

        $reason = trim((string) $this->option('reason'));
        if (mb_strlen($reason) < 5) {
            $this->error('Isi --reason minimal 5 karakter, mis. --reason="SO dobel, tersimpan dua kali; keputusan Owner".');

            return self::FAILURE;
        }

        try {
            $target->update(['notes' => trim((string) $target->notes . "\n[Dibatalkan: " . now()->format('d/m/Y H:i') . ' dari server]: ' . $reason)]);
            $service->cancel($target);
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first());

            return self::FAILURE;
        }

        $this->info("SO ID {$target->id} dibatalkan. SO lain dengan nomor {$target->so_number} tetap berjalan.");

        return self::SUCCESS;
    }
}
