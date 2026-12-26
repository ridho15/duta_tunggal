<?php

namespace App\Services;

use App\Models\Cabang;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Migrasi V1 (aplikasi inventory lama: database `inventory` knr_* dan `inventory_cab` dtm_*) ke V2, dipakai
 * `php artisan legacy:migrasi-v1`. Kelas ini menambah tiga hal di atas alat legacy:* yang sudah ada:
 *
 *  1. preflight(): cek database V1, tabel & kolom yang dibaca alat legacy:*, target cabang/gudang V2, data ganda.
 *  2. archiveAllTables(): SETIAP baris dari SETIAP tabel V1 yang tidak diarsip legacy:import-transaction-archive
 *     (mis. products, customers, users, funds, logs) disimpan utuh ke legacy_transaction_archives (row_kind "raw"),
 *     sehingga tidak ada data V1 yang hilang. Kolom rahasia (password/token) tidak disalin.
 *  3. reconcile(): cocokkan jumlah baris, kode master, stok, dokumen dan nilai V1 vs V2. Satu SELISIH = migrasi belum benar.
 */
class LegacyV1MigrationService
{
    public const PREFIX = ['inventory' => 'knr', 'inventory_cab' => 'dtm', 'duabelas' => 'dtm'];

    /** Definisi sumber V1 aktif dari config/legacy.php (termasuk database, prefix tabel, dan doc_tag). */
    public static function sources(): array
    {
        $out = [];
        foreach (config('legacy.v1.sources', []) as $name => $cfg) {
            $prefix = $cfg['prefix'] ?? (self::PREFIX[$name] ?? 'dtm');
            $out[$name] = [
                'name' => $name,
                'database' => (string) ($cfg['database'] ?? $name),
                'prefix' => (string) $prefix,
                'doc_tag' => (string) ($cfg['doc_tag'] ?? ($name === 'inventory' ? 'INV' : ($name === 'inventory_cab' ? 'CAB' : strtoupper(substr($name, 0, 3))))),
                'label' => (string) ($cfg['label'] ?? $name),
            ];
        }

        return $out;
    }

    public static function sourceMeta(string $source): ?array
    {
        return self::sources()[$source] ?? null;
    }

    public static function database(string $source): string
    {
        return self::sourceMeta($source)['database'] ?? $source;
    }

    public static function prefix(string $source): string
    {
        return self::sourceMeta($source)['prefix'] ?? (self::PREFIX[$source] ?? 'dtm');
    }

    public static function docTag(string $source): string
    {
        return self::sourceMeta($source)['doc_tag'] ?? ($source === 'inventory_cab' ? 'CAB' : 'INV');
    }

    /** Prefiks nomor dokumen hasil migrasi dari config/legacy.php (default T178-). */
    public static function docPrefix(): string
    {
        return (string) config('legacy.v1.doc_prefix', 'T178-');
    }

    /** Format prefiks dokumen tanpa pengulangan tag (mis. T178-SO-00001234, bukan T178-SO-T178-00001234). */
    public static function docNumberPrefix(string $type, string $source): string
    {
        $base = rtrim(self::docPrefix(), '-');
        $tag = strtoupper(trim(self::docTag($source)));
        if ($tag !== '' && $tag !== strtoupper($base)) {
            return "{$base}-{$type}-{$tag}-";
        }

        return "{$base}-{$type}-";
    }

    public static function isCabangSource(string $source): bool
    {
        return self::prefix($source) === 'dtm';
    }

    /** Validasi daftar sumber dari input CLI/service; kosong berarti default sources. */
    public static function normalizeSourceList(array $sourceNames, array $default = ['inventory', 'inventory_cab']): array
    {
        $sourceNames = array_values(array_filter(array_map('trim', $sourceNames)));
        if ($sourceNames === []) {
            return $default;
        }

        $allowed = array_keys(self::sources());
        foreach ($sourceNames as $sourceName) {
            if (! in_array($sourceName, $allowed, true)) {
                throw new \InvalidArgumentException('Source tidak valid. Gunakan: ' . implode(', ', $allowed) . '.');
            }
        }

        return array_values(array_unique($sourceNames));
    }

    public function __construct(private readonly LegacyV1TargetResolver $targets)
    {
    }

    /** Kolom V1 yang dibaca langsung oleh LegacyInventoryMigrationService / LegacyTransactionArchiveService. */
    public const REQUIRED = [
        'product_categories' => ['id', 'category_name', 'category_code', 'price_increment_percent'],
        'products' => ['id', 'product_code', 'product_name', 'limit_price', 'tax_value', 'tax_type', 'product_category_id',
            'big_capacity', 'big_sell_qty', 'cost', 'percent_limit', 'satuan', 'kd_merk', 'real_cost'],
        'customers' => ['id', 'customer_name', 'customer_type', 'customer_address', 'customer_phone', 'customer_special', 'customer_hp',
            'customer_company', 'customer_email', 'customer_tempo', 'customer_credit', 'customer_code', 'customer_fax', 'customer_desc',
            'customer_nik', 'customer_paytype'],
        'suppliers' => ['id', 'supplier_name', 'supplier_address', 'supplier_phone', 'supplier_hp', 'supplier_company', 'supplier_email',
            'supplier_npwp', 'supplier_tempo', 'supplier_code', 'supplier_fax', 'supplier_contact', 'supplier_desc'],
        'inventories' => ['product_id', 'qty', 'qty_booking_mutation', 'qty_booking_sale'],
        'product_stocks' => ['product_id', 'min_qty'],
        'stores' => ['id', 'store_code', 'store_name', 'store_address', 'store_phone', 'status'],
        'warehouses' => ['id', 'warehouse_name', 'warehouse_code', 'warehouse_address', 'warehouse_phone', 'warehouse_type', 'status'],
    ];

    /** Dibaca LegacyOrderRequestRehydrationService; bila tidak ada, Permintaan Barang V1 hanya masuk arsip. */
    public const OPTIONAL = [
        'requests' => ['id', 'request_no', 'request_date'],
        'requests_detail' => ['id', 'request_id', 'product_code', 'qty'],
    ];

    /** Nama kolom yang tidak disalin ke arsip (rahasia login). */

    /**
     * Target toko per sumber (cabang + gudang tempat toko V1), dicocokkan dari V1 oleh LegacyV1TargetResolver; null bila belum dibuat.
     * Gudang per tempat V1 lain: LegacyV1TargetResolver::placeWarehouses().
     *
     * @return array<string, array{label: string, cabang_id: ?int, warehouse_id: ?int}>
     */
    public static function targets(): array
    {
        $resolver = app(LegacyV1TargetResolver::class);
        $out = [];
        foreach (array_keys(config('legacy.v1.sources', [])) as $source) {
            $out[$source] = $resolver->target($source);
        }

        return $out;
    }

    public static function table(string $source, string $suffix): string
    {
        return '`' . self::database($source) . '`.`' . self::prefix($source) . '_' . $suffix . '`';
    }

    /**
     * @return list<array{level: string, text: string, fix: string}>  level: ok | warn | error
     */
    public function preflight(array $sources, bool $preserveV2 = false): array
    {
        $checks = [];
        $add = function (string $level, string $text, string $fix = '') use (&$checks): void {
            $checks[] = ['level' => $level, 'text' => $text, 'fix' => $fix];
        };

        if (! Schema::hasTable('transaction_archives')) {
            $add('error', 'Tabel transaction_archives belum ada di V2.', 'Jalankan php artisan migrate --force lalu ulangi.');
        }

        $labels = self::sources();
        foreach ($sources as $source) {
            if (! isset($labels[$source])) {
                $add('error', "Sumber {$source} tidak dikenal.", 'Pakai salah satu dari: ' . implode(', ', array_keys($labels)) . '.');

                continue;
            }

            $dbName = self::database($source);
            $prefix = self::prefix($source);
            if (! $this->databaseExists($source)) {
                $add('error', "Database V1 `{$dbName}` (sumber `{$source}`) belum ada di server MySQL V2.",
                    "Muat dump dulu: mysql {$dbName} < file_dump.sql");

                continue;
            }

            try {
                DB::select('SELECT 1 FROM ' . self::table($source, 'products') . ' LIMIT 1');
            } catch (\Throwable $e) {
                $add('error', "User database V2 tidak bisa membaca `{$source}`: " . $e->getMessage(),
                    "Beri akses baca: GRANT SELECT ON `{$source}`.* TO '<user DB_USERNAME>'@'%'; (dijalankan sebagai root MySQL).");

                continue;
            }

            $columns = $this->columns($source);
            foreach (self::REQUIRED as $suffix => $needed) {
                $have = $columns[$suffix] ?? null;
                if ($have === null) {
                    $add('error', "Tabel {$prefix}_{$suffix} tidak ada di `{$dbName}`.",
                        'Pastikan dump yang dimuat adalah database aplikasi inventory V1 yang lengkap.');

                    continue;
                }
                $missing = array_diff($needed, $have);
                if ($missing) {
                    $add('error', 'Kolom ' . implode(', ', $missing) . " tidak ada di {$prefix}_{$suffix} ({$source}).",
                        'Struktur V1 berbeda dari yang dipetakan. Hentikan dan laporkan ke developer aplikasi (mapping perlu disesuaikan).');
                }
            }
            foreach (self::OPTIONAL as $suffix => $needed) {
                $have = $columns[$suffix] ?? null;
                if ($have === null || array_diff($needed, $have)) {
                    $add('warn', "Tabel {$prefix}_{$suffix} tidak ada / tidak lengkap di `{$dbName}`.",
                        'Permintaan Barang V1 hanya masuk arsip, tidak dibuat ulang sebagai Order Request.');
                }
            }

            foreach (['products' => 'product_code', 'customers' => 'customer_code', 'suppliers' => 'supplier_code'] as $suffix => $codeColumn) {
                if (! isset($columns[$suffix])) {
                    continue;
                }
                $dup = (int) DB::scalar('SELECT COUNT(*) FROM (SELECT ' . $codeColumn . ' FROM ' . self::table($source, $suffix)
                    . " WHERE COALESCE(TRIM({$codeColumn}), '') <> '' GROUP BY {$codeColumn} HAVING COUNT(*) > 1) d");
                if ($dup > 0) {
                    $rule = $suffix === 'products' ? 'baris yang memegang stok menang, bila tidak ada baris id terbesar; data V1 pusat menimpa cabang' : 'baris id terbesar menang';
                    $add('warn', "{$dup} kode ganda di {$prefix}_{$suffix} ({$source}): baris dengan kode sama menjadi satu data di V2 ({$rule}).",
                        'Data asli semua baris tetap tersimpan di arsip. Bila kode ganda itu sebenarnya barang/pihak berbeda, rapikan kodenya di V1 sebelum migrasi.');
                }
            }

            try {
                $plan = $this->targets->plan($source, true);
            } catch (\Throwable $e) {
                $add('error', "Target cabang/gudang {$source} tidak bisa ditentukan: " . $e->getMessage(), 'Periksa database V1 dan hak baca user aplikasi, lalu jalankan lagi.');

                continue;
            }
            foreach ($plan['errors'] as [$text, $fix]) {
                $add('error', $text, $fix);
            }
            foreach ($plan['warnings'] as $text) {
                $add('warn', $text);
            }
            foreach ($plan['notes'] as $text) {
                $add('ok', $text);
            }
            $state = fn (?int $id, string $status) => $id ? "{$status}, id {$id}" : 'BELUM ADA: dibuat dari data V1 saat --execute';
            foreach ($plan['stores'] as $storeId => $store) {
                if ($store['cabang']) {
                    $add('ok', "{$plan['label']}: toko V1 #{$storeId} {$store['kode']} ({$store['nama']}) → cabang {$store['cabang']['nama']} [{$store['cabang']['kode']}] ({$state($store['cabang']['id'], $store['cabang']['status'])}).");
                }
            }
            foreach ($plan['unused'] as $store) {
                $add('ok', "{$plan['label']}: toko V1 #{$store['id']} {$store['kode']} ({$store['nama']}) tidak dipakai data (tanpa stok/dokumen), tidak dibuat.");
            }
            foreach ($plan['places'] as $key => $place) {
                $add('ok', "  {$key} V1 (toko #{$place['store_id']})" . ($place['stock'] ? ' (ada stok)' : ' (dirujuk dokumen)') . ($place['is_store'] ? ' [tempat toko]' : '')
                    . " → gudang {$place['name']} [{$place['kode']}] cabang {$place['cabang_kode']} ({$state($place['warehouse_id'], $place['status'])}).");
                if (! $place['warehouse_id']) {
                    continue;
                }
                // Stok V2 yang bukan saldo awal migrasi V1 (tidak punya mutasi legacy_opening untuk produk & gudang itu).
                $foreign = (int) DB::table('inventory_stocks as s')->where('s.warehouse_id', $place['warehouse_id'])->where('s.qty_available', '<>', 0)
                    ->whereNotExists(fn ($q) => $q->from('stock_movements as m')->whereColumn('m.warehouse_id', 's.warehouse_id')
                        ->whereColumn('m.product_id', 's.product_id')->whereNull('m.deleted_at')->whereNotNull('m.meta->legacy_opening'))
                    ->count();
                if ($foreign > 0 && ! $preserveV2 && ! config('legacy.v1.allow_filled_warehouse')) {
                    $add('error', "Gudang V2 \"{$place['name']}\" (id {$place['warehouse_id']}) sudah berisi {$foreign} baris stok V2 yang bukan hasil migrasi V1. Migrasi akan MENGGANTI stok barang yang sama dengan saldo V1.",
                        'Pakai gudang kosong: ubah kode/nama gudang V2 itu agar tidak cocok dengan V1 (gudang baru dibuat otomatis) atau isi LEGACY_V1_*_GUDANG_ID. Bila stok V2 di gudang ini memang boleh diganti, isi LEGACY_V1_IZINKAN_GUDANG_BERISI=1 lalu php artisan config:clear.');
                } elseif ($foreign > 0 && $preserveV2) {
                    $add('warn', "Gudang {$place['name']} berisi {$foreign} baris stok aktif V2; mode --pertahankan-v2 akan menggabungkan mutasi & reservasi V2 di atas saldo awal V1.");
                } elseif ($foreign > 0) {
                    $add('warn', "Gudang {$place['name']} berisi {$foreign} baris stok V2 bukan hasil migrasi. Stok barang yang sama diganti dengan saldo V1 (diizinkan .env).");
                }
            }
        }

        foreach ($this->targets->newCodeCollisions(array_values(array_filter($sources, fn ($s) => self::sourceMeta($s) && $this->databaseExists($s)))) as $text) {
            $add('warn', $text);
        }
        foreach ($this->targets->duplicateDestinations($sources) as $text) {
            $add('error', $text . ' Stok/dokumen tempat kedua akan tercampur dengan tempat pertama.',
                'Bedakan kode/nama gudang di V1 atau V2, atau ubah LEGACY_V1_*_GUDANG_ID, lalu jalankan lagi.');
        }

        return $checks;
    }

    /**
     * Buat cabang/gudang V2 yang di preflight tertulis "BELUM ADA" (dari data toko/gudang V1). Hanya dipanggil dengan --execute; diulang = dipakai ulang.
     *
     * @return list<string>
     */
    public function createTargets(string $source): array
    {
        return $this->targets->apply($source);
    }

    /** @return array<string, int> nama tabel lengkap → jumlah baris (tepat) */
    public function sourceTableCounts(string $source): array
    {
        $counts = [];
        $db = self::database($source);
        foreach ($this->baseTables($source) as $table) {
            $counts[$table] = (int) DB::scalar("SELECT COUNT(*) FROM `{$db}`.`{$table}`");
        }

        return $counts;
    }

    /**
     * Arsip utuh tabel V1 yang tidak diarsip legacy:import-transaction-archive. Aman diulang (upsert per baris).
     *
     * @return list<array{table: string, rows: int, written: int, note: string}>
     */
    public function archiveAllTables(string $source, bool $execute, int $chunk = 500): array
    {
        $db = self::database($source);
        $prefix = self::prefix($source);
        $covered = array_map(fn ($t) => $prefix . '_' . $t['table'], LegacyTransactionArchiveService::TABLES);
        $result = [];

        foreach ($this->baseTables($source) as $table) {
            if (in_array($table, $covered, true)) {
                continue;
            }
            $archiveName = $this->archiveName($source, $table);
            $rows = (int) DB::scalar("SELECT COUNT(*) FROM `{$db}`.`{$table}`");
            $columns = $this->columns($source, true)[$table] ?? [];
            $hasId = in_array('id', $columns, true) && $this->isIntegerColumn($source, $table, 'id');
            $written = 0;

            if ($execute && $rows > 0) {
                $write = function (array $buffer): void {
                    DB::table('transaction_archives')->upsert($buffer, ['source_name', 'table_name', 'legacy_id'], ['payload', 'updated_at']);
                };
                $buffer = [];
                $build = function (array $row, int $legacyId) use ($source, $archiveName): array {
                    return [
                        'source_name' => $source, 'table_name' => $archiveName, 'row_kind' => 'raw', 'transaction_type' => 'raw',
                        'legacy_id' => $legacyId, 'payload' => LegacyTransactionArchiveService::encodePayload($row), 'created_at' => now(), 'updated_at' => now(),
                    ];
                };

                if ($hasId) {
                    $last = PHP_INT_MIN;
                    do {
                        $batch = DB::select("SELECT * FROM `{$db}`.`{$table}` WHERE id > ? ORDER BY id LIMIT {$chunk}", [$last]);
                        foreach ($batch as $row) {
                            $row = (array) $row;
                            $last = (int) $row['id'];
                            $buffer[] = $build($row, $last);
                        }
                        if ($buffer) {
                            $write($buffer);
                            $written += count($buffer);
                            $buffer = [];
                        }
                    } while (count($batch) === $chunk);
                } else {
                    // Tanpa kolom id: nomor urut stabil berdasarkan seluruh kolom (data V1 tidak berubah selama migrasi)
                    $order = implode(', ', array_map(fn ($c) => "`{$c}`", $columns));
                    $offset = 0;
                    do {
                        $batch = DB::select("SELECT * FROM `{$db}`.`{$table}` ORDER BY {$order} LIMIT {$chunk} OFFSET {$offset}");
                        foreach ($batch as $i => $row) {
                            $buffer[] = $build((array) $row, $offset + $i + 1);
                        }
                        $offset += count($batch);
                        if ($buffer) {
                            $write($buffer);
                            $written += count($buffer);
                            $buffer = [];
                        }
                    } while (count($batch) === $chunk);
                }
            }

            $result[] = ['table' => $table, 'rows' => $rows, 'written' => $written,
                'note' => $hasId ? '' : 'tanpa kolom id: nomor urut dipakai sebagai legacy_id'];
        }

        return $result;
    }

    /**
     * @return list<array{area: string, item: string, v1: string, v2: string, ok: bool, note: string}>
     */
    public function reconcile(array $sources): array
    {
        $rows = [];
        $add = function (string $area, string $item, float|int|string $v1, float|int|string $v2, ?bool $ok = null, string $note = '') use (&$rows): void {
            $ok ??= is_numeric($v1) && is_numeric($v2) ? abs((float) $v1 - (float) $v2) < 0.005 : $v1 === $v2;
            $fmt = fn ($v) => is_float($v) ? number_format($v, 2, ',', '.') : (string) $v;
            $rows[] = ['area' => $area, 'item' => $item, 'v1' => $fmt($v1), 'v2' => $fmt($v2), 'ok' => $ok, 'note' => $note];
        };

        foreach ($sources as $source) {
            $p = self::prefix($source);
            $label = $source;

            // 1. Arsip: setiap tabel V1 → jumlah baris arsip sama (tidak ada data hilang)
            foreach ($this->sourceTableCounts($source) as $table => $count) {
                $archived = (int) DB::table('transaction_archives')->where('source_name', $source)
                    ->where('table_name', $this->archiveName($source, $table))->count();
                $add('Arsip lengkap', "{$label}.{$table}", $count, $archived);
            }

            // 2. Master data: setiap kode V1 ada di V2
            $master = [
                ['Customer', 'customers', 'customer_code', 'CUST', 'customers', 'code'],
                ['Supplier', 'suppliers', 'supplier_code', 'SUP', 'suppliers', 'code'],
                ['Produk', 'products', 'product_code', 'PRD', 'products', 'sku'],
            ];
            foreach ($master as [$name, $suffix, $codeColumn, $genPrefix, $v2Table, $v2Column]) {
                $codes = [];
                foreach (DB::cursor("SELECT id, {$codeColumn} AS code FROM " . self::table($source, $suffix)) as $r) {
                    $code = trim((string) $r->code) !== '' ? trim((string) $r->code) : strtoupper($genPrefix . '-' . str_replace('_', '-', $source) . '-' . $r->id);
                    $codes[strtolower($code)] = $code;
                }
                $found = 0;
                foreach (array_chunk(array_values($codes), 1000) as $chunk) {
                    $found += (int) DB::table($v2Table)->whereNull('deleted_at')->whereIn($v2Column, $chunk)->count();
                }
                $add('Master', "{$name} ({$label}): kode unik V1 ada di V2", count($codes), $found);
            }
            // Kategori: setiap produk V1 di V2 berada di kategori dengan nama yang sama (nama V1 setelah &amp; dll. diterjemahkan)
            $dec = fn ($v) => mb_strtolower(trim(html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            // Kode ganda (per toko): kategori baris pemenang yang sama dengan impor produk.
            $winners = array_flip(app(LegacyInventoryMigrationService::class)->productWinnerIds($source));
            $v1Cat = [];
            foreach (DB::cursor('SELECT p.id, p.product_code AS sku, c.category_name FROM ' . self::table($source, 'products') . ' p JOIN '
                . self::table($source, 'product_categories') . ' c ON c.id = p.product_category_id') as $r) {
                if (trim((string) $r->sku) !== '' && isset($winners[(int) $r->id])) {
                    $v1Cat[mb_strtoupper(trim((string) $r->sku))] = $dec($r->category_name);
                }
            }
            // Kode yang juga ada di V1 pusat memakai data pusat (pusat dimigrasi terakhir): dicek di baris pusat.
            if ($source === 'inventory_cab' && in_array('inventory', $sources, true)) {
                foreach (DB::cursor('SELECT product_code FROM ' . self::table('inventory', 'products')) as $r) {
                    unset($v1Cat[mb_strtoupper(trim((string) $r->product_code))]);
                }
            }
            $catOk = 0;
            foreach (array_chunk(array_keys($v1Cat), 1000) as $chunk) {
                foreach (DB::table('products as p')->join('product_categories as c', 'c.id', '=', 'p.product_category_id')
                    ->whereNull('p.deleted_at')->whereIn('p.sku', $chunk)->get(['p.sku', 'c.name']) as $r) {
                    $catOk += ($v1Cat[mb_strtoupper(trim((string) $r->sku))] ?? null) === $dec($r->name) ? 1 : 0;
                }
            }
            $add('Master', "Produk di kategori yang sama ({$label})", count($v1Cat), $catOk, null,
                $source === 'inventory_cab' && in_array('inventory', $sources, true) ? 'tanpa kode yang juga ada di pusat (memakai kategori pusat)' : '');

            // 3. Stok: per tempat V1 → gudang V2 hasil pemetaan, per SKU (huruf besar/kecil sama)
            $plan = $this->targets->plan($source, true);
            $warehouses = $this->targets->placeWarehouses($source);
            foreach ($plan['places'] as $key => $place) {
                if (! $place['stock']) {
                    continue; // tempat yang hanya dirujuk dokumen: stok V1 0
                }
                $warehouseId = $warehouses[$key] ?? 0;
                $v1Stock = [];
                foreach (DB::cursor('SELECT p.product_code, COALESCE(i.qty, 0) AS qty FROM ' . self::table($source, 'products') . ' p LEFT JOIN (SELECT product_id, SUM(qty) AS qty FROM '
                    . self::table($source, 'inventories') . ' WHERE place_type = ? AND place_id = ? GROUP BY product_id) i ON i.product_id = p.id', [$place['type'], $place['id']]) as $r) {
                    $sku = mb_strtoupper(trim((string) $r->product_code));
                    if ($sku !== '') {
                        $v1Stock[$sku] = ($v1Stock[$sku] ?? 0) + (float) $r->qty;
                    }
                }
                $v2Stock = [];
                foreach (array_chunk(array_keys($v1Stock), 1000) as $chunk) {
                    foreach (DB::table('inventory_stocks as s')->join('products as p', 'p.id', '=', 's.product_id')
                        ->where('s.warehouse_id', $warehouseId)->whereNull('s.rak_id')->whereNull('p.deleted_at')->whereIn('p.sku', $chunk)
                        ->groupBy('p.sku')->selectRaw('p.sku, SUM(s.qty_available) AS qty')->get() as $r) {
                        $v2Stock[mb_strtoupper(trim((string) $r->sku))] = (float) $r->qty;
                    }
                }
                $diff = array_filter(array_keys($v1Stock), fn ($sku) => abs($v1Stock[$sku] - ($v2Stock[$sku] ?? 0.0)) >= 0.005);
                $at = "{$label} {$key} (toko #{$place['store_id']}) → gudang id {$warehouseId}";
                $add('Stok', "Total qty ({$at})", round(array_sum($v1Stock), 2), round(array_sum(array_intersect_key($v2Stock, $v1Stock)), 2));
                $add('Stok', "Barang dengan qty V1 = V2 ({$at})", count($v1Stock), count($v1Stock) - count($diff), null,
                    $diff ? 'contoh selisih: ' . implode(', ', array_slice($diff, 0, 5)) : '');
                $opening = (float) DB::table('stock_movements')->whereNull('deleted_at')->where('warehouse_id', $warehouseId)->where('meta->legacy_opening', $source)
                    ->selectRaw("COALESCE(SUM(CASE WHEN type = 'adjustment_out' THEN -quantity ELSE quantity END), 0) AS q")->value('q');
                $add('Stok', "Saldo awal kartu stok ({$at})", round(array_sum($v1Stock), 2), round($opening, 2));
            }

            // 4. Dokumen dibuat ulang di modul V2 (jumlah & nilai)
            $docs = fn (string $table, string $kind = 'document') => DB::table('transaction_archives')
                ->where('source_name', $source)->where('table_name', $table)->where('row_kind', $kind);
            $this->compareDocs($add, $label, 'Quotation', $docs('quotations')->count(),
                DB::table('quotations')->where('legacy_source_name', $source)->count());
            $t = fn (string $suffix) => self::table($source, $suffix);
            $v1Scalar = fn (string $sql) => (float) DB::scalar($sql);
            $salePaid = "EXISTS (SELECT 1 FROM {$t('sales_payment')} sp WHERE sp.sale_id = s.id AND sp.payment_value > 0)";
            $invoiced = "(s.invoice_date IS NOT NULL OR TRIM(COALESCE(s.invoice_no, '')) <> '' OR {$salePaid})";
            $soInv = DB::table('invoices')->whereNull('deleted_at')->where('invoice_number', 'like', self::docPrefix() . "INV-SO-{$source}-%");
            $this->compareDocs($add, $label, 'Sales Order', (int) DB::scalar("SELECT COUNT(*) FROM {$t('sales')}"),
                DB::table('sale_orders')->where('legacy_source_name', $source)->count());
            $this->compareDocs($add, $label, 'Invoice penjualan (penjualan yang difakturkan/dibayar di V1)',
                (int) DB::scalar("SELECT COUNT(*) FROM {$t('sales')} s WHERE {$invoiced}"), (clone $soInv)->count());
            $add('Nilai', "Total invoice penjualan ({$label})", $v1Scalar("SELECT COALESCE(SUM(s.total_sales), 0) FROM {$t('sales')} s WHERE {$invoiced}"),
                (float) (clone $soInv)->sum('total'));
            $add('Nilai', "Pembayaran customer ({$label})", $v1Scalar("SELECT COALESCE(SUM(sp.payment_value), 0) FROM {$t('sales_payment')} sp JOIN {$t('sales')} s ON s.id = sp.sale_id WHERE sp.payment_value > 0"),
                (float) DB::table('customer_receipt_items as i')->join('invoices as v', 'v.id', '=', 'i.invoice_id')->whereNull('i.deleted_at')
                    ->where('v.invoice_number', 'like', self::docPrefix() . "INV-SO-{$source}-%")->sum('i.amount'));
            $v1ArRemaining = $v1Scalar("SELECT COALESCE(SUM(GREATEST(0, s.total_sales - COALESCE(p.paid, 0))), 0) FROM {$t('sales')} s LEFT JOIN (SELECT sale_id, SUM(payment_value) AS paid FROM {$t('sales_payment')} WHERE payment_value > 0 GROUP BY sale_id) p ON p.sale_id = s.id WHERE {$invoiced}");
            $add('Nilai', "Sisa piutang ({$label})", $v1ArRemaining,
                (float) DB::table('account_receivables as r')->join('invoices as v', 'v.id', '=', 'r.invoice_id')
                    ->where('v.invoice_number', 'like', self::docPrefix() . "INV-SO-{$source}-%")->sum('r.remaining'));

            // Per cabang: penjualan V1 per toko (sales.store_id) dan pembelian per toko dokumen → SO/PO V2 di cabang toko itu.
            foreach ([['Sales Order', 'sales', 'sale_orders'], ['Purchase Order', 'purchases', 'purchase_orders']] as [$name, $suffix, $v2Table]) {
                $perCabang = [];
                $cols = in_array('store_id', $this->columns($source)[$suffix] ?? [], true) ? 'store_id' : '0 AS store_id';
                $cols .= in_array('location', $this->columns($source)[$suffix] ?? [], true) ? ', location, location_id' : '';
                foreach (DB::select("SELECT {$cols}, COUNT(*) AS n FROM {$t($suffix)} GROUP BY " . (str_contains($cols, 'location') ? '1, 2, 3' : '1')) as $r) {
                    $target = $this->targets->documentTarget($source, (array) $r);
                    $perCabang[$target['cabang_id'] ?? 0] = ($perCabang[$target['cabang_id'] ?? 0] ?? 0) + (int) $r->n;
                }
                $v2 = DB::table($v2Table)->where('legacy_source_name', $source)->groupBy('cabang_id')->selectRaw('cabang_id, COUNT(*) AS n')->pluck('n', 'cabang_id')->all();
                foreach ($perCabang as $cabangId => $count) {
                    $add('Dokumen', "{$name} ({$label}) di cabang id " . ($cabangId ?: '(toko tidak terpetakan)'), $count, (int) ($v2[$cabangId] ?? 0));
                }
            }

            $fullyReceivedStatus = "LOWER(TRIM(COALESCE(p.purchase_status, ''))) LIKE '%diterima semua%' AND LOWER(TRIM(COALESCE(p.purchase_status, ''))) NOT LIKE '%belum%'";
            $receivedLineExpr = "LEAST(d.qty, CASE WHEN (d.receive_qty IS NULL OR d.receive_qty = '') AND {$fullyReceivedStatus} THEN d.qty ELSE COALESCE(d.receive_qty, 0) END)";
            $received = "EXISTS (SELECT 1 FROM {$t('purchases_detail')} d WHERE d.purchase_id = p.id AND d.qty > 0 AND ((d.receive_qty IS NOT NULL AND d.receive_qty <> '' AND d.receive_qty > 0) OR ((d.receive_qty IS NULL OR d.receive_qty = '') AND {$fullyReceivedStatus})))";
            $poInv = DB::table('invoices')->whereNull('deleted_at')->where('invoice_number', 'like', self::docPrefix() . "INV-PO-{$source}-%");
            $this->compareDocs($add, $label, 'Purchase Order', (int) DB::scalar("SELECT COUNT(*) FROM {$t('purchases')}"),
                DB::table('purchase_orders')->where('legacy_source_name', $source)->count());
            $add('Nilai', "Qty diterima ({$label})", $v1Scalar("SELECT COALESCE(SUM({$receivedLineExpr}), 0) FROM {$t('purchases_detail')} d JOIN {$t('purchases')} p ON p.id = d.purchase_id WHERE d.qty > 0"),
                (float) DB::table('purchase_receipt_items as i')->join('purchase_receipts as r', 'r.id', '=', 'i.purchase_receipt_id')
                    ->whereNull('r.deleted_at')->where('r.receipt_number', 'like', self::docNumberPrefix('GRN', $source) . '%')->sum('i.qty_accepted'));
            $this->compareDocs($add, $label, 'Invoice pembelian (pembelian yang sudah diterima di V1)',
                (int) DB::scalar("SELECT COUNT(*) FROM {$t('purchases')} p WHERE {$received}"), (clone $poInv)->count());
            $add('Nilai', "Total invoice pembelian ({$label})", $v1Scalar("SELECT COALESCE(SUM(p.total_purchases), 0) FROM {$t('purchases')} p WHERE {$received}"),
                (float) DB::table('account_payables as ap')->join('invoices as v', 'v.id', '=', 'ap.invoice_id')
                    ->whereNull('v.deleted_at')->whereNull('ap.deleted_at')
                    ->where('v.invoice_number', 'like', self::docPrefix() . "INV-PO-{$source}-%")->sum('ap.total'));
            $add('Nilai', "Pembayaran supplier ({$label})", $v1Scalar("SELECT COALESCE(SUM(y.payment_value), 0) FROM {$t('purchases_payment')} y JOIN {$t('purchases')} p ON p.id = y.purchase_id WHERE y.payment_value > 0 AND {$received}"),
                (float) DB::table('vendor_payment_details as i')->join('invoices as v', 'v.id', '=', 'i.invoice_id')
                    ->whereNull('i.deleted_at')->whereNull('v.deleted_at')
                    ->where('v.invoice_number', 'like', self::docPrefix() . "INV-PO-{$source}-%")->sum('i.amount_idr'));
            $this->compareDocs($add, $label, 'Mutasi stok', $docs('mutations')->count(),
                DB::table('stock_transfers')->where('transfer_number', 'like', self::docPrefix() . "MT-{$source}-%")->count());
            $this->compareDocs($add, $label, 'Penyesuaian stok', $docs('stock_adjustment', 'adjustment')->count(),
                DB::table('stock_adjustments')->where('adjustment_number', 'like', self::docPrefix() . "SA-{$source}-%")->count());
            if (isset($this->columns($source)['requests'])) {
                $this->compareDocs($add, $label, 'Permintaan barang (OR)', (int) DB::scalar('SELECT COUNT(*) FROM ' . self::table($source, 'requests')),
                    DB::table('order_requests')->where('request_number', 'like', self::docPrefix() . "OR-{$source}-%")->count());
            }
            if (isset($this->columns($source)['users'])) {
                $v1Users = (int) DB::scalar('SELECT COUNT(*) FROM ' . self::table($source, 'users'));
                $v1UserNames = array_map(fn ($r) => strtolower(trim((string) $r->username)), DB::select('SELECT username FROM ' . self::table($source, 'users')));
                $foundUsers = 0;
                foreach (array_chunk(array_filter($v1UserNames), 500) as $chunk) {
                    $foundUsers += (int) DB::table('users')->whereIn(DB::raw('LOWER(username)'), $chunk)->count();
                }
                $add('User', "Akun pengguna ({$label}): username V1 ada di V2", $v1Users, $foundUsers);
            }
        }

        $open = DB::table('stock_movements as m')->join('products as p', 'p.id', '=', 'm.product_id')->whereNull('m.deleted_at')
            ->where('m.type', 'adjustment_in')->whereNotNull('m.meta->legacy_opening')
            ->selectRaw('COALESCE(SUM(m.value), 0) AS v1, COALESCE(SUM(m.quantity * p.cost_price), 0) AS v2, COALESCE(SUM(m.quantity), 0) AS qty')->first();
        $add('Stok', 'Nilai persediaan awal (qty × HPP V1 vs qty × HPP produk V2)', round((float) $open->v1, 2), round((float) $open->v2, 2),
            abs((float) $open->v1 - (float) $open->v2) <= 0.005 * (float) $open->qty + 0.005, 'toleransi pembulatan HPP rata-rata Rp 0,005 per unit');

        return $rows;
    }

    private function compareDocs(callable $add, string $label, string $name, int $v1, int $v2): void
    {
        $add('Dokumen', "{$name} ({$label})", $v1, $v2, null, $v1 !== $v2 ? 'lihat log langkah rehidrasi: dokumen dilewati beserta alasannya' : '');
    }

    /**
     * HPP produk = rata-rata tertimbang qty saldo awal V1 dari semua sumber (nilai movement LEGACY-OPEN = qty × HPP sumbernya).
     * Tanpa ini HPP ditimpa sumber terakhir (pusat) walau stoknya 0 di pusat, sehingga pengiriman stok cabang dinilai salah.
     * Produk tanpa saldo awal tetap memakai HPP hasil impor master. Aman diulang.
     */
    public function applyOpeningCost(): int
    {
        $rows = DB::table('stock_movements')->whereNull('deleted_at')->where('type', 'adjustment_in')->whereNotNull('meta->legacy_opening')
            ->groupBy('product_id')->havingRaw('SUM(quantity) > 0')
            ->selectRaw('product_id, SUM(quantity) AS qty, SUM(value) AS value')->get();
        $updated = 0;
        foreach ($rows as $r) {
            $updated += DB::table('products')->where('id', $r->product_id)
                ->update(['cost_price' => round((float) $r->value / (float) $r->qty, 2), 'updated_at' => now()]);
        }

        return $updated;
    }

    /** Nama di arsip: tanpa prefix knr_/dtm_ (sama dengan legacy:import-transaction-archive), tabel lain nama lengkap. */
    public function archiveName(string $source, string $table): string
    {
        $prefix = self::prefix($source) . '_';

        return str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : $table;
    }

    public function databaseExists(string $source): bool
    {
        return (bool) DB::scalar('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [self::database($source)]);
    }

    /** @return list<string> */
    private function baseTables(string $source): array
    {
        return array_map(fn ($r) => $r->t, DB::select(
            "SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME", [self::database($source)]
        ));
    }

    /** @return array<string, list<string>> suffix (atau nama lengkap bila $fullNames) → kolom */
    private function columns(string $source, bool $fullNames = false): array
    {
        $out = [];
        $prefix = self::prefix($source) . '_';
        foreach (DB::select('SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION', [self::database($source)]) as $r) {
            $key = $fullNames ? $r->t : (str_starts_with($r->t, $prefix) ? substr($r->t, strlen($prefix)) : null);
            if ($key !== null) {
                $out[$key][] = $r->c;
            }
        }

        return $out;
    }

    private function isIntegerColumn(string $source, string $table, string $column): bool
    {
        $db = self::database($source);
        $type = (string) DB::scalar('SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$db, $table, $column]);

        return in_array(strtolower($type), ['int', 'bigint', 'mediumint', 'smallint', 'tinyint'], true)
            && ! (bool) DB::scalar("SELECT COUNT(*) FROM (SELECT `{$column}` FROM `{$db}`.`{$table}` GROUP BY `{$column}` HAVING COUNT(*) > 1) d")
            && (int) DB::scalar("SELECT COUNT(*) FROM `{$db}`.`{$table}` WHERE `{$column}` IS NULL OR `{$column}` < 0") === 0;
    }
}
