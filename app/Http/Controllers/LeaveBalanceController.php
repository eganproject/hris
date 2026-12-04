<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Services\LeaveBalanceService;
use App\Support\ActivityLogger;
use App\Support\DataScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Per-employee leave quota. An explicit LeaveBalance row is stored only when the
 * quota differs from the leave type's default_quota_days; otherwise the employee
 * simply inherits the default (so changing a default propagates automatically).
 *
 * Selama aturan per kontrak belum aktif, kuota diatur per tahun kalender. Setelah
 * aktif, halaman ini mengatur kuota PERIODE BERJALAN tiap karyawan.
 */
class LeaveBalanceController extends Controller
{
    public function __construct(private readonly LeaveBalanceService $balances) {}

    public function index(Request $request): View
    {
        $year = $this->resolveYear($request->input('year'));
        $branchId = $request->integer('branch_id') ?: null;
        $departmentId = $request->integer('department_id') ?: null;
        $perPage = min(max((int) $request->input('per_page', 50), 25), 200);
        $contractMode = $this->balances->contractModeActive();
        $at = $contractMode ? now() : $year;

        $types = $this->quotaTypes(activeOnly: true);

        $scope = DataScope::forAttendance($request->user());

        $employees = $scope->employees()
            ->active()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->with(['branch', 'department'])
            ->orderBy('full_name')
            ->paginate($perPage)
            ->withQueryString();

        // employee_id => [periode, type_id => [nilai, khusus?]]
        $cells = [];

        foreach ($employees as $employee) {
            $period = $this->balances->period($employee, $at);
            $cells[$employee->id]['period'] = $period;

            foreach ($types as $type) {
                $override = $this->balances->override($employee, $type, $period);
                $cells[$employee->id][$type->id] = [
                    'value' => $override?->quota_days ?? ($type->default_quota_days ?? 0),
                    'custom' => $override !== null,
                ];
            }
        }

        return view('attendance.leave-balances.index', [
            'types' => $types,
            'employees' => $employees,
            'perPage' => $perPage,
            'cells' => $cells,
            'year' => $year,
            'contractMode' => $contractMode,
            'contractSince' => $this->balances->contractModeSince(),
            'branches' => $scope->branches(),
            'departments' => $scope->departments(),
            'branchId' => $branchId,
            'departmentId' => $departmentId,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $year = $this->resolveYear($request->input('year'));
        $at = $this->balances->contractModeActive() ? now() : $year;

        // Quotas may only be set for employees inside the user's scope.
        $scope = DataScope::forAttendance($request->user());
        $allowed = $scope->employees()->pluck('id')->all();

        $types = $this->quotaTypes(activeOnly: false)->keyBy('id');

        /** @var array<int, array<int, mixed>> $quota */
        $quota = $request->input('quota', []);

        foreach ($quota as $employeeId => $perType) {
            if (! in_array((int) $employeeId, $allowed, true)) {
                continue;
            }

            $employee = Employee::query()->find((int) $employeeId);

            if (! $employee) {
                continue;
            }

            foreach ((array) $perType as $typeId => $value) {
                $type = $types->get((int) $typeId);

                if (! $type) {
                    continue;
                }

                $default = (int) ($type->default_quota_days ?? 0);
                $entered = $value === '' || $value === null ? $default : (int) $value;

                $this->balances->setQuota($employee, $type, $at, max(0, min(365, $entered)));
            }
        }

        return redirect()
            ->route('attendance.leave-balances.index', $request->only('year', 'branch_id', 'department_id'))
            ->with('status', 'Kuota cuti berhasil disimpan.');
    }

    /**
     * Pratinjau aturan "reset per kontrak": untuk tiap karyawan, sisa cuti sekarang
     * dibandingkan dengan sisa bila aturan diaktifkan hari ini, plus kapan saldonya
     * akan kembali penuh. Tidak mengubah apa pun.
     */
    public function period(Request $request): View
    {
        $branchId = $request->integer('branch_id') ?: null;
        $departmentId = $request->integer('department_id') ?: null;
        $onlyIssues = $request->boolean('issues');
        $today = now()->startOfDay();
        $since = $this->balances->contractModeSince();

        $current = $this->balances;
        $proposed = $since ? $this->balances : $this->balances->simulate($today);

        $types = $this->quotaTypes(activeOnly: true);
        $scope = DataScope::forAttendance($request->user());

        $employees = $scope->employees()
            ->active()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->with(['department'])
            ->orderBy('full_name')
            ->get();

        $rows = $employees->map(function (Employee $employee) use ($types, $current, $proposed, $since, $today) {
            $contract = $proposed->contractOn($employee, $today);
            $period = $proposed->period($employee, $today);
            $cells = [];
            $changed = false;

            foreach ($types as $type) {
                $now = $since
                    ? $current->simulate(null)->remaining($employee, $type, $today)
                    : $current->remaining($employee, $type, $today);
                $after = $proposed->remaining($employee, $type, $today);
                $changed = $changed || $now !== $after;
                $cells[$type->id] = ['now' => $now, 'after' => $after];
            }

            return [
                'employee' => $employee,
                'contract' => $contract,
                'period' => $period,
                'cells' => $cells,
                'changed' => $changed,
                'noContract' => $contract === null,
            ];
        });

        $summary = [
            'total' => $rows->count(),
            'changed' => $rows->where('changed', true)->count(),
            'noContract' => $rows->where('noContract', true)->count(),
        ];

        if ($onlyIssues) {
            $rows = $rows->filter(fn (array $row) => $row['changed'] || $row['noContract'])->values();
        }

        return view('attendance.leave-balances.period', [
            'types' => $types,
            'rows' => $rows,
            'summary' => $summary,
            'since' => $since,
            'onlyIssues' => $onlyIssues,
            'branches' => $scope->branches(),
            'departments' => $scope->departments(),
            'branchId' => $branchId,
            'departmentId' => $departmentId,
        ]);
    }

    public function activate(Request $request): RedirectResponse
    {
        abort_if($this->balances->contractModeActive(), 409, 'Aturan per kontrak sudah aktif.');

        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Centang konfirmasi dulu sebelum mengaktifkan.']);

        $since = now()->toDateString();
        Setting::set(LeaveBalanceService::SETTING_CONTRACT_SINCE, $since);

        ActivityLogger::log('settings', 'updated', "Mengaktifkan reset saldo cuti per kontrak mulai {$since}.", null, ['since' => $since]);

        return redirect()
            ->route('attendance.leave-balances.period')
            ->with('status', 'Reset saldo cuti per kontrak sudah aktif. Angka sisa cuti hari ini tidak berubah.');
    }

    public function deactivate(Request $request): RedirectResponse
    {
        $since = $this->balances->contractModeSince();
        abort_unless($since, 409, 'Aturan per kontrak belum aktif.');

        Setting::set(LeaveBalanceService::SETTING_CONTRACT_SINCE, '');

        ActivityLogger::log('settings', 'updated', 'Mengembalikan saldo cuti ke aturan per tahun kalender.', null, ['since' => $since->toDateString()]);

        return redirect()
            ->route('attendance.leave-balances.period')
            ->with('status', 'Saldo cuti kembali dihitung per tahun kalender.');
    }

    private function quotaTypes(bool $activeOnly)
    {
        return LeaveType::query()
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->where('counts_against_balance', true)
            ->orderBy('name')
            ->get();
    }

    private function resolveYear(?string $value): int
    {
        $year = (int) $value;

        return $year >= 2000 && $year <= 2100 ? $year : (int) now()->year;
    }
}
