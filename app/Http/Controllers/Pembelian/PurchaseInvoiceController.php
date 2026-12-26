<?php

namespace App\Http\Controllers\Pembelian;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pembelian\StorePurchaseInvoiceRequest;
use App\Http\Requests\Pembelian\UpdatePurchaseInvoiceRequest;
use App\Models\Cabang;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PurchaseCost;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReceipt;
use App\Services\ExpenseRequestService;
use App\Services\PurchaseCostService;
use App\Models\Supplier;
use App\Services\PurchaseInvoiceTaxAdjustment;
use App\Services\InvoiceService;
use App\Services\PurchaseInvoiceAccountingService;
use App\Services\PurchaseInvoiceCancellationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class PurchaseInvoiceController extends Controller
{
    protected PurchaseInvoiceAccountingService $accountingService;
    protected PurchaseInvoiceCancellationService $cancellationService;
    protected InvoiceService $invoiceService;

    public function __construct(
        PurchaseInvoiceAccountingService $accountingService,
        PurchaseInvoiceCancellationService $cancellationService,
        InvoiceService $invoiceService
    ) {
        $this->accountingService = $accountingService;
        $this->cancellationService = $cancellationService;
        $this->invoiceService = $invoiceService;
    }

    /**
     * Tampilkan daftar Faktur Pembelian (Purchase Invoices).
     */
    public function index(Request $request): View
    {
        $user = Auth::user();
        $canManageAll = in_array('all', (array) ($user?->manage_type ?? []), true);

        $activeTab = $request->query('tab', 'semua');
        $search = trim((string) $request->query('search', $request->query('q', '')));
        $supplierFilter = $request->query('supplier_id');
        $cabangFilter = $request->query('cabang_id');
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');

        // Query dasar faktur pembelian
        $baseQuery = Invoice::with(['supplier', 'cabang', 'accountPayable', 'currency'])
            ->where(function ($q) {
                $q->where('from_model_type', PurchaseOrder::class)
                  ->orWhere('from_model_type', 'App\Models\PurchaseOrder')
                  ->orWhereNotNull('purchase_receipts');
            });

        if (!$canManageAll && $user?->cabang_id) {
            $baseQuery->whereIn('cabang_id', $user->cabangIds());
        }

        // Filter cabang / pemasok / tanggal ikut ke kartu ringkasan & jumlah per tab (Ko Handy 17 Des 2026: angka Lunas per periode)
        if (!empty($cabangFilter) && $canManageAll) {
            $baseQuery->where('cabang_id', $cabangFilter);
        }
        if (!empty($supplierFilter)) {
            $baseQuery->where('supplier_id', $supplierFilter);
        }
        if (!empty($dateFrom)) {
            $baseQuery->whereDate('invoice_date', '>=', $dateFrom);
        }
        if (!empty($dateTo)) {
            $baseQuery->whereDate('invoice_date', '<=', $dateTo);
        }

        // Hitung live counter per status untuk tab
        $counts = [
            'semua' => (clone $baseQuery)->count(),
            'draft' => (clone $baseQuery)->where('status', Invoice::STATUS_DRAFT)->count(),
            'unpaid' => (clone $baseQuery)->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIALLY_PAID])->count(),
            'overdue' => (clone $baseQuery)
                ->where('status', '!=', Invoice::STATUS_PAID)
                ->where('status', '!=', Invoice::STATUS_CANCELLED)
                ->where('due_date', '<', today())
                ->count(),
            'paid' => (clone $baseQuery)->where('status', Invoice::STATUS_PAID)->count(),
            'cancelled' => (clone $baseQuery)->where('status', Invoice::STATUS_CANCELLED)->count(),
        ];

        // 4 KPI Cards
        // Nilai dalam Rupiah dari Hutang Usaha (faktur valas sudah dikurs), sisa = setelah dibayar sebagian.
        $apSum = fn ($invoices, string $column) => (float) \App\Models\AccountPayable::query()
            ->whereIn('invoice_id', $invoices->select('invoices.id'))->sum($column);
        $active = (clone $baseQuery)->where('status', '!=', Invoice::STATUS_CANCELLED);
        $overdueQuery = (clone $baseQuery)->whereNotIn('status', [Invoice::STATUS_PAID, Invoice::STATUS_CANCELLED])->where('due_date', '<', today());
        $kpi = [
            'total_amount' => $apSum(clone $active, 'total')
                + (float) (clone $active)->whereDoesntHave('accountPayable')->sum(DB::raw('total * IF(exchange_rate > 0, exchange_rate, 1)')),
            'unpaid_amount' => $apSum((clone $baseQuery)->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIALLY_PAID]), 'remaining'),
            'overdue_amount' => $apSum($overdueQuery, 'remaining'),
            'overdue_count' => $counts['overdue'],
            'paid_count' => $counts['paid'],
        ];

        $query = clone $baseQuery;

        // Filter status berdasarkan tab
        match ($activeTab) {
            'draft' => $query->where('status', Invoice::STATUS_DRAFT),
            'unpaid' => $query->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIALLY_PAID]),
            'overdue' => $query->where('status', '!=', Invoice::STATUS_PAID)
                               ->where('status', '!=', Invoice::STATUS_CANCELLED)
                               ->where('due_date', '<', today()),
            'paid' => $query->where('status', Invoice::STATUS_PAID),
            'cancelled' => $query->where('status', Invoice::STATUS_CANCELLED),
            default => $query,
        };


        // Pencarian multi-kolom
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhere('supplier_invoice_number', 'like', "%{$search}%")
                  ->orWhere('tax_invoice_number', 'like', "%{$search}%")
                  ->orWhere('supplier_name', 'like', "%{$search}%")
                  ->orWhereHas('supplier', fn ($sq) => $sq->where('perusahaan', 'like', "%{$search}%"));
            });
        }

        $invoices = $query->orderBy('id', 'desc')->paginate(15)->withQueryString();
        $suppliers = Supplier::orderBy('perusahaan')->get();
        $cabangs = Cabang::where('status', true)->get();

        return view('pembelian.invoice.index', compact(
            'invoices',
            'counts',
            'kpi',
            'suppliers',
            'cabangs',
            'activeTab',
            'search',
            'supplierFilter',
            'cabangFilter',
            'dateFrom',
            'dateTo'
        ));
    }

    /**
     * Tampilkan form pembuatan Faktur Pembelian baru.
     */
    public function create(Request $request): View
    {
        $supplierId = $request->query('supplier_id');
        $receiptId = $request->query('receipt_id');
        $receipt = null;

        if ($receiptId) {
            $receipt = PurchaseReceipt::with(['purchaseOrder.cabang', 'cabang'])->find($receiptId);
            if (! $supplierId && $receipt && $receipt->purchaseOrder) {
                $supplierId = $receipt->purchaseOrder->supplier_id;
            }
        }

        $suppliers = Supplier::orderBy('perusahaan')->get();
        $cabangs = Cabang::where('status', true)->get();
        $user = Auth::user();
        $activeCabang = ($receipt?->cabang_id ? $receipt->cabang : null)
            ?? ($receipt?->purchaseOrder?->cabang_id ? $receipt->purchaseOrder->cabang : null);
        if (! $activeCabang || ! $activeCabang->exists) {
            $activeCabang = $user?->cabang_id
                ? Cabang::find($user->cabang_id)
                : (Cabang::where('status', true)->first() ?? Cabang::first());
        }

        $expenseAccounts = ExpenseRequestService::expenseAccountQuery()->get(['id', 'code', 'name']);

        return view('pembelian.invoice.create', compact(
            'expenseAccounts',
            'suppliers',
            'cabangs',
            'activeCabang',
            'supplierId',
            'receiptId'
        ));
    }

    /**
     * Endpoint AJAX: Mengambil daftar Penerimaan Barang (GRN) yang belum difakturkan untuk supplier tertentu.
     */
    public function availableReceipts(Request $request, Supplier $supplier): JsonResponse
    {
        // Cari ID GRN yang sudah aktif tertagih di invoice non-batal
        $invoicedReceiptIds = Invoice::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('status', '!=', Invoice::STATUS_CANCELLED)
            ->whereNotNull('purchase_receipts')
            ->pluck('purchase_receipts')
            ->flatten()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $receipts = PurchaseReceipt::with(['purchaseOrder', 'purchaseReceiptItem.product'])
            ->whereIn('status', ['partial', 'completed'])
            ->whereHas('purchaseOrder', function ($q) use ($supplier) {
                $q->where('supplier_id', $supplier->id);
            })
            ->whereNotIn('id', $invoicedReceiptIds)
            ->orderBy('receipt_date', 'desc')
            ->get();

        $data = $receipts->map(function ($r) {
            return [
                'id' => $r->id,
                'receipt_number' => $r->receipt_number,
                'receipt_date' => $r->receipt_date ? Carbon::parse($r->receipt_date)->format('d/m/Y') : '-',
                'status' => $r->status,
                'status_label' => ucfirst($r->status),
                'po_id' => $r->purchase_order_id,
                'po_number' => $r->purchaseOrder?->po_number ?? '-',
                'items_count' => $r->purchaseReceiptItem->count(),
            ];
        });

        return response()->json([
            'success' => true,
            'supplier' => [
                'id' => $supplier->id,
                'name' => $supplier->kontak_person ?? $supplier->perusahaan,
                'perusahaan' => $supplier->perusahaan,
                'tempo_hutang' => $supplier->tempo_hutang ?? 30,
            ],
            'receipts' => $data,
        ]);
    }

    /**
     * Endpoint AJAX: Mengambil detail baris barang dan kalkulasi dari GRN terpilih.
     */
    public function receiptDetails(Request $request): JsonResponse
    {
        $receiptIds = (array) ($request->query('receipt_ids', $request->input('receipt_ids', [])));
        $receiptIds = collect($receiptIds)->map(fn ($id) => (int) $id)->filter()->values()->all();

        if (empty($receiptIds)) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada Penerimaan Barang yang dipilih.',
                'data' => null,
            ], 422);
        }

        try {
            $expectedData = $this->accountingService->expectedReceiptBackedInvoiceDataFromReceiptIds($receiptIds);
            if (!$expectedData) {
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal memuat item dari penerimaan barang terpilih.',
                ], 422);
            }

            return response()->json([
                'success' => true,
                'data' => $expectedData,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Simpan Faktur Pembelian baru (Draft atau Langsung Terbit/Posted).
     */
    public function store(StorePurchaseInvoiceRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $action = $request->input('action', 'save_and_post');

        try {
            $invoice = DB::transaction(function () use ($validated, $action, $request) {
                // 1. Normalisasi form data dari GRN dan validasi 3-Way Matching
                if (isset($validated['items'])) {
                    $validated['invoiceItem'] = $validated['items'];
                }
                $normalized = $this->accountingService->normalizeFormData($validated);
                $resolved = $this->accountingService->validateReceiptBackedCreateData($normalized, lockForUpdate: true);
                $merged = array_merge($normalized, $resolved);

                $invoiceNumber = $this->invoiceService->generatePurchaseInvoiceNumber();

                // 2. Kalkulasi financial header
                $items = collect($merged['invoiceItem'] ?? []);
                $subtotal = (float) $items->sum('total');
                $feeLines = $this->feeLines($validated) ?? [];
                $otherFee = round((float) array_sum(array_column($feeLines, 'amount')), 2);
                $priceVariance = (float) ($merged['price_variance_amount'] ?? 0);

                // Hitung total pajak PPN
                $taxTotal = 0.0;
                foreach ($items as $it) {
                    $taxTotal += (float) ($it['tax_amount'] ?? 0);
                }

                $totalAmount = round($subtotal + $taxTotal + $otherFee, 2);

                $status = ($action === 'save_draft') ? Invoice::STATUS_DRAFT : Invoice::STATUS_SENT;

                // 3. Simpan header invoice
                $invoice = Invoice::create([
                    'invoice_number' => $invoiceNumber,
                    'supplier_invoice_number' => $validated['supplier_invoice_number'] ?? null,
                    'tax_invoice_number' => $validated['tax_invoice_number'] ?? null,
                    'from_model_type' => PurchaseOrder::class,
                    'from_model_id' => $resolved['from_model_id'],
                    'purchase_order_ids' => $resolved['purchase_order_ids'],
                    'purchase_receipts' => $resolved['purchase_receipts'],
                    'supplier_id' => $resolved['supplier_id'],
                    'supplier_name' => $resolved['supplier_name'],
                    'supplier_phone' => $resolved['supplier_phone'],
                    'invoice_date' => $validated['invoice_date'],
                    'due_date' => $validated['due_date'],
                    'cabang_id' => $resolved['cabang_id'],
                    'subtotal' => $subtotal,
                    'dpp' => $subtotal,
                    'tax' => $items->first()['tax_rate'] ?? 0,
                    'ppn_rate' => $items->first()['tax_rate'] ?? 0,
                    'tipe_pajak' => $normalized['tipe_pajak'] ?? 'Include',
                    'other_fee' => $feeLines,
                    'expense_coa_id' => $this->feeExpenseCoa($validated, $feeLines),
                    'price_variance_amount' => $priceVariance,
                    'total' => $totalAmount,
                    'status' => $status,
                    // Konteks mata uang PO: nominal faktur dalam mata uang PO, GL & subledger hutang dikonversi ke IDR
                    // dengan kurs PO yang sama (AccountPayable.total = total × kurs = kredit 2110).
                    'currency_id' => $merged['currency_id'] ?? null,
                    'exchange_rate' => (float) ($merged['exchange_rate'] ?? 1) > 0 ? (float) $merged['exchange_rate'] : 1.0,
                ]);
                $invoice->forceFill(['dpp_nilai_lain' => $this->dppNilaiLain($subtotal, $taxTotal)])->saveQuietly();

                // 4. Simpan baris item
                foreach ($items as $itemData) {
                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'product_id' => $itemData['product_id'],
                        'quantity' => $itemData['quantity'],
                        'price' => $itemData['price'],
                        'po_price' => $itemData['po_price'] ?? $itemData['price'],
                        'subtotal' => $itemData['subtotal'] ?? round($itemData['price'] * $itemData['quantity'], 2),
                        'tax_rate' => $itemData['tax_rate'] ?? 0,
                        'tax_amount' => $itemData['tax_amount'] ?? 0,
                        'total' => $itemData['total'] ?? round($itemData['price'] * $itemData['quantity'], 2),
                    ]);
                }

                // 4b. DPP/PPN disamakan dengan Faktur Pajak supplier (Finance, selisih maks. Rp500) — sebelum posting
                app(PurchaseInvoiceTaxAdjustment::class)->apply($invoice, $this->moneyInput($request, 'faktur_dpp'), $this->moneyInput($request, 'faktur_ppn'), $request->user());
                $invoice->refresh();

                // 5. Jika langsung terbitkan, posting ke Buku Besar & Hutang Dagang (AP)
                if ($action === 'save_and_post') {
                    $this->accountingService->finaliseInvoice($invoice);
                }

                return $invoice;
            });

            $msg = ($action === 'save_draft')
                ? "Faktur Pembelian {$invoice->invoice_number} berhasil disimpan sebagai Draft."
                : "Faktur Pembelian {$invoice->invoice_number} berhasil diterbitkan dan diposting ke Hutang Usaha (AP).";
            if ($invoice->fresh()->tax_adjustment) {
                $msg .= ' DPP/PPN disamakan dengan Faktur Pajak supplier — mohon informasikan ke Finance Manager.';
            }

            return redirect()->route('pembelian.invoices.show', $invoice)->with('success', $msg);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('PurchaseInvoiceController@store failed: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return back()->withInput()->with('error', 'Gagal menyimpan Faktur Pembelian: ' . $e->getMessage());
        }
    }

    /**
     * Tampilkan detail Faktur Pembelian, 4-stage stepper, 3-Way Matching, dan Jurnal GL.
     */
    public function show(Invoice $invoice): View
    {
        $invoice->loadMissing([
            'supplier',
            'cabang',
            'invoiceItem.product.uom',
            'accountPayable',
            'journalEntries.coa',
            'cancelledBy',
        ]);

        // Muat data relasi 3-Way Matching
        $relatedPoIds = $invoice->purchase_order_ids ?? ($invoice->from_model_id ? [$invoice->from_model_id] : []);
        $relatedPos = PurchaseOrder::with('supplier')->whereIn('id', (array) $relatedPoIds)->get();

        $relatedReceiptIds = $invoice->purchase_receipts ?? [];
        $relatedReceipts = PurchaseReceipt::with(['purchaseOrder', 'purchaseReceiptItem.warehouse'])->whereIn('id', (array) $relatedReceiptIds)->get();

        // Landed cost v2: biaya pembelian (REF) invoice ini, dasar serapan, dan syarat tambah biaya
        $costService = app(PurchaseCostService::class);
        $landed = [
            'costs' => PurchaseCost::query()->where('invoice_id', $invoice->id)->with(['allocations', 'bill.supplier', 'expenseCoa', 'currency'])->orderBy('id')->get(),
            'basis' => $costService->basis($invoice),
            'block' => $costService->blockReason($invoice),
            'currencies' => $costService->currencyOptions($invoice),
            'expenseAccounts' => ExpenseRequestService::expenseAccountQuery()->get(['id', 'code', 'name']),
        ];

        return view('pembelian.invoice.show', compact('invoice', 'relatedPos', 'relatedReceipts', 'landed'));
    }

    /**
     * Tampilkan form edit faktur pembelian (hanya untuk status draft).
     */
    public function edit(Invoice $invoice): View|RedirectResponse
    {
        if (strtolower((string) $invoice->status) !== Invoice::STATUS_DRAFT) {
            return redirect()->route('pembelian.invoices.show', $invoice)
                ->with('error', 'Faktur yang telah diposting atau diproses tidak dapat diedit.');
        }

        $invoice->loadMissing(['supplier', 'cabang', 'invoiceItem.product.uom']);

        $expenseAccounts = ExpenseRequestService::expenseAccountQuery()->get(['id', 'code', 'name']);

        return view('pembelian.invoice.edit', compact('invoice', 'expenseAccounts'));
    }

    /**
     * Simpan perubahan pada faktur pembelian draft.
     */
    public function update(UpdatePurchaseInvoiceRequest $request, Invoice $invoice): RedirectResponse
    {
        if (strtolower((string) $invoice->status) !== Invoice::STATUS_DRAFT) {
            return redirect()->route('pembelian.invoices.show', $invoice)
                ->with('error', 'Faktur yang telah diposting tidak dapat diubah.');
        }

        $validated = $request->validated();
        $action = $request->input('action', 'update_draft');

        try {
            DB::transaction(function () use ($invoice, $validated, $action, $request) {
                $feeLines = $this->feeLines($validated);   // null = biaya tidak dikirim, tetap seperti tersimpan
                $oldFee = (float) $invoice->other_fee_total;
                $newFee = $feeLines === null ? $oldFee : round((float) array_sum(array_column($feeLines, 'amount')), 2);

                // Update header fields
                $invoice->update(array_filter([
                    'supplier_invoice_number' => $validated['supplier_invoice_number'] ?? $invoice->supplier_invoice_number,
                    'tax_invoice_number' => $validated['tax_invoice_number'] ?? $invoice->tax_invoice_number,
                    'invoice_date' => $validated['invoice_date'],
                    'due_date' => $validated['due_date'],
                    'other_fee' => $feeLines,
                ], fn ($v, $k) => $k !== 'other_fee' || $v !== null, ARRAY_FILTER_USE_BOTH));
                if ($feeLines !== null) {
                    $invoice->update(['expense_coa_id' => $this->feeExpenseCoa($validated, $feeLines)]);
                }
                if ($feeLines !== null && empty($validated['items'])) {
                    $invoice->update(['total' => round((float) $invoice->total - $oldFee + $newFee, 2)]);
                }

                // Update item prices if submitted
                if (!empty($validated['items']) && is_array($validated['items'])) {
                    $totalVariance = 0.0;
                    $subtotal = 0.0;
                    $taxTotal = 0.0;

                    foreach ($validated['items'] as $itemData) {
                        // Per baris faktur (id); payload lama tanpa id dicocokkan per product_id.
                        $item = ! empty($itemData['id'])
                            ? $invoice->invoiceItem()->whereKey((int) $itemData['id'])->first()
                            : $invoice->invoiceItem()->where('product_id', $itemData['product_id'])->first();
                        if ($item) {
                            $price = (float) $itemData['price'];
                            $poPrice = (float) ($item->po_price ?? $price);
                            $qty = (float) $item->quantity;
                            $lineTotal = round($price * $qty, 2);
                            $lineTax = round($lineTotal * (\App\Support\LineAmounts::effectiveRate((float) $item->tax_rate) / 100), 2);   // 12% → 11% efektif
                            $lineVariance = round(($price - $poPrice) * $qty, 2);

                            $item->update([
                                'price' => $price,
                                'subtotal' => $lineTotal,
                                'total' => $lineTotal,
                                'tax_amount' => $lineTax,
                            ]);

                            $subtotal += $lineTotal;
                            $taxTotal += $lineTax;
                            $totalVariance += $lineVariance;
                        }
                    }

                    $otherFee = $newFee;
                    $total = round($subtotal + $taxTotal + $otherFee, 2);

                    $invoice->update([
                        'subtotal' => $subtotal,
                        'dpp' => $subtotal,
                        'total' => $total,
                        'price_variance_amount' => round($totalVariance, 2),
                        'tax_adjustment' => null,   // baris dihitung ulang dari angka sistem; penyesuaian diterapkan lagi di bawah
                    ]);
                    $invoice->forceFill(['dpp_nilai_lain' => $this->dppNilaiLain($subtotal, $taxTotal)])->saveQuietly();
                }

                // DPP/PPN sesuai Faktur Pajak supplier (Finance, selisih maks. Rp500); baris dihitung ulang = mulai dari angka sistem
                if ($request->has('faktur_dpp') || $request->has('faktur_ppn') || ! empty($validated['items'])) {
                    app(PurchaseInvoiceTaxAdjustment::class)->apply($invoice->refresh(), $this->moneyInput($request, 'faktur_dpp'), $this->moneyInput($request, 'faktur_ppn'), $request->user());
                    $invoice->refresh();
                }

                // Jika aksi adalah update & post, posting ke GL & AP
                if ($action === 'update_and_post') {
                    $this->accountingService->postAndApproveInvoice($invoice);
                }
            });

            $msg = ($action === 'update_and_post')
                ? "Faktur Pembelian {$invoice->invoice_number} berhasil diperbarui dan diposting ke Hutang Usaha."
                : "Faktur Pembelian {$invoice->invoice_number} berhasil diperbarui.";
            if ($invoice->fresh()->tax_adjustment) {
                $msg .= ' DPP/PPN disamakan dengan Faktur Pajak supplier — mohon informasikan ke Finance Manager.';
            }

            return redirect()->route('pembelian.invoices.show', $invoice)->with('success', $msg);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('PurchaseInvoiceController@update failed: ' . $e->getMessage());
            return back()->withInput()->with('error', 'Gagal memperbarui Faktur Pembelian: ' . $e->getMessage());
        }
    }

    /**
     * Biaya lain dari supplier barang (other_fee JSON). Baris `fees[]` (landed cost v2 Step 1) membawa tanda masuk_hpp:
     * 1 = diserap ke HPP barang invoice (Dr 2100.20 lalu serapan), 0 = beban seperti dulu. Field lama `other_fee` (satu angka,
     * mis. dari API) tetap beban tanpa tanda. null bila keduanya tidak dikirim.
     */
    private function feeLines(array $validated): ?array
    {
        if (! array_key_exists('fees', $validated) && ! array_key_exists('other_fee', $validated)) {
            return null;
        }
        $lines = [];
        if ((float) ($validated['other_fee'] ?? 0) > 0) {
            $lines[] = ['name' => 'Ongkir / Biaya Lain', 'amount' => round((float) $validated['other_fee'], 2)];
        }
        foreach ((array) ($validated['fees'] ?? []) as $i => $fee) {
            $amount = round((float) ($fee['amount'] ?? 0), 2);
            $name = trim((string) ($fee['name'] ?? ''));
            if ($amount <= 0) {
                continue;
            }
            if ($name === '') {
                throw ValidationException::withMessages(["fees.{$i}.name" => 'Biaya supplier baris ' . ($i + 1) . ': isi keterangan (mis. Handling, Sea freight).']);
            }
            $lines[] = ['name' => $name, 'amount' => $amount, 'masuk_hpp' => filter_var($fee['masuk_hpp'] ?? true, FILTER_VALIDATE_BOOLEAN)];
        }

        return $lines;
    }

    /**
     * Akun beban untuk biaya supplier tanpa "Masuk HPP" (PINV-20261218-0001, Ko Handy 20 Des 2026): dulu selalu ke 6100
     * yang merupakan akun induk sehingga posting gagal. Sekarang wajib dipilih dari akun beban (bukan induk) bila ada biaya non-HPP.
     */
    private function feeExpenseCoa(array $validated, array $feeLines): ?int
    {
        $hasExpenseFee = collect($feeLines)->contains(fn ($f) => (float) ($f['amount'] ?? 0) > 0 && ! ($f['masuk_hpp'] ?? false));
        if (! $hasExpenseFee) {
            return null;
        }
        $id = (int) ($validated['expense_coa_id'] ?? 0);
        if ($id <= 0) {
            // Tanpa pilihan: tetap pakai akun beban bawaan (config coa.general_expense), kecuali akun itu akun induk
            $default = \App\Models\ChartOfAccount::where('code', config('coa.general_expense'))->first();
            if (! $default || ! $default->children()->exists()) {
                return null;
            }
        }
        if ($id <= 0 || ! ExpenseRequestService::expenseAccountQuery()->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['expense_coa_id' => 'Ada biaya supplier tanpa centang Masuk HPP. Solusi: pilih "Akun beban biaya" (akun beban, bukan akun induk), atau centang Masuk HPP bila biaya itu bagian harga barang.']);
        }

        return $id;
    }

    /** Nilai uang dari form (boleh format "1.576.600"); kosong = null (pakai hitungan sistem). */
    private function moneyInput(Request $request, string $key): ?float
    {
        $raw = $request->input($key);
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        return (float) \App\Helpers\MoneyHelper::safeParse($raw);
    }

    /**
     * DPP Nilai Lain Faktur Pajak (PMK 131/2024): PPN efektif 11% disajikan sebagai 12% × (11/12 × DPP). Nilai PPN rupiah
     * tidak berubah; null bila faktur tanpa PPN atau tarifnya bukan 11% efektif (mis. barang mewah 12% penuh).
     */
    private function dppNilaiLain(float $dpp, float $ppnAmount): ?float
    {
        if ($dpp <= 0 || $ppnAmount <= 0 || abs(($ppnAmount / $dpp) * 100 - 11) > 0.01) {
            return null;
        }

        return round($dpp * 11 / 12, 2);
    }

    /**
     * Hapus faktur pembelian draft.
     */
    public function destroy(Invoice $invoice): RedirectResponse
    {
        if (strtolower((string) $invoice->status) !== Invoice::STATUS_DRAFT) {
            return back()->with('error', 'Hanya Faktur Pembelian berstatus Draft yang dapat dihapus.');
        }

        try {
            DB::transaction(function () use ($invoice) {
                $invoice->invoiceItem()->delete();
                $invoice->delete();
            });

            return redirect()->route('pembelian.invoices.index')
                ->with('success', "Faktur Pembelian {$invoice->invoice_number} berhasil dihapus.");
        } catch (Throwable $e) {
            Log::error('PurchaseInvoiceController@destroy failed: ' . $e->getMessage());
            return back()->with('error', 'Gagal menghapus Faktur Pembelian: ' . $e->getMessage());
        }
    }

    /**
     * Setujui & Posting faktur pembelian draft ke Buku Besar (GL) dan Hutang Dagang (AP).
     */
    public function post(Invoice $invoice): RedirectResponse
    {
        if (strtolower((string) $invoice->status) !== Invoice::STATUS_DRAFT) {
            return back()->with('error', 'Faktur ini sudah diposting sebelumnya.');
        }

        try {
            $this->accountingService->postAndApproveInvoice($invoice);

            return back()->with('success', "Faktur Pembelian {$invoice->invoice_number} berhasil disetujui dan diposting ke Buku Besar serta Hutang Usaha (AP).");
        } catch (Throwable $e) {
            Log::error('PurchaseInvoiceController@post failed: ' . $e->getMessage());
            return back()->with('error', 'Gagal memposting Faktur Pembelian: ' . $e->getMessage());
        }
    }

    /**
     * Batalkan Faktur Pembelian dengan alasan & pembalikkan jurnal akuntansi otomatis.
     */
    public function cancel(Request $request, Invoice $invoice): RedirectResponse
    {
        $request->validate([
            'cancel_reason' => 'required|string|max:500',
        ], [
            'cancel_reason.required' => 'Alasan pembatalan wajib diisi.',
        ]);

        try {
            $this->cancellationService->cancel(
                $invoice,
                $request->cancel_reason,
                null,
                Auth::id()
            );

            return back()->with('success', "Faktur Pembelian {$invoice->invoice_number} berhasil dibatalkan dan entri jurnal akuntansi telah dibalikkan.");
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('PurchaseInvoiceController@cancel failed: ' . $e->getMessage());
            return back()->with('error', 'Gagal membatalkan Faktur Pembelian: ' . $e->getMessage());
        }
    }

    /**
     * Cetak atau unduh dokumen Faktur Pembelian resmi berskala A4 / PDF via DomPDF.
     */
    public function pdf(Invoice $invoice)
    {
        $invoice->loadMissing([
            'supplier',
            'cabang',
            'invoiceItem.product.uom',
            'accountPayable',
        ]);

        $pdf = Pdf::loadView('pembelian.invoice.pdf', compact('invoice'))
            ->setPaper('a4', 'portrait');

        $fileName = 'Faktur-Pembelian-' . str_replace('/', '-', $invoice->invoice_number) . '.pdf';

        return $pdf->stream($fileName);
    }
}
