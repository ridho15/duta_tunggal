<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Voucher Bukti Pengeluaran Kas/Bank (Rey 13 Des 2026): rekening penerima, nomor referensi, dan metode bayar.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expense_requests', function (Blueprint $t) {
            if (! Schema::hasColumn('expense_requests', 'payee_account')) {
                $t->string('payee_account', 255)->nullable()->after('payee');
            }
            if (! Schema::hasColumn('expense_requests', 'reference_number')) {
                $t->string('reference_number', 255)->nullable()->after('payee_account');
            }
            if (! Schema::hasColumn('expense_requests', 'payment_method')) {
                $t->string('payment_method', 30)->nullable()->after('payment_coa_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('expense_requests', function (Blueprint $t) {
            foreach (['payee_account', 'reference_number', 'payment_method'] as $c) {
                if (Schema::hasColumn('expense_requests', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
