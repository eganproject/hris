<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Status "Cuti Bersama" pada jadwal harian.
 *
 * Cuti bersama ditandai langsung di baris jadwal (bukan sebagai pengajuan cuti),
 * jadi tidak pernah ikut dihitung sebagai pemakaian saldo cuti karyawan.
 *
 * Izin collective-leave.update diberikan kepada setiap role/pengguna yang hari ini
 * memegang leave-balances.update (HRD & superadmin), supaya langsung bisa dipakai
 * tanpa mengatur ulang Kontrol Akses. Hanya menambah baris; hak lain tidak berubah.
 */
return new class extends Migration
{
    private const TARGET = 'collective-leave.update';

    private const SOURCE = 'leave-balances.update';

    public function up(): void
    {
        Schema::table('employee_schedules', function (Blueprint $table) {
            $table->boolean('is_collective_leave')->default(false)->after('is_wfh');
        });

        $guard = config('auth.defaults.guard', 'web');

        $targetId = DB::table('permissions')->where('name', self::TARGET)->where('guard_name', $guard)->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => self::TARGET, 'guard_name' => $guard, 'created_at' => now(), 'updated_at' => now()]);

        $sourceId = DB::table('permissions')->where('name', self::SOURCE)->where('guard_name', $guard)->value('id');

        if ($sourceId) {
            foreach (DB::table('role_has_permissions')->where('permission_id', $sourceId)->pluck('role_id') as $roleId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $targetId, 'role_id' => $roleId]);
            }

            foreach (DB::table('model_has_permissions')->where('permission_id', $sourceId)->get() as $row) {
                DB::table('model_has_permissions')->insertOrIgnore([
                    'permission_id' => $targetId,
                    'model_id' => $row->model_id,
                    'model_type' => $row->model_type,
                ]);
            }
        }

        // Superadmin memegang seluruh izin lewat baris, bukan Gate::before.
        $superIds = DB::table('roles')->whereIn('name', ['superadmin', 'super-admin'])->where('guard_name', $guard)->pluck('id');

        foreach ($superIds as $roleId) {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $targetId, 'role_id' => $roleId]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('name', self::TARGET)->value('id');

        if ($id) {
            DB::table('role_has_permissions')->where('permission_id', $id)->delete();
            DB::table('model_has_permissions')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }

        Schema::table('employee_schedules', function (Blueprint $table) {
            $table->dropColumn('is_collective_leave');
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
