<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kuota khusus kini bisa melekat pada PERIODE cuti berbasis kontrak, bukan hanya
 * tahun kalender. Baris lama (period_start null) tetap berarti "tahun {year}" dan
 * tidak disentuh sama sekali — angka sisa cuti yang sudah berjalan tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->date('period_start')->nullable()->after('year');
        });

        // Unik baru dibuat lebih dulu: indeks unik lama ikut dipakai foreign key
        // employee_id di MySQL, jadi baru boleh dibuang setelah penggantinya ada.
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->unique(['employee_id', 'leave_type_id', 'year', 'period_start'], 'leave_balances_period_unique');
        });

        Schema::table('leave_balances', function (Blueprint $table) {
            $table->dropUnique(['employee_id', 'leave_type_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::table('leave_balances', function (Blueprint $table) {
            $table->unique(['employee_id', 'leave_type_id', 'year']);
        });

        Schema::table('leave_balances', function (Blueprint $table) {
            $table->dropUnique('leave_balances_period_unique');
            $table->dropColumn('period_start');
        });
    }
};
