<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeSchedule;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cuti bersama: hari yang diliburkan perusahaan dan TIDAK memotong saldo cuti.
 *
 * Ditulis sebagai status pada baris jadwal harian (override manual), bukan sebagai
 * pengajuan cuti, sehingga LeaveBalanceService tidak pernah menghitungnya sebagai
 * pemakaian. Semua penulisan lewat ScheduleGenerator supaya absensi yang sudah
 * tercatat pada tanggal itu ikut dihitung ulang.
 */
class CollectiveLeaveService
{
    public const DEFAULT_NOTE = 'Cuti bersama';

    public function __construct(
        private readonly ScheduleGenerator $generator,
        private readonly ScheduleAttendanceSynchronizer $attendanceSynchronizer,
    ) {}

    /**
     * Tandai rentang tanggal sebagai cuti bersama untuk setiap karyawan.
     *
     * @param  iterable<Employee>  $employees
     * @return int jumlah hari-karyawan yang ditulis
     */
    public function apply(iterable $employees, CarbonInterface $from, CarbonInterface $to, ?string $note = null): int
    {
        $note = trim((string) $note) ?: self::DEFAULT_NOTE;
        $days = CarbonPeriod::create(Carbon::parse($from)->startOfDay(), Carbon::parse($to)->startOfDay());
        $written = 0;

        DB::transaction(function () use ($employees, $days, $note, &$written) {
            foreach ($employees as $employee) {
                foreach ($days as $day) {
                    $this->generator->override($employee, $day, null, true, $note, false, true);
                    $written++;
                }
            }
        });

        return $written;
    }

    /**
     * Batalkan cuti bersama pada rentang tanggal. Hari itu kembali mengikuti pola
     * jadwal karyawan (atau jam kantor bawaan).
     *
     * @param  iterable<Employee>  $employees
     * @return int jumlah hari-karyawan yang dibatalkan
     */
    public function clear(iterable $employees, CarbonInterface $from, CarbonInterface $to): int
    {
        $from = Carbon::parse($from)->startOfDay();
        $to = Carbon::parse($to)->startOfDay();
        $cleared = 0;

        DB::transaction(function () use ($employees, $from, $to, &$cleared) {
            foreach ($employees as $employee) {
                $deleted = EmployeeSchedule::query()
                    ->where('employee_id', $employee->id)
                    ->where('is_collective_leave', true)
                    ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
                    ->delete();

                if ($deleted === 0) {
                    continue;
                }

                $cleared += $deleted;

                // Isi ulang dari pola (generator ikut menghitung ulang absensi).
                // Karyawan jam kantor tidak dimaterialisasi: cukup hitung ulang.
                if ($employee->follows_office_hours) {
                    $this->attendanceSynchronizer->forRange($employee, $from, $to);
                } else {
                    $this->generator->forEmployee($employee, $from, $to);
                }
            }
        });

        return $cleared;
    }
}
