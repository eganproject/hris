<?php

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeApproval;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/**
 * Atasan dicatat di pengajuan saat diajukan. Bila atasan karyawan kemudian diganti
 * (atau baru diisi), pengajuan yang masih menunggu harus ikut pindah ke atasan yang
 * baru — sebelumnya atasan baru tidak melihat dan tidak bisa menyetujuinya.
 *
 * @return array{0: User, 1: Employee}
 */
function routingAccount(string $name, ?Employee $manager = null): array
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('my-leave.view', 'web');

    $user = User::factory()->create();
    $user->givePermissionTo('my-leave.view');

    $employee = Employee::query()->create([
        'user_id' => $user->id,
        'full_name' => $name,
        'employment_status' => 'active',
        'manager_id' => $manager?->id,
    ]);

    return [$user, $employee];
}

function routingLeave(User $user, int $inDays = 3): LeaveRequest
{
    $type = LeaveType::query()->firstOrCreate(['code' => 'IZ'], ['name' => 'Izin', 'attendance_status' => 'leave', 'is_paid' => true, 'is_active' => true]);

    test()->actingAs($user)->post('/my-leave', [
        'leave_type_id' => $type->id,
        'start_date' => now()->addDays($inDays)->format('Y-m-d'),
        'end_date' => now()->addDays($inDays)->format('Y-m-d'),
    ])->assertRedirect(route('my-leave.index'));

    return LeaveRequest::query()->latest('id')->firstOrFail();
}

test('a new manager can approve a request submitted before the manager changed', function () {
    [$oldBossUser, $oldBoss] = routingAccount('Bos Lama');
    [$newBossUser, $newBoss] = routingAccount('Bos Baru');
    [$user, $employee] = routingAccount('Budi', $oldBoss);

    $leave = routingLeave($user);
    expect($leave->supervisor_id)->toBe($oldBoss->id);

    $employee->update(['manager_id' => $newBoss->id]);

    expect($leave->refresh()->supervisor_id)->toBe($newBoss->id)
        ->and($leave->status)->toBe(LeaveRequestStatus::PendingSupervisor);

    $this->actingAs($newBossUser)->get('/my-leave')->assertOk()->assertSee('Budi');
    $this->actingAs($oldBossUser)->patch(route('my-leave.approve', $leave))->assertForbidden();
    $this->actingAs($newBossUser)->patch(route('my-leave.approve', $leave))->assertRedirect(route('my-leave.index'));

    expect($leave->refresh()->status)->toBe(LeaveRequestStatus::Approved);
});

test('a request filed before a manager was set moves from HR to the new manager', function () {
    [$bossUser, $boss] = routingAccount('Bos');
    [$user, $employee] = routingAccount('Budi');

    $leave = routingLeave($user);
    expect($leave->status)->toBe(LeaveRequestStatus::PendingHr);

    $employee->update(['manager_id' => $boss->id]);

    expect($leave->refresh()->status)->toBe(LeaveRequestStatus::PendingSupervisor)
        ->and($leave->supervisor_id)->toBe($boss->id);

    $this->actingAs($bossUser)->patch(route('my-leave.approve', $leave))->assertRedirect();
    expect($leave->refresh()->status)->toBe(LeaveRequestStatus::Approved);
});

test('removing the manager sends the pending request to HR', function () {
    [, $boss] = routingAccount('Bos');
    [$user, $employee] = routingAccount('Budi', $boss);
    $leave = routingLeave($user);

    $employee->update(['manager_id' => null]);

    expect($leave->refresh()->status)->toBe(LeaveRequestStatus::PendingHr)
        ->and($leave->supervisor_id)->toBeNull();
});

test('decided and legacy second-stage requests are left alone', function () {
    [$bossUser, $boss] = routingAccount('Bos');
    [, $newBoss] = routingAccount('Bos Baru');
    [$user, $employee] = routingAccount('Budi', $boss);

    $approved = routingLeave($user);
    $approved->update(['status' => LeaveRequestStatus::Approved]);

    $legacy = routingLeave($user, 5);
    $legacy->update(['status' => LeaveRequestStatus::PendingHr, 'supervisor_approved_by' => $bossUser->id, 'supervisor_decided_at' => now()]);

    $employee->update(['manager_id' => $newBoss->id]);

    expect($approved->refresh()->supervisor_id)->toBe($boss->id)
        ->and($legacy->refresh()->supervisor_id)->toBe($boss->id)
        ->and($legacy->status)->toBe(LeaveRequestStatus::PendingHr);
});

test('pending overtime follows the new manager', function () {
    [, $oldBoss] = routingAccount('Bos Lama');
    [, $newBoss] = routingAccount('Bos Baru');
    [, $employee] = routingAccount('Budi', $oldBoss);

    $overtime = OvertimeApproval::query()->create([
        'employee_id' => $employee->id,
        'supervisor_id' => $oldBoss->id,
        'work_date' => now()->toDateString(),
        'status' => OvertimeApproval::STATUS_PENDING,
    ]);

    $employee->update(['manager_id' => $newBoss->id]);

    expect($overtime->refresh()->supervisor_id)->toBe($newBoss->id);
});

test('the data fix migration realigns requests stuck on an old manager', function () {
    [, $oldBoss] = routingAccount('Bos Lama');
    [, $newBoss] = routingAccount('Bos Baru');
    [$user, $employee] = routingAccount('Budi', $oldBoss);
    $leave = routingLeave($user);

    // Atasan diganti langsung di database (tanpa event), seperti data lama.
    Employee::query()->whereKey($employee->id)->toBase()->update(['manager_id' => $newBoss->id]);

    (require database_path('migrations/2026_12_04_120000_reroute_pending_approvals_to_current_manager.php'))->up();

    expect($leave->refresh()->supervisor_id)->toBe($newBoss->id);
});
