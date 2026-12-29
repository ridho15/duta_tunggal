<?php

namespace App\Http\Controllers\Penjualan;

use App\Http\Controllers\Controller;
use App\Models\AccountReceivable;
use App\Models\Cabang;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\SaleOrder;
use App\Models\SuratJalan;
use App\Services\InvoiceService;
use App\Services\SalesInvoiceLineBuilder;
use App\Services\SalesInvoiceTaxResolver;
use App\Support\CurrencyConversionResolver;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SalesInvoiceController extends Controller
{
    protected InvoiceService $invoiceService;
    protected SalesInvoiceLineBuilder $lineBuilder;
    protected SalesInvoiceTaxResolver $taxResolver;

    public function __construct(
        InvoiceService $invoiceService,
        SalesInvoiceLineBuilder $lineBuilder,
        SalesInvoiceTaxResolver $taxResolver
    ) {
        $this->invoiceService = $invoiceService;
        $this->lineBuilder = $lineBuilder;
        $this->taxResolver = $taxResolver;
    }

    /**
     * Menampilkan daftar Faktur Penjualan (Sales Invoice).
     */
    public function index(Request $request): View
    {
        $tab = $request->query('tab', 'semua');
        $search = $request->query('q');
        $cabangId = $request->query('cabang_id');

        // Query dasar invoice penjualan
        $baseQuery = Invoice::with(['cabang', 'invoiceItem.product', 'accountReceivable'])
            ->withSum(
                ['creditNotes as issued_credit_notes_total' => fn ($q) => $q->where('status', CreditNote::STATUS_ISSUED)],
                'total'
            )
            ->where(function ($q) {
                $q->where('from_model_type', SuratJalan::class)
                  ->orWhere('from_model_type', SaleOrder::class)
                  ->orWhereNotNull('surat_jalan_ids');
            });

        // Hitung live counter status
        $counts = [
            'semua' => (clone $baseQuery)->count(),
            'unpaid' => (clone $baseQuery)->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIALLY_PAID, 'sent'])->count(),
            'overdue' => (clone $baseQuery)->where('status', '!=', Invoice::STATUS_PAID)->where('due_date', '<', today())->count(),
            'paid' => (clone $baseQuery)->where('status', Invoice::STATUS_PAID)->count(),
        ];

        // Total nominal piutang belum tertagih (berdasarkan sisa bersih AR, bukan bruto faktur)
        $unpaidInvoiceIds = (clone $baseQuery)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIALLY_PAID, 'sent'])
            ->pluck('id');
        $totalUnpaidAmount = (float) AccountReceivable::whereIn('invoice_id', $unpaidInvoiceIds)->sum('remaining');

        $query = clone $baseQuery;

        // Filter tab
        if ($tab === 'unpaid') {
            $query->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIALLY_PAID, 'sent']);
        } elseif ($tab === 'overdue') {
            $query->where('status', '!=', Invoice::STATUS_PAID)->where('due_date', '<', today());
        } elseif ($tab === 'paid') {
            $query->where('status', Invoice::STATUS_PAID);
        }

        // Filter cabang
        if ($cabangId) {
            $query->where('cabang_id', $cabangId);
        }

        // Pencarian multi-kolom
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                  ->orWhere('customer_name', 'like', "%{$search}%");
            });
        }

        $invoices = $query->orderBy('id', 'desc')->paginate(15)->withQueryString();
        $cabangs = Cabang::where('status', true)->get();

        return view('penjualan.invoices.index', compact('invoices', 'counts', 'totalUnpaidAmount', 'tab', 'search', 'cabangs', 'cabangId'));
    }

    /**
     * Form Buat Faktur Penjualan (Pilih Customer > SO > centang SJ).
     */
    public function create(Request $request): View
    {
        $soId = $request->query('so_id');
        $sjId = $request->query('sj_id');

        $activeCabang = Auth::user()->cabang ?? Cabang::first();

        // Cari Surat Jalan yang Terbit (STATUS_ISSUED = 1) dan belum pernah difakturkan
        $availableSJs = SuratJalan::with([
            'deliveryOrder.salesOrders.customer',
            'deliveryOrder.salesOrders.quotation',
            'deliveryOrder.salesOrders.cabang',
            'deliveryOrder.deliveryOrderItem.product.uom',
            'cabang',
        ])
        ->where('status', SuratJalan::STATUS_ISSUED)
        // Ko Handy 21 Nov: SJ yang sudah terbentuk boleh langsung dilanjutkan ke Invoice (barang sudah keluar dari gudang saat SJ dibuat).
        // Belum diinvoice disaring di query (satu baca tabel invoices), bukan satu query JSON_CONTAINS per SJ.
        ->invoiced(false)
        ->orderBy('id', 'desc')
        ->get();

        // Kelompokkan Surat Jalan berdasarkan SO
        $groupedSJs = [];
        foreach ($availableSJs as $sj) {
            $primarySO = $sj->deliveryOrder->flatMap->salesOrders->first();
            if ($primarySO) {
                if (!isset($groupedSJs[$primarySO->id])) {
                    // Cari term customer jika ada
                    $customer = $primarySO->customer;
                    $groupedSJs[$primarySO->id] = [
                        'so_id' => $primarySO->id,
                        'so_number' => $primarySO->so_number,
                        'customer' => $customer,
                        'customer_id' => $customer?->id,
                        'cabang' => $primarySO->cabang,
                        'tipe_pajak' => $primarySO->tipe_pajak ?? 'None',
                        'ppn_rate' => $primarySO->ppn_rate ?? 0,
                        'shipping_cost' => (float)$primarySO->shipping_cost,
                        'tempo' => $primarySO->tempoBerlaku(),
                        'tempo_khusus' => (bool) ($primarySO->quotation_id && $primarySO->quotation?->tempo_khusus),
                        'tempo_master_kosong' => (int) ($customer?->tempo_kredit ?? 0) <= 0,
                        'surat_jalans' => [],
                    ];
                }
                $groupedSJs[$primarySO->id]['surat_jalans'][] = $sj;
            }
        }

        // Daftar customer yang punya SJ belum difaktur (untuk filter Nama Konsumen — kontrol Manager/Direktur, Ko Handy 10 Nov).
        $customerFilterOptions = collect($groupedSJs)
            ->filter(fn ($g) => $g['customer'])
            ->keyBy('customer_id')
            ->map(fn ($g) => ['id' => $g['customer_id'], 'name' => $g['customer']->name])
            ->sortBy('name')->values();

        // Bila Nama Konsumen dipilih, hanya SJ milik konsumen tsb yang tampil.
        $customerId = $request->query('customer_id');
        if ($customerId) {
            $groupedSJs = array_filter($groupedSJs, fn ($g) => (string) $g['customer_id'] === (string) $customerId);
        }

        $canEditPpn = self::mayEditPpn(Auth::user());
        $ppnExemptReasons = self::PPN_EXEMPT_REASONS;

        return view('penjualan.invoices.create', compact('groupedSJs', 'availableSJs', 'activeCabang', 'soId', 'sjId', 'customerFilterOptions', 'customerId', 'canEditPpn', 'ppnExemptReasons'));
    }

    /** Alasan PPN 0% (customer berfasilitas bebas PPN, Ko Handy 5 Des 2026). */
    public const PPN_EXEMPT_REASONS = ['Kawasan Berikat', 'BUMN', 'Bendahara Negara', 'Lainnya'];

    /** PPN 0% saat buat invoice: Owner / Super Admin / Accounting / Finance Manager (+ duplikatnya) yang dicentang. */
    public static function mayEditPpn($user): bool
    {
        return $user && \App\Support\Access::allows('penjualan.invoices.ppn', $user) && (\App\Support\Access::isSuper($user)
            || $user->roles->contains(fn ($role) => \App\Support\AccessDefaults::roleMayHold($role, 'penjualan.invoices.ppn')));
    }

    /**
     * Ongkir = DPP (sebelum PPN). PPN memakai tarif & aturan DPP Nilai Lain yang sama dengan baris barang.
     *
     * @return array{dpp: float, ppn: float}
     */
    private function shippingAmounts(float $ongkir, array $taxData): array
    {
        if ($ongkir <= 0) {
            return ['dpp' => 0.0, 'ppn' => 0.0];
        }
        $type = ! in_array($taxData['tipe_pajak'] ?? 'None', ['Inklusif', 'Eksklusif'], true) || (float) ($taxData['ppn_rate'] ?? 0) <= 0 ? 'Non Pajak' : 'Eksklusif';
        $calc = \App\Support\LineAmounts::calculate(1, $ongkir, 0, (float) ($taxData['ppn_rate'] ?? 0), $type, SalesInvoiceLineBuilder::invoiceDecimals());

        return ['dpp' => (float) $calc['dpp'], 'ppn' => (float) $calc['ppn']];
    }

    /**
     * Menyimpan dan menerbitkan Faktur Penjualan resmi.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'surat_jalan_ids' => 'required|array|min:1',
            'surat_jalan_ids.*' => 'exists:surat_jalans,id',
            'invoice_date' => 'required|date',
            'cabang_id' => 'nullable|exists:cabangs,id',
            'other_fee' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:500',
            'ppn_mode' => 'nullable|in:so,zero',
            'ppn_exempt_reason' => 'required_if:ppn_mode,zero|nullable|in:' . implode(',', self::PPN_EXEMPT_REASONS),
            'ppn_exempt_note' => 'required_if:ppn_exempt_reason,Lainnya|nullable|string|max:200',
        ], [
            'ppn_exempt_reason.required_if' => 'Alasan PPN 0% belum dipilih. Solusi: pilih Kawasan Berikat, BUMN, Bendahara Negara, atau Lainnya.',
            'ppn_exempt_reason.in' => 'Alasan PPN 0% tidak dikenal. Solusi: pilih dari daftar.',
            'ppn_exempt_note.required_if' => 'Alasan "Lainnya" perlu keterangan. Solusi: tulis dasar fasilitas bebas PPN customer ini.',
        ]);

        $ppnZero = ($validated['ppn_mode'] ?? 'so') === 'zero';
        if ($ppnZero && ! self::mayEditPpn(Auth::user())) {
            abort(403, 'PPN 0% hanya bisa dipilih Accounting / Finance Manager / Super Admin / Owner. Solusi: minta salah satu dari mereka menerbitkan invoice ini.');
        }
        $ppnExemptReason = $ppnZero
            ? trim($validated['ppn_exempt_reason'] . (filled($validated['ppn_exempt_note'] ?? null) ? ': ' . $validated['ppn_exempt_note'] : ''))
            : null;

        $selectedSjIds = $validated['surat_jalan_ids'];

        $invoice = DB::transaction(function () use ($validated, $selectedSjIds, $ppnZero, $ppnExemptReason) {
            // Lock Surat Jalan rows atomically with lockForUpdate to prevent concurrent double-billing
            $sjs = SuratJalan::with([
                'deliveryOrder.salesOrders.customer',
                'deliveryOrder.deliveryOrderItem.product',
                'cabang',
            ])->whereIn('id', $selectedSjIds)->lockForUpdate()->get();

            if ($sjs->count() !== count($selectedSjIds)) {
                throw ValidationException::withMessages([
                    'surat_jalan_ids' => 'Satu atau lebih Surat Jalan tidak ditemukan.',
                ]);
            }

            // 1. Validasi status Surat Jalan wajib Terbit & belum difakturkan
            foreach ($sjs as $sj) {
                if ($sj->status !== SuratJalan::STATUS_ISSUED) {
                    throw ValidationException::withMessages([
                        'surat_jalan_ids' => "Surat Jalan {$sj->sj_number} berstatus {$sj->status_label}. Hanya Surat Jalan berstatus Terbit yang dapat dibuatkan faktur.",
                    ]);
                }
                if ($sj->isInvoiced()) {
                    throw ValidationException::withMessages([
                        'surat_jalan_ids' => "Surat Jalan {$sj->sj_number} sudah pernah difakturkan pada invoice aktif lain.",
                    ]);
                }
            }

            // 2. Validasi keseragaman Cabang & Customer
            $cabangIds = $sjs->pluck('cabang_id')->unique()->values();
            if ($cabangIds->count() > 1) {
                throw ValidationException::withMessages([
                    'surat_jalan_ids' => 'Penggabungan Surat Jalan hanya diizinkan untuk cabang yang sama.',
                ]);
            }

            $allSos = $sjs->flatMap(fn ($sj) => $sj->deliveryOrder)->flatMap(fn ($do) => $do->salesOrders)->unique('id')->values();
            if ($allSos->count() > 1) {
                throw ValidationException::withMessages([
                    'surat_jalan_ids' => 'Surat Jalan dalam satu faktur harus berasal dari Sales Order yang sama.',
                ]);
            }

            $primarySo = $allSos->first();
            $customer = $primarySo?->customer;
            // Cabang faktur = cabang Surat Jalan; cadangan cabang user. Tanpa angka tetap 1 (laporan 9 Des 2026).
            $cabangId = $sjs->pluck('cabang_id')->filter()->first() ?? $validated['cabang_id'] ?? Auth::user()->cabang_id;
            if (! $cabangId || ! \App\Models\Cabang::whereKey($cabangId)->exists()) {
                throw ValidationException::withMessages([
                    'surat_jalan_ids' => 'Cabang faktur tidak bisa ditentukan: Surat Jalan tidak punya cabang dan akun Anda tidak terhubung ke cabang. Solusi: hubungkan akun Anda ke cabang di Pengaturan User, lalu coba lagi.',
                ]);
            }

            $taxData = app(SalesInvoiceTaxResolver::class)->resolveFromSaleOrder($primarySo);
            $taxable = ($taxData['ppn_rate'] ?? 0) > 0;

            // Faktur ulang setelah pembatalan memakai nomor faktur yang dibatalkan (Rey 12 Des 2026);
            // faktur batal diberi akhiran -BATAL supaya nomor tetap unik di daftar & pencarian.
            $invoiceNumber = $this->reuseCancelledNumber($sjs->pluck('id')->all())
                ?? $this->invoiceService->generateSalesInvoiceNumber($cabangId, $taxable);

            // Kumpulkan DO dari seluruh SJ
            $allDoIds = $sjs->flatMap(fn ($sj) => $sj->deliveryOrder->pluck('id'))->unique()->values()->all();

            // Hitung baris item barang dari SO & DO
            $lineItems = [];
            $subtotal = 0;
            $totalTax = 0;

            foreach ($sjs as $sj) {
                foreach ($sj->deliveryOrder as $do) {
                    foreach ($do->deliveryOrderItem as $doItem) {
                        $qty = (float) $doItem->quantity;
                        if ($qty <= 0) continue;

                        // Ambil harga satuan dan diskon dari SaleOrderItem terkait
                        $soItem = $doItem->saleOrderItem;
                        $unitPriceGross = $soItem ? (float)$soItem->unit_price : (float)$doItem->product->sell_price;
                        $discountPct = $soItem ? (float)$soItem->discount : 0.0;
                        $taxRate = (float)($taxData['ppn_rate'] ?? 0);
                        $taxType = $taxData['tipe_pajak'] ?? 'None';

                        $attrs = $this->lineBuilder->attributes(
                            $doItem->product_id,
                            $qty,
                            $unitPriceGross,
                            $discountPct,
                            $taxRate,
                            $taxType,
                            $doItem->product->sales_coa_id
                        );

                        if ($ppnZero) {   // DPP tetap, PPN tidak ditagih
                            $attrs['tax_rate'] = 0;
                            $attrs['tax_amount'] = 0;
                            $attrs['total'] = $attrs['subtotal'];
                        }

                        $lineItems[] = $attrs;
                        $subtotal += (float)$attrs['subtotal'];
                        $totalTax += (float)$attrs['tax_amount'];
                    }
                }
            }

            // Ongkir (Ko Handy 29 Nov 2026): diinput di sini (bukan SO), nilai sebelum PPN, masuk DPP dan dikenai PPN
            // seperti barang, dicatat ke akun penjualan barang. Ditagih sekali karena hanya diinput pada faktur ini.
            $shipping = $this->shippingAmounts((float) ($validated['other_fee'] ?? 0), $taxData);
            if ($ppnZero) {
                $shipping['ppn'] = 0.0;
            }
            $totalAmount = $subtotal + $totalTax + $shipping['dpp'] + $shipping['ppn'];
            $dpp = $subtotal + $shipping['dpp'];

            if ($totalAmount <= 0) {
                throw ValidationException::withMessages([
                    'surat_jalan_ids' => 'Invoice bernilai Rp 0 tidak dapat diterbitkan. Pastikan harga satuan dan kuantitas valid.',
                ]);
            }

            // Simpan header invoice
            $inv = Invoice::create([
                'invoice_number' => $invoiceNumber,
                'from_model_type' => SuratJalan::class,
                'from_model_id' => $sjs->first()->id,
                'surat_jalan_ids' => $sjs->pluck('id')->values()->all(),
                'delivery_orders' => $allDoIds,
                'invoice_date' => Carbon::parse($validated['invoice_date']),
                // Dihitung server: tempo lain hanya lewat Penawaran yang disetujui (Ko Handy 29 Des 2026)
                'due_date' => Carbon::parse($validated['invoice_date'])->addDays($primarySo?->tempoBerlaku() ?? \App\Services\SalesOrderService::DEFAULT_TEMPO_PEMBAYARAN),
                'cabang_id' => $cabangId,
                'currency_id' => $primarySo->currency_id ?? \App\Support\CurrencyConversionResolver::resolveCurrencyIdByCode('IDR') ?? \App\Models\Currency::first()?->id,
                'exchange_rate' => (float)($primarySo->exchange_rate ?? 1.0),
                'customer_name' => $customer->name ?? 'Customer Umum',
                'customer_phone' => $customer->phone ?? null,
                'subtotal' => $subtotal,
                'dpp' => $dpp,
                // DPP Nilai Lain (PMK 131/2024) untuk Faktur Pajak; PPN baris = 12% × DPP Nilai Lain (= 11% × DPP)
                'dpp_nilai_lain' => $taxable && ! $ppnZero ? round($dpp * 11 / 12, SalesInvoiceLineBuilder::invoiceDecimals()) : 0,
                'tax' => $totalTax + $shipping['ppn'],
                'other_fee' => [],
                'shipping_dpp' => $shipping['dpp'],
                'shipping_tax' => $shipping['ppn'],
                'total' => $totalAmount,
                'tipe_pajak' => $ppnZero ? 'None' : ($taxData['tipe_pajak'] ?? 'None'),
                'ppn_rate' => $ppnZero ? 0 : ($taxData['ppn_rate'] ?? 0),
                'ppn_exempt_reason' => $ppnExemptReason,
                'status' => Invoice::STATUS_SENT,
            ]);

            // Simpan baris-baris InvoiceItem
            foreach ($lineItems as $line) {
                $inv->invoiceItem()->create($line);
            }

            // Posting jurnal penjualan otomatis
            (new \App\Observers\InvoiceObserver())->postSalesInvoice($inv->fresh());

            return $inv;
        });

        return redirect()->route('penjualan.invoices.show', $invoice->id)
            ->with('success', "Faktur Penjualan {$invoice->invoice_number} berhasil diterbitkan.");
    }

    /**
     * Menampilkan detail Faktur Penjualan.
     */
    public function show(Invoice $invoice): View
    {
        $invoice->loadMissing([
            'invoiceItem.product.uom',
            'cabang',
            'accountReceivable',
        ]);

        $issuedCreditNotes = $invoice->creditNotes()
            ->where('status', CreditNote::STATUS_ISSUED)
            ->orderBy('id')
            ->get();

        $suratJalans = SuratJalan::whereIn('id', $invoice->surat_jalan_ids ?? [])->get();
        $primarySO = ($invoice->from_model_type === SaleOrder::class ? SaleOrder::find($invoice->from_model_id) : null) ?? $suratJalans->flatMap->deliveryOrder->flatMap->salesOrders->first();

        // Hitung nominal bruto, nota kredit terbit, netto, sudah dibayar, dan sisa bersih dari AR
        $creditNoteTotal = (float) $issuedCreditNotes->sum('total');
        $netTotal = max(0.0, (float) $invoice->total - $creditNoteTotal);
        $paidAmount = (float) ($invoice->accountReceivable?->paid ?? 0);
        $isCancelled = in_array(strtolower((string) $invoice->status), ['cancelled', 'canceled'], true);

        if ($isCancelled) {
            $remainingAmount = 0.0;
        } elseif ($invoice->accountReceivable && $invoice->accountReceivable->exists) {
            $remainingAmount = max(0.0, (float) $invoice->accountReceivable->remaining);
        } else {
            $remainingAmount = max(0.0, $netTotal - $paidAmount);
        }

        $cancellation = app(\App\Services\SalesInvoiceCancellation::class);
        $canCancel = \App\Services\SalesInvoiceCancellation::mayCancel(Auth::user());
        $cancelBlocker = $canCancel ? $cancellation->blocker($invoice) : null;

        return view('penjualan.invoices.show', compact(
            'invoice',
            'suratJalans',
            'primarySO',
            'issuedCreditNotes',
            'creditNoteTotal',
            'netTotal',
            'paidAmount',
            'remainingAmount',
            'canCancel',
            'cancelBlocker'
        ));
    }

    /**
     * Nomor faktur batal untuk Surat Jalan yang sama. Mengembalikan null kalau tidak ada,
     * atau kalau nomornya sudah dipakai faktur aktif lain.
     *
     * @param  array<int, int>  $sjIds
     */
    private function reuseCancelledNumber(array $sjIds): ?string
    {
        $cancelled = Invoice::query()
            ->where('from_model_type', SuratJalan::class)
            ->whereIn('status', [Invoice::STATUS_CANCELLED, 'canceled'])
            ->whereIn('from_model_id', $sjIds)
            ->whereNotNull('cancelled_at')
            ->where('invoice_number', 'not like', '%-BATAL%')
            ->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('customer_returns')
                    ->whereColumn('customer_returns.invoice_id', 'invoices.id')
                    ->whereNull('customer_returns.deleted_at')
                    ->where('customer_returns.status', '!=', 'rejected');
            })
            ->latest('cancelled_at')
            ->lockForUpdate()
            ->first();

        if (! $cancelled) {
            return null;
        }

        $number = $cancelled->invoice_number;
        $taken = Invoice::query()
            ->where('invoice_number', $number)
            ->whereKeyNot($cancelled->getKey())
            ->exists();
        if ($taken) {
            return null;
        }

        $suffix = '-BATAL';
        $n = 1;
        while (Invoice::query()->where('invoice_number', $number . $suffix)->exists()) {
            $suffix = '-BATAL' . (++$n);
        }
        $cancelled->forceFill(['invoice_number' => $number . $suffix])->saveQuietly();

        return $number;
    }

    /**
     * Batalkan Faktur Penjualan (mis. salah tanggal): jurnal dibalik, piutang ditutup, Surat Jalan tetap Terbit
     * sehingga bisa difakturkan ulang. Hanya Finance Manager / Owner / Super Admin, dengan alasan.
     */
    public function cancel(Request $request, Invoice $invoice, \App\Services\SalesInvoiceCancellation $cancellation): RedirectResponse
    {
        if (! \App\Services\SalesInvoiceCancellation::mayCancel($request->user())) {
            abort(403, \App\Services\SalesInvoiceCancellation::DENIED);
        }
        $data = $request->validateWithBag('cancelInvoice', ['reason' => ['required', 'string', 'min:10', 'max:500']], [
            'reason.required' => 'Alasan pembatalan wajib diisi.',
            'reason.min' => 'Alasan minimal 10 karakter, mis. "Salah tanggal, seharusnya 12 Des".',
        ]);

        try {
            $cancelled = $cancellation->cancel($invoice, $data['reason'], $request->user());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors(), 'cancelInvoice')->withInput();
        } catch (\App\Exceptions\ClosedPeriodException $e) {
            return back()->withErrors(['reason' => $e->getMessage()], 'cancelInvoice')->withInput();
        }

        $note = filled($cancelled->tax_invoice_number)
            ? ' Faktur pajak ' . $cancelled->tax_invoice_number . ' juga perlu dibatalkan di e-Faktur/Coretax.'
            : '';

        return redirect()->route('penjualan.invoices.show', $cancelled)
            ->with('success', "Faktur {$cancelled->invoice_number} dibatalkan. Jurnal dan piutang sudah dibalik; Surat Jalan bisa difakturkan ulang dengan tanggal yang benar.{$note}");
    }

    /**
     * Cetak PDF Faktur Penjualan resmi (Kop, NPWP, Rekening transfer, rincian PPN).
     */
    public function pdf(Invoice $invoice)
    {
        $invoice->loadMissing(['invoiceItem.product.uom', 'cabang']);

        // A5 bila muat, selain itu A4 (berlanjut) — printer dot matrix.
        // ?inklusif=1: versi tanpa DPP & PPN, harga sudah termasuk pajak (Ko Handy 21 Des 2026)
        $inklusif = request()->boolean('inklusif');
        $pdf = \App\Support\AdaptivePaper::render('pdf.sale-order-invoice', compact('invoice', 'inklusif'));

        return $pdf->stream("Invoice-Penjualan-{$invoice->invoice_number}.pdf");
    }

    /**
     * Mengisi/mengubah No. Faktur Pajak 16 digit pada Faktur Penjualan resmi (UAT-INV-04).
     */
    public function updateTaxNumber(Request $request, Invoice $invoice): RedirectResponse
    {
        $validated = $request->validate([
            'tax_invoice_number' => ['nullable', 'string', 'max:50', new \App\Rules\TaxInvoiceNumber($invoice->getKey())],
        ]);

        app(\App\Services\SalesInvoiceTaxNumber::class)->set($invoice, $validated['tax_invoice_number'] ?? null);

        $msg = filled($validated['tax_invoice_number'] ?? null)
            ? 'No. Faktur Pajak disimpan. Jurnal dan piutang tidak berubah.'
            : 'No. Faktur Pajak dihapus.';

        return redirect()->route('penjualan.invoices.show', $invoice->id)->with('success', $msg);
    }
}
