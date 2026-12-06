<?php

/**
 * Audit trail (permintaan 6 Des 2026): setiap data mencatat pembuat & pengubah terakhir, riwayat perubahan per field,
 * dan halaman laporan Audit Trail yang hanya bisa dibuka sesuai Peran & Hak Akses.
 */

use App\Models\UnitOfMeasure;
use App\Models\User;
use App\Support\Access;
use App\Support\AuditTrail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    AuditTrail::flushCache();
    \App\Support\AccessDefaults::ensurePermissions();
    Access::flush();
    $this->owner = User::factory()->create(['name' => 'Pemilik Uji', 'manage_type' => 'all']);
    $this->owner->assignRole(Role::findByName('Super Admin'));
    $this->editor = User::factory()->create(['name' => 'Editor Uji', 'manage_type' => 'all']);
});

it('mengisi created_by dan updated_by dari user yang login, dan mencatat nilai lama ke baru', function () {
    Auth::login($this->owner);
    $uom = UnitOfMeasure::create(['name' => 'Lusin', 'abbreviation' => 'lsn']);
    expect($uom->fresh()->created_by)->toBe($this->owner->id)
        ->and($uom->fresh()->updated_by)->toBe($this->owner->id);

    Auth::login($this->editor);
    $uom->update(['name' => 'Lusin Besar']);

    expect($uom->fresh()->created_by)->toBe($this->owner->id)
        ->and($uom->fresh()->updated_by)->toBe($this->editor->id);

    $log = Activity::query()->where('subject_type', $uom->getMorphClass())->where('subject_id', $uom->id)->where('event', 'updated')->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->causer_id)->toBe($this->editor->id)
        ->and($log->properties['old'])->toBe(['name' => 'Lusin'])
        ->and($log->properties['attributes'])->toBe(['name' => 'Lusin Besar']);
});

it('tidak menyimpan password di riwayat dan tidak mencatat simpan tanpa perubahan', function () {
    Auth::login($this->owner);
    $this->editor->update(['password' => bcrypt('rahasia-baru-123')]);
    $this->editor->save();

    $logs = Activity::query()->where('subject_type', $this->editor->getMorphClass())->where('subject_id', $this->editor->id)->get();
    foreach ($logs as $log) {
        expect(json_encode($log->properties))->not->toContain('password');
    }
    expect($logs->where('event', 'updated'))->toHaveCount(0);
});

it('tidak mencatat riwayat saat pencatatan dijeda (impor massal)', function () {
    Auth::login($this->owner);
    AuditTrail::withoutLogging(fn () => UnitOfMeasure::create(['name' => 'Kodi', 'abbreviation' => 'kd']));

    expect(Activity::query()->where('description', 'UnitOfMeasure dibuat.')->count())->toBe(0);
});

it('halaman Audit Trail menampilkan siapa mengubah apa, dan riwayat per data', function () {
    Auth::login($this->owner);
    $uom = UnitOfMeasure::create(['name' => 'Rim', 'abbreviation' => 'rim']);
    Auth::login($this->editor);
    $uom->update(['name' => 'Rim Kertas']);

    $this->actingAs($this->owner)->get(route('settings.audit-trail.index', ['aksi' => 'updated']))
        ->assertOk()
        ->assertSee('Editor Uji')
        ->assertSee('Diubah')
        ->assertSee('Rim Kertas');

    $this->get(route('settings.audit-trail.index', ['subject_type' => $uom->getMorphClass(), 'subject_id' => $uom->id]))
        ->assertOk()
        ->assertSee('Seluruh riwayat')
        ->assertSee('Pemilik Uji');

    $this->get(route('settings.audit-trail.index', ['dari' => '2026-12-06', 'sampai' => '2026-12-01']))
        ->assertSessionHasErrors('sampai');
});

it('user tanpa centang Audit Trail ditolak', function () {
    $this->editor->assignRole(Role::findByName('Sales'));
    Access::flush();

    $this->actingAs($this->editor)->get(route('settings.audit-trail.index'))->assertForbidden();
});

it('detail menampilkan semua field sebelum dan sesudah, sumber request, dan perubahan lain dalam simpan yang sama', function () {
    Auth::login($this->owner);
    $uom = UnitOfMeasure::create(['name' => 'Karton', 'abbreviation' => 'ktn']);

    \Spatie\Activitylog\Facades\LogBatch::startBatch();
    $uom->update(['name' => 'Karton Besar']);
    $other = UnitOfMeasure::create(['name' => 'Sak', 'abbreviation' => 'sak']);
    \Spatie\Activitylog\Facades\LogBatch::endBatch();

    $log = Activity::query()->where('subject_id', $uom->id)->where('subject_type', $uom->getMorphClass())->where('event', 'updated')->latest('id')->firstOrFail();
    expect($log->properties['snapshot']['abbreviation'])->toBe('ktn')
        ->and($log->properties['context']['source'] ?? null)->toBe('console');

    $this->actingAs($this->owner)->get(route('settings.audit-trail.show', $log))
        ->assertOk()
        ->assertSee('Isi data sebelum dan sesudah')
        ->assertSee('1 dari')
        ->assertSee('Karton Besar')
        ->assertSee('Singkatan')
        ->assertSee('Perubahan lain dalam simpan yang sama (1)')
        ->assertSee('Sak');
});

it('mencatat IP dan halaman dari request web, dan login gagal tanpa password dan tanpa pelaku', function () {
    $this->post(route('login'), ['login' => $this->editor->email, 'email' => $this->editor->email, 'password' => 'salah-total-999']);

    $failed = Activity::query()->where('description', 'Login gagal')->latest('id')->first();
    expect($failed)->not->toBeNull()
        ->and($failed->causer_id)->toBeNull()
        ->and(json_encode($failed->properties))->not->toContain('salah-total-999');

    $uom = UnitOfMeasure::create(['name' => 'Roll', 'abbreviation' => 'rl']);
    $this->actingAs($this->owner)->put(route('master.satuan.update', $uom), ['name' => 'Roll Besar', 'abbreviation' => 'rl']);
    $log = Activity::query()->where('subject_id', $uom->id)->where('subject_type', $uom->getMorphClass())->where('event', 'updated')->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->properties['context']['route'])->toBe('master.satuan.update')
        ->and($log->properties['context']['ip'])->toBe('127.0.0.1')
        ->and($log->batch_uuid)->not->toBeNull()
        ->and($uom->fresh()->updated_by)->toBe($this->owner->id);
});

it('menampilkan angka jelas: rupiah, persen, ya/tidak, dan selisih naik/turun', function () {
    expect(AuditTrail::displayValue('1500000.00', 'total_amount'))->toBe('Rp 1.500.000')
        ->and(AuditTrail::displayValue('11.00', 'ppn_rate'))->toBe('11%')
        ->and(AuditTrail::displayValue('12.500', 'qty'))->toBe('12,5')
        ->and(AuditTrail::displayValue(1, 'is_active'))->toBe('Ya')
        ->and(AuditTrail::displayValue('30', 'tempo_kredit'))->toBe('30')
        ->and(AuditTrail::displayValue('00123', 'sku'))->toBe('00123')
        ->and(AuditTrail::difference('sell_price', '15000000', '18000000'))->toBe(['text' => 'naik Rp 3.000.000 (+20%)', 'up' => true])
        ->and(AuditTrail::difference('qty', '10', '7'))->toBe(['text' => 'turun 3 (-30%)', 'up' => false])
        ->and(AuditTrail::difference('customer_id', '1', '2'))->toBeNull()
        ->and(AuditTrail::fieldLabel('sales_coa_id'))->toBe('Akun penjualan')
        ->and(AuditTrail::fieldLabel('is_raw_material'))->toBe('Bahan baku');
});

it('audit trail tampil di bagian bawah halaman data dan sebagai menu di bawah Laporan', function () {
    Auth::login($this->owner);
    $uom = UnitOfMeasure::create(['name' => 'Pak', 'abbreviation' => 'pak']);
    Auth::login($this->editor);
    $uom->update(['name' => 'Pak Besar']);
    AuditTrail::flushCache();

    $this->actingAs($this->owner)->get(route('master.satuan.edit', $uom))
        ->assertOk()
        ->assertSee('id="audit-trail"', false)
        ->assertSee('Lihat audit trail')
        ->assertSeeInOrder(['Sebelum', 'Pak', 'Pak Besar'])
        ->assertSee('Editor Uji')
        ->assertSeeInOrder(['>Laporan</p>', 'href="' . route('settings.audit-trail.index') . '"'], false);

    $this->editor->assignRole(Role::findByName('Sales'));
    Access::flush();
    AuditTrail::flushCache();
    $this->actingAs($this->editor)->get(route('master.satuan.edit', $uom))->assertDontSee('id="audit-trail"', false);
});

it('halaman daftar (index) tidak menampilkan kotak audit trail walau kartu barisnya memakai baris "Dibuat"', function () {
    Auth::login($this->owner);
    \App\Models\SaleOrder::factory()->create();

    $this->actingAs($this->owner)->get(route('penjualan.so.index'))
        ->assertOk()
        ->assertDontSee('id="audit-trail"', false)
        ->assertDontSee('Lihat audit trail');
});
