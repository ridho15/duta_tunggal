<?php

namespace App\Services;

use App\Models\Cabang;
use App\Models\ProductCategory;
use App\Models\StockMovement;
use App\Models\UnitOfMeasure;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class LegacyInventoryMigrationService
{
    private const DEFAULT_STEPS = ['categories', 'uoms', 'customers', 'suppliers', 'products', 'stocks'];

    private array $legacyColumnCache = [];

    private ?LegacyV1TargetResolver $resolver = null;

    private bool $keepExistingMaster = false;

    private bool $preserveV2 = false;

    public function supportedSources(): array
    {
        return LegacyV1MigrationService::sources();
    }

    public function importMasterData(string $sourceName, array $options = []): array
    {
        $source = $this->resolveSource($sourceName);
        $steps = $this->normalizeSteps($options['only'] ?? null);
        $execute = (bool) ($options['execute'] ?? false);
        $this->keepExistingMaster = (bool) ($options['keep_existing_master'] ?? false);
        $this->preserveV2 = (bool) ($options['preserve_v2'] ?? false);
        $limit = max(0, (int) ($options['limit'] ?? 0));
        $keyPrefix = $this->filledString($options['key_prefix'] ?? null);
        $cabangId = $options['cabang_id'] !== null ? (int) $options['cabang_id'] : null;
        $warehouseId = $options['warehouse_id'] !== null ? (int) $options['warehouse_id'] : null;

        // Tanpa opsi: target diambil dari V1 (setiap toko → cabang, tempat stok → gudang) lewat LegacyV1TargetResolver.
        $plan = $this->resolver()->plan($sourceName);
        $storeCabangs = $this->resolver()->storeCabangs($sourceName);
        if ($execute && ! $cabangId && ($plan['errors'] || ! $storeCabangs || in_array(null, $storeCabangs, true))) {
            throw new InvalidArgumentException("Cabang V2 untuk toko V1 {$source['label']} belum lengkap. Solusi: jalankan php artisan legacy:migrasi-v1 --execute (membuat cabang/gudang dari data toko V1) atau isi --cabang_id.");
        }
        $resolvedCabangId = $cabangId;

        $notes = [];

        if (! $execute) {
            $notes[] = 'Command berjalan dalam mode dry-run. Tambahkan --execute untuk menulis ke database ERP.';
        }

        if ($keyPrefix) {
            $notes[] = "Import memakai prefix key '{$keyPrefix}' agar kode legacy tidak menimpa data yang sudah ada.";
        }

        $stockTargets = [];
        if (in_array('stocks', $steps, true)) {
            // Dicek sebelum menulis apa pun: setiap tempat V1 (toko / gudang) punya gudang V2 sendiri, stok tidak digabung.
            $stockTargets = $this->stockTargets($sourceName, $warehouseId, $execute);
            $notes[] = 'Stok per tempat V1 → gudang V2: ' . implode(', ', array_map(fn ($key, $t) => "{$key} → gudang " . ($t['warehouse_id'] ?: '(dibuat saat --execute)'),
                array_keys($stockTargets), $stockTargets)) . '; kode produk ganda dijumlahkan per produk V2.';
            $notes[] = 'qty_reserved diisi 0: booking V1 (qty_booking_sale/qty_booking_mutation) tidak punya dokumen reservasi di V2. Booking yang masih berjalan perlu dibuat ulang di V2.';
            $notes[] = 'Saldo awal tiap produk dicatat di kartu stok sebagai satu mutasi penyesuaian (catatan ' . LegacyV1MigrationService::docPrefix() . 'OPEN-...) bertanggal saat migrasi; diulang = diperbarui, tidak ganda.';
        }

        $categoryResult = ['summary' => $this->emptyStepSummary(), 'map' => [], 'coretax' => []];
        $uomResult = ['summary' => $this->emptyStepSummary(), 'map' => [], 'fallback_id' => null];
        $productState = $this->buildProductState();

        $summary = [
            'source' => $source,
            'mode' => $execute ? 'execute' : 'dry-run',
            'steps' => $steps,
            'cabang_id' => $resolvedCabangId ?: 'per toko V1: ' . implode(', ', array_map(fn ($id, $c) => "toko #{$id} → cabang " . ($c ?: '(dibuat saat --execute)'),
                array_keys($storeCabangs), $storeCabangs)),
            'warehouse_id' => implode(', ', array_filter(array_column($stockTargets, 'warehouse_id'))) ?: null,
            'notes' => $notes,
            'entities' => [],
        ];

        foreach ($steps as $step) {
            if ($step === 'categories') {
                $categoryResult = $this->importCategories($source, $execute, $limit, $keyPrefix);
                $summary['entities']['categories'] = $categoryResult['summary'];
                continue;
            }

            if ($step === 'uoms') {
                $uomResult = $this->importUoms($source, $execute, $limit);
                $summary['entities']['uoms'] = $uomResult['summary'];
                continue;
            }

            if ($step === 'customers') {
                $summary['entities']['customers'] = $this->importCustomers($source, $resolvedCabangId, $execute, $limit, $keyPrefix);
                continue;
            }

            if ($step === 'suppliers') {
                $summary['entities']['suppliers'] = $this->importSuppliers($source, $resolvedCabangId, $execute, $limit, $keyPrefix);
                continue;
            }

            if ($step === 'products') {
                $productResult = $this->importProducts(
                    $source,
                    $categoryResult['map'],
                    $uomResult['map'],
                    $uomResult['fallback_id'],
                    $categoryResult['coretax'],
                    $resolvedCabangId,
                    $execute,
                    $limit,
                    $keyPrefix,
                    $productState,
                );

                $summary['entities']['products'] = $productResult['summary'];
                $productState = $productResult['product_state'];
                continue;
            }

            if ($step === 'stocks') {
                $stocks = $this->emptyStepSummary();
                foreach ($stockTargets as $target) {
                    $part = $this->importStocks($source, $target['warehouse_id'], $execute, $limit, $productState, $productResult['legacy_sku_map'] ?? [], $target['place']);
                    foreach ($part as $key => $value) {
                        $stocks[$key] = is_array($value) ? array_merge($stocks[$key] ?? [], $value) : ($stocks[$key] ?? 0) + $value;
                    }
                }
                $summary['entities']['stocks'] = $stocks;
            }
        }

        foreach ($summary['entities'] as $entity => $stats) {
            $missing = array_filter($stats['perlu_dilengkapi'] ?? []);
            if ($missing) {
                $summary['notes'][] = "{$entity} perlu dilengkapi di V2 (kosong di V1, tidak diisi data karangan): "
                    . implode(', ', array_map(fn ($label, $count) => "{$label} {$count}", array_keys($missing), $missing)) . '.';
            }
            if (! empty($stats['catatan'])) {
                array_push($summary['notes'], ...$stats['catatan']);
            }
        }

        return $summary;
    }

    public function buildImportWorkbookData(string $sourceName, array $options = []): array
    {
        $source = $this->resolveSource($sourceName);
        $limit = max(0, (int) ($options['limit'] ?? 0));
        $keyPrefix = $this->filledString($options['key_prefix'] ?? null);
        $cabangId = $options['cabang_id'] !== null ? (int) $options['cabang_id'] : null;
        $warehouseId = $options['warehouse_id'] !== null ? (int) $options['warehouse_id'] : null;

        $resolvedCabangId = $cabangId ?: Cabang::query()->value('id');
        $resolvedWarehouseId = $warehouseId;

        if (! $resolvedWarehouseId) {
            $resolvedWarehouseId = Warehouse::query()
                ->when($resolvedCabangId, fn ($query) => $query->where('cabang_id', $resolvedCabangId))
                ->value('id') ?: Warehouse::query()->value('id');
        }

        $categoryRows = [];
        $categoryMap = [];
        $sequenceByCategoryCode = [];
        $categoryCoretax = [];
        $useSourceCodes = $this->categoryCodesAreKeys($source);
        $categorySql = "SELECT id, category_name, category_code, price_increment_percent FROM {$this->legacyTable($source, 'product_categories')} ORDER BY id" . $this->limitClause($limit);

        foreach (DB::cursor($categorySql) as $row) {
            $code = $this->resolveEntityKey($this->categoryCode($source, $row, $useSourceCodes), $keyPrefix, $row->id, $sequenceByCategoryCode);
            if ($this->isCoretaxCode($row->category_code)) {
                $categoryCoretax[(string) $row->id] = trim((string) $row->category_code);
            }

            $categoryRows[] = [
                'legacy_id' => (string) $row->id,
                'kode' => $code,
                'name' => $this->text($row->category_name) ?: 'Kategori V1 ' . $row->id,
                'kenaikan_harga' => $this->decimal($row->price_increment_percent),
            ];

            $categoryMap[(string) $row->id] = $code;
        }

        $uncatCode = LegacyV1MigrationService::docPrefix() . 'UNCAT';
        if (! collect($categoryRows)->contains(fn (array $row) => $row['kode'] === $uncatCode)) {
            $categoryRows[] = [
                'legacy_id' => '__fallback__',
                'kode' => $uncatCode,
                'name' => 'Kategori Belum Ditentukan',
                'kenaikan_harga' => 0,
            ];
        }

        $categoryMap['__fallback__'] = $uncatCode;

        $uomRows = [];
        $uomMap = [];
        $uomSql = "SELECT DISTINCT satuan FROM {$this->legacyTable($source, 'products')} WHERE COALESCE(TRIM(satuan), '') <> '' ORDER BY satuan" . $this->limitClause($limit);

        foreach (DB::cursor($uomSql) as $row) {
            $name = (string) $this->text($row->satuan);
            $uomRows[] = [
                'legacy_satuan' => $name,
                'name' => $name,
                'abbreviation' => $this->uomAbbreviation($name),
            ];

            $uomMap[$this->uomKey($name)] = $name;
        }

        if (! collect($uomRows)->contains(fn (array $row) => $this->uomKey($row['name']) === 'PCS')) {
            $uomRows[] = [
                'legacy_satuan' => '__fallback__',
                'name' => 'PCS',
                'abbreviation' => 'PCS',
            ];
        }

        $uomMap['__fallback__'] = 'PCS';

        $customerRows = [];
        $sequenceByCustomerCode = [];
        $customerSql = "SELECT id, customer_name, customer_type, customer_address, customer_phone, customer_special, customer_hp, customer_company, customer_email, customer_tempo, customer_credit, customer_code, customer_fax, customer_desc, customer_nik, customer_paytype FROM {$this->legacyTable($source, 'customers')} ORDER BY id" . $this->limitClause($limit);

        foreach (DB::cursor($customerSql) as $row) {
            $originalCode = $this->filledString($row->customer_code) ?: $this->generatedCode($source['name'], 'CUST', $row->id);
            $code = $this->resolveEntityKey($originalCode, $keyPrefix, $row->id, $sequenceByCustomerCode);

            $customerRows[] = ['legacy_id' => (string) $row->id]
                + $this->customerPayload($row, $code, $originalCode, $source['name'], $keyPrefix)
                + ['cabang_id' => $resolvedCabangId];
        }

        $supplierRows = [];
        $sequenceBySupplierCode = [];
        $supplierSql = "SELECT id, supplier_name, supplier_address, supplier_phone, supplier_hp, supplier_company, supplier_email, supplier_npwp, supplier_tempo, supplier_code, supplier_fax, supplier_contact, supplier_desc FROM {$this->legacyTable($source, 'suppliers')} ORDER BY id" . $this->limitClause($limit);

        foreach (DB::cursor($supplierSql) as $row) {
            $originalCode = $this->filledString($row->supplier_code) ?: $this->generatedCode($source['name'], 'SUP', $row->id);
            $code = $this->resolveEntityKey($originalCode, $keyPrefix, $row->id, $sequenceBySupplierCode);

            $supplierRows[] = ['legacy_id' => (string) $row->id]
                + $this->supplierPayload($row, $code, $originalCode, $source['name'], $keyPrefix)
                + ['cabang_id' => $resolvedCabangId];
        }

        $productColumns = $this->legacyColumns($source, 'products');
        $productSelectColumns = [
            'id',
            'product_code',
            'product_name',
            'limit_price',
            'tax_value',
            'tax_type',
            'product_category_id',
            'big_capacity',
            'big_sell_qty',
            'cost',
            'percent_limit',
            'satuan',
            'kd_merk',
            'real_cost',
            isset($productColumns['item_value']) ? 'item_value' : '0 AS item_value',
        ];

        $productRows = [];
        $legacySkuMap = [];
        $sequenceBySku = [];
        $productSql = 'SELECT ' . implode(', ', $productSelectColumns) . " FROM {$this->legacyTable($source, 'products')} ORDER BY id" . $this->limitClause($limit);

        foreach (DB::cursor($productSql) as $row) {
            $originalSku = $this->filledString($row->product_code) ?: $this->generatedCode($source['name'], 'PRD', $row->id);
            $sku = $this->resolveEntityKey($originalSku, $keyPrefix, $row->id, $sequenceBySku);
            $legacySkuMap[(string) $row->id] = $sku;
            $limitPrice = $this->decimal($row->limit_price);

            $productRows[] = [
                'legacy_id' => (string) $row->id,
                'sku' => $sku,
                'name' => $this->text($row->product_name) ?: $sku,
                'coretax_code' => $categoryCoretax[(string) $row->product_category_id] ?? '',
                'product_category_kode' => $categoryMap[(string) $row->product_category_id] ?? $categoryMap['__fallback__'],
                'cabang_id' => $resolvedCabangId,
                'cost_price' => $this->costPrice($row),
                'sell_price' => $limitPrice,
                'description' => $this->mergeLegacyNote(
                    null,
                    $source['name'],
                    'product_code',
                    $originalSku,
                    $row->id,
                    $keyPrefix,
                ),
                'uom_name' => $uomMap[$this->uomKey($row->satuan)] ?? $uomMap['__fallback__'],
                'supplier_code' => '',
                'harga_batas' => $this->maxDiscountPercent($row->percent_limit),
                'item_value' => $this->decimal($row->item_value),
                'tipe_pajak' => $this->mapTaxType($row->tax_type),
                'pajak' => $this->decimal($row->tax_value),
                'jumlah_kelipatan_gudang_besar' => (int) ($row->big_capacity ?: 0),
                'jumlah_jual_kategori_banyak' => (int) ($row->big_sell_qty ?: 0),
                'kode_merk' => $this->text($row->kd_merk) ?? '',
                'biaya' => $this->decimal($row->cost),
                'is_manufacture' => 0,
                'is_raw_material' => 0,
                'is_active' => 1,
            ];
        }

        $stockRows = [];

        foreach ($this->stockTargets($sourceName, $warehouseId, false) as $placeKey => $target) {
          foreach (DB::cursor($this->legacyStockSql($source, $target['place'], $limit), $this->placeBindings($target['place'])) as $row) {
            $sku = $legacySkuMap[(string) $row->legacy_product_id] ?? $this->filledString($row->sku);

            if (! $sku) {
                continue;
            }

            // Kode V1 ganda (juga beda huruf besar/kecil) = satu baris stok per tempat: qty dijumlah, minimum diambil terbesar.
            $key = $placeKey . '|' . $this->skuKey($sku);
            $stockRows[$key] ??= [
                'legacy_product_id' => (string) $row->legacy_product_id,
                'sku' => $sku,
                'warehouse_id' => $target['warehouse_id'] ?: '',
                'rak_id' => '',
                'qty_available' => 0.0,
                'qty_reserved' => 0.0,
                'qty_min' => 0.0,
            ];
            $stockRows[$key]['qty_available'] += $this->decimal($row->qty_available);
            $stockRows[$key]['qty_min'] = max($stockRows[$key]['qty_min'], $this->decimal($row->qty_min));
          }
        }
        $stockRows = array_values($stockRows);

        $generatedAt = now();
        $metaRows = [
            ['key' => 'source', 'value' => $source['name']],
            ['key' => 'source_label', 'value' => $source['label']],
            ['key' => 'generated_at', 'value' => $generatedAt->toDateTimeString()],
            ['key' => 'cabang_id', 'value' => (string) $resolvedCabangId],
            ['key' => 'warehouse_id', 'value' => (string) $resolvedWarehouseId],
            ['key' => 'key_prefix', 'value' => $keyPrefix ?: ''],
            ['key' => 'import_command', 'value' => 'php artisan legacy:import-workbook <file.xlsx> --execute'],
            ['key' => 'import_order', 'value' => 'categories,uoms,customers,suppliers,products,stocks'],
            ['key' => 'notes', 'value' => 'Workbook ini memakai business key agar aman di-upsert ke ERP tanpa bergantung pada ID auto increment.'],
        ];

        $summaryRows = [
            ['sheet' => 'categories', 'rows' => count($categoryRows)],
            ['sheet' => 'uoms', 'rows' => count($uomRows)],
            ['sheet' => 'customers', 'rows' => count($customerRows)],
            ['sheet' => 'suppliers', 'rows' => count($supplierRows)],
            ['sheet' => 'products', 'rows' => count($productRows)],
            ['sheet' => 'stocks', 'rows' => count($stockRows)],
        ];

        return [
            'meta' => [
                'columns' => ['key', 'value'],
                'rows' => $metaRows,
            ],
            'summary' => [
                'columns' => ['sheet', 'rows'],
                'rows' => $summaryRows,
            ],
            'categories' => [
                'columns' => ['legacy_id', 'kode', 'name', 'kenaikan_harga'],
                'rows' => $categoryRows,
            ],
            'uoms' => [
                'columns' => ['legacy_satuan', 'name', 'abbreviation'],
                'rows' => $uomRows,
            ],
            'customers' => [
                'columns' => ['legacy_id', 'code', 'name', 'address', 'phone', 'telephone', 'email', 'perusahaan', 'tipe', 'fax', 'isSpecial', 'tempo_kredit', 'kredit_limit', 'tipe_pembayaran', 'nik_npwp', 'keterangan', 'cabang_id'],
                'rows' => $customerRows,
            ],
            'suppliers' => [
                'columns' => ['legacy_id', 'code', 'perusahaan', 'address', 'phone', 'email', 'handphone', 'fax', 'npwp', 'tempo_hutang', 'kontak_person', 'keterangan', 'cabang_id'],
                'rows' => $supplierRows,
            ],
            'products' => [
                'columns' => ['legacy_id', 'sku', 'name', 'coretax_code', 'product_category_kode', 'cabang_id', 'cost_price', 'sell_price', 'description', 'uom_name', 'supplier_code', 'harga_batas', 'item_value', 'tipe_pajak', 'pajak', 'jumlah_kelipatan_gudang_besar', 'jumlah_jual_kategori_banyak', 'kode_merk', 'biaya', 'is_manufacture', 'is_raw_material', 'is_active'],
                'rows' => $productRows,
            ],
            'stocks' => [
                'columns' => ['legacy_product_id', 'sku', 'warehouse_id', 'rak_id', 'qty_available', 'qty_reserved', 'qty_min'],
                'rows' => $stockRows,
            ],
        ];
    }

    public function auditMerge(int $sampleLimit = 10): array
    {
        $left = $this->resolveSource('inventory');
        $right = $this->resolveSource('inventory_cab');
        $sampleLimit = max(1, $sampleLimit);

        $entities = [
            'customers' => [
                'table' => 'customers',
                'code_column' => 'customer_code',
                'name_column' => 'customer_name',
                'target_table' => 'customers',
                'target_code_column' => 'code',
            ],
            'products' => [
                'table' => 'products',
                'code_column' => 'product_code',
                'name_column' => 'product_name',
                'target_table' => 'products',
                'target_code_column' => 'sku',
            ],
            'suppliers' => [
                'table' => 'suppliers',
                'code_column' => 'supplier_code',
                'name_column' => 'supplier_name',
                'target_table' => 'suppliers',
                'target_code_column' => 'code',
            ],
        ];

        $report = [
            'sources' => [
                $left['name'] => [
                    'label' => $left['label'],
                    'stores' => $this->fetchStores($left),
                ],
                $right['name'] => [
                    'label' => $right['label'],
                    'stores' => $this->fetchStores($right),
                ],
            ],
            'entities' => [],
            'recommendations' => [
                'Gabungkan customer dan supplier berdasarkan code, tetapi review manual untuk nama yang berbeda signifikan.',
                'Jangan gabungkan product berdasarkan nama. Gunakan SKU/code dan audit manual untuk source inventory_cab karena duplikasi internal tinggi.',
                'Impor opening stock per source ke warehouse terpisah jika kedua database legacy akan dibawa bersamaan.',
            ],
        ];

        foreach ($entities as $entity => $config) {
            $leftDuplicates = $this->auditDuplicateCodes($left, $config['table'], $config['code_column'], $config['name_column'], $sampleLimit);
            $rightDuplicates = $this->auditDuplicateCodes($right, $config['table'], $config['code_column'], $config['name_column'], $sampleLimit);
            $overlap = $this->auditOverlap($left, $right, $config['table'], $config['code_column'], $config['name_column'], $sampleLimit);

            $report['entities'][$entity] = [
                'left_rows' => $this->scalar("SELECT COUNT(*) FROM {$this->legacyTable($left, $config['table'])}"),
                'right_rows' => $this->scalar("SELECT COUNT(*) FROM {$this->legacyTable($right, $config['table'])}"),
                'left_duplicate_codes' => $leftDuplicates['duplicate_codes'],
                'left_duplicate_conflicts' => $leftDuplicates['conflicting_duplicates'],
                'left_duplicate_samples' => $leftDuplicates['samples'],
                'right_duplicate_codes' => $rightDuplicates['duplicate_codes'],
                'right_duplicate_conflicts' => $rightDuplicates['conflicting_duplicates'],
                'right_duplicate_samples' => $rightDuplicates['samples'],
                'overlap_codes' => $overlap['overlap_codes'],
                'overlap_name_conflicts' => $overlap['name_conflicts'],
                'overlap_samples' => $overlap['samples'],
                'existing_in_erp_from_left' => $this->countExistingTargetCodes($left, $config),
                'existing_in_erp_from_right' => $this->countExistingTargetCodes($right, $config),
            ];
        }

        return $report;
    }

    private function importCategories(array $source, bool $execute, int $limit, ?string $keyPrefix = null): array
    {
        $summary = $this->emptyStepSummary();
        $map = [];
        $coretax = [];
        $sequenceByCode = [];
        $useSourceCodes = $this->categoryCodesAreKeys($source);
        // Kategori per toko (store_id): salinan bernama, berkode & bermarkup sama di toko lain = satu kategori V2 (id V1 terkecil).
        $canonical = [];
        if (! $useSourceCodes && isset($this->legacyColumns($source, 'product_categories')['store_id'])) {
            $first = [];
            foreach (DB::cursor("SELECT id, category_name, category_code, price_increment_percent FROM {$this->legacyTable($source, 'product_categories')} ORDER BY id") as $row) {
                $key = mb_strtolower((string) $this->text($row->category_name)) . '|' . mb_strtoupper(trim((string) $row->category_code)) . '|' . $this->decimal($row->price_increment_percent);
                $canonical[(int) $row->id] = $first[$key] ??= (int) $row->id;
            }
        }

        $sql = "SELECT id, category_name, category_code, price_increment_percent FROM {$this->legacyTable($source, 'product_categories')} ORDER BY id" . $this->limitClause($limit);

        foreach (DB::cursor($sql) as $row) {
            $summary['source_rows']++;

            $name = $this->text($row->category_name) ?: 'Kategori V1 ' . $row->id;
            $code = $this->resolveEntityKey($this->categoryCode($source, (object) (['id' => $canonical[(int) $row->id] ?? $row->id] + (array) $row), $useSourceCodes), $keyPrefix, $row->id, $sequenceByCode);
            $markup = $this->decimal($row->price_increment_percent);
            if ($this->isCoretaxCode($row->category_code)) {
                $coretax[(string) $row->id] = trim((string) $row->category_code);
            }

            // Hanya cocok lewat kode: nama kategori V2 tidak unik, mencocokkan nama menggabungkan kategori V1 yang berbeda.
            $existing = ProductCategory::withTrashed()->where('kode', $code)->first();
            if ($this->keepExistingMaster && $existing && ! $existing->trashed()) {
                $summary['unchanged']++;
                $map[(string) $row->id] = (int) $existing->id;
                continue;
            }

            $payload = [
                'name' => $name,
                'kode' => $code,
                'kenaikan_harga' => $markup,
            ];

            $status = $this->modelStatus($existing, $payload);
            $summary[$status]++;

            if ($execute) {
                $category = $existing ?: new ProductCategory();
                $category->forceFill($payload);
                if ($category->trashed()) {
                    $category->restore();
                }
                $category->save();
                $map[(string) $row->id] = $category->id;
            } else {
                $map[(string) $row->id] = $existing?->id ?: -1 * $summary['created'];
            }
        }

        $map['__fallback__'] = $this->ensureFallbackCategory($execute);

        return ['summary' => $summary, 'map' => $map, 'coretax' => $coretax];
    }

    /**
     * category_code V1 hanya dipakai sebagai kode kategori bila benar-benar kunci di sumber itu (kode sama hanya untuk nama yang sama). Di sebagian data V1
     * kolom ini berisi kode barang Coretax 6 digit yang dipakai banyak kategori sekaligus; kategori lalu dikunci per id V1.
     */
    private function categoryCodesAreKeys(array $source): bool
    {
        // Salinan kategori per toko (dtm product_categories.store_id) berkode & bernama sama = satu kategori V2.
        $seen = [];
        foreach (DB::cursor("SELECT category_code, category_name FROM {$this->legacyTable($source, 'product_categories')}") as $row) {
            $code = $this->filledString($row->category_code);
            if ($code === null) {
                continue;
            }
            $key = mb_strtoupper($code);
            $name = mb_strtolower((string) $this->text($row->category_name));
            if ($this->isCoretaxCode($code) || (isset($seen[$key]) && $seen[$key] !== $name)) {
                return false;
            }
            $seen[$key] = $name;
        }

        return true;
    }

    private function categoryCode(array $source, object $row, bool $useSourceCodes): string
    {
        return ($useSourceCodes ? $this->filledString($row->category_code) : null)
            ?: $this->generatedCode($source['name'], 'CAT', $row->id);
    }

    private function isCoretaxCode(mixed $value): bool
    {
        return (bool) preg_match('/^\d{6}$/', trim((string) $value));
    }

    private function importUoms(array $source, bool $execute, int $limit): array
    {
        $summary = $this->emptyStepSummary();
        $map = [];

        $sql = "SELECT DISTINCT satuan FROM {$this->legacyTable($source, 'products')} WHERE COALESCE(TRIM(satuan), '') <> '' ORDER BY satuan" . $this->limitClause($limit);

        foreach (DB::cursor($sql) as $row) {
            $summary['source_rows']++;

            $name = $this->text($row->satuan);
            if ($name === null) {
                continue;
            }
            $abbreviation = $this->uomAbbreviation($name);
            $existing = UnitOfMeasure::withTrashed()
                ->where('name', $name)
                ->orWhere('abbreviation', $abbreviation)
                ->first();
            if ($this->keepExistingMaster && $existing && ! $existing->trashed()) {
                $summary['unchanged']++;
                $map[$this->uomKey($name)] = (int) $existing->id;
                continue;
            }

            $payload = [
                'name' => $name,
                'abbreviation' => $abbreviation,
            ];

            $status = $this->modelStatus($existing, $payload);
            $summary[$status]++;

            if ($execute) {
                $uom = $existing ?: new UnitOfMeasure();
                $uom->forceFill($payload);
                if ($uom->trashed()) {
                    $uom->restore();
                }
                $uom->save();
                $map[$this->uomKey($name)] = $uom->id;
            } else {
                $map[$this->uomKey($name)] = $existing?->id ?: -1 * $summary['created'];
            }
        }

        $fallbackId = $this->ensureFallbackUom($execute);
        $map['__fallback__'] = $fallbackId;

        return [
            'summary' => $summary,
            'map' => $map,
            'fallback_id' => $fallbackId,
        ];
    }

    private function importCustomers(array $source, ?int $cabangId, bool $execute, int $limit, ?string $keyPrefix = null): array
    {
        $summary = $this->emptyStepSummary();
        $hasLegacyCode = Schema::hasColumn('customers', 'legacy_code');
        $target = DB::table('customers')->select([
            'id', 'code', 'name', 'address', 'phone', 'email', 'perusahaan', 'tipe', 'fax',
            'isSpecial', 'tempo_kredit', 'kredit_limit', 'tipe_pembayaran', 'nik_npwp',
            'keterangan', 'telephone', 'cabang_id', 'deleted_at', 'created_at',
            ...($hasLegacyCode ? ['legacy_code'] : []),
        ])->get()->keyBy(fn ($row) => mb_strtoupper(trim((string) $row->code)));

        $sql = "SELECT id, customer_name, customer_type, customer_address, customer_phone, customer_special, customer_hp, customer_company, customer_email, customer_tempo, customer_credit, customer_code, customer_fax, customer_desc, customer_nik, customer_paytype FROM {$this->legacyTable($source, 'customers')} ORDER BY id" . $this->limitClause($limit);

        $batch = [];
        $timestamp = now();
        $sequenceByCode = [];
        $visible = $this->codeCabangs('customers', 'customer_code');

        foreach (DB::cursor($sql) as $row) {
            $summary['source_rows']++;

            $originalCode = $this->filledString($row->customer_code) ?: $this->generatedCode($source['name'], 'CUST', $row->id);
            $code = $this->resolveEntityKey($originalCode, $keyPrefix, $row->id, $sequenceByCode);
            $payload = $this->customerPayload($row, $code, $originalCode, $source['name'], $keyPrefix) + [
                'cabang_id' => $this->visibleCabang($visible, $originalCode, $cabangId, $source),
                'deleted_at' => null,
            ];
            if ($hasLegacyCode) {
                $payload['legacy_code'] = $originalCode;
            }
            $this->countMissing($summary, [
                'NIK/NPWP kosong' => $payload['nik_npwp'] === '',
                'alamat kosong' => $payload['address'] === '',
                'telepon/HP kosong' => $payload['phone'] === '' && $payload['telephone'] === '',
                'tempo kredit 0 hari' => $payload['tempo_kredit'] === 0,
            ]);

            $existing = $target[mb_strtoupper($code)] ?? null;
            if ($this->keepExistingMaster && $existing && ($existing->deleted_at ?? null) === null) {
                $summary['unchanged']++;
                continue;
            }
            $status = $this->rowStatus($existing, $payload);
            $summary[$status]++;

            if (! $execute) {
                continue;
            }

            $batch[] = array_merge($payload, [
                'created_at' => $existing->created_at ?? $timestamp,
                'updated_at' => $timestamp,
            ]);
            $updateColumns = array_values(array_diff(array_keys(end($batch)), ['code', 'created_at']));

            if (count($batch) >= 500) {
                $this->flushUpsertBatch('customers', $batch, ['code'], $updateColumns);
                $batch = [];
            }
        }

        if ($execute && $batch) {
            $this->flushUpsertBatch('customers', $batch, ['code'], $updateColumns);
        }

        return $summary;
    }

    private function importSuppliers(array $source, ?int $cabangId, bool $execute, int $limit, ?string $keyPrefix = null): array
    {
        $summary = $this->emptyStepSummary();
        $target = DB::table('suppliers')->select([
            'id', 'code', 'perusahaan', 'address', 'phone', 'email', 'handphone', 'fax',
            'npwp', 'tempo_hutang', 'kontak_person', 'keterangan', 'cabang_id', 'deleted_at', 'created_at',
        ])->get()->keyBy(fn ($row) => mb_strtoupper(trim((string) $row->code)));

        $storeType = isset($this->legacyColumns($source, 'suppliers')['store_type']) ? 'store_type' : 'NULL AS store_type';
        $sql = "SELECT id, supplier_name, supplier_address, supplier_phone, supplier_hp, supplier_company, supplier_email, supplier_npwp, supplier_tempo, supplier_code, supplier_fax, supplier_contact, supplier_desc, {$storeType} FROM {$this->legacyTable($source, 'suppliers')} ORDER BY id" . $this->limitClause($limit);

        $batch = [];
        $timestamp = now();
        $sequenceByCode = [];
        $visible = $this->codeCabangs('suppliers', 'supplier_code');

        foreach (DB::cursor($sql) as $row) {
            $summary['source_rows']++;

            $originalCode = $this->filledString($row->supplier_code) ?: $this->generatedCode($source['name'], 'SUP', $row->id);
            $code = $this->resolveEntityKey($originalCode, $keyPrefix, $row->id, $sequenceByCode);
            $payload = $this->supplierPayload($row, $code, $originalCode, $source['name'], $keyPrefix) + [
                'cabang_id' => $this->visibleCabang($visible, $originalCode, $cabangId, $source),
                'deleted_at' => null,
            ];
            $this->countMissing($summary, [
                'NPWP kosong' => $payload['npwp'] === '',
                'alamat kosong' => $payload['address'] === '',
                'telepon/HP kosong' => $payload['phone'] === '' && $payload['handphone'] === '',
                'tempo hutang 0 hari' => $payload['tempo_hutang'] === 0,
            ]);
            if (strtolower(trim((string) ($row->store_type ?? ''))) === 'cabang') {
                $summary['catatan_cabang'] = ($summary['catatan_cabang'] ?? 0) + 1;
            }

            $existing = $target[mb_strtoupper($code)] ?? null;
            if ($this->keepExistingMaster && $existing && ($existing->deleted_at ?? null) === null) {
                $summary['unchanged']++;
                continue;
            }
            $status = $this->rowStatus($existing, $payload);
            $summary[$status]++;

            if (! $execute) {
                continue;
            }

            $batch[] = array_merge($payload, [
                'created_at' => $existing->created_at ?? $timestamp,
                'updated_at' => $timestamp,
            ]);

            if (count($batch) >= 500) {
                $this->flushUpsertBatch('suppliers', $batch, ['code'], [
                    'perusahaan', 'address', 'phone', 'email', 'handphone', 'fax', 'npwp',
                    'tempo_hutang', 'kontak_person', 'keterangan', 'cabang_id', 'deleted_at', 'updated_at',
                ]);
                $batch = [];
            }
        }

        if ($execute && $batch) {
            $this->flushUpsertBatch('suppliers', $batch, ['code'], [
                'perusahaan', 'address', 'phone', 'email', 'handphone', 'fax', 'npwp',
                'tempo_hutang', 'kontak_person', 'keterangan', 'cabang_id', 'deleted_at', 'updated_at',
            ]);
        }

        if ($internal = $summary['catatan_cabang'] ?? 0) {
            $summary['catatan'][] = "{$internal} supplier V1 bertanda store_type=cabang (cabang internal) diimpor sebagai supplier biasa; tentukan di V2 apakah pembelian antar cabang tetap lewat supplier ini.";
        }
        unset($summary['catatan_cabang']);

        return $summary;
    }

    private function importProducts(
        array $source,
        array $categoryMap,
        array $uomMap,
        ?int $fallbackUomId,
        array $categoryCoretax,
        ?int $cabangId,
        bool $execute,
        int $limit,
        ?string $keyPrefix,
        array $productState,
    ): array {
        $summary = $this->emptyStepSummary();
        $fallbackCategoryId = $categoryMap['__fallback__'] ?? $this->ensureFallbackCategory($execute);
        $fallbackUomId = $fallbackUomId ?: ($uomMap['__fallback__'] ?? $this->ensureFallbackUom($execute));

        $productColumns = $this->legacyColumns($source, 'products');
        $selectColumns = [
            'id',
            'product_code',
            'product_name',
            'limit_price',
            'tax_value',
            'tax_type',
            'product_category_id',
            'big_capacity',
            'big_sell_qty',
            'cost',
            'percent_limit',
            'satuan',
            'kd_merk',
            'real_cost',
            isset($productColumns['item_value']) ? 'item_value' : '0 AS item_value',
        ];

        // Kode ganda (dtm: satu baris per toko): baris pemenang diproses terakhir sehingga nilainya yang tersimpan (upsert per SKU).
        $sql = 'SELECT ' . implode(', ', array_map(fn ($c) => str_contains($c, ' AS ') ? $c : "p.{$c}", $selectColumns)) . " FROM {$this->legacyTable($source, 'products')} p "
            . $this->winnerOrder($source) . $this->limitClause($limit);

        $batch = [];
        $timestamp = now();
        $nextVirtualId = -1;
        $sequenceByCode = [];
        $legacySkuMap = [];
        $visible = $this->codeCabangs('products', 'product_code');
        $variants = $this->productVariantCodes($source);
        if ($variants) {
            $summary['catatan'][] = count($variants) . ' kode produk V1 ' . $source['name'] . ' punya beberapa baris (mis. per toko) dengan nama/harga/pajak/batas harga/HPP berbeda; '
                . 'data master memakai baris yang memegang stok, bila tidak ada baris id terbesar (contoh: ' . implode(', ', array_slice($variants, 0, 5)) . '). HPP saldo awal tetap per baris toko tempat stoknya.';
        }

        foreach (DB::cursor($sql) as $row) {
            $summary['source_rows']++;

            $originalSku = $this->filledString($row->product_code) ?: $this->generatedCode($source['name'], 'PRD', $row->id);
            $sku = $this->resolveEntityKey($originalSku, $keyPrefix, $row->id, $sequenceByCode);
            $legacySkuMap[(string) $row->id] = $sku;
            $existing = $productState[$this->skuKey($sku)] ?? null;
            if ($this->keepExistingMaster && $existing && ($existing->deleted_at ?? null) === null) {
                $summary['unchanged']++;
                $productState[$this->skuKey($sku)] = $existing;
                continue;
            }
            $categoryId = $categoryMap[(string) $row->product_category_id] ?? $fallbackCategoryId;
            $uomId = $uomMap[$this->uomKey($row->satuan)] ?? $fallbackUomId;
            $limitPrice = $this->decimal($row->limit_price);
            $costPrice = $this->costPrice($row);

            $payload = [
                'sku' => $existing->sku ?? $sku, // SKU yang sudah ada beda huruf besar/kecil = produk yang sama (indeks unik MySQL)
                'name' => $this->text($row->product_name) ?: $sku,
                'coretax_code' => $this->filledString($existing->coretax_code ?? null) ?: ($categoryCoretax[(string) $row->product_category_id] ?? null),
                'product_category_id' => $categoryId,
                'cabang_id' => $this->visibleCabang($visible, $originalSku, $cabangId, $source),
                'cost_price' => $costPrice,
                'sell_price' => $limitPrice,
                'description' => $this->mergeLegacyNote(
                    null,
                    $source['name'],
                    'product_code',
                    $originalSku,
                    $row->id,
                    $keyPrefix,
                ),
                'uom_id' => $uomId,
                'supplier_id' => null,
                'harga_batas' => $this->maxDiscountPercent($row->percent_limit),
                'item_value' => $this->decimal($row->item_value),
                'tipe_pajak' => $this->mapTaxType($row->tax_type),
                'pajak' => $this->decimal($row->tax_value),
                'jumlah_kelipatan_gudang_besar' => (int) ($row->big_capacity ?: 0),
                'jumlah_jual_kategori_banyak' => (int) ($row->big_sell_qty ?: 0),
                'kode_merk' => $this->text($row->kd_merk) ?? '',
                'biaya' => $this->decimal($row->cost),
                'is_manufacture' => 0,
                'is_raw_material' => 0,
                'is_active' => 1,
                'deleted_at' => null,
            ];
            $this->countMissing($summary, [
                'merk kosong' => $payload['kode_merk'] === '',
                'HPP 0' => $costPrice == 0.0,
                'kategori V1 tidak ada (masuk Kategori Belum Ditentukan)' => ! isset($categoryMap[(string) $row->product_category_id]),
                'satuan kosong (diisi PCS)' => ! isset($uomMap[$this->uomKey($row->satuan)]),
            ]);

            $status = $this->rowStatus($existing, $payload);
            $summary[$status]++;

            if ($execute) {
                $batch[] = array_merge($payload, [
                    'created_at' => $existing->created_at ?? $timestamp,
                    'updated_at' => $timestamp,
                ]);

                if (count($batch) >= 500) {
                    $this->flushUpsertBatch('products', $batch, ['sku'], [
                        'name', 'coretax_code', 'product_category_id', 'cabang_id', 'cost_price', 'sell_price', 'description',
                        'uom_id', 'supplier_id', 'harga_batas', 'item_value', 'tipe_pajak', 'pajak',
                        'jumlah_kelipatan_gudang_besar', 'jumlah_jual_kategori_banyak', 'kode_merk', 'biaya',
                        'is_manufacture', 'is_raw_material', 'is_active', 'deleted_at', 'updated_at',
                    ]);
                    $batch = [];
                }

                continue;
            }

            $productState[$this->skuKey($sku)] = (object) array_merge($payload, [
                'id' => $existing->id ?? $nextVirtualId--,
                'created_at' => $existing->created_at ?? $timestamp,
            ]);
        }

        if ($execute && $batch) {
            $this->flushUpsertBatch('products', $batch, ['sku'], [
                'name', 'coretax_code', 'product_category_id', 'cabang_id', 'cost_price', 'sell_price', 'description',
                'uom_id', 'supplier_id', 'harga_batas', 'item_value', 'tipe_pajak', 'pajak',
                'jumlah_kelipatan_gudang_besar', 'jumlah_jual_kategori_banyak', 'kode_merk', 'biaya',
                'is_manufacture', 'is_raw_material', 'is_active', 'deleted_at', 'updated_at',
            ]);
        }

        if ($execute) {
            $productState = $this->buildProductState();
        }

        return [
            'summary' => $summary,
            'product_state' => $productState,
            'legacy_sku_map' => $legacySkuMap,
        ];
    }

    private function importStocks(array $source, ?int $warehouseId, bool $execute, int $limit, array $productState, array $legacySkuMap, array $place): array
    {
        if ($execute && ! $warehouseId) {
            throw new InvalidArgumentException('Gudang V2 untuk tempat stok V1 belum ada. Solusi: jalankan php artisan legacy:migrasi-v1 --execute (membuat gudang dari data V1) atau isi --warehouse_id.');
        }

        $summary = $this->emptyStepSummary();

        // 1. Saldo V1 dijumlah per produk V2 (kode V1 ganda / beda huruf besar-kecil = satu produk V2, satu baris stok).
        $stocks = [];
        foreach (DB::cursor($this->legacyStockSql($source, $place, $limit), $this->placeBindings($place)) as $row) {
            $summary['source_rows']++;

            $sku = $legacySkuMap[(string) $row->legacy_product_id] ?? $this->filledString($row->sku);
            $product = $sku ? ($productState[$this->skuKey($sku)] ?? null) : null;
            if (! $product) {
                $summary['skipped']++;
                continue;
            }

            // Nilai saldo awal memakai HPP baris V1 sumber ini (bukan HPP produk V2 yang bisa ditimpa sumber lain).
            $entry = $stocks[$product->id] ?? ['qty' => 0.0, 'min' => 0.0, 'legacy_ids' => [], 'value' => 0.0];
            $entry['qty'] += (float) $row->qty_available;
            $entry['value'] += (float) $row->qty_available * $this->costPrice($row);
            $entry['min'] = max($entry['min'], (float) $row->qty_min);
            $entry['legacy_ids'][] = (int) $row->legacy_product_id;
            $stocks[$product->id] = $entry;
        }

        $existingStocks = DB::table('inventory_stocks')
            ->select('id', 'product_id', 'qty_available', 'qty_reserved', 'qty_min', 'deleted_at')
            ->where('warehouse_id', (int) $warehouseId)
            ->whereNull('rak_id')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $liveReservedByProduct = [];
        $liveDeltaByProduct = [];
        if ($this->preserveV2) {
            if (Schema::hasTable('stock_reservations')) {
                $liveReservedByProduct = DB::table('stock_reservations')
                    ->where('warehouse_id', (int) $warehouseId)
                    ->whereNull('rak_id')
                    ->groupBy('product_id')
                    ->selectRaw('product_id, SUM(quantity) AS q')
                    ->pluck('q', 'product_id')
                    ->map(fn ($q) => (float) $q)
                    ->all();
            }
            $liveMovements = DB::table('stock_movements')
                ->where('warehouse_id', (int) $warehouseId)
                ->whereNull('rak_id')
                ->whereNull('deleted_at')
                ->whereNull('meta->legacy_opening')
                ->get(['product_id', 'type', 'quantity']);
            foreach ($liveMovements as $m) {
                $pid = (int) $m->product_id;
                $qty = (float) $m->quantity;
                if (in_array($m->type, StockMovement::IN_TYPES, true)) {
                    $liveDeltaByProduct[$pid] = ($liveDeltaByProduct[$pid] ?? 0.0) + $qty;
                } elseif (in_array($m->type, StockMovement::OUT_TYPES, true)) {
                    $liveDeltaByProduct[$pid] = ($liveDeltaByProduct[$pid] ?? 0.0) - $qty;
                }
            }
        }

        $duplicateRows = 0;
        $now = now();
        $write = [];
        foreach ($stocks as $productId => $entry) {
            $rows = $existingStocks->get($productId);
            $existing = $rows?->first();
            $duplicateRows += $rows ? $rows->count() - 1 : 0;
            $qtyAvailable = $entry['qty'] + ($liveDeltaByProduct[$productId] ?? 0.0);
            $qtyReserved = max(0.0, (float) ($liveReservedByProduct[$productId] ?? 0.0));
            $payload = ['qty_available' => $qtyAvailable, 'qty_reserved' => $qtyReserved, 'qty_min' => $entry['min'], 'deleted_at' => null];
            $summary[$this->rowStatus($existing, $payload)]++;
            $write[$productId] = [$existing, $payload];
        }
        if ($this->preserveV2) {
            $liveOnlyIds = array_diff(array_unique(array_merge(array_keys($liveDeltaByProduct), array_keys($liveReservedByProduct))), array_keys($stocks));
            foreach ($liveOnlyIds as $productId) {
                $rows = $existingStocks->get($productId);
                $existing = $rows?->first();
                $duplicateRows += $rows ? $rows->count() - 1 : 0;
                $payload = [
                    'qty_available' => (float) ($liveDeltaByProduct[$productId] ?? 0.0),
                    'qty_reserved' => max(0.0, (float) ($liveReservedByProduct[$productId] ?? 0.0)),
                    'qty_min' => (float) ($existing->qty_min ?? 0.0),
                    'deleted_at' => null,
                ];
                $summary[$this->rowStatus($existing, $payload)]++;
                $write[$productId] = [$existing, $payload];
            }
            if ($liveDeltaByProduct !== [] || $liveReservedByProduct !== []) {
                $summary['catatan'][] = sprintf(
                    'Mode --pertahankan-v2 (gudang id %d): %d produk memiliki mutasi V2 non-opening (delta dipertahankan) dan %d produk memiliki reservasi stok aktif (qty_reserved dipertahankan).',
                    $warehouseId, count($liveDeltaByProduct), count($liveReservedByProduct)
                );
            }
        }

        if ($duplicateRows > 0) {
            $summary['catatan'][] = "{$duplicateRows} baris stok V2 ganda (produk & gudang sama, tanpa rak) di gudang id {$warehouseId}: hanya baris pertama yang diisi saldo V1. "
                . 'Solusi: periksa dan nolkan/hapus baris ganda itu di V2 sebelum dipakai, agar stok tidak terhitung dua kali.';
        }

        $openingSummary = $this->emptyStepSummary();
        if (! $execute) {
            $summary['catatan'][] = "Mutasi saldo awal kartu stok {$place['type']} #{$place['id']} yang akan dibuat/diperbarui: " . count(array_filter($stocks, fn ($e) => $e['qty'] != 0.0)) . ' produk.';

            return $summary;
        }

        DB::transaction(function () use ($write, $stocks, $warehouseId, $now, $source, &$openingSummary): void {
            foreach ($write as $productId => [$existing, $payload]) {
                if ($existing) {
                    DB::table('inventory_stocks')->where('id', $existing->id)->update($payload + ['updated_at' => $now]);
                } else {
                    DB::table('inventory_stocks')->insert($payload + [
                        'product_id' => $productId,
                        'warehouse_id' => $warehouseId,
                        'rak_id' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            $openingSummary = $this->writeOpeningMovements($source, $warehouseId, $stocks, $now);
        });

        $summary['catatan'][] = sprintf(
            'Saldo awal kartu stok (gudang id %d): %d dibuat, %d diperbarui, %d tetap, %d dihapus karena saldo V1 kini 0.',
            $warehouseId, $openingSummary['created'], $openingSummary['updated'], $openingSummary['unchanged'], $openingSummary['skipped'],
        );

        return $summary;
    }

    /**
     * Satu mutasi stok per (produk, gudang) berisi saldo V1, supaya kartu stok V2 (yang hanya membaca stock_movements) menampilkan
     * saldo awal yang sama dengan inventory_stocks. Ditulis lewat DB::table + meta skip_stock_update sehingga
     * StockMovementObserver tidak menambah inventory_stocks lagi. Diulang = diperbarui di tempat, tidak ganda.
     */
    private function writeOpeningMovements(array $source, int $warehouseId, array $stocks, $now): array
    {
        $summary = $this->emptyStepSummary();
        $existing = DB::table('stock_movements')
            ->select('id', 'product_id', 'quantity', 'type', 'value', 'deleted_at')
            ->where('warehouse_id', $warehouseId)
            ->whereNull('rak_id')
            ->where('meta->legacy_opening', $source['name'])
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        foreach ($stocks as $productId => $entry) {
            $rows = $existing->pull($productId) ?? collect();
            $current = $rows->shift();
            if ($rows->isNotEmpty()) {
                DB::table('stock_movements')->whereIn('id', $rows->pluck('id'))->delete();
                $summary['skipped'] += $rows->count();
            }

            if ($entry['qty'] == 0.0) {
                if ($current) {
                    DB::table('stock_movements')->where('id', $current->id)->delete();
                    $summary['skipped']++;
                }
                continue;
            }

            $legacyIds = array_values(array_unique($entry['legacy_ids']));
            sort($legacyIds);
            $reference = LegacyV1MigrationService::docPrefix() . 'OPEN-' . $source['name'] . '-' . $legacyIds[0];
            $quantity = abs($entry['qty']);
            $values = [
                'type' => $entry['qty'] > 0 ? 'adjustment_in' : 'adjustment_out',
                'quantity' => $quantity,
                'value' => round(abs($entry['value']), 2),
            ];

            if ($current && ! $current->deleted_at && $current->type === $values['type']
                && ! $this->valuesDiffer($current->quantity, $values['quantity']) && ! $this->valuesDiffer($current->value, $values['value'])) {
                $summary['unchanged']++;
                continue;
            }

            $row = $values + [
                'date' => $now,
                'notes' => "Saldo awal migrasi V1 ({$source['label']}) {$reference}",
                'meta' => json_encode([
                    'skip_stock_update' => true,
                    'legacy_opening' => $source['name'],
                    'legacy_reference' => $reference,
                    'legacy_product_ids' => $legacyIds,
                ]),
                'deleted_at' => null,
                'updated_at' => $now,
            ];

            if ($current) {
                DB::table('stock_movements')->where('id', $current->id)->update($row);
                $summary['updated']++;
            } else {
                DB::table('stock_movements')->insert($row + [
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'rak_id' => null,
                    'created_at' => $now,
                ]);
                $summary['created']++;
            }
        }

        // Produk yang tidak lagi punya saldo V1 di sumber ini.
        foreach ($existing->flatten(1) as $stale) {
            DB::table('stock_movements')->where('id', $stale->id)->delete();
            $summary['skipped']++;
        }

        return $summary;
    }

    /**
     * Tempat stok V1 (inventories / product_stocks memakai place_type + place_id: store = tabel stores, warehouse = tabel warehouses)
     * yang memegang stok → gudang V2 hasil LegacyV1TargetResolver. $storeWarehouseId (opsi --warehouse_id) menimpa gudang tempat toko
     * bila sumber ini hanya memakai satu toko.
     *
     * @return array<string, array{place: array{type: string, id: int, store_id: ?int}, warehouse_id: ?int}>
     */
    private function stockTargets(string $sourceName, ?int $storeWarehouseId, bool $execute): array
    {
        $plan = $this->resolver()->plan($sourceName);
        if ($plan['errors']) {
            throw new InvalidArgumentException($plan['errors'][0][0] . ' Solusi: ' . $plan['errors'][0][1]);
        }
        $map = $this->resolver()->placeWarehouses($sourceName, $storeWarehouseId);
        $targets = [];
        foreach ($plan['places'] as $key => $place) {
            if (! $place['stock']) {
                continue;
            }
            $warehouseId = $map[$key] ?? null;
            if ($execute && ! $warehouseId) {
                throw new InvalidArgumentException("Gudang V2 untuk tempat stok V1 {$sourceName} {$key} belum ada. Solusi: jalankan php artisan legacy:migrasi-v1 --execute (membuat cabang/gudang dari data V1).");
            }
            $targets[$key] = ['place' => ['type' => $place['type'], 'id' => $place['id'], 'store_id' => $place['store_id']], 'warehouse_id' => $warehouseId];
        }

        return $targets;
    }

    /**
     * Saldo V1 satu tempat per baris produk. Produk per toko (dtm products.store_id): HPP diambil dari baris berkode sama milik toko
     * tempat itu (id terbesar), bila ada; selain itu dari baris yang dirujuk stoknya.
     */
    private function legacyStockSql(array $source, array $place, int $limit): string
    {
        $where = ' WHERE place_type = ? AND place_id = ?';
        $products = $this->legacyTable($source, 'products');
        $perStore = isset($this->legacyColumns($source, 'products')['store_id']) && ($place['store_id'] ?? null);
        $cost = $perStore
            ? 'COALESCE(c.real_cost, p.real_cost) AS real_cost, CASE WHEN c.id IS NULL THEN p.cost ELSE c.cost END AS cost, CASE WHEN c.id IS NULL THEN p.tax_type ELSE c.tax_type END AS tax_type, CASE WHEN c.id IS NULL THEN p.tax_value ELSE c.tax_value END AS tax_value'
            : 'p.real_cost, p.cost, p.tax_type, p.tax_value';

        return "SELECT p.id AS legacy_product_id, p.product_code AS sku, {$cost}, COALESCE(inv.qty_available, 0) AS qty_available, COALESCE(mins.qty_min, 0) AS qty_min "
            . "FROM {$products} p "
            . "LEFT JOIN (SELECT product_id, SUM(qty) AS qty_available FROM {$this->legacyTable($source, 'inventories')}{$where} GROUP BY product_id) inv ON inv.product_id = p.id "
            . "LEFT JOIN (SELECT product_id, MAX(min_qty) AS qty_min FROM {$this->legacyTable($source, 'product_stocks')}{$where} GROUP BY product_id) mins ON mins.product_id = p.id "
            . ($perStore ? "LEFT JOIN (SELECT product_code, MAX(id) AS id FROM {$products} WHERE store_id = " . (int) $place['store_id'] . " AND COALESCE(TRIM(product_code), '') <> '' GROUP BY product_code) sc ON sc.product_code = p.product_code "
                . "LEFT JOIN {$products} c ON c.id = sc.id " : '')
            . 'WHERE inv.product_id IS NOT NULL OR mins.product_id IS NOT NULL ORDER BY p.id' . $this->limitClause($limit);
    }

    private function placeBindings(array $place): array
    {
        return [$place['type'], $place['id'], $place['type'], $place['id']];
    }

    private function auditDuplicateCodes(array $source, string $tableSuffix, string $codeColumn, string $nameColumn, int $sampleLimit): array
    {
        $sql = "SELECT {$codeColumn} AS code, {$nameColumn} AS name FROM {$this->legacyTable($source, $tableSuffix)} WHERE COALESCE({$codeColumn}, '') <> '' ORDER BY {$codeColumn}";
        $duplicateCodes = 0;
        $conflictingDuplicates = 0;
        $samples = [];
        $activeCode = null;
        $bucket = [];

        foreach (DB::cursor($sql) as $row) {
            if ($activeCode !== null && $row->code !== $activeCode) {
                [$duplicateCodes, $conflictingDuplicates, $samples] = $this->finalizeDuplicateBucket(
                    $activeCode,
                    $bucket,
                    $duplicateCodes,
                    $conflictingDuplicates,
                    $samples,
                    $sampleLimit,
                );
                $bucket = [];
            }

            $activeCode = $row->code;
            $bucket[] = $row->name;
        }

        if ($activeCode !== null) {
            [$duplicateCodes, $conflictingDuplicates, $samples] = $this->finalizeDuplicateBucket(
                $activeCode,
                $bucket,
                $duplicateCodes,
                $conflictingDuplicates,
                $samples,
                $sampleLimit,
            );
        }

        return [
            'duplicate_codes' => $duplicateCodes,
            'conflicting_duplicates' => $conflictingDuplicates,
            'samples' => $samples,
        ];
    }

    private function auditOverlap(array $left, array $right, string $tableSuffix, string $codeColumn, string $nameColumn, int $sampleLimit): array
    {
        $sql = "SELECT a.{$codeColumn} AS code, a.{$nameColumn} AS left_name, b.{$nameColumn} AS right_name FROM {$this->legacyTable($left, $tableSuffix)} a INNER JOIN {$this->legacyTable($right, $tableSuffix)} b ON a.{$codeColumn} = b.{$codeColumn} WHERE COALESCE(a.{$codeColumn}, '') <> '' ORDER BY a.{$codeColumn}";
        $overlapCodes = 0;
        $nameConflicts = 0;
        $samples = [];
        $seenCodes = [];

        foreach (DB::cursor($sql) as $row) {
            if (isset($seenCodes[$row->code])) {
                continue;
            }

            $seenCodes[$row->code] = true;
            $overlapCodes++;

            if ($this->normalizeLabel($row->left_name) === $this->normalizeLabel($row->right_name)) {
                continue;
            }

            $nameConflicts++;

            if (count($samples) < $sampleLimit) {
                $samples[] = [
                    'code' => $row->code,
                    'left_name' => $row->left_name,
                    'right_name' => $row->right_name,
                ];
            }
        }

        return [
            'overlap_codes' => $overlapCodes,
            'name_conflicts' => $nameConflicts,
            'samples' => $samples,
        ];
    }

    private function countExistingTargetCodes(array $source, array $config): int
    {
        $sql = "SELECT COUNT(DISTINCT legacy.{$config['code_column']}) FROM {$this->legacyTable($source, $config['table'])} legacy INNER JOIN {$config['target_table']} target ON target.{$config['target_code_column']} = legacy.{$config['code_column']} WHERE COALESCE(legacy.{$config['code_column']}, '') <> ''";

        return $this->scalar($sql);
    }

    private function fetchStores(array $source): array
    {
        $stores = [];
        $sql = "SELECT id, store_code, store_name, status FROM {$this->legacyTable($source, 'stores')} ORDER BY id";

        foreach (DB::cursor($sql) as $row) {
            $stores[] = [
                'id' => $row->id,
                'code' => $row->store_code,
                'name' => $row->store_name,
                'status' => $row->status,
            ];
        }

        return $stores;
    }

    private function buildProductState(): array
    {
        return DB::table('products')->select([
            'id', 'sku', 'name', 'coretax_code', 'product_category_id', 'cabang_id', 'cost_price', 'sell_price',
            'description', 'uom_id', 'supplier_id', 'harga_batas', 'item_value', 'tipe_pajak',
            'pajak', 'jumlah_kelipatan_gudang_besar', 'jumlah_jual_kategori_banyak', 'kode_merk',
            'biaya', 'is_manufacture', 'is_raw_material', 'is_active', 'deleted_at', 'created_at',
        ])->get()->keyBy(fn ($row) => $this->skuKey($row->sku))->all();
    }

    private function ensureFallbackCategory(bool $execute): int
    {
        $existing = ProductCategory::withTrashed()->where('kode', LegacyV1MigrationService::docPrefix() . 'UNCAT')->first();
        if (! $existing) {
            $existing = ProductCategory::withTrashed()->where('name', 'Kategori Belum Ditentukan')->first();
        }

        if ($existing) {
            if ($execute && (! $this->keepExistingMaster || $existing->trashed())) {
                $existing->forceFill([
                    'name' => 'Kategori Belum Ditentukan',
                    'kode' => LegacyV1MigrationService::docPrefix() . 'UNCAT',
                    'kenaikan_harga' => 0,
                ]);
                if ($existing->trashed()) {
                    $existing->restore();
                }
                $existing->save();
            }

            return (int) $existing->id;
        }

        if (! $execute) {
            return -999001;
        }

        $category = ProductCategory::create([
            'name' => 'Kategori Belum Ditentukan',
            'kode' => LegacyV1MigrationService::docPrefix() . 'UNCAT',
            'kenaikan_harga' => 0,
        ]);

        return (int) $category->id;
    }

    private function ensureFallbackUom(bool $execute): int
    {
        $existing = UnitOfMeasure::withTrashed()->where('name', 'PCS')->orWhere('abbreviation', 'PCS')->first();

        if ($existing) {
            if ($execute && (! $this->keepExistingMaster || $existing->trashed())) {
                $existing->forceFill([
                    'name' => 'PCS',
                    'abbreviation' => 'PCS',
                ]);
                if ($existing->trashed()) {
                    $existing->restore();
                }
                $existing->save();
            }

            return (int) $existing->id;
        }

        if (! $execute) {
            return -999002;
        }

        $uom = UnitOfMeasure::create([
            'name' => 'PCS',
            'abbreviation' => 'PCS',
        ]);

        return (int) $uom->id;
    }

    private function flushUpsertBatch(string $table, array $batch, array $uniqueBy, array $updateColumns): void
    {
        DB::table($table)->upsert($batch, $uniqueBy, $updateColumns);
    }

    private function emptyStepSummary(): array
    {
        return [
            'source_rows' => 0,
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
        ];
    }

    private function resolveSource(string $sourceName): array
    {
        $sources = $this->supportedSources();

        if (! isset($sources[$sourceName])) {
            throw new InvalidArgumentException('Source legacy tidak dikenal. Gunakan: ' . implode(', ', array_keys($sources)) . '.');
        }

        return $sources[$sourceName];
    }

    private function normalizeSteps(?string $only): array
    {
        if (! $only) {
            return self::DEFAULT_STEPS;
        }

        $steps = array_values(array_filter(array_map('trim', explode(',', $only))));
        $allowed = array_flip(self::DEFAULT_STEPS);

        foreach ($steps as $step) {
            if (! isset($allowed[$step])) {
                throw new InvalidArgumentException("Langkah import tidak dikenali: {$step}");
            }
        }

        if (in_array('products', $steps, true)) {
            if (! in_array('categories', $steps, true)) {
                array_unshift($steps, 'categories');
            }
            if (! in_array('uoms', $steps, true)) {
                array_splice($steps, 1, 0, ['uoms']);
            }
        }

        return array_values(array_unique($steps));
    }

    private function generatedCode(string $sourceName, string $prefix, int|string $id): string
    {
        return strtoupper($prefix . '-' . str_replace('_', '-', $sourceName) . '-' . $id);
    }

    private function resolveEntityKey(string $baseCode, ?string $keyPrefix, int|string $rowId, array &$sequenceByCode): string
    {
        $candidate = $keyPrefix ? $keyPrefix . $baseCode : $baseCode;

        if (! $keyPrefix) {
            return $candidate;
        }

        $bucket = strtolower($candidate);
        $sequenceByCode[$bucket] = ($sequenceByCode[$bucket] ?? 0) + 1;
        $sequence = $sequenceByCode[$bucket];

        if ($sequence === 1) {
            return $candidate;
        }

        return $candidate . '-DUP' . $sequence . '-R' . $rowId;
    }

    private function mergeLegacyNote(?string $text, string $sourceName, string $keyName, string $originalCode, int|string $rowId, ?string $keyPrefix): ?string
    {
        if (! $keyPrefix) {
            return $text;
        }

        $note = sprintf('[legacy:%s %s=%s row_id=%s]', $sourceName, $keyName, $originalCode, $rowId);

        return $text ? trim($text . ' ' . $note) : $note;
    }

    /** Nilai kosong di V1 tetap kosong di V2 (tidak diisi '-' atau data karangan); jumlahnya dilaporkan sebagai "perlu dilengkapi". */
    private function customerPayload(object $row, string $code, string $originalCode, string $sourceName, ?string $keyPrefix): array
    {
        return [
            'code' => $code,
            'name' => $this->text($row->customer_name) ?: $code,
            'address' => $this->text($row->customer_address) ?? '',
            'phone' => $this->text($row->customer_hp) ?: $this->text($row->customer_phone) ?? '',
            'telephone' => $this->text($row->customer_phone) ?? '',
            'email' => $this->text($row->customer_email) ?? '',
            'perusahaan' => $this->text($row->customer_company) ?: $this->text($row->customer_name) ?: $code,
            'tipe' => $this->mapCustomerType($row->customer_type),
            'fax' => $this->text($row->customer_fax) ?? '',
            'isSpecial' => $this->mapFlag($row->customer_special),
            'tempo_kredit' => (int) $row->customer_tempo,
            'kredit_limit' => (int) round($this->decimal($row->customer_credit)),
            'tipe_pembayaran' => $this->mapPaymentType($row->customer_paytype),
            'nik_npwp' => $this->text($row->customer_nik) ?? '',
            'keterangan' => $this->mergeLegacyNote($this->text($row->customer_desc), $sourceName, 'customer_code', $originalCode, $row->id, $keyPrefix),
        ];
    }

    private function supplierPayload(object $row, string $code, string $originalCode, string $sourceName, ?string $keyPrefix): array
    {
        $name = $this->text($row->supplier_name);
        $company = $this->text($row->supplier_company);
        $contact = $this->text($row->supplier_contact);
        $note = $this->text($row->supplier_desc);
        // V2 hanya punya satu nama (perusahaan): bila V1 mengisi perusahaan, nama supplier V1 disimpan di kontak person / keterangan.
        $keepName = $company !== null && $name !== null && mb_strtoupper($name) !== mb_strtoupper($company);
        if ($keepName && $contact !== null) {
            $note = trim('Nama supplier V1: ' . $name . "\n" . ($note ?? ''));
        }

        return [
            'code' => $code,
            'perusahaan' => $company ?: $name ?: $code,
            'address' => $this->text($row->supplier_address) ?? '',
            'phone' => $this->text($row->supplier_phone) ?? '',
            'email' => $this->text($row->supplier_email) ?? '',
            'handphone' => $this->text($row->supplier_hp) ?? '',
            'fax' => $this->text($row->supplier_fax) ?? '',
            'npwp' => $this->text($row->supplier_npwp) ?? '',
            'tempo_hutang' => (int) $row->supplier_tempo,
            'kontak_person' => $contact ?? ($keepName ? $name : null),
            'keterangan' => $this->mergeLegacyNote($note, $sourceName, 'supplier_code', $originalCode, $row->id, $keyPrefix),
        ];
    }

    /** @param array<string, bool> $checks label => kosong? */
    private function countMissing(array &$summary, array $checks): void
    {
        foreach ($checks as $label => $missing) {
            $summary['perlu_dilengkapi'][$label] = ($summary['perlu_dilengkapi'][$label] ?? 0) + ($missing ? 1 : 0);
        }
    }

    private function mapCustomerType(?string $value): string
    {
        return strtoupper(trim((string) $value)) === 'PKP' ? 'PKP' : 'PRI';
    }

    private function mapPaymentType(?string $value): string
    {
        $normalized = strtoupper(trim((string) $value));

        return match ($normalized) {
            'CREDIT', 'KREDIT' => 'Kredit',
            'COD', 'CASH' => 'COD (Bayar Lunas)',
            default => 'Bebas',
        };
    }

    private function mapTaxType(?string $value): string
    {
        $normalized = strtoupper(trim((string) $value));

        return match ($normalized) {
            'INKLUSIF' => 'Inklusif',
            'EKSKLUSIF' => 'Eksklusif',
            default => 'Non Pajak',
        };
    }

    private function mapFlag(mixed $value): int
    {
        $normalized = strtoupper(trim((string) $value));
        return in_array($normalized, ['Y', 'YES', 'YA', '1', 'TRUE'], true) ? 1 : 0;
    }

    private function scalar(string $sql): int
    {
        return (int) DB::scalar($sql);
    }

    private function legacyTable(array $source, string $tableSuffix): string
    {
        return sprintf('`%s`.`%s_%s`', $source['database'], $source['prefix'], $tableSuffix);
    }

    private function legacyColumns(array $source, string $tableSuffix): array
    {
        $cacheKey = $source['name'] . ':' . $tableSuffix;

        if (isset($this->legacyColumnCache[$cacheKey])) {
            return $this->legacyColumnCache[$cacheKey];
        }

        $tableName = $source['prefix'] . '_' . $tableSuffix;
        $columns = array_map(
            fn ($row) => $row->name,
            DB::select(
                'SELECT COLUMN_NAME AS name FROM information_schema.columns WHERE table_schema = ? AND table_name = ?',
                [$source['database'], $tableName],
            )
        );

        return $this->legacyColumnCache[$cacheKey] = array_fill_keys($columns, true);
    }

    private function filledString(mixed $value): ?string
    {
        $string = trim((string) $value);
        return $string === '' ? null : $string;
    }

    /** Teks V1 disimpan ter-encode HTML (&amp;, &quot;, ...) oleh aplikasi lama; dikembalikan ke karakter aslinya. */
    private function text(mixed $value): ?string
    {
        return $this->filledString(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Kunci SKU sama dengan aturan unik MySQL (tidak membedakan huruf besar/kecil). */
    private function skuKey(mixed $sku): string
    {
        return mb_strtoupper(trim((string) $sku));
    }

    /** Satuan dibedakan persis seperti di V1 (hanya huruf besar/kecil & spasi tepi diabaikan); tidak ada penggabungan sinonim. */
    private function uomKey(mixed $value): string
    {
        return mb_strtoupper((string) $this->text($value));
    }

    /**
     * HPP V2 (tanpa PPN, sama dengan penerimaan barang V2 yang memisahkan PPN Masukan) dari baris produk V1 sumbernya.
     * V1 `cost` = HPP rata-rata setelah diskon beli (sales_detail.cost = products.cost saat jual); `real_cost` = harga beli kotor
     * terakhir, dipakai hanya bila cost 0. Produk V1 bertipe pajak Inklusif menyimpan HPP termasuk PPN: dibagi (1 + tax_value/100),
     * rumus yang sama dengan sales_detail.net_cost V1. Non Pajak / Eksklusif dipakai apa adanya.
     */
    private function costPrice(object $row): float
    {
        $cost = $this->decimal($row->cost);
        $cost = $cost != 0.0 ? $cost : $this->decimal($row->real_cost); // "0.00" dari MySQL adalah string truthy di PHP
        $rate = (float) ($row->tax_value ?? 0);

        return $this->mapTaxType($row->tax_type ?? null) === 'Inklusif' && $rate > 0 ? round($cost / (1 + $rate / 100), 2) : $cost;
    }

    /**
     * percent_limit V1 = harga jual minimum dalam persen harga jual (limit_price × percent_limit / 100; 100 = tanpa diskon).
     * V2 harga_batas 0–100 = diskon maksimal (%), 0 = tanpa diskon (ProductPriceLimitation), jadi harga_batas = 100 − percent_limit.
     */
    private function maxDiscountPercent(mixed $percentLimit): float
    {
        return round(max(0.0, min(100.0, 100.0 - (float) $percentLimit)), 2);
    }

    private function resolver(): LegacyV1TargetResolver
    {
        return $this->resolver ??= app(LegacyV1TargetResolver::class);
    }

    /** Urutan baris produk V1: per kode, baris pemenang (memegang stok, lalu id terbesar) paling akhir. */
    private function winnerOrder(array $source): string
    {
        return "ORDER BY EXISTS (SELECT 1 FROM {$this->legacyTable($source, 'inventories')} i WHERE i.product_id = p.id AND i.qty <> 0), p.id";
    }

    /**
     * Id baris produk V1 yang menjadi data master V2 per kode (aturan yang sama dengan importProducts).
     *
     * @return array<string, int> kode (huruf besar) → id baris V1
     */
    public function productWinnerIds(string $sourceName): array
    {
        $source = $this->resolveSource($sourceName);
        $out = [];
        foreach (DB::cursor("SELECT p.id, p.product_code FROM {$this->legacyTable($source, 'products')} p " . $this->winnerOrder($source)) as $row) {
            $out[$this->skuKey($this->filledString($row->product_code) ?: $this->generatedCode($source['name'], 'PRD', $row->id))] = (int) $row->id;
        }

        return $out;
    }

    /** @return list<string> kode produk dengan beberapa baris yang isinya berbeda */
    private function productVariantCodes(array $source): array
    {
        return array_map(fn ($r) => (string) $r->code, DB::select("SELECT UPPER(TRIM(product_code)) AS code FROM {$this->legacyTable($source, 'products')}
            WHERE COALESCE(TRIM(product_code), '') <> '' GROUP BY UPPER(TRIM(product_code))
            HAVING COUNT(DISTINCT CONCAT_WS('|', product_name, limit_price, tax_type, tax_value, percent_limit, cost)) > 1 ORDER BY 1"));
    }

    /**
     * Cabang yang memakai setiap kode, atas semua sumber V1: baris dengan store_id (produk dtm) → cabang toko itu; baris tanpa
     * store_id (produk knr, customer, supplier) → semua cabang toko yang dipakai sumbernya. Satu cabang = milik cabang itu, lebih = NULL.
     *
     * @return array<string, array<string, ?int>> kode → [kode cabang → id cabang]
     */
    private function codeCabangs(string $tableSuffix, string $codeColumn): array
    {
        $codes = [];
        foreach ($this->supportedSources() as $other) {
            if (! DB::scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$other['database'], $other['prefix'] . '_' . $tableSuffix])) {
                continue;
            }
            $ids = $this->resolver()->storeCabangs($other['name']);
            $keys = $this->resolver()->storeCabangKeys($other['name']);
            $all = [];
            foreach ($keys as $storeId => $key) {
                $all[$key] = $ids[$storeId];
            }
            $byStore = isset($this->legacyColumns($other, $tableSuffix)['store_id']);
            foreach (DB::cursor("SELECT DISTINCT UPPER(TRIM({$codeColumn})) AS code, " . ($byStore ? 'store_id' : '0') . " AS store_id FROM {$this->legacyTable($other, $tableSuffix)}") as $row) {
                $code = $this->skuKey((string) $row->code);
                $storeId = (int) $row->store_id;
                $codes[$code] = ($codes[$code] ?? []) + (isset($keys[$storeId]) ? [$keys[$storeId] => $ids[$storeId]] : $all);
            }
        }

        return $codes;
    }

    /** cabang_id V2 data berkode ini: cabang satu-satunya pemakai kode (opsi --cabang_id menimpanya), NULL bila dipakai beberapa cabang. */
    private function visibleCabang(array $visible, string $code, ?int $cabangOption, ?array $source = null): ?int
    {
        // Kode buatan (kode V1 kosong) hanya ada di sumbernya: dipakai semua cabang toko sumber itu.
        $cabangs = $visible[$this->skuKey($code)] ?? ($source ? array_unique($this->resolver()->storeCabangs($source['name'])) : []);

        return count($cabangs) === 1 ? ($cabangOption ?: reset($cabangs)) : null;
    }

    private function decimal(mixed $value): float
    {
        return round((float) ($value ?: 0), 2);
    }

    private function normalizeLabel(mixed $value): string
    {
        $normalized = strtoupper((string) $value);
        $normalized = preg_replace('/\b(PT|CV|TBK)\b/u', '', $normalized);
        $normalized = preg_replace('/[^A-Z0-9]+/u', '', $normalized);
        return trim((string) $normalized);
    }

    private function uomAbbreviation(string $name): string
    {
        $abbreviation = strtoupper(preg_replace('/\s+/', ' ', trim($name)));
        return substr($abbreviation, 0, 20) ?: 'PCS';
    }

    private function modelStatus(mixed $existing, array $payload): string
    {
        if (! $existing) {
            return 'created';
        }

        if ($existing->deleted_at ?? null) {
            return 'updated';
        }

        foreach ($payload as $column => $value) {
            if ($this->valuesDiffer($existing->{$column} ?? null, $value)) {
                return 'updated';
            }
        }

        return 'unchanged';
    }

    private function rowStatus(mixed $existing, array $payload): string
    {
        if (! $existing) {
            return 'created';
        }

        if ($existing->deleted_at ?? null) {
            return 'updated';
        }

        foreach ($payload as $column => $value) {
            if ($this->valuesDiffer($existing->{$column} ?? null, $value)) {
                return 'updated';
            }
        }

        return 'unchanged';
    }

    private function valuesDiffer(mixed $current, mixed $incoming): bool
    {
        if ($current === null || $incoming === null) {
            return $current !== $incoming;
        }

        if (is_numeric($current) && is_numeric($incoming)) {
            return round((float) $current, 4) !== round((float) $incoming, 4);
        }

        return trim((string) $current) !== trim((string) $incoming);
    }

    private function limitClause(int $limit): string
    {
        return $limit > 0 ? ' LIMIT ' . $limit : '';
    }

    private function finalizeDuplicateBucket(
        string $code,
        array $names,
        int $duplicateCodes,
        int $conflictingDuplicates,
        array $samples,
        int $sampleLimit,
    ): array {
        if (count($names) <= 1) {
            return [$duplicateCodes, $conflictingDuplicates, $samples];
        }

        $duplicateCodes++;
        $normalized = array_values(array_unique(array_filter(array_map(fn ($name) => $this->normalizeLabel($name), $names))));

        if (count($normalized) > 1) {
            $conflictingDuplicates++;

            if (count($samples) < $sampleLimit) {
                $samples[] = [
                    'code' => $code,
                    'names' => implode(' | ', array_slice(array_values(array_unique(array_map(fn ($name) => trim((string) $name), $names))), 0, 3)),
                ];
            }
        }

        return [$duplicateCodes, $conflictingDuplicates, $samples];
    }
}