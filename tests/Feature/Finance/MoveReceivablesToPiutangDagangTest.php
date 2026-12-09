<?php

use App\Models\ChartOfAccount;
use App\Models\CustomerReceipt;
use App\Models\Invoice;
use App\Models\JournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('memindah piutang invoice dan penerimaan dari 1121.01 ke 1120: cek dulu, --kecuali dilewati, jurnal manual tidak disentuh', function () {
    $aktiva = ChartOfAccount::factory()->create(['code' => '1100', 'name' => 'AKTIVA LANCAR', 'type' => 'Asset']);
    $dagang = ChartOfAccount::factory()->create(['code' => '1120', 'name' => 'PIUTANG DAGANG', 'type' => 'Asset', 'parent_id' => $aktiva->id]);
    $mp = ChartOfAccount::factory()->create(['code' => '1121', 'name' => 'PIUTANG MARKET PLACE', 'type' => 'Asset', 'parent_id' => $dagang->id]);
    $tokped = ChartOfAccount::factory()->create(['code' => '1121.01', 'name' => 'PIUTANG TOKOPEDIA', 'type' => 'Asset', 'parent_id' => $mp->id]);

    $this->artisan('piutang:pindah-ke-dagang')->assertFailed();   // 1120 masih induk
    $mp->update(['parent_id' => $aktiva->id]);

    $invoice = Invoice::factory()->create(['invoice_number' => 'INV-A', 'ar_coa_id' => $tokped->id]);
    $line = fn (array $a) => JournalEntry::factory()->create(array_merge(['coa_id' => $tokped->id, 'date' => now()->toDateString(), 'debit' => 0, 'credit' => 0], $a));
    $invLine = $line(['source_type' => Invoice::class, 'source_id' => $invoice->id, 'reference' => 'INV-A', 'debit' => 1000]);
    $recLine = $line(['source_type' => CustomerReceipt::class, 'source_id' => 1, 'reference' => 'REC-1', 'credit' => 1000]);
    $mpLine = $line(['source_type' => Invoice::class, 'source_id' => 999, 'reference' => 'INV-TOKPED', 'debit' => 500]);
    $manual = $line(['source_type' => null, 'source_id' => null, 'reference' => 'JM-1', 'debit' => 200]);

    $this->artisan('piutang:pindah-ke-dagang')->assertSuccessful();
    expect($invLine->fresh()->coa_id)->toBe($tokped->id);

    $this->artisan('piutang:pindah-ke-dagang', ['--kecuali' => ['INV-TOKPED'], '--execute' => true])->assertSuccessful();
    expect($invLine->fresh()->coa_id)->toBe($dagang->id)
        ->and($recLine->fresh()->coa_id)->toBe($dagang->id)
        ->and($invoice->fresh()->ar_coa_id)->toBe($dagang->id)
        ->and($mpLine->fresh()->coa_id)->toBe($tokped->id)
        ->and($manual->fresh()->coa_id)->toBe($tokped->id);
});
