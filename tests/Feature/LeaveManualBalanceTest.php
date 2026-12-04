<?php

use App\Enums\LeaveRequestStatus;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Models\User;
use App\Services\LeaveBalanceService;
use App\Support\LeaveGuard;
use App\Support\LeaveReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/**
 * Saldo cuti manual: tanpa reset otomatis; saldo hanya bertambah bila HR
 * menambahkannya, dan aktivasi tidak mengubah angka sisa yang sedang berjalan.
 */
function mbType(int $quota = 12): LeaveType
{
    return LeaveType::query()->create([
        'code' => 'CT', 'name' => 'Cuti Tahunan', 'attendance_status' => 'leave',
        'is_paid' => true, 'counts_against_balance' => true, 'default_quota_days' => $quota, 'is_active' => true,
    ]);
}

function mbEmployee(string $name = 'Budi Saldo'): Employee
{
    return Employee::query()->create(['full_name' => $name, 'employment_status' => 'active']);
}

function mbLeave(Employee $employee, LeaveType $type, string $start, string $end, LeaveRequestStatus $status = LeaveRequestStatus::Approved): LeaveRequest
{
    return LeaveRequest::query()->create([
        'employee_id' => $employee->id, 'leave_type_id' => $type->id,
        'start_date' => $start, 'end_date' => $end, 'reason' => 'Uji.', 'status' => $status->value,
    ]);
}

function mb(): LeaveBalanceService
{
    return app(LeaveBalanceService::class);
}

function mbAdmin(?Employee $own = null): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['leave-balances.view', 'leave-balances.update', User::SCOPE_BYPASS_ATTENDANCE] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $user = User::factory()->create();
    $user->givePermissionTo(['leave-balances.view', 'leave-balances.update', User::SCOPE_BYPASS_ATTENDANCE]);

    if ($own) {
        $own->forceFill(['user_id' => $user->id])->save();
    }

    return $user->fresh();
}

afterEach(fn () => Carbon::setTestNow());

test('activation keeps every remaining balance unchanged', function () {
    Carbon::setTestNow('2026-12-04');
    $type = mbType();
    $a = mbEmployee('A');
    mbLeave($a, $type, '2026-02-02', '2026-02-06');                     // 5 hari
    $b = mbEmployee('B');
    LeaveBalance::query()->create(['employee_id' => $b->id, 'leave_type_id' => $type->id, 'year' => 2026, 'quota_days' => 14]);
    mbLeave($b, $type, '2026-06-01', '2026-06-01', LeaveRequestStatus::PendingHr);

    $before = [mb()->remaining($a, $type, now()), mb()->remaining($b, $type, now())];
    mb()->activateManual(null);

    expect($before)->toBe([7, 13])
        ->and([mb()->remaining($a, $type, now()), mb()->remaining($b, $type, now())])->toBe($before)
        ->and(LeaveBalanceEntry::query()->where('kind', 'opening')->pluck('days')->sort()->values()->all())->toBe([12, 14]);
});

test('there is no automatic reset on 1 January; only HR additions raise the balance', function () {
    Carbon::setTestNow('2026-12-04');
    $type = mbType();
    $employee = mbEmployee();
    mbLeave($employee, $type, '2026-03-02', '2026-03-04');               // 3 hari
    mb()->activateManual(null);

    Carbon::setTestNow('2027-02-01');
    mbLeave($employee, $type, '2027-01-11', '2027-01-12');               // 2 hari
    expect(mb()->remaining($employee, $type, now()))->toBe(7);

    mb()->adjust($employee, $type, 12, 'Jatah 2027', null);
    expect(mb()->remaining($employee, $type, now()))->toBe(19);
});

test('employees who join after activation start at zero', function () {
    Carbon::setTestNow('2026-12-04');
    $type = mbType();
    mb()->activateManual(null);

    $newcomer = mbEmployee('Baru');

    expect(mb()->remaining($newcomer, $type, now()))->toBe(0);

    $validator = validator([], []);
    LeaveGuard::check($validator, $newcomer, $type->id, '2026-12-10', '2026-12-10');
    expect($validator->errors()->has('leave_type_id'))->toBeTrue();
});

test('years before activation keep their calendar-year numbers in the recap', function () {
    Carbon::setTestNow('2026-12-04');
    $type = mbType();
    $employee = mbEmployee();
    mbLeave($employee, $type, '2025-05-05', '2025-05-07');               // 3 hari, 2025
    mb()->activateManual(null);

    $row = app(LeaveReport::class)->build(2025)['rows']->first();
    expect($row['cells'][$type->id])->toMatchArray(['used' => 3, 'quota' => 12, 'remaining' => 9]);

    mb()->adjust($employee, $type, 5, 'Bonus', null);
    $row = app(LeaveReport::class)->build(2026)['rows']->first();
    expect($row['cells'][$type->id])->toMatchArray(['used' => 0, 'quota' => 17, 'remaining' => 17]);
});

test('HR adjusts one employee with a required note, and every change is recorded', function () {
    Carbon::setTestNow('2026-12-04');
    $type = mbType();
    $employee = mbEmployee();
    $other = mbEmployee('Lain');
    mb()->activateManual(null);
    $admin = mbAdmin();

    $this->actingAs($admin)
        ->post("/attendance/leave-balances/employees/{$employee->id}/adjust", ['leave_type_id' => $type->id, 'days' => 3, 'note' => ''])
        ->assertSessionHasErrors('note');

    $this->actingAs($admin)
        ->post("/attendance/leave-balances/employees/{$employee->id}/adjust", ['leave_type_id' => $type->id, 'days' => 0, 'note' => 'x'])
        ->assertSessionHasErrors('days');

    $this->actingAs($admin)
        ->post("/attendance/leave-balances/employees/{$employee->id}/adjust", ['leave_type_id' => $type->id, 'days' => -2, 'note' => 'Koreksi'])
        ->assertRedirect()
        ->assertSessionHas('status', 'Saldo Cuti Tahunan Budi Saldo: 12 → 10 hari.');

    expect(mb()->remaining($employee, $type, now()))->toBe(10)
        ->and(mb()->remaining($other, $type, now()))->toBe(12)
        ->and(LeaveBalanceEntry::query()->where('kind', 'adjustment')->first())
        ->toMatchArray(['days' => -2, 'note' => 'Koreksi', 'created_by' => $admin->id])
        ->and(ActivityLog::query()->where('description', 'like', 'Mengurangi saldo%')->exists())->toBeTrue();

    $this->actingAs($admin)->get("/attendance/leave-balances/employees/{$employee->id}")
        ->assertOk()->assertSee('Koreksi')->assertSee('Saldo awal: kuota 2026');
});

test('nobody can change their own leave balance', function () {
    Carbon::setTestNow('2026-12-04');
    $type = mbType();
    $me = mbEmployee('Saya HR');
    $admin = mbAdmin($me);

    $this->actingAs($admin)
        ->put('/attendance/leave-balances', ['employee_id' => $me->id, 'quota' => [$me->id => [$type->id => 30]]])
        ->assertSessionHasErrors('employee_id');
    expect(mb()->remaining($me, $type, now()))->toBe(12);

    mb()->activateManual(null);

    $this->actingAs($admin)
        ->post("/attendance/leave-balances/employees/{$me->id}/adjust", ['leave_type_id' => $type->id, 'days' => 10, 'note' => 'Iseng'])
        ->assertSessionHasErrors('employee_id');
    expect(mb()->remaining($me, $type, now()))->toBe(12);
});

test('yearly quota edits save only the one employee whose row was saved', function () {
    Carbon::setTestNow('2026-12-04');
    $type = mbType();
    $saved = mbEmployee('Disimpan');
    $other = mbEmployee('Tersentuh');

    $this->actingAs(mbAdmin())
        ->put('/attendance/leave-balances', ['employee_id' => $saved->id, 'quota' => [
            $saved->id => [$type->id => 15],
            $other->id => [$type->id => 1],
        ]])
        ->assertSessionHas('status', 'Kuota cuti Disimpan berhasil disimpan.');

    expect(mb()->quota($saved, $type, now()))->toBe(15)
        ->and(mb()->quota($other, $type, now()))->toBe(12);
});

test('the rule page activates and deactivates manual balances', function () {
    Carbon::setTestNow('2026-12-04');
    $type = mbType();
    mbEmployee();
    $admin = mbAdmin();

    $this->actingAs($admin)->get('/attendance/leave-balances/rule')->assertOk()->assertSee('Budi Saldo')->assertSee('12 hari');

    $this->actingAs($admin)->post('/attendance/leave-balances/rule')->assertSessionHasErrors('confirm');
    expect(mb()->manualActive())->toBeFalse();

    $this->actingAs($admin)->post('/attendance/leave-balances/rule', ['confirm' => '1'])->assertRedirect();
    expect(Setting::get(LeaveBalanceService::SETTING_MANUAL_SINCE))->toBe('2026-12-04');

    $this->actingAs($admin)->get('/attendance/leave-balances')->assertOk()->assertSee('Saldo Cuti per Karyawan')->assertSee('Riwayat');

    $this->actingAs($admin)->delete('/attendance/leave-balances/rule')->assertRedirect();
    expect(mb()->manualActive())->toBeFalse();
});

test('the history reads as a ledger: opening balance first, then a running balance', function () {
    Carbon::setTestNow('2026-12-04 10:00');
    $type = mbType();
    $employee = mbEmployee('Ela');
    mbLeave($employee, $type, '2026-10-05', '2026-10-05');
    mbLeave($employee, $type, '2026-10-12', '2026-10-12');
    mbLeave($employee, $type, '2026-11-30', '2026-11-30');
    mb()->activateManual(null);
    mb()->adjust($employee, $type, 2, 'Koreksi saldo kontrak baru', null);

    $rows = $this->actingAs(mbAdmin())->get("/attendance/leave-balances/employees/{$employee->id}")
        ->assertOk()
        ->viewData('rows');

    expect($rows->map(fn ($r) => [$r['date']->toDateString(), $r['days'], $r['balance']])->all())->toBe([
        ['2026-01-01', 12, 12],
        ['2026-10-05', -1, 11],
        ['2026-10-12', -1, 10],
        ['2026-11-30', -1, 9],
        ['2026-12-04', 2, 11],
    ]);
});
