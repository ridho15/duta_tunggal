<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dana masuk tanpa nama customer (Ko Handy 14 Des 2026): dicatat dulu ke 2160.05 Titipan Belum Teridentifikasi,
 * lalu kasir mengalihkannya ke customer menjadi titip dana biasa (2160.04 Deposit Pelanggan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unidentified_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->unsignedBigInteger('cabang_id')->nullable()->index();
            $table->date('receipt_date');
            $table->unsignedBigInteger('coa_id');                 // akun kas/bank penerima
            $table->decimal('amount', 18, 2);
            $table->string('payment_method', 20)->default('Transfer');
            $table->string('reference', 120)->nullable();         // keterangan / berita transfer
            $table->string('notes', 255)->nullable();
            $table->string('status', 20)->default('open')->index(); // open | assigned
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->unsignedBigInteger('deposit_id')->nullable();
            $table->date('assigned_date')->nullable();
            $table->unsignedBigInteger('assigned_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        $code = config('coa.unidentified_deposit', '2160.05');
        if (! DB::table('chart_of_accounts')->where('code', $code)->exists()) {
            $sibling = DB::table('chart_of_accounts')->where('code', config('coa.customer_deposit', '2160.04'))->first();
            DB::table('chart_of_accounts')->insert([
                'code' => $code,
                'name' => 'Titipan Belum Teridentifikasi',
                'type' => 'Liability',
                'parent_id' => $sibling?->parent_id,
                'is_active' => true,
                'is_cash_bank' => false,
                'is_current' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('unidentified_receipts');
    }
};
