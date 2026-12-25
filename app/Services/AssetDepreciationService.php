<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetDepreciation;
use App\Models\JournalEntry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AssetDepreciationService
{
    /**
     * Generate monthly depreciation for an asset
     */
    public function generateMonthlyDepreciation(Asset $asset, Carbon $date)
    {
        try {
            DB::beginTransaction();

            // Proses ganda (klik dua kali) tidak boleh menyusutkan bulan yang sama dua kali: kunci aset dulu (audit 24 Des 2026).
            Asset::whereKey($asset->id)->lockForUpdate()->first();

            // Check if depreciation already exists for this month
            $existing = AssetDepreciation::where('asset_id', $asset->id)
                ->where('period_month', $date->month)
                ->where('period_year', $date->year)
                ->where('status', 'recorded')
                ->first();
            
            if ($existing) {
                throw new \Exception('Penyusutan untuk periode ini sudah ada');
            }
            
            // Check if asset is already fully depreciated or inactive
            if ($asset->status === 'fully_depreciated') {
                throw new \Exception('Aset sudah disusutkan penuh');
            }

            if (!in_array($asset->status, ['active', 'posted'], true)) {
                throw new \Exception('Aset tidak aktif');
            }
            
            // Check if asset usage date is before depreciation date
            if ($asset->usage_date->gt($date)) {
                throw new \Exception('Tanggal penyusutan tidak boleh sebelum tanggal pakai aset');
            }
            
            // Calculate accumulated depreciation
            $previousTotal = (float) $asset->depreciationEntries()
                ->where('status', 'recorded')
                ->sum('amount');
            
            $remainingDepreciable = max(0.0, (float) ($asset->purchase_cost - $previousTotal - $asset->salvage_value));
            
            if ($remainingDepreciable <= 0.001) {
                if ($asset->status !== 'fully_depreciated') {
                    $asset->updateAccumulatedDepreciation();
                }
                throw new \Exception('Aset sudah disusutkan penuh');
            }

            $amount = min((float) $asset->monthly_depreciation, $remainingDepreciable);
            $newTotal = $previousTotal + $amount;
            $newBookValue = max((float) $asset->salvage_value, (float) ($asset->purchase_cost - $newTotal));
            
            // Create depreciation entry
            $depreciation = AssetDepreciation::create([
                'asset_id' => $asset->id,
                'depreciation_date' => $date,
                'period_month' => $date->month,
                'period_year' => $date->year,
                'amount' => $amount,
                'accumulated_total' => $newTotal,
                'book_value' => $newBookValue,
                'status' => 'recorded',
                'notes' => 'Penyusutan otomatis bulan ' . $date->format('F Y'),
            ]);
            
            // Create journal entries
            $this->createJournalEntries($asset, $depreciation, $date);
            
            // Update asset
            $asset->updateAccumulatedDepreciation();
            
            DB::commit();
            
            return $depreciation;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('AssetDepreciationService generateMonthlyDepreciation failed', [
                'asset_id' => $asset->id,
                'asset_name' => $asset->name,
                'date' => $date->toDateString(),
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }
    
    /**
     * Generate depreciation for all active assets
     */
    public function generateAllMonthlyDepreciation(Carbon $date)
    {
        $assets = Asset::whereIn('status', ['active', 'posted'])
            ->where('usage_date', '<=', $date)
            ->get();
        
        $results = [
            'success' => 0,
            'failed' => 0,
            'errors' => [],
        ];
        
        foreach ($assets as $asset) {
            try {
                $this->generateMonthlyDepreciation($asset, $date);
                $results['success']++;
            } catch (\Exception $e) {
                Log::error('AssetDepreciationService generateAllMonthlyDepreciation item failed', [
                    'asset_id' => $asset->id,
                    'asset_name' => $asset->name,
                    'date' => $date->toDateString(),
                    'error' => $e->getMessage(),
                ]);
                $results['failed']++;
                $results['errors'][] = [
                    'asset' => $asset->name,
                    'error' => $e->getMessage(),
                ];
            }
        }
        
        return $results;
    }
    
    /**
     * Create journal entries for depreciation
     */
    protected function createJournalEntries(Asset $asset, AssetDepreciation $depreciation, Carbon $date)
    {
        $reference = 'DEP-' . $date->format('Ym') . '-' . $asset->id;
        $description = 'Penyusutan ' . $asset->name . ' untuk bulan ' . $date->format('F Y');
        
        $branchId = app(\App\Services\JournalBranchResolver::class)->resolve($asset);
        $departmentId = app(\App\Services\JournalBranchResolver::class)->resolveDepartment($asset);
        $projectId = app(\App\Services\JournalBranchResolver::class)->resolveProject($asset);
        // Debit: Beban Penyusutan
        $debitEntry = JournalEntry::create([
            'coa_id' => $asset->depreciation_expense_coa_id,
            'date' => $date,
            'reference' => $reference,
            'description' => $description,
            'debit' => $depreciation->amount,
            'credit' => 0,
            'journal_type' => 'depreciation',
            'cabang_id' => $branchId,
            'department_id' => $departmentId,
            'project_id' => $projectId,
            'source_type' => AssetDepreciation::class,
            'source_id' => $depreciation->id,
        ]);
        
        // Credit: Akumulasi Penyusutan
        $creditEntry = JournalEntry::create([
            'coa_id' => $asset->accumulated_depreciation_coa_id,
            'date' => $date,
            'reference' => $reference,
            'description' => $description,
            'debit' => 0,
            'credit' => $depreciation->amount,
            'journal_type' => 'depreciation',
            'cabang_id' => $branchId,
            'department_id' => $departmentId,
            'project_id' => $projectId,
            'source_type' => AssetDepreciation::class,
            'source_id' => $depreciation->id,
        ]);
        
        // Link journal entry to depreciation
        $depreciation->journal_entry_id = $debitEntry->id;
        $depreciation->save();
        
        return [$debitEntry, $creditEntry];
    }
    
    /**
     * Reverse depreciation
     */
    public function reverseDepreciation(AssetDepreciation $depreciation)
    {
        try {
            DB::beginTransaction();
            
            // Mark as reversed
            $depreciation->status = 'reversed';
            $depreciation->save();
            
            // Delete related journal entries
            // Per baris (bukan hapus massal) supaya kunci periode Tutup Buku tetap diperiksa (audit 24 Des 2026)
            JournalEntry::where('source_type', AssetDepreciation::class)
                ->where('source_id', $depreciation->id)
                ->get()->each->delete();
            
            // Update asset
            $depreciation->asset->updateAccumulatedDepreciation();
            
            DB::commit();
            
            return true;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('AssetDepreciationService reverseDepreciation failed', [
                'asset_depreciation_id' => $depreciation->id,
                'asset_id' => $depreciation->asset_id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}