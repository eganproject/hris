<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tukar jadwal kini diputuskan atasan langsung si pengaju (setelah rekan
     * menerima), bukan HR. HR hanya menjadi jalan keluar bila pengaju tidak punya
     * atasan, atau atasannya sendiri adalah rekan tukarnya.
     */
    public function up(): void
    {
        Schema::table('shift_swap_requests', function (Blueprint $table) {
            $table->foreignId('supervisor_id')->nullable()->after('partner_responded_at')
                ->constrained('employees')->nullOnDelete();
            $table->index(['supervisor_id', 'status']);
        });

        // Permintaan yang sedang menunggu HR dipindahkan ke atasan pengajunya.
        $pending = DB::table('shift_swap_requests as s')
            ->join('employees as e', 'e.id', '=', 's.requester_id')
            ->where('s.status', 'pending_hr')
            ->whereNotNull('e.manager_id')
            ->whereColumn('e.manager_id', '!=', 's.requester_id')
            ->whereColumn('e.manager_id', '!=', 's.partner_id')
            ->get(['s.id', 'e.manager_id']);

        foreach ($pending as $row) {
            DB::table('shift_swap_requests')->where('id', $row->id)->update([
                'supervisor_id' => $row->manager_id,
                'status' => 'pending_supervisor',
            ]);
        }
    }

    public function down(): void
    {
        DB::table('shift_swap_requests')->where('status', 'pending_supervisor')->update(['status' => 'pending_hr']);

        Schema::table('shift_swap_requests', function (Blueprint $table) {
            $table->dropIndex(['supervisor_id', 'status']);
            $table->dropConstrainedForeignId('supervisor_id');
        });
    }
};
