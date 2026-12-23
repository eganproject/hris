<?php

use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\Shift;
use App\Models\ShiftSwapRequest;
use App\Models\User;
use App\Services\ScheduleAttendanceSynchronizer;
use App\Services\ScheduleGenerator;
use App\Services\ShiftSwapService;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

// Bukti gambar kini wajib pada setiap pengajuan, jadi tiap pengiriman di berkas ini
// membawa satu — dan disknya dipalsukan agar tes tidak menulis berkas sungguhan.
beforeEach(fn () => Storage::fake(ShiftSwapRequest::ATTACHMENT_DISK));

function swapProof(): UploadedFile
{
    return UploadedFile::fake()->image('bukti-kesepakatan.jpg', 800, 600);
}

/**
 * @return array{0: User, 1: Employee}
 */
function swapEmployee(string $name): array
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('my-schedule.view', 'web');
    $user = User::factory()->create();
    $user->givePermissionTo('my-schedule.view');
    // Absensi Harian & Jadwal Kerja dipersempit ke bawahan; pengguna ini
    // mewakili HR/administrator yang dikecualikan lewat Kontrol Akses.
    $user->forceFill(['bypass_team_scope' => true])->save();
    $employee = Employee::query()->create(['user_id' => $user->id, 'full_name' => $name, 'employment_status' => 'active']);

    return [$user, $employee];
}

function swapHr(): User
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

function scheduleRow(Employee $employee, string $date, ?Shift $shift): void
{
    EmployeeSchedule::query()->create([
        'employee_id' => $employee->id, 'work_date' => $date,
        'shift_id' => $shift?->id, 'is_day_off' => $shift === null, 'source' => 'generated',
    ]);
}

test('an employee submits a shift swap and it awaits the partner', function () {
    $pagi = Shift::query()->create(['code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
    $siang = Shift::query()->create(['code' => 'SG', 'name' => 'Siang', 'start_time' => '15:00', 'end_time' => '23:00', 'is_active' => true]);
    [$user, $me] = swapEmployee('Andi');
    [, $partner] = swapEmployee('Budi');
    $date = now()->addDays(3)->toDateString();
    scheduleRow($me, $date, $pagi);
    scheduleRow($partner, $date, $siang);

    $this->actingAs($user)->post('/my-schedule/swaps', [
        'type' => 'swap',
        'partner_id' => $partner->id,
        'requester_date' => $date,
        'partner_date' => $date,
        'reason' => 'Ada urusan',
        'attachment' => swapProof(),
    ])->assertRedirect(route('my-schedule.index'));

    expect(ShiftSwapRequest::query()->where('requester_id', $me->id)->where('status', 'pending_partner')->count())->toBe(1);
});

test('the colleague list and the swap are limited to the same location and division', function () {
    $sby = Branch::query()->create(['code' => 'SBY', 'name' => 'Surabaya', 'is_active' => true]);
    $ops = Department::query()->create(['code' => 'OPS', 'name' => 'Operasional', 'is_active' => true]);
    $acc = Department::query()->create(['code' => 'ACC', 'name' => 'Accounting', 'is_active' => true]);

    $pagi = Shift::query()->create(['code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
    $siang = Shift::query()->create(['code' => 'SG', 'name' => 'Siang', 'start_time' => '15:00', 'end_time' => '23:00', 'is_active' => true]);

    [$user, $me] = swapEmployee('Andi Ops');
    $me->update(['branch_id' => $sby->id, 'department_id' => $ops->id]);
    [, $sameTeam] = swapEmployee('Bima Ops');
    $sameTeam->update(['branch_id' => $sby->id, 'department_id' => $ops->id]);
    // Lokasi sama, divisi beda — tidak boleh muncul.
    [, $otherDept] = swapEmployee('Cici Accounting');
    $otherDept->update(['branch_id' => $sby->id, 'department_id' => $acc->id]);

    $this->actingAs($user)->get('/my-schedule')
        ->assertOk()
        ->assertSee('Bima Ops')
        ->assertDontSee('Cici Accounting');

    $date = now()->addDays(3)->toDateString();
    scheduleRow($me, $date, $pagi);
    scheduleRow($otherDept, $date, $siang);

    // Menembus lewat request langsung ke rekan beda divisi tetap ditolak.
    $this->actingAs($user)
        ->from(route('my-schedule.index'))
        ->post('/my-schedule/swaps', [
            'type' => 'swap', 'partner_id' => $otherDept->id,
            'requester_date' => $date, 'partner_date' => $date,
            'attachment' => swapProof(),
        ])
        ->assertSessionHasErrors('partner_id');

    expect(ShiftSwapRequest::query()->count())->toBe(0);
});

test('a swap on a day with no shift is rejected at submission', function () {
    [$user, $me] = swapEmployee('Andi');
    [, $partner] = swapEmployee('Budi');
    $date = now()->addDays(3)->toDateString();
    // requester has NO schedule that day.

    $this->actingAs($user)
        ->from(route('my-schedule.index'))
        ->post('/my-schedule/swaps', ['type' => 'cover', 'partner_id' => $partner->id, 'requester_date' => $date, 'attachment' => swapProof()])
        ->assertSessionHasErrors('partner_id');

    expect(ShiftSwapRequest::query()->count())->toBe(0);
});

test('the partner accepts and it advances to HR; others cannot respond', function () {
    $pagi = Shift::query()->create(['code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
    [, $me] = swapEmployee('Andi');
    [$partnerUser, $partner] = swapEmployee('Budi');
    [$otherUser] = swapEmployee('Cici');
    $date = now()->addDays(3)->toDateString();
    scheduleRow($me, $date, $pagi);

    $swap = ShiftSwapRequest::query()->create(['requester_id' => $me->id, 'requester_date' => $date, 'partner_id' => $partner->id, 'partner_date' => null, 'type' => 'cover', 'status' => 'pending_partner']);

    $this->actingAs($otherUser)->patch(route('my-schedule.swaps.respond', $swap), ['decision' => 'accept'])->assertForbidden();

    $this->actingAs($partnerUser)->patch(route('my-schedule.swaps.respond', $swap), ['decision' => 'accept'])->assertRedirect();
    expect($swap->fresh()->status)->toBe('pending_hr');
});

test('HR approves a same-day swap and the two schedules are exchanged', function () {
    $pagi = Shift::query()->create(['code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
    $siang = Shift::query()->create(['code' => 'SG', 'name' => 'Siang', 'start_time' => '15:00', 'end_time' => '23:00', 'is_active' => true]);
    [, $me] = swapEmployee('Andi');
    [, $partner] = swapEmployee('Budi');
    $hr = swapHr();
    $date = now()->addDays(3)->toDateString();
    scheduleRow($me, $date, $pagi);
    scheduleRow($partner, $date, $siang);

    $swap = ShiftSwapRequest::query()->create(['requester_id' => $me->id, 'requester_date' => $date, 'partner_id' => $partner->id, 'partner_date' => $date, 'type' => 'swap', 'status' => 'pending_hr']);

    $this->actingAs($hr)->patch(route('attendance.swaps.approve', $swap))->assertRedirect();

    expect($swap->fresh()->status)->toBe('approved')
        ->and(EmployeeSchedule::query()->where('employee_id', $me->id)->where('work_date', $date)->value('shift_id'))->toBe($siang->id)
        ->and(EmployeeSchedule::query()->where('employee_id', $partner->id)->where('work_date', $date)->value('shift_id'))->toBe($pagi->id)
        ->and(EmployeeSchedule::query()->where('employee_id', $me->id)->where('work_date', $date)->first()->source->value)->toBe('manual');
});

test('HR approves a cover and the partner takes the shift while requester is off', function () {
    $pagi = Shift::query()->create(['code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
    [, $me] = swapEmployee('Andi');
    [, $partner] = swapEmployee('Budi');
    $hr = swapHr();
    $date = now()->addDays(3)->toDateString();
    scheduleRow($me, $date, $pagi);
    // partner is free that day.

    $swap = ShiftSwapRequest::query()->create(['requester_id' => $me->id, 'requester_date' => $date, 'partner_id' => $partner->id, 'partner_date' => null, 'type' => 'cover', 'status' => 'pending_hr']);

    $this->actingAs($hr)->patch(route('attendance.swaps.approve', $swap))->assertRedirect();

    expect(EmployeeSchedule::query()->where('employee_id', $partner->id)->where('work_date', $date)->value('shift_id'))->toBe($pagi->id)
        ->and((bool) EmployeeSchedule::query()->where('employee_id', $me->id)->where('work_date', $date)->value('is_day_off'))->toBeTrue();
});

test('a cross-date swap that would double-book is rejected', function () {
    $pagi = Shift::query()->create(['code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
    [$user, $me] = swapEmployee('Andi');
    [, $partner] = swapEmployee('Budi');
    $d1 = now()->addDays(3)->toDateString();
    $d2 = now()->addDays(4)->toDateString();
    scheduleRow($me, $d1, $pagi);
    scheduleRow($me, $d2, $pagi);       // requester already works d2 → double-book
    scheduleRow($partner, $d2, $pagi);

    $this->actingAs($user)
        ->from(route('my-schedule.index'))
        ->post('/my-schedule/swaps', ['type' => 'swap', 'partner_id' => $partner->id, 'requester_date' => $d1, 'partner_date' => $d2, 'attachment' => swapProof()])
        ->assertSessionHasErrors('partner_id');
});

test('the self-service and review pages render', function () {
    [$user] = swapEmployee('Andi');
    $this->actingAs($user)->get('/my-schedule')->assertOk();

    $hr = swapHr();
    $this->actingAs($hr)->get('/attendance/swaps')->assertOk();
});

/**
 * Menyetujui satu tukar jadwal lintas tanggal menulis empat override berurutan lalu
 * menyimpan statusnya. Kalau penulisan gagal di tengah, TIDAK BOLEH ada yang tersisa:
 * roster setengah tertukar dengan permintaan yang masih "menunggu HR" berarti HR akan
 * menekan Setujui lagi dan menerapkannya untuk kedua kalinya.
 */
test('a failure midway through applying a swap leaves nothing behind', function () {
    $pagi = Shift::query()->create(['code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
    $siang = Shift::query()->create(['code' => 'SG', 'name' => 'Siang', 'start_time' => '15:00', 'end_time' => '23:00', 'is_active' => true]);
    [, $me] = swapEmployee('Andi');
    [, $partner] = swapEmployee('Budi');
    $hr = swapHr();

    $d1 = now()->addDays(3)->toDateString();
    $d2 = now()->addDays(4)->toDateString();
    scheduleRow($me, $d1, $pagi);
    scheduleRow($me, $d2, null);        // requester libur di tanggal rekan
    scheduleRow($partner, $d1, null);   // rekan libur di tanggal pengaju
    scheduleRow($partner, $d2, $siang);

    $swap = ShiftSwapRequest::query()->create([
        'requester_id' => $me->id, 'requester_date' => $d1,
        'partner_id' => $partner->id, 'partner_date' => $d2,
        'type' => 'swap', 'status' => 'pending_hr',
    ]);

    // Generator yang jatuh pada penulisan ketiga: dua override pertama sudah masuk,
    // sisanya tidak — persis bentuk kegagalan yang dikhawatirkan.
    $generator = new class(app(ScheduleAttendanceSynchronizer::class)) extends ScheduleGenerator
    {
        public int $calls = 0;

        public function override(Employee $employee, CarbonInterface $date, ?int $shiftId, bool $isDayOff, ?string $note = null, bool $isWfh = false, bool $isCollectiveLeave = false): EmployeeSchedule
        {
            if (++$this->calls === 3) {
                throw new RuntimeException('kegagalan simulasi di tengah penerapan');
            }

            return parent::override($employee, $date, $shiftId, $isDayOff, $note, $isWfh, $isCollectiveLeave);
        }
    };
    app()->instance(ScheduleGenerator::class, $generator);

    $this->actingAs($hr);

    expect(fn () => app(ShiftSwapService::class)->approve($swap))
        ->toThrow(RuntimeException::class);

    expect($generator->calls)->toBe(3);

    // Permintaannya masih menunggu HR, dan KEEMPAT baris jadwal utuh seperti semula.
    expect($swap->fresh()->status)->toBe('pending_hr')
        ->and(EmployeeSchedule::query()->where('employee_id', $me->id)->where('work_date', $d1)->value('shift_id'))->toBe($pagi->id)
        ->and((bool) EmployeeSchedule::query()->where('employee_id', $me->id)->where('work_date', $d2)->value('is_day_off'))->toBeTrue()
        ->and((bool) EmployeeSchedule::query()->where('employee_id', $partner->id)->where('work_date', $d1)->value('is_day_off'))->toBeTrue()
        ->and(EmployeeSchedule::query()->where('employee_id', $partner->id)->where('work_date', $d2)->value('shift_id'))->toBe($siang->id);
});

/*
 * Persetujuan atasan: setelah rekan menerima, atasan langsung pengaju yang memutuskan.
 * HR hanya jalan keluar bila pengaju tanpa atasan (atau atasannya adalah rekannya).
 */

test('the partner accepts and it goes to the requester\'s supervisor, not HR', function () {
    $pagi = Shift::query()->create(['code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
    [$bossUser, $boss] = swapEmployee('Bos');
    [, $me] = swapEmployee('Andi');
    [$partnerUser, $partner] = swapEmployee('Budi');
    $me->update(['manager_id' => $boss->id]);
    $date = now()->addDays(3)->toDateString();
    scheduleRow($me, $date, $pagi);

    $swap = ShiftSwapRequest::query()->create(['requester_id' => $me->id, 'requester_date' => $date, 'partner_id' => $partner->id, 'type' => 'cover', 'status' => 'pending_partner']);

    $this->actingAs($partnerUser)->patch(route('my-schedule.swaps.respond', $swap), ['decision' => 'accept'])
        ->assertSessionHas('status', fn ($m) => str_contains($m, 'atasan'));

    expect($swap->fresh()->status)->toBe(ShiftSwapRequest::STATUS_PENDING_SUPERVISOR)
        ->and($swap->fresh()->supervisor_id)->toBe($boss->id)
        ->and($bossUser->notifications()->count())->toBe(1);

    $this->actingAs($bossUser)->get('/my-schedule')->assertOk()->assertSee('Persetujuan Tim');
});

test('the supervisor approves on the web and both schedules change', function () {
    $pagi = Shift::query()->create(['code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
    $siang = Shift::query()->create(['code' => 'SG', 'name' => 'Siang', 'start_time' => '15:00', 'end_time' => '23:00', 'is_active' => true]);
    [$bossUser, $boss] = swapEmployee('Bos');
    [$otherUser] = swapEmployee('Atasan Lain');
    [$meUser, $me] = swapEmployee('Andi');
    [$partnerUser, $partner] = swapEmployee('Budi');
    $date = now()->addDays(3)->toDateString();
    scheduleRow($me, $date, $pagi);
    scheduleRow($partner, $date, $siang);

    $swap = ShiftSwapRequest::query()->create(['requester_id' => $me->id, 'requester_date' => $date, 'partner_id' => $partner->id, 'partner_date' => $date, 'type' => 'swap', 'status' => 'pending_supervisor', 'supervisor_id' => $boss->id]);

    $this->actingAs($otherUser)->patch(route('my-schedule.swaps.approve', $swap))->assertForbidden();
    $this->actingAs($meUser)->patch(route('my-schedule.swaps.approve', $swap))->assertForbidden();

    $this->actingAs($bossUser)->patch(route('my-schedule.swaps.approve', $swap))->assertRedirect();

    expect($swap->fresh()->status)->toBe('approved')
        ->and($swap->fresh()->reviewed_by)->toBe($bossUser->id)
        ->and(EmployeeSchedule::query()->where('employee_id', $me->id)->where('work_date', $date)->value('shift_id'))->toBe($siang->id)
        ->and(EmployeeSchedule::query()->where('employee_id', $partner->id)->where('work_date', $date)->value('shift_id'))->toBe($pagi->id)
        ->and($meUser->notifications()->latest()->first()->data['message'])->toContain('disetujui oleh atasan')
        ->and($partnerUser->notifications()->count())->toBe(1);
});

test('the supervisor can reject', function () {
    [$bossUser, $boss] = swapEmployee('Bos');
    [$meUser, $me] = swapEmployee('Andi');
    [, $partner] = swapEmployee('Budi');
    $date = now()->addDays(3)->toDateString();

    $swap = ShiftSwapRequest::query()->create(['requester_id' => $me->id, 'requester_date' => $date, 'partner_id' => $partner->id, 'type' => 'cover', 'status' => 'pending_supervisor', 'supervisor_id' => $boss->id]);

    $this->actingAs($bossUser)->patch(route('my-schedule.swaps.reject', $swap), ['decision_notes' => 'Tim kurang orang'])->assertRedirect();

    expect($swap->fresh()->status)->toBe('rejected')
        ->and($meUser->notifications()->first()->data['message'])->toContain('ditolak oleh atasan');
});

test('HR decides only when the requester has no supervisor or the supervisor is the partner', function () {
    [, $boss] = swapEmployee('Bos');
    [, $me] = swapEmployee('Andi');
    $me->update(['manager_id' => $boss->id]);
    $date = now()->addDays(3)->toDateString();

    // Atasannya sendiri yang diajak tukar: tidak boleh memutuskan permintaannya sendiri.
    $swap = ShiftSwapRequest::query()->create(['requester_id' => $me->id, 'requester_date' => $date, 'partner_id' => $boss->id, 'type' => 'cover', 'status' => 'pending_partner']);
    app(ShiftSwapService::class)->partnerRespond($swap->fresh(), true);

    expect($swap->fresh()->status)->toBe(ShiftSwapRequest::STATUS_PENDING_HR)
        ->and($swap->fresh()->supervisor_id)->toBeNull();
});

test('HR can still take over a swap that waits for the supervisor', function () {
    $pagi = Shift::query()->create(['code' => 'PG', 'name' => 'Pagi', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);
    [, $boss] = swapEmployee('Bos');
    [$meUser, $me] = swapEmployee('Andi');
    [, $partner] = swapEmployee('Budi');
    $hr = swapHr();
    $date = now()->addDays(3)->toDateString();
    scheduleRow($me, $date, $pagi);

    $swap = ShiftSwapRequest::query()->create(['requester_id' => $me->id, 'requester_date' => $date, 'partner_id' => $partner->id, 'type' => 'cover', 'status' => 'pending_supervisor', 'supervisor_id' => $boss->id]);

    $this->actingAs($hr)->get('/attendance/swaps')->assertOk()->assertSee('Menunggu Atasan');
    $this->actingAs($hr)->patch(route('attendance.swaps.approve', $swap))->assertRedirect();

    expect($swap->fresh()->status)->toBe('approved')
        ->and($meUser->notifications()->first()->data['message'])->toContain('disetujui oleh HR');
});

test('a pending swap follows the requester to a new supervisor', function () {
    [, $oldBoss] = swapEmployee('Bos Lama');
    [$newBossUser, $newBoss] = swapEmployee('Bos Baru');
    [, $me] = swapEmployee('Andi');
    [, $partner] = swapEmployee('Budi');
    $date = now()->addDays(3)->toDateString();

    $swap = ShiftSwapRequest::query()->create(['requester_id' => $me->id, 'requester_date' => $date, 'partner_id' => $partner->id, 'type' => 'cover', 'status' => 'pending_supervisor', 'supervisor_id' => $oldBoss->id]);

    $me->update(['manager_id' => $newBoss->id]);

    expect($swap->fresh()->supervisor_id)->toBe($newBoss->id)
        ->and($swap->fresh()->status)->toBe(ShiftSwapRequest::STATUS_PENDING_SUPERVISOR)
        ->and($newBossUser->notifications()->count())->toBe(1);

    // Atasan dikosongkan: jatuh ke HR.
    $me->update(['manager_id' => null]);

    expect($swap->fresh()->supervisor_id)->toBeNull()
        ->and($swap->fresh()->status)->toBe(ShiftSwapRequest::STATUS_PENDING_HR);
});

test('the requester can still cancel while it waits for the supervisor', function () {
    [$bossUser, $boss] = swapEmployee('Bos');
    [$meUser, $me] = swapEmployee('Andi');
    [, $partner] = swapEmployee('Budi');
    $date = now()->addDays(3)->toDateString();

    $swap = ShiftSwapRequest::query()->create(['requester_id' => $me->id, 'requester_date' => $date, 'partner_id' => $partner->id, 'type' => 'cover', 'status' => 'pending_supervisor', 'supervisor_id' => $boss->id]);

    $this->actingAs($meUser)->delete(route('my-schedule.swaps.cancel', $swap))->assertRedirect();

    expect($swap->fresh()->status)->toBe('cancelled')
        ->and($bossUser->notifications()->count())->toBe(1);
});
