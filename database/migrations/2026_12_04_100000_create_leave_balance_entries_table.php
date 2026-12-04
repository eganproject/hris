<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buku saldo cuti manual: setiap penambahan/pengurangan saldo oleh HR adalah satu
 * baris yang tidak pernah diubah. Saldo = jumlah baris dikurangi cuti terpakai.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_balance_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('leave_type_id')->constrained()->cascadeOnDelete();
            // Positif = tambah, negatif = kurangi.
            $table->integer('days');
            // opening = saldo awal saat aturan manual diaktifkan; adjustment = oleh HR.
            $table->string('kind', 20)->default('adjustment');
            $table->string('note');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'leave_type_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_balance_entries');
    }
};
