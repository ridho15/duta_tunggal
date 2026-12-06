<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom pembuat & pengubah terakhir (created_by / updated_by) di setiap tabel data yang punya created_at + updated_at.
 * Diisi otomatis oleh App\Support\AuditTrail saat data dibuat/diubah lewat Eloquent oleh user yang login.
 * Tabel yang sudah punya kolomnya dilewati (tipe lama dibiarkan). Tanpa foreign key agar penambahan kolom instan di tabel besar
 * dan riwayat tetap ada meski user dihapus. Turun = hapus hanya kolom yang ditambah di sini.
 */
return new class extends Migration
{
    private const SKIP = [
        'migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens',
        'personal_access_tokens', 'activity_log', 'legacy_transaction_archives', 'notifications', 'audit_user_columns_added',
    ];

    public function up(): void
    {
        $added = [];
        foreach ($this->dataTables() as $table) {
            foreach (['created_by', 'updated_by'] as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn ($t) => $t->unsignedBigInteger($column)->nullable());
                    $added[] = $table . '.' . $column;
                }
            }
        }

        Schema::create('audit_user_columns_added', function ($t) {
            $t->string('column_ref', 191)->primary();
        });
        foreach (array_chunk($added, 500) as $chunk) {
            \Illuminate\Support\Facades\DB::table('audit_user_columns_added')->insert(array_map(fn ($ref) => ['column_ref' => $ref], $chunk));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('audit_user_columns_added')) {
            return;
        }
        foreach (\Illuminate\Support\Facades\DB::table('audit_user_columns_added')->pluck('column_ref') as $ref) {
            [$table, $column] = explode('.', $ref, 2);
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, fn ($t) => $t->dropColumn($column));
            }
        }
        Schema::drop('audit_user_columns_added');
    }

    /** Tabel aplikasi yang punya created_at dan updated_at. */
    private function dataTables(): array
    {
        $tables = [];
        $database = Schema::getConnection()->getDatabaseName();
        foreach (Schema::getTables() as $table) {
            if (isset($table['schema']) && $table['schema'] !== $database) {
                continue;
            }
            $name = $table['name'];
            if (in_array($name, self::SKIP, true) || str_starts_with($name, 'telescope') || str_starts_with($name, 'pulse')) {
                continue;
            }
            if (Schema::hasColumns($name, ['created_at', 'updated_at'])) {
                $tables[] = $name;
            }
        }

        return $tables;
    }
};
