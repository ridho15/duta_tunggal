<?php

namespace App\Http\Controllers\Penjualan;

use App\Helpers\MoneyHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\HelperController;
use App\Models\Cabang;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SaleOrder;
use App\Models\SaleOrderItem;
use App\Models\User;
use App\Services\ApprovalControlService;
use App\Services\CreditValidationService;
use App\Services\SaleOrderCashierVerification;
use App\Support\MenuAccess;
use App\Services\SaleOrderDeliveryProgress;
use App\Services\SalesOrderService;
use App\Support\CurrencyConversionResolver;
use App\Support\CustomerPicker;
use App\Support\ProductPriceLimitation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SaleOrderController extends Controller
{
    protected SalesOrderService $salesOrderService;

    protected CreditValidationService $creditValidationService;

    protected ApprovalControlService $approvalControlService;

    protected SaleOrderDeliveryProgress $deliveryProgressService;

    protected SaleOrderCashierVerification $cashierVerificationService;

    public function __construct(
        SalesOrderService $salesOrderService,
        CreditValidationService $creditValidationService,
        ApprovalControlService $approvalControlService,
        SaleOrderDeliveryProgress $deliveryProgressService,
        SaleOrderCashierVerification $cashierVerificationService
    ) {
        $this->salesOrderService = $salesOrderService;
        $this->creditValidationService = $creditValidationService;
        $this->approvalControlService = $approvalControlService;
        $this->deliveryProgressService = $deliveryProgressService;
        $this->cashierVerificationService = $cashierVerificationService;
    }

    /**
     * Tampilan Daftar Pesanan Penjualan (Mockup B1_SO-List.html).
     */
    public function index(Request $request): View
    {
        $user = Auth::user();
        $cabangId = $user?->cabang_id;
        $canAccessAll = is_array($user?->manage_type) && in_array('all', $user->manage_type);

        // Default 'semua' (Ko Handy 27 Nov 2026): SO yang sudah dibuatkan DO keluar dari 'Perlu tindakan' sehingga terkesan hilang.
        $activeTab = $request->query('tab', 'semua');
        $search = trim((string) $request->query('search', ''));
        $dateFilter = $request->query('date');
        $salesFilter = $request->query('sales');
        // Filter status lengkap (Ko Handy 27 Nov 2026) — termasuk Ditolak & Dibatalkan yang tidak punya tab sendiri
        $statusFilter = array_key_exists((string) $request->query('status'), SaleOrder::STATUS_LABELS) ? (string) $request->query('status') : null;

        // Base query with cabang scoping
        $baseQuery = SaleOrder::query();
        if (! $canAccessAll && $cabangId) {
            $baseQuery->whereIn('cabang_id', $user->cabangIds());
        }

        // Hitung count per tab filter secara efisien
        $counts = [
            'perlu_tindakan' => (clone $baseQuery)->where(function ($q) {
                $q->whereIn('status', ['draft', 'request_approve', 'reject'])
                    ->orWhere(function ($sub) {
                        $sub->whereIn('status', ['approved', 'confirmed', 'partially_delivered'])
                            ->whereHas('saleOrderItem', function ($items) {
                                $items->whereRaw(SaleOrderDeliveryProgress::availableQuantitySql('sale_order_items').' > 0');
                            });
                    });
            })->count(),
            'draft' => (clone $baseQuery)->where('status', 'draft')->count(),
            'menunggu_approve' => (clone $baseQuery)->where('status', 'request_approve')->count(),
            'dalam_proses' => (clone $baseQuery)->whereIn('status', ['approved', 'confirmed', 'partially_delivered', 'received'])->count(),
            'selesai' => (clone $baseQuery)->whereIn('status', ['completed', 'closed'])->count(),
            'semua' => (clone $baseQuery)->count(),
        ];

        // Filter query menurut tab yang aktif. Saat MENCARI, semua status ikut dicari agar nomor SO selalu ketemu.
        $query = clone $baseQuery;
        $searchAllTabs = ($search !== '' || $statusFilter !== null) && $activeTab !== 'semua';
        match ($searchAllTabs ? 'semua' : $activeTab) {
            'draft' => $query->where('status', 'draft'),
            'menunggu_approve' => $query->where('status', 'request_approve'),
            'dalam_proses' => $query->whereIn('status', ['approved', 'confirmed', 'partially_delivered', 'received']),
            'selesai' => $query->whereIn('status', ['completed', 'closed']),
            'semua' => $query,
            default => $query->where(function ($q) {
                $q->whereIn('status', ['draft', 'request_approve', 'reject'])
                    ->orWhere(function ($sub) {
                        $sub->whereIn('status', ['approved', 'confirmed', 'partially_delivered'])
                            ->whereHas('saleOrderItem', function ($items) {
                                $items->whereRaw(SaleOrderDeliveryProgress::availableQuantitySql('sale_order_items').' > 0');
                            });
                    });
            }),
        };

        // Pencarian nomor SO, customer, atau nama produk
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('so_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($c) use ($search) {
                        $c->where('name', 'like', "%{$search}%")
                            ->orWhere('perusahaan', 'like', "%{$search}%");
                    })
                    ->orWhereHas('saleOrderItem.product', function ($p) use ($search) {
                        $p->where('name', 'like', "%{$search}%")
                            ->orWhere('sku', 'like', "%{$search}%");
                    });
            });
        }

        if ($statusFilter !== null) {
            $query->where('status', $statusFilter);
        }

        // Filter Sales Creator
        if ($salesFilter && $salesFilter !== 'semua') {
            $query->where('created_by', (int) $salesFilter);
        }

        // Filter Tanggal / Bulan
        if ($dateFilter) {
            $query->whereYear('order_date', substr($dateFilter, 0, 4))
                ->whereMonth('order_date', substr($dateFilter, 5, 2));
        }

        $saleOrders = $query->with(['customer', 'createdBy', 'saleOrderItem.product', 'deliveryOrder:delivery_orders.id,do_number,status'])
            // Untuk tombol "Selesai" (Ko Handy 21 Nov): jumlah DO yang sudah dikirim (ber-SJ) dan yang masih diproses.
            ->withCount([
                'deliveryOrder as shipped_do_count' => fn ($q) => $q->whereIn('delivery_orders.status', \App\Models\DeliveryOrder::DELIVERED_STATUSES),
                'deliveryOrder as pending_do_count' => fn ($q) => $q->whereNotIn('delivery_orders.status', array_merge(\App\Models\DeliveryOrder::DELIVERED_STATUSES, ['closed', 'reject'])),
            ])
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        // Hitung progres pengiriman secara efisien untuk seluruh SO di halaman ini
        $progressSummary = $this->deliveryProgressService->forSaleOrders($saleOrders->pluck('id'));

        // Invoice aktif per SO di halaman ini: SO ber-invoice menampilkan "Lihat Invoice", bukan "Buat Invoice".
        $soIdSql = \App\Models\Invoice::saleOrderIdSql();
        $invoiceBySo = \App\Models\Invoice::query()
            ->whereIn(DB::raw($soIdSql), $saleOrders->pluck('id'))
            ->where('status', '!=', 'cancelled')
            ->selectRaw("{$soIdSql} as so_id, MAX(id) as invoice_id")
            ->groupBy(DB::raw($soIdSql))
            ->pluck('invoice_id', 'so_id');

        // Ambil daftar sales yang aktif untuk filter dropdown
        $creatorIds = SaleOrder::query()->distinct()->whereNotNull('created_by')->pluck('created_by');
        $salesUsers = User::query()
            ->whereIn('id', $creatorIds)
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('penjualan.so.index', [
            'saleOrders' => $saleOrders,
            'counts' => $counts,
            'activeTab' => $activeTab,
            'search' => $search,
            'searchAllTabs' => $searchAllTabs,
            'statusFilter' => $statusFilter,
            'dateFilter' => $dateFilter,
            'salesFilter' => $salesFilter,
            'salesUsers' => $salesUsers,
            'progressSummary' => $progressSummary,
            'invoiceBySo' => $invoiceBySo,
            'cabangNama' => $user?->cabang?->nama ?? 'Semua Cabang',
        ]);
    }

    /**
     * Form Buat SO Baru (Mockup E3_SO-Form.html).
     */
    public function create(Request $request): View
    {
        $user = Auth::user();
        $canAccessAll = is_array($user?->manage_type) && in_array('all', $user->manage_type);

        $cabangs = Cabang::query()
            ->when(! $canAccessAll && $user?->cabang_id, fn ($q) => $q->whereIn('id', $user->cabangIds()))
            ->orderBy('kode')
            ->get(['id', 'kode', 'nama']);

        $currencies = Currency::query()->orderBy('name')->get();
        $defaultCurrencyId = CurrencyConversionResolver::resolveCurrencyIdByCode('IDR')
            ?? Currency::query()->orderBy('id')->value('id');

        // Payload halaman hanya berisi produk yang sudah dipilih (item quotation / input lama); sisanya dicari lewat AJAX (searchProducts).
        $selectedQuotationId = $request->query('quotation_id');

        // "Salin ke SO Baru" dari SO yang ditolak/dibatalkan: isi ulang customer, pengiriman, barang, harga, diskon, pajak, ongkir.
        $copyFrom = $request->query('copy_from')
            ? SaleOrder::query()->with('saleOrderItem')->whereIn('status', ['reject', 'canceled'])->find($request->query('copy_from'))
            : null;

        $prefillCustomerId = old('customer_id')
            ?: ($selectedQuotationId ? Quotation::whereKey($selectedQuotationId)->value('customer_id') : $copyFrom?->customer_id);
        $customers = \App\Support\CustomerPicker::prefill([$prefillCustomerId]);

        $prefillIds = collect(old('items', []))->pluck('product_id')
            ->merge($selectedQuotationId ? QuotationItem::where('quotation_id', $selectedQuotationId)->pluck('product_id') : [])
            ->merge($copyFrom ? $copyFrom->saleOrderItem->pluck('product_id') : [])
            ->filter()->unique()->values();
        $products = $this->productPayload($this->activeProducts()->whereIn('id', $prefillIds)->get());

        $quotations = Quotation::query()
            ->usable()
            ->with('customer:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'quotation_number', 'customer_id', 'total_amount']);

        $selectedQuotation = null;
        if ($selectedQuotationId) {
            $selectedQuotation = Quotation::query()
                ->with(['customer', 'quotationItem.product.uom'])
                ->find($selectedQuotationId);

            // Penawaran yang dipilih/dikonversi selalu tampil di dropdown walau di luar 50 terbaru (dulu nomornya bisa tidak muncul).
            if ($selectedQuotation && ! $quotations->contains('id', $selectedQuotation->id)) {
                $quotations->prepend($selectedQuotation);
            }
        }

        // Baris awal form: dari penawaran (beserta diskon & tipe pajak) atau dari SO yang disalin.
        $prefillItems = [];
        $prefillTaxType = 'Inklusif';   // SO baru: default PPN Inklusif (Ko Handy 9 Des 2026); salinan / dari penawaran ikut asalnya
        if ($selectedQuotation) {
            $prefillItems = $selectedQuotation->quotationItem->map(fn ($item) => [
                'product_id' => $item->product_id,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) ($item->discount ?? 0),
            ])->values()->all();
            // Penawaran lama bisa campur tipe pajak per barang: pakai tipe berpajak bila ada, bukan baris pertama (SO-00915, 21 Des 2026)
            $prefillTaxType = $this->formTaxType($selectedQuotation->quotationItem->pluck('tax_type')
                ->first(fn ($t) => $this->formTaxType($t) !== 'None') ?? $selectedQuotation->quotationItem->first()?->tax_type);
        } elseif ($copyFrom) {
            $prefillItems = $copyFrom->saleOrderItem->map(fn ($item) => [
                'product_id' => $item->product_id,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) ($item->discount ?? 0),
            ])->values()->all();
            $prefillTaxType = $this->formTaxType($copyFrom->saleOrderItem->first()?->tipe_pajak);
        }

        // Master customer TIDAK dikirim di halaman ini: hanya customer terpilih (input lama / penawaran / copy_from); sisanya dicari lewat AJAX (searchCustomers).
        // ($customers sudah disiapkan di atas lewat $prefillCustomerId.)

        $nextSoNumber = $this->salesOrderService->generateSoNumber($canAccessAll ? null : $user?->cabang_id);

        return view('penjualan.so.create', [
            'nextSoNumber' => $nextSoNumber,
            'cabangs' => $cabangs,
            'currencies' => $currencies,
            'defaultCurrencyId' => $defaultCurrencyId,
            'customers' => $customers,
            'products' => $products,
            'quotations' => $quotations,
            'selectedQuotation' => $selectedQuotation,
            'selectedQuotationId' => $selectedQuotationId,
            'copyFrom' => $copyFrom,
            'prefillItems' => $prefillItems,
            'prefillTaxType' => $prefillTaxType,
            'user' => $user,
        ]);
    }

    /**
     * Pencarian produk untuk form Buat SO (AJAX). Menggantikan pengiriman seluruh master produk di payload halaman.
     * Setiap kata harus cocok di nama atau SKU; SKU yang persis sama diurutkan lebih dulu (pemindai barcode).
     */
    public function searchProducts(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        abort_if($q === '', 422, 'Kata pencarian wajib diisi.');

        $query = $this->activeProducts();
        foreach (preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $like = '%'.addcslashes($term, '\\%_').'%';
            $query->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('sku', 'like', $like));
        }

        $products = $query->orderByRaw('sku = ? desc', [$q])->orderBy('name')->limit(25)->get();

        return response()->json(['success' => true, 'products' => $this->productPayload($products)]);
    }

    /** Tipe pajak untuk isian form SO (None / Eksklusif / Inklusif). Kosong = tanpa pajak (bukan default Eksklusif TaxService). */
    private function formTaxType(?string $raw): string
    {
        return trim((string) $raw) === '' ? 'None' : \App\Services\SalesInvoiceTaxResolver::normalizeType($raw);
    }

    /**
     * Harga efektif (setelah diskon) per produk dari Penawaran yang SUDAH di-approve — jalur sah untuk harga di bawah batas.
     *
     * @return array<int, float> product_id => harga efektif terendah yang disetujui
     */
    private function approvedQuotationEffectivePrices($quotationId): array
    {
        return Quotation::approvedEffectivePrices($quotationId);
    }

    private function activeProducts()
    {
        return Product::query()->with(['uom', 'productCategory'])->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true));
    }

    /** Bentuk data produk yang dibaca JS form SO (harga, harga dasar, stok bebas, satuan). */
    private function productPayload($products)
    {
        $freeStock = InventoryStock::query()
            ->selectRaw('product_id, GREATEST(0, SUM(qty_available - qty_reserved)) as free_stock')
            ->whereIn('product_id', $products->pluck('id'))
            ->groupBy('product_id')
            ->pluck('free_stock', 'product_id');

        return $products->map(fn ($p) => [
            'id' => $p->id,
            'sku' => $p->sku,
            'name' => $p->name,
            'sell_price' => (float) $p->sell_price,
            'bottom_price' => ProductPriceLimitation::getMinimumAllowedPrice($p),
            'bottom_price_tipe2' => ProductPriceLimitation::getMinimumAllowedPrice($p, new Customer(['is_tipe_2' => true])),
            'bottom_price_tipe3' => ProductPriceLimitation::getMinimumAllowedPrice($p, new Customer(['is_tipe_3' => true])),
            'free_stock' => max(0.0, (float) ($freeStock[$p->id] ?? 0)),
            'uom' => $p->uom?->abbreviation ?? 'PCS',
            'tipe2_discount' => (float) ($p->productCategory?->diskon_tipe_2 ?? 0),
            'tipe3_discount' => (float) ($p->productCategory?->diskon_tipe_3 ?? 0),
        ])->values();
    }

    /**
     * Simpan SO Baru ke Database.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'cabang_id' => 'required|exists:cabangs,id',
            'order_date' => 'required|date',
            'delivery_date' => 'nullable|date',
            'tipe_pengiriman' => 'required|in:Ambil Sendiri,Kirim Langsung',
            'shipped_to' => 'nullable|string|max:255',
            'customer_po_number' => 'nullable|string|max:100',
            'shipping_recipient_name' => 'nullable|string|max:150',
            'shipping_recipient_phone' => 'nullable|string|max:50',
            'currency_id' => 'required|exists:currencies,id',
            'exchange_rate' => 'nullable|numeric|min:0',
            'tempo_pembayaran' => 'nullable|integer|min:0',
            'shipping_cost' => 'nullable|numeric|min:0',
            'quotation_id' => 'nullable|exists:quotations,id',
            'notes' => 'nullable|string|max:1000',
            'action' => 'required|in:draft,request_approve',
            'submit_token' => 'nullable|string|max:64',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0|max:100',
            'items.*.tax_type' => 'nullable|in:None,Inklusif,Eksklusif',
            // Tipe pajak SO (berlaku untuk semua baris; faktur membaca tipe & tarif dari baris SO)
            'tax_type' => 'nullable|in:None,Inklusif,Eksklusif',
        ], [
            'customer_id.required' => 'Customer wajib dipilih.',
            'cabang_id.required' => 'Cabang wajib dipilih.',
            'items.required' => 'Minimal harus ada 1 item barang.',
            'items.min' => 'Minimal harus ada 1 item barang.',
        ]);

        $customer = Customer::findOrFail($validated['customer_id']);
        $currencyId = (int) $validated['currency_id'];
        $currency = Currency::find($currencyId);
        $exchangeRate = (float) ($validated['exchange_rate'] ?? ($currency?->to_rupiah ?? 1.0));
        $shippingCost = (float) ($validated['shipping_cost'] ?? 0);

        // Batas harga (keputusan Ko Handy 09 Nov 2026): harga di bawah batas DITOLAK saat simpan. Harga di bawah batas hanya sah bila
        // berasal dari Penawaran yang sudah di-approve (penawaran adalah jalur persetujuannya).
        $approvedQuotePrices = $this->approvedQuotationEffectivePrices($validated['quotation_id'] ?? null);
        $priceErrors = [];
        $totalItemsAmount = 0;
        $ppnRate = (float) (\App\Models\TaxSetting::activeRate('PPN') ?: 11.0);
        $lineTax = function (array $item) use ($validated, $ppnRate): array {
            $type = strtolower((string) ($validated['tax_type'] ?? ($item['tax_type'] ?? 'None')));

            return [$type, $type === 'none' ? 0.0 : $ppnRate];
        };

        foreach ($validated['items'] as $idx => $item) {
            $product = Product::find($item['product_id']);
            $unitPrice = (float) $item['unit_price'];
            $disc = (float) ($item['discount'] ?? 0);
            $qty = (float) $item['quantity'];

            $message = $product ? ProductPriceLimitation::validatePrice($product, $unitPrice, $disc, $customer) : null;
            $effective = $unitPrice * (1 - max(0.0, min(100.0, $disc)) / 100);
            $approvedFloor = $approvedQuotePrices[(int) $item['product_id']] ?? null;
            if ($message && ($approvedFloor === null || $effective + 0.005 < $approvedFloor)) {
                $priceErrors["items.{$idx}.unit_price"] = $message.' Harga di bawah batas hanya bisa lewat Penawaran yang sudah di-approve.';
            }

            [$taxType, $taxRate] = $lineTax($item);
            $subtotal = HelperController::hitungSubtotal($qty, $unitPrice, $disc, $taxRate, $taxType);
            $totalItemsAmount += (float) $subtotal;
        }

        if ($priceErrors !== []) {
            return redirect()->back()->withInput()->withErrors($priceErrors);
        }

        $grandTotalIdr = CurrencyConversionResolver::convertToIdr(
            MoneyHelper::parseHighPrecision($totalItemsAmount + $shippingCost),
            $currencyId,
            false
        );

        // Validasi Limit Kredit jika Customer bertipe Kredit
        if ($customer->tipe_pembayaran === 'Kredit') {
            $creditCheck = $this->creditValidationService->canCustomerMakePurchase($customer, (float) $grandTotalIdr);
            if (! $creditCheck['can_purchase']) {
                $creditWarning = 'Peringatan Plafon Kredit: ' . implode('; ', $creditCheck['messages']);
                session()->flash('warning', $creditWarning . ' — Pesanan ini disimpan dan memerlukan persetujuan khusus dari peran dengan wewenang "Bypass SO" sebelum dapat disetujui.');
                $validated['notes'] = trim(($validated['notes'] ?? '') . "\n[PERINGATAN PLAFON KREDIT]: " . implode('; ', $creditCheck['messages']));
            }
        }

        // Tentukan status awal: jika minta 'request_approve', status = request_approve; jika draft, status = draft
        $status = $validated['action'] === 'request_approve' ? 'request_approve' : 'draft';

        // Nomor + simpan dalam satu kunci: dua user bersamaan tidak mendapat nomor sama, klik ganda tidak membuat SO kedua dari penawaran yang sama
        // Token per form: ketukan ganda di HP (sinyal lambat) mengirim form 2x. Kiriman kedua diarahkan ke SO pertama, bukan membuat SO baru.
        $tokenKey = filled($validated['submit_token'] ?? null) ? 'so-submit:'.Auth::id().':'.$validated['submit_token'] : null;
        $duplicateOf = null;
        $saleOrder = \App\Support\DocumentNumberLock::run('sale_order', function () use ($validated, $customer, $currencyId, $exchangeRate, $shippingCost, $status, $lineTax, $tokenKey, &$duplicateOf) {
        if ($tokenKey && ($existingId = \Illuminate\Support\Facades\Cache::get($tokenKey)) && ($existing = SaleOrder::withoutGlobalScopes()->find($existingId))) {
            $duplicateOf = $existing;

            return $existing;
        }
        if (! empty($validated['quotation_id'])) {
            $reason = Quotation::withoutGlobalScopes()->find($validated['quotation_id'])?->unusableReasonForSaleOrder();
            if ($reason) {
                throw \Illuminate\Validation\ValidationException::withMessages(['quotation_id' => $reason . ' Buka SO tersebut dari daftar Pesanan Penjualan.']);
            }
        }
        $soNumber = $this->salesOrderService->generateSoNumber((int) $validated['cabang_id']);

        $created = DB::transaction(function () use ($validated, $soNumber, $customer, $currencyId, $exchangeRate, $shippingCost, $status, $lineTax) {
            $so = SaleOrder::create([
                'so_number' => $soNumber,
                'customer_id' => $validated['customer_id'],
                'cabang_id' => $validated['cabang_id'],
                'quotation_id' => $validated['quotation_id'] ?? null,
                'order_date' => $validated['order_date'],
                'delivery_date' => $validated['delivery_date'] ?? null,
                'tipe_pengiriman' => $validated['tipe_pengiriman'],
                'shipped_to' => $validated['shipped_to'] ?? $customer->address,
                'customer_po_number' => filled($validated['customer_po_number'] ?? null) ? trim($validated['customer_po_number']) : null,
                'shipping_recipient_name' => $validated['shipping_recipient_name'] ?? null,
                'shipping_recipient_phone' => $validated['shipping_recipient_phone'] ?? null,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'tempo_pembayaran' => \App\Services\SalesOrderService::tempoFor($customer, filled($validated['quotation_id'] ?? null) ? \App\Models\Quotation::find($validated['quotation_id']) : null),
                'shipping_cost' => $shippingCost,
                'notes' => $validated['notes'] ?? null,
                'status' => $status,
                'created_by' => Auth::id(),
                'request_approve_at' => $status === 'request_approve' ? now() : null,
                'request_approve_by' => $status === 'request_approve' ? Auth::id() : null,
                'total_amount' => 0,
            ]);

            $total = 0;
            foreach ($validated['items'] as $item) {
                $qty = (float) $item['quantity'];
                $price = (float) $item['unit_price'];
                $disc = (float) ($item['discount'] ?? 0);
                [$taxType, $taxRate] = $lineTax($item);

                $subtotal = HelperController::hitungSubtotal($qty, $price, $disc, $taxRate, $taxType);
                $total += $subtotal;

                SaleOrderItem::create([
                    'sale_order_id' => $so->id,
                    'product_id' => $item['product_id'],
                    'quantity' => $qty,
                    'delivered_quantity' => 0,
                    'unit_price' => $price,
                    'discount' => $disc,
                    'tax' => $taxRate,             // tarif PPN — dibaca faktur (SalesInvoiceTaxResolver)
                    'tipe_pajak' => $taxType,
                ]);
            }

            $so->update(['total_amount' => $total]);

            return $so;
        });
        // Dicatat sebelum kunci dilepas, agar kiriman kedua yang menunggu kunci melihat SO ini.
        if ($tokenKey) {
            \Illuminate\Support\Facades\Cache::put($tokenKey, $created->id, now()->addHours(6));
        }

        return $created;
        });
        if ($duplicateOf) {
            return redirect()->route('penjualan.so.show', $duplicateOf->id)
                ->with('success', "Pesanan Penjualan {$duplicateOf->so_number} sudah tersimpan. Tombol simpan terkirim dua kali, SO kedua tidak dibuat.");
        }
        $soNumber = $saleOrder->so_number;
        $autoReason = $status === 'request_approve' ? app(\App\Services\SaleOrderAutoApproval::class)->attempt($saleOrder->fresh()) : null;

        $msg = $autoReason !== null
            ? "Pesanan Penjualan {$soNumber} disimpan dan langsung Disetujui otomatis. {$autoReason}"
            : ($status === 'request_approve'
                ? "Pesanan Penjualan {$soNumber} berhasil disimpan dan diajukan untuk persetujuan."
                : "Pesanan Penjualan {$soNumber} berhasil disimpan sebagai draft.");

        return redirect()->route('penjualan.so.show', $saleOrder->id)->with('success', $msg);
    }

    /** Siapa yang boleh mengubah SO draft: pembuat, Manager/Super Admin, atau pemegang izin update. */
    public static function canEditDraftSaleOrder($user, SaleOrder $saleOrder): bool
    {
        if (! $user || ! $user->canAccessCabang($saleOrder->cabang_id) || $saleOrder->status !== 'draft') {
            return false;
        }
        if (\App\Support\MenuAccess::isSuper($user) || (int) $saleOrder->created_by === (int) $user->getKey()) {
            return true;
        }

        // Pembuat boleh melanjutkan draftnya sendiri; selain itu hanya Manager/Owner (di atas level sales).
        return method_exists($user, 'hasRole') && $user->hasRole(['Sales Manager', 'Owner', 'Manager']);
    }

    /**
     * Form Ubah SO (hanya status draft). Memakai ulang tampilan form pembuatan dengan isian dari SO (#3c Ko Handy).
     */
    public function edit(SaleOrder $saleOrder): View|RedirectResponse
    {
        $user = Auth::user();
        if ($saleOrder->status !== 'draft') {
            return redirect()->route('penjualan.so.show', $saleOrder->id)
                ->with('warning', "Pesanan Penjualan {$saleOrder->so_number} tidak berstatus Draft sehingga tidak dapat diubah langsung. Untuk SO yang sudah diajukan, tolak lalu buat ulang.");
        }
        if (! self::canEditDraftSaleOrder($user, $saleOrder)) {
            return redirect()->route('penjualan.so.show', $saleOrder->id)
                ->with('error', 'Anda tidak berwenang mengubah Pesanan Penjualan ini.');
        }

        $saleOrder->loadMissing('saleOrderItem.product');
        $canAccessAll = is_array($user?->manage_type) && in_array('all', $user->manage_type);

        $cabangs = Cabang::query()->when(! $canAccessAll && $user?->cabang_id, fn ($q) => $q->whereIn('id', $user->cabangIds()))->orderBy('nama')->get(['id', 'nama', 'kode']);
        $currencies = Currency::query()->orderBy('name')->get(['id', 'name', 'code', 'symbol', 'to_rupiah']);
        $defaultCurrencyId = (int) ($saleOrder->currency_id ?? (CurrencyConversionResolver::resolveCurrencyIdByCode('IDR') ?? $currencies->first()?->id ?? 1));

        $prefillItems = $saleOrder->saleOrderItem->map(fn ($item) => [
            'product_id' => $item->product_id,
            'quantity' => (float) $item->quantity,
            'unit_price' => (float) $item->unit_price,
            'discount' => (float) ($item->discount ?? 0),
        ])->values()->all();
        $prefillTaxType = $this->formTaxType($saleOrder->saleOrderItem->first()?->tipe_pajak);

        $products = $this->productPayload($this->activeProducts()->whereIn('id', $saleOrder->saleOrderItem->pluck('product_id')->filter()->unique())->get());
        $customers = CustomerPicker::prefill([$saleOrder->customer_id]);

        $quotations = Quotation::query()->usable()->with('customer:id,name')->orderByDesc('id')->limit(50)
            ->get(['id', 'quotation_number', 'customer_id', 'total_amount']);
        $selectedQuotation = $saleOrder->quotation_id ? Quotation::find($saleOrder->quotation_id) : null;

        // $copyFrom dipakai view untuk mengisi field header (tipe pengiriman, ongkir, alamat kirim, dll).
        return view('penjualan.so.create', [
            'nextSoNumber' => $saleOrder->so_number,
            'cabangs' => $cabangs,
            'currencies' => $currencies,
            'defaultCurrencyId' => $defaultCurrencyId,
            'customers' => $customers,
            'products' => $products,
            'quotations' => $quotations,
            'selectedQuotation' => null,
            'selectedQuotationId' => $saleOrder->quotation_id,
            'copyFrom' => $saleOrder,
            'prefillItems' => $prefillItems,
            'prefillTaxType' => $prefillTaxType,
            'editSaleOrder' => $saleOrder,
            'user' => $user,
        ]);
    }

    /**
     * Simpan perubahan SO draft (#3c Ko Handy). Memvalidasi & menegakkan batas harga seperti store().
     */
    public function update(Request $request, SaleOrder $saleOrder): RedirectResponse
    {
        $user = Auth::user();
        if (! self::canEditDraftSaleOrder($user, $saleOrder)) {
            return redirect()->route('penjualan.so.show', $saleOrder->id)
                ->with('error', 'Pesanan Penjualan ini tidak dapat diubah (hanya Draft, oleh pembuat/Manager/Super Admin).');
        }

        $validated = $request->validate([
            'customer_id' => 'required|exists:customers,id',
            'cabang_id' => 'required|exists:cabangs,id',
            'order_date' => 'required|date',
            'delivery_date' => 'nullable|date',
            'tipe_pengiriman' => 'required|string',
            'shipped_to' => 'nullable|string|max:500',
            'customer_po_number' => 'nullable|string|max:100',
            'shipping_recipient_name' => 'nullable|string|max:255',
            'shipping_recipient_phone' => 'nullable|string|max:50',
            'currency_id' => 'required|exists:currencies,id',
            'exchange_rate' => 'nullable|numeric|min:0',
            'tempo_pembayaran' => 'nullable|integer|min:0',
            'shipping_cost' => 'nullable|numeric|min:0',
            'quotation_id' => 'nullable|exists:quotations,id',
            'notes' => 'nullable|string|max:1000',
            'action' => 'required|in:draft,request_approve',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0|max:100',
            'items.*.tax_type' => 'nullable|in:None,Inklusif,Eksklusif',
            'tax_type' => 'nullable|in:None,Inklusif,Eksklusif',
        ], [
            'customer_id.required' => 'Customer wajib dipilih.',
            'items.required' => 'Minimal harus ada 1 item barang.',
            'items.min' => 'Minimal harus ada 1 item barang.',
        ]);

        $customer = Customer::findOrFail($validated['customer_id']);
        $currencyId = (int) $validated['currency_id'];
        $currency = Currency::find($currencyId);
        $exchangeRate = (float) ($validated['exchange_rate'] ?? ($currency?->to_rupiah ?? 1.0));
        // Ongkir tidak lagi diisi di form SO (diinput di Sales Invoice); ubah SO lama tidak menghapus ongkir tersimpan
        $shippingCost = (float) ($validated['shipping_cost'] ?? $saleOrder->shipping_cost ?? 0);

        $approvedQuotePrices = $this->approvedQuotationEffectivePrices($validated['quotation_id'] ?? $saleOrder->quotation_id);
        $ppnRate = (float) (\App\Models\TaxSetting::activeRate('PPN') ?: 11.0);
        $lineTax = function (array $item) use ($validated, $ppnRate): array {
            $type = strtolower((string) ($validated['tax_type'] ?? ($item['tax_type'] ?? 'None')));

            return [$type, $type === 'none' ? 0.0 : $ppnRate];
        };

        $priceErrors = [];
        $total = 0;
        foreach ($validated['items'] as $idx => $item) {
            $product = Product::find($item['product_id']);
            $unitPrice = (float) $item['unit_price'];
            $disc = (float) ($item['discount'] ?? 0);
            $qty = (float) $item['quantity'];
            $message = $product ? ProductPriceLimitation::validatePrice($product, $unitPrice, $disc, $customer) : null;
            $effective = $unitPrice * (1 - max(0.0, min(100.0, $disc)) / 100);
            $approvedFloor = $approvedQuotePrices[(int) $item['product_id']] ?? null;
            if ($message && ($approvedFloor === null || $effective + 0.005 < $approvedFloor)) {
                $priceErrors["items.{$idx}.unit_price"] = $message.' Harga di bawah batas hanya bisa lewat Penawaran yang sudah di-approve.';
            }
            [$taxType, $taxRate] = $lineTax($item);
            $total += (float) HelperController::hitungSubtotal($qty, $unitPrice, $disc, $taxRate, $taxType);
        }
        if ($priceErrors !== []) {
            return redirect()->back()->withInput()->withErrors($priceErrors);
        }

        $status = $validated['action'] === 'request_approve' ? 'request_approve' : 'draft';

        DB::transaction(function () use ($saleOrder, $validated, $customer, $currencyId, $exchangeRate, $shippingCost, $status, $lineTax) {
            $saleOrder->update([
                'customer_id' => $validated['customer_id'],
                'cabang_id' => $validated['cabang_id'],
                'order_date' => $validated['order_date'],
                'delivery_date' => $validated['delivery_date'] ?? null,
                'tipe_pengiriman' => $validated['tipe_pengiriman'],
                'shipped_to' => $validated['shipped_to'] ?? $customer->address,
                'customer_po_number' => filled($validated['customer_po_number'] ?? null) ? trim($validated['customer_po_number']) : null,
                'shipping_recipient_name' => $validated['shipping_recipient_name'] ?? null,
                'shipping_recipient_phone' => $validated['shipping_recipient_phone'] ?? null,
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
                'tempo_pembayaran' => \App\Services\SalesOrderService::tempoFor($customer, $saleOrder->quotation_id ? $saleOrder->quotation : null),
                'shipping_cost' => $shippingCost,
                'notes' => $validated['notes'] ?? null,
                'status' => $status,
                'request_approve_at' => $status === 'request_approve' ? now() : null,
                'request_approve_by' => $status === 'request_approve' ? Auth::id() : null,
            ]);

            $saleOrder->saleOrderItem()->delete();
            $total = 0;
            foreach ($validated['items'] as $item) {
                $qty = (float) $item['quantity'];
                $price = (float) $item['unit_price'];
                $disc = (float) ($item['discount'] ?? 0);
                [$taxType, $taxRate] = $lineTax($item);
                $total += (float) HelperController::hitungSubtotal($qty, $price, $disc, $taxRate, $taxType);
                SaleOrderItem::create([
                    'sale_order_id' => $saleOrder->id,
                    'product_id' => $item['product_id'],
                    'quantity' => $qty,
                    'delivered_quantity' => 0,
                    'unit_price' => $price,
                    'discount' => $disc,
                    'tax' => $taxRate,
                    'tipe_pajak' => $taxType,
                ]);
            }
            $saleOrder->update(['total_amount' => $total]);
        });
        $autoReason = $status === 'request_approve' ? app(\App\Services\SaleOrderAutoApproval::class)->attempt($saleOrder->fresh()) : null;

        $msg = $autoReason !== null
            ? "Perubahan Pesanan Penjualan {$saleOrder->so_number} disimpan dan langsung Disetujui otomatis. {$autoReason}"
            : ($status === 'request_approve'
                ? "Perubahan Pesanan Penjualan {$saleOrder->so_number} disimpan dan diajukan untuk persetujuan."
                : "Perubahan Pesanan Penjualan {$saleOrder->so_number} disimpan sebagai draft.");

        return redirect()->route('penjualan.so.show', $saleOrder->id)->with('success', $msg);
    }

    /**
     * Tampilan Detail SO & Stepper Progres (Mockup E2_SO-Detail.html).
     */

    /** Pesan blok kredit: sebab (plafon / tagihan lewat tempo) dan jalan keluarnya. */
    private static function creditBlockMessage(array $creditCheck, bool $mayOverride): string
    {
        $blocks = $creditCheck['blocks'] ?? [];
        $parts = [];
        if (isset($blocks['limit'])) {
            $parts[] = 'Plafon kredit pelanggan terlampaui (' . $blocks['limit'] . ').';
        }
        if (isset($blocks['overdue'])) {
            $parts[] = 'Ada tagihan lewat jatuh tempo (' . $blocks['overdue'] . '). Menaikkan limit tidak membuka blok ini: catat pelunasannya di Penerimaan Customer.';
        }
        if ($parts === []) {
            $parts[] = 'Plafon kredit pelanggan terlampaui (' . implode('; ', $creditCheck['messages'] ?? []) . ').';
        }
        $parts[] = $mayOverride
            ? 'Untuk tetap menyetujui, isi alasan persetujuan minimal 10 karakter.'
            : 'Persetujuan memerlukan wewenang "Bypass SO" di Peran & Hak Akses, dengan alasan resmi (minimal 10 karakter).';

        return implode(' ', $parts);
    }

    public function show(SaleOrder $saleOrder): View
    {
        $saleOrder->loadMissing([
            'customer.deposit',
            'cabang',
            'createdBy',
            'approveBy',
            'cashierApprovedBy',
            'rejectBy',
            'saleOrderItem.product.uom',
            'deliveryOrder.warehouse',
            'deliveryOrder.suratJalan',
        ]);

        $user = Auth::user();

        // Hitung progres riil pengiriman item SO
        $progress = $this->deliveryProgressService->forSaleOrder($saleOrder);
        $totals = $progress['totals'];
        $itemProgress = $progress['items'];

        // Cek wewenang approval user saat ini
        $canApprove = false;
        $approveDenyReason = null;
        if (in_array($saleOrder->status, ['draft', 'request_approve'])) {
            $check = $this->approvalControlService->canApproveSaleOrder($user, $saleOrder);
            $canApprove = $check['allowed'];
            $approveDenyReason = $check['reason'];
        }

        // Blok kredit ditampilkan sebelum menyetujui, agar alasan override bisa diisi di modal
        $creditBlock = null;
        if ($canApprove && $saleOrder->customer?->tipe_pembayaran === 'Kredit') {
            $creditCheck = app(\App\Services\CreditValidationService::class)->canCustomerMakePurchase($saleOrder->customer, (float) $saleOrder->grandTotal());
            if (! $creditCheck['can_purchase']) {
                $mayOverride = \App\Services\SalesOrderService::mayBypassCredit($user);
                $creditBlock = [
                    'message' => self::creditBlockMessage($creditCheck, $mayOverride),
                    'may_override' => $mayOverride,
                    'limit' => $creditCheck['blocks']['limit'] ?? null,
                    'overdue' => $creditCheck['overdue_detail'] ?? null,
                ];
            }
        }

        // Stepper state 6 Langkah:
        // 1. SO Dibuat
        // 2. Diapprove Kasir / Atasan
        // 3. DO
        // 4. Dikirim Gudang
        // 5. Surat Jalan
        // 6. Invoice
        $isSoApproved = in_array($saleOrder->status, ['approved', 'confirmed', 'partial_confirmed', 'partially_delivered', 'completed', 'received']);
        $isDeliverable = in_array($saleOrder->status, SaleOrder::DELIVERABLE_STATUSES, true);
        $isTerminalDone = in_array($saleOrder->status, ['completed', 'closed', 'received'], true);
        $hasDoCreated = $totals['ordered'] > 0 && ($totals['delivered'] > 0 || $totals['in_process'] > 0);
        $isDoAllDone = $totals['ordered'] > 0 && $totals['available'] <= 0;

        $dos = $saleOrder->deliveryOrder;
        $hasDoSent = $dos->whereIn('status', ['sent', 'received', 'completed'])->isNotEmpty();
        $isDoAllSent = $dos->isNotEmpty() && $dos->whereNotIn('status', ['sent', 'received', 'completed'])->isEmpty();

        // Surat Jalan yang dibatalkan tidak dihitung (SO-00866, Ko Handy 20 Des 2026)
        $hasSj = $dos->flatMap->suratJalan->reject(fn ($sj) => $sj->isCancelled())->isNotEmpty();
        $isInvoiceDone = in_array($saleOrder->status, ['completed', 'received']);

        $statusText = SaleOrder::statusLabel($saleOrder->status);
        if ($saleOrder->status === 'approved' && $totals['ordered'] > 0) {
            if ($totals['available'] <= 0) {
                $statusText = 'Disetujui · DO lengkap';
            } elseif ($totals['available'] < $totals['ordered']) {
                $statusText = 'Disetujui · sebagian DO';
            }
        }

        $stepper = [
            'so_created' => [
                'done' => true,
                'active' => false,
                'title' => 'SO dibuat',
                'info' => $saleOrder->order_date ? $saleOrder->order_date->format('d M').' · '.($saleOrder->createdBy->name ?? 'Sales') : '-',
            ],
            'approved' => [
                'done' => $isSoApproved,
                'active' => $saleOrder->status === 'request_approve',
                'title' => $saleOrder->auto_approved_reason ? 'Disetujui otomatis' : 'Diapprove '.($saleOrder->cashier_approved_at ? 'kasir' : 'atasan'),
                'info' => $isSoApproved
                    ? ($saleOrder->approve_at ? $saleOrder->approve_at->format('d M').' · '.($saleOrder->auto_approved_reason ? 'Sistem' : ($saleOrder->approveBy->name ?? 'Approver')) : 'Disetujui')
                    : ($saleOrder->status === 'request_approve' ? 'Menunggu persetujuan' : 'Belum diapprove'),
            ],
            'do' => [
                'done' => $isDoAllDone || $isTerminalDone,
                'active' => $isDeliverable && ! $isDoAllDone,
                'title' => 'DO',
                'info' => round($totals['ordered'] - $totals['available']).' dari '.round($totals['ordered']).' pcs'.($isTerminalDone && $totals['available'] > 0 ? ' (selesai)' : ''),
            ],
            'sent' => [
                'done' => $isDoAllSent,
                'active' => $hasDoSent && ! $isDoAllSent,
                'title' => 'Dikirim gudang',
                'info' => $hasDoSent ? 'Dalam proses kirim' : 'Menunggu DO siap',
            ],
            'surat_jalan' => [
                'done' => $hasSj,
                'active' => false,
                'title' => 'Surat Jalan',
                'info' => $hasSj ? 'SJ Terbit' : 'Belum ada SJ',
            ],
            'invoice' => [
                'done' => $isInvoiceDone,
                'active' => false,
                'title' => 'Invoice',
                'info' => $isInvoiceDone ? 'Selesai' : 'Belum diterbitkan',
            ],
        ];

        $canCashierVerify = in_array($saleOrder->status, array_merge(['request_approve'], SaleOrder::DELIVERABLE_STATUSES), true)
            && $saleOrder->isCod()
            && ! $saleOrder->isCashierApproved()
            && array_intersect(MenuAccess::roleNamesFor(Auth::user()), array_merge(['Kasir'], SaleOrderCashierVerification::OVERRIDE_ROLES)) !== [];

        // Tentukan kartu "Langkah Berikutnya" (Dynamic Action Banner)
        $nextStep = null;
        if ($saleOrder->status === 'request_approve') {
            $nextStep = [
                'title' => 'Persetujuan Pesanan Penjualan',
                'description' => 'SO memerlukan persetujuan sebelum dapat diproses menjadi Delivery Order.',
                'action_label' => $canApprove ? 'Setujui SO' : 'Menunggu Approval Atasan',
                'action_url' => null, // trigger modal
                'can_action' => $canApprove,
                'is_approve' => true,
            ];
        } elseif ($saleOrder->status === 'draft') {
            $nextStep = [
                'title' => 'Lanjutkan Draft SO',
                'description' => 'SO masih berupa draft. Lengkapi barang atau ajukan persetujuan sekarang.',
                'action_label' => 'Ajukan Persetujuan',
                'action_url' => null,
                'can_action' => true,
                'is_submit' => true,
            ];
        } elseif ($isDeliverable && $saleOrder->isCod() && ! $saleOrder->isCashierApproved()) {
            // SO COD yang disetujui tanpa verifikasi kasir (approve otomatis sebelum 10 Des 2026): DO terkunci sampai kasir verifikasi.
            $nextStep = [
                'title' => 'Verifikasi kasir (COD)',
                'description' => 'DO bisa dibuat setelah kasir memastikan saldo titip customer cukup untuk SO ini.',
                'can_action' => $canCashierVerify,
                'is_cashier_verify' => true,
            ];
        } elseif ($isDeliverable && $totals['available'] > 0) {
            $nextStep = [
                'title' => "Buat DO untuk sisa {$totals['available']} pcs barang",
                'description' => 'Barang otomatis diambil dari SO ini, tinggal pilih gudang dan kuantitas.',
                'action_label' => '+ Buat DO dari SO ini',
                'action_url' => route('penjualan.do.create', ['so_id' => $saleOrder->id]),
                'can_action' => true,
            ];
        } elseif ($isDeliverable && $dos->isNotEmpty() && ! $hasSj) {
            // Sama dengan tombol Buat SJ di halaman DO: DO siap setelah dicek Checker. Tombol ke form Buat SJ (bukan daftar SJ,
            // yang butuh centang Lihat), hanya bila user boleh Buat SJ (feedback tester 4 Des 2026, peran Sales).
            $readyDo = $dos->first(fn ($do) => $do->status === 'confirmed' && empty($do->returned_at));
            $mayCreateSj = \App\Support\Access::allowsRoute('penjualan.sj.create');
            $nextStep = [
                'title' => 'Terbitkan Surat Jalan',
                'description' => ! $readyDo
                    ? 'DO sedang diproses gudang (Konfirmasi Stok, lalu Cek Checker). Tombol Buat Surat Jalan muncul setelah DO dicek.'
                    : ($mayCreateSj ? 'DO sudah dicek gudang dan siap dibuatkan Surat Jalan.' : 'DO siap dibuatkan Surat Jalan oleh user yang punya akses Buat SJ.'),
                'action_label' => 'Buat Surat Jalan',
                'action_url' => $readyDo && $mayCreateSj ? route('penjualan.sj.create', ['so_id' => $saleOrder->id, 'do_id' => $readyDo->id]) : null,
                'can_action' => $readyDo && $mayCreateSj,
            ];
        }

        return view('penjualan.so.show', [
            'saleOrder' => $saleOrder,
            'stepper' => $stepper,
            'statusText' => $statusText,
            'nextStep' => $nextStep,
            'itemProgress' => $itemProgress,
            'totals' => $totals,
            'canApprove' => $canApprove,
            'approveDenyReason' => $approveDenyReason,
            'creditBlock' => $creditBlock,
            'overrides' => \App\Models\ApprovalOverride::query()->with('user:id,name')
                ->where('document_type', 'sale_order')->where('document_id', $saleOrder->id)->latest('id')->get(),
            'canCashierVerify' => $canCashierVerify,
            'cashierOverride' => Auth::user()?->hasRole(SaleOrderCashierVerification::OVERRIDE_ROLES) ?? false,
            'titipBalance' => $saleOrder->isCod() && $saleOrder->customer_id ? \App\Models\Deposit::availableForCustomer((int) $saleOrder->customer_id) : null,
        ]);
    }

    /**
     * Kasir membuka kunci SO COD: saldo titip customer dicadangkan untuk SO ini (SaleOrderCashierVerification).
     * SO yang masih menunggu approval lalu dicoba approve otomatis; di luar batas tetap menunggu atasan.
     */
    public function cashierVerify(Request $request, SaleOrder $saleOrder): RedirectResponse
    {
        $user = Auth::user();
        // Nama peran asal ikut dihitung: peran duplikat (mis. "Kasir K11" dari Kasir) juga boleh verifikasi.
        if (! $user || array_intersect(MenuAccess::roleNamesFor($user), array_merge(['Kasir'], SaleOrderCashierVerification::OVERRIDE_ROLES)) === []) {
            return redirect()->back()->with('error', 'Verifikasi kasir hanya oleh Kasir, Finance Manager, Owner, atau Super Admin.');
        }
        if (! in_array($saleOrder->status, array_merge(['request_approve'], SaleOrder::DELIVERABLE_STATUSES), true)) {
            return redirect()->back()->with('error', "Sales Order {$saleOrder->so_number} berstatus \"".SaleOrder::statusLabel($saleOrder->status).'" sehingga tidak bisa diverifikasi kasir.');
        }

        $data = $request->validate(['notes' => 'nullable|string|max:255', 'override_reason' => 'nullable|string|max:500']);
        try {
            $this->cashierVerificationService->verify($saleOrder, $data['notes'] ?? null, $data['override_reason'] ?? null, $user);
        } catch (ValidationException $e) {
            return redirect()->back()->with('error', collect($e->errors())->flatten()->first() ?? $e->getMessage());
        }

        $fresh = $saleOrder->fresh();
        if ($fresh->status === 'request_approve') {
            $auto = app(\App\Services\SaleOrderAutoApproval::class)->attempt($fresh);

            return redirect()->back()->with('success', $auto
                ? "Verifikasi kasir {$fresh->so_number} selesai dan SO disetujui otomatis. DO sudah bisa dibuat."
                : "Verifikasi kasir {$fresh->so_number} selesai. SO menunggu persetujuan atasan.");
        }

        return redirect()->back()->with('success', "Verifikasi kasir {$fresh->so_number} selesai. DO sudah bisa dibuat.");
    }

    /**
     * Setujui Sales Order (Kasir atau Atasan).
     */
    public function approve(Request $request, SaleOrder $saleOrder): RedirectResponse
    {
        $user = Auth::user();

        // Guard status: hanya SO draft atau request_approve yang dapat disetujui
        if (! in_array($saleOrder->status, ['draft', 'request_approve'], true)) {
            $statusLabel = $saleOrder->status_label ?? $saleOrder->status;

            return redirect()->back()->with('error', "Sales Order {$saleOrder->so_number} berstatus \"{$statusLabel}\" sehingga tidak dapat disetujui kembali.");
        }

        // Validasi wewenang via ApprovalControlService
        $check = $this->approvalControlService->canApproveSaleOrder($user, $saleOrder);
        if (! $check['allowed']) {
            return redirect()->back()->with('error', $check['reason'] ?? 'Anda tidak berwenang menyetujui SO ini.');
        }

        try {
            DB::transaction(function () use ($saleOrder, $user, $request) {
                // Verifikasi Plafon Kredit untuk Customer bertipe Kredit
                $saleOrder->loadMissing('customer');
                if ($saleOrder->customer && $saleOrder->customer->tipe_pembayaran === 'Kredit') {
                    $creditService = app(\App\Services\CreditValidationService::class);
                    $creditCheck = $creditService->canCustomerMakePurchase($saleOrder->customer, (float) $saleOrder->grandTotal());
                    if (! $creditCheck['can_purchase']) {
                        $reason = trim((string) ($request->input('credit_override_reason') ?? $request->input('override_reason') ?? ''));
                        if (! \App\Services\SalesOrderService::mayBypassCredit($user) || mb_strlen($reason) < 10) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'customer_id' => self::creditBlockMessage($creditCheck, \App\Services\SalesOrderService::mayBypassCredit($user)),
                            ]);
                        }

                        \App\Models\ApprovalOverride::create([
                            'document_type' => 'sale_order',
                            'document_id' => $saleOrder->getKey(),
                            'user_id' => $user->getKey(),
                            'amount' => (float) $saleOrder->total_amount,
                            'reason' => $reason,
                            'context' => ['kind' => 'credit_limit', 'document_number' => $saleOrder->so_number, 'blocked_by' => $creditCheck['messages']],
                        ]);
                    }
                }

                // Jika tipe COD, verifikasi Kasir dengan Saldo Titip Customer
                if ($saleOrder->isCod() && ! $saleOrder->isCashierApproved()) {
                    $this->cashierVerificationService->verify(
                        $saleOrder,
                        $request->input('notes'),
                        $request->input('override_reason'),
                        $user
                    );
                }

                $isCashier = $user->hasRole('Kasir');

                $updateData = [
                    'status' => 'approved',
                    'approve_at' => now(),
                    'approve_by' => $user->id,
                ];

                if ($isCashier) {
                    $updateData['cashier_approved_at'] = now();
                    $updateData['cashier_approved_by'] = $user->id;
                }

                $saleOrder->update($updateData);
            });

            return redirect()->back()->with('success', "Sales Order {$saleOrder->so_number} berhasil disetujui.");
        } catch (ValidationException $e) {
            $errMsg = collect($e->errors())->flatten()->first() ?? $e->getMessage();

            return redirect()->back()->with('error', $errMsg);
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'Gagal menyetujui Sales Order: '.$e->getMessage());
        }
    }

    /**
     * Tolak Sales Order.
     */
    public function reject(Request $request, SaleOrder $saleOrder): RedirectResponse
    {
        $user = Auth::user();

        // 1. Otorisasi Cabang & Wewenang
        if (! $user || ! $user->canAccessCabang($saleOrder->cabang_id)) {
            return redirect()->back()->with('error', 'Anda tidak memiliki hak akses untuk cabang Sales Order ini.');
        }

        if (! $user->hasAnyPermission(['response sales order', 'update sales order'])) {
            return redirect()->back()->with('error', 'Anda tidak memiliki wewenang untuk menolak Sales Order ini.');
        }

        // 2. Guard Status Transaksi: Hanya Draf atau Menunggu Approve yang boleh ditolak
        if (! in_array($saleOrder->status, ['draft', 'request_approve'], true)) {
            $statusLabel = $saleOrder->status_label ?? $saleOrder->status;

            return redirect()->back()->with('error', "Sales Order {$saleOrder->so_number} berstatus \"{$statusLabel}\" dan tidak dapat ditolak.");
        }

        $request->validate([
            'reason' => 'required|string|min:5|max:500',
        ], [
            'reason.required' => 'Alasan penolakan wajib diisi.',
            'reason.min' => 'Alasan penolakan minimal 5 karakter.',
            'reason.max' => 'Alasan penolakan maksimal 500 karakter.',
        ]);

        try {
            DB::transaction(function () use ($saleOrder, $request, $user) {
                $reason = trim((string) $request->input('reason'));
                $notePrefix = '[Ditolak: '.now()->format('d/m/Y H:i')." oleh {$user->name}]: ";

                $saleOrder->update([
                    'status' => 'reject',
                    'reject_at' => now(),
                    'reject_by' => $user->id,
                    'notes' => ($saleOrder->notes ? $saleOrder->notes."\n" : '').$notePrefix.$reason,
                ]);
            });

            return redirect()->back()->with('warning', "Sales Order {$saleOrder->so_number} telah ditolak dengan alasan: ".$request->input('reason'));
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'Gagal menolak Sales Order: '.$e->getMessage());
        }
    }
    /** Keputusan Ko Handy #4: SO tanpa DO aktif hanya boleh dibatalkan Manager / Super Admin / Owner. */
    public static function canCancelSaleOrder($user, SaleOrder $saleOrder): bool
    {
        if (! $user || ! $user->canAccessCabang($saleOrder->cabang_id)) {
            return false;
        }
        if (\App\Support\MenuAccess::isSuper($user)) {
            return true;
        }

        return method_exists($user, 'hasRole') && $user->hasRole(['Sales Manager', 'Owner', 'Manager']);
    }

    /**
     * Membatalkan Sales Order (bukan menolak draf). Keputusan Ko Handy #4: hanya Manager/Super Admin,
     * dan hanya bila SO belum punya Perintah Kirim aktif (service menegakkan guard DO).
     */
    public function cancel(Request $request, SaleOrder $saleOrder): RedirectResponse
    {
        $user = Auth::user();

        if (! self::canCancelSaleOrder($user, $saleOrder)) {
            return redirect()->back()->with('error', 'Hanya Manager atau Super Admin yang dapat membatalkan Sales Order.');
        }

        if (in_array($saleOrder->status, ['canceled', 'reject', 'closed'], true)) {
            return redirect()->back()->with('error', "Sales Order {$saleOrder->so_number} sudah berstatus ".SaleOrder::statusLabel($saleOrder->status).".");
        }

        $request->validate(
            ['reason' => 'required|string|min:5|max:500'],
            ['reason.required' => 'Alasan pembatalan wajib diisi.', 'reason.min' => 'Alasan pembatalan minimal 5 karakter.']
        );

        try {
            $reason = trim((string) $request->input('reason'));
            $saleOrder->update([
                'notes' => trim((string) $saleOrder->notes."\n[Dibatalkan: ".now()->format('d/m/Y H:i')." oleh {$user->name}]: ".$reason),
            ]);
            $this->salesOrderService->cancel($saleOrder);

            return redirect()->route('penjualan.so.show', $saleOrder->id)
                ->with('success', "Sales Order {$saleOrder->so_number} dibatalkan. Reservasi stok dilepas dan saldo titip COD (bila ada) dikembalikan.");
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()->with('error', collect($e->errors())->flatten()->first());
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', 'Gagal membatalkan Sales Order: '.$e->getMessage());
        }
    }
    /**
     * Revisi SO yang sudah disetujui: batalkan DO yang belum ber-Surat Jalan + SO, lalu buka form SO baru berisi salinannya.
     * Hak sama dengan Batalkan SO (Manager / Super Admin).
     */
    public function revise(Request $request, SaleOrder $saleOrder, \App\Services\SaleOrderRevision $revision): RedirectResponse
    {
        $user = Auth::user();
        if (! self::canCancelSaleOrder($user, $saleOrder)) {
            return back()->with('error', 'Hanya Manager atau Super Admin yang dapat merevisi Sales Order. Solusi: minta Manager menekan Revisi SO.');
        }

        $request->validate(
            ['reason' => 'required|string|min:5|max:500'],
            ['reason.required' => 'Alasan revisi wajib diisi.', 'reason.min' => 'Alasan revisi minimal 5 karakter.']
        );

        try {
            $canceledDos = $revision->revise($saleOrder, $user, trim((string) $request->input('reason')));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Revisi SO gagal: '.$e->getMessage(), ['sale_order_id' => $saleOrder->id]);

            return back()->with('error', "Revisi {$saleOrder->so_number} gagal dan tidak ada data yang berubah. Coba lagi; bila masih gagal, kirim jam kejadian ini ke admin.");
        }

        $doText = $canceledDos ? ' Perintah Kirim '.implode(', ', $canceledDos).' ikut dibatalkan.' : '';

        return redirect()->route('penjualan.so.create', ['copy_from' => $saleOrder->id])
            ->with('success', "{$saleOrder->so_number} dibatalkan untuk revisi.{$doText} Perbaiki barangnya di bawah, lalu simpan sebagai SO baru.");
    }

    /**
     * Kapan transaksi SELESAI (keputusan Ko Handy 21 Nov 2026): sales pemilik SO menekan tombol "Selesai" di Daftar Penjualan.
     * Syarat: SO aktif, tidak ada DO yang masih menunggu Surat Jalan, dan sudah ada barang yang dikirim (ber-SJ).
     * Mengembalikan alasan penolakan, atau null bila boleh.
     */
    public static function completionBlockReason($user, SaleOrder $saleOrder): ?string
    {
        if (in_array($saleOrder->status, ['draft', 'request_approve', 'reject', 'canceled', 'completed', 'closed'], true)) {
            return "Sales Order {$saleOrder->so_number} berstatus ".SaleOrder::statusLabel($saleOrder->status)." sehingga tidak dapat ditandai selesai.";
        }
        if (! $user || ! $user->canAccessCabang($saleOrder->cabang_id)) {
            return 'Anda tidak memiliki akses ke cabang Sales Order ini.';
        }
        $isOwner = (int) $saleOrder->created_by === (int) $user->getKey();
        $isManager = \App\Support\MenuAccess::isSuper($user) || (method_exists($user, 'hasRole') && $user->hasRole(['Sales Manager', 'Owner', 'Manager']));
        if (! $isOwner && ! $isManager) {
            return 'Hanya sales pembuat SO atau Manager yang dapat menandai transaksi selesai.';
        }

        $shipped = $saleOrder->shipped_do_count
            ?? $saleOrder->deliveryOrder()->whereIn('delivery_orders.status', \App\Models\DeliveryOrder::DELIVERED_STATUSES)->count();
        $pending = $saleOrder->pending_do_count
            ?? $saleOrder->deliveryOrder()->whereNotIn('delivery_orders.status', array_merge(\App\Models\DeliveryOrder::DELIVERED_STATUSES, ['closed', 'reject']))->count();

        if ($pending > 0) {
            return "Masih ada {$pending} Perintah Kirim (DO) yang belum dibuatkan Surat Jalan. Selesaikan atau batalkan DO tersebut dulu.";
        }
        if ($shipped === 0) {
            return 'Belum ada barang yang dikirim (belum ada Surat Jalan) untuk SO ini.';
        }

        return null;
    }

    /** Tandai transaksi SO selesai (tombol "Selesai" di Daftar Penjualan / detail SO). */
    public function complete(SaleOrder $saleOrder): RedirectResponse
    {
        $user = Auth::user();
        if ($reason = self::completionBlockReason($user, $saleOrder)) {
            return redirect()->back()->with('error', $reason);
        }

        try {
            $this->salesOrderService->completed($saleOrder);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->back()->with('error', collect($e->errors())->flatten()->first());
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back()->with('error', "Gagal menandai SO {$saleOrder->so_number} selesai: {$e->getMessage()}");
        }

        $remaining = (float) collect($this->deliveryProgressService->forSaleOrder($saleOrder->fresh())['items'] ?? [])->sum('available');
        $note = $remaining > 0.00001
            ? ' Catatan: '.rtrim(rtrim(number_format($remaining, 2, ',', '.'), '0'), ',').' pcs tidak dikirim dan dianggap tidak dilanjutkan.'
            : '';

        return redirect()->back()->with('success', "Transaksi {$saleOrder->so_number} ditandai Selesai oleh {$user->name}.{$note}");
    }
}
