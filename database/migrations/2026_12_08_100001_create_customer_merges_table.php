<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Riwayat penggabungan customer dobel: id dokumen yang dipindah disimpan agar penggabungan bisa dibatalkan dari aplikasi. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_merges', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('survivor_id')->index();
            $table->unsignedBigInteger('merged_id')->index();
            $table->json('moved');
            $table->json('before')->nullable();
            $table->string('reason', 500);
            $table->unsignedBigInteger('merged_by')->nullable();
            $table->timestamp('reverted_at')->nullable();
            $table->unsignedBigInteger('reverted_by')->nullable();
            $table->string('revert_reason', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_merges');
    }
};
