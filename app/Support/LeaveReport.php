<?php

namespace App\Support;

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\LeaveBalanceService;
use Illuminate\Support\Collection;

/**
 * Per-employee yearly leave recap: approved days taken per leave type, plus the
 * remaining quota for types that count against a balance. Columns are the active
 * leave types (dynamic). Built in a couple of queries so it scales past a per-cell
 * lookup, and shared by the report screen and its Excel export.
 */
class LeaveReport
{
    public function __construct(private readonly LeaveBalanceService $balances) {}

    /**
     * Setelah aturan "reset per kontrak" aktif, kuota & sisa untuk tahun aktivasi dan
     * sesudahnya mengikuti periode kontrak (lihat LeaveBalanceService), bukan tahun.
     * Kolom "diambil" tetap per tahun kalender.
     */
    private function usesPeriods(int $year): bool
    {
        $since = $this->balances->contractModeSince();

        return $since !== null && $year >= $since->year;
    }

    /**
     * @return array{types: Collection<int, LeaveType>, rows: Collection<int, array<string, mixed>>}
     */
    public function build(int $year, ?int $branchId = null, ?int $departmentId = null, ?DataScope $scope = null): array
    {
        $types = LeaveType::query()->where('is_active', true)->orderBy('name')->get();

        $employees = ($scope?->employees() ?? Employee::query())
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($departmentId, fn ($q) => $q->byDepartment($departmentId))
            ->with(['branch', 'department'])
            ->orderBy('full_name')
            ->get();

        $employeeIds = $employees->pluck('id');

        // Approved leave in the year, grouped per employee → per type → summed days.
        $approvedByEmployee = LeaveRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', LeaveRequestStatus::Approved)
            ->whereYear('start_date', $year)
            ->get()
            ->groupBy('employee_id');

        // Per-employee quota overrides for the year.
        $balancesByEmployee = LeaveBalance::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('year', $year)
            ->whereNull('period_start')
            ->get()
            ->groupBy('employee_id');

        $periods = $this->usesPeriods($year);
        $reference = LeaveBalanceService::referenceDate($year);

        $rows = $employees->map(function (Employee $employee) use ($types, $approvedByEmployee, $balancesByEmployee, $periods, $reference) {
            $usedByType = ($approvedByEmployee[$employee->id] ?? collect())
                ->groupBy('leave_type_id')
                ->map(fn (Collection $requests) => (int) $requests->sum(fn (LeaveRequest $r) => $r->days));

            $quotaByType = ($balancesByEmployee[$employee->id] ?? collect())
                ->keyBy('leave_type_id');

            $cells = [];
            $total = 0;

            foreach ($types as $type) {
                $used = (int) ($usedByType[$type->id] ?? 0);
                $total += $used;

                $quota = $type->counts_against_balance
                    ? (int) ($quotaByType[$type->id]->quota_days ?? $type->default_quota_days ?? 0)
                    : null;

                $remaining = $quota === null ? null : $quota - $used;

                if ($periods && $type->counts_against_balance) {
                    $quota = $this->balances->quota($employee, $type, $reference);
                    $remaining = $quota - $this->balances->approvedUsed($employee, $type, $reference);
                }

                $cells[$type->id] = [
                    'used' => $used,
                    'quota' => $quota,
                    'remaining' => $remaining,
                ];
            }

            return [
                'employee' => $employee,
                'cells' => $cells,
                'total' => $total,
            ];
        });

        return ['types' => $types, 'rows' => $rows];
    }

    /**
     * Riwayat cuti satu karyawan dalam setahun, beserta saldo per jenis cuti.
     *
     * "Sisa" memakai aturan yang sama dengan build(): kuota dikurangi cuti yang
     * DISETUJUI. Pengajuan yang masih menunggu ditampilkan terpisah, supaya Detail
     * Cuti dan Rekap Cuti tidak pernah menyebut sisa yang berbeda untuk orang yang
     * sama.
     *
     * @return array{
     *     requests: Collection<int, LeaveRequest>,
     *     balances: Collection<int, array{type: LeaveType, quota: ?int, used: int, pending: int, remaining: ?int}>,
     *     remainingAfter: array<int, int>,
     * }
     */
    public function employeeHistory(Employee $employee, int $year): array
    {
        $requests = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->whereYear('start_date', $year)
            ->with('leaveType')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get();

        $overrides = LeaveBalance::query()
            ->where('employee_id', $employee->id)
            ->where('year', $year)
            ->whereNull('period_start')
            ->pluck('quota_days', 'leave_type_id');

        $periods = $this->usesPeriods($year);
        $reference = LeaveBalanceService::referenceDate($year);

        // Jenis berkuota selalu tampil — sisa yang masih utuh pun informasi. Jenis
        // lain hanya bila memang pernah diajukan pada tahun itu.
        $types = LeaveType::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('is_active', true)->where('counts_against_balance', true))
                ->orWhereIn('id', $requests->pluck('leave_type_id')->unique()))
            ->orderBy('name')
            ->get();

        $days = fn (Collection $rows): int => (int) $rows->sum(fn (LeaveRequest $r) => $r->days);

        $balances = $types->map(function (LeaveType $type) use ($employee, $requests, $overrides, $days, $periods, $reference) {
            $ofType = $requests->where('leave_type_id', $type->id);
            $used = $days($ofType->filter(fn (LeaveRequest $r) => $r->status === LeaveRequestStatus::Approved));
            $quota = $type->counts_against_balance
                ? (int) ($overrides[$type->id] ?? $type->default_quota_days ?? 0)
                : null;

            $period = null;

            if ($periods && $type->counts_against_balance) {
                $period = $this->balances->period($employee, $reference);
                $quota = $this->balances->quota($employee, $type, $reference);
                $used = $this->balances->approvedUsed($employee, $type, $reference);
            }

            return [
                'type' => $type,
                'quota' => $quota,
                'used' => $used,
                'pending' => $days($ofType->filter(fn (LeaveRequest $r) => $r->status->isPending())),
                'remaining' => $quota === null ? null : $quota - $used,
                'period' => $period,
            ];
        })->values();

        // Sisa setelah tiap cuti disetujui, dijalankan urut tanggal dari awal tahun —
        // sehingga baris riwayat terbaca seperti buku saldo.
        $running = $balances
            ->filter(fn (array $balance) => $balance['quota'] !== null)
            ->mapWithKeys(fn (array $balance) => [$balance['type']->id => $balance['quota']])
            ->all();

        $remainingAfter = [];

        if ($periods) {
            // Per periode kontrak: sisa = kuota periode cuti itu dikurangi cuti
            // disetujui dalam periode yang sama, sampai dan termasuk baris ini.
            $requests
                ->filter(fn (LeaveRequest $r) => $r->status === LeaveRequestStatus::Approved && isset($running[$r->leave_type_id]))
                ->each(function (LeaveRequest $r) use ($employee, &$remainingAfter) {
                    $period = $this->balances->period($employee, $r->start_date);
                    $before = LeaveRequest::query()
                        ->where('employee_id', $employee->id)
                        ->where('leave_type_id', $r->leave_type_id)
                        ->where('status', LeaveRequestStatus::Approved->value)
                        ->whereDate('start_date', '>=', $period->start->toDateString())
                        ->where(fn ($q) => $q
                            ->whereDate('start_date', '<', $r->start_date->toDateString())
                            ->orWhere(fn ($q) => $q->whereDate('start_date', $r->start_date->toDateString())->where('id', '<=', $r->id)))
                        ->get()
                        ->sum(fn (LeaveRequest $x) => $x->days);

                    $remainingAfter[$r->id] = $this->balances->quota($employee, $r->leaveType, $r->start_date) - (int) $before;
                });

            return ['requests' => $requests, 'balances' => $balances, 'remainingAfter' => $remainingAfter];
        }

        $requests
            ->filter(fn (LeaveRequest $r) => $r->status === LeaveRequestStatus::Approved && isset($running[$r->leave_type_id]))
            ->sortBy(fn (LeaveRequest $r) => $r->start_date->format('Y-m-d').sprintf('-%010d', $r->id))
            ->each(function (LeaveRequest $r) use (&$running, &$remainingAfter) {
                $running[$r->leave_type_id] -= $r->days;
                $remainingAfter[$r->id] = $running[$r->leave_type_id];
            });

        return ['requests' => $requests, 'balances' => $balances, 'remainingAfter' => $remainingAfter];
    }
}
