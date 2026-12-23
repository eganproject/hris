<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * HR/superadmin boleh mengubah atau membatalkan cuti yang SUDAH disetujui (mis.
 * karyawan ingin membatalkan cutinya). Jejaknya disimpan di baris cuti itu sendiri:
 * siapa, kapan, dan alasannya — supaya karyawan dan HR lain tahu mengapa cuti yang
 * tadinya disetujui berubah.
 *
 * Wewenangnya permission baru leave.revise, diberikan ke role superadmin dan ke
 * setiap role/pengguna yang memegang leave.update (HR yang mengurus cuti). Hanya
 * menambah baris.
 */
return new class extends Migration
{
    private const PERMISSION = 'leave.revise';

    private const HR_SOURCE = 'leave.update';

    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->foreignId('revised_by')->nullable()->after('decision_notes')->constrained('users')->nullOnDelete();
            $table->timestamp('revised_at')->nullable()->after('revised_by');
            $table->string('revision_note', 1000)->nullable()->after('revised_at');
            $table->foreignId('cancelled_by')->nullable()->after('revision_note')->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
            $table->string('cancel_reason', 1000)->nullable()->after('cancelled_at');
        });

        $this->grantPermission();
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('revised_by');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['revised_at', 'revision_note', 'cancelled_at', 'cancel_reason']);
        });
        // Permission sengaja tidak dicabut: tidak bisa dibedakan dari pemberian
        // lewat Kontrol Akses.
    }

    private function grantPermission(): void
    {
        $guard = config('auth.defaults.guard', 'web');

        $roleIds = DB::table('roles')
            ->where('guard_name', $guard)
            ->whereIn('name', [...User::SUPER_ADMIN_ROLES, 'hr-manager'])
            ->pluck('id');

        $sourceId = DB::table('permissions')->where('name', self::HR_SOURCE)->where('guard_name', $guard)->value('id');
        $userRows = collect();

        if ($sourceId) {
            $roleIds = $roleIds->merge(DB::table('role_has_permissions')->where('permission_id', $sourceId)->pluck('role_id'));
            $userRows = DB::table('model_has_permissions')->where('permission_id', $sourceId)->get(['model_id', 'model_type']);
        }

        $id = DB::table('permissions')->where('name', self::PERMISSION)->where('guard_name', $guard)->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name' => self::PERMISSION, 'guard_name' => $guard, 'created_at' => now(), 'updated_at' => now(),
            ]);

        foreach ($roleIds->unique() as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $id, 'role_id' => $roleId]);
        }

        foreach ($userRows as $row) {
            DB::table('model_has_permissions')->insertOrIgnore([
                'permission_id' => $id, 'model_id' => $row->model_id, 'model_type' => $row->model_type,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
