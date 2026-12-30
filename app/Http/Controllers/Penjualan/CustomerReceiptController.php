<?php

namespace App\Http\Controllers\Penjualan;

use App\Enums\PaymentStatus;
use App\Helpers\MoneyHelper;
use App\Http\Controllers\Controller;
use App\Models\AccountReceivable;
use App\Models\Cabang;
use App\Models\Customer;
use App\Support\CustomerPicker;
use App\Models\CustomerReceipt;
use App\Models\CustomerReceiptItem;
use App\Models\Deposit;
use App\Models\DepositRefund;
use App\Models\Invoice;
use App\Observers\CustomerReceiptObserver;
use App\Services\CustomerReceiptAllocator;
use App\Services\CustomerReceiptCancellation;
use App\Services\CustomerReceiptReference;
use App\Services\DepositCancellation;
use App\Services\DepositNumberGenerator;
use App\Services\DepositRefundService;
use App\Services\DocumentPrintBuilder;
use App\Services\LedgerPostingService;
use App\Support\CustomerReceiptAccounts;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class CustomerReceiptController extends Controller
{
    protected CustomerReceiptAllocator $allocator;
    protected CustomerReceiptCancellation $cancellation;
    protected CustomerReceiptReference $referenceService;
    protected LedgerPostingService $ledgerService;
    protected DocumentPrintBuilder $docBuilder;

    public function __construct(
        CustomerReceiptAllocator $allocator,
        CustomerReceiptCancellation $cancellation,
        CustomerReceiptReference $referenceService,
        LedgerPostingService $ledgerService,
        DocumentPrintBuilder $docBuilder
    ) {
        $this->allocator = $allocator;
        $this->cancellation = $cancellation;
        $this->referenceService = $referenceService;
        $this->ledgerService = $ledgerService;
        $this->docBuilder = $docBuilder;
    }

    /**
     * Menampilkan daftar Penerimaan Customer / Kwitansi Pelunasan Piutang.
     */
    public function index(Request $request): View
    {
        $tab = $request->query('tab', 'semua');
        $search = $request->query('q');
        $cabangId = $request->query('cabang_id');
        $paymentMethod = $request->query('payment_method');

        $baseQuery = CustomerReceipt::with(['customer', 'cabang', 'coa', 'customerReceiptItem.invoice']);

        // Live counter tabs
        $counts = [
            'semua' => (clone $baseQuery)->count(),
            'paid' => (clone $baseQuery)->whereIn('status', ['Paid', 'paid'])->count(),
            'partial' => (clone $baseQuery)->whereIn('status', ['Partial', 'partial'])->count(),
            'draft' => (clone $baseQuery)->whereIn('status', ['Draft', 'draft'])->count(),
            'cancelled' => (clone $baseQuery)->whereIn('status', ['Cancelled', 'cancelled'])->count(),
        ];

        // KPI agregasi
        $totalReceived = (float) (clone $baseQuery)
            ->whereNotIn('status', ['Cancelled', 'cancelled'])
            ->sum('total_payment');

        $thisMonthReceived = (float) (clone $baseQuery)
            ->whereNotIn('status', ['Cancelled', 'cancelled'])
            ->whereYear('payment_date', now()->year)
            ->whereMonth('payment_date', now()->month)
            ->sum('total_payment');

        $totalArPaid = (float) AccountReceivable::withoutGlobalScopes()->sum('paid');
        $totalArRemaining = (float) AccountReceivable::withoutGlobalScopes()->where('remaining', '>', 0)->sum('remaining');

        $query = clone $baseQuery;

        // Filter tab status
        if ($tab === 'paid') {
            $query->whereIn('status', ['Paid', 'paid']);
        } elseif ($tab === 'partial') {
            $query->whereIn('status', ['Partial', 'partial']);
        } elseif ($tab === 'draft') {
            $query->whereIn('status', ['Draft', 'draft']);
        } elseif ($tab === 'cancelled') {
            $query->whereIn('status', ['Cancelled', 'cancelled']);
        }

        // Filter cabang
        if ($cabangId) {
            $query->where('cabang_id', $cabangId);
        }

        // Filter metode pembayaran
        if ($paymentMethod) {
            $query->where('payment_method', $paymentMethod);
        }

        // Filter pencarian
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('id', 'like', "%{$search}%")
                    ->orWhere('payment_reference', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('customerReceiptItem.invoice', function ($iq) use ($search) {
                        $iq->where('invoice_number', 'like', "%{$search}%");
                    });
            });
        }

        $receipts = $query->orderBy('id', 'desc')->paginate(15)->withQueryString();

        // Tab Titip Dana: deposit customer (uang titipan sebelum ada invoice / kelebihan bayar), bisa dicetak vouchernya
        $counts['titip'] = Deposit::query()->where('from_model_type', Customer::class)->count();
        $deposits = null;
        $sisa = (string) $request->query('sisa', '');
        $depositRemainingTotal = null;
        $refundAccountsByMethod = [];
        if ($tab === 'titip') {
            $depositRemainingTotal = (float) $this->depositListQuery($request)->where('status', 'active')->sum('remaining_amount');
            $deposits = $this->depositListQuery($request)
                ->with(['fromModel', 'paymentCoa', 'createdBy', 'sourceReceipt', 'cancelRequestedBy', 'cancelledBy', 'refunds.coa', 'refunds.requestedBy', 'refunds.approvedBy', 'refunds.rejectedBy'])
                ->orderByDesc('id')->paginate(15)->withQueryString();
            foreach (DepositRefundService::ALLOWED_METHODS as $method) {
                $refundAccountsByMethod[$method] = CustomerReceiptAccounts::options($method);
            }
        }
        $cabangs = Cabang::where('status', true)->get();

        return view('penjualan.receipts.index', compact(
            'receipts',
            'deposits',
            'sisa',
            'depositRemainingTotal',
            'refundAccountsByMethod',
            'counts',
            'tab',
            'search',
            'cabangs',
            'cabangId',
            'paymentMethod',
            'totalReceived',
            'thisMonthReceived',
            'totalArPaid',
            'totalArRemaining'
        ));
    }

    /**
     * Menampilkan form pembuatan Penerimaan Customer (Customer Receipt).
     */
    public function create(Request $request): View
    {
        $preselectedInvoiceId = $request->query('invoice_id');
        $preselectedCustomerId = $request->query('customer_id');

        $initialInvoice = null;
        if ($preselectedInvoiceId) {
            $initialInvoice = Invoice::withoutGlobalScopes()->with(['accountReceivable.customer'])->find($preselectedInvoiceId);
            if ($initialInvoice && !$preselectedCustomerId) {
                $preselectedCustomerId = $initialInvoice->accountReceivable?->customer_id ?? $initialInvoice->customer?->id;
            }
        }

        // Master customer tidak dimuat: customer terpilih + 25 pelanggan berpiutang teratas; sisanya dicari lewat AJAX (debtors_first).
        $customers = CustomerPicker::prefill([$preselectedCustomerId], debtors: 25);

        // Data akun COA yang diperbolehkan per metode pembayaran
        $methods = ['Cash', 'Transfer', 'Giro', 'Cheque', 'Deposit'];
        $coasByMethod = [];
        $defaultCoaByMethod = [];
        foreach ($methods as $method) {
            $coasByMethod[$method] = CustomerReceiptAccounts::options($method);
            $defaultCoaByMethod[$method] = CustomerReceiptAccounts::defaultId($method);
        }

        // Siapkan initial invoices jika customer telah dipilih
        $initialInvoices = [];
        $customerDepositBalance = 0;
        if ($preselectedCustomerId) {
            $initialInvoices = $this->getInvoicesForCustomer((int) $preselectedCustomerId);
            $customerDepositBalance = Deposit::availableForCustomer((int) $preselectedCustomerId);
        }

        return view('penjualan.receipts.create', compact(
            'customers',
            'coasByMethod',
            'defaultCoaByMethod',
            'preselectedCustomerId',
            'preselectedInvoiceId',
            'initialInvoices',
            'customerDepositBalance'
        ));
    }

    /**
     * Daftar Titip Dana dengan filter halaman: pencarian, cabang, dan sisa saldo
     * (sisa=ada: masih ada saldo belum terpakai; sisa=habis: sudah terpakai semua / dibatalkan).
     */
    private function depositListQuery(Request $request)
    {
        $search = trim((string) $request->query('q', ''));
        $cabangId = $request->query('cabang_id');
        $sisa = (string) $request->query('sisa', '');

        return Deposit::query()
            ->where('from_model_type', Customer::class)
            ->when($search !== '', fn ($query) => $query->where(function ($q) use ($search) {
                $q->where('deposit_number', 'like', "%{$search}%")
                    ->orWhere('payment_reference', 'like', "%{$search}%")
                    ->orWhere('note', 'like', "%{$search}%")
                    ->orWhereIn('from_model_id', Customer::query()->where('name', 'like', "%{$search}%")->select('id'));
            }))
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
            ->when($sisa === 'ada', fn ($q) => $q->where('status', 'active')->where('remaining_amount', '>', 0))
            ->when($sisa === 'habis', fn ($q) => $q->where(fn ($w) => $w->where('status', '!=', 'active')->orWhere('remaining_amount', '<=', 0)));
    }

    /** Excel Titip Dana mengikuti filter yang sedang dipakai di tab Titip Dana. */
    public function depositExcel(Request $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $deposits = $this->depositListQuery($request)->with(['fromModel', 'paymentCoa', 'cabang', 'refunds'])->orderBy('id')->get();
        $statusLabel = ['active' => 'Aktif', 'closed' => 'Terpakai habis', 'cancelled' => 'Dibatalkan'];

        $rows = [];
        foreach ($deposits as $i => $d) {
            $received = $d->receivedDate();
            $refunded = (float) $d->refunds->where('status', DepositRefund::STATUS_APPROVED)->sum('amount');
            $rows[] = [
                $i + 1,
                (string) $d->deposit_number,
                $received ? \Illuminate\Support\Carbon::parse($received)->format('d/m/Y') : '',
                $d->fromModel?->code ?? '',
                $d->fromModel?->name ?? '-',
                (string) ($d->cabang?->nama ?? ''),
                trim(($d->payment_method ?: 'Titip Dana').($d->payment_reference ? ' / '.$d->payment_reference : '')),
                $d->paymentCoa ? $d->paymentCoa->code.' '.$d->paymentCoa->name : '',
                (float) $d->amount,
                (float) $d->used_amount,
                $refunded,
                (float) $d->remaining_amount,
                $d->cancelled_at ? 'Dibatalkan' : ($statusLabel[$d->status] ?? (string) $d->status),
                (string) ($d->note ?? ''),
            ];
        }
        $rows[] = ['', 'TOTAL', '', '', '', '', '', '',
            (float) $deposits->sum('amount'),
            (float) $deposits->sum('used_amount'),
            (float) $deposits->sum(fn ($d) => $d->refunds->where('status', DepositRefund::STATUS_APPROVED)->sum('amount')),
            (float) $deposits->sum('remaining_amount'), '', ''];
        $headings = ['No', 'No. Titip', 'Tanggal Terima', 'Kode Customer', 'Customer', 'Cabang', 'Metode / Referensi', 'Akun Kas/Bank', 'Nominal', 'Sudah Terpakai', 'Total Refund', 'Sisa Saldo', 'Status', 'Catatan'];

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\ArrayReportExport($headings, $rows, 'Titip Dana'),
            'titip-dana-'.now()->format('Y-m-d-Hi').'.xlsx'
        );
    }

    /**
     * Endpoint JSON untuk memuat tagihan aktif dan saldo deposit seorang customer.
     */
    public function customerInvoices(Customer $customer): JsonResponse
    {
        $invoices = $this->getInvoicesForCustomer($customer->id);

        // Saldo yang bebas dipakai: dikurangi cadangan verifikasi kasir COD yang belum menjadi penerimaan
        $depositBalance = Deposit::availableForCustomer($customer->id);

        return response()->json([
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone ?? '-',
            ],
            'deposit_balance' => $depositBalance,
            'deposit_balance_formatted' => 'Rp ' . number_format($depositBalance, 0, ',', '.'),
            'invoices' => $invoices,
        ]);
    }

    /**
     * Ambil data invoiceable untuk customer tertentu dalam format array siap pakai.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function getInvoicesForCustomer(int $customerId): array
    {
        return Invoice::invoiceableForCustomer($customerId)
            ->with(['cabang', 'accountReceivable'])
            ->orderBy('id', 'asc')
            ->get()
            ->map(function (Invoice $inv) {
                $ar = $inv->accountReceivable;
                $remaining = $ar ? (float) $ar->remaining : (float) $inv->total;
                $paid = $ar ? (float) $ar->paid : 0.0;
                $invDate = $inv->invoice_date ? Carbon::parse($inv->invoice_date)->format('d/m/Y') : '-';
                $dueDate = $inv->due_date ? Carbon::parse($inv->due_date)->format('d/m/Y') : '-';
                $isOverdue = $inv->due_date && Carbon::parse($inv->due_date)->isPast() && $remaining > 0;

                return [
                    'id' => $inv->id,
                    'invoice_number' => $inv->invoice_number,
                    'invoice_date' => $invDate,
                    'due_date' => $dueDate,
                    'is_overdue' => $isOverdue,
                    'total' => (float) $inv->total,
                    'total_formatted' => 'Rp ' . number_format((float) $inv->total, 0, ',', '.'),
                    'paid' => $paid,
                    'paid_formatted' => 'Rp ' . number_format($paid, 0, ',', '.'),
                    'remaining' => $remaining,
                    'remaining_formatted' => 'Rp ' . number_format($remaining, 0, ',', '.'),
                    'cabang_id' => $inv->cabang_id,
                    'cabang_nama' => $inv->cabang?->nama ?? '-',
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Memproses penyimpanan transaksi Penerimaan Customer.
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'payment_date' => ['required', 'date'],
            'payment_method' => ['required', 'string', 'in:Cash,Transfer,Giro,Cheque,Deposit'],
            'coa_id' => ['required', 'integer', 'exists:chart_of_accounts,id'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'giro_due_date' => ['nullable', 'date'],
            'proof' => ['nullable', 'file', 'mimes:jpeg,png,jpg,pdf', 'max:5120'],
            'notes' => ['nullable', 'string', 'max:500'],
            // Kosong + deposit_amount > 0 = Titip Dana (deposit customer sebelum ada invoice, mis. COD bayar di muka)
            'selected_invoices' => ['nullable', 'array'],
            'selected_invoices.*' => ['integer'],
            'invoice_receipts' => ['nullable', 'array'],
            'overpayment_as_deposit' => ['nullable', 'boolean'],
            'settle_difference' => ['nullable', 'boolean'],
            'adjustments' => ['nullable', 'array', 'max:50'],
            'adjustments.*.invoice_id' => ['nullable', 'integer'],
            'adjustments.*.type' => ['nullable', 'string', 'max:30'],
            'adjustments.*.amount' => ['nullable'],
            'adjustments.*.reference' => ['nullable', 'string', 'max:100'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'submit_token' => ['nullable', 'string', 'max:64'],
        ]);

        // Token per form: klik ganda / kirim ulang form yang sama tidak membuat penerimaan atau titip dana kedua.
        // Kiriman kedua menunggu kiriman pertama selesai (kunci), lalu diarahkan ke dokumen yang sudah tersimpan.
        $tokenKey = filled($validated['submit_token'] ?? null) ? 'receipt-submit:'.Auth::id().':'.$validated['submit_token'] : null;
        if (! $tokenKey) {
            return $this->storeValidated($request, $validated, null);
        }

        $lock = Cache::lock($tokenKey.':lock', 120);
        try {
            $lock->block(20);
        } catch (LockTimeoutException) {
            return back()->withInput()->with('error', 'Penyimpanan sebelumnya dari form ini masih diproses (tombol Simpan terkirim dua kali). '
                .'Solusi: tunggu sebentar, lalu cek daftar Terima Pembayaran sebelum menyimpan ulang agar tidak tercatat dobel.');
        }

        try {
            $done = Cache::get($tokenKey);
            if (is_array($done) && filled($done['url'] ?? null)) {
                return redirect()->to($done['url'])->with('success', ($done['label'] ?? 'Penerimaan ini')
                    .' sudah tersimpan. Tombol Simpan terkirim dua kali, data kedua tidak dibuat.');
            }

            return $this->storeValidated($request, $validated, $tokenKey);
        } finally {
            $lock->release();
        }
    }

    /** Catat bahwa token form sudah menghasilkan dokumen, supaya kiriman ulang token yang sama diarahkan ke sana. */
    private function rememberSubmit(?string $tokenKey, string $url, string $label): void
    {
        if ($tokenKey) {
            Cache::put($tokenKey, ['url' => $url, 'label' => $label], now()->addHours(6));
        }
    }

    private function storeValidated(Request $request, array $validated, ?string $tokenKey): RedirectResponse
    {
        $paymentMethod = $validated['payment_method'];
        $depositOnly = empty($validated['selected_invoices']) && (float) ($validated['deposit_amount'] ?? 0) > 0;

        if (! $depositOnly && empty($validated['selected_invoices'])) {
            throw ValidationException::withMessages([
                'selected_invoices' => 'Pilih minimal satu invoice, atau isi nominal Titip Dana bila customer belum punya tagihan.',
            ]);
        }

        // Validasi referensi untuk metode non-tunai (Transfer, Giro, Cheque)
        if (CustomerReceiptReference::requiresReference($paymentMethod) && empty(trim((string) ($validated['payment_reference'] ?? '')))) {
            $label = CustomerReceiptReference::label($paymentMethod);
            throw ValidationException::withMessages([
                'payment_reference' => "{$label} wajib diisi untuk metode pembayaran {$paymentMethod}.",
            ]);
        }

        // Validasi akun COA sesuai metode pembayaran
        try {
            $this->allocator->assertAccountAllowed((int) $validated['coa_id'], $paymentMethod);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([
                'coa_id' => $e->errors()['coa_id'] ?? 'Akun Kas/Bank tidak sesuai dengan metode pembayaran yang dipilih.',
            ]);
        }

        if ($depositOnly) {
            return $this->storeDepositOnly($request, $validated, $tokenKey);
        }

        // Giro / cek mundur: piutang pindah ke 1122 Piutang Giro Mundur sampai giro cair (Ko Handy 14 Des 2026).
        $giroCoaId = null;
        $isGiro = in_array($paymentMethod, \App\Services\GiroReceiptService::GIRO_METHODS, true);
        if ($isGiro) {
            if (empty($validated['giro_due_date'])) {
                throw ValidationException::withMessages(['giro_due_date' => 'Isi tanggal jatuh tempo giro / cek.']);
            }
            if ($validated['giro_due_date'] < $validated['payment_date']) {
                throw ValidationException::withMessages(['giro_due_date' => 'Tanggal jatuh tempo giro tidak boleh sebelum tanggal terima.']);
            }
            $giroCoaId = \App\Services\GiroReceiptService::giroCoa()->id;
        }

        $allowDepositOverpayment = (bool) ($request->boolean('overpayment_as_deposit'));

        // Potongan (admin bank, PPh dipotong customer, potongan penjualan) ikut melunasi invoice-nya.
        $adjustments = \App\Services\ReceiptAdjustments::normalize(
            $validated['adjustments'] ?? [],
            array_map('intval', $validated['selected_invoices'] ?? []),
            $paymentMethod,
            Auth::user(),
        );

        // Jalankan alokasi pembayaran resmi menggunakan CustomerReceiptAllocator
        $plan = $this->allocator->plan(
            (int) $validated['customer_id'],
            $validated['invoice_receipts'] ?? [],
            $paymentMethod,
            $allowDepositOverpayment,
            null,
            Auth::user(),
            $request->boolean('settle_difference'),
            \App\Services\ReceiptAdjustments::totals($adjustments),
        );

        if ($isGiro && $plan['overpayment'] > 0) {
            throw ValidationException::withMessages([
                'overpayment_as_deposit' => 'Nominal giro / cek harus sama dengan total yang dialokasikan ke invoice (kelebihan giro belum bisa jadi titip dana). Solusi: sesuaikan alokasi, atau catat kelebihannya setelah giro cair.',
            ]);
        }

        $depositAccount = Deposit::customerDepositAccount();
        if ($plan['overpayment'] > 0 && ! $depositAccount) {
            throw ValidationException::withMessages([
                'overpayment_as_deposit' => 'Akun Deposit Pelanggan (' . config('coa.customer_deposit') . ') belum ada di Chart of Account, sehingga kelebihan bayar belum dapat dicatat.',
            ]);
        }

        if (strtolower($paymentMethod) === 'deposit') {
            $needed = round(array_sum($plan['applied']), 2);
            $available = Deposit::availableForCustomer((int) $validated['customer_id']);
            if ($needed > $available + 0.005) {
                throw ValidationException::withMessages([
                    'payment_method' => 'Saldo Deposit Pelanggan yang bebas dipakai hanya ' . MoneyHelper::rupiah($available)
                        . ' (sudah dikurangi saldo yang dicadangkan verifikasi kasir COD), sedangkan pelunasan ' . MoneyHelper::rupiah($needed)
                        . '. Kurangi nominal atau bayar sisanya dengan Tunai/Transfer.',
                ]);
            }
        }

        // Upload berkas bukti bila ada
        $proofPath = null;
        if ($request->hasFile('proof')) {
            $proofPath = $request->file('proof')->store('customer-receipts/proofs', 'local');
        }

        try {
            $receipt = DB::transaction(function () use ($validated, $plan, $proofPath, $paymentMethod, $allowDepositOverpayment, $depositAccount, $isGiro, $giroCoaId, $adjustments) {
            $totalApplied = round(array_sum($plan['applied']), 2);
            $overpayment = round((float) ($plan['overpayment'] ?? 0), 2);
            $firstInvoiceId = array_key_first($plan['applied']);

            $appliedInvoiceIds = array_map('intval', array_keys($plan['applied']));

            // Ambil dan kunci baris Invoice & AccountReceivable secara atomik untuk mencegah race condition pelunasan dobel
            $lockedInvoices = Invoice::withoutGlobalScopes()->whereIn('id', $appliedInvoiceIds)->lockForUpdate()->get()->keyBy('id');
            $lockedArs = AccountReceivable::whereIn('invoice_id', $appliedInvoiceIds)->lockForUpdate()->get()->keyBy('invoice_id');

            foreach ($plan['applied'] as $invId => $allocAmount) {
                $inv = $lockedInvoices->get($invId);
                $ar = $lockedArs->get($invId);
                $remaining = (float) ($ar?->remaining ?? $inv?->total ?? 0);
                $invNum = $inv?->invoice_number ?? "#{$invId}";

                if ($remaining <= 0.01) {
                    throw ValidationException::withMessages([
                        'invoice_receipts' => "Invoice {$invNum} sudah lunas atau tidak memiliki sisa piutang. Transaksi kasir lain mungkin telah memprosesnya.",
                    ]);
                }

                if ($allocAmount > ($remaining + 1.00)) {
                    throw ValidationException::withMessages([
                        'invoice_receipts' => "Nominal alokasi untuk invoice {$invNum} melebihi sisa piutang terkini (tersisa: " . MoneyHelper::rupiah($remaining) . "). Segera muat ulang halaman kasir.",
                    ]);
                }
            }

            // Ambil konteks mata uang dari invoice pertama (bila ada)
            $firstInvoice = $lockedInvoices->get($firstInvoiceId);
            $currencyId = is_numeric($firstInvoice?->currency_id ?? null) ? (int) $firstInvoice->currency_id : null;
            $exchangeRate = (float) ($firstInvoice?->exchange_rate ?? 1.0);
            $exchangeRate = $exchangeRate > 0 ? $exchangeRate : 1.0;

            // 1. Buat CustomerReceipt Header
            $receipt = CustomerReceipt::create([
                'customer_id' => (int) $validated['customer_id'],
                'cabang_id' => $plan['cabang_id'] ?? Auth::user()?->cabang_id,
                'invoice_id' => $firstInvoiceId,
                'selected_invoices' => $appliedInvoiceIds,
                'invoice_receipts' => $plan['applied'],
                'payment_date' => $validated['payment_date'],
                'payment_method' => $paymentMethod,
                'payment_reference' => $validated['payment_reference'] ?? null,
                'bank_name' => $validated['bank_name'] ?? null,
                'proof_path' => $proofPath,
                'coa_id' => $isGiro ? $giroCoaId : (int) $validated['coa_id'],
                'giro_status' => $isGiro ? CustomerReceipt::GIRO_PENDING : null,
                'giro_due_date' => $isGiro ? $validated['giro_due_date'] : null,
                'giro_bank_coa_id' => $isGiro ? (int) $validated['coa_id'] : null,
                'total_payment' => $totalApplied,
                'total_payment_idr' => $totalApplied,
                'overpayment_amount' => $overpayment,
                'notes' => $validated['notes'] ?? null,
                'status' => 'Draft',
                'created_by' => Auth::id(),
                'currency_id' => $currencyId,
                'exchange_rate' => $exchangeRate,
            ]);

            // Peringatkan bila ada referensi ganda
            $this->referenceService->warnIfDuplicate($receipt);

            // Tandai agar observer tidak menduplikasi pemotongan AR
            CustomerReceiptObserver::markArUpdatedInCreate($receipt->id);

            // 2. Buat CustomerReceiptItem dan perbarui Account Receivable
            $allPaid = true;
            $anyPartial = false;

            foreach ($plan['applied'] as $invId => $appliedAmount) {
                $inv = Invoice::withoutGlobalScopes()->find($invId);
                $itemCurrencyId = is_numeric($inv?->currency_id ?? null) ? (int) $inv->currency_id : $currencyId;
                $itemExchangeRate = (float) ($inv?->exchange_rate ?? $exchangeRate);
                $itemExchangeRate = $itemExchangeRate > 0 ? $itemExchangeRate : 1.0;

                // Kas/bank = uang yang benar-benar diterima (termasuk kelebihan kecil yang jadi pendapatan Pembulatan).
                $roundExcess = round((float) ($plan['round_excess'][$invId] ?? 0), 2);
                $invoiceAdjustments = $adjustments[$invId] ?? [];
                $cashAmount = round($appliedAmount - array_sum(array_column($invoiceAdjustments, 'amount')) + $roundExcess, 2);
                if ($cashAmount > 0.004) {
                    CustomerReceiptItem::create([
                        'customer_receipt_id' => $receipt->id,
                        'invoice_id' => $invId,
                        'currency_id' => $itemCurrencyId,
                        'exchange_rate' => $itemExchangeRate,
                        'method' => $paymentMethod,
                        'amount' => $cashAmount,
                        'amount_idr' => $cashAmount,
                        'coa_id' => $receipt->coa_id,
                        'payment_date' => $receipt->payment_date,
                        'selected_invoices' => [$invId],
                    ]);
                }
                foreach ($invoiceAdjustments as $adjustment) {
                    // Dr akun potongan (Biaya Admin Bank / PPh dibayar di muka / Potongan Penjualan), ikut melunasi piutang.
                    CustomerReceiptItem::create([
                        'customer_receipt_id' => $receipt->id,
                        'invoice_id' => $invId,
                        'currency_id' => $itemCurrencyId,
                        'exchange_rate' => $itemExchangeRate,
                        'method' => $adjustment['label'],
                        'amount' => $adjustment['amount'],
                        'amount_idr' => $adjustment['amount'],
                        'coa_id' => $adjustment['coa_id'],
                        'reference' => $adjustment['reference'],
                        'payment_date' => $receipt->payment_date,
                        'selected_invoices' => [$invId],
                    ]);
                }

                // Selisih kecil (<= toleransi) yang dihapuskan: piutang lunas, kas tetap sebesar uang yang diterima (Dr Pembulatan)
                $writeOff = round((float) ($plan['write_off'][$invId] ?? 0), 2);
                if ($writeOff > 0) {
                    CustomerReceiptItem::create([
                        'customer_receipt_id' => $receipt->id,
                        'invoice_id' => $invId,
                        'currency_id' => $itemCurrencyId,
                        'exchange_rate' => $itemExchangeRate,
                        'method' => CustomerReceiptAllocator::WRITE_OFF_METHOD,
                        'amount' => $writeOff,
                        'amount_idr' => $writeOff,
                        'coa_id' => $plan['write_off_coa_id'],
                        'payment_date' => $receipt->payment_date,
                        'selected_invoices' => [$invId],
                    ]);
                    $appliedAmount = round($appliedAmount + $writeOff, 2);
                }
                if ($roundExcess > 0) {
                    // Rincian minus: Cr Pembulatan sebesar kelebihan; jumlah rincian invoice tetap = piutang yang dilunasi.
                    CustomerReceiptItem::create([
                        'customer_receipt_id' => $receipt->id,
                        'invoice_id' => $invId,
                        'currency_id' => $itemCurrencyId,
                        'exchange_rate' => $itemExchangeRate,
                        'method' => CustomerReceiptAllocator::WRITE_OFF_METHOD,
                        'amount' => -$roundExcess,
                        'amount_idr' => -$roundExcess,
                        'coa_id' => $plan['write_off_coa_id'],
                        'payment_date' => $receipt->payment_date,
                        'selected_invoices' => [$invId],
                    ]);
                }

                // Update saldo Piutang (AccountReceivable)
                $ar = AccountReceivable::where('invoice_id', $invId)->first();
                if ($ar) {
                    $newPaid = round((float) $ar->paid + $appliedAmount, 2);
                    $newRemaining = round(max(0, (float) $ar->remaining - $appliedAmount), 2);
                    $arRate = (float) ($ar->exchange_rate ?? $itemExchangeRate);
                    $arRate = $arRate > 0 ? $arRate : 1.0;

                    $ar->update([
                        'paid' => $newPaid,
                        'remaining' => $newRemaining,
                        'paid_original' => round($newPaid / $arRate, 4),
                        'remaining_original' => round($newRemaining / $arRate, 4),
                        'status' => $newRemaining <= 1.00 ? PaymentStatus::PAID->value : ($ar->status ?? PaymentStatus::UNPAID->value),
                    ]);

                    if ($newRemaining <= 1.00) {
                        $inv?->update(['status' => Invoice::STATUS_PAID]);
                        if ($ar->ageingSchedule) {
                            $ar->ageingSchedule->delete();
                        }
                    } else {
                        $allPaid = false;
                        $anyPartial = true;
                        $inv?->update(['status' => Invoice::STATUS_PARTIALLY_PAID]);
                    }
                }
            }

            // Hitung ulang total payment
            $receipt->recalculateTotalPayment();

            // 3. Set Status Akhir & Buat Jurnal Akuntansi
            $finalStatus = $allPaid ? 'Paid' : ($anyPartial ? 'Partial' : 'Paid');
            $receipt->update(['status' => $finalStatus]);

            $this->ledgerService->postCustomerReceipt($receipt->fresh());

            // 4. Catat Kelebihan Bayar sebagai Deposit bila opsi aktif
            if ($overpayment > 0 && $allowDepositOverpayment) {
                $deposit = Deposit::create([
                    'deposit_number' => app(DepositNumberGenerator::class)->generate(),
                    'from_model_type' => Customer::class,
                    'from_model_id' => $receipt->customer_id,
                    'amount' => $overpayment,
                    'used_amount' => 0,
                    'remaining_amount' => $overpayment,
                    'coa_id' => $depositAccount->id,          // akun liabilitas Deposit Pelanggan
                    'payment_coa_id' => $receipt->coa_id,      // akun kas/bank penerima uang
                    'note' => 'Kelebihan bayar dari Penerimaan Customer #' . $receipt->id,
                    'status' => 'active',
                    'created_by' => Auth::id(),
                    'payment_date' => $validated['payment_date'],
                    'payment_method' => $receipt->payment_method,
                    'payment_reference' => $receipt->payment_reference,
                    'cabang_id' => $receipt->cabang_id,
                ]);

                $this->ledgerService->postDeposit($deposit, $receipt->cabang_id ? (int) $receipt->cabang_id : null, (string) $validated['payment_date']);

                $receipt->update(['deposit_id' => $deposit->id]);
            }

            return $receipt;
        });
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        } catch (Throwable $e) {
            return back()->withInput()->with('error', 'Gagal memproses penerimaan: ' . $e->getMessage());
        }

        $this->rememberSubmit($tokenKey, route('penjualan.receipts.show', $receipt->id), 'Penerimaan Customer KW-'.str_pad((string) $receipt->id, 6, '0', STR_PAD_LEFT));

        $msg = "Penerimaan Customer KW-" . str_pad((string) $receipt->id, 6, '0', STR_PAD_LEFT) . " senilai " . MoneyHelper::rupiah($receipt->total_payment) . " berhasil diproses.";
        if ($receipt->deposit_id && $receipt->deposit) {
            $msg .= " Kelebihan " . MoneyHelper::rupiah($receipt->overpayment_amount) . " dicatat sebagai Deposit Customer ({$receipt->deposit->deposit_number}).";
        }
        $adjustmentSum = array_sum(array_map(fn ($lines) => array_sum(array_column($lines, 'amount')), $adjustments));
        if ($adjustmentSum > 0) {
            $msg .= ' Potongan ' . MoneyHelper::rupiah($adjustmentSum) . ' (admin bank / PPh / potongan penjualan) ikut melunasi invoice.';
        }
        $roundShort = array_sum($plan['write_off'] ?? []);
        $roundOver = array_sum($plan['round_excess'] ?? []);
        if ($roundShort > 0 || $roundOver > 0) {
            $msg .= ' Selisih ke Pembulatan:'
                . ($roundShort > 0 ? ' kurang bayar ' . MoneyHelper::rupiah($roundShort) . ' (biaya)' : '')
                . ($roundOver > 0 ? ($roundShort > 0 ? ',' : '') . ' lebih bayar ' . MoneyHelper::rupiah($roundOver) . ' (pendapatan)' : '')
                . '.';
        }

        return redirect()->route('penjualan.receipts.show', $receipt->id)->with('success', $msg);
    }

    /**
     * Titip Dana: uang masuk dari customer yang belum punya tagihan (mis. COD membayar sebelum barang dikirim).
     * Dicatat sebagai Deposit Customer — Dr Kas/Bank / Cr Deposit Pelanggan — dan menambah saldo titip yang dipakai
     * verifikasi kasir untuk SO COD serta pelunasan invoice berikutnya (metode Deposit Pelanggan).
     */
    private function storeDepositOnly(Request $request, array $validated, ?string $tokenKey = null): RedirectResponse
    {
        if ($validated['payment_method'] === 'Deposit') {
            throw ValidationException::withMessages([
                'payment_method' => 'Metode "Deposit Pelanggan" tidak dapat dipakai untuk menambah saldo deposit. Pilih Tunai atau Transfer.',
            ]);
        }
        // Giro/cek belum cair bukan uang di bank: titipan baru dicatat setelah giro cair (Ko Handy 14 Des 2026).
        if (in_array($validated['payment_method'], \App\Services\GiroReceiptService::GIRO_METHODS, true)) {
            throw ValidationException::withMessages([
                'payment_method' => 'Titip dana dengan giro / cek belum bisa dicatat karena dananya belum cair. Solusi: catat titip dana dengan metode Transfer setelah giro cair di rekening.',
            ]);
        }

        $depositAccount = Deposit::customerDepositAccount();
        if (! $depositAccount) {
            throw ValidationException::withMessages([
                'deposit_amount' => 'Akun Deposit Pelanggan (' . config('coa.customer_deposit') . ') belum ada di Chart of Account, sehingga titip dana belum dapat dicatat.',
            ]);
        }

        $amount = round((float) $validated['deposit_amount'], 2);
        $customer = Customer::findOrFail((int) $validated['customer_id']);
        $reference = trim((string) ($validated['payment_reference'] ?? ''));
        $note = 'Titip dana customer (' . $validated['payment_method'] . ($reference !== '' ? ' ' . $reference : '') . ')'
            . (! empty($validated['notes']) ? ' — ' . $validated['notes'] : '');

        $deposit = DB::transaction(function () use ($validated, $amount, $customer, $note, $depositAccount) {
            $deposit = Deposit::create([
                'deposit_number' => app(DepositNumberGenerator::class)->generate(),
                'from_model_type' => Customer::class,
                'from_model_id' => $customer->id,
                'amount' => $amount,
                'used_amount' => 0,
                'remaining_amount' => $amount,
                'coa_id' => $depositAccount->id,               // akun liabilitas Deposit Pelanggan
                'payment_coa_id' => (int) $validated['coa_id'], // akun kas/bank penerima uang
                'note' => mb_substr($note, 0, 255),
                'status' => 'active',
                'created_by' => Auth::id(),
                'payment_date' => $validated['payment_date'],
                'payment_method' => $validated['payment_method'],
                'payment_reference' => $validated['payment_reference'] ?? null,
                'cabang_id' => Auth::user()?->cabang_id,
            ]);

            $this->ledgerService->postDeposit($deposit, Auth::user()?->cabang_id ? (int) Auth::user()->cabang_id : null, (string) $validated['payment_date']);

            return $deposit;
        });

        $this->rememberSubmit($tokenKey, route('penjualan.receipts.index', ['tab' => 'titip']), "Titip dana {$deposit->deposit_number}");
        $balance = Deposit::availableForCustomer($customer->id);

        return redirect()->route('penjualan.receipts.index', ['tab' => 'titip'])->with('success',
            "Titip dana {$customer->name} sebesar " . MoneyHelper::rupiah($amount) . " tercatat ({$deposit->deposit_number}). "
            . 'Saldo titip sekarang ' . MoneyHelper::rupiah($balance) . '. Voucher penerimaan bisa dicetak di tab Titip Dana.');
    }

    /**
     * Menampilkan detail Kwitansi Penerimaan Customer.
     */
    /** No. Bukti Potong (ebupot) PPh sering datang belakangan: boleh diisi/diubah setelah penerimaan dicatat. */
    public function withholdingReference(Request $request, CustomerReceipt $customerReceipt, int $item): RedirectResponse
    {
        $line = $customerReceipt->customerReceiptItem()->whereKey($item)->firstOrFail();
        $withholding = collect(\App\Services\ReceiptAdjustments::types())->filter(fn ($t) => $t['reference'])->pluck('label')->all();
        abort_unless(in_array($line->method, $withholding, true), 422, 'No. Bukti Potong hanya untuk rincian potongan PPh.');
        abort_if($customerReceipt->status === 'Cancelled', 422, 'Penerimaan sudah dibatalkan; No. Bukti Potong tidak bisa diubah.');

        $data = $request->validate(['reference' => ['nullable', 'string', 'max:100']], [
            'reference.max' => 'No. Bukti Potong maksimal 100 karakter.',
        ]);
        $line->update(['reference' => trim((string) ($data['reference'] ?? '')) ?: null]);

        return back()->with('success', 'No. Bukti Potong ' . $line->method . ' tersimpan.');
    }

    public function show(CustomerReceipt $customerReceipt): View
    {
        $customerReceipt->loadMissing([
            'customer',
            'cabang',
            'coa',
            'createdBy',
            'deposit',
            'customerReceiptItem.invoice.accountReceivable',
            'journalEntries',
        ]);

        $user = Auth::user();
        $isSuperAdmin = $user && (
            (method_exists($user, 'canManageAllCabang') && $user->canManageAllCabang())
            || (method_exists($user, 'hasRole') && $user->hasRole(['Super Admin', 'Finance Manager', 'Director']))
        );

        $doc = $this->docBuilder->receipt($customerReceipt);
        $blocker = $this->cancellation->blocker($customerReceipt, $user);
        $canCancel = $blocker === null || ($isSuperAdmin && $this->cancellation->isSuperAdminCancellable($customerReceipt));
        $reversibleJournals = $this->cancellation->reversibleJournals($customerReceipt);

        return view('penjualan.receipts.show', compact('customerReceipt', 'doc', 'blocker', 'canCancel', 'reversibleJournals'));
    }

    /**
     * Cetak dokumen Kwitansi resmi format PDF.
     */
    public function pdf(CustomerReceipt $customerReceipt): Response
    {
        $customerReceipt->loadMissing([
            'customer',
            'cabang',
            'customerReceiptItem.invoice',
            'createdBy',
        ]);

        $doc = $this->docBuilder->receipt($customerReceipt);

        $pdf = Pdf::loadView('pdf.kwitansi', [
            'receipt' => $customerReceipt,
            'doc' => $doc,
        ])->setPaper('a5', 'landscape');

        $filename = 'Kwitansi_KW-' . str_pad((string) $customerReceipt->id, 6, '0', STR_PAD_LEFT) . '.pdf';

        return $pdf->stream($filename);
    }

    /**
     * Voucher Penerimaan Kas/Bank (bukti internal), identik dengan Voucher Pengeluaran di Pembayaran Hutang.
     * Kwitansi tetap untuk customer; voucher ini untuk arsip & tanda tangan internal (permintaan akunting 27 Nov 2026).
     */
    public function voucher(CustomerReceipt $customerReceipt): Response
    {
        abort_unless($customerReceipt->canPrintVoucher(Auth::user()), 403,
            'Anda tidak memiliki akses: Cetak Voucher Penerimaan untuk penerimaan ini. Solusi: voucher dicetak oleh pencatatnya, '
            . 'atau oleh Finance Manager / Owner / Super Admin.');
        $customerReceipt->loadMissing(['customer', 'cabang', 'coa', 'customerReceiptItem.invoice', 'createdBy']);
        $number = str_pad((string) $customerReceipt->id, 6, '0', STR_PAD_LEFT);

        $pdf = Pdf::loadView('penjualan.receipts.voucher', [
            'receipt' => $customerReceipt,
            'voucherNumber' => 'BKM-' . $number,
            'kwitansiNumber' => 'KW-' . $number,
            'company' => $this->docBuilder->company($customerReceipt->cabang, false),
        ])->setPaper('a4', 'portrait');

        return $pdf->stream('Voucher_Penerimaan_BKM-' . $number . '.pdf');
    }

    /** Kasir mengajukan batal titip dana (mis. salah metode Tunai/Transfer); penyetuju membatalkan langsung. */
    public function depositCancelRequest(Request $request, Deposit $deposit, DepositCancellation $cancellation): RedirectResponse
    {
        $reason = trim((string) $request->validate(['reason' => 'required|string|min:10|max:500'])['reason']);
        $user = Auth::user();

        if (DepositCancellation::isApprover($user)) {
            $cancellation->approve($deposit, $user, $reason);

            return redirect()->route('penjualan.receipts.index', ['tab' => 'titip'])->with('success',
                "{$deposit->deposit_number} dibatalkan dan jurnalnya dibalik. Catat ulang titip dana dengan metode yang benar bila perlu.");
        }

        $cancellation->request($deposit, $reason, $user);

        return redirect()->route('penjualan.receipts.index', ['tab' => 'titip'])->with('success',
            "Pengajuan batal {$deposit->deposit_number} terkirim. Menunggu persetujuan Owner atau Finance Manager.");
    }

    public function depositCancelApprove(Deposit $deposit, DepositCancellation $cancellation): RedirectResponse
    {
        $cancellation->approve($deposit, Auth::user());

        return redirect()->route('penjualan.receipts.index', ['tab' => 'titip'])->with('success',
            "{$deposit->deposit_number} dibatalkan dan jurnalnya dibalik. Catat ulang titip dana dengan metode yang benar bila perlu.");
    }

    public function depositCancelReject(Deposit $deposit, DepositCancellation $cancellation): RedirectResponse
    {
        $cancellation->reject($deposit, Auth::user());

        return redirect()->route('penjualan.receipts.index', ['tab' => 'titip'])->with('success',
            "Pengajuan batal {$deposit->deposit_number} ditolak. Titip dana tetap berlaku.");
    }

    /** Mengajukan pengembalian (refund) sebagian/penuh titip dana customer; approver langsung memproses & menjurnal. */
    public function depositRefundRequest(Request $request, Deposit $deposit, DepositRefundService $refundService): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'refund_date' => ['required', 'date'],
            'payment_method' => ['required', 'string', 'in:Cash,Transfer'],
            'coa_id' => ['required', 'integer'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'amount.required' => 'Nominal pengembalian wajib diisi.',
            'amount.min' => 'Nominal pengembalian harus lebih besar dari Rp 0.',
            'refund_date.required' => 'Tanggal pengembalian wajib diisi.',
            'payment_method.in' => 'Pilih metode pengembalian Tunai atau Transfer.',
            'coa_id.required' => 'Pilih akun Kas/Bank pengembalian.',
            'reason.min' => 'Isi alasan pengembalian minimal 10 karakter.',
        ]);

        $user = Auth::user();
        $isApprover = DepositRefundService::isApprover($user);
        $refund = $refundService->request($deposit, $validated, $user, autoApprove: $isApprover);

        if ($refund->isApproved()) {
            return redirect()->route('penjualan.receipts.index', ['tab' => 'titip'])->with('success',
                "Pengembalian {$refund->refund_number} sebesar Rp " . number_format((float) $refund->amount, 0, ',', '.')
                . " untuk {$deposit->deposit_number} telah disetujui dan dijurnal.");
        }

        return redirect()->route('penjualan.receipts.index', ['tab' => 'titip'])->with('success',
            "Pengajuan pengembalian {$refund->refund_number} terkirim. Menunggu persetujuan Owner atau Finance Manager.");
    }

    public function depositRefundApprove(DepositRefund $depositRefund, DepositRefundService $refundService): RedirectResponse
    {
        $refund = $refundService->approve($depositRefund, Auth::user());

        return redirect()->route('penjualan.receipts.index', ['tab' => 'titip'])->with('success',
            "Pengembalian {$refund->refund_number} sebesar Rp " . number_format((float) $refund->amount, 0, ',', '.')
            . " telah disetujui, saldo titip disesuaikan, dan jurnal telah diposting.");
    }

    public function depositRefundReject(Request $request, DepositRefund $depositRefund, DepositRefundService $refundService): RedirectResponse
    {
        $reason = trim((string) $request->input('rejection_reason', ''));
        $refund = $refundService->reject($depositRefund, Auth::user(), $reason !== '' ? $reason : null);

        return redirect()->route('penjualan.receipts.index', ['tab' => 'titip'])->with('success',
            "Pengajuan pengembalian {$refund->refund_number} ditolak. Saldo titip dana tetap tersedia.");
    }

    /** Voucher Penerimaan Kas/Bank untuk titip dana customer (deposit), format sama dengan voucher penerimaan biasa. */
    public function depositVoucher(Deposit $deposit): Response
    {
        if ($deposit->sourceReceipt()->exists()) {
            abort(422, 'Titip dana ini berasal dari kelebihan bayar; uangnya sudah tercantum di voucher penerimaan KW-'
                . str_pad((string) $deposit->sourceReceipt->id, 6, '0', STR_PAD_LEFT) . '. Solusi: cetak voucher dari penerimaan tersebut.');
        }
        abort_unless($deposit->canPrintVoucher(Auth::user()), 403,
            'Anda tidak memiliki akses: Cetak Voucher Penerimaan untuk titip dana ini. Solusi: voucher dicetak oleh pencatatnya, '
            . 'atau oleh Finance Manager / Owner / Super Admin.');
        $deposit->loadMissing(['fromModel', 'paymentCoa', 'coa', 'createdBy', 'cabang']);
        $cabang = $deposit->cabang ?? $deposit->createdBy?->cabang;

        // Bentuk data sama dengan penerimaan agar memakai template voucher yang sama
        $view = (object) [
            'status' => $deposit->status === 'active' || $deposit->status === 'closed' ? 'paid' : $deposit->status,
            'customer' => $deposit->fromModel,
            'bank_name' => null,
            'payment_reference' => $deposit->payment_reference,
            'payment_date' => $deposit->receivedDate(),
            'payment_method' => $deposit->payment_method ?: 'Titip Dana',
            'coa' => $deposit->paymentCoa?->getKey() ? $deposit->paymentCoa : null,
            'cabang' => $cabang,
            'customerReceiptItem' => collect(),
            'overpayment_amount' => 0,
            'total_payment' => $deposit->amount,
            'notes' => $deposit->note,
            'createdBy' => $deposit->createdBy,
        ];

        $pdf = Pdf::loadView('penjualan.receipts.voucher', [
            'receipt' => $view,
            'voucherNumber' => 'BKM-' . $deposit->deposit_number,
            'kwitansiNumber' => $deposit->deposit_number,
            'company' => $this->docBuilder->company($cabang, false),
            'deposit' => $deposit,
        ])->setPaper('a4', 'portrait');

        return $pdf->stream('Voucher_Penerimaan_BKM-' . $deposit->deposit_number . '.pdf');
    }

    /**
     * Membatalkan Penerimaan Customer secara resmi (Reversal Jurnal & Pengembalian Piutang).
     */
    public function cancel(Request $request, CustomerReceipt $customerReceipt): RedirectResponse
    {
        $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'reason.min' => 'Alasan pembatalan wajib diisi minimal 10 karakter.',
        ]);

        try {
            $user = Auth::user();
            $isSuperAdmin = $user && (
                (method_exists($user, 'canManageAllCabang') && $user->canManageAllCabang())
                || (method_exists($user, 'hasRole') && $user->hasRole(['Super Admin', 'Finance Manager', 'Director']))
            );

            $this->cancellation->cancel($customerReceipt, (string) $request->input('reason'), $user, force: $isSuperAdmin);
            return redirect()->route('penjualan.receipts.show', $customerReceipt->id)
                ->with('success', 'Penerimaan Customer berhasil dibatalkan secara resmi. Jurnal pembalik telah diposting, mutasi deposit telah disesuaikan, dan piutang tagihan telah dikembalikan.');
        } catch (ValidationException $e) {
            return redirect()->route('penjualan.receipts.show', $customerReceipt->id)
                ->withErrors($e->errors());
        } catch (Throwable $e) {
            return redirect()->route('penjualan.receipts.show', $customerReceipt->id)
                ->with('error', 'Gagal membatalkan penerimaan: ' . $e->getMessage());
        }
    }
}
