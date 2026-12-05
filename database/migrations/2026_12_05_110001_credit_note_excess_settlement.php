<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ko Handy 5 Des 2026: kelebihan Nota Kredit di atas sisa piutang diselesaikan dengan salah satu pilihan:
 *  - deposit: jadi saldo customer (perilaku lama, Cr Deposit Customer);
 *  - refund : uang dikembalikan dari akun kas/bank (Cr kas/bank, tanpa deposit).
 * Nota Kredit lama yang sudah memindahkan kelebihan ke deposit ditandai `deposit`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            if (! Schema::hasColumn('credit_notes', 'excess_settlement')) {
                $table->string('excess_settlement', 20)->nullable()->after('applied_to_deposit');
            }
            if (! Schema::hasColumn('credit_notes', 'applied_to_refund')) {
                $table->decimal('applied_to_refund', 18, 2)->default(0)->after('excess_settlement');
            }
            if (! Schema::hasColumn('credit_notes', 'refund_coa_id')) {
                $table->foreignId('refund_coa_id')->nullable()->after('applied_to_refund')->constrained('chart_of_accounts')->nullOnDelete();
            }
            if (! Schema::hasColumn('credit_notes', 'refund_note')) {
                $table->string('refund_note', 255)->nullable()->after('refund_coa_id');
            }
        });

        \Illuminate\Support\Facades\DB::table('credit_notes')->whereNull('excess_settlement')->where('applied_to_deposit', '>', 0)
            ->update(['excess_settlement' => 'deposit']);
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            if (Schema::hasColumn('credit_notes', 'refund_coa_id')) {
                $table->dropConstrainedForeignId('refund_coa_id');
            }
            foreach (['excess_settlement', 'applied_to_refund', 'refund_note'] as $column) {
                if (Schema::hasColumn('credit_notes', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
