<?php

namespace App\Services;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Shift;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Turns the raw inputs for one employee-day — the materialized schedule, holidays,
 * approved leave and any clock punches — into a single resolved AttendanceStatus
 * plus its derived numbers (lateness, work minutes, overtime).
 *
 * Precedence: Holiday > Cuti Bersama (jadwal) > approved Leave > scheduled shift/day-off vs. punches.
 */
class AttendanceResolver
{
    /**
     * Status yang berarti "tetap bekerja, hanya tidak dari kantor". Hari seperti ini
     * ikut perhitungan shift biasa (jam kerja, telat, lembur) dan cuma mempertahankan
     * labelnya — beda dengan cuti/izin/sakit yang memang nol jam.
     *
     * @var list<AttendanceStatus>
     */
    public const REMOTE_STATUSES = [AttendanceStatus::Wfh, AttendanceStatus::BusinessTrip];

    /** Lebar kolom `attendances.note`. Lihat fitNote(). */
    private const NOTE_MAX = 255;

    public function __construct(private readonly DefaultOfficeSchedule $officeSchedule) {}

    /**
     * Compute (without persisting) the attendance for an employee on a date.
     * Punches are optional times ("H:i"); clock-out past midnight is inferred.
     *
     * @return array<string, mixed>
     */
    public function compute(Employee $employee, CarbonInterface $date, ?string $clockIn = null, ?string $clockOut = null): array
    {
        $date = Carbon::parse($date)->startOfDay();

        $schedule = $employee->schedules()->whereDate('work_date', $date->toDateString())->with('shift')->first();

        // Karyawan "jam kantor" tidak dijadwalkan: kalau tidak ada baris jadwal, pakai
        // pola jam kantor default (Pengaturan). Baris jadwal nyata — termasuk override
        // manual — selalu menang.
        $schedule ??= $this->officeSchedule->scheduleFor($employee, $date);

        $shift = ($schedule && ! $schedule->is_day_off) ? $schedule->shift : null;

        // WFH bisa berasal dari jadwal (pola/override yang menandai hari ini WFH)
        // atau dari pengajuan WFH yang disetujui (dicek di langkah 2).
        $scheduledWfh = (bool) $schedule?->is_wfh;

        $in = $this->punch($date, $clockIn);
        $out = $this->punch($date, $clockOut);

        // Overnight / late clock-out rolls to the next day.
        if ($in && $out && $out->lessThanOrEqualTo($in)) {
            $out->addDay();
        }

        $result = [
            'shift_id' => $shift?->id,
            'clock_in' => $in,
            'clock_out' => $out,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'work_minutes' => 0,
            'overtime_minutes' => 0,
            'leave_request_id' => null,
            'holiday_id' => null,
        ];

        // 1. Holiday wins. Work done on a holiday counts entirely as overtime.
        $holiday = Holiday::query()->appliesTo($employee->branch_id)->whereDate('date', $date->toDateString())->first();

        if ($holiday) {
            $result['holiday_id'] = $holiday->id;
            $result['status'] = AttendanceStatus::Holiday;

            if ($in && $out) {
                $result['work_minutes'] = $this->minutes($in, $out);
                $result['overtime_minutes'] = $result['work_minutes'];
            }

            return $result;
        }

        // 1b. Cuti bersama yang ditandai HR di jadwal. Bukan alfa dan bukan cuti
        // pribadi (tidak pernah memakai saldo cuti), jadi diperlakukan seperti hari
        // libur: mengalahkan pengajuan pada hari yang sama, dan kerja pada hari itu
        // dihitung seluruhnya sebagai lembur.
        if ($schedule?->is_collective_leave) {
            $result['shift_id'] = null;
            $result['status'] = AttendanceStatus::CollectiveLeave;

            if ($in && $out) {
                $result['work_minutes'] = $this->minutes($in, $out);
                $result['overtime_minutes'] = $result['work_minutes'];
            }

            return $result;
        }

        // 2. Approved leave. WFH dan dinas luar adalah cara BEKERJA (karyawannya absen
        // mandiri lewat selfie di aplikasi), jadi keduanya lanjut ke perhitungan shift
        // biasa dan hanya mempertahankan labelnya. Cuti/izin/sakit non-kerja, berhenti
        // di sini.
        $leave = $employee->leaveRequests()->approvedOn($date->toDateString())->with('leaveType')->first();
        $remote = $scheduledWfh ? AttendanceStatus::Wfh : null;

        if ($leave) {
            $result['leave_request_id'] = $leave->id;
            $leaveStatus = $leave->leaveType?->attendance_status ?? AttendanceStatus::Leave;

            // Cuti/izin/sakit mengalahkan jadwal WFH (orangnya memang tidak bekerja
            // hari itu). Pengajuan WFH/dinas luar menegaskan status kerja jarak jauh.
            if (! in_array($leaveStatus, self::REMOTE_STATUSES, true)) {
                $result['status'] = $leaveStatus;

                return $result;
            }

            $remote = $leaveStatus;
        }

        // 3. No shift scheduled (day off or nothing). Punches = worked on a rest day.
        if (! $shift) {
            if ($in && $out) {
                $result['status'] = $remote ?? AttendanceStatus::Present;
                $result['work_minutes'] = $this->minutes($in, $out);
                $result['overtime_minutes'] = $result['work_minutes'];
            } else {
                $result['status'] = $remote ?? AttendanceStatus::DayOff;
            }

            return $result;
        }

        // 4. Scheduled shift with no punch. Pada hari WFH/dinas luar itu cuma berarti
        // karyawannya belum absen mandiri (status tetap, nol jam); selain itu = alfa.
        if (! $in) {
            $result['status'] = $remote ?? AttendanceStatus::Absent;

            return $result;
        }

        // 5. Scheduled shift with punches: derive lateness, early-leave and overtime.
        $window = $shift->windowFor($date);

        $lateMinutes = $in->greaterThan($window['start']) ? $this->minutes($window['start'], $in) : 0;
        $earlyMinutes = ($out && $out->lessThan($window['end'])) ? $this->minutes($out, $window['end']) : 0;

        $result['late_minutes'] = $lateMinutes;
        $result['early_leave_minutes'] = $earlyMinutes;

        if ($out) {
            $result['work_minutes'] = max(0, $this->minutes($in, $out) - (int) $shift->break_minutes);
            $result['overtime_minutes'] = $shift->overtimeMinutesFor($out, $date);
        }

        // Hari WFH/dinas luar mempertahankan labelnya walau telat atau pulang cepat —
        // jam kerja dan lembur di atas tetap dihitung dan ikut masuk penggajian.
        $result['status'] = $remote ?? match (true) {
            $lateMinutes > (int) $shift->late_tolerance_minutes => AttendanceStatus::Late,
            $earlyMinutes > (int) $shift->early_leave_tolerance_minutes => AttendanceStatus::EarlyLeave,
            default => AttendanceStatus::Present,
        };

        return $result;
    }

    /**
     * Compute and persist the attendance row (idempotent per employee-day).
     */
    public function resolve(Employee $employee, CarbonInterface $date, ?string $clockIn = null, ?string $clockOut = null, ?string $note = null): Attendance
    {
        $computed = $this->compute($employee, $date, $clockIn, $clockOut);
        $computed['status'] = $computed['status']->value;
        $computed['note'] = $this->fitNote($note);

        return Attendance::query()->updateOrCreate(
            ['employee_id' => $employee->id, 'work_date' => Carbon::parse($date)->toDateString()],
            $computed,
        );
    }

    /**
     * Re-run the resolver for an employee-day, keeping any punches/note already
     * recorded. Used by the bulk "process this date" action.
     */
    public function reprocess(Employee $employee, CarbonInterface $date): Attendance
    {
        $existing = $employee->attendances()->whereDate('work_date', Carbon::parse($date)->toDateString())->first();

        return $this->resolve(
            $employee,
            $date,
            $existing?->clock_in?->format('H:i'),
            $existing?->clock_out?->format('H:i'),
            $existing?->note,
        );
    }

    /**
     * Pangkas catatan agar muat di kolomnya.
     *
     * `attendances.note` adalah varchar(255), sedangkan yang dikirim ke sini bisa
     * lebih panjang: persetujuan koreksi absensi menyalin alasan karyawan (sampai
     * 1000 karakter) ke dalamnya. Di MySQL mode ketat kelebihan itu tidak dipotong
     * diam-diam melainkan menggagalkan seluruh penyimpanan absensinya, jadi
     * dipangkas di satu pintu ini supaya semua pemanggil resolve() aman sekaligus.
     * Teks aslinya tetap utuh pada baris pengajuannya.
     */
    private function fitNote(?string $note): ?string
    {
        if ($note === null || mb_strlen($note) <= self::NOTE_MAX) {
            return $note;
        }

        return mb_substr($note, 0, self::NOTE_MAX - 1).'…';
    }

    private function punch(CarbonInterface $date, ?string $time): ?Carbon
    {
        if (! $time) {
            return null;
        }

        return Carbon::parse($date)->startOfDay()->setTimeFromTimeString($time);
    }

    private function minutes(CarbonInterface $from, CarbonInterface $to): int
    {
        return (int) intdiv($to->getTimestamp() - $from->getTimestamp(), 60);
    }
}
