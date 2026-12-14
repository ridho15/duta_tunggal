<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Giro / cek mundur (Ko Handy 14 Des 2026): diterima → Dr 1122 Piutang Giro Mundur; cair → Dr Bank; ditolak → piutang dibuka lagi.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_receipts', function (Blueprint $t) {
            if (! Schema::hasColumn('customer_receipts', 'giro_status')) {
                $t->string('giro_status', 20)->nullable()->after('bank_name');   // pending | cleared | bounced
                $t->date('giro_due_date')->nullable()->after('giro_status');
                $t->unsignedBigInteger('giro_bank_coa_id')->nullable()->after('giro_due_date');   // bank setoran rencana / aktual
                $t->date('giro_settled_date')->nullable()->after('giro_bank_coa_id');           // tanggal cair / ditolak
                $t->unsignedBigInteger('giro_settled_by')->nullable()->after('giro_settled_date');
                $t->decimal('giro_bounce_fee', 18, 2)->nullable()->after('giro_settled_by');
                $t->index(['giro_status', 'giro_due_date']);
            }
        });
    }

    public function down(): void
    {
        Schema::table('customer_receipts', function (Blueprint $t) {
            if (Schema::hasColumn('customer_receipts', 'giro_status')) {
                $t->dropIndex(['giro_status', 'giro_due_date']);
                $t->dropColumn(['giro_status', 'giro_due_date', 'giro_bank_coa_id', 'giro_settled_date', 'giro_settled_by', 'giro_bounce_fee']);
            }
        });
    }
};
