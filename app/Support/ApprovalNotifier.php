<?php

namespace App\Support;

use App\Enums\LeaveRequestStatus;
use App\Models\Announcement;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AttendanceCorrection;
use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\LeaveRequest;
use App\Models\OvertimeApproval;
use App\Models\Post;
use App\Models\PostComment;
use App\Models\ShiftSwapRequest;
use App\Models\User;
use App\Notifications\ApprovalNotification;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;

/**
 * Sends in-app notifications to the people who need to act on a request: the
 * employee's supervisor, the swap partner, or the HR team (users allowed to make
 * attendance decisions). The person who triggered the event is never notified.
 */
class ApprovalNotifier
{
    /**
     * Who counts as "HR" depends on the menu the request lives in: only the people
     * allowed to decide THAT kind of request are notified about it.
     */
    public const LEAVE_APPROVER = 'leave.update';

    public const CORRECTION_APPROVER = 'corrections.update';

    public const SWAP_APPROVER = 'swaps.update';

    public const CONTRACT_MANAGER = 'employees.update';

    public const DEVICE_MANAGER = 'devices.view';

    /** Yang mengurus serah-terima aset: merekalah yang bisa menindaklanjutinya. */
    public const ASSET_OFFICER = 'asset-assignments.assign';

    /**
     * Izin untuk MEMBUKA halaman, bukan untuk memutuskan. Dipakai menyaring tembusan
     * ke atasan: seorang atasan tidak otomatis memegang menu HR, dan tembusan yang
     * berujung 403 lebih membingungkan daripada tidak dikirim sama sekali.
     */
    public const LEAVE_VIEWER = 'leave.view';

    public const OVERTIME_VIEWER = 'overtime.view';

    public const CORRECTION_VIEWER = 'corrections.view';

    public const EMPLOYEE_VIEWER = 'employees.view';

    /**
     * Aset baru diserahkan — karyawannya perlu tahu, dan perlu mengonfirmasinya.
     */
    public function assetAssigned(AssetAssignment $assignment): void
    {
        $assignment->loadMissing('asset', 'employee');

        $asset = $assignment->asset;
        $target = $assignment->expected_return_at
            ? ' Mohon dikembalikan paling lambat '.$this->longDate($assignment->expected_return_at).'.'
            : '';

        $this->toEmployee($assignment->employee, new ApprovalNotification(
            title: 'Aset diserahkan kepada Anda',
            message: "{$asset?->name} ({$asset?->asset_code}) tercatat diserahkan kepada Anda dalam kondisi {$assignment->condition_out_label}."
                .$target.' Buka menu Aset Saya untuk mengonfirmasi penerimaannya.',
            url: route('my-assets.index'),
            category: 'asset',
            meta: ['assignment_id' => $assignment->id],
        ));
    }

    /** Serah-terima yang sudah lewat beberapa hari tapi belum juga diakui. */
    public function assetAcknowledgementReminder(AssetAssignment $assignment): void
    {
        $assignment->loadMissing('asset', 'employee');

        $asset = $assignment->asset;

        $this->toEmployee($assignment->employee, new ApprovalNotification(
            title: 'Konfirmasi penerimaan aset',
            message: "{$asset?->name} ({$asset?->asset_code}) tercatat diserahkan kepada Anda sejak "
                .$this->longDate($assignment->assigned_at).' tetapi belum Anda konfirmasi. '
                .'Buka menu Aset Saya untuk mengonfirmasinya, atau tulis catatan bila ada yang tidak sesuai.',
            url: route('my-assets.index'),
            category: 'asset',
            meta: ['assignment_id' => $assignment->id],
        ));
    }

    /**
     * Aset yang mendekati atau melewati tanggal kembali. Karyawannya diingatkan, dan
     * setelah lewat tenggat yang mengurus aset ikut diberi tahu — sesudah lewat, ini
     * bukan lagi urusan mengingatkan melainkan urusan menagih.
     */
    public function assetReturnReminder(AssetAssignment $assignment, int $daysLeft): void
    {
        $assignment->loadMissing('asset', 'employee');

        $asset = $assignment->asset;
        $due = $this->longDate($assignment->expected_return_at);

        $message = $daysLeft >= 0
            ? "{$asset?->name} ({$asset?->asset_code}) dijadwalkan kembali pada {$due}."
                .($daysLeft === 0 ? ' Hari ini tenggatnya.' : " Tinggal {$daysLeft} hari lagi.")
            : "{$asset?->name} ({$asset?->asset_code}) seharusnya sudah kembali pada {$due} — telat "
                .abs($daysLeft).' hari.';

        $this->toEmployee($assignment->employee, new ApprovalNotification(
            title: $daysLeft >= 0 ? 'Pengembalian aset mendekat' : 'Aset telat dikembalikan',
            message: $message,
            url: route('my-assets.index'),
            category: 'asset',
            meta: ['assignment_id' => $assignment->id],
        ));

        if ($daysLeft < 0) {
            $this->toPermission(self::ASSET_OFFICER, new ApprovalNotification(
                title: 'Aset telat dikembalikan',
                message: "{$assignment->employee?->full_name} belum mengembalikan {$asset?->name} ({$asset?->asset_code}) — telat "
                    .abs($daysLeft).' hari dari tenggat '.$due.'.',
                url: route('assets.assignments.index', ['state' => 'overdue']),
                category: 'asset',
            ), $asset);
        }
    }

    /** Karyawan sudah mengakui penerimaan — petugas yang menyerahkan perlu tahu. */
    public function assetAcknowledged(AssetAssignment $assignment): void
    {
        $assignment->loadMissing('asset', 'employee', 'assignedBy');

        $asset = $assignment->asset;
        $officer = $assignment->assignedBy;

        if (! $officer || $officer->id === Auth::id()) {
            return;
        }

        $officer->notify(new ApprovalNotification(
            title: 'Serah-terima aset dikonfirmasi',
            message: "{$assignment->employee?->full_name} mengonfirmasi penerimaan {$asset?->name} ({$asset?->asset_code}).",
            url: route('assets.show', $asset),
            category: 'asset',
        ));
    }

    /**
     * Karyawan dinonaktifkan padahal masih memegang aset.
     *
     * Dipakai oleh proses keluar otomatis (kontrak berakhir), yang tidak bisa
     * dihentikan begitu saja: menahannya hanya akan membuat kontrak kedaluwarsa
     * menumpuk diam-diam. Jadi orangnya tetap dinonaktifkan, dan yang mengurus aset
     * diberi tahu agar barangnya bisa dikejar.
     */
    public function employeeExitedWithAssets(Employee $employee, int $count): void
    {
        $this->toPermission(self::ASSET_OFFICER, new ApprovalNotification(
            title: 'Karyawan keluar, aset belum kembali',
            message: "{$employee->full_name} sudah dinonaktifkan tetapi masih tercatat memegang {$count} aset. Mohon ditindaklanjuti pengembaliannya.",
            url: route('employees.show', $employee),
            category: 'asset',
        ), $employee);
    }

    /** "Sen, 10 Feb 2026 (17:00–18:30, 1j 30m)" */
    private function overtimePeriod(OvertimeApproval $overtime, ?int $minutes = null): string
    {
        $detail = array_filter([
            $overtime->time_range_label,
            $this->hm($minutes ?? $overtime->requested_minutes),
        ]);

        return $this->longDate($overtime->work_date).' ('.implode(', ', $detail).')';
    }

    public function overtimeRequested(OvertimeApproval $overtime): void
    {
        $overtime->loadMissing('employee', 'supervisor');

        $this->toEmployee($overtime->supervisor, new ApprovalNotification(
            title: 'Pengajuan lembur baru',
            message: ($overtime->filed_by
                ? 'HR mengajukan lembur atas nama '.$overtime->employee?->full_name
                : $overtime->employee?->full_name.' mengajukan lembur').' — '.$this->overtimePeriod($overtime).'.'
                .($overtime->reason ? ' Alasan: '.$overtime->reason : ''),
            url: route('my-overtime.index'),
            category: 'overtime',
            meta: ['for' => 'approver'],
        ));
    }

    /** Dibuat HR dan dikirim ke atasan: karyawannya perlu tahu ada lembur atas namanya. */
    public function overtimeFiledForEmployee(OvertimeApproval $overtime): void
    {
        $overtime->loadMissing('employee', 'supervisor');

        $this->toEmployee($overtime->employee, new ApprovalNotification(
            title: 'Lembur dibuat untuk Anda',
            message: 'HR membuat pengajuan lembur atas nama Anda — '.$this->overtimePeriod($overtime)
                .'. Menunggu keputusan '.($overtime->supervisor?->full_name ?? 'atasan').'.',
            url: route('my-overtime.index'),
            category: 'overtime',
        ));
    }

    /** Dibatalkan karyawannya sendiri: atasan yang menunggu keputusan perlu tahu. */
    public function overtimeCancelled(OvertimeApproval $overtime): void
    {
        $overtime->loadMissing('employee', 'supervisor');

        $this->toEmployee($overtime->supervisor, new ApprovalNotification(
            title: 'Pengajuan lembur dibatalkan',
            message: ($overtime->employee?->full_name ?? 'Karyawan').' membatalkan pengajuan lembur — '.$this->overtimePeriod($overtime).'.',
            url: route('my-overtime.index'),
            category: 'overtime',
        ));
    }

    /** "Sen, 10 Feb 2026" — selalu dengan tahun, agar tidak ambigu lintas tahun. */
    private function longDate(CarbonInterface $date): string
    {
        return $date->translatedFormat('D, d M Y');
    }

    /** "Cuti Tahunan" / "Izin" / "Sakit" — jenis yang diajukan, bukan selalu "cuti". */
    private function leaveType(LeaveRequest $leave): string
    {
        return $leave->leaveType?->name ?? 'Cuti/Izin';
    }

    /** "10 – 12 Feb 2026 (3 hari)" — periode lengkap dengan tahun & jumlah harinya. */
    private function leavePeriod(LeaveRequest $leave): string
    {
        $start = $leave->start_date;
        $end = $leave->end_date;

        $range = $start->isSameDay($end)
            ? $start->translatedFormat('d M Y')
            : ($start->isSameMonth($end)
                ? $start->translatedFormat('d').' – '.$end->translatedFormat('d M Y')
                : $start->translatedFormat('d M').' – '.$end->translatedFormat('d M Y'));

        return $range.' ('.$leave->days.' hari)';
    }

    public function leaveSubmitted(LeaveRequest $leave): void
    {
        $leave->loadMissing('employee', 'supervisor', 'leaveType');

        $who = $leave->employee?->full_name;
        $type = $this->leaveType($leave);
        $tail = $this->leavePeriod($leave).'.'.($leave->reason ? ' Alasan: '.$leave->reason : '');

        // Dibuatkan orang lain lewat menu Cuti & Izin, bukan diajukan karyawannya
        // sendiri — dan atasan tetap yang harus memutuskannya. Bedanya perlu terbaca:
        // pengajuan yang tidak pernah diketik orangnya sendiri kadang perlu
        // dikonfirmasi dulu sebelum disetujui.
        $filedBy = $this->actorFilingFor($leave->employee);

        $message = $filedBy !== null
            ? $filedBy.' membuat pengajuan '.$type.' atas nama '.$who.' — '.$tail
            : $who.' mengajukan '.$type.' — '.$tail;

        // With a supervisor the request waits for them; otherwise it goes straight to HR.
        if ($leave->supervisor) {
            $this->toEmployee($leave->supervisor, new ApprovalNotification(
                title: 'Pengajuan '.$this->leaveType($leave).' baru',
                message: $message,
                url: route('my-leave.index'),
                category: 'leave',
                meta: ['for' => 'approver'],
            ));

            return;
        }

        $this->toPermission(self::LEAVE_APPROVER, new ApprovalNotification(
            title: 'Pengajuan '.$this->leaveType($leave).' menunggu HR',
            message: $message.' Karyawan ini belum punya atasan, jadi langsung ke HR.',
            url: route('attendance.leave.index'),
            category: 'leave',
        ), $leave->employee);
    }

    /**
     * Atasan karyawan diganti saat pengajuannya masih menunggu: pengajuan dialihkan
     * ke atasan yang baru (atau ke HR bila karyawan kini tanpa atasan).
     */
    public function leaveRerouted(LeaveRequest $leave): void
    {
        $leave->loadMissing('employee', 'supervisor', 'leaveType');

        $message = 'Atasan '.$leave->employee?->full_name.' berganti, jadi pengajuan '
            .$this->leaveType($leave).' — '.$this->leavePeriod($leave).' kini menunggu keputusan';

        if ($leave->supervisor) {
            $this->toEmployee($leave->supervisor, new ApprovalNotification(
                title: 'Pengajuan '.$this->leaveType($leave).' dialihkan ke Anda',
                message: $message.' Anda.',
                url: route('my-leave.index'),
                category: 'leave',
                meta: ['for' => 'approver'],
            ));

            return;
        }

        $this->toPermission(self::LEAVE_APPROVER, new ApprovalNotification(
            title: 'Pengajuan '.$this->leaveType($leave).' menunggu HR',
            message: $message.' HR karena karyawan ini kini tidak punya atasan.',
            url: route('attendance.leave.index'),
            category: 'leave',
        ), $leave->employee);
    }

    /**
     * Pengajuan cuti yang belum juga diputuskan. Atasannya diingatkan; setelah
     * mengendap lebih lama, atasan di atasnya ikut diberi tahu — halaman Cuti & Izin
     * memakai garis atasan berjenjang, jadi ia memang bisa melihat dan membereskannya.
     */
    public function leavePendingReminder(LeaveRequest $leave, int $daysWaiting, bool $escalate): void
    {
        $leave->loadMissing('employee', 'supervisor', 'leaveType');

        $type = $this->leaveType($leave);
        $who = $leave->employee?->full_name ?? 'Karyawan';
        $period = $this->leavePeriod($leave);

        $this->toEmployee($leave->supervisor, new ApprovalNotification(
            title: 'Pengajuan '.$type.' menunggu keputusan Anda',
            message: 'Pengajuan '.$type.' dari '.$who.' — '.$period.' — sudah menunggu '.$daysWaiting.' hari.',
            url: route('my-leave.index'),
            category: 'leave',
            meta: ['for' => 'approver'],
        ));

        if ($escalate) {
            $this->toSupervisor($leave->supervisor, new ApprovalNotification(
                title: 'Pengajuan '.$type.' di tim Anda mengendap',
                message: 'Pengajuan '.$type.' dari '.$who.' — '.$period.' — sudah '.$daysWaiting.' hari menunggu keputusan '
                    .($leave->supervisor?->full_name ?? 'atasannya').'.',
                url: route('attendance.leave.index'),
                category: 'leave',
                meta: ['for' => 'approver'],
            ), self::LEAVE_VIEWER);
        }
    }

    /**
     * Pengajuan lembur yang belum juga diputuskan. Naiknya berhenti di pemantauan
     * lembur: layar itu hanya bisa dibaca, jadi atasan di atasnya bisa menagih tapi
     * keputusannya tetap milik atasan langsung.
     */
    public function overtimePendingReminder(OvertimeApproval $overtime, int $daysWaiting, bool $escalate): void
    {
        $overtime->loadMissing('employee', 'supervisor');

        $who = $overtime->employee?->full_name ?? 'Karyawan';
        $period = $this->overtimePeriod($overtime);

        $this->toEmployee($overtime->supervisor, new ApprovalNotification(
            title: 'Pengajuan lembur menunggu keputusan Anda',
            message: 'Pengajuan lembur dari '.$who.' — '.$period.' — sudah menunggu '.$daysWaiting.' hari.',
            url: route('my-overtime.index'),
            category: 'overtime',
            meta: ['for' => 'approver'],
        ));

        if ($escalate) {
            $this->toSupervisor($overtime->supervisor, new ApprovalNotification(
                title: 'Pengajuan lembur di tim Anda mengendap',
                message: 'Pengajuan lembur dari '.$who.' — '.$period.' — sudah '.$daysWaiting.' hari menunggu keputusan '
                    .($overtime->supervisor?->full_name ?? 'atasannya').'.',
                url: route('attendance.overtime.index'),
                category: 'overtime',
                meta: ['for' => 'approver'],
            ), self::OVERTIME_VIEWER);
        }
    }

    /**
     * Diajukan HR untuk karyawan lain: yang bersangkutan perlu tahu ada pengajuan
     * atas namanya, karena bukan dia yang membuatnya.
     */
    public function leaveFiledForEmployee(LeaveRequest $leave): void
    {
        $leave->loadMissing('employee', 'leaveType');

        $this->toEmployee($leave->employee, new ApprovalNotification(
            title: 'Pengajuan '.$this->leaveType($leave).' dibuat untuk Anda',
            message: 'HR membuat pengajuan '.$this->leaveType($leave).' atas nama Anda — '.$this->leavePeriod($leave).'.',
            url: route('my-leave.index'),
            category: 'leave',
        ));
    }

    /** "Sen, 10 Feb 2026 (masuk 08:00, keluar 17:00)" */
    private function correctionPeriod(AttendanceCorrection $correction): string
    {
        $times = array_filter([
            $correction->requested_clock_in ? 'masuk '.substr($correction->requested_clock_in, 0, 5) : null,
            $correction->requested_clock_out ? 'keluar '.substr($correction->requested_clock_out, 0, 5) : null,
        ]);

        return $this->longDate($correction->work_date).($times !== [] ? ' ('.implode(', ', $times).')' : '');
    }

    public function correctionSubmitted(AttendanceCorrection $correction): void
    {
        $correction->loadMissing('employee');

        $this->toPermission(self::CORRECTION_APPROVER, new ApprovalNotification(
            title: 'Koreksi absensi baru',
            message: $correction->employee?->full_name.' mengajukan koreksi absensi — '.$this->correctionPeriod($correction).'.'
                .($correction->reason ? ' Alasan: '.$correction->reason : ''),
            url: route('attendance.corrections.index'),
            category: 'correction',
        ), $correction->employee);

        // Keputusannya tetap milik HR — halaman Koreksi memang tidak dipersempit ke
        // bawahan. Tapi jam kerja yang diubah adalah jam kerja timnya, jadi atasannya
        // perlu tahu, bukan menemukannya belakangan di rekap.
        $this->toSupervisor($correction->employee, new ApprovalNotification(
            title: 'Koreksi absensi bawahan',
            message: $correction->employee?->full_name.' mengajukan koreksi absensi — '.$this->correctionPeriod($correction).'.'
                .($correction->reason ? ' Alasan: '.$correction->reason : '').' Keputusannya ada di HR.',
            url: route('attendance.corrections.index'),
            category: 'correction',
        ), self::CORRECTION_VIEWER, self::CORRECTION_APPROVER);
    }

    /** Dibatalkan karyawannya sendiri: HR tidak perlu lagi memutuskannya. */
    public function correctionCancelled(AttendanceCorrection $correction): void
    {
        $correction->loadMissing('employee');

        $this->toPermission(self::CORRECTION_APPROVER, new ApprovalNotification(
            title: 'Koreksi absensi dibatalkan',
            message: ($correction->employee?->full_name ?? 'Karyawan').' membatalkan pengajuan koreksi absensi — '.$this->correctionPeriod($correction).'.',
            url: route('attendance.corrections.index'),
            category: 'correction',
        ), $correction->employee);
    }

    /** "Sen, 10 Feb 2026 ⇄ Sel, 11 Feb 2026" — tanggal kedua belah pihak bila ada. */
    private function swapPeriod(ShiftSwapRequest $swap): string
    {
        $period = $this->longDate($swap->requester_date);

        if ($swap->partner_date) {
            $period .= ' ⇄ '.$this->longDate($swap->partner_date);
        }

        return $period;
    }

    public function swapRequested(ShiftSwapRequest $swap): void
    {
        $swap->loadMissing('requester', 'partner');

        $this->toEmployee($swap->partner, new ApprovalNotification(
            title: 'Permintaan tukar jadwal',
            message: $swap->requester?->full_name.' mengajukan '.$swap->type_label.' — '.$this->swapPeriod($swap).'.'
                .($swap->reason ? ' Alasan: '.$swap->reason : ''),
            url: route('my-schedule.index'),
            category: 'swap',
        ));
    }

    /**
     * Dibatalkan pengaju: rekan yang diminta (dan atasan/HR, bila sudah sampai tahap
     * keputusan) tidak perlu lagi memutuskannya.
     */
    public function swapCancelled(ShiftSwapRequest $swap, string $previousStatus): void
    {
        $swap->loadMissing('requester', 'partner', 'supervisor');

        $message = ($swap->requester?->full_name ?? 'Karyawan').' membatalkan permintaan '
            .$swap->type_label.' — '.$this->swapPeriod($swap).'.';

        $this->toEmployee($swap->partner, new ApprovalNotification(
            title: 'Permintaan tukar jadwal dibatalkan',
            message: $message,
            url: route('my-schedule.index'),
            category: 'swap',
        ));

        if ($previousStatus === ShiftSwapRequest::STATUS_PENDING_SUPERVISOR) {
            $this->toEmployee($swap->supervisor, new ApprovalNotification(
                title: 'Permintaan tukar jadwal dibatalkan',
                message: $message,
                url: route('my-schedule.index'),
                category: 'swap',
            ));
        }

        if ($previousStatus === ShiftSwapRequest::STATUS_PENDING_HR) {
            $this->toPermission(self::SWAP_APPROVER, new ApprovalNotification(
                title: 'Permintaan tukar jadwal dibatalkan',
                message: $message,
                url: route('attendance.swaps.index'),
                category: 'swap',
            ), $swap->requester);
        }
    }

    /** Rekan sudah menerima: atasan langsung pengaju yang memutuskan. */
    public function swapPendingSupervisor(ShiftSwapRequest $swap): void
    {
        $swap->loadMissing('requester', 'partner', 'supervisor');

        $this->toEmployee($swap->supervisor, new ApprovalNotification(
            title: 'Tukar jadwal menunggu persetujuan Anda',
            message: $swap->requester?->full_name.' ⇄ '.$swap->partner?->full_name.' — '.$swap->type_label.' '.$this->swapPeriod($swap).'.'
                .' Rekan sudah setuju, menunggu keputusan Anda.',
            url: route('my-schedule.index'),
            category: 'swap',
            meta: ['for' => 'approver'],
        ));
    }

    public function swapPendingHr(ShiftSwapRequest $swap): void
    {
        $swap->loadMissing('requester', 'partner');

        $this->toPermission(self::SWAP_APPROVER, new ApprovalNotification(
            title: 'Tukar jadwal menunggu HR',
            message: $swap->requester?->full_name.' ⇄ '.$swap->partner?->full_name.' — '.$swap->type_label.' '.$this->swapPeriod($swap).'.'
                .' Rekan sudah setuju, menunggu keputusan HR (pengaju tidak punya atasan lain yang bisa memutuskan).',
            url: route('attendance.swaps.index'),
            category: 'swap',
        ), $swap->requester);
    }

    // --- Result notifications back to the employee who submitted the request ---

    public function overtimeDecided(OvertimeApproval $overtime, string $decidedBy = 'atasan'): void
    {
        $overtime->loadMissing('employee');

        $approved = $overtime->status === OvertimeApproval::STATUS_APPROVED;
        // Disetujui: yang berlaku adalah menit yang DISETUJUI, bukan yang diajukan
        // (atasan boleh memotongnya) — jadi itu yang ditampilkan.
        $period = $this->overtimePeriod($overtime, $approved ? $overtime->approved_minutes : null);

        $this->toEmployee($overtime->employee, new ApprovalNotification(
            title: $approved ? 'Lembur disetujui' : 'Lembur ditolak',
            message: 'Lembur Anda — '.$period.' — '.($approved ? 'disetujui' : 'ditolak').' oleh '.$decidedBy.'.'
                .($overtime->notes ? ' Catatan: '.$overtime->notes : ''),
            url: route('my-overtime.index'),
            category: 'overtime',
        ));
    }

    /** Atasan menarik kembali persetujuannya: karyawan perlu tahu lemburnya menunggu lagi. */
    public function overtimeApprovalRevoked(OvertimeApproval $overtime): void
    {
        $overtime->loadMissing('employee', 'supervisor');

        $this->toEmployee($overtime->employee, new ApprovalNotification(
            title: 'Persetujuan lembur dibatalkan',
            message: ($overtime->supervisor?->full_name ?? 'Atasan').' membatalkan persetujuan lembur Anda — '.$this->overtimePeriod($overtime)
                .'. Pengajuan kembali menunggu keputusan.',
            url: route('my-overtime.index'),
            category: 'overtime',
        ));
    }

    /**
     * @param  string|null  $decidedBy  "atasan" atau "HR" — tanpa ini karyawan tidak tahu
     *                                  di tahap mana pengajuannya ditolak/disetujui.
     */
    public function leaveDecided(LeaveRequest $leave, ?string $decidedBy = null): void
    {
        $leave->loadMissing('employee', 'leaveType');

        $approved = $leave->status === LeaveRequestStatus::Approved;
        $type = $this->leaveType($leave);
        $by = $decidedBy ? ' oleh '.$decidedBy : '';

        $this->toEmployee($leave->employee, new ApprovalNotification(
            title: $type.($approved ? ' disetujui' : ' ditolak'),
            message: 'Pengajuan '.$type.' Anda — '.$this->leavePeriod($leave).' — '
                .($approved ? 'disetujui' : 'ditolak').$by.'.'
                .($leave->decision_notes ? ' Catatan: '.$leave->decision_notes : ''),
            url: route('my-leave.index'),
            category: 'leave',
        ));
    }

    /**
     * Dibatalkan: bisa oleh karyawannya sendiri (pengajuan yang masih menunggu) atau
     * oleh HR (cuti yang sudah disetujui — absensinya ikut dikembalikan). Pihak lain
     * yang terlibat harus tahu; pelakunya sendiri tidak dinotifikasi.
     */
    public function leaveCancelled(LeaveRequest $leave, bool $wasApproved): void
    {
        $leave->loadMissing('employee', 'leaveType', 'supervisor');

        $type = $this->leaveType($leave);
        $period = $this->leavePeriod($leave);
        $reason = $leave->cancel_reason ? ' Alasan: '.$leave->cancel_reason : '';

        $this->toEmployee($leave->employee, new ApprovalNotification(
            title: $type.' dibatalkan',
            message: $wasApproved
                ? $type.' Anda yang sudah disetujui — '.$period.' — dibatalkan oleh HR. Absensi pada hari tersebut dikembalikan.'.$reason
                : 'Pengajuan '.$type.' Anda — '.$period.' — dibatalkan.',
            url: route('my-leave.index'),
            category: 'leave',
        ));

        // Atasan perlu tahu: yang masih menunggu keputusan, permintaannya gugur; yang
        // sudah menyetujui, cuti timnya batal sehingga orangnya kembali bekerja.
        $this->toEmployee($leave->supervisor, new ApprovalNotification(
            title: ($wasApproved ? $type : 'Pengajuan '.$type).' dibatalkan',
            message: $wasApproved
                ? 'HR membatalkan '.$type.' '.($leave->employee?->full_name ?? 'karyawan').' yang sudah disetujui — '.$period.'.'.$reason
                : ($leave->employee?->full_name ?? 'Karyawan').' membatalkan pengajuan '.$type.' — '.$period.'.',
            url: route('my-leave.index'),
            category: 'leave',
        ));
    }

    /**
     * HR/superadmin mengubah cuti yang sudah disetujui (jenis/tanggal/alasan).
     * Karyawan dan atasannya diberi tahu apa yang berubah dan alasannya.
     */
    public function leaveRevised(LeaveRequest $leave, LeaveRequest $before): void
    {
        $leave->loadMissing('employee', 'leaveType', 'supervisor');
        $before->loadMissing('leaveType');

        $type = $this->leaveType($leave);
        $from = $this->leaveType($before).' '.$this->leavePeriod($before);
        $to = $type.' '.$this->leavePeriod($leave);
        $note = $leave->revision_note ? ' Alasan: '.$leave->revision_note : '';

        $this->toEmployee($leave->employee, new ApprovalNotification(
            title: $type.' Anda diubah HR',
            message: 'Cuti Anda yang sudah disetujui diubah HR: '.$from.' menjadi '.$to.'.'.$note,
            url: route('my-leave.index'),
            category: 'leave',
        ));

        $this->toEmployee($leave->supervisor, new ApprovalNotification(
            title: $type.' '.($leave->employee?->full_name ?? 'karyawan').' diubah HR',
            message: 'Cuti '.($leave->employee?->full_name ?? 'karyawan').' yang sudah disetujui diubah HR: '.$from.' menjadi '.$to.'.'.$note,
            url: route('my-leave.index'),
            category: 'leave',
        ));
    }

    public function correctionDecided(AttendanceCorrection $correction, string $decidedBy = 'HR'): void
    {
        $correction->loadMissing('employee');

        $approved = $correction->status === AttendanceCorrection::STATUS_APPROVED;

        $this->toEmployee($correction->employee, new ApprovalNotification(
            title: $approved ? 'Koreksi absensi disetujui' : 'Koreksi absensi ditolak',
            message: 'Koreksi absensi Anda — '.$this->correctionPeriod($correction).' — '
                .($approved ? 'disetujui' : 'ditolak').' oleh '.$decidedBy.'.'
                .($approved ? ' Absensi hari itu sudah diperbarui.' : '')
                .($correction->decision_notes ? ' Catatan: '.$correction->decision_notes : ''),
            url: route('my-attendance.index'),
            category: 'correction',
        ));
    }

    public function swapRejectedByPartner(ShiftSwapRequest $swap): void
    {
        $swap->loadMissing('requester', 'partner');

        $this->toEmployee($swap->requester, new ApprovalNotification(
            title: 'Tukar jadwal ditolak',
            message: 'Permintaan '.$swap->type_label.' Anda — '.$this->swapPeriod($swap).' — ditolak oleh '
                .($swap->partner?->full_name ?? 'rekan').'.',
            url: route('my-schedule.index'),
            category: 'swap',
        ));
    }

    public function swapDecided(ShiftSwapRequest $swap, string $decidedBy = 'atasan'): void
    {
        $swap->loadMissing('requester', 'partner');
        $approved = $swap->status === ShiftSwapRequest::STATUS_APPROVED;

        $period = $this->swapPeriod($swap);

        $this->toEmployee($swap->requester, new ApprovalNotification(
            title: $approved ? 'Tukar jadwal disetujui' : 'Tukar jadwal ditolak',
            message: $swap->type_label.' Anda dengan '.($swap->partner?->full_name ?? 'rekan').' — '.$period.' — '
                .($approved ? 'disetujui oleh '.$decidedBy.'. Jadwal Anda sudah diperbarui.' : 'ditolak oleh '.$decidedBy.'.')
                .($swap->decision_notes ? ' Catatan: '.$swap->decision_notes : ''),
            url: route('my-schedule.index'),
            category: 'swap',
        ));

        // Jadwal rekan juga berubah (atau rekan sudah setuju lalu ditolak), jadi
        // rekan ikut diberi tahu hasilnya.
        $this->toEmployee($swap->partner, new ApprovalNotification(
            title: $approved ? 'Tukar jadwal disetujui' : 'Tukar jadwal ditolak',
            message: $swap->type_label.' dengan '.($swap->requester?->full_name ?? 'rekan').' — '.$period.' — '
                .($approved ? 'disetujui oleh '.$decidedBy.'. Jadwal Anda sudah diperbarui.' : 'ditolak oleh '.$decidedBy.'.'),
            url: route('my-schedule.index'),
            category: 'swap',
        ));
    }

    // --- HR / admin operational notifications ---

    public function contractExpiring(Employee $employee, EmployeeContract $contract, int $daysLeft): void
    {
        $this->toPermission(self::CONTRACT_MANAGER, new ApprovalNotification(
            title: 'Kontrak akan berakhir',
            message: 'Kontrak '.$contract->contract_number.' a.n. '.$employee->full_name.' berakhir dalam '.$daysLeft.' hari ('.$contract->end_date->translatedFormat('d M Y').'). Perpanjang atau proses keluar.',
            url: route('employees.show', $employee),
            category: 'contract',
        ), $employee);

        $this->toSupervisor($employee, new ApprovalNotification(
            title: 'Kontrak bawahan akan berakhir',
            message: 'Kontrak '.$employee->full_name.' berakhir dalam '.$daysLeft.' hari ('
                .$contract->end_date->translatedFormat('d M Y').'). Perpanjangannya diurus HR.',
            url: route('employees.show', $employee),
            category: 'contract',
        ), self::EMPLOYEE_VIEWER, self::CONTRACT_MANAGER);
    }

    public function contractAutoDeactivated(Employee $employee, EmployeeContract $contract): void
    {
        $this->toPermission(self::CONTRACT_MANAGER, new ApprovalNotification(
            title: 'Karyawan dinonaktifkan otomatis',
            message: $employee->full_name.' dinonaktifkan otomatis karena kontrak '.$contract->contract_number.' berakhir ('.$contract->end_date->translatedFormat('d M Y').').',
            url: route('employees.show', $employee),
            category: 'contract',
        ), $employee);

        // Kehilangan anggota tim tanpa kabar apa pun adalah cara terburuk mengetahuinya.
        $this->toSupervisor($employee, new ApprovalNotification(
            title: 'Bawahan Anda dinonaktifkan',
            message: $employee->full_name.' dinonaktifkan otomatis karena kontraknya berakhir ('
                .$contract->end_date->translatedFormat('d M Y').').',
            url: route('employees.show', $employee),
            category: 'contract',
        ), self::EMPLOYEE_VIEWER, self::CONTRACT_MANAGER);
    }

    public function deviceOffline(Device $device, int $minutesOffline): void
    {
        $this->toPermission(self::DEVICE_MANAGER, new ApprovalNotification(
            title: 'Mesin absensi offline',
            message: 'Mesin "'.$device->name.'" ('.$device->serial_number.') tidak mengirim data sejak '.($device->last_seen_at?->translatedFormat('d M H:i') ?? 'lama').' — sekitar '.$minutesOffline.' menit. Periksa koneksi perangkat.',
            url: route('attendance.devices.monitor'),
            category: 'device',
        ), $device);
    }

    // --- Aplikasi HP: jadwal tim, pengingat absen, dan tab Kabar ---

    /** Atasan menerbitkan jadwal mingguan: anggota tim diminta mengecek & mengonfirmasi. */
    public function schedulePublished(Employee $employee, CarbonInterface $weekStart, ?string $leaderName): void
    {
        $weekEnd = $weekStart->copy()->addDays(6);

        $this->toEmployee($employee, new ApprovalNotification(
            title: 'Jadwal minggu depan terbit',
            message: ($leaderName ?? 'Atasan').' sudah mengatur jadwal '.$weekStart->translatedFormat('j M')
                .' – '.$weekEnd->translatedFormat('j M Y').'. Cek dan konfirmasi ya.',
            url: route('my-roster.index'),
            category: 'schedule',
            meta: ['week_start' => $weekStart->toDateString()],
        ));
    }

    /** Tombol "Ingatkan" di layar Tim hari ini. */
    public function attendanceReminder(Employee $employee, ?string $leaderName): void
    {
        $this->toEmployee($employee, new ApprovalNotification(
            title: 'Jangan lupa absen',
            message: ($leaderName ?? 'Atasan').' mengingatkan: Anda belum tercatat absen Masuk hari ini.',
            url: route('dashboard'),
            category: 'attendance',
        ));
    }

    /** Pengumuman HR baru: dikirim ke setiap karyawan sasarannya yang punya akun. */
    public function announcementPublished(Announcement $announcement): void
    {
        $announcement->audienceQuery()->whereNotNull('user_id')->with('user')->chunkById(200, function ($employees) use ($announcement): void {
            foreach ($employees as $employee) {
                $this->toEmployee($employee, new ApprovalNotification(
                    title: 'Pengumuman HR',
                    message: $announcement->title,
                    url: route('notifications.index'),
                    category: 'announcement',
                    meta: ['announcement_id' => $announcement->id],
                ));
            }
        });
    }

    /** Ada komentar baru di postingan: penulis postingan (dan penulis komentar induk) diberi tahu. */
    public function postCommented(PostComment $comment): void
    {
        $comment->loadMissing('post.author.user', 'author', 'parent.author.user');

        $who = $comment->author?->full_name ?? 'Seseorang';
        $snippet = Str::limit($comment->body, 80);
        $meta = ['post_id' => $comment->post_id, 'comment_id' => $comment->id];
        $notified = [];

        $parentAuthor = $comment->parent?->author;
        if ($parentAuthor && $parentAuthor->id !== $comment->employee_id) {
            $this->toEmployee($parentAuthor, new ApprovalNotification(
                title: 'Balasan komentar',
                message: "{$who} membalas komentar Anda: \"{$snippet}\"",
                url: route('notifications.index'),
                category: 'kabar',
                meta: $meta,
            ));
            $notified[] = $parentAuthor->id;
        }

        $postAuthor = $comment->post?->author;
        if ($postAuthor && $postAuthor->id !== $comment->employee_id && ! in_array($postAuthor->id, $notified, true)) {
            $this->toEmployee($postAuthor, new ApprovalNotification(
                title: 'Komentar baru',
                message: "{$who} mengomentari postingan Anda: \"{$snippet}\"",
                url: route('notifications.index'),
                category: 'kabar',
                meta: $meta,
            ));
        }
    }

    /** HR menyembunyikan postingan: penulisnya berhak tahu alasannya. */
    public function postHidden(Post $post): void
    {
        $post->loadMissing('author.user');

        $this->toEmployee($post->author, new ApprovalNotification(
            title: 'Postingan disembunyikan HR',
            message: 'Postingan Anda disembunyikan dari Kabar.'.($post->hidden_reason ? ' Alasan: '.$post->hidden_reason : ''),
            url: route('notifications.index'),
            category: 'kabar',
            meta: ['post_id' => $post->id],
        ));
    }

    private function toEmployee(?Employee $employee, ApprovalNotification $notification): void
    {
        $user = $employee?->user;

        if ($user && $user->id !== Auth::id()) {
            $user->notify($notification);
        }
    }

    /**
     * Tembusan ke atasan langsung karyawan ini.
     *
     * @param  string  $canOpen  Izin halaman yang ditautkan. Seorang atasan tidak
     *                           otomatis memegang menu HR, dan tembusan yang berujung
     *                           403 lebih membingungkan daripada tidak dikirim.
     * @param  string|null  $decidedWith  Izin pengambil keputusannya. Atasan yang
     *                                    kebetulan memegangnya sudah menerima
     *                                    notifikasi aslinya lewat toPermission(), jadi
     *                                    tembusannya dilewati agar tidak berganda.
     */
    private function toSupervisor(?Employee $employee, ApprovalNotification $notification, string $canOpen, ?string $decidedWith = null): void
    {
        $employee?->loadMissing('manager.user');

        $user = $employee?->manager?->user;

        if (! $user || $user->id === Auth::id() || ! $user->can($canOpen)) {
            return;
        }

        if ($decidedWith !== null && $user->can($decidedWith)) {
            return;
        }

        if ($this->reaches($user, $canOpen, $employee)) {
            $user->notify($notification);
        }
    }

    /**
     * Nama orang yang membuat pengajuan ini bila BUKAN karyawannya sendiri, dan null
     * bila ia mengajukannya sendiri — juga null pada perintah terjadwal, yang berjalan
     * tanpa pengguna yang masuk.
     */
    private function actorFilingFor(?Employee $employee): ?string
    {
        $actor = Auth::user();

        return $actor && $actor->id !== $employee?->user_id ? $actor->name : null;
    }

    /**
     * Notify every user that holds a given permission (excluding the actor). When the
     * notification is about a specific subject, only those whose data scope covers it
     * are notified — an HR cabang must not be told about, and linked to, a request they
     * are not allowed to open.
     */
    private function toPermission(string $permission, ApprovalNotification $notification, Employee|Asset|Device|null $about = null): void
    {
        try {
            $recipients = User::query()
                ->permission($permission)
                ->when(Auth::id(), fn ($query) => $query->where('id', '!=', Auth::id()))
                ->get();
        } catch (PermissionDoesNotExist) {
            // The permission is not registered (yet), so nobody can hold it and there
            // is nobody to notify. Never let that abort the action being notified.
            return;
        }

        if ($about) {
            $recipients = $recipients->filter(fn (User $user) => $this->reaches($user, $permission, $about));
        }

        $recipients->each->notify($notification);
    }

    /**
     * Apakah subjek notifikasi ini berada di dalam cakupan penerimanya.
     *
     * Diukur dengan cakupan yang dipakai HALAMAN tujuan notifikasinya, lewat DataScope
     * yang sama — bukan aturan tersendiri di kelas ini. Kalau keduanya berbeda,
     * seseorang bisa dikabari lalu menemukan daftar kosong (atau 403) di tautan yang
     * baru saja ia buka, dan pemberitahuan seperti itu bukan kabar melainkan jalan
     * buntu.
     */
    private function reaches(User $user, string $permission, Employee|Asset|Device $about): bool
    {
        // Aset disaring lewat lokasi/divisi asetnya sendiri, bukan lewat karyawan yang
        // memegangnya: itulah yang menyaring halaman Serah Terima Aset. Aset gudang
        // cabang A yang dipegang orang cabang B tetap urusan petugas cabang A.
        if ($about instanceof Asset) {
            return DataScope::forAssets($user)->allowsAsset($about);
        }

        if ($about instanceof Device) {
            return $this->reachesDevice($user, $about);
        }

        return $this->employeeScope($permission, $user)->allows($about);
    }

    /**
     * Cakupan untuk subjek berupa karyawan, dipilih menurut halaman yang dituju
     * notifikasinya — bukan menurut modul asal kejadiannya.
     */
    private function employeeScope(string $permission, User $user): DataScope
    {
        return match (true) {
            // Cuti & Izin, Koreksi Absensi, dan Pemantauan Lembur dipersempit ke garis
            // atasan; lihat LeaveController::index(),
            // AttendanceCorrectionController::index(), dan OvertimeController::index().
            str_starts_with($permission, 'leave.'),
            str_starts_with($permission, 'corrections.'),
            str_starts_with($permission, 'overtime.') => DataScope::forTeam($user),
            // Halaman data karyawan. Serah-terima aset ikut di sini karena satu-satunya
            // notifikasinya yang bersubjek karyawan menautkan ke sana.
            str_starts_with($permission, 'employees.'),
            $permission === self::ASSET_OFFICER => DataScope::forEmployees($user),
            // Tukar jadwal: tetap lokasi/divisi.
            default => DataScope::forAttendance($user),
        };
    }

    /**
     * Mesin absensi terikat pada satu lokasi kerja, jadi yang dikabari adalah orang
     * yang mengurus lokasi itu. Pengguna yang cakupannya tidak dinyatakan lewat lokasi
     * (hanya divisi, atau belum diatur sama sekali) tetap dikabari: tidak ada sumbu
     * yang bisa dipakai untuk mempersempitnya, dan mendiamkan mereka lebih berisiko
     * daripada mengabari satu orang berlebih.
     */
    private function reachesDevice(User $user, Device $device): bool
    {
        if ($user->seesAllData(User::SCOPE_BYPASS_ATTENDANCE) || ! $device->branch_id) {
            return true;
        }

        $branchIds = $user->accessBranchIds();

        return $branchIds === [] || in_array($device->branch_id, $branchIds, true);
    }

    private function hm(int $minutes): string
    {
        return intdiv($minutes, 60).'j '.($minutes % 60).'m';
    }
}
