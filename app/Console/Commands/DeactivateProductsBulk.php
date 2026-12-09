<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Laporan operasional 8 Des 2026: produk yang bukan milik usaha ini (ikut migrasi data lama, mis. kode DT-PTRB…) muncul di pilihan
 * SO dan mudah salah klik. Perintah ini MENONAKTIFKAN (is_active = false), tidak menghapus: produk hilang dari pilihan SO/penawaran,
 * riwayat tetap utuh dan bisa diaktifkan lagi di Master Produk. Default hanya cek; --execute untuk menjalankan.
 */
class DeactivateProductsBulk extends Command
{
    protected $signature = 'produk:nonaktifkan-massal
        {--awalan=* : Awalan kode/SKU produk, boleh lebih dari satu (mis. --awalan=DT-PTRB)}
        {--cabang= : Kode cabang pemilik produk (produk hasil migrasi toko lain)}
        {--execute : Jalankan. Tanpa ini hanya menampilkan daftar}';

    protected $description = 'Nonaktifkan produk massal per awalan kode atau cabang (tanpa menghapus), dengan laporan CSV';

    public function handle(): int
    {
        $prefixes = array_values(array_filter(array_map('trim', (array) $this->option('awalan'))));
        $cabangKode = trim((string) $this->option('cabang'));
        if ($prefixes === [] && $cabangKode === '') {
            $this->error('Isi --awalan atau --cabang. Contoh: php artisan produk:nonaktifkan-massal --awalan=DT-PTRB');

            return self::FAILURE;
        }
        foreach ($prefixes as $p) {
            if (mb_strlen($p) < 3) {
                $this->error("Awalan \"{$p}\" terlalu pendek (minimal 3 karakter) dan berisiko mengenai produk sendiri.");

                return self::FAILURE;
            }
        }

        $cabangId = null;
        if ($cabangKode !== '') {
            $cabangId = DB::table('cabangs')
                ->where('kode', $cabangKode)
                ->whereNull('deleted_at')
                ->value('id');
            if (! $cabangId) {
                $this->error("Cabang berkode {$cabangKode} tidak ditemukan. Solusi: cek kode di Master Cabang.");

                return self::FAILURE;
            }
        }

        $query = Product::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->when($prefixes !== [], fn ($q) => $q->where(function ($w) use ($prefixes) {
                foreach ($prefixes as $p) {
                    $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $p).'%';
                    $w->orWhere('sku', 'like', $like);
                }
            }))
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId));

        $products = $query->orderBy('sku')->get(['id', 'sku', 'name', 'cabang_id']);
        if ($products->isEmpty()) {
            $this->info('Tidak ada produk aktif yang cocok. Tidak ada yang diubah.');

            return self::SUCCESS;
        }

        $ids = $products->pluck('id');
        $stock = DB::table('inventory_stocks')->join('warehouses', 'warehouses.id', '=', 'inventory_stocks.warehouse_id')
            ->whereIn('product_id', $ids)
            ->whereNull('inventory_stocks.deleted_at')
            ->whereNull('warehouses.deleted_at')
            ->where('warehouses.status', 1)
            ->where('qty_available', '>', 0)
            ->groupBy('product_id')->selectRaw('product_id, SUM(qty_available) AS total')->pluck('total', 'product_id');
        $openSo = DB::table('sale_order_items')->join('sale_orders', 'sale_orders.id', '=', 'sale_order_items.sale_order_id')
            ->whereIn('product_id', $ids)->whereNull('sale_orders.deleted_at')
            ->whereNotIn('sale_orders.status', ['canceled', 'reject', 'closed', 'completed'])
            ->groupBy('product_id')->selectRaw("product_id, GROUP_CONCAT(DISTINCT sale_orders.so_number SEPARATOR ' ') AS nomor")->pluck('nomor', 'product_id');

        $rows = $products->map(fn ($p) => [
            'id' => $p->id, 'sku' => $p->sku, 'nama' => $p->name,
            'stok_gudang_aktif' => (float) ($stock[$p->id] ?? 0),
            'so_terbuka' => (string) ($openSo[$p->id] ?? ''),
        ]);
        // Produk yang masih dipakai SO terbuka dilewati: menonaktifkannya membuat SO itu sulit diproses.
        $skip = $rows->filter(fn ($r) => $r['so_terbuka'] !== '');
        $todo = $rows->reject(fn ($r) => $r['so_terbuka'] !== '');

        $this->table(['id', 'SKU', 'Nama', 'Stok di gudang aktif', 'SO terbuka'], $rows->take(30)->map(fn ($r) => array_values($r))->all());
        if ($rows->count() > 30) {
            $this->line('… '.($rows->count() - 30).' produk lain ada di file laporan.');
        }

        $dir = storage_path('app/produk-nonaktif');
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            $this->error("Folder laporan {$dir} tidak bisa dibuat. Solusi: periksa izin tulis folder storage.");

            return self::FAILURE;
        }
        $file = $dir.'/'.now()->format('Ymd-His').($this->option('execute') ? '-dijalankan' : '-cek').'.csv';
        $fh = fopen($file, 'w');
        fputcsv($fh, ['id', 'sku', 'nama', 'stok_gudang_aktif', 'so_terbuka', 'hasil']);
        foreach ($rows as $r) {
            fputcsv($fh, array_merge(array_values($r), [$r['so_terbuka'] !== '' ? 'dilewati (SO terbuka)' : ($this->option('execute') ? 'dinonaktifkan' : 'akan dinonaktifkan')]));
        }
        fclose($fh);

        $withStock = $todo->filter(fn ($r) => $r['stok_gudang_aktif'] > 0)->count();
        $this->line("Cocok: {$rows->count()} produk. Akan dinonaktifkan: {$todo->count()}. Dilewati karena SO terbuka: {$skip->count()}.");
        if ($withStock > 0) {
            $this->warn("{$withStock} produk masih punya stok di gudang aktif. Pastikan memang bukan barang sendiri sebelum menjalankan.");
        }
        $this->line("Laporan: {$file}");

        if (! $this->option('execute')) {
            $this->info('Mode cek: belum ada yang diubah. Jalankan lagi dengan --execute bila daftar sudah benar.');

            return self::SUCCESS;
        }

        $changed = 0;
        foreach ($todo->pluck('id')->chunk(500) as $chunk) {
            $changed += Product::withoutGlobalScopes()->whereNull('deleted_at')->whereIn('id', $chunk)->update(['is_active' => false, 'updated_at' => now()]);
        }
        $this->info("{$changed} produk dinonaktifkan. Bisa diaktifkan lagi per produk di Master Produk (centang Aktif).");

        return self::SUCCESS;
    }
}
