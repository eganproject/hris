<?php

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\OvertimeApproval;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function overtimeHr(): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $permissions = [...attendanceMenuPermissions(['view', 'update']), 'attendance.view.all'];

    foreach ($permissions as $p) {
        Permission::findOrCreate($p, 'web');
    }
    $user = User::factory()->create();
    $user->givePermissionTo($permissions);
    // Absensi Harian & Jadwal Kerja dipersempit ke bawahan; pengguna ini
    // mewakili HR/administrator yang dikecualikan lewat Kontrol Akses.
    $user->forceFill(['bypass_team_scope' => true])->save();

    return $user;
}

/**
 * A subordinate (with a login) plus their supervisor (with a login), and an
 * attendance row on the overtime day so the computed minutes have a source.
 *
 * @return array{0: User, 1: Employee, 2: User, 3: string}
 */
function overtimeStaff(int $computedMinutes = 90): array
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('my-overtime.view', 'web');

    $supervisorUser = User::factory()->create();
    $supervisorUser->givePermissionTo('my-overtime.view');
    // Absensi Harian & Jadwal Kerja dipersempit ke bawahan; pengguna ini
    // mewakili HR/administrator yang dikecualikan lewat Kontrol Akses.
    $supervisorUser->forceFill(['bypass_team_scope' => true])->save();
    $supervisor = Employee::query()->create([
        'user_id' => $supervisorUser->id, 'full_name' => 'Sari Atasan', 'employment_status' => 'active',
    ]);

    $employeeUser = User::factory()->create();
    $employeeUser->givePermissionTo('my-overtime.view');
    // Absensi Harian & Jadwal Kerja dipersempit ke bawahan; pengguna ini
    // mewakili HR/administrator yang dikecualikan lewat Kontrol Akses.
    $employeeUser->forceFill(['bypass_team_scope' => true])->save();
    $employee = Employee::query()->create([
        'user_id' => $employeeUser->id, 'full_name' => 'Budi', 'employment_status' => 'active',
        'manager_id' => $supervisor->id,
    ]);

    // Must be inside the current month (the HR recap is monthly) but never in the
    // future — filing overtime is only allowed for a day that has already happened.
    // "start of month + 5" broke on the 1st–5th of every month.
    $date = now()->startOfMonth()->toDateString();

    Attendance::query()->create([
        'employee_id' => $employee->id, 'work_date' => $date,
        'status' => 'present', 'overtime_minutes' => $computedMinutes,
    ]);

    return [$employeeUser, $employee, $supervisorUser, $date];
}

/** The employee files the request their supervisor then has to decide on. */
function requestOvertime(User $employeeUser, string $date, string $end = '18:30', string $start = '17:00'): OvertimeApproval
{
    test()->actingAs($employeeUser)->post('/my-overtime', [
        'work_date' => $date,
        'start_time' => $start,
        'end_time' => $end,
        'reason' => 'Kejar target produksi.',
    ])->assertRedirect('/my-overtime');

    return OvertimeApproval::query()->latest('id')->firstOrFail();
}

test('the supervisor approves overtime and it appears in the HR recap', function () {
    [$employeeUser, $employee, $supervisorUser, $date] = overtimeStaff(90);

    $overtime = requestOvertime($employeeUser, $date); // 17:00–18:30 = 90 menit

    $this->actingAs($supervisorUser)
        ->patch("/my-overtime/{$overtime->id}/approve")
        ->assertRedirect('/my-overtime');

    $overtime->refresh();

    expect($overtime->status)->toBe('approved')
        ->and($overtime->approved_minutes)->toBe(90)
        ->and($overtime->computed_minutes)->toBe(90)
        ->and($overtime->employee_id)->toBe($employee->id);

    $this->actingAs(overtimeHr())->get('/attendance/overtime/recap?month='.now()->format('Y-m'))
        ->assertOk()
        ->assertSee('Budi');
});

test('the supervisor can approve a reduced overtime amount', function () {
    [$employeeUser, , $supervisorUser, $date] = overtimeStaff(120);

    $overtime = requestOvertime($employeeUser, $date, '19:00'); // 120 menit diajukan

    $this->actingAs($supervisorUser)
        ->patch("/my-overtime/{$overtime->id}/approve", ['approved_minutes' => 60])
        ->assertRedirect('/my-overtime');

    expect($overtime->fresh()->approved_minutes)->toBe(60);
});

test('the supervisor rejects overtime', function () {
    [$employeeUser, , $supervisorUser, $date] = overtimeStaff(90);

    $overtime = requestOvertime($employeeUser, $date);

    $this->actingAs($supervisorUser)
        ->patch("/my-overtime/{$overtime->id}/reject", ['notes' => 'Tidak ada perintah lembur.'])
        ->assertRedirect('/my-overtime');

    $overtime->refresh();

    expect($overtime->status)->toBe('rejected')
        ->and($overtime->approved_minutes)->toBe(0)
        ->and($overtime->notes)->toBe('Tidak ada perintah lembur.');
});

test('only the supervisor named on the request can decide it', function () {
    [$employeeUser, , , $date] = overtimeStaff(90);
    $overtime = requestOvertime($employeeUser, $date);

    // The requester is not their own supervisor.
    $this->actingAs($employeeUser)
        ->patch("/my-overtime/{$overtime->id}/approve")
        ->assertForbidden();

    expect($overtime->fresh()->status)->toBe('pending');
});

test('the overtime approval and recap pages render', function () {
    $hr = overtimeHr();
    overtimeStaff(90);

    $this->actingAs($hr)->get('/attendance/overtime')->assertOk()->assertSee('Persetujuan Lembur');
    $this->actingAs($hr)->get('/attendance/overtime/recap')->assertOk()->assertSee('Rekap Lembur');
});

test('a long but real shift like 08:00-23:00 can be filed', function () {
    [$employeeUser, , , $date] = overtimeStaff(90);

    $overtime = requestOvertime($employeeUser, $date, '23:00', '08:00');

    expect($overtime->requested_minutes)->toBe(900);
});

test('an implausible duration is still refused', function () {
    [$employeeUser, , , $date] = overtimeStaff(90);

    // 08:00 di kolom selesai dengan 09:00 di kolom mulai: pola jam kebalik yang
    // dihitung sebagai 23 jam lewat tengah malam.
    $this->actingAs($employeeUser)->post('/my-overtime', [
        'work_date' => $date,
        'start_time' => '09:00',
        'end_time' => '08:00',
        'reason' => 'Salah ketik.',
    ])->assertSessionHasErrors('end_time');

    expect(OvertimeApproval::query()->count())->toBe(0);
});

test('approving a long shift in full does not silently trim it', function () {
    [$employeeUser, , $supervisorUser, $date] = overtimeStaff(900);

    $overtime = requestOvertime($employeeUser, $date, '23:00', '08:00');

    $this->actingAs($supervisorUser)
        ->patch("/my-overtime/{$overtime->id}/approve", ['approved_minutes' => 900])
        ->assertRedirect('/my-overtime');

    expect($overtime->fresh()->approved_minutes)->toBe(900);
});

test('a supervisor cannot approve more minutes than were requested', function () {
    [$employeeUser, , $supervisorUser, $date] = overtimeStaff(90);

    $overtime = requestOvertime($employeeUser, $date); // 90 menit diajukan

    $this->actingAs($supervisorUser)
        ->patch("/my-overtime/{$overtime->id}/approve", ['approved_minutes' => 600]);

    expect($overtime->fresh()->approved_minutes)->toBe(90);
});

test('the supervisor sees their own decision history', function () {
    [$employeeUser, , $supervisorUser, $date] = overtimeStaff(90);

    $overtime = requestOvertime($employeeUser, $date);
    $this->actingAs($supervisorUser)->patch("/my-overtime/{$overtime->id}/approve");

    $this->actingAs($supervisorUser)->get('/my-overtime')
        ->assertOk()
        ->assertSee('Riwayat Keputusan Anda')
        ->assertSee('Budi')
        ->assertSee('Batalkan Persetujuan');
});

test('the supervisor can revoke an approval made today', function () {
    [$employeeUser, , $supervisorUser, $date] = overtimeStaff(90);

    $overtime = requestOvertime($employeeUser, $date);
    $this->actingAs($supervisorUser)->patch("/my-overtime/{$overtime->id}/approve");

    $this->actingAs($supervisorUser)
        ->patch("/my-overtime/{$overtime->id}/revoke")
        ->assertRedirect('/my-overtime');

    $overtime->refresh();

    expect($overtime->status)->toBe('pending')
        ->and($overtime->approved_minutes)->toBe(0)
        ->and($overtime->decided_at)->toBeNull()
        ->and($overtime->reviewed_by)->toBeNull();
});

test('an approval from a previous day can no longer be revoked', function () {
    [$employeeUser, , $supervisorUser, $date] = overtimeStaff(90);

    $overtime = requestOvertime($employeeUser, $date);
    $this->actingAs($supervisorUser)->patch("/my-overtime/{$overtime->id}/approve");

    $overtime->forceFill(['decided_at' => now()->subDay()])->save();

    $this->actingAs($supervisorUser)->patch("/my-overtime/{$overtime->id}/revoke");

    expect($overtime->fresh()->status)->toBe('approved');

    $this->actingAs($supervisorUser)->get('/my-overtime')
        ->assertOk()
        ->assertDontSee('Batalkan Persetujuan');
});

test('only the deciding supervisor can revoke an approval', function () {
    [$employeeUser, , $supervisorUser, $date] = overtimeStaff(90);

    $overtime = requestOvertime($employeeUser, $date);
    $this->actingAs($supervisorUser)->patch("/my-overtime/{$overtime->id}/approve");

    $this->actingAs($employeeUser)
        ->patch("/my-overtime/{$overtime->id}/revoke")
        ->assertForbidden();

    expect($overtime->fresh()->status)->toBe('approved');
});

test('a pending request has no approval to revoke', function () {
    [$employeeUser, , $supervisorUser, $date] = overtimeStaff(90);

    $overtime = requestOvertime($employeeUser, $date);

    $this->actingAs($supervisorUser)
        ->patch("/my-overtime/{$overtime->id}/revoke")
        ->assertForbidden();

    expect($overtime->fresh()->status)->toBe('pending');
});

test('an employee can file again for a date whose earlier request was rejected', function () {
    [$employeeUser, , $supervisorUser, $date] = overtimeStaff(90);

    $overtime = requestOvertime($employeeUser, $date);
    $this->actingAs($supervisorUser)->patch("/my-overtime/{$overtime->id}/reject", ['notes' => 'Kurang rinci.']);

    $this->actingAs($employeeUser)->post('/my-overtime', [
        'work_date' => $date,
        'start_time' => '17:00',
        'end_time' => '19:00',
        'reason' => 'Kejar target produksi — rincian lengkap.',
    ])->assertRedirect('/my-overtime');

    expect(OvertimeApproval::query()->count())->toBe(1);

    $overtime->refresh();

    expect($overtime->status)->toBe('pending')
        ->and($overtime->requested_minutes)->toBe(120)
        ->and($overtime->reason)->toBe('Kejar target produksi — rincian lengkap.')
        ->and($overtime->notes)->toBeNull()
        ->and($overtime->decided_at)->toBeNull()
        ->and($overtime->reviewed_by)->toBeNull()
        ->and($overtime->approved_minutes)->toBe(0);
});

/** HR membuat lembur atas nama karyawan dari halaman Pemantauan Lembur. */
function fileOvertimeAsHr(User $hr, Employee $employee, string $date, string $mode): TestResponse
{
    return test()->actingAs($hr)->post('/attendance/overtime', [
        'employee_id' => $employee->id,
        'work_date' => $date,
        'start_time' => '17:00',
        'end_time' => '19:00',
        'reason' => 'Perintah lembur stok opname.',
        'mode' => $mode,
    ]);
}

test('HR can open the create overtime form and see the employee', function () {
    overtimeStaff(90);

    $this->actingAs(overtimeHr())->get('/attendance/overtime/create')
        ->assertOk()
        ->assertSee('Budi')
        ->assertSee('atasan: Sari Atasan');

    $this->actingAs(overtimeHr())->get('/attendance/overtime')->assertSee('Buat Lembur');
});

test('HR can file overtime for an employee and approve it right away', function () {
    [$employeeUser, $employee, , $date] = overtimeStaff(90);
    $hr = overtimeHr();

    fileOvertimeAsHr($hr, $employee, $date, 'approve')->assertRedirect();

    $overtime = OvertimeApproval::query()->where('employee_id', $employee->id)->firstOrFail();

    expect($overtime->status)->toBe('approved')
        ->and($overtime->approved_minutes)->toBe(120)
        ->and($overtime->reviewed_by)->toBe($hr->id)
        ->and($overtime->filed_by)->toBe($hr->id)
        ->and($overtime->decided_at)->not->toBeNull();

    expect($employeeUser->notifications()->latest()->first()->data['message'])->toContain('disetujui oleh HR');

    $this->actingAs($hr)->get('/attendance/overtime/recap?month='.now()->format('Y-m'))->assertSee('Budi');
});

test('HR can file overtime for an employee and send it to the supervisor', function () {
    [$employeeUser, $employee, $supervisorUser, $date] = overtimeStaff(90);
    $hr = overtimeHr();

    fileOvertimeAsHr($hr, $employee, $date, 'supervisor')->assertRedirect();

    $overtime = OvertimeApproval::query()->where('employee_id', $employee->id)->firstOrFail();

    expect($overtime->status)->toBe('pending')
        ->and($overtime->supervisor_id)->toBe($employee->manager_id)
        ->and($overtime->filed_by)->toBe($hr->id)
        ->and($overtime->reviewed_by)->toBeNull();

    expect($supervisorUser->notifications()->latest()->first()->data['message'])->toContain('HR mengajukan lembur atas nama Budi');
    expect($employeeUser->notifications()->latest()->first()->data['title'])->toBe('Lembur dibuat untuk Anda');

    // Atasan memutuskannya seperti pengajuan biasa.
    $this->actingAs($supervisorUser)->patch("/my-overtime/{$overtime->id}/approve")->assertRedirect('/my-overtime');
    expect($overtime->fresh()->status)->toBe('approved');
});

test('an employee cannot cancel overtime that HR filed for them', function () {
    [$employeeUser, $employee, , $date] = overtimeStaff(90);

    fileOvertimeAsHr(overtimeHr(), $employee, $date, 'supervisor')->assertRedirect();
    $overtime = OvertimeApproval::query()->where('employee_id', $employee->id)->firstOrFail();

    $this->actingAs($employeeUser)->get('/my-overtime')->assertSee('Dibuat HR');
    $this->actingAs($employeeUser)->delete("/my-overtime/{$overtime->id}")->assertForbidden();
    expect($overtime->fresh())->not->toBeNull();
});

test('sending to the supervisor needs the employee to have one', function () {
    [, $employee, , $date] = overtimeStaff(90);
    $employee->update(['manager_id' => null]);

    fileOvertimeAsHr(overtimeHr(), $employee, $date, 'supervisor')->assertSessionHasErrors('mode');
    expect(OvertimeApproval::query()->count())->toBe(0);

    // Langsung disetujui tetap bisa walau belum ada atasan.
    fileOvertimeAsHr(overtimeHr(), $employee, $date, 'approve')->assertSessionHasNoErrors();
    expect(OvertimeApproval::query()->first()->status)->toBe('approved');
});

test('HR cannot directly approve their own overtime', function () {
    [, $employee, , $date] = overtimeStaff(90);
    $hr = overtimeHr();
    $employee->update(['user_id' => $hr->id]);

    fileOvertimeAsHr($hr, $employee, $date, 'approve')->assertSessionHasErrors('mode');
    expect(OvertimeApproval::query()->count())->toBe(0);
});

test('HR cannot file a second overtime for the same date', function () {
    [$employeeUser, $employee, , $date] = overtimeStaff(90);
    requestOvertime($employeeUser, $date);

    fileOvertimeAsHr(overtimeHr(), $employee, $date, 'approve')->assertSessionHasErrors('work_date');
});

test('HR cannot file overtime for an employee outside their data scope', function () {
    [, $employee, , $date] = overtimeStaff(90);
    $hr = overtimeHr();
    // Dipersempit ke bawahan sendiri (tanpa pengecualian Kontrol Akses): Budi bukan bawahannya.
    $hr->forceFill(['bypass_team_scope' => false])->save();

    fileOvertimeAsHr($hr, $employee, $date, 'approve')->assertForbidden();
    $this->actingAs($hr)->get('/attendance/overtime/create')->assertDontSee('Budi');
});

test('a user without overtime update permission cannot file overtime for others', function () {
    [$employeeUser, $employee, , $date] = overtimeStaff(90);

    fileOvertimeAsHr($employeeUser, $employee, $date, 'approve')->assertForbidden();
    $this->actingAs($employeeUser)->get('/attendance/overtime/create')->assertForbidden();
});
