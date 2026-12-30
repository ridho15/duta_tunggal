<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengembalian (refund) titip dana customer dengan alur approval:
 * - Mendukung refund penuh maupun bertahap (multi-tranche) ke akun Kas/Bank sama atau berbeda.
 * - Saat disetujui: jurnal Dr 2160.04 Deposit Pelanggan / Cr Kas-Bank pilihan pada tanggal refund aktual,
 *   deposits.used_amount bertambah, remaining_amount berkurang (closed bila 0), dan deposit_logs (type=return) tercatat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deposit_refunds', function (Blueprint $table) {
            $table->id();
            $table->string('refund_number', 40)->unique();
            $table->foreignId('deposit_id')->constrained('deposits')->restrictOnDelete();
            $table->unsignedBigInteger('cabang_id')->nullable()->index();
            $table->decimal('amount', 18, 2);
            $table->date('refund_date')->index();
            $table->string('payment_method', 30);
            $table->foreignId('coa_id')->constrained('chart_of_accounts')->restrictOnDelete();
            $table->string('payment_reference', 100)->nullable();
            $table->text('reason');
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending')->index();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['deposit_id', 'status']);
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('deposit_refunds') && \Illuminate\Support\Facades\DB::table('deposit_refunds')->where('status', 'approved')->exists()) {
            throw new RuntimeException('Rollback ditolak: deposit_refunds masih memuat pengembalian dana yang sudah disetujui.');
        }

        Schema::dropIfExists('deposit_refunds');
    }
};
