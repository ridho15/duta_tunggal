<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks komposit dan tanggal untuk query Beranda (TaskListService & ExecutiveDashboardService)
 * agar filter piutang/hutang terbuka (remaining > 0) dan transaksi hari ini tidak memindai seluruh tabel.
 */
return new class extends Migration
{
    private const INDEXES = [
        'account_receivables' => [['deleted_at', 'remaining', 'status']],
        'account_payables' => [['deleted_at', 'remaining', 'status']],
        'invoices' => [['created_at']],
        'sale_orders' => [['approve_at']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $sets) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $existing = collect(Schema::getIndexes($table))->map(fn ($i) => $i['columns']);
            foreach ($sets as $cols) {
                if (! Schema::hasColumns($table, $cols)) {
                    continue;
                }
                $covered = $existing->contains(fn ($c) => array_slice($c, 0, count($cols)) === $cols);
                if (! $covered) {
                    Schema::table($table, fn (Blueprint $t) => $t->index($cols, $this->indexName($table, $cols)));
                    $existing->push($cols);
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $sets) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($sets as $cols) {
                $name = $this->indexName($table, $cols);
                if (Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
                }
            }
        }
    }

    private function indexName(string $table, array $cols): string
    {
        return substr('dsh_' . $table . '_' . implode('_', $cols), 0, 60) . '_idx';
    }
};
