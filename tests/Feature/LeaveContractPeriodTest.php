<?php

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Models\User;
use App\Services\LeaveBalanceService;
use App\Support\LeaveGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/**
 * Reset saldo cuti per kontrak: aktivasi tidak boleh mengubah angka sisa yang
 * sedang berjalan, dan sesudahnya saldo kembali penuh mengikuti kontrak.
 */
function cpType(int $quota = 12): LeaveType
{
    return LeaveType::query()->create([
        'code' => 'CT', 'name' => 'Cuti Tahunan', 'attendance_status' => 'leave',
        'is_paid' => true, 'counts_against_balance' => true, 'default_quota_days' => $quota, 'is_active' => true,
    ]);
}

function cpEmployee(string $name = 'Budi Kontrak'): Employee
{
    return Employee::query()->create(['full_name' => $name, 'employment_status' => 'active']);
}

function cpContract(Employee $employee, string $start, ?string $end, string $type = 'PKWT', string $status = 'active'): EmployeeContract
{
    return $employee->contracts()->create([
        'contract_number' => 'K-'.$employee->id.'-'.$start,
        'contract_type' => $type,
        'start_date' => $start,
        'end_date' => $end,
        'status' => $status,
    ]);
}

function cpLeave(Employee $employee, LeaveType $type, string $start, string $end, LeaveRequestStatus $status = LeaveRequestStatus::Approved): LeaveRequest
{
    return LeaveRequest::query()->create([
        'employee_id' => $employee->id, 'leave_type_id' => $type->id,
        'start_date' => $start, 'end_date' => $end, 'reason' => 'Uji.', 'status' => $status->value,
    ]);
}

function cpService(): LeaveBalanceService
{
    return app(LeaveBalanceService::class);
}

function cpActivate(string $since): void
{
    Setting::set(LeaveBalanceService::SETTING_CONTRACT_SINCE, $since);
}

function cpAdmin(): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['leave-balances.view', 'leave-balances.update', User::SCOPE_BYPASS_ATTENDANCE] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $user = User::factory()->create();
    $user->givePermissionTo(['leave-balances.view', 'leave-balances.update', User::SCOPE_BYPASS_ATTENDANCE]);

    return $user;
}

afterEach(fn () => Carbon::setTestNow());

test('without activation the balance is per calendar year, exactly as before', function () {
    Carbon::setTestNow('2026-12-04');
    $type = cpType();
    $employee = cpEmployee();
    cpContract($employee, '2025-05-15', null, 'PKWTT');
    cpLeave($employee, $type, '2026-03-02', '2026-03-04');          // 3 hari
    cpLeave($employee, $type, '2025-12-01', '2025-12-05');          // tahun lalu

    $period = cpService()->period($employee, now());

    expect($period->kind)->toBe('calendar')
        ->and($period->label())->toContain('1 Jan 2026')
        ->and(cpService()->remaining($employee, $type, now()))->toBe(9)
        ->and(cpService()->remaining($employee, $type, 2025))->toBe(7);
});

test('activation keeps every current remaining balance unchanged', function () {
    Carbon::setTestNow('2026-12-04');
    $type = cpType();

    $permanent = cpEmployee('Tetap');
    cpContract($permanent, '2020-05-15', null, 'PKWTT');
    cpLeave($permanent, $type, '2026-02-02', '2026-02-06');         // 5 hari

    $fixedTerm = cpEmployee('PKWT');
    cpContract($fixedTerm, '2026-03-01', '2027-02-28');
    cpLeave($fixedTerm, $type, '2026-01-12', '2026-01-13');         // 2 hari, sebelum kontrak ini
    LeaveBalance::query()->create(['employee_id' => $fixedTerm->id, 'leave_type_id' => $type->id, 'year' => 2026, 'quota_days' => 14]);

    $noContract = cpEmployee('Tanpa kontrak');
    cpLeave($noContract, $type, '2026-06-01', '2026-06-01', LeaveRequestStatus::PendingHr);

    $before = collect([$permanent, $fixedTerm, $noContract])->map(fn ($e) => cpService()->remaining($e, $type, now()))->all();

    cpActivate('2026-12-04');

    $after = collect([$permanent, $fixedTerm, $noContract])->map(fn ($e) => cpService()->remaining($e, $type, now()))->all();

    expect($before)->toBe([7, 12, 11])
        ->and($after)->toBe($before);
});

test('after activation there is no 1 January reset; the balance resets on the contract anniversary', function () {
    Carbon::setTestNow('2026-12-04');
    $type = cpType();
    $employee = cpEmployee();
    cpContract($employee, '2020-05-15', null, 'PKWTT');
    cpLeave($employee, $type, '2026-02-02', '2026-02-06');          // 5 hari
    cpActivate('2026-12-04');

    $transition = cpService()->period($employee, Carbon::parse('2027-03-01'));

    expect($transition->kind)->toBe('transition')
        ->and($transition->start->toDateString())->toBe('2026-01-01')
        ->and($transition->end->toDateString())->toBe('2027-05-14')
        ->and(cpService()->remaining($employee, $type, Carbon::parse('2027-03-01')))->toBe(7);

    $next = cpService()->period($employee, Carbon::parse('2027-05-15'));

    expect($next->kind)->toBe('contract')
        ->and($next->start->toDateString())->toBe('2027-05-15')
        ->and($next->end->toDateString())->toBe('2028-05-14')
        ->and(cpService()->remaining($employee, $type, Carbon::parse('2027-05-15')))->toBe(12);
});

test('a renewed contract starts a fresh balance', function () {
    Carbon::setTestNow('2026-12-04');
    $type = cpType();
    $employee = cpEmployee();
    cpContract($employee, '2026-01-01', '2026-12-31', 'PKWT', 'renewed');
    cpContract($employee, '2027-01-01', '2027-06-30');
    cpLeave($employee, $type, '2026-04-06', '2026-04-08');          // 3 hari
    cpActivate('2026-12-04');

    expect(cpService()->remaining($employee, $type, now()))->toBe(9);

    $renewed = Carbon::parse('2027-01-10');
    cpLeave($employee, $type, '2027-01-10', '2027-01-11');          // 2 hari

    expect(cpService()->period($employee, $renewed)->label())->toBe('1 Jan 2027 – 30 Jun 2027')
        ->and(cpService()->remaining($employee, $type, $renewed))->toBe(10);
});

test('leave already booked after 31 December now counts in the running period', function () {
    Carbon::setTestNow('2026-12-04');
    $type = cpType();
    $employee = cpEmployee();
    cpContract($employee, '2025-07-01', null, 'PKWTT');
    cpLeave($employee, $type, '2027-01-04', '2027-01-05', LeaveRequestStatus::PendingSupervisor);

    expect(cpService()->remaining($employee, $type, now()))->toBe(12);

    cpActivate('2026-12-04');

    expect(cpService()->period($employee, now())->end->toDateString())->toBe('2027-06-30')
        ->and(cpService()->remaining($employee, $type, now()))->toBe(10);
});

test('the request guard checks the contract period of the leave start date', function () {
    Carbon::setTestNow('2026-12-04');
    $type = cpType(3);
    $employee = cpEmployee();
    cpContract($employee, '2024-02-01', null, 'PKWTT');
    cpLeave($employee, $type, '2026-03-02', '2026-03-04');          // 3 hari, habis
    cpActivate('2026-12-04');

    $validator = validator([], []);
    LeaveGuard::check($validator, $employee, $type->id, '2027-01-11', '2027-01-11');
    expect($validator->errors()->has('leave_type_id'))->toBeTrue();

    $validator = validator([], []);
    LeaveGuard::check($validator, $employee, $type->id, '2027-02-01', '2027-02-01');
    expect($validator->errors()->has('leave_type_id'))->toBeFalse();
});

test('quota edits in contract mode belong to the running period and leave old rows alone', function () {
    Carbon::setTestNow('2027-06-01');
    $type = cpType();
    $employee = cpEmployee();
    cpContract($employee, '2020-05-15', null, 'PKWTT');
    LeaveBalance::query()->create(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => 2026, 'quota_days' => 8]);
    cpActivate('2026-12-04');

    $this->actingAs(cpAdmin())
        ->put('/attendance/leave-balances', ['employee_id' => $employee->id, 'quota' => [$employee->id => [$type->id => 15]]])
        ->assertRedirect();

    expect(LeaveBalance::query()->where('year', 2026)->whereNull('period_start')->value('quota_days'))->toBe(8)
        ->and(LeaveBalance::query()->whereNotNull('period_start')->first()->period_start->toDateString())->toBe('2027-05-15')
        ->and(cpService()->quota($employee, $type, now()))->toBe(15)
        ->and(cpService()->quota($employee, $type, Carbon::parse('2027-01-01')))->toBe(8);
});

test('the preview page shows the next reset and activation stores only the date', function () {
    Carbon::setTestNow('2026-12-04');
    $type = cpType();
    $employee = cpEmployee();
    cpContract($employee, '2020-05-15', null, 'PKWTT');
    $admin = cpAdmin();

    $this->actingAs($admin)->get('/attendance/leave-balances/period')
        ->assertOk()
        ->assertSee('Budi Kontrak')
        ->assertSee('15 Mei 2027', false);

    $this->actingAs($admin)->post('/attendance/leave-balances/period')->assertSessionHasErrors('confirm');
    expect(Setting::get(LeaveBalanceService::SETTING_CONTRACT_SINCE))->toBeNull();

    $this->actingAs($admin)->post('/attendance/leave-balances/period', ['confirm' => '1'])->assertRedirect();
    expect(Setting::get(LeaveBalanceService::SETTING_CONTRACT_SINCE))->toBe('2026-12-04')
        ->and(LeaveBalance::query()->count())->toBe(0);

    $this->actingAs($admin)->get('/attendance/leave-balances')->assertOk()->assertSee('Periode 1 Jan 2026 – 14 Mei 2027');

    $this->actingAs($admin)->delete('/attendance/leave-balances/period')->assertRedirect();
    expect(cpService()->contractModeActive())->toBeFalse();
});

test('saving quota touches only the one employee whose row was saved', function () {
    Carbon::setTestNow('2026-12-04');
    $type = cpType();
    $saved = cpEmployee('Disimpan');
    $other = cpEmployee('Tersentuh');

    $this->actingAs(cpAdmin())
        ->put('/attendance/leave-balances', ['employee_id' => $saved->id, 'quota' => [
            $saved->id => [$type->id => 15],
            $other->id => [$type->id => 1],
        ]])
        ->assertRedirect()
        ->assertSessionHas('status', 'Kuota cuti Disimpan berhasil disimpan.');

    expect(cpService()->quota($saved, $type, now()))->toBe(15)
        ->and(cpService()->quota($other, $type, now()))->toBe(12);

    $this->actingAs(cpAdmin())
        ->put('/attendance/leave-balances', ['quota' => [$other->id => [$type->id => 1]]])
        ->assertNotFound();
});

test('an employee whose first contract starts after activation gets a full first period', function () {
    Carbon::setTestNow('2026-12-04');
    $type = cpType();
    $employee = cpEmployee();
    cpContract($employee, '2026-12-20', '2027-12-19');
    cpActivate('2026-12-04');

    $period = cpService()->period($employee, Carbon::parse('2026-12-21'));

    expect($period->kind)->toBe('contract')
        ->and($period->label())->toBe('20 Des 2026 – 19 Des 2027')
        ->and(cpService()->period($employee, Carbon::parse('2026-12-10'))->end->toDateString())->toBe('2026-12-19');
});
