<?php

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Shift;
use App\Models\User;
use App\Services\AttendanceResolver;
use App\Services\LeaveBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/**
 * @return array{hr: User, scheduler: User, employee: Employee, shift: Shift, date: string}
 */
function collectiveFixture(): array
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $base = [...attendanceMenuPermissions(), 'attendance.view.all'];
    foreach ([...$base, 'collective-leave.update'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $hr = User::factory()->create();
    $hr->givePermissionTo([...$base, 'collective-leave.update']);
    $hr->forceFill(['bypass_team_scope' => true])->save();

    // Bisa mengubah jadwal, tapi bukan HRD/superadmin.
    $scheduler = User::factory()->create();
    $scheduler->givePermissionTo($base);
    $scheduler->forceFill(['bypass_team_scope' => true])->save();

    $employee = Employee::query()->create(['full_name' => 'Rian', 'employment_status' => 'active']);
    $shift = Shift::query()->create([
        'code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true,
    ]);

    $date = now()->addDays(3)->toDateString();
    EmployeeSchedule::query()->create([
        'employee_id' => $employee->id, 'work_date' => $date,
        'shift_id' => $shift->id, 'is_day_off' => false, 'source' => 'generated',
    ]);

    return compact('hr', 'scheduler', 'employee', 'shift', 'date');
}

test('hr can mark a day as collective leave from the roster cell', function () {
    $f = collectiveFixture();

    $response = $this->actingAs($f['hr'])->postJson('/attendance/schedules/override', [
        'employee_id' => $f['employee']->id,
        'work_date' => $f['date'],
        'is_collective_leave' => 1,
    ]);

    $response->assertOk();
    expect($response->json('cell'))->toContain('CB')->toContain('data-collective="1"');

    $row = EmployeeSchedule::query()->where('employee_id', $f['employee']->id)->first();
    expect($row->is_collective_leave)->toBeTrue()
        ->and($row->is_day_off)->toBeTrue()
        ->and($row->shift_id)->toBeNull()
        ->and($row->note)->toBe('Cuti bersama');
});

test('a scheduler without the permission can neither set nor overwrite collective leave', function () {
    $f = collectiveFixture();

    $this->actingAs($f['scheduler'])->postJson('/attendance/schedules/override', [
        'employee_id' => $f['employee']->id,
        'work_date' => $f['date'],
        'is_collective_leave' => 1,
    ])->assertForbidden();

    $this->actingAs($f['hr'])->postJson('/attendance/schedules/override', [
        'employee_id' => $f['employee']->id, 'work_date' => $f['date'], 'is_collective_leave' => 1,
    ])->assertOk();

    $this->actingAs($f['scheduler'])->postJson('/attendance/schedules/override', [
        'employee_id' => $f['employee']->id,
        'work_date' => $f['date'],
        'shift_id' => $f['shift']->id,
    ])->assertForbidden();

    $this->actingAs($f['scheduler'])->post('/attendance/schedules/collective-leave', [
        'action' => 'apply', 'start_date' => $f['date'], 'end_date' => $f['date'],
    ])->assertForbidden();

    expect(EmployeeSchedule::query()->where('employee_id', $f['employee']->id)->value('is_collective_leave'))->toBeTrue();
});

test('hr can apply and cancel collective leave in bulk', function () {
    $f = collectiveFixture();
    $other = Employee::query()->create(['full_name' => 'Sari', 'employment_status' => 'active']);
    $next = now()->addDays(4)->toDateString();

    $this->actingAs($f['hr'])->post('/attendance/schedules/collective-leave', [
        'action' => 'apply', 'start_date' => $f['date'], 'end_date' => $next, 'note' => 'Cuti bersama Natal',
    ])->assertRedirect()->assertSessionHas('status');

    expect(EmployeeSchedule::query()->where('is_collective_leave', true)->count())->toBe(4)
        ->and(EmployeeSchedule::query()->where('employee_id', $other->id)->value('note'))->toBe('Cuti bersama Natal');

    $this->actingAs($f['hr'])->post('/attendance/schedules/collective-leave', [
        'action' => 'clear', 'start_date' => $f['date'], 'end_date' => $next,
    ])->assertRedirect();

    expect(EmployeeSchedule::query()->where('is_collective_leave', true)->count())->toBe(0);
});

test('collective leave is not absence and does not reduce the leave balance', function () {
    $f = collectiveFixture();
    $type = LeaveType::query()->create([
        'code' => 'CT', 'name' => 'Cuti Tahunan', 'attendance_status' => 'leave',
        'is_paid' => true, 'counts_against_balance' => true, 'default_quota_days' => 12, 'is_active' => true,
    ]);
    $balances = app(LeaveBalanceService::class);
    $before = $balances->remaining($f['employee'], $type, now()->addDays(3));

    $this->actingAs($f['hr'])->post('/attendance/schedules/collective-leave', [
        'action' => 'apply', 'start_date' => $f['date'], 'end_date' => $f['date'],
    ])->assertRedirect();

    $attendance = app(AttendanceResolver::class)->resolve($f['employee'], now()->addDays(3));

    expect($attendance->status)->toBe(AttendanceStatus::CollectiveLeave)
        ->and(LeaveRequest::query()->count())->toBe(0)
        ->and($balances->remaining($f['employee'], $type, now()->addDays(3)))->toBe($before);
});

test('an already recorded absence turns into collective leave once the day is marked', function () {
    $f = collectiveFixture();
    $date = now()->subDay()->toDateString();
    EmployeeSchedule::query()->create([
        'employee_id' => $f['employee']->id, 'work_date' => $date,
        'shift_id' => $f['shift']->id, 'is_day_off' => false, 'source' => 'generated',
    ]);
    app(AttendanceResolver::class)->resolve($f['employee'], now()->subDay());
    expect(Attendance::query()->whereDate('work_date', $date)->value('status'))->toBe(AttendanceStatus::Absent);

    $this->actingAs($f['hr'])->post('/attendance/schedules/collective-leave', [
        'action' => 'apply', 'start_date' => $date, 'end_date' => $date,
    ])->assertRedirect();

    expect(Attendance::query()->whereDate('work_date', $date)->first()->status)->toBe(AttendanceStatus::CollectiveLeave);
});

test('the roster shows the collective leave button only to permission holders', function () {
    $f = collectiveFixture();

    $this->actingAs($f['hr'])->get('/attendance/schedules')->assertOk()->assertSee('data-open-collective', false);
    $this->actingAs($f['scheduler'])->get('/attendance/schedules')->assertOk()->assertDontSee('data-open-collective', false);
});

test('a shift swap cannot take over a collective leave day', function () {
    $f = collectiveFixture();
    $partner = Employee::query()->create(['full_name' => 'Sari', 'employment_status' => 'active']);
    EmployeeSchedule::query()->create([
        'employee_id' => $partner->id, 'work_date' => $f['date'],
        'shift_id' => null, 'is_day_off' => true, 'is_collective_leave' => true, 'source' => 'manual',
    ]);

    $errors = app(\App\Services\ShiftSwapService::class)->conflicts(
        \App\Models\ShiftSwapRequest::TYPE_COVER, $f['employee'], now()->addDays(3), $partner, null,
    );

    expect($errors)->toContain('Rekan sedang cuti/libur pada tanggal itu.');
});

test('a collective leave day inside an annual leave request does not use the balance', function () {
    $f = collectiveFixture();
    $type = LeaveType::query()->create([
        'code' => 'CT', 'name' => 'Cuti Tahunan', 'attendance_status' => 'leave',
        'is_paid' => true, 'counts_against_balance' => true, 'default_quota_days' => 12, 'is_active' => true,
    ]);
    $balances = app(LeaveBalanceService::class);
    $at = now()->addDays(3);

    $leave = LeaveRequest::query()->create([
        'employee_id' => $f['employee']->id, 'leave_type_id' => $type->id,
        'start_date' => now()->addDays(2)->toDateString(), 'end_date' => now()->addDays(4)->toDateString(),
        'reason' => 'Liburan', 'status' => 'approved',
    ]);
    expect($leave->days)->toBe(3);
    $before = $balances->remaining($f['employee'], $type, $at);

    // HR menetapkan cuti bersama di tengah rentang cuti yang sudah disetujui.
    $this->actingAs($f['hr'])->post('/attendance/schedules/collective-leave', [
        'action' => 'apply', 'start_date' => $f['date'], 'end_date' => $f['date'],
    ])->assertRedirect();

    expect($leave->fresh()->days)->toBe(2)
        ->and($balances->remaining($f['employee'], $type, $at))->toBe($before + 1)
        ->and(app(AttendanceResolver::class)->resolve($f['employee'], $at)->status)->toBe(AttendanceStatus::CollectiveLeave);

    // Dibatalkan: hari itu kembali terhitung.
    $this->actingAs($f['hr'])->post('/attendance/schedules/collective-leave', [
        'action' => 'clear', 'start_date' => $f['date'], 'end_date' => $f['date'],
    ])->assertRedirect();

    expect($leave->fresh()->days)->toBe(3);
});

test('the quota check on a new request ignores collective leave days', function () {
    $f = collectiveFixture();
    $type = LeaveType::query()->create([
        'code' => 'CT', 'name' => 'Cuti Tahunan', 'attendance_status' => 'leave',
        'is_paid' => true, 'counts_against_balance' => true, 'default_quota_days' => 12, 'is_active' => true,
    ]);
    EmployeeSchedule::query()->where('employee_id', $f['employee']->id)->update(['is_collective_leave' => true, 'is_day_off' => true, 'shift_id' => null]);

    expect(LeaveRequest::countDays($f['employee']->id, now()->addDays(2), now()->addDays(4)))->toBe(2);
});
