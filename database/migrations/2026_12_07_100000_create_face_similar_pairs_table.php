<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pasangan wajah mirip (keputusan Ega 2026-12-07).
 *
 * Saat HR mendaftarkan wajah di tablet dan wajahnya mirip karyawan lain (skor di
 * antara ambang absen dan batas blokir), HR boleh tetap menyimpan setelah
 * mencentang "orang berbeda". Setiap pasangan dicatat di sini supaya:
 * - HR/superadmin bisa meninjau kedua foto di web (menu "Wajah mirip"), dan
 * - tablet memakai selisih yang lebih besar saat absen untuk pasangan ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('face_similar_pairs', function (Blueprint $table) {
            $table->id();
            // Karyawan yang wajahnya baru didaftarkan.
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            // Karyawan lain yang wajahnya mirip.
            $table->foreignId('similar_employee_id')->constrained('employees')->cascadeOnDelete();
            $table->decimal('score', 5, 4);
            $table->foreignId('tablet_id')->nullable()->constrained('attendance_tablets')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'similar_employee_id']);
            $table->index('similar_employee_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('face_similar_pairs');
    }
};
