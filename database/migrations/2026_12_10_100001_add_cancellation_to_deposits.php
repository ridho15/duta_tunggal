<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batal titip dana dengan approval (10 Des 2026): pengaju mencatat alasan, Owner / Super Admin / Finance Manager
 * menyetujui; jurnal dibalik (VOID) dan deposit ditutup, bukan dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            $table->text('cancel_reason')->nullable();
            $table->unsignedBigInteger('cancel_requested_by')->nullable();
            $table->timestamp('cancel_requested_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            $table->dropColumn(['cancel_reason', 'cancel_requested_by', 'cancel_requested_at', 'cancelled_by', 'cancelled_at']);
        });
    }
};
