<?php

/** Laporan Arus Kas di menu Laporan Keuangan (Ko Handy 14 Des 2026): metode langsung & tidak langsung. */

use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use Spatie\Permission\Models\Role;

it('menampilkan arus kas langsung & tidak langsung dari buku besar kas/bank', function () {
    $this->seed(\Database\Seeders\Finance\FinanceReportConfigSeeder::class);
    $ctx = stkContext();
    Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
    $ctx['user']->assignRole('Super Admin');
    $bank = ChartOfAccount::firstOrCreate(['code' => '1112.01'], ['name' => 'Bank BCA', 'type' => 'Asset', 'is_active' => true, 'is_cash_bank' => true]);
    $bank->forceFill(['is_cash_bank' => true])->save();
    $ar = ChartOfAccount::firstOrCreate(['code' => '1120'], ['name' => 'Piutang Dagang', 'type' => 'Asset', 'is_active' => true]);

    foreach ([[$bank->id, 1500000, 0], [$ar->id, 0, 1500000]] as [$coa, $d, $c]) {
        JournalEntry::create(['coa_id' => $coa, 'date' => now()->toDateString(), 'reference' => 'REC-CF1', 'description' => 'Pelunasan piutang',
            'debit' => $d, 'credit' => $c, 'journal_type' => 'receipt', 'cabang_id' => $ctx['cabang']->id]);
    }

    $this->actingAs($ctx['user'])->get(route('laporan.financial.cash-flow', ['start_date' => now()->startOfMonth()->toDateString(), 'end_date' => now()->endOfMonth()->toDateString()]))
        ->assertOk()
        ->assertSee('Arus Kas')
        ->assertSee('Rp 1.500.000')
        ->assertSee('Langsung (direct)');

    $this->get(route('laporan.financial.cash-flow', ['method' => 'indirect']))->assertOk()->assertSee('Rp 1.500.000');

    // Tab Arus Kas ikut tampil di laporan keuangan lain.
    $this->get(route('laporan.financial.balance-sheet'))->assertOk()->assertSee(route('laporan.financial.cash-flow'), false);
});
