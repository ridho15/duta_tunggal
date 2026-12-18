<?php

use App\Models\Cabang;
use App\Services\DocumentPrintBuilder;

it('kop: cabang bernama sama dengan perusahaan tidak dicetak dobel, email baru', function () {
    $cabang = Cabang::factory()->create(['nama' => 'PT DUTA TUNGGAL', 'nama_legal' => 'PT DUTA TUNGGAL', 'npwp' => '0029861663023000']);
    $c = app(DocumentPrintBuilder::class)->company($cabang);

    expect($c['branch'])->toBeNull()
        ->and($c['logo'])->toBeNull()
        ->and($c['email'])->toBe('admdt123@gmail.com')
        ->and($c['lines'])->toContain('NPWP: 0029861663023000');

    $other = Cabang::factory()->create(['nama' => 'Kenari', 'nama_legal' => 'PT DUTA TUNGGAL']);
    expect(app(DocumentPrintBuilder::class)->company($other)['branch'])->toBe('Kenari');
});
