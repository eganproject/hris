<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lembur kini juga bisa dibuat HR atas nama karyawan. Kolom ini mencatat akun HR
 * yang membuatnya; kosong berarti diajukan karyawannya sendiri.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('overtime_approvals', function (Blueprint $table) {
            $table->foreignId('filed_by')->nullable()->after('requested_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('overtime_approvals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('filed_by');
        });
    }
};
