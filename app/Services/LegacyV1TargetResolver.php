<?php

namespace App\Services;

use App\Models\Cabang;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * Target V2 migrasi V1 diambil dari V1 sendiri (keputusan owner: "cabang dan gudang sesuaikan sama V1"):
 *  - setiap toko V1 (tabel stores, bisa beberapa per database) yang dipakai data → cabang V2 sendiri: kode = store_code, atau nama sama
 *    bila tidak ada toko V1 lain bernama sama; bila tidak ada dibuat. Toko yang tidak dipakai data tidak dibuat;
 *  - tempat toko (place_type store #N) → gudang V2 di cabang toko N dengan kode/nama toko, atau dibuat;
 *  - setiap gudang V1 yang memegang stok atau dirujuk dokumen → gudang V2 sendiri di cabang toko pemiliknya (warehouses.store_id,
 *    LEGACY_V1_GUDANG_TOKO, toko satu-satunya, atau toko tunggal yang dihubungkan data);
 *  - kode toko sama di dua database = cabang yang sama hanya bila namanya juga sama.
 * LEGACY_V1_*_CABANG_ID / _GUDANG_ID di .env hanya berlaku untuk sumber yang memakai satu toko. Tanpa apply() tidak ada yang ditulis.
 */
class LegacyV1TargetResolver
{
    /** Kolom tempat (tipe, id) per tabel V1 yang menyimpan stok atau dirujuk dokumen. */
    private const DOCUMENT_PLACES = [
        ['stock_adjustment', 'place_type', 'place_id'],
        ['stock_opname', 'place_type', 'place_id'],
        ['stock_modification', 'place_type', 'place_id'],
        ['stockflows', 'location', 'location_id'],
        ['purchases', 'location', 'location_id'],
        ['mutations', 'origin_place', 'origin_id'],
        ['mutations', 'dest_place', 'dest_id'],
        ['requests', 'request_place', 'request_place_id'],
        ['requests', 'dest_place', 'dest_place_id'],
        ['sales_inventory', 'location_type', 'location_id'],
        ['sales_delivery_info', 'location_type', 'location_id'],
        ['delivery_letters', 'origin_place', 'origin_id'],
        ['delivery_letters', 'dest_place', 'dest_id'],
    ];

    private array $plans = [];

    private array $columns = [];

    private array $references = [];

    private ?array $allStores = null;

    /** Tabel V1 dengan kolom store_id yang menunjuk toko pemilik dokumen/master (from_store_id pelanggan/pemasok TIDAK: itu toko yang diwakili). */
    private const STORE_REFERENCES = ['sales', 'purchases', 'quotations', 'cashflows', 'products'];

    public static function placeKey(mixed $type, mixed $id): string
    {
        return strtolower(trim((string) $type)) . '#' . (int) $id;
    }

    /**
     * Tempat V1 yang memegang stok (qty / booking tidak 0). Baris stok ber-qty 0 saja tidak menjadikan tempat itu tempat stok.
     *
     * @return list<array{type: string, id: int}>
     */
    public function stockPlaces(string $source): array
    {
        $rows = DB::select(
            'SELECT place_type, place_id FROM ' . LegacyV1MigrationService::table($source, 'inventories')
            . ' WHERE qty <> 0 OR qty_booking_mutation <> 0 OR qty_booking_sale <> 0 GROUP BY place_type, place_id ORDER BY 1, 2'
        );
        $places = [];
        foreach ($rows as $r) {
            $places[self::placeKey($r->place_type, $r->place_id)] = ['type' => strtolower(trim((string) $r->place_type)), 'id' => (int) $r->place_id];
        }

        return array_values($places);
    }

    /**
     * Toko V1 yang dipakai data sumber ini + toko pemilik setiap gudang V1. Tidak membaca V2.
     *
     * @return array{stores: array<int, array>, used: array<int, true>, warehouse_store: array<int, int>, errors: list<array{0: string, 1: string}>, warnings: list<string>, places: array<string, array{type: string, id: int}>, stock: array<string, true>}
     */
    public function references(string $source): array
    {
        if (isset($this->references[$source])) {
            return $this->references[$source];
        }
        $prefix = LegacyV1MigrationService::prefix($source);
        $columns = $this->columnsOf($source);
        $out = ['stores' => [], 'used' => [], 'warehouse_store' => [], 'main_store' => null, 'errors' => [], 'warnings' => [], 'notes' => [], 'places' => [], 'stock' => []];
        foreach (DB::select('SELECT * FROM ' . LegacyV1MigrationService::table($source, 'stores') . ' ORDER BY id') as $row) {
            $out['stores'][(int) $row->id] = (array) $row;
        }

        foreach ($this->stockPlaces($source) as $p) {
            $out['places'][$k = self::placeKey($p['type'], $p['id'])] = $p;
            $out['stock'][$k] = true;
        }
        foreach ($this->documentPlaces($source) as $p) {
            $out['places'][self::placeKey($p['type'], $p['id'])] ??= $p;
        }
        ksort($out['places']);

        // 1. Toko yang dirujuk langsung: tempat toko (stok tidak 0 / dokumen) + kolom store_id dokumen/master. Bobot = jumlah baris (toko utama).
        $weight = [];
        $activeStores = [];
        foreach ($out['places'] as $key => $p) {
            if ($p['type'] === 'store') {
                $out['used'][$p['id']] = true;
                if (isset($out['stock'][$key])) {
                    $activeStores[$p['id']] = true;
                }
            }
        }
        foreach (DB::select('SELECT place_id AS s, COUNT(*) AS n FROM ' . LegacyV1MigrationService::table($source, 'inventories')
            . " WHERE LOWER(TRIM(place_type)) = 'store' AND (qty <> 0 OR qty_booking_mutation <> 0 OR qty_booking_sale <> 0) GROUP BY place_id") as $r) {
            $weight[(int) $r->s] = ($weight[(int) $r->s] ?? 0) + (int) $r->n;
            $activeStores[(int) $r->s] = true;
        }
        foreach (self::STORE_REFERENCES as $suffix) {
            if (in_array('store_id', $columns["{$prefix}_{$suffix}"] ?? [], true)) {
                foreach (DB::select('SELECT store_id AS s, COUNT(*) AS n FROM ' . LegacyV1MigrationService::table($source, $suffix) . ' WHERE store_id > 0 GROUP BY store_id') as $r) {
                    $out['used'][(int) $r->s] = true;
                    $activeStores[(int) $r->s] = true;
                    $weight[(int) $r->s] = ($weight[(int) $r->s] ?? 0) + (int) $r->n;
                }
            }
        }
        foreach (self::DOCUMENT_PLACES as [$suffix, $typeColumn, $idColumn]) {
            if (! array_diff([$typeColumn, $idColumn], $columns["{$prefix}_{$suffix}"] ?? [])) {
                foreach (DB::select("SELECT {$idColumn} AS s, COUNT(*) AS n FROM " . LegacyV1MigrationService::table($source, $suffix)
                    . " WHERE LOWER(TRIM({$typeColumn})) = 'store' GROUP BY {$idColumn}") as $r) {
                    $weight[(int) $r->s] = ($weight[(int) $r->s] ?? 0) + (int) $r->n;
                }
            }
        }
        $minOnly = (int) DB::scalar('SELECT COUNT(*) FROM ' . LegacyV1MigrationService::table($source, 'product_stocks') . ' m WHERE m.min_qty <> 0 AND NOT EXISTS (SELECT 1 FROM '
            . LegacyV1MigrationService::table($source, 'inventories') . ' i WHERE i.place_type = m.place_type AND i.place_id = m.place_id AND (i.qty <> 0 OR i.qty_booking_mutation <> 0 OR i.qty_booking_sale <> 0))');
        if ($minOnly) {
            $out['warnings'][] = "{$minOnly} baris stok minimum V1 {$source} ada di tempat yang tidak memegang stok sama sekali: tidak dimigrasi (isi ulang stok minimum di V2 bila masih dipakai).";
        }

        // Toko utama = toko yang dipakai dengan baris stok + dokumen terbanyak (id terkecil bila sama): pemilik bawaan gudang V1 tanpa store_id.
        $candidates = array_intersect_key($weight, $out['used']);
        uksort($candidates, fn ($a, $b) => [$candidates[$b], $a] <=> [$candidates[$a], $b]);
        $main = array_key_first($candidates) ?? (count($out['stores']) === 1 ? array_key_first($out['stores']) : null);
        $out['main_store'] = $main;

        // 2. Toko pemilik gudang V1: LEGACY_V1_GUDANG_TOKO, kolom warehouses.store_id, lalu toko utama sumber ini.
        $warehouses = [];
        foreach (DB::select('SELECT * FROM ' . LegacyV1MigrationService::table($source, 'warehouses')) as $w) {
            $wArr = (array) $w;
            $wId = (int) $w->id;
            $warehouses[$wId] = $wArr;
            $wStoreId = (int) ($wArr['store_id'] ?? 0);
            if ($wStoreId > 0 && isset($out['stores'][$wStoreId]) && $this->active($wArr['status'] ?? 'Aktif')) {
                $out['places'][self::placeKey('warehouse', $wId)] ??= ['type' => 'warehouse', 'id' => $wId];
                $activeStores[$wStoreId] = true;
            }
        }
        ksort($out['places']);
        try {
            $overrides = $this->warehouseStoreOverrides()[$source] ?? [];
        } catch (\InvalidArgumentException $e) {
            [$text, $fix] = explode(' Solusi: ', $e->getMessage(), 2);
            $out['errors'][] = [$text, $fix];
            $overrides = [];
        }
        $byMain = [];
        foreach ($out['places'] as $key => $p) {
            if ($p['type'] !== 'warehouse') {
                continue;
            }
            $w = $warehouses[$p['id']] ?? null;
            $storeId = $overrides[$key] ?? null;
            $storeId ??= $w && (int) ($w['store_id'] ?? 0) > 0 ? (int) $w['store_id'] : null;
            if ($storeId === null && $main !== null) {
                $storeId = $main;
                $byMain[] = $key;
            }
            if ($storeId === null) {
                $out['errors'][] = ["Gudang V1 {$source} {$key}" . ($w ? " ({$this->text($w['warehouse_name'])})" : '') . ' tidak bisa dipastikan milik toko mana: tabel gudang tidak punya store_id dan sumber ini tidak punya toko yang dipakai data.',
                    "Isi LEGACY_V1_GUDANG_TOKO di .env, mis. LEGACY_V1_GUDANG_TOKO=\"{$source}:{$key}=store#<id toko>\" (pisahkan beberapa dengan koma), lalu php artisan config:clear."];

                continue;
            }
            $out['warehouse_store'][$p['id']] = $storeId;
            $out['used'][$storeId] = true;
            $activeStores[$storeId] = true;
        }
        if ($byMain) {
            $store = $out['stores'][$main] ?? [];
            $out['notes'][] = 'Gudang V1 tanpa toko pemilik (' . implode(', ', $byMain) . ") → toko utama {$source} store#{$main} " . $this->text($store['store_code'] ?? null)
                . ' (' . $this->text($store['store_name'] ?? null) . ', baris stok + dokumen terbanyak: ' . ($weight[$main] ?? 0) . '). Ubah dengan LEGACY_V1_GUDANG_TOKO bila salah.';
        }

        // Satu toko tanpa data sama sekali tetap dipetakan (database V1 kosong pun punya target).
        if (! $out['used'] && count($out['stores']) === 1) {
            $out['used'][array_key_first($out['stores'])] = true;
        }
        ksort($out['used']);
        foreach (array_keys($out['used']) as $storeId) {
            if (! isset($out['stores'][$storeId])) {
                if (! isset($activeStores[$storeId])) {
                    $out['warnings'][] = "Dokumen historis V1 {$source} merujuk toko #{$storeId} yang tidak ada di {$prefix}_stores (kemungkinan dari cabang lain sebelum pemisahan DB): dokumen tersebut dilewati atau memakai gudang toko aktif.";
                } else {
                    $out['errors'][] = ["Data V1 {$source} merujuk toko #{$storeId} yang tidak ada di tabel {$prefix}_stores.",
                        'Periksa dump V1 (tabel stores harus lengkap) atau minta developer memetakan toko ini.'];
                }
                unset($out['used'][$storeId]);
            }
        }

        return $this->references[$source] = $out;
    }

    /**
     * Rencana target satu sumber. Tidak menulis apa pun.
     *
     * @return array{source: string, label: string, default_store: ?int, stores: array<int, array>, unused: list<array>, places: array<string, array>, errors: list<array{0: string, 1: string}>, warnings: list<string>}
     */
    public function plan(string $source, bool $fresh = false): array
    {
        if (! $fresh && isset($this->plans[$source])) {
            return $this->plans[$source];
        }
        if ($fresh) {
            $this->references = [];
            $this->allStores = null;
        }

        $config = config('legacy.v1.sources.' . $source, []);
        $refs = $this->references($source);
        $plan = ['source' => $source, 'label' => $config['label'] ?? $source, 'default_store' => null, 'main_store' => $refs['main_store'], 'stores' => [], 'unused' => [], 'places' => [],
            'errors' => $refs['errors'], 'warnings' => $refs['warnings'], 'notes' => $refs['notes']];
        $error = function (string $text, string $fix) use (&$plan): void {
            $plan['errors'][] = [$text, $fix];
        };
        if (! $refs['stores']) {
            $error('Tabel ' . LegacyV1MigrationService::prefix($source) . "_stores di `{$source}` kosong.", 'Pastikan dump yang dimuat adalah database V1 yang lengkap.');

            return $this->plans[$source] = $plan;
        }
        $plan['default_store'] = count($refs['used']) === 1 ? array_key_first($refs['used']) : null;

        // 1. Cabang per toko yang dipakai
        $overrideCabang = (int) ($config['cabang_id'] ?? 0) ?: null;
        $overrideGudang = (int) ($config['warehouse_id'] ?? 0) ?: null;
        $gudang = $overrideGudang ? Warehouse::withoutGlobalScopes()->find($overrideGudang) : null;
        if (($overrideCabang || $overrideGudang) && ! $plan['default_store']) {
            $error("LEGACY_V1_*_CABANG_ID / _GUDANG_ID untuk {$plan['label']} hanya berlaku bila sumber ini memakai satu toko, sedangkan datanya memakai " . count($refs['used']) . ' toko.',
                'Kosongkan variabel itu agar setiap toko V1 dipetakan ke cabang sesuai kode/namanya, lalu php artisan config:clear.');
            $overrideCabang = $overrideGudang = null;
            $gudang = null;
        }
        if ($overrideGudang && ! $gudang) {
            $error("Gudang V2 id {$overrideGudang} (LEGACY_V1_*_GUDANG_ID untuk {$plan['label']}) tidak ada.",
                'Kosongkan LEGACY_V1_*_GUDANG_ID agar gudang diambil dari V1, atau isi id gudang yang ada, lalu php artisan config:clear.');
        }
        $overrideCabang ??= $gudang?->cabang_id ? (int) $gudang->cabang_id : null;

        $allStores = $this->allStores();
        foreach ($refs['stores'] as $storeId => $store) {
            $label = "toko #{$storeId} {$this->text($store['store_code'])} ({$this->text($store['store_name'])})";
            if (! isset($refs['used'][$storeId])) {
                $plan['unused'][] = ['id' => $storeId, 'kode' => $this->text($store['store_code']), 'nama' => $this->text($store['store_name'])];

                continue;
            }
            // Kode toko sama di database V1 mana pun = toko yang sama hanya bila namanya juga sama.
            foreach ($allStores as $other) {
                if (($other['source'] !== $source || $other['id'] !== $storeId) && $other['used'] && $this->same($other['code'], $this->text($store['store_code']))
                    && ! $this->same($other['name'], $this->text($store['store_name']))) {
                    $error("Kode toko V1 {$this->text($store['store_code'])} dipakai dua toko berbeda: {$source} {$label} dan {$other['source']} toko #{$other['id']} ({$other['name']}).",
                        'Samakan nama kedua toko di V1 bila memang toko yang sama, atau ubah salah satu kode tokonya di V1, lalu muat ulang dump.');
                }
            }
            $cabang = null;
            if ($overrideCabang) {
                $c = Cabang::withoutGlobalScopes()->find($overrideCabang);
                $c ? $cabang = ['id' => (int) $c->id, 'kode' => $c->kode, 'nama' => $c->nama, 'status' => 'dari .env', 'payload' => null]
                    : $error("Cabang V2 id {$overrideCabang} (LEGACY_V1_*_CABANG_ID untuk {$plan['label']}) tidak ada.",
                        'Kosongkan LEGACY_V1_*_CABANG_ID agar cabang diambil dari V1, atau isi id cabang yang ada, lalu php artisan config:clear.');
            } else {
                $exclude = array_values(array_filter(array_column(array_filter($allStores, fn ($o) => ! $this->same($o['code'], $this->text($store['store_code']))), 'code')));
                $cabang = $this->matchCabang($this->cabangPayload($source, $store, $plan), $plan, $exclude, $label);
            }
            $plan['stores'][$storeId] = ['id' => $storeId, 'kode' => $this->text($store['store_code']), 'nama' => $this->text($store['store_name']), 'cabang' => $cabang];
        }
        if ($gudang && $plan['default_store'] && ($plan['stores'][$plan['default_store']]['cabang']['id'] ?? null) !== (int) $gudang->cabang_id) {
            $error("Gudang {$gudang->name} (id {$gudang->id}) bukan milik cabang target {$plan['label']}.",
                'Samakan LEGACY_V1_*_GUDANG_ID dengan gudang milik cabang target di .env (atau kosongkan keduanya), lalu php artisan config:clear.');
        }

        // 2. Tempat V1: tempat toko setiap toko yang dipakai + gudang V1 yang memegang stok / dirujuk dokumen
        $places = $refs['places'];
        foreach (array_keys($plan['stores']) as $storeId) {
            $places[self::placeKey('store', $storeId)] ??= ['type' => 'store', 'id' => $storeId];
        }
        ksort($places);
        $v1Warehouses = [];
        foreach (DB::select('SELECT * FROM ' . LegacyV1MigrationService::table($source, 'warehouses')) as $w) {
            $v1Warehouses[(int) $w->id] = (array) $w;
        }
        // Kode semua toko & tempat V1: gudang V2 berkode tempat V1 lain tidak dicocokkan lewat nama (toko & gudang V1 bisa bernama sama).
        $placeCodes = array_column($allStores, 'code');
        foreach ($places as $p) {
            $placeCodes[] = $p['type'] === 'warehouse' ? $this->text($v1Warehouses[$p['id']]['warehouse_code'] ?? null) : null;
        }
        $placeCodes = array_values(array_unique(array_filter($placeCodes)));

        foreach ($places as $key => $p) {
            $hasStock = isset($refs['stock'][$key]);
            if ($p['type'] === 'store') {
                $storeId = $p['id'];
                $s = $refs['stores'][$storeId] ?? null;
                $v1 = $s ? ['kode' => $s['store_code'], 'name' => $s['store_name'], 'location' => $s['store_address'], 'telepon' => $s['store_phone'],
                    'status' => $s['status'], 'warna_background' => $s['bg_color'] ?? null, 'tipe' => null] : null;
            } elseif ($p['type'] === 'warehouse') {
                $storeId = $refs['warehouse_store'][$p['id']] ?? null;
                $w = $v1Warehouses[$p['id']] ?? null;
                if (! $w) {
                    $hasStock
                        ? $error("Stok V1 {$source} ada di gudang #{$p['id']} yang tidak ada di tabel warehouses.", 'Periksa data V1 (inventories/product_stocks) atau minta developer memetakan tempat ini.')
                        : $plan['warnings'][] = "Dokumen V1 {$source} merujuk gudang #{$p['id']} yang tidak ada di tabel warehouses: dokumen itu memakai gudang toko atau dilewati (lihat log tiap langkah).";

                    continue;
                }
                $v1 = ['kode' => $w['warehouse_code'], 'name' => $w['warehouse_name'], 'location' => $w['warehouse_address'], 'telepon' => $w['warehouse_phone'],
                    'status' => $w['status'], 'warna_background' => $w['bg_color'] ?? null, 'tipe' => $w['warehouse_type']];
            } else {
                if ($hasStock) {
                    $error("Stok V1 {$source} ada di tempat bertipe '{$p['type']}' #{$p['id']} yang tidak dikenal (hanya store / warehouse).",
                        'Minta developer menambah pemetaan tipe tempat ini sebelum migrasi.');
                }

                continue;
            }
            $cabang = $plan['stores'][$storeId]['cabang'] ?? null;
            if (! $v1 || ! $cabang) {
                continue; // toko tidak ada / cabangnya gagal dipetakan: errornya sudah dicatat
            }

            $override = $gudang && $key === self::placeKey('store', $plan['default_store']);
            $plan['places'][$key] = $p + ['stock' => $hasStock, 'is_store' => $p['type'] === 'store', 'store_id' => $storeId, 'cabang_id' => $cabang['id'], 'cabang_kode' => $cabang['kode']]
                + ($override
                    ? ['warehouse_id' => (int) $gudang->id, 'kode' => $gudang->kode, 'name' => $gudang->name, 'status' => 'dari .env', 'payload' => null]
                    : $this->matchWarehouse($v1, $plan, $key, $cabang['id'], (string) $cabang['kode'], $placeCodes));
        }

        return $this->plans[$source] = $plan;
    }

    /**
     * Buat cabang/gudang yang belum ada (hanya dipanggil dengan --execute, setelah preflight bersih). Aman diulang: yang sudah ada dipakai.
     *
     * @return list<string> catatan yang dibuat
     */
    public function apply(string $source): array
    {
        $plan = $this->plan($source, true);
        if ($plan['errors']) {
            throw new \RuntimeException($plan['errors'][0][0] . ' Solusi: ' . $plan['errors'][0][1]);
        }
        $created = [];
        DB::transaction(function () use ($source, $plan, &$created): void {
            foreach ($plan['stores'] as $store) {
                $payload = $store['cabang']['payload'];
                if ($store['cabang']['id'] || Cabang::withoutGlobalScopes()->where('kode', $payload['kode'])->exists()) {
                    continue; // toko berkode & bernama sama (di sumber ini atau lain) = satu cabang
                }
                $cabang = Cabang::create($payload);
                $created[] = "Cabang dibuat: {$cabang->nama} ({$cabang->kode}, id {$cabang->id}) untuk toko V1 #{$store['id']}";
            }
            foreach ($this->plan($source, true)['places'] as $place) {
                if ($place['warehouse_id']) {
                    continue;
                }
                if (! $place['payload'] || ! $place['cabang_id']) {
                    throw new \RuntimeException("Gudang V2 untuk {$source} {$place['type']}#{$place['id']} tidak bisa dibuat. Solusi: jalankan pengecekan (tanpa --execute) dan perbaiki [GAGAL]-nya.");
                }
                $payload = $place['payload'];
                // Gudang baru sumber/toko lain yang baru dibuat di transaksi ini memakai kode yang sama di cabang lain.
                if (Warehouse::withoutGlobalScopes()->where('kode', $payload['kode'])->where('cabang_id', '<>', $place['cabang_id'])->exists()) {
                    $payload['kode'] = "{$place['cabang_kode']}-{$payload['kode']}";
                    if (Warehouse::withoutGlobalScopes()->where('kode', $payload['kode'])->exists()) {
                        throw new \RuntimeException("Kode gudang {$payload['kode']} untuk {$source} {$place['type']}#{$place['id']} sudah dipakai. Solusi: bedakan kode gudang di V1 atau Master Gudang, lalu jalankan lagi.");
                    }
                    $created[] = "Kode gudang {$place['payload']['kode']} sudah dipakai cabang lain → {$payload['kode']}";
                }
                $warehouse = Warehouse::create($payload + ['cabang_id' => $place['cabang_id']]);
                $created[] = "Gudang dibuat: {$warehouse->name} ({$warehouse->kode}, id {$warehouse->id}) untuk {$place['type']} V1 #{$place['id']}";
            }
            $this->assertDistinctWarehouses($source);
        });

        return $created;
    }

    /**
     * Penjaga terakhir (di dalam transaksi pembuatan): dua tempat V1 dalam satu sumber tidak boleh ke gudang V2 yang sama, dan dua tempat
     * yang memegang stok (antar sumber) juga tidak (stok tempat kedua akan menimpa yang pertama).
     */
    private function assertDistinctWarehouses(string $source): void
    {
        foreach ($this->duplicateDestinations([$source]) as $text) {
            throw new \RuntimeException($text . ' Solusi: bedakan kode/nama gudang di V1 atau V2, lalu jalankan lagi.');
        }
    }

    /**
     * @param  list<string>  $sources
     * @return list<string>
     */
    public function duplicateDestinations(array $sources): array
    {
        $within = [];
        $stock = [];
        foreach (array_unique($sources) as $name) {
            if (! DB::scalar('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [LegacyV1MigrationService::database($name)])) {
                continue;
            }
            foreach ($this->plan($name, true)['places'] as $key => $place) {
                $dest = $place['warehouse_id'] ?: 'baru:' . mb_strtoupper((string) $place['cabang_kode']) . '|' . mb_strtoupper((string) $place['kode']);
                $within[$name][$dest][] = "{$name} {$key}";
                if ($place['stock']) {
                    $stock[$dest][] = "{$name} {$key}";
                }
            }
        }
        $out = [];
        foreach ([...array_values($within), $stock] as $groups) {
            foreach ($groups as $places) {
                if (count($places) > 1) {
                    $out[] = 'Tempat V1 ' . implode(', ', $places) . ' diarahkan ke gudang V2 yang sama.';
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Gudang baru (belum ada di V2) berkode sama di cabang berbeda, antar semua sumber: yang dibuat belakangan diberi kode <kode cabang>-<kode>.
     *
     * @param  list<string>  $sources
     * @return list<string>
     */
    public function newCodeCollisions(array $sources): array
    {
        $byKode = [];
        foreach (array_unique($sources) as $name) {
            foreach ($this->plan($name)['places'] as $key => $place) {
                if (! $place['warehouse_id'] && $place['kode'] !== null) {
                    $byKode[mb_strtoupper($place['kode'])][mb_strtoupper((string) $place['cabang_kode'])][] = "{$name} {$key}";
                }
            }
        }
        $out = [];
        foreach ($byKode as $kode => $cabangs) {
            if (count($cabangs) > 1) {
                $out[] = "Kode gudang V1 {$kode} dipakai tempat V1 di beberapa cabang (" . implode('; ', array_map(fn ($c, $places) => "cabang {$c}: " . implode(', ', $places), array_keys($cabangs), $cabangs))
                    . "): gudang yang dibuat belakangan diberi kode <kode cabang>-{$kode} (kode gudang V2 harus unik).";
            }
        }

        return $out;
    }

    /** @return array{label: string, cabang_id: ?int, warehouse_id: ?int} target toko satu-satunya sumber ini (null bila sumber memakai beberapa toko) */
    public function target(string $source): array
    {
        $plan = $this->plan($source);

        return ['label' => $plan['label']] + ($plan['default_store'] ? $this->storeTarget($source, $plan['default_store']) : ['cabang_id' => null, 'warehouse_id' => null]);
    }

    /** @return array{cabang_id: ?int, warehouse_id: ?int} cabang toko V1 + gudang tempat tokonya */
    public function storeTarget(string $source, int $storeId): array
    {
        $plan = $this->plan($source);

        return ['cabang_id' => $plan['stores'][$storeId]['cabang']['id'] ?? null,
            'warehouse_id' => $plan['places'][self::placeKey('store', $storeId)]['warehouse_id'] ?? null];
    }

    /**
     * Cabang & gudang dokumen V1 dari isinya: store_id (sales, purchases dtm, quotations), lalu tempat (purchases.location, requests.request_place,
     * stock_adjustment.place_type), lalu toko utama sumber ini (dokumen tanpa toko/tempat, mis. quotation knr). Null = toko/tempatnya tidak terpetakan.
     *
     * @return array{cabang_id: int, warehouse_id: ?int, store_id: int}|null
     */
    public function documentTarget(string $source, array $payload): ?array
    {
        $plan = $this->plan($source);
        $place = null;
        foreach ([['location', 'location_id'], ['request_place', 'request_place_id'], ['place_type', 'place_id']] as [$type, $id]) {
            if (! empty($payload[$type])) {
                $place = $plan['places'][self::placeKey($payload[$type], $payload[$id] ?? 0)] ?? null;
                break;
            }
        }
        $storeId = (int) ($payload['store_id'] ?? 0) ?: ($place['store_id'] ?? $plan['default_store'] ?? $plan['main_store']);
        $cabangId = $storeId ? ($plan['stores'][$storeId]['cabang']['id'] ?? null) : null;
        if (! $cabangId) {
            return null;
        }
        $warehouseId = $place && $place['cabang_id'] === $cabangId ? $place['warehouse_id'] : null;

        return ['cabang_id' => $cabangId, 'warehouse_id' => $warehouseId ?: $this->storeTarget($source, $storeId)['warehouse_id'], 'store_id' => $storeId];
    }

    /** @return array<int, ?int> id toko V1 yang dipakai → id cabang V2 (null bila belum dibuat) */
    public function storeCabangs(string $source): array
    {
        return array_map(fn ($store) => $store['cabang']['id'] ?? null, $this->plan($source)['stores']);
    }

    /** @return array<int, string> id toko V1 yang dipakai → kode cabang V2 (identitas cabang juga sebelum dibuat) */
    public function storeCabangKeys(string $source): array
    {
        return array_map(fn ($store) => mb_strtoupper((string) ($store['cabang']['kode'] ?? '')), $this->plan($source)['stores']);
    }

    /**
     * Peta tempat V1 → gudang V2 yang sudah ada. $storeWarehouseId (opsi command) menimpa gudang tempat toko satu-satunya.
     *
     * @return array<string, int> placeKey → warehouse id
     */
    public function placeWarehouses(string $source, ?int $storeWarehouseId = null): array
    {
        $plan = $this->plan($source);
        $map = [];
        foreach ($plan['places'] as $key => $place) {
            if ($place['warehouse_id']) {
                $map[$key] = (int) $place['warehouse_id'];
            }
        }
        if ($storeWarehouseId && $plan['default_store']) {
            $map[self::placeKey('store', $plan['default_store'])] = $storeWarehouseId;
        }

        return $map;
    }

    private function cabangPayload(string $source, array $store, array &$plan): array
    {
        $payload = [
            'kode' => $this->text($store['store_code']),
            'nama' => $this->text($store['store_name']),
            'alamat' => $this->text($store['store_address']) ?? '',
            'telepon' => $this->phone($store['store_phone'], "telepon toko V1 {$source}", $plan),
            'status' => $this->active($store['status']),
            'kenaikan_harga' => (float) ($store['price_increment_percent'] ?? 0),
            'warna_background' => $this->text($store['bg_color'] ?? null),
        ];
        // Kolom toko V1 cabang (dtm) yang punya padanan langsung di Master Cabang V2.
        $map = ['kode_invoice_pajak' => 'tax_invoice_code', 'kode_invoice_non_pajak' => 'nontax_invoice_code', 'kode_invoice_pajak_walkin' => 'tax_walkin_invoice_code',
            'nama_kwitansi' => 'kwitansi_name', 'label_invoice_pajak' => 'tax_invoice_label', 'label_invoice_non_pajak' => 'nontax_invoice_label'];
        foreach ($map as $v2 => $v1) {
            if (array_key_exists($v1, $store)) {
                $payload[$v2] = $this->text($store[$v1]);
            }
        }
        if (array_key_exists('is_can_view_other_store', $store)) {
            $payload['lihat_stok_cabang_lain'] = (bool) $store['is_can_view_other_store'];
        }
        if (in_array($store['tax_sale_type'] ?? null, ['Semua', 'Pajak', 'Non Pajak'], true)) {
            $payload['tipe_penjualan'] = $store['tax_sale_type'];
        }

        return $payload;
    }

    /** @param list<string> $exclude kode toko V1 lain: cabang V2 berkode itu milik toko lain, tidak dicocokkan lewat nama */
    private function matchCabang(array $payload, array &$plan, array $exclude, string $label): ?array
    {
        if ($payload['kode'] === null || $payload['nama'] === null) {
            $plan['errors'][] = ["Kode atau nama {$label} V1 {$plan['source']} kosong; cabang V2 tidak bisa dicocokkan/dibuat.",
                'Isi kode & nama toko di V1 lalu muat ulang dump (atau, bila sumber ini hanya memakai satu toko, isi LEGACY_V1_*_CABANG_ID di .env).'];

            return null;
        }
        $byKode = Cabang::withoutGlobalScopes()->where('kode', $payload['kode'])->first();
        if ($byKode) {
            return ['id' => (int) $byKode->id, 'kode' => $byKode->kode, 'nama' => $byKode->nama, 'status' => 'cocok kode', 'payload' => null];
        }
        // Nama hanya dipakai bila tidak ada toko V1 lain (kode berbeda) yang bernama sama: toko pusat & cabang V1 bisa bernama sama.
        $rivals = array_filter($this->allStores(), fn ($o) => $o['used'] && ! $this->same($o['code'], $payload['kode']) && $this->same($o['name'], $payload['nama']));
        $byName = $rivals ? collect() : Cabang::withoutGlobalScopes()->whereRaw('LOWER(TRIM(nama)) = ?', [mb_strtolower($payload['nama'])])
            ->whereNotIn('kode', $exclude)->get();
        if ($byName->count() > 1) {
            $plan['errors'][] = ["Ada {$byName->count()} cabang V2 bernama \"{$payload['nama']}\" (id " . $byName->pluck('id')->implode(', ') . "); tidak jelas mana target {$label} V1 {$plan['source']}.",
                "Samakan kode salah satu cabang itu dengan kode toko V1 ({$payload['kode']}) di Master Cabang."];

            return null;
        }
        if ($byName->count() === 1) {
            $c = $byName->first();

            return ['id' => (int) $c->id, 'kode' => $c->kode, 'nama' => $c->nama, 'status' => 'cocok nama', 'payload' => null];
        }
        if (Cabang::onlyTrashed()->where('kode', $payload['kode'])->exists()) {
            $plan['errors'][] = ["Cabang V2 berkode {$payload['kode']} ada tetapi sudah dihapus; cabang baru dengan kode itu tidak bisa dibuat.",
                'Pulihkan cabang itu di Master Cabang (atau ubah kodenya) lalu jalankan lagi.'];

            return null;
        }
        if (mb_strlen($payload['kode']) > 20) {
            $plan['errors'][] = ["Kode toko V1 {$payload['kode']} lebih dari 20 karakter (batas kode cabang V2).",
                "Buat cabangnya manual di Master Cabang dengan nama \"{$payload['nama']}\" (dicocokkan lewat nama), lalu jalankan lagi."];

            return null;
        }

        return ['id' => null, 'kode' => $payload['kode'], 'nama' => $payload['nama'], 'status' => 'dibuat', 'payload' => $payload];
    }

    private function matchWarehouse(array $v1, array &$plan, string $key, ?int $cabangId, string $cabangKode, array $placeCodes): array
    {
        $kode = $this->text($v1['kode']);
        $name = $this->text($v1['name']);
        $none = ['warehouse_id' => null, 'kode' => $kode, 'name' => $name, 'status' => 'tidak bisa', 'payload' => null];
        if ($kode === null && $name === null) {
            $plan['errors'][] = ["Tempat V1 {$plan['source']} {$key} tidak punya kode maupun nama; gudang V2 tidak bisa dicocokkan/dibuat.", 'Isi kode & nama gudang di V1 lalu muat ulang dump.'];

            return $none;
        }
        $query = fn () => Warehouse::withoutGlobalScopes()->where('is_transit', false);
        if ($cabangId) {
            $found = ($kode !== null ? $query()->where('cabang_id', $cabangId)->where('kode', $kode)->first() : null)
                ?? ($name !== null ? $query()->where('cabang_id', $cabangId)->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                    ->whereNotIn('kode', array_values(array_diff($placeCodes, [$kode])))->orderBy('id')->first() : null);
            if ($found) {
                return ['warehouse_id' => (int) $found->id, 'kode' => $found->kode, 'name' => $found->name,
                    'status' => $kode !== null && strcasecmp($found->kode, $kode) === 0 ? 'cocok kode' : 'cocok nama', 'payload' => null];
            }
        }
        if ($kode === null) {
            $plan['errors'][] = ["Gudang V1 {$plan['source']} {$key} ({$name}) tidak punya kode; gudang V2 baru tidak bisa dibuat tanpa kode.", 'Isi kode gudang di V1, atau buat gudangnya di Master Gudang cabang target dengan nama yang sama.'];

            return $none;
        }
        // Kode gudang V2 sudah dipakai gudang cabang lain: gudang baru memakai kode V1 berawalan kode toko/cabang (dilaporkan).
        $elsewhere = fn (string $k) => $query()->where('kode', $k)->when($cabangId, fn ($q) => $q->where('cabang_id', '<>', $cabangId))->first();
        if ($elsewhere($kode)) {
            $prefixed = mb_substr("{$cabangKode}-{$kode}", 0, 255);
            $found = $cabangId ? $query()->where('cabang_id', $cabangId)->where('kode', $prefixed)->first() : null;
            if ($found) {
                return ['warehouse_id' => (int) $found->id, 'kode' => $found->kode, 'name' => $found->name, 'status' => 'cocok kode berawalan toko', 'payload' => null];
            }
            if ($other = $elsewhere($prefixed)) {
                $plan['errors'][] = ["Kode gudang {$kode} dan {$prefixed} (tempat V1 {$plan['source']} {$key}) sudah dipakai gudang V2 {$other->name} (id {$other->id}) di cabang lain.",
                    'Ubah kode salah satu gudang di Master Gudang atau di V1, lalu jalankan lagi.'];

                return $none;
            }
            $plan['warnings'][] = "Kode gudang V1 {$kode} ({$plan['source']} {$key}) sudah dipakai gudang V2 di cabang lain: gudang baru diberi kode {$prefixed}.";
            $kode = $prefixed;
        }
        $tipe = ucfirst(strtolower(trim((string) $v1['tipe'])));

        return ['warehouse_id' => null, 'kode' => $kode, 'name' => $name ?? $kode, 'status' => 'dibuat', 'payload' => array_filter([
            'kode' => $kode,
            'name' => $name ?? $kode,
            'location' => $this->text($v1['location']) ?? '',
            'telepon' => $this->phone($v1['telepon'], "telepon {$key} V1 {$plan['source']}", $plan),
            'tipe' => in_array($tipe, ['Kecil', 'Besar'], true) ? $tipe : null,
            'status' => $this->active($v1['status']),
            'warna_background' => $this->text($v1['warna_background']),
        ], fn ($v) => $v !== null)];
    }

    /**
     * Toko V1 semua sumber yang dimuat di server ini.
     *
     * @return list<array{source: string, id: int, code: ?string, name: ?string, used: bool}>
     */
    private function allStores(): array
    {
        if ($this->allStores !== null) {
            return $this->allStores;
        }
        $out = [];
        foreach (LegacyV1MigrationService::sources() as $source => $meta) {
            if (! DB::scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$meta['database'], $meta['prefix'] . '_stores'])) {
                continue;
            }
            $refs = $this->references($source);
            foreach ($refs['stores'] as $id => $store) {
                $out[] = ['source' => $source, 'id' => $id, 'code' => $this->text($store['store_code']), 'name' => $this->text($store['store_name']), 'used' => isset($refs['used'][$id])];
            }
        }

        return $this->allStores = $out;
    }

    private function same(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }

    /** @return array<string, list<string>> tabel V1 → kolom */
    private function columnsOf(string $source): array
    {
        return $this->columns[$source] ??= collect(DB::select(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?', [LegacyV1MigrationService::database($source)]
        ))->groupBy('t')->map(fn ($rows) => $rows->pluck('c')->all())->all();
    }

    /**
     * LEGACY_V1_GUDANG_TOKO="inventory:warehouse#3=store#1,inventory_cab:warehouse#2=store#4": pemilik gudang V1 yang tidak tercatat di V1.
     *
     * @return array<string, array<string, int>> sumber → placeKey gudang → id toko
     */
    public function warehouseStoreOverrides(): array
    {
        $out = [];
        $allowedSources = LegacyV1MigrationService::sources();
        foreach (array_filter(array_map('trim', explode(',', (string) config('legacy.v1.warehouse_store', '')))) as $entry) {
            if (! preg_match('/^([a-z0-9_]+):warehouse#(\d+)=store#(\d+)$/i', $entry, $m) || ! isset($allowedSources[$m[1]])) {
                throw new \InvalidArgumentException("Isi LEGACY_V1_GUDANG_TOKO tidak dikenali: \"{$entry}\". Solusi: tulis sebagai <sumber>:warehouse#<id>=store#<id>, pisahkan dengan koma, lalu php artisan config:clear.");
            }
            $out[$m[1]][self::placeKey('warehouse', $m[2])] = (int) $m[3];
        }

        return $out;
    }

    /** @return list<array{type: string, id: int}> */
    private function documentPlaces(string $source): array
    {
        $columns = $this->columnsOf($source);
        $parts = [];
        foreach (self::DOCUMENT_PLACES as [$suffix, $typeColumn, $idColumn]) {
            $table = LegacyV1MigrationService::prefix($source) . '_' . $suffix;
            if (! array_diff([$typeColumn, $idColumn], $columns[$table] ?? [])) {
                $parts[] = "SELECT DISTINCT LOWER(TRIM({$typeColumn})) AS t, {$idColumn} AS i FROM " . LegacyV1MigrationService::table($source, $suffix)
                    . " WHERE LOWER(TRIM({$typeColumn})) IN ('store', 'warehouse')";
            }
        }
        if (! $parts) {
            return [];
        }

        return array_map(fn ($r) => ['type' => (string) $r->t, 'id' => (int) $r->i], DB::select(implode(' UNION ', $parts) . ' ORDER BY 1, 2'));
    }

    private function phone(mixed $value, string $label, array &$plan): ?string
    {
        $phone = $this->text($value);
        if ($phone !== null && mb_strlen($phone) > 20) {
            $plan['warnings'][] = "{$label} lebih dari 20 karakter (batas V2), dikosongkan saat dibuat: isi manual di Master Cabang/Gudang.";

            return null;
        }

        return $phone;
    }

    private function active(mixed $status): bool
    {
        return mb_strtolower(trim((string) $status)) === 'aktif';
    }

    /** Teks V1 disimpan ter-encode HTML (&amp; dll.). */
    private function text(mixed $value): ?string
    {
        $text = trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $text === '' ? null : $text;
    }
}
