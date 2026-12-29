<?php

/** Endpoint diagnostik hanya-baca (7 Des 2026): mati tanpa token, menolak token salah, tidak mengirim kontak pribadi. */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

const DIAG_TOKEN = 'uji-token-diagnostik-yang-panjang-sekali-123';

it('404 tanpa token di server, 401 untuk token salah', function () {
    config(['diagnostics.token' => '']);
    $this->getJson('/api/diagnostik/ringkasan', ['Authorization' => 'Bearer ' . DIAG_TOKEN])->assertNotFound();

    config(['diagnostics.token' => DIAG_TOKEN]);
    $this->getJson('/api/diagnostik/ringkasan')->assertUnauthorized();
    $this->getJson('/api/diagnostik/ringkasan', ['Authorization' => 'Bearer salah'])->assertUnauthorized();
});

it('ringkasan, piutang V1, customer, laporan migrasi dan log bisa dibaca dengan token', function () {
    config(['diagnostics.token' => DIAG_TOKEN]);
    $headers = ['Authorization' => 'Bearer ' . DIAG_TOKEN];

    $ctx = stkContext();
    $ctx['customer']->update(['email' => 'rahasia@contoh.test', 'phone' => '081234567890', 'tipe_pembayaran' => 'Kredit']);
    [$so] = stkSaleOrder($ctx, 1, ['status' => 'completed', 'total_amount' => 5000000]);
    $so->forceFill(['legacy_source_name' => 'tidak_ada_db', 'legacy_legacy_id' => 9270])->saveQuietly();
    $inv = ctlInvoiceWithAr($ctx, $so, 5000000, 5000000, 'sent', now()->subDays(30)->toDateString());
    $inv->forceFill(['invoice_number' => 'LEGACY-INV-SO-tidak_ada_db-9270', 'sale_order_id' => $so->id])->saveQuietly();
    DB::table('legacy_transaction_archives')->insert([
        'source_name' => 'tidak_ada_db', 'table_name' => 'sales', 'legacy_id' => 9270, 'row_kind' => 'document',
        'payment_status' => 'Lunas', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->getJson('/api/diagnostik/ringkasan', $headers)->assertOk()
        ->assertJsonPath('piutang_terbuka_v1.invoice', 1)
        ->assertJsonStructure(['commit', 'migrasi_belum_jalan', 'jumlah', 'arsip_v1', 'database_v1']);

    $this->getJson('/api/diagnostik/piutang-v1?lewat=1', $headers)->assertOk()
        ->assertJsonPath('jumlah', 1)
        ->assertJsonPath('data.0.arsip.status', 'Lunas')
        ->assertJsonPath('data.0.v1_sekarang', null)
        ->assertJsonPath('data.0.temuan', fn ($t) => str_contains($t, 'Arsip V1 bilang Lunas'));

    $this->getJson('/api/diagnostik/piutang-v1-ringkas', $headers)->assertOk()
        ->assertJsonPath('per_status_v1.0.status_v1', 'Lunas')
        ->assertJsonPath('customer_terbesar.0.n', 1);

    $customer = $this->getJson('/api/diagnostik/customer?q=' . urlencode($ctx['customer']->name), $headers)->assertOk();
    expect($customer->getContent())->not->toContain('rahasia@contoh.test')->not->toContain('081234567890')
        ->and($customer->json('0.piutang.n'))->toBe(1);

    $this->getJson('/api/diagnostik/migrasi-v1', $headers)->assertOk()->assertJsonStructure(['laporan', 'isi']);
    $this->getJson('/api/diagnostik/log', $headers)->assertOk();
});

it('kartu stok: stok sekarang, kunci aktif, gerakan dengan saldo, dan selisih karena stok diubah tanpa gerakan', function () {
    config(['diagnostics.token' => DIAG_TOKEN]);
    $headers = ['Authorization' => 'Bearer ' . DIAG_TOKEN];
    $ctx = stkContext();
    stkSetStock($ctx['product'], $ctx['warehouse'], 0);
    foreach ([['adjustment_in', 40, 3], ['sales', 4, 2]] as [$type, $qty, $daysAgo]) {
        DB::table('stock_movements')->insert([
            'product_id' => $ctx['product']->id, 'warehouse_id' => $ctx['warehouse']->id, 'type' => $type, 'quantity' => $qty,
            'value' => 0, 'date' => now()->subDays($daysAgo), 'notes' => 'hubungi 081234567890', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $response = $this->getJson('/api/diagnostik/kartu-stok?produk=' . $ctx['product']->id . '&gudang=' . urlencode($ctx['warehouse']->name), $headers)->assertOk()
        ->assertJsonPath('stok_sekarang.fisik', 0)
        ->assertJsonPath('saldo_dari_gerakan.seluruhnya', 36)
        ->assertJsonPath('selisih_tanpa_gerakan', -36)
        ->assertJsonPath('gerakan.1.masuk_keluar', -4)
        ->assertJsonPath('gerakan.1.saldo_dari_gerakan', 36);
    expect($response->getContent())->not->toContain('081234567890');

    $this->getJson('/api/diagnostik/kartu-stok?produk=zzzz-tidak-ada&gudang=' . $ctx['warehouse']->id, $headers)->assertStatus(422)
        ->assertJsonPath('produk_cocok', []);
});

it('sql: mati tanpa DIAGNOSTIC_SQL, hanya query baca, kolom rahasia ditolak/disamarkan, tulis ditolak', function () {
    config(['diagnostics.token' => DIAG_TOKEN, 'diagnostics.sql.enabled' => false]);
    $headers = ['Authorization' => 'Bearer ' . DIAG_TOKEN];
    $this->postJson('/api/diagnostik/sql', ['q' => 'SELECT 1 AS satu'], $headers)->assertForbidden();
    $this->postJson('/api/diagnostik/sql', ['q' => 'SELECT 1'])->assertUnauthorized();

    // Aktif tapi tanpa user DB khusus & tanpa opt-in: default-tolak, jangan diam-diam jalan sebagai user aplikasi.
    config(['diagnostics.sql.enabled' => true, 'diagnostics.sql.username' => null, 'diagnostics.sql.allow_app_user' => false]);
    $this->postJson('/api/diagnostik/sql', ['q' => 'SELECT 1'], $headers)->assertForbidden();

    config(['diagnostics.sql.allow_app_user' => true]);
    $ctx = stkContext();
    $before = DB::table('customers')->count();

    $this->postJson('/api/diagnostik/sql', ['q' => "SELECT id, name FROM customers WHERE name LIKE '%;%' OR id > 0 ORDER BY id DESC;"], $headers)
        ->assertOk()->assertJsonPath('terpotong', false);   // koneksi terpisah: tidak melihat data tes yang belum di-commit
    $this->postJson('/api/diagnostik/sql', ['q' => 'SHOW TABLES'], $headers)->assertOk();

    foreach ([
        'DELETE FROM customers',
        'SELECT 1; DELETE FROM customers',
        'UPDATE customers SET name = "x"',
        'WITH a AS (SELECT 1) DELETE FROM customers',
        'SELECT * FROM customers FOR UPDATE',
        "SELECT * FROM customers INTO OUTFILE '/tmp/x'",
        'SELECT SLEEP(5)',
        'SELECT password FROM users',
        'DROP TABLE customers',
    ] as $bad) {
        $this->postJson('/api/diagnostik/sql', ['q' => $bad], $headers)->assertStatus(422);
    }
    expect(DB::table('customers')->count())->toBe($before);

    $res = $this->postJson('/api/diagnostik/sql', ['q' => "SELECT 7 AS id, 'x' AS remember_tokenx, 'ok' AS nama"], $headers)->assertStatus(422);
    // Kolom rahasia tambahan ditolak (token berdiri sendiri, private_key, pin).
    foreach (['SELECT 1 AS token', 'SELECT 1 AS private_key', 'SELECT 1 AS pin', 'SELECT 1 AS otp'] as $bad) {
        $this->postJson('/api/diagnostik/sql', ['q' => $bad], $headers)->assertStatus(422);
    }
    // Kolom umum tidak ikut tersaring: key/value tetap bisa dibaca (hindari over-match).
    expect($this->postJson('/api/diagnostik/sql', ['q' => "SELECT 'a' AS `key`, 'b' AS value, 'c' AS shipping"], $headers)->assertOk()->json('data.0'))
        ->toBe(['key' => 'a', 'value' => 'b', 'shipping' => 'c']);
    $res = $this->postJson('/api/diagnostik/sql', ['q' => "SELECT * FROM (SELECT 7 AS id, 'ok' AS nama) t"], $headers)->assertOk()->json('data.0');
    expect($res)->toBe(['id' => 7, 'nama' => 'ok']);
    $cols = $this->postJson('/api/diagnostik/sql', ['q' => 'SHOW COLUMNS FROM users'], $headers)->assertOk()->json('data');
    expect(collect($cols)->pluck('Field'))->toContain('password');   // nama kolom boleh terlihat, isinya tidak bisa dibaca
});
