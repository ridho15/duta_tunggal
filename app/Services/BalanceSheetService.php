<?php

namespace App\Services;

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Service untuk menghitung Neraca (Balance Sheet)
 * Secara otomatis mengambil dari General Ledger berdasarkan klasifikasi COA
 * 
 * Struktur Neraca:
 * ASET = LIABILITAS + EKUITAS
 * 
 * Proses Data Masuk ke Neraca:
 * Transaksi → Buku Besar (General Ledger) → Neraca
 * 
 * Sumber Data:
 * - Pembelian: Persediaan, Kas, Utang Usaha
 * - Produksi: WIP, Barang Jadi
 * - Penjualan: Piutang, Kas, Modal
 * - Kas & Bank: Kas, Utang, Modal
 * - Aset Tetap: Aset Tetap, Akumulasi Penyusutan
 * - Jurnal Umum: Akun-akun sesuai jurnal
 */
class BalanceSheetService
{
    /**
     * Generate Balance Sheet pada tanggal tertentu
     * 
     * @param array $filters ['as_of_date', 'cabang_id', 'display_level', 'show_zero_balance']
     * @return array
     */
    public function generate(array $filters = []): array
    {
        $asOfDate = $filters['as_of_date'] ?? now()->format('Y-m-d');
        $cabangId = $filters['cabang_id'] ?? null;
        $displayLevel = $filters['display_level'] ?? 'all';
        $showZeroBalance = $filters['show_zero_balance'] ?? false;

        // ASET (Assets)
        $allAssets = $this->getAccountsByType('Asset', $asOfDate, $cabangId, null, 'all', true); // Get all assets for totals
        $currentAssets = $allAssets->filter(function ($asset) {
            $isCurrent = $asset->is_current;
            if ($isCurrent === null) {
                $isCurrent = $this->inferCurrentClassification($asset, 'Asset');
            }
            return (bool) $isCurrent;
        });
        $fixedAssets = $allAssets->filter(function ($asset) {
            $isCurrent = $asset->is_current;
            if ($isCurrent === null) {
                $isCurrent = $this->inferCurrentClassification($asset, 'Asset');
            }
            return !(bool) $isCurrent;
        });
        $contraAssets = $this->getAccountsByType('Contra Asset', $asOfDate, $cabangId, null, 'all', true);
        
        $totalCurrentAssets = (float) $currentAssets->sum('balance');
        $totalFixedAssets = (float) $fixedAssets->sum('balance');
        $totalContraAssets = (float) $contraAssets->sum('balance');
        $totalAssets = (float) $allAssets->sum('balance') - $totalContraAssets;

        // LIABILITAS (Liabilities)
        $allLiabilities = $this->getAccountsByType('Liability', $asOfDate, $cabangId, null, 'all', true); // Get all liabilities for totals

        // Debug logging placeholder (moved after classification to avoid referencing undefined variables)
        // Detailed liabilities breakdown logging will be performed after current/long-term classification is computed.

        $currentLiabilities = $allLiabilities->filter(function ($liability) {
            $isCurrent = $liability->is_current;
            if ($isCurrent === null) {
                $isCurrent = $this->inferCurrentClassification($liability, 'Liability');
            }

            return (bool) $isCurrent;
        });
        $longTermLiabilities = $allLiabilities->filter(function ($liability) {
            $isCurrent = $liability->is_current;
            if ($isCurrent === null) {
                $isCurrent = $this->inferCurrentClassification($liability, 'Liability');
            }

            return ! (bool) $isCurrent;
        });
        
        $totalCurrentLiabilities = (float) $currentLiabilities->sum('balance');
        $totalLongTermLiabilities = (float) $longTermLiabilities->sum('balance');
        $totalLiabilities = $totalCurrentLiabilities + $totalLongTermLiabilities;

        // Debug: log per-account liability balances to help diagnose unexpected totals in tests
        try {
            \Illuminate\Support\Facades\Log::debug('BalanceSheetService liabilities breakdown', [
                'liabilities' => $allLiabilities->map(function ($a) { return ['code' => $a->code, 'name' => $a->name, 'balance' => $a->balance, 'debit' => $a->total_debit, 'credit' => $a->total_credit]; })->toArray(),
                'current_codes' => $currentLiabilities->pluck('code')->toArray(),
                'long_term_codes' => $longTermLiabilities->pluck('code')->toArray(),
                'current_sum' => (float) $currentLiabilities->sum('balance'),
                'long_term_sum' => (float) $longTermLiabilities->sum('balance'),
            ]);
        } catch (\Throwable $e) {
            // Swallow logging errors to avoid impacting production behavior
        }

        // Debug: also compute sum of all liability balances directly for comparison
        $debugAllLiabilitiesSum = (float) $allLiabilities->sum('balance');

        // EKUITAS (Equity)
        $equity = $this->getAccountsByType('Equity', $asOfDate, $cabangId, null, 'all', true);
        $totalEquity = (float) $equity->sum('balance');

        // Calculate Retained Earnings (Laba Ditahan) from Income Statement
        $retainedEarnings = $this->calculateRetainedEarnings($asOfDate, $cabangId);
        $totalEquityWithRetained = $totalEquity + $retainedEarnings;

        // Total Liabilities + Equity
        $totalLiabilitiesAndEquity = $totalLiabilities + $totalEquityWithRetained;

        // Check if balanced
        $difference = $totalAssets - $totalLiabilitiesAndEquity;
        $isBalanced = abs($difference) < 0.01; // Allow small rounding diff

        // Now apply display level filtering for the accounts shown in UI
        $displayCurrentAssets = $this->filterAccountsByDisplayLevel($currentAssets, $displayLevel, $showZeroBalance);
        $displayFixedAssets = $this->filterAccountsByDisplayLevel($fixedAssets, $displayLevel, $showZeroBalance);
        $displayContraAssets = $this->filterAccountsByDisplayLevel($contraAssets, $displayLevel, $showZeroBalance);
        $displayCurrentLiabilities = $this->filterAccountsByDisplayLevel($currentLiabilities, $displayLevel, $showZeroBalance);
        $displayLongTermLiabilities = $this->filterAccountsByDisplayLevel($longTermLiabilities, $displayLevel, $showZeroBalance);
        $displayEquity = $this->filterAccountsByDisplayLevel($equity, $displayLevel, $showZeroBalance);

        return [
            'as_of_date' => $asOfDate,
            'cabang_id' => $cabangId,
            'display_level' => $displayLevel,
            'show_zero_balance' => $showZeroBalance,
            
            // ASSETS
            'current_assets' => [
                'accounts' => $displayCurrentAssets,
                'total' => $totalCurrentAssets,
            ],
            'fixed_assets' => [
                'accounts' => $displayFixedAssets,
                'total' => $totalFixedAssets,
            ],
            'contra_assets' => [
                'accounts' => $displayContraAssets,
                'total' => $totalContraAssets,
            ],
            'total_assets' => $totalAssets,
            
            // LIABILITIES
            'current_liabilities' => [
                'accounts' => $displayCurrentLiabilities,
                'total' => $totalCurrentLiabilities,
            ],
            'long_term_liabilities' => [
                'accounts' => $displayLongTermLiabilities,
                'total' => $totalLongTermLiabilities,
            ],
            'total_liabilities' => $totalLiabilities,
            'debug_all_liabilities_sum' => $debugAllLiabilitiesSum,

            // EQUITY
            'equity' => [
                'accounts' => $displayEquity,
                'total' => $totalEquity,
            ],
            'retained_earnings' => $retainedEarnings,
            'total_equity' => $totalEquityWithRetained,
            
            // TOTALS
            'total_liabilities_and_equity' => $totalLiabilitiesAndEquity,
            'is_balanced' => $isBalanced,
            'difference' => $difference,
        ];
    }

    /**
     * Get accounts by type with calculated balances up to a specific date
     * 
     * @param string $type 'Asset', 'Liability', 'Equity', 'Contra Asset'
     * @param string $asOfDate Date to calculate balance up to
     * @param int|null $cabangId
     * @param bool|null $isCurrent true for current, false for non-current, null for all
     * @param string $displayLevel 'totals_only', 'parent_only', 'all', 'with_zero'
     * @param bool $showZeroBalance Whether to show accounts with zero balance
     * @return Collection
     */
    protected function getAccountsByType(
        string $type, 
        string $asOfDate, 
        ?int $cabangId = null,
        ?bool $isCurrent = null,
        string $displayLevel = 'all',
        bool $showZeroBalance = false
    ): Collection {
        // Akun nonaktif ikut dihitung (riwayat saldonya tetap di neraca); yang tanpa saldo & mutasi disaring sesudah dihitung.
        $query = ChartOfAccount::where('type', $type)
            ->whereNull('deleted_at')
            ->orderBy('code');

        // Filter by current/non-current if specified
        if ($isCurrent !== null) {
            // Some installations may not have the `is_current` column on chart_of_accounts.
            // Guard the query by checking the schema and only applying the where clause when the
            // column exists. This avoids SQL errors on older schemas.
            if (Schema::hasColumn('chart_of_accounts', 'is_current')) {
                $query->where('is_current', $isCurrent);
            } else {
                // Schema older than Oct-2025: rely on code prefix inference handled below.
            }
        }

        $accounts = $query->get();

        if ($isCurrent !== null && !Schema::hasColumn('chart_of_accounts', 'is_current')) {
            $accounts = $accounts->filter(function ($account) use ($type, $isCurrent) {
                $inferred = $this->inferCurrentClassification($account, $type);

                return $inferred === null || $inferred === $isCurrent;
            });
        }

        // Pre-load all balances in a single bulk aggregate query to avoid N+1
        // (previously one query per account — 500 accounts = 500+ queries, ~30-60s load time).
        $accountIds = $accounts->pluck('id');

        $balanceMap = $accountIds->isEmpty()
            ? collect()
            : JournalEntry::whereIn('coa_id', $accountIds)
                ->whereDate('date', '<=', $asOfDate)
                ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
                ->groupBy('coa_id')
                ->selectRaw('coa_id, SUM(debit) as total_debit, SUM(credit) as total_credit, COUNT(*) as entries_count')
                ->get()
                ->keyBy('coa_id');

        // Saldo awal COA (opening_balance) tidak berdimensi cabang: disajikan di neraca konsolidasi dan
        // hanya di cabang atribusi saldo awal, agar Σ neraca per cabang = neraca konsolidasi.
        $includeOpening = static::includesOpeningBalance($cabangId);

        return $this->orderAccountsHierarchically($accounts->map(function ($account) use ($balanceMap, $type, $includeOpening) {
            $row = $balanceMap->get($account->id);
            $totalDebit  = (float) ($row->total_debit  ?? 0);
            $totalCredit = (float) ($row->total_credit ?? 0);

            // Calculate balance based on account type (normal balance)
            // Include opening balance in the calculation
            $openingBalance = $includeOpening ? (float) ($account->opening_balance ?? 0) : 0.0;
            $balance = match ($type) {
                'Asset'            => $openingBalance + $totalDebit - $totalCredit,
                'Contra Asset'     => $openingBalance - $totalDebit + $totalCredit,
                'Liability', 'Equity' => $openingBalance - $totalDebit + $totalCredit,
                default            => $openingBalance + $totalDebit - $totalCredit,
            };

            // Create object with balance property
            $accountWithBalance = clone $account;
            $accountWithBalance->balance       = $balance;
            $accountWithBalance->total_debit   = $totalDebit;
            $accountWithBalance->total_credit  = $totalCredit;
            $accountWithBalance->entries_count = (int) ($row->entries_count ?? 0);

            // Add kode and nama aliases for blade compatibility
            $accountWithBalance->kode = $account->code;
            $accountWithBalance->nama = $account->name;

            return $accountWithBalance;
        })->reject(fn ($account) => ! $account->is_active
            && abs((float) $account->balance) <= 0.001
            && $account->entries_count === 0
            && abs((float) ($account->opening_balance ?? 0)) <= 0.001)->values());
    }

    /**
     * Cabang penerima atribusi saldo awal COA (opening_balance tidak punya cabang).
     * config('coa.opening_balance_cabang_id') bila diisi; default cabang pertama (id terkecil, kantor pusat).
     */
    public static function openingBalanceCabangId(): ?int
    {
        $configured = config('coa.opening_balance_cabang_id');
        if (! empty($configured)) {
            return (int) $configured;
        }

        $id = \App\Models\Cabang::withoutGlobalScopes()->whereNull('deleted_at')->orderBy('id')->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * Apakah laporan untuk cabang (atau daftar cabang) ini memuat saldo awal COA. Konsolidasi (tanpa filter) selalu.
     */
    public static function includesOpeningBalance(mixed $cabangIds): bool
    {
        $ids = array_values(array_filter(array_map('intval', (array) $cabangIds)));
        if (empty($ids)) {
            return true;
        }

        $attributed = static::openingBalanceCabangId();

        return $attributed !== null && in_array($attributed, $ids, true);
    }

    protected function orderAccountsHierarchically(Collection $accounts): Collection
    {
        $groupedByParent = $accounts->groupBy(fn ($account) => $account->parent_id ?? 0);
        $ordered = collect();
        $visited = [];

        $appendChildren = function ($parentId) use (&$appendChildren, $groupedByParent, &$ordered, &$visited) {
            $children = ($groupedByParent->get($parentId) ?? collect())
                ->sortBy('code')
                ->values();

            foreach ($children as $account) {
                if (isset($visited[$account->id])) {
                    continue;
                }

                $visited[$account->id] = true;
                $ordered->push($account);
                $appendChildren($account->id);
            }
        };

        $appendChildren(0);

        $orphans = $accounts
            ->filter(fn ($account) => !isset($visited[$account->id]))
            ->sortBy('code')
            ->values();

        foreach ($orphans as $account) {
            if (isset($visited[$account->id])) {
                continue;
            }

            $visited[$account->id] = true;
            $ordered->push($account);
            $appendChildren($account->id);
        }

        return $ordered;
    }

    /**
     * Attempt to infer the "current" classification based on a COA code structure
     * when the schema doesn't provide the dedicated column yet.
     */
    protected function inferCurrentClassification(ChartOfAccount $account, string $type): ?bool
    {
        return static::inferIsCurrent((string) $account->code, $type);
    }

    /**
     * Inferensi lancar/tidak lancar dari kode & tipe akun (dipakai juga oleh ChartOfAccountSeeder dan
     * migrasi backfill chart_of_accounts.is_current). null = tidak dapat disimpulkan / bukan akun neraca A/L.
     */
    public static function inferIsCurrent(string $code, string $type): ?bool
    {
        if (!in_array($type, ['Asset', 'Liability'], true)) {
            return null;
        }

        if ($code === '') {
            return null;
        }

        $prefixMap = [
            'Asset' => [
                true => ['1-1', '1.1', '11', '10', '101', '110'],
                false => ['1-2', '1.2', '12', '13', '120', '130'],
            ],
            'Liability' => [
                true => ['2-1', '2.1', '21', '210'],
                false => ['2-2', '2.2', '22', '230', '24'],
            ],
        ];

        $candidates = $prefixMap[$type] ?? null;

        if (!$candidates) {
            return null;
        }

        foreach ($candidates[true] as $prefix) {
            if (static::codeMatchesPrefix($code, $prefix)) {
                return true;
            }
        }

        foreach ($candidates[false] as $prefix) {
            if (static::codeMatchesPrefix($code, $prefix)) {
                return false;
            }
        }

        return null;
    }

    /**
     * Normalise code comparison so both segmented (1-1xxx) and compact (1100) formats work.
     */
    protected static function codeMatchesPrefix(string $code, string $prefix): bool
    {
        $sanitisedCode = str_replace([' ', '_'], '', $code);
        $sanitisedPrefix = str_replace([' ', '_'], '', $prefix);

        if (ctype_digit($sanitisedPrefix)) {
            $numericCode = preg_replace('/\D+/', '', $sanitisedCode) ?? '';
            return $numericCode !== '' && str_starts_with($numericCode, $sanitisedPrefix);
        }

        return str_starts_with($sanitisedCode, $sanitisedPrefix);
    }

    /**
     * Calculate Retained Earnings from all revenue and expense up to date
     * (Laba Ditahan = Akumulasi Laba/Rugi dari awal sampai tanggal tertentu)
     * 
     * @param string $asOfDate
     * @param int|null $cabangId
     * @return float
     */
    protected function calculateRetainedEarnings(string $asOfDate, ?int $cabangId = null): float
    {
        // Semua akun pendapatan/beban, termasuk yang sudah nonaktif: laba ditahan memuat seluruh riwayat
        $revenueAccounts = ChartOfAccount::where('type', 'Revenue')
            ->whereNull('deleted_at')
            ->pluck('id');

        // Get all expense accounts
        $expenseAccounts = ChartOfAccount::where('type', 'Expense')
            ->whereNull('deleted_at')
            ->pluck('id');

        // Calculate total revenue up to date — single query instead of two separate sum() calls.
        $revenueResult = JournalEntry::whereIn('coa_id', $revenueAccounts)
            ->whereDate('date', '<=', $asOfDate)
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
            ->selectRaw('SUM(credit) as total_credit, SUM(debit) as total_debit')
            ->first();
        $totalRevenue = (float) ($revenueResult->total_credit ?? 0) - (float) ($revenueResult->total_debit ?? 0);

        // Calculate total expense up to date — single query instead of two separate sum() calls.
        $expenseResult = JournalEntry::whereIn('coa_id', $expenseAccounts)
            ->whereDate('date', '<=', $asOfDate)
            ->when($cabangId, fn ($q) => $q->where('cabang_id', $cabangId))
            ->selectRaw('SUM(debit) as total_debit, SUM(credit) as total_credit')
            ->first();
        $totalExpense = (float) ($expenseResult->total_debit ?? 0) - (float) ($expenseResult->total_credit ?? 0);

        // Retained Earnings = Total Revenue - Total Expense
        return $totalRevenue - $totalExpense;
    }

    /**
     * Compare two periods (two different dates)
     * 
     * @param array $date1 ['as_of_date']
     * @param array $date2 ['as_of_date']
     * @param int|null $cabangId
     * @return array
     */
    public function comparePeriods(array $date1, array $date2, ?int $cabangId = null): array
    {
        $period1 = $this->generate([
            'as_of_date' => $date1['as_of_date'],
            'cabang_id' => $cabangId,
        ]);

        $period2 = $this->generate([
            'as_of_date' => $date2['as_of_date'],
            'cabang_id' => $cabangId,
        ]);

        // Build nested comparison structure for view compatibility
        $comparison = [
            'current_assets' => [
                'current' => $period1['current_assets']['total'] ?? 0,
                'previous' => $period2['current_assets']['total'] ?? 0,
                'change' => ($period1['current_assets']['total'] ?? 0) - ($period2['current_assets']['total'] ?? 0),
                'percentage' => ($period2['current_assets']['total'] ?? 0) != 0 
                    ? ((($period1['current_assets']['total'] ?? 0) - ($period2['current_assets']['total'] ?? 0)) / ($period2['current_assets']['total'] ?? 0)) * 100 
                    : 0,
            ],
            'fixed_assets' => [
                'current' => $period1['fixed_assets']['total'] ?? 0,
                'previous' => $period2['fixed_assets']['total'] ?? 0,
                'change' => ($period1['fixed_assets']['total'] ?? 0) - ($period2['fixed_assets']['total'] ?? 0),
                'percentage' => ($period2['fixed_assets']['total'] ?? 0) != 0 
                    ? ((($period1['fixed_assets']['total'] ?? 0) - ($period2['fixed_assets']['total'] ?? 0)) / ($period2['fixed_assets']['total'] ?? 0)) * 100 
                    : 0,
            ],
            'total_assets' => [
                'current' => $period1['total_assets'] ?? 0,
                'previous' => $period2['total_assets'] ?? 0,
                'change' => ($period1['total_assets'] ?? 0) - ($period2['total_assets'] ?? 0),
                'percentage' => ($period2['total_assets'] ?? 0) != 0 
                    ? ((($period1['total_assets'] ?? 0) - ($period2['total_assets'] ?? 0)) / ($period2['total_assets'] ?? 0)) * 100 
                    : 0,
            ],
            'current_liabilities' => [
                'current' => $period1['current_liabilities']['total'] ?? 0,
                'previous' => $period2['current_liabilities']['total'] ?? 0,
                'change' => ($period1['current_liabilities']['total'] ?? 0) - ($period2['current_liabilities']['total'] ?? 0),
                'percentage' => ($period2['current_liabilities']['total'] ?? 0) != 0 
                    ? ((($period1['current_liabilities']['total'] ?? 0) - ($period2['current_liabilities']['total'] ?? 0)) / ($period2['current_liabilities']['total'] ?? 0)) * 100 
                    : 0,
            ],
            'long_term_liabilities' => [
                'current' => $period1['long_term_liabilities']['total'] ?? 0,
                'previous' => $period2['long_term_liabilities']['total'] ?? 0,
                'change' => ($period1['long_term_liabilities']['total'] ?? 0) - ($period2['long_term_liabilities']['total'] ?? 0),
                'percentage' => ($period2['long_term_liabilities']['total'] ?? 0) != 0 
                    ? ((($period1['long_term_liabilities']['total'] ?? 0) - ($period2['long_term_liabilities']['total'] ?? 0)) / ($period2['long_term_liabilities']['total'] ?? 0)) * 100 
                    : 0,
            ],
            'total_liabilities' => [
                'current' => $period1['total_liabilities'] ?? 0,
                'previous' => $period2['total_liabilities'] ?? 0,
                'change' => ($period1['total_liabilities'] ?? 0) - ($period2['total_liabilities'] ?? 0),
                'percentage' => ($period2['total_liabilities'] ?? 0) != 0 
                    ? ((($period1['total_liabilities'] ?? 0) - ($period2['total_liabilities'] ?? 0)) / ($period2['total_liabilities'] ?? 0)) * 100 
                    : 0,
            ],
            'equity' => [
                'current' => $period1['total_equity'] ?? 0,
                'previous' => $period2['total_equity'] ?? 0,
                'change' => ($period1['total_equity'] ?? 0) - ($period2['total_equity'] ?? 0),
                'percentage' => ($period2['total_equity'] ?? 0) != 0 
                    ? ((($period1['total_equity'] ?? 0) - ($period2['total_equity'] ?? 0)) / ($period2['total_equity'] ?? 0)) * 100 
                    : 0,
            ],
            'total_equity' => [
                'current' => $period1['total_equity'] ?? 0,
                'previous' => $period2['total_equity'] ?? 0,
                'change' => ($period1['total_equity'] ?? 0) - ($period2['total_equity'] ?? 0),
                'percentage' => ($period2['total_equity'] ?? 0) != 0 
                    ? ((($period1['total_equity'] ?? 0) - ($period2['total_equity'] ?? 0)) / ($period2['total_equity'] ?? 0)) * 100 
                    : 0,
            ],
            'total_liabilities_and_equity' => [
                'current' => $period1['total_liabilities_and_equity'] ?? 0,
                'previous' => $period2['total_liabilities_and_equity'] ?? 0,
                'change' => ($period1['total_liabilities_and_equity'] ?? 0) - ($period2['total_liabilities_and_equity'] ?? 0),
                'percentage' => ($period2['total_liabilities_and_equity'] ?? 0) != 0 
                    ? ((($period1['total_liabilities_and_equity'] ?? 0) - ($period2['total_liabilities_and_equity'] ?? 0)) / ($period2['total_liabilities_and_equity'] ?? 0)) * 100 
                    : 0,
            ],
        ];

        return $comparison;
    }

    /**
     * Get journal entries for a specific account (for drill-down functionality)
     * 
     * @param int $accountId
     * @param string $asOfDate
     * @param int|null $cabangId
     * @return array
     */
    public function getAccountJournalEntries(
        int $accountId,
        string $asOfDate,
        ?int $cabangId = null
    ): array {
        $account = ChartOfAccount::find($accountId);
        
        if (!$account) {
            return [
                'account' => null,
                'entries' => collect(),
                'total_debit' => 0,
                'total_credit' => 0,
                'balance' => 0,
            ];
        }

        $query = JournalEntry::where('coa_id', $accountId)
            ->whereDate('date', '<=', $asOfDate)
            ->with(['cabang', 'coa']);

        if ($cabangId) {
            $query->where('cabang_id', $cabangId);
        }

        $entries = $query->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $totalDebit = (float) $entries->sum('debit');
        $totalCredit = (float) $entries->sum('credit');

        // Calculate balance based on account type
        $balance = match ($account->type) {
            'Revenue' => $totalCredit - $totalDebit,
            'Expense' => $totalDebit - $totalCredit,
            'Asset', 'Contra Asset' => $totalDebit - $totalCredit,
            'Liability', 'Equity' => $totalCredit - $totalDebit,
            default => 0,
        };

        // Add kode and nama aliases for blade compatibility
        $account->kode = $account->code;
        $account->nama = $account->name;

        return [
            'account' => $account,
            'entries' => $entries,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'balance' => $balance,
            'as_of_date' => $asOfDate,
        ];
    }

    /**
     * Get summary statistics for Balance Sheet
     * 
     * @param array $filters
     * @return array
     */
    public function getSummary(array $filters = []): array
    {
        $data = $this->generate($filters);

        return [
            'total_assets' => $data['total_assets'],
            'total_liabilities' => $data['total_liabilities'],
            'total_equity' => $data['total_equity'],
            'current_ratio' => $data['current_liabilities']['total'] > 0 
                ? $data['current_assets']['total'] / $data['current_liabilities']['total'] 
                : 0.0,
            'debt_to_equity_ratio' => $data['total_equity'] > 0 
                ? $data['total_liabilities'] / $data['total_equity'] 
                : 0.0,
            'working_capital' => $data['current_assets']['total'] - $data['current_liabilities']['total'],
            'is_balanced' => $data['is_balanced'],
        ];
    }

    /**
     * Validate Chart of Accounts classification for Balance Sheet
     * 
     * @return array
     */
    public function validateCOAClassification(): array
    {
        $issues = [];

        // Check for required account types
        $assetCount = ChartOfAccount::where('type', 'Asset')->count();
        $liabilityCount = ChartOfAccount::where('type', 'Liability')->count();
        $equityCount = ChartOfAccount::where('type', 'Equity')->count();

        if ($assetCount === 0) {
            $issues[] = 'Tidak ada akun Asset. Minimal harus ada akun Kas atau Bank.';
        }

        if ($liabilityCount === 0) {
            $issues[] = 'Tidak ada akun Liability. Tambahkan akun Utang jika diperlukan.';
        }

        if ($equityCount === 0) {
            $issues[] = 'Tidak ada akun Equity. Minimal harus ada akun Modal.';
        }

        // Check for current asset/liability flag. Some installations may not have the
        // `is_current` column on the chart_of_accounts table — guard these queries so
        // the validation does not throw SQL errors on older schemas.
        if (Schema::hasColumn('chart_of_accounts', 'is_current')) {
            // Check for current asset flag
            $currentAssetCount = ChartOfAccount::where('type', 'Asset')
                ->where('is_current', true)
                ->count();

            if ($currentAssetCount === 0 && $assetCount > 0) {
                $issues[] = 'Tidak ada akun Current Asset (is_current = true). Set flag untuk Kas, Piutang, Persediaan.';
            }

            // Check for current liability flag
            $currentLiabilityCount = ChartOfAccount::where('type', 'Liability')
                ->where('is_current', true)
                ->count();

            if ($currentLiabilityCount === 0 && $liabilityCount > 0) {
                $issues[] = 'Tidak ada akun Current Liability (is_current = true). Set flag untuk Utang Usaha, Utang Jangka Pendek.';
            }
        } else {
            // Column doesn't exist: set counts to 0 and add an informational issue so the
            // user knows why classification checks couldn't run precisely.
            $currentAssetCount = 0;
            $currentLiabilityCount = 0;
            $issues[] = 'Kolom `is_current` tidak ditemukan pada tabel chart_of_accounts. Validasi klasifikasi tidak lengkap — pertimbangkan menambahkan flag is_current atau perbarui skema.';
        }

        return [
            'is_valid' => empty($issues),
            'issues' => $issues,
            'classification' => [
                'asset_accounts' => $assetCount,
                'current_asset_accounts' => $currentAssetCount,
                'liability_accounts' => $liabilityCount,
                'current_liability_accounts' => $currentLiabilityCount,
                'equity_accounts' => $equityCount,
            ],
        ];
    }

    /**
     * Group accounts by parent (for hierarchical display)
     * 
     * @param Collection $accounts
     * @return Collection
     */
    protected function groupByParent(Collection $accounts): Collection
    {
        return $accounts->groupBy('parent_id')->map(function ($group) {
            return $group->sortBy('code');
        });
    }

    /**
     * Filter accounts based on display level and zero balance settings
     *
     * @param Collection $accounts
     * @param string $displayLevel
     * @param bool $showZeroBalance
     * @return Collection
     */
    protected function filterAccountsByDisplayLevel(Collection $accounts, string $displayLevel, bool $showZeroBalance): Collection
    {
        return $accounts->filter(function ($account) use ($displayLevel, $showZeroBalance) {
            // Filter based on display level
            switch ($displayLevel) {
                case 'totals_only':
                    return false; // Don't show individual accounts, only totals
                case 'parent_only':
                    return $account->parent_id === null; // Only parent accounts
                case 'all':
                default:
                    return true; // Show all accounts
            }
        })->filter(function ($account) use ($showZeroBalance) {
            // Filter zero balance accounts
            if ($showZeroBalance) {
                return true; // Show all accounts including zero balance
            }
            return $account->balance != 0; // Only show accounts with balance
        });
    }
}
