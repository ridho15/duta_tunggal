<?php

namespace App\Models;

use App\Traits\LogsGlobalActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class Product extends Model
{
    use SoftDeletes, HasFactory, LogsGlobalActivity;
    protected $table = 'products';
    protected $fillable = [
        'name', // Nama Product
        'sku', // Kode
        'coretax_code', // Kode Barang/Jasa Coretax (6 digit), kosong = 000000 saat ekspor Faktur Pajak
        'product_category_id',
        'cabang_id',
        'cost_price', // HPP rata-rata bergerak (Rp.) — diperbarui otomatis saat barang pembelian masuk
        'last_purchase_price', // Referensi harga beli terakhir (Rp.), BUKAN HPP
        'last_purchase_at',
        'sell_price', // Harga jual (Rp.)
        'biaya',
        'harga_batas',
        'tipe_pajak',
        'pajak',
        'jumlah_kelipatan_gudang_besar',
        'jumlah_jual_kategori_banyak',
        'kode_merk',
        'description',
        'uom_id', // Satuan
        'is_manufacture',
        'is_raw_material',
        'inventory_coa_id',
        'sales_coa_id',
        'sales_return_coa_id',
        'sales_discount_coa_id',
        'goods_delivery_coa_id',
        'cogs_coa_id',
        'purchase_return_coa_id',
        'unbilled_purchase_coa_id',
        'temporary_procurement_coa_id',
        'manufacturing_labor_coa_id',
        'manufacturing_overhead_coa_id',
        'is_active',
    ];

    protected $casts = [
        'is_manufacture' => 'boolean',
        'is_raw_material' => 'boolean',
        'is_active' => 'boolean',
        'cost_price' => 'decimal:4',
        'last_purchase_price' => 'decimal:2',
        'last_purchase_at' => 'date',
        'sell_price' => 'decimal:2',
        'harga_batas' => 'float',
        'biaya' => 'decimal:2',
        'pajak' => 'decimal:2',
    ];

    public function getCodeAttribute(): ?string
    {
        return $this->attributes['code'] ?? $this->attributes['sku'] ?? null;
    }

    public static function productCoaFields(): array
    {
        return [
            'inventory_coa_id',
            'sales_coa_id',
            'sales_return_coa_id',
            'sales_discount_coa_id',
            'goods_delivery_coa_id',
            'cogs_coa_id',
            'purchase_return_coa_id',
            'unbilled_purchase_coa_id',
            'temporary_procurement_coa_id',
            'manufacturing_labor_coa_id',
            'manufacturing_overhead_coa_id',
        ];
    }

    public static function resolveDefaultProductCoaCodes(string $field, bool $isManufacture = false, bool $isRawMaterial = false): array
    {
        $productDefaults = config('coa.product', []);

        if ($field === 'inventory_coa_id') {
            if ($isRawMaterial) {
                return $productDefaults['inventory_coa_id']['raw_material'] ?? [];
            }

            if ($isManufacture) {
                return $productDefaults['inventory_coa_id']['manufacture'] ?? [];
            }

            return $productDefaults['inventory_coa_id']['standard'] ?? [];
        }

        return $productDefaults[$field] ?? [];
    }

    public static function resolveDefaultProductCoaId(string $field, bool $isManufacture = false, bool $isRawMaterial = false): ?int
    {
        foreach (self::resolveDefaultProductCoaCodes($field, $isManufacture, $isRawMaterial) as $code) {
            $coa = ChartOfAccount::where('code', $code)->first();

            if ($coa && $coa->isLeaf()) {
                return $coa->id;
            }
        }

        return null;
    }

    public static function resolveDefaultProductCoaMap(bool $isManufacture = false, bool $isRawMaterial = false): array
    {
        $defaults = [];

        foreach (self::productCoaFields() as $field) {
            $defaults[$field] = self::resolveDefaultProductCoaId($field, $isManufacture, $isRawMaterial);
        }

        return $defaults;
    }

    // Scopes for active/inactive products
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeInactive($query)
    {
        return $query->where('is_active', false);
    }

    /** @param  int|int[]|null  $cabangId  satu cabang atau daftar cabang penugasan user */
    public function scopeForCabang(Builder $query, int|array|null $cabangId): Builder
    {
        $ids = array_filter((array) $cabangId);
        if (! $ids) {
            return $query;
        }

        return $query->where(function (Builder $branchQuery) use ($ids) {
            $branchQuery->whereIn('cabang_id', $ids)
                ->orWhereNull('cabang_id');
        });
    }

    public function suppliers()
    {
        return $this->belongsToMany(Supplier::class, 'product_supplier')
            ->withPivot('supplier_price')
            ->withTimestamps()
            ->withCasts([
                'supplier_price' => 'decimal:2'
            ]);
    }

    public function unitConversions()
    {
        return $this->hasMany(ProductUnitConversion::class, 'product_id');
    }

    public function productCategory()
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id')->withDefault();
    }

    public function cabang()
    {
        return $this->belongsTo(Cabang::class, 'cabang_id')->withDefault();
    }

    public function uom()
    {
        return $this->belongsTo(UnitOfMeasure::class, 'uom_id')->withDefault();
    }

    public function unit()
    {
        return $this->uom();
    }

    public function unitOfMeasure()
    {
        return $this->uom();
    }

    public function inventoryCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'inventory_coa_id')->withDefault();
    }

    public function salesCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'sales_coa_id')->withDefault();
    }

    public function salesReturnCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'sales_return_coa_id')->withDefault();
    }

    public function salesDiscountCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'sales_discount_coa_id')->withDefault();
    }

    public function goodsDeliveryCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'goods_delivery_coa_id')->withDefault();
    }

    public function cogsCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'cogs_coa_id')->withDefault();
    }

    public function purchaseReturnCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'purchase_return_coa_id')->withDefault();
    }

    public function unbilledPurchaseCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'unbilled_purchase_coa_id')->withDefault();
    }

    public function temporaryProcurementCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'temporary_procurement_coa_id')->withDefault();
    }

    public function manufacturingLaborCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'manufacturing_labor_coa_id')->withDefault();
    }

    public function manufacturingOverheadCoa()
    {
        return $this->belongsTo(ChartOfAccount::class, 'manufacturing_overhead_coa_id')->withDefault();
    }

    public function resolveInventoryCoaOrDefault(): ?ChartOfAccount
    {
        return $this->resolveCoaRelationOrDefault('inventoryCoa', self::resolveDefaultProductCoaCodes('inventory_coa_id', (bool) $this->is_manufacture, (bool) $this->is_raw_material));
    }

    public function resolveUnbilledPurchaseCoaOrDefault(): ?ChartOfAccount
    {
        return $this->resolveCoaRelationOrDefault('unbilledPurchaseCoa', self::resolveDefaultProductCoaCodes('unbilled_purchase_coa_id'));
    }

    public function resolveTemporaryProcurementCoaOrDefault(): ?ChartOfAccount
    {
        return $this->resolveCoaRelationOrDefault('temporaryProcurementCoa', self::resolveDefaultProductCoaCodes('temporary_procurement_coa_id'));
    }

    public function resolveCogsCoaOrDefault(): ?ChartOfAccount
    {
        return $this->resolveCoaRelationOrDefault('cogsCoa', self::resolveDefaultProductCoaCodes('cogs_coa_id'));
    }

    public function resolveGoodsDeliveryCoaOrDefault(): ?ChartOfAccount
    {
        return $this->resolveCoaRelationOrDefault('goodsDeliveryCoa', self::resolveDefaultProductCoaCodes('goods_delivery_coa_id'));
    }

    public function resolvePurchaseReturnCoaOrDefault(): ?ChartOfAccount
    {
        return $this->resolveCoaRelationOrDefault('purchaseReturnCoa', self::resolveDefaultProductCoaCodes('purchase_return_coa_id'));
    }

    public function resolveManufacturingLaborCoaOrDefault(): ?ChartOfAccount
    {
        return $this->resolveCoaRelationOrDefault('manufacturingLaborCoa', self::resolveDefaultProductCoaCodes('manufacturing_labor_coa_id'));
    }

    public function resolveManufacturingOverheadCoaOrDefault(): ?ChartOfAccount
    {
        return $this->resolveCoaRelationOrDefault('manufacturingOverheadCoa', self::resolveDefaultProductCoaCodes('manufacturing_overhead_coa_id'));
    }

    protected function resolveCoaRelationOrDefault(string $relation, array $fallbackCodes): ?ChartOfAccount
    {
        $coa = $this->{$relation};

        if ($coa && $coa->exists && $coa->id) {
            return $coa;
        }

        foreach ($fallbackCodes as $code) {
            $fallback = ChartOfAccount::where('code', $code)->first();

            if ($fallback?->id) {
                return $fallback;
            }
        }

        return null;
    }

    public function stockMovement()
    {
        return $this->hasMany(StockMovement::class, 'product_id');
    }

    public function inventoryStock()
    {
        return $this->hasMany(InventoryStock::class, 'product_id');
    }

    public function inventoryStocks()
    {
        return $this->inventoryStock();
    }

    public function purchaseReceiptItem()
    {
        return $this->hasMany(PurchaseReceiptItem::class, 'product_id');
    }

    public function purchaseOrderItem()
    {
        return $this->hasMany(PurchaseOrderItem::class, 'product_id');
    }

    public function billOfMaterial()
    {
        return $this->hasMany(BillOfMaterial::class, 'product_id');
    }

    public function billOfMaterialItem()
    {
        return $this->hasMany(BillOfMaterialItem::class, 'product_id');
    }

    public function assets()
    {
        return $this->hasMany(Asset::class, 'product_id');
    }

    public static function resolveDefaultInventoryCoaId(bool $isManufacture = false, bool $isRawMaterial = false): ?int
    {
        return self::resolveDefaultProductCoaId('inventory_coa_id', $isManufacture, $isRawMaterial);
    }

    public function saleOrderItems()
    {
        return $this->hasMany(SaleOrderItem::class, 'product_id');
    }

    public function deliveryOrderItems()
    {
        return $this->hasMany(DeliveryOrderItem::class, 'product_id');
    }

    public function quotationItems()
    {
        return $this->hasMany(QuotationItem::class, 'product_id');
    }

    /**
     * Cek apakah produk memiliki relasi atau transaksi aktif yang memblokir penghapusan.
     *
     * @return array<int, string>
     */
    public function getDeletionBlockers(): array
    {
        $blockers = [];

        $hasStock = $this->inventoryStock()
            ->where(function ($q) {
                $q->where('qty_available', '>', 0)
                    ->orWhere('qty_reserved', '>', 0);
            })->exists();

        if ($hasStock) {
            $blockers[] = 'masih memiliki saldo stok fisik atau stok terpesan di gudang';
        }

        $hasActiveSales = $this->saleOrderItems()
            ->whereHas('saleOrder', function ($q) {
                $q->whereIn('status', ['draft', 'approved', 'process', 'partially_delivered']);
            })->exists();

        if ($hasActiveSales) {
            $blockers[] = 'tercantum dalam pesanan penjualan (Sales Order) yang masih aktif';
        }

        $hasActivePurchases = $this->purchaseOrderItem()
            ->whereHas('purchaseOrder', function ($q) {
                $q->whereIn('status', ['draft', 'approved', 'process']);
            })->exists();

        if ($hasActivePurchases) {
            $blockers[] = 'tercantum dalam pesanan pembelian (Purchase Order) yang masih aktif';
        }

        if ($this->billOfMaterial()->exists() || $this->billOfMaterialItem()->exists()) {
            $blockers[] = 'digunakan dalam formula perakitan atau Bill of Materials (BOM)';
        }

        return $blockers;
    }

    protected static function booted()
    {
        static::addGlobalScope('product_cabang', function (Builder $builder) {
            $user = Auth::user();

            if (! $user || ! $user->cabang_id) {
                return;
            }

            $manageType = $user->manage_type ?? [];
            if (is_array($manageType) && in_array('all', $manageType)) {
                return;
            }

            $builder->forCabang($user->cabangIds());
        });

        static::saving(function (self $product) {
            $current = trim((string) $product->coretax_code);
            if (($current === '' || $current === '000000') && $product->product_category_id) {
                $catCode = ProductCategory::withoutGlobalScopes()
                    ->whereKey($product->product_category_id)
                    ->value('coretax_code');
                if (preg_match('/^\d{6}$/', (string) $catCode) && $catCode !== '000000') {
                    $product->coretax_code = $catCode;
                }
            }
        });

        static::deleting(function ($product) {
            if ($product->isForceDeleting()) {
                $product->purchaseOrderItem()->forceDelete();
                $product->inventoryStock()->forceDelete();
            } else {
                $product->purchaseOrderItem()->delete();
                $product->inventoryStock()->delete();
            }
        });

        static::restoring(function ($product) {
            $product->purchaseOrderItem()->restore();
            $product->inventoryStock()->restore();
        });

        static::created(function ($product) {
            $warehouses = \App\Models\Warehouse::all();
            foreach ($warehouses as $warehouse) {
                \App\Models\InventoryStock::create([
                    'product_id' => $product->id,
                    'warehouse_id' => $warehouse->id,
                    'qty_available' => 0,
                    'qty_reserved' => 0,
                    'qty_min' => 0,
                    'rak_id' => null,
                ]);
            }
        });
    }
}
