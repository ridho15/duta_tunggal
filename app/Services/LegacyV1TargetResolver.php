<?php

namespace App\Services;

use App\Models\Cabang;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

/**
 * Target V2 migrasi V1 diambil dari V1 sendiri (keputusan owner: "cabang dan gudang sesuaikan sama V1"):
 *  - toko V1 (tabel stores, satu baris per database) → cabang V2 dengan kode = store_code, atau nama sama; bila tidak ada dibuat;
 *  - tempat stok toko itu (place_type store) → gudang V2 cabang tsb. dengan kode/nama toko, atau dibuat;
 *  - setiap gudang V1 (place_type warehouse) yang memegang stok atau dirujuk dokumen → gudang V2 sendiri di cabang yang sama.
 * LEGACY_V1_*_CABANG_ID / _GUDANG_ID di .env hanya menimpa target toko (tempat store). Tanpa apply() tidak ada yang ditulis.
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

    public static function placeKey(mixed $type, mixed $id): string
    {
        return strtolower(trim((string) $type)) . '#' . (int) $id;
    }

    /**
     * Tempat V1 yang memegang stok (qty / booking) atau minimum stok.
     *
     * @return list<array{type: string, id: int}>
     */
    public function stockPlaces(string $source): array
    {
        $rows = DB::select(
            'SELECT place_type, place_id FROM ' . LegacyV1MigrationService::table($source, 'inventories')
            . ' WHERE qty <> 0 OR qty_booking_mutation <> 0 OR qty_booking_sale <> 0 UNION SELECT place_type, place_id FROM '
            . LegacyV1MigrationService::table($source, 'product_stocks') . ' WHERE min_qty <> 0 ORDER BY 1, 2'
        );
        $places = [];
        foreach ($rows as $r) {
            $places[self::placeKey($r->place_type, $r->place_id)] = ['type' => strtolower(trim((string) $r->place_type)), 'id' => (int) $r->place_id];
        }

        return array_values($places);
    }

    /**
     * Rencana target satu sumber. Tidak menulis apa pun.
     *
     * @return array{source: string, label: string, store_key: ?string, cabang: array, places: array<string, array>, errors: list<array{0: string, 1: string}>, warnings: list<string>}
     */
    public function plan(string $source, bool $fresh = false): array
    {
        if (! $fresh && isset($this->plans[$source])) {
            return $this->plans[$source];
        }

        $config = config('legacy.v1.sources.' . $source, []);
        $plan = ['source' => $source, 'label' => $config['label'] ?? $source, 'store_key' => null, 'cabang' => null, 'places' => [], 'errors' => [], 'warnings' => []];
        $error = function (string $text, string $fix) use (&$plan): void {
            $plan['errors'][] = [$text, $fix];
        };

        $stores = DB::select('SELECT * FROM ' . LegacyV1MigrationService::table($source, 'stores') . ' ORDER BY id');
        if (count($stores) !== 1) {
            $error("Tabel " . LegacyV1MigrationService::PREFIX[$source] . "_stores di `{$source}` berisi " . count($stores) . ' toko; migrasi memetakan satu database V1 = satu toko = satu cabang V2.',
                'Pastikan dump yang dimuat adalah database V1 yang benar (satu toko). Bila memang lebih dari satu toko, minta developer menambah pemetaan toko → cabang.');

            return $this->plans[$source] = $plan;
        }
        $store = (array) $stores[0];
        $plan['store_key'] = self::placeKey('store', $store['id']);

        // 1. Cabang
        $overrideCabang = (int) ($config['cabang_id'] ?? 0) ?: null;
        $overrideGudang = (int) ($config['warehouse_id'] ?? 0) ?: null;
        $gudang = $overrideGudang ? Warehouse::withoutGlobalScopes()->find($overrideGudang) : null;
        if ($overrideGudang && ! $gudang) {
            $error("Gudang V2 id {$overrideGudang} (LEGACY_V1_*_GUDANG_ID untuk {$plan['label']}) tidak ada.",
                'Kosongkan LEGACY_V1_*_GUDANG_ID agar gudang diambil dari V1, atau isi id gudang yang ada, lalu php artisan config:clear.');
        }
        $overrideCabang ??= $gudang?->cabang_id ? (int) $gudang->cabang_id : null;
        $cabangPayload = $this->cabangPayload($source, $store, $plan);
        if ($overrideCabang) {
            $cabang = Cabang::withoutGlobalScopes()->find($overrideCabang);
            if (! $cabang) {
                $error("Cabang V2 id {$overrideCabang} (LEGACY_V1_*_CABANG_ID untuk {$plan['label']}) tidak ada.",
                    'Kosongkan LEGACY_V1_*_CABANG_ID agar cabang diambil dari V1, atau isi id cabang yang ada, lalu php artisan config:clear.');

                return $this->plans[$source] = $plan;
            }
            $plan['cabang'] = ['id' => (int) $cabang->id, 'kode' => $cabang->kode, 'nama' => $cabang->nama, 'status' => 'dari .env', 'payload' => null];
        } else {
            $plan['cabang'] = $this->matchCabang($cabangPayload, $plan);
        }
        if (! $plan['cabang']) {
            return $this->plans[$source] = $plan;
        }
        if ($gudang && $plan['cabang']['id'] && (int) $gudang->cabang_id !== $plan['cabang']['id']) {
            $error("Gudang {$gudang->name} (id {$gudang->id}) bukan milik cabang {$plan['cabang']['nama']}.",
                'Samakan LEGACY_V1_*_GUDANG_ID dengan gudang milik cabang target di .env (atau kosongkan keduanya), lalu php artisan config:clear.');
        }

        // 2. Tempat V1: toko (selalu) + gudang V1 yang memegang stok / dirujuk dokumen
        $stockKeys = array_flip(array_map(fn ($p) => self::placeKey($p['type'], $p['id']), $this->stockPlaces($source)));
        $places = [$plan['store_key'] => ['type' => 'store', 'id' => (int) $store['id']]];
        foreach ($this->stockPlaces($source) as $p) {
            $places[self::placeKey($p['type'], $p['id'])] = $p;
        }
        foreach ($this->documentPlaces($source) as $p) {
            $places[self::placeKey($p['type'], $p['id'])] ??= $p;
        }
        ksort($places);

        $v1Warehouses = [];
        foreach (DB::select('SELECT * FROM ' . LegacyV1MigrationService::table($source, 'warehouses')) as $w) {
            $v1Warehouses[(int) $w->id] = (array) $w;
        }
        // Kode semua tempat V1 sumber ini: gudang V2 berkode tempat V1 lain tidak dicocokkan lewat nama (toko & gudang V1 bisa bernama sama).
        $placeCodes = [$this->text($store['store_code'])];
        foreach ($places as $p) {
            $placeCodes[] = $p['type'] === 'warehouse' ? $this->text($v1Warehouses[$p['id']]['warehouse_code'] ?? null) : null;
        }
        $placeCodes = array_values(array_filter($placeCodes));

        foreach ($places as $key => $p) {
            $hasStock = isset($stockKeys[$key]);
            $v1 = null;
            if ($p['type'] === 'store') {
                if ($key !== $plan['store_key']) {
                    $hasStock
                        ? $error("Stok V1 {$source} ada di toko #{$p['id']} yang tidak ada di tabel stores.", 'Periksa data V1 (inventories/product_stocks) atau minta developer memetakan tempat ini.')
                        : $plan['warnings'][] = "Dokumen V1 {$source} merujuk toko #{$p['id']} yang tidak ada di tabel stores: dokumen itu memakai gudang toko utama atau dilewati (lihat log tiap langkah).";

                    continue;
                }
                $v1 = ['kode' => $store['store_code'], 'name' => $store['store_name'], 'location' => $store['store_address'], 'telepon' => $store['store_phone'],
                    'status' => $store['status'], 'warna_background' => $store['bg_color'] ?? null, 'tipe' => null];
            } elseif ($p['type'] === 'warehouse') {
                $w = $v1Warehouses[$p['id']] ?? null;
                if (! $w) {
                    $hasStock
                        ? $error("Stok V1 {$source} ada di gudang #{$p['id']} yang tidak ada di tabel warehouses.", 'Periksa data V1 (inventories/product_stocks) atau minta developer memetakan tempat ini.')
                        : $plan['warnings'][] = "Dokumen V1 {$source} merujuk gudang #{$p['id']} yang tidak ada di tabel warehouses: dokumen itu memakai gudang toko utama atau dilewati (lihat log tiap langkah).";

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

            $override = $key === $plan['store_key'] && $gudang;
            $plan['places'][$key] = $p + ['stock' => $hasStock, 'is_store' => $key === $plan['store_key']]
                + ($override
                    ? ['warehouse_id' => (int) $gudang->id, 'kode' => $gudang->kode, 'name' => $gudang->name, 'status' => 'dari .env', 'payload' => null]
                    : $this->matchWarehouse($v1, $plan, $key, $placeCodes));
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
            if (! $plan['cabang']['id']) {
                $cabang = Cabang::create($plan['cabang']['payload']);
                $plan['cabang']['id'] = (int) $cabang->id;
                $created[] = "Cabang dibuat: {$cabang->nama} ({$cabang->kode}, id {$cabang->id})";
            }
            foreach ($plan['places'] as $place) {
                if ($place['warehouse_id']) {
                    continue;
                }
                $warehouse = Warehouse::create($place['payload'] + ['cabang_id' => $plan['cabang']['id']]);
                $created[] = "Gudang dibuat: {$warehouse->name} ({$warehouse->kode}, id {$warehouse->id}) untuk {$place['type']} V1 #{$place['id']}";
            }
            $this->assertDistinctWarehouses($source);
        });

        return $created;
    }

    /** Penjaga terakhir (di dalam transaksi pembuatan): dua tempat V1, dalam satu sumber atau antar sumber, tidak boleh ke gudang V2 yang sama. */
    private function assertDistinctWarehouses(string $source): void
    {
        $used = [];
        foreach (array_keys(config('legacy.v1.sources', [])) as $name) {
            $exists = (bool) DB::scalar('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$name]);
            if ($name !== $source && ! $exists) {
                continue;
            }
            $this->plan($name, true);
            foreach ($this->placeWarehouses($name) as $key => $warehouseId) {
                $used[$warehouseId][] = "{$name} {$key}";
            }
        }
        foreach ($used as $warehouseId => $places) {
            if (count($places) > 1) {
                throw new \RuntimeException('Tempat V1 ' . implode(', ', $places) . " berakhir di gudang V2 yang sama (id {$warehouseId}). "
                    . 'Solusi: bedakan kode/nama gudang di V1 atau V2, atau isi LEGACY_V1_*_GUDANG_ID, lalu jalankan lagi.');
            }
        }
    }

    /** @return array{label: string, cabang_id: ?int, warehouse_id: ?int} target toko (dipakai dokumen tanpa tempat V1) */
    public function target(string $source): array
    {
        $plan = $this->plan($source);
        $store = $plan['places'][$plan['store_key'] ?? ''] ?? null;

        return ['label' => $plan['label'], 'cabang_id' => $plan['cabang']['id'] ?? null, 'warehouse_id' => $store['warehouse_id'] ?? null];
    }

    /**
     * Peta tempat V1 → gudang V2 yang sudah ada. $storeWarehouseId (opsi command) menimpa gudang tempat toko.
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
        if ($storeWarehouseId && $plan['store_key']) {
            $map[$plan['store_key']] = $storeWarehouseId;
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

    private function matchCabang(array $payload, array &$plan): ?array
    {
        if ($payload['kode'] === null || $payload['nama'] === null) {
            $plan['errors'][] = ['Kode atau nama toko V1 ' . $plan['source'] . ' kosong; cabang V2 tidak bisa dicocokkan/dibuat.',
                'Isi kode & nama toko di V1, atau isi LEGACY_V1_*_CABANG_ID di .env dengan cabang V2 yang benar.'];

            return null;
        }
        $byKode = Cabang::withoutGlobalScopes()->where('kode', $payload['kode'])->first();
        if ($byKode) {
            return ['id' => (int) $byKode->id, 'kode' => $byKode->kode, 'nama' => $byKode->nama, 'status' => 'cocok kode', 'payload' => null];
        }
        // Cabang berkode toko V1 sumber lain tidak dicocokkan lewat nama (toko pusat & cabang V1 bisa bernama sama).
        $byName = Cabang::withoutGlobalScopes()->whereRaw('LOWER(TRIM(nama)) = ?', [mb_strtolower($payload['nama'])])
            ->whereNotIn('kode', $this->otherStoreCodes($plan['source']))->get();
        if ($byName->count() > 1) {
            $plan['errors'][] = ["Ada {$byName->count()} cabang V2 bernama \"{$payload['nama']}\" (id " . $byName->pluck('id')->implode(', ') . '); tidak jelas mana target toko V1 ' . $plan['source'] . '.',
                "Samakan kode salah satu cabang itu dengan kode toko V1 ({$payload['kode']}) di Master Cabang, atau isi LEGACY_V1_*_CABANG_ID di .env."];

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
                'Buat cabangnya manual di Master Cabang lalu isi LEGACY_V1_*_CABANG_ID di .env.'];

            return null;
        }

        return ['id' => null, 'kode' => $payload['kode'], 'nama' => $payload['nama'], 'status' => 'dibuat', 'payload' => $payload];
    }

    private function matchWarehouse(array $v1, array &$plan, string $key, array $placeCodes): array
    {
        $kode = $this->text($v1['kode']);
        $name = $this->text($v1['name']);
        $cabangId = $plan['cabang']['id'];
        $none = ['warehouse_id' => null, 'kode' => $kode, 'name' => $name, 'status' => 'tidak bisa', 'payload' => null];
        if ($kode === null && $name === null) {
            $plan['errors'][] = ["Tempat V1 {$plan['source']} {$key} tidak punya kode maupun nama; gudang V2 tidak bisa dicocokkan/dibuat.", 'Isi kode & nama gudang di V1 lalu muat ulang dump.'];

            return $none;
        }
        $query = fn () => Warehouse::withoutGlobalScopes()->where('is_transit', false);
        if ($cabangId) {
            $found = ($kode !== null ? $query()->where('cabang_id', $cabangId)->where('kode', $kode)->first() : null)
                ?? ($name !== null ? $query()->where('cabang_id', $cabangId)->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                    ->whereNotIn('kode', array_diff([...$this->otherStoreCodes($plan['source']), ...$placeCodes], [$kode]))->orderBy('id')->first() : null);
            if ($found) {
                return ['warehouse_id' => (int) $found->id, 'kode' => $found->kode, 'name' => $found->name,
                    'status' => $kode !== null && strcasecmp($found->kode, $kode) === 0 ? 'cocok kode' : 'cocok nama', 'payload' => null];
            }
        }
        if ($kode === null) {
            $plan['errors'][] = ["Gudang V1 {$plan['source']} {$key} ({$name}) tidak punya kode; gudang V2 baru tidak bisa dibuat tanpa kode.", 'Isi kode gudang di V1, atau buat gudangnya di Master Gudang cabang target dengan nama yang sama.'];

            return $none;
        }
        $elsewhere = $query()->where('kode', $kode)->when($cabangId, fn ($q) => $q->where('cabang_id', '<>', $cabangId))->first();
        if ($elsewhere) {
            $plan['errors'][] = ["Kode gudang {$kode} (tempat V1 {$plan['source']} {$key}) sudah dipakai gudang V2 {$elsewhere->name} (id {$elsewhere->id}) di cabang lain.",
                'Ubah kode salah satu gudang di Master Gudang atau di V1, lalu jalankan lagi.'];

            return $none;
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

    /** @return list<string> kode toko database V1 lain yang dimuat di server ini */
    private function otherStoreCodes(string $source): array
    {
        $codes = [];
        foreach (array_keys(LegacyV1MigrationService::PREFIX) as $other) {
            if ($other !== $source && DB::scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$other, LegacyV1MigrationService::PREFIX[$other] . '_stores'])) {
                foreach (DB::select('SELECT store_code FROM ' . LegacyV1MigrationService::table($other, 'stores')) as $r) {
                    if (($code = $this->text($r->store_code)) !== null) {
                        $codes[] = $code;
                    }
                }
            }
        }

        return $codes;
    }

    /** @return list<array{type: string, id: int}> */
    private function documentPlaces(string $source): array
    {
        $columns = $this->columns[$source] ??= collect(DB::select(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?', [$source]
        ))->groupBy('t')->map(fn ($rows) => $rows->pluck('c')->all())->all();
        $parts = [];
        foreach (self::DOCUMENT_PLACES as [$suffix, $typeColumn, $idColumn]) {
            $table = LegacyV1MigrationService::PREFIX[$source] . '_' . $suffix;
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
