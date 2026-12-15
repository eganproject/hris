<?php

namespace App\Http\Controllers;

use App\Enums\LeaveRequestStatus;
use App\Models\Attendance;
use App\Models\AttendanceCorrection;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeApproval;
use App\Models\ShiftSwapRequest;
use App\Models\User;
use App\Services\AttendanceRollup;
use App\Services\DefaultOfficeSchedule;
use App\Services\LeaveBalanceService;
use App\Support\DataScope;
use App\Support\LeaveCalendar;
use App\Support\WorkMode;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly LeaveBalanceService $balances,
        private readonly DefaultOfficeSchedule $officeSchedule,
        private readonly AttendanceRollup $rollup,
    ) {}

    public function __invoke(): View
    {
        $user = auth()->user();

        // Hak akses tambahan tidak mengubah seorang karyawan menjadi HR. Dashboard
        // operasional hanya dipakai oleh peran HR dan superadmin yang sebenarnya.
        $employeeDashboard = $user?->employee
            && ! $user->isSuperAdmin()
            && ! $user->hasRole('hr-manager');

        return view('dashboard', [
            'metrics' => $this->metrics($user),
            'todo' => $this->todo($user),
            'birthdays' => $this->birthdays($user),
            'employeeDashboard' => (bool) $employeeDashboard,
            'personal' => $user?->employee
                ? ($employeeDashboard ? $this->employeeDashboardData($user, $user->employee) : $this->personalData($user->employee))
                : null,
        ]);
    }

    /**
     * Karyawan aktif yang berulang tahun pada bulan berjalan, diurutkan dari tanggal
     * paling awal. Tahun lahirnya tidak pernah ikut ke layar — yang dirayakan
     * tanggalnya, bukan usianya.
     *
     * @return Collection<int, Employee>
     */
    private function birthdays(?User $user): Collection
    {
        if (! $user) {
            return collect();
        }

        $scope = DataScope::forEmployees($user);
        $branchId = $user->employee?->branch_id;

        // Karyawan biasa tidak punya cakupan data karyawan sama sekali. Papan ulang
        // tahun tetap berguna untuk mereka, jadi isinya jatuh ke rekan satu lokasi
        // kerja — bukan kosong, dan bukan pula seluruh perusahaan.
        if ($scope->isEmpty()) {
            if (! $branchId) {
                return collect();
            }

            $employees = Employee::query()->where('branch_id', $branchId);
        } else {
            $employees = $scope->employees();
        }

        return $employees
            ->active()
            ->whereNotNull('birth_date')
            ->whereMonth('birth_date', now()->month)
            ->with('jobPosition')
            ->get()
            // Diurutkan di PHP, bukan lewat SQL: ekspresi "ambil tanggalnya saja"
            // berbeda antar driver, sedangkan daftarnya paling panjang sebulan.
            ->sortBy(fn (Employee $employee) => $employee->birth_date->day)
            ->values();
    }

    /**
     * Angka ringkas — selalu dihitung dalam cakupan data si pengguna, supaya cocok
     * dengan isi daftarnya (HR cabang tidak melihat total se-perusahaan).
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function metrics(?User $user): Collection
    {
        if (! $user) {
            return collect();
        }

        $scope = DataScope::forEmployees($user);

        return collect([
            [
                'label' => 'Karyawan Aktif',
                'value' => $scope->employees()->active()->count(),
                'tone' => 'emerald',
                'icon' => 'user-check',
                'permission' => 'employees.view',
                'route' => 'employees.index',
            ],
            [
                'label' => 'Kontrak Habis 30 Hari',
                'value' => EmployeeContract::query()
                    ->expiringWithin(30)
                    ->whereIn('employee_id', $scope->employees()->select('id'))
                    ->count(),
                'tone' => 'rose',
                'icon' => 'calendar-clock',
                'permission' => 'employees.view',
                'route' => 'employees.index',
            ],
        ])->filter(fn (array $metric) => $user->can($metric['permission']))->values();
    }

    /**
     * Antrean kerja HR: hanya yang benar-benar boleh diputuskan pengguna ini (per
     * menu) dan hanya untuk karyawan dalam cakupannya. Baris yang kosong tidak
     * ditampilkan, jadi dashboard hanya memuat hal yang perlu dikerjakan.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function todo(?User $user): Collection
    {
        if (! $user) {
            return collect();
        }

        $scope = DataScope::forAttendance($user);

        // Setiap kartu dihitung dengan cakupan halaman yang DITAUTKANNYA. Cuti & Izin,
        // Koreksi Absensi, dan Absensi Harian dipersempit ke bawahan, jadi angkanya
        // harus memakai cakupan yang sama — kalau tidak, kartunya menjanjikan pekerjaan
        // yang tidak ada begitu halamannya dibuka. Tukar jadwal tetap lokasi/divisi.
        $teamScope = DataScope::forTeam($user);

        $pendingLeave = fn (): int => LeaveRequest::query()
            ->where('status', LeaveRequestStatus::PendingHr->value)
            ->tap(fn ($query) => $teamScope->constrain($query))
            ->count();

        $pendingCorrections = fn (): int => AttendanceCorrection::query()
            ->where('status', AttendanceCorrection::STATUS_PENDING)
            ->tap(fn ($query) => $teamScope->constrain($query))
            ->count();

        $pendingSwaps = fn (): int => ShiftSwapRequest::query()
            ->where('status', ShiftSwapRequest::STATUS_PENDING_HR)
            ->tap(fn ($query) => $scope->constrain($query, 'requester_id'))
            ->tap(fn ($query) => $scope->constrain($query, 'partner_id'))
            ->count();

        // Karyawan aktif yang hari ini belum punya baris absensi sama sekali —
        // biasanya berarti hari itu belum diproses.
        $unprocessedToday = fn (): int => $teamScope->employees()
            ->active()
            ->whereDoesntHave('attendances', fn ($query) => $query->whereDate('work_date', now()->toDateString()))
            ->count();

        return collect([
            [
                'label' => 'Cuti/izin menunggu keputusan HR',
                'permission' => 'leave.update',
                'route' => 'attendance.leave.index',
                'count' => $pendingLeave,
                'tone' => 'amber',
            ],
            [
                'label' => 'Koreksi absensi menunggu keputusan',
                'permission' => 'corrections.update',
                'route' => 'attendance.corrections.index',
                'count' => $pendingCorrections,
                'tone' => 'amber',
            ],
            [
                'label' => 'Tukar jadwal menunggu keputusan HR',
                'permission' => 'swaps.update',
                'route' => 'attendance.swaps.index',
                'count' => $pendingSwaps,
                'tone' => 'amber',
            ],
            [
                'label' => 'Karyawan belum ada absensi hari ini',
                'permission' => 'attendance-daily.view',
                'route' => 'attendance.daily.index',
                'count' => $unprocessedToday,
                'tone' => 'sky',
            ],
        ])
            ->filter(fn (array $item) => $user->can($item['permission']))
            // Hitung hanya untuk baris yang memang boleh dilihat.
            ->map(fn (array $item) => [...$item, 'count' => ($item['count'])()])
            ->filter(fn (array $item) => $item['count'] > 0)
            ->values();
    }

    /**
     * Absensi yang sedang berjalan bagi karyawan ini: jam masuk & jam pulang beserta
     * tanggal kerja yang memilikinya.
     *
     * Tanggal kerjanya diambil lewat AttendanceRollup, bukan now()->toDateString():
     * pada shift lintas tengah malam, absen pukul 22:00 kemarin masih shift yang
     * sama dengan pukul 06:00 hari ini. Memakai tanggal kalender akan melaporkan
     * "belum absen masuk" kepada orang yang justru sedang bekerja.
     *
     * @return array{attendance: ?Attendance, work_date: Carbon}
     */
    private function currentAttendance(Employee $employee): array
    {
        $workDate = $this->rollup->workDateFor($employee, now());

        return [
            'attendance' => $employee->attendances()
                ->whereDate('work_date', $workDate->toDateString())
                ->with('shift')
                ->first(),
            'work_date' => $workDate,
        ];
    }

    /**
     * Self-service snapshot for an employee: leave balances, upcoming schedule, and
     * how many requests are in flight or waiting on them as a supervisor.
     *
     * @return array<string, mixed>
     */
    private function personalData(Employee $employee): array
    {
        $employee->loadMissing(['department', 'jobPosition']);

        return [
            'employee' => $employee,
            'attendance' => $this->currentAttendance($employee),
            'balances' => LeaveType::query()
                ->where('is_active', true)
                ->where('counts_against_balance', true)
                ->orderBy('name')
                ->get()
                ->map(fn (LeaveType $type) => [
                    'name' => $type->name,
                    'remaining' => $this->balances->remaining($employee, $type, now()),
                ]),
            'schedule' => $employee->schedules()
                ->whereBetween('work_date', [now()->toDateString(), now()->addDays(6)->toDateString()])
                ->with('shift')
                ->orderBy('work_date')
                ->get(),
            'myPending' => LeaveRequest::query()->where('employee_id', $employee->id)
                ->whereIn('status', [LeaveRequestStatus::PendingSupervisor->value, LeaveRequestStatus::PendingHr->value])->count()
                + OvertimeApproval::query()->where('employee_id', $employee->id)->where('status', OvertimeApproval::STATUS_PENDING)->count()
                + $employee->swapRequests()->whereIn('status', ShiftSwapRequest::ACTIVE_STATUSES)->count()
                + $employee->attendanceCorrections()->where('status', AttendanceCorrection::STATUS_PENDING)->count(),
            'needApproval' => LeaveRequest::query()->where('supervisor_id', $employee->id)->where('status', LeaveRequestStatus::PendingSupervisor->value)->count()
                + OvertimeApproval::query()->where('supervisor_id', $employee->id)->where('status', OvertimeApproval::STATUS_PENDING)->count()
                + $employee->swapRequestsAsPartner()->where('status', ShiftSwapRequest::STATUS_PENDING_PARTNER)->count()
                + ShiftSwapRequest::query()->where('supervisor_id', $employee->id)->where('status', ShiftSwapRequest::STATUS_PENDING_SUPERVISOR)->count(),
        ];
    }

    /**
     * Dashboard operasional karyawan: apa yang terjadi hari ini, apa yang menunggu,
     * dan jadwal terdekat. Jadwal jam kantor diisi dari sumber yang sama dengan
     * halaman Jadwal Saya agar dashboard tidak mengaku kosong saat roster memang
     * sengaja tidak dimaterialisasi.
     *
     * @return array<string, mixed>
     */
    private function employeeDashboardData(User $user, Employee $employee): array
    {
        $today = now()->startOfDay();
        $until = $today->copy()->addDays(6);
        $days = collect(CarbonPeriod::create($today, $until)->toArray());

        $employee->loadMissing(['branch', 'department', 'jobPosition']);

        $schedules = $this->officeSchedule
            ->fill(
                $employee,
                $employee->schedules()
                    ->whereBetween('work_date', [$today->toDateString(), $until->toDateString()])
                    ->with('shift')
                    ->get(),
                $days,
            )
            ->keyBy(fn ($schedule) => $schedule->work_date->toDateString());

        $holidays = Holiday::query()
            ->whereBetween('date', [$today->toDateString(), $until->toDateString()])
            ->where(fn ($query) => $query->where('is_national', true)->orWhere('branch_id', $employee->branch_id))
            ->get()
            ->keyBy(fn (Holiday $holiday) => $holiday->date->toDateString());

        $calendar = LeaveCalendar::for($employee, $today, $until);
        $scheduleRows = $days->map(function ($day) use ($schedules, $holidays, $calendar) {
            $key = $day->toDateString();
            $schedule = $schedules->get($key);
            $leave = $calendar->approvedOn($key);

            return [
                'date' => $day,
                'schedule' => $schedule,
                'holiday' => $holidays->get($key),
                'leave' => $leave,
                'pending' => $calendar->pendingOn($key),
                'mode' => WorkMode::for($schedule, $leave),
            ];
        });

        $todayRow = $scheduleRows->first();
        $attendance = $this->currentAttendance($employee);

        $requests = collect([
            [
                'label' => 'Cuti / izin',
                'route' => 'my-leave.index',
                'permission' => 'my-leave.view',
                'count' => fn () => $employee->leaveRequests()->whereIn('status', [LeaveRequestStatus::PendingSupervisor->value, LeaveRequestStatus::PendingHr->value])->count(),
            ],
            [
                'label' => 'Lembur',
                'route' => 'my-overtime.index',
                'permission' => 'my-overtime.view',
                'count' => fn () => OvertimeApproval::query()->where('employee_id', $employee->id)->where('status', OvertimeApproval::STATUS_PENDING)->count(),
            ],
            [
                'label' => 'Tukar jadwal',
                'route' => 'my-schedule.index',
                'permission' => 'my-schedule.view',
                'count' => fn () => $employee->swapRequests()->whereIn('status', ShiftSwapRequest::ACTIVE_STATUSES)->count(),
            ],
            [
                'label' => 'Koreksi absensi',
                'route' => 'my-attendance.index',
                'permission' => 'my-attendance.view',
                'count' => fn () => $employee->attendanceCorrections()->where('status', AttendanceCorrection::STATUS_PENDING)->count(),
            ],
        ])->filter(fn (array $item) => $user->can($item['permission']))
            ->map(fn (array $item) => [...$item, 'count' => ($item['count'])()])
            ->filter(fn (array $item) => $item['count'] > 0)
            ->values();

        $approvals = collect([
            [
                'label' => 'Cuti bawahan menunggu keputusan',
                'route' => 'my-leave.index',
                'permission' => 'my-leave.view',
                'count' => fn () => LeaveRequest::query()->where('supervisor_id', $employee->id)->where('status', LeaveRequestStatus::PendingSupervisor->value)->count(),
            ],
            [
                'label' => 'Lembur bawahan menunggu keputusan',
                'route' => 'my-overtime.index',
                'permission' => 'my-overtime.view',
                'count' => fn () => OvertimeApproval::query()->where('supervisor_id', $employee->id)->where('status', OvertimeApproval::STATUS_PENDING)->count(),
            ],
            [
                'label' => 'Permintaan tukar jadwal perlu respons',
                'route' => 'my-schedule.index',
                'permission' => 'my-schedule.view',
                'count' => fn () => $employee->swapRequestsAsPartner()->where('status', ShiftSwapRequest::STATUS_PENDING_PARTNER)->count(),
            ],
        ])->filter(fn (array $item) => $user->can($item['permission']))
            ->map(fn (array $item) => [...$item, 'count' => ($item['count'])()])
            ->filter(fn (array $item) => $item['count'] > 0)
            ->values();

        $balances = LeaveType::query()
            ->where('is_active', true)
            ->where('counts_against_balance', true)
            ->orderBy('name')
            ->get()
            ->map(fn (LeaveType $type) => [
                'name' => $type->name,
                'remaining' => $this->balances->remaining($employee, $type, now()),
            ]);

        return [
            'employee' => $employee,
            'today' => [...$todayRow, 'attendance' => $attendance['attendance']],
            'attendance' => $attendance,
            'schedule' => $scheduleRows,
            'nextWorkday' => $scheduleRows->skip(1)->first(fn (array $row) => ! $row['holiday'] && $row['mode']->isWorking),
            'balances' => $balances,
            'requests' => $requests,
            'approvals' => $approvals,
            'pendingTotal' => $requests->sum('count'),
            'approvalTotal' => $approvals->sum('count'),
        ];
    }
}
