<?php

use App\Enums\LeaveRequestStatus;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\LeaveBalanceService;
use App\Services\LeaveWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

// Tengah tahun, supaya rentang uji tidak melewati pergantian tahun (saldo per tahun).
beforeEach(fn () => $this->travelTo('2026-06-10 09:00'));

/**
 * HR & superadmin (izin leave.revise) bisa mengubah atau membatalkan cuti yang sudah
 * disetujui atasan, dengan alasan yang dikirim ke karyawan dan atasannya.
 *
 * @return array{hr: User, employee: Employee, employeeUser: User, supervisorUser: User, type: LeaveType, leave: LeaveRequest}
 */
function revisionFixture(array $hrPermissions = ['leave.view', 'leave.update', 'leave.revise']): array
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['leave.view', 'leave.update', 'leave.revise', 'my-leave.view', User::SCOPE_BYPASS_ATTENDANCE] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $hr = User::factory()->create();
    $hr->givePermissionTo([...$hrPermissions, User::SCOPE_BYPASS_ATTENDANCE]);
    $hr->forceFill(['bypass_team_scope' => true])->save();

    $supervisorUser = User::factory()->create();
    $supervisor = Employee::query()->create(['user_id' => $supervisorUser->id, 'full_name' => 'Sari Atasan', 'employment_status' => 'active']);

    $employeeUser = User::factory()->create();
    $employeeUser->givePermissionTo('my-leave.view');
    $employee = Employee::query()->create([
        'user_id' => $employeeUser->id, 'full_name' => 'Budi Staf', 'employment_status' => 'active', 'manager_id' => $supervisor->id,
    ]);

    $type = LeaveType::query()->create([
        'code' => 'CT', 'name' => 'Cuti Tahunan', 'attendance_status' => 'leave',
        'is_paid' => true, 'counts_against_balance' => true, 'default_quota_days' => 12, 'is_active' => true,
    ]);

    $leave = LeaveRequest::query()->create([
        'employee_id' => $employee->id, 'leave_type_id' => $type->id, 'supervisor_id' => $supervisor->id,
        'start_date' => now()->addDays(5)->toDateString(), 'end_date' => now()->addDays(7)->toDateString(),
        'reason' => 'Liburan.', 'status' => LeaveRequestStatus::Approved->value,
        'approved_by' => $supervisorUser->id, 'decided_at' => now(),
    ]);

    return compact('hr', 'employee', 'employeeUser', 'supervisorUser', 'type', 'leave');
}

test('HR cancels an approved leave with a reason; the days go back to the balance', function () {
    ['hr' => $hr, 'employee' => $employee, 'employeeUser' => $employeeUser, 'supervisorUser' => $supervisorUser, 'type' => $type, 'leave' => $leave] = revisionFixture();
    $balance = app(LeaveBalanceService::class);

    expect($balance->remaining($employee, $type, now()))->toBe(9);

    $this->actingAs($hr)->get(route('attendance.leave.index'))->assertOk()->assertSee(route('attendance.leave.edit', $leave));
    $this->actingAs($hr)->get(route('attendance.leave.edit', $leave))->assertOk()->assertSee('Batalkan cuti');

    $this->actingAs($hr)
        ->patch(route('attendance.leave.cancel', $leave), ['cancel_reason' => 'Karyawan membatalkan cutinya.'])
        ->assertRedirect(route('attendance.leave.index'));

    $leave->refresh();
    expect($leave->status)->toBe(LeaveRequestStatus::Cancelled)
        ->and($leave->cancelled_by)->toBe($hr->id)
        ->and($leave->cancel_reason)->toBe('Karyawan membatalkan cutinya.')
        ->and($balance->remaining($employee, $type, now()))->toBe(12);

    expect($employeeUser->notifications()->first()->data['message'])->toContain('dibatalkan oleh HR')->toContain('Karyawan membatalkan cutinya.');
    expect($supervisorUser->notifications()->first()->data['message'])->toContain('HR membatalkan');

    $this->actingAs($employeeUser)->get(route('my-leave.index'))->assertSee('Dibatalkan HR: Karyawan membatalkan cutinya.');
});

test('cancelling requires a reason', function () {
    ['hr' => $hr, 'leave' => $leave] = revisionFixture();

    $this->actingAs($hr)->patch(route('attendance.leave.cancel', $leave), ['cancel_reason' => ''])->assertSessionHasErrors('cancel_reason');

    expect($leave->refresh()->status)->toBe(LeaveRequestStatus::Approved);
});

test('HR edits the dates of an approved leave; it stays approved and the balance follows', function () {
    ['hr' => $hr, 'employee' => $employee, 'employeeUser' => $employeeUser, 'type' => $type, 'leave' => $leave] = revisionFixture();

    $this->actingAs($hr)->put(route('attendance.leave.update', $leave), [
        'leave_type_id' => $type->id,
        'start_date' => now()->addDays(10)->toDateString(),
        'end_date' => now()->addDays(11)->toDateString(),
        'reason' => 'Liburan.',
        'revision_note' => 'Digeser atas permintaan karyawan.',
    ])->assertRedirect(route('attendance.leave.index'))->assertSessionHasNoErrors();

    $leave->refresh();
    expect($leave->status)->toBe(LeaveRequestStatus::Approved)
        ->and($leave->start_date->toDateString())->toBe(now()->addDays(10)->toDateString())
        ->and($leave->revised_by)->toBe($hr->id)
        ->and(app(LeaveBalanceService::class)->remaining($employee, $type, now()))->toBe(10);

    expect($employeeUser->notifications()->first()->data['message'])->toContain('diubah HR')->toContain('Digeser atas permintaan karyawan.');
});

test('editing checks the balance without counting the leave itself twice', function () {
    ['hr' => $hr, 'type' => $type, 'leave' => $leave] = revisionFixture();

    // 3 hari sudah dipakai cuti ini sendiri; 12 hari pas dengan kuota → boleh.
    $this->actingAs($hr)->put(route('attendance.leave.update', $leave), [
        'leave_type_id' => $type->id,
        'start_date' => now()->addDays(5)->toDateString(),
        'end_date' => now()->addDays(16)->toDateString(),
        'revision_note' => 'Diperpanjang.',
    ])->assertSessionHasNoErrors();

    // 13 hari melebihi kuota.
    $this->actingAs($hr)->put(route('attendance.leave.update', $leave), [
        'leave_type_id' => $type->id,
        'start_date' => now()->addDays(5)->toDateString(),
        'end_date' => now()->addDays(17)->toDateString(),
        'revision_note' => 'Diperpanjang lagi.',
    ])->assertSessionHasErrors('leave_type_id');
});

test('editing a past approved leave gives the dropped days back to attendance', function () {
    ['hr' => $hr, 'employee' => $employee, 'type' => $type, 'leave' => $leave] = revisionFixture();
    $leave->update(['start_date' => now()->subDays(2)->toDateString(), 'end_date' => now()->subDay()->toDateString()]);
    app(LeaveWorkflow::class)->syncAttendance($leave);

    $dropped = now()->subDays(2)->toDateString();
    expect(Attendance::query()->where('employee_id', $employee->id)->whereDate('work_date', $dropped)->value('status')?->value)->toBe('leave');

    $this->actingAs($hr)->put(route('attendance.leave.update', $leave), [
        'leave_type_id' => $type->id,
        'start_date' => now()->subDay()->toDateString(),
        'end_date' => now()->subDay()->toDateString(),
        'revision_note' => 'Hanya satu hari.',
    ])->assertSessionHasNoErrors();

    expect(Attendance::query()->where('employee_id', $employee->id)->whereDate('work_date', $dropped)->value('status')?->value)->not->toBe('leave');
});

test('without leave.revise, or on a pending leave, or on your own leave, nothing can be changed', function () {
    ['hr' => $hr, 'leave' => $leave, 'employee' => $employee] = revisionFixture(['leave.view', 'leave.update']);

    $this->actingAs($hr)->get(route('attendance.leave.edit', $leave))->assertForbidden();
    $this->actingAs($hr)->patch(route('attendance.leave.cancel', $leave), ['cancel_reason' => 'x'])->assertForbidden();
    $this->actingAs($hr)->get(route('attendance.leave.index'))->assertDontSee(route('attendance.leave.edit', $leave));

    $hr->givePermissionTo('leave.revise');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $leave->update(['status' => LeaveRequestStatus::PendingSupervisor->value]);
    $this->actingAs($hr)->patch(route('attendance.leave.cancel', $leave), ['cancel_reason' => 'x'])->assertForbidden();

    $leave->update(['status' => LeaveRequestStatus::Approved->value]);
    $employee->update(['user_id' => $hr->id]);
    $this->actingAs($hr)->patch(route('attendance.leave.cancel', $leave), ['cancel_reason' => 'x'])->assertForbidden();

    expect($leave->refresh()->status)->toBe(LeaveRequestStatus::Approved);
});
