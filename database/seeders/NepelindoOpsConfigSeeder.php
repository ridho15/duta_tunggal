<?php

namespace Database\Seeders;

use App\Models\ApprovalRule;
use App\Models\Cabang;
use App\Models\ChartOfAccount;
use App\Models\Warehouse;
use App\Services\AccountingSettings;
use App\Services\DocumentNumberService;
use App\Support\WorkHours;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeder idempoten untuk 10 tabel konfigurasi operasional Nepelindo ERP (DNA19A).
 * Aman dijalankan berulang: tidak menimpa konfigurasi/urutan yang sudah diubah pengguna.
 */
class NepelindoOpsConfigSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $cabang = Cabang::withoutGlobalScopes()->orderBy('id')->first();
        $warehouse = Warehouse::withoutGlobalScopes()->orderBy('id')->first();
        if (! $cabang || ! $warehouse) {
            $this->command?->error('Cabang atau gudang utama belum tersedia. Jalankan migrasi V1 terlebih dahulu.');

            return;
        }

        $coaId = fn (string $code): ?int => ChartOfAccount::query()->where('code', $code)->value('id');

        // 1. cash_bank_accounts (nomor rekening dikosongkan agar diisi finance sesuai rekening asli)
        $cashBanks = [
            ['name' => 'Kas Besar', 'bank_name' => null, 'account_number' => null, 'coa' => '1111.01', 'notes' => 'Kas besar operasional DNA19A'],
            ['name' => 'Kas Kecil', 'bank_name' => null, 'account_number' => null, 'coa' => '1111.02', 'notes' => 'Kas kecil harian'],
            ['name' => 'Kas Penjualan', 'bank_name' => null, 'account_number' => null, 'coa' => '1111.03', 'notes' => 'Penerimaan tunai penjualan'],
            ['name' => 'Bank BCA Operasional', 'bank_name' => 'BCA', 'account_number' => null, 'coa' => '1112.01.01', 'notes' => 'Lengkapi nomor rekening BCA asli di menu Kas & Bank'],
            ['name' => 'Bank Mandiri Operasional', 'bank_name' => 'Mandiri', 'account_number' => null, 'coa' => '1112.02.01', 'notes' => 'Lengkapi nomor rekening Mandiri asli di menu Kas & Bank'],
        ];
        foreach ($cashBanks as $cb) {
            $existing = DB::table('cash_bank_accounts')->where('name', $cb['name'])->whereNull('deleted_at')->exists();
            if (! $existing) {
                DB::table('cash_bank_accounts')->insert([
                    'name' => $cb['name'],
                    'bank_name' => $cb['bank_name'],
                    'account_number' => $cb['account_number'],
                    'coa_id' => $coaId($cb['coa']),
                    'notes' => $cb['notes'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 2. tax_settings
        $taxes = [
            ['name' => 'PPN', 'rate' => 11.00, 'effective_date' => '2026-01-01', 'status' => 1, 'type' => 'PPN'],
            ['name' => 'PPh 23', 'rate' => 2.00, 'effective_date' => '2026-01-01', 'status' => 1, 'type' => 'PPH'],
            ['name' => 'PPh 22', 'rate' => 1.50, 'effective_date' => '2026-01-01', 'status' => 0, 'type' => 'PPH'],
        ];
        foreach ($taxes as $tax) {
            $existing = DB::table('tax_settings')->where('name', $tax['name'])->whereNull('deleted_at')->exists();
            if (! $existing) {
                DB::table('tax_settings')->insert($tax + ['created_at' => $now, 'updated_at' => $now]);
            }
        }

        // 3. accounting_settings (11 kunci editable tervalidasi leaf & tipe via AccountingSettings::set)
        $accService = app(AccountingSettings::class);
        $accMap = [
            'accounts_receivable' => '1120',
            'sales_revenue' => '4100.10',
            'sales_discount' => '4110.10',
            'sales_returns' => '4120.10',
            'sales_output_vat' => '2120.06',
            'customer_deposit' => '2160.04',
            'goods_in_transit' => '1140.20',
            'cogs' => '5100.10',
            'inventory' => '1140.10',
            'cash_bank_default' => '1112.01.01',
            'sales_shipping' => '6100.02',
        ];
        foreach ($accMap as $key => $code) {
            $id = $coaId($code);
            if ($id !== null && ! DB::table('accounting_settings')->where('key', $key)->exists()) {
                $accService->set($key, $id);
            }
        }

        // 4. accounting_periods (12 bulan tahun berjalan, status open)
        $year = (int) now()->format('Y');
        for ($month = 1; $month <= 12; $month++) {
            $start = sprintf('%04d-%02d-01', $year, $month);
            $end = date('Y-m-t', strtotime($start));
            DB::table('accounting_periods')->updateOrInsert(
                ['cabang_id' => $cabang->id, 'period_start' => $start, 'period_end' => $end],
                ['status' => 'open', 'updated_at' => $now, 'created_at' => $now]
            );
        }

        // 5. approval_rules (aturan berjenjang default untuk seluruh 4 jenis dokumen)
        $rules = [
            [
                'document_type' => ApprovalRule::TYPE_QUOTATION,
                'label' => 'Quotation s.d. Rp 50 jt',
                'above_amount' => null,
                'up_to_amount' => 50000000.00,
                'roles' => ['Sales Manager', 'Owner', 'Super Admin'],
                'approver_label' => 'Sales Manager',
                'notes' => 'Batas persetujuan penawaran default',
            ],
            [
                'document_type' => ApprovalRule::TYPE_QUOTATION,
                'label' => 'Quotation > Rp 50 jt',
                'above_amount' => 50000000.00,
                'up_to_amount' => null,
                'roles' => ['Owner', 'Super Admin'],
                'approver_label' => 'Owner / Super Admin',
                'notes' => 'Persetujuan penawaran nilai besar',
            ],
            [
                'document_type' => ApprovalRule::TYPE_SALE_ORDER,
                'label' => 'SO s.d. Rp 50 jt',
                'above_amount' => null,
                'up_to_amount' => 50000000.00,
                'roles' => ['Sales Manager', 'Finance Manager', 'Owner', 'Super Admin'],
                'approver_label' => 'Sales / Finance Manager',
                'notes' => 'Persetujuan pesanan penjualan default',
            ],
            [
                'document_type' => ApprovalRule::TYPE_SALE_ORDER,
                'label' => 'SO > Rp 50 jt',
                'above_amount' => 50000000.00,
                'up_to_amount' => null,
                'roles' => ['Owner', 'Super Admin'],
                'approver_label' => 'Owner / Super Admin',
                'notes' => 'Persetujuan pesanan penjualan nilai besar',
            ],
            [
                'document_type' => ApprovalRule::TYPE_CREDIT_NOTE,
                'label' => 'Nota Kredit semua nilai',
                'above_amount' => null,
                'up_to_amount' => null,
                'roles' => ['Finance Manager', 'Owner', 'Super Admin'],
                'approver_label' => 'Finance Manager / Owner',
                'notes' => 'Persetujuan nota kredit default',
            ],
            [
                'document_type' => ApprovalRule::TYPE_PAYMENT_REQUEST,
                'label' => 'Permintaan Bayar s.d. Rp 10 jt',
                'above_amount' => null,
                'up_to_amount' => 10000000.00,
                'roles' => ['Finance Manager', 'Owner', 'Super Admin'],
                'approver_label' => 'Finance Manager',
                'notes' => 'Permintaan bayar non-barang operasional',
            ],
            [
                'document_type' => ApprovalRule::TYPE_PAYMENT_REQUEST,
                'label' => 'Permintaan Bayar > Rp 10 jt',
                'above_amount' => 10000000.00,
                'up_to_amount' => null,
                'roles' => ['Owner', 'Super Admin'],
                'approver_label' => 'Owner / Super Admin',
                'notes' => 'Permintaan bayar non-barang nilai besar',
            ],
        ];
        foreach ($rules as $rule) {
            if (! DB::table('approval_rules')->where('document_type', $rule['document_type'])->where('label', $rule['label'])->exists()) {
                DB::table('approval_rules')->insert([
                    'document_type' => $rule['document_type'],
                    'label' => $rule['label'],
                    'above_amount' => $rule['above_amount'],
                    'up_to_amount' => $rule['up_to_amount'],
                    'roles' => json_encode($rule['roles']),
                    'approver_label' => $rule['approver_label'],
                    'is_active' => 1,
                    'notes' => $rule['notes'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 6. document_sequences (periode bulan berjalan untuk seluruh tipe nomor dokumen)
        $period = now()->format('ym');
        foreach (array_keys(DocumentNumberService::TYPES) as $type) {
            $exists = DB::table('document_sequences')
                ->where('type', $type)
                ->where('cabang_id', $cabang->id)
                ->where('period', $period)
                ->exists();
            if (! $exists) {
                DB::table('document_sequences')->insert([
                    'type' => $type,
                    'cabang_id' => $cabang->id,
                    'period' => $period,
                    'last_number' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 7. work_schedules (nonaktif default agar staf tidak terkunci sebelum jadwal diaktifkan HR)
        if (! DB::table('work_schedules')->whereNull('role_id')->exists()) {
            DB::table('work_schedules')->insert([
                'role_id' => null,
                'enabled' => 0,
                'use_custom' => 0,
                'days' => json_encode(WorkHours::defaultDays()),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            WorkHours::forget();
        }

        // 8. raks (rak standar gudang utama DNA19A)
        $raks = [
            ['code' => 'RAK-A1', 'name' => 'Rak A1 (Utama)', 'description' => 'Area penyimpanan utama bagian depan'],
            ['code' => 'RAK-A2', 'name' => 'Rak A2 (Utama)', 'description' => 'Area penyimpanan utama bagian tengah'],
            ['code' => 'RAK-B1', 'name' => 'Rak B1 (Cadangan)', 'description' => 'Area penyimpanan cadangan'],
            ['code' => 'RAK-B2', 'name' => 'Rak B2 (Berat)', 'description' => 'Area barang ukuran besar / berat'],
            ['code' => 'RAK-TRANSIT', 'name' => 'Rak Transit', 'description' => 'Area penerimaan & persiapan kirim'],
        ];
        foreach ($raks as $rak) {
            $exists = DB::table('raks')->where('warehouse_id', $warehouse->id)->where('code', $rak['code'])->whereNull('deleted_at')->exists();
            if (! $exists) {
                DB::table('raks')->insert($rak + [
                    'warehouse_id' => $warehouse->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        // 9. drivers (1 slot awal untuk diganti data sopir asli)
        if (! DB::table('drivers')->whereNull('deleted_at')->exists()) {
            DB::table('drivers')->insert([
                'name' => 'Driver Internal DNA19A (Ganti Data Asli)',
                'phone' => null,
                'license' => null,
                'cabang_id' => $cabang->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // 10. vehicles (1 slot awal untuk diganti plat & spesifikasi armada asli)
        if (! DB::table('vehicles')->whereNull('deleted_at')->exists()) {
            DB::table('vehicles')->insert([
                'plate' => 'B-0000-DNA',
                'type' => 'Mobil Operasional',
                'capacity' => '1 Ton',
                'cabang_id' => $cabang->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->command?->info('NepelindoOpsConfigSeeder selesai (10 tabel konfigurasi terisi idempoten).');
    }
}
