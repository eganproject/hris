<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

test('superadmin and HR attendance holders get the Buat Lembur permission', function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('attendance-daily.update', 'web');
    Permission::findOrCreate('overtime.view', 'web');

    $superRole = Role::findOrCreate('superadmin', 'web');
    $superRole->givePermissionTo('overtime.view');
    $super = User::factory()->create();
    $super->assignRole($superRole);
    $super->forceFill(['bypass_team_scope' => true])->save();

    $hrRole = Role::findOrCreate('hr-staff', 'web');
    $hrRole->givePermissionTo('attendance-daily.update');
    $hr = User::factory()->create();
    $hr->assignRole($hrRole);

    $direct = User::factory()->create();
    $direct->givePermissionTo('attendance-daily.update');

    $staff = User::factory()->create();
    $staff->assignRole(Role::findOrCreate('staff', 'web'));

    $migration = require database_path('migrations/2026_12_14_100000_grant_overtime_update_to_admins.php');
    $migration->up();
    $migration->up(); // aman dijalankan ulang

    foreach ([$super, $hr, $direct] as $user) {
        expect($user->fresh()->hasPermissionTo('overtime.update'))->toBeTrue();
    }

    expect($staff->fresh()->hasPermissionTo('overtime.update'))->toBeFalse();

    $this->actingAs($super->fresh())->get(route('attendance.overtime.index'))->assertOk()->assertSee('Buat Lembur');
});
