<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jam kerja sistem: satu baris global (role_id NULL) + baris per peran (jadwal khusus / lembur).
 * Default global nonaktif, jadi deploy tidak mengunci siapa pun sampai Owner menyalakannya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('role_id')->nullable()->unique();
            $table->boolean('enabled')->default(false);
            $table->boolean('use_custom')->default(false);
            $table->json('days')->nullable();
            $table->date('overtime_date')->nullable();
            $table->time('overtime_until')->nullable();
            $table->string('overtime_note', 200)->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_schedules');
    }
};
