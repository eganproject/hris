<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeSchedule;
use App\Models\ShiftSwapRequest;
use App\Support\ApprovalNotifier;
use App\Support\PrivateFile;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Validates and applies employee-initiated schedule changes (swap / cover / day-off
 * trade). The applied result is written as manual overrides on employee_schedules,
 * which the roster generator preserves. Conflicts are checked both at submission and
 * again at approval time (the roster can change in between).
 */
class ShiftSwapService
{
    public function __construct(private readonly ScheduleGenerator $generator) {}

    /**
     * Return a list of human-readable conflicts (empty = OK).
     *
     * @return array<int, string>
     */
    public function conflicts(string $type, Employee $requester, CarbonInterface $requesterDate, Employee $partner, ?CarbonInterface $partnerDate): array
    {
        $errors = [];
        $today = Carbon::today();
        $rDate = Carbon::parse($requesterDate)->startOfDay();
        $pDate = $partnerDate ? Carbon::parse($partnerDate)->startOfDay() : null;
        $needsPartnerDate = $type !== ShiftSwapRequest::TYPE_COVER;

        if ($requester->id === $partner->id) {
            $errors[] = 'Tidak bisa menukar dengan diri sendiri.';

            return $errors;
        }

        // Tukar shift hanya antar rekan selokasi & berbagi minimal satu divisi (dijaga
        // di server, bukan hanya di dropdown, agar tidak bisa ditembus lewat request
        // langsung). Cek divisi hanya bila kedua pihak memang punya divisi.
        $rDepts = $requester->departmentIds();
        $pDepts = $partner->departmentIds();
        $divisionOk = $rDepts === [] || $pDepts === [] || array_intersect($rDepts, $pDepts) !== [];

        if ($requester->branch_id !== $partner->branch_id || ! $divisionOk) {
            $errors[] = 'Rekan tukar harus selokasi kerja dan berbagi minimal satu divisi.';

            return $errors;
        }

        if ($rDate->lessThan($today)) {
            $errors[] = 'Tanggal Anda sudah lewat.';
        }
        if ($needsPartnerDate && ! $pDate) {
            $errors[] = 'Tanggal rekan wajib diisi.';

            return $errors;
        }
        if ($pDate && $pDate->lessThan($today)) {
            $errors[] = 'Tanggal rekan sudah lewat.';
        }

        // Requester must actually have a working shift to give up.
        if (! $this->workingShiftId($requester, $rDate)) {
            $errors[] = 'Anda tidak punya shift kerja pada tanggal tersebut.';
        }

        if ($this->onLeaveOrHoliday($requester, $rDate)) {
            $errors[] = 'Tanggal Anda bertepatan dengan cuti/libur.';
        }

        if ($type === ShiftSwapRequest::TYPE_COVER) {
            // Partner takes the requester's shift on the same date; they must be free.
            if (! $this->isFree($partner, $rDate)) {
                $errors[] = 'Rekan sudah terjadwal pada tanggal itu.';
            }
            if ($this->onLeaveOrHoliday($partner, $rDate)) {
                $errors[] = 'Rekan sedang cuti/libur pada tanggal itu.';
            }

            return $errors;
        }

        // swap / dayoff: partner must have a working shift on their date.
        if ($pDate && ! $this->workingShiftId($partner, $pDate)) {
            $errors[] = 'Rekan tidak punya shift kerja pada tanggalnya.';
        }
        if ($pDate && $this->onLeaveOrHoliday($partner, $pDate)) {
            $errors[] = 'Tanggal rekan bertepatan dengan cuti/libur.';
        }

        // Cross-date exchange must not create a double-booking.
        if ($pDate && ! $rDate->equalTo($pDate)) {
            if (! $this->isFree($requester, $pDate)) {
                $errors[] = 'Anda sudah terjadwal pada tanggal rekan (akan bentrok).';
            }
            if (! $this->isFree($partner, $rDate)) {
                $errors[] = 'Rekan sudah terjadwal pada tanggal Anda (akan bentrok).';
            }
        }

        return $errors;
    }

    public function submit(Employee $requester, array $data): ShiftSwapRequest
    {
        $request = ShiftSwapRequest::query()->create([
            'requester_id' => $requester->id,
            'requester_date' => $data['requester_date'],
            'partner_id' => $data['partner_id'],
            'partner_date' => $data['type'] === ShiftSwapRequest::TYPE_COVER ? null : ($data['partner_date'] ?? null),
            'type' => $data['type'],
            'reason' => $data['reason'] ?? null,
            ...$this->attachmentColumns($requester, $data['attachment'] ?? null),
            'status' => ShiftSwapRequest::STATUS_PENDING_PARTNER,
        ]);

        app(ApprovalNotifier::class)->swapRequested($request);

        return $request;
    }

    /**
     * Kolom berkas bukti. Disimpan di disk privat dan dikelompokkan per karyawan,
     * sama seperti lampiran cuti.
     *
     * @return array<string, mixed>
     */
    private function attachmentColumns(Employee $requester, ?UploadedFile $attachment): array
    {
        if (! $attachment) {
            return [];
        }

        return [
            'attachment_path' => $attachment->store("swap-attachments/{$requester->id}", ShiftSwapRequest::ATTACHMENT_DISK),
            'attachment_name' => $attachment->getClientOriginalName(),
            'attachment_mime' => PrivateFile::detectedMime($attachment),
            'attachment_size' => $attachment->getSize(),
        ];
    }

    public function partnerRespond(ShiftSwapRequest $request, bool $accept): void
    {
        if (! $accept) {
            $request->forceFill([
                'status' => ShiftSwapRequest::STATUS_REJECTED,
                'partner_responded_at' => now(),
            ])->save();

            app(ApprovalNotifier::class)->swapRejectedByPartner($request);

            return;
        }

        $supervisorId = $this->supervisorIdFor($request);

        $request->forceFill([
            'status' => $supervisorId ? ShiftSwapRequest::STATUS_PENDING_SUPERVISOR : ShiftSwapRequest::STATUS_PENDING_HR,
            'supervisor_id' => $supervisorId,
            'partner_responded_at' => now(),
        ])->save();

        $this->notifyApprover($request);
    }

    /**
     * Atasan langsung si pengaju yang memutuskan. null (→ HR yang memutuskan) bila
     * pengaju tidak punya atasan, atau atasannya adalah rekan tukarnya sendiri —
     * pihak yang terlibat tidak boleh memutuskan permintaannya sendiri.
     */
    public function supervisorIdFor(ShiftSwapRequest $request): ?int
    {
        $managerId = $request->requester?->manager_id;

        if (! $managerId || $managerId === $request->requester_id || $managerId === $request->partner_id) {
            return null;
        }

        return $managerId;
    }

    /**
     * Arahkan ulang permintaan yang menunggu keputusan ke atasan pengaju yang
     * berlaku sekarang (dipanggil saat atasan karyawan diganti).
     */
    public function reroute(ShiftSwapRequest $request, bool $notify = true): bool
    {
        $supervisorId = $this->supervisorIdFor($request);
        $status = $supervisorId ? ShiftSwapRequest::STATUS_PENDING_SUPERVISOR : ShiftSwapRequest::STATUS_PENDING_HR;

        if ($request->supervisor_id === $supervisorId && $request->status === $status) {
            return false;
        }

        $request->forceFill(['supervisor_id' => $supervisorId, 'status' => $status])->save();

        if ($notify) {
            $this->notifyApprover($request->fresh());
        }

        return true;
    }

    private function notifyApprover(ShiftSwapRequest $request): void
    {
        if ($request->isPendingSupervisor()) {
            app(ApprovalNotifier::class)->swapPendingSupervisor($request);
        } else {
            app(ApprovalNotifier::class)->swapPendingHr($request);
        }
    }

    /**
     * Setujui & terapkan. $decidedBy = 'atasan' atau 'HR' (untuk teks notifikasi).
     *
     * @return array<int, string> daftar bentrok (kosong = berhasil diterapkan)
     */
    public function approve(ShiftSwapRequest $request, ?string $notes = null, string $decidedBy = 'atasan'): array
    {
        $conflicts = $this->conflicts(
            $request->type,
            $request->requester,
            $request->requester_date,
            $request->partner,
            $request->partner_date,
        );

        if ($conflicts !== []) {
            return $conflicts; // caller reports; request stays pending
        }

        // Menyetujui satu tukar jadwal menulis sampai empat override sekaligus (lihat
        // apply()) lalu menyimpan statusnya. Tanpa transaksi, kegagalan di tengah
        // meninggalkan roster dua karyawan tertukar setengah sementara permintaannya
        // masih menunggu keputusan — dan penekanan "Setujui" berikutnya akan
        // menerapkannya untuk kedua kalinya di atas jadwal yang sudah berubah.
        DB::transaction(function () use ($request, $notes) {
            $this->apply($request);

            $request->forceFill([
                'status' => ShiftSwapRequest::STATUS_APPROVED,
                'reviewed_by' => Auth::id(),
                'decided_at' => now(),
                'decision_notes' => $notes,
            ])->save();
        });

        // Diberitahukan setelah commit: notifikasi tidak boleh terkirim untuk
        // persetujuan yang ternyata di-rollback.
        app(ApprovalNotifier::class)->swapDecided($request, $decidedBy);

        return [];
    }

    public function reject(ShiftSwapRequest $request, ?string $notes = null, string $decidedBy = 'atasan'): void
    {
        $request->forceFill([
            'status' => ShiftSwapRequest::STATUS_REJECTED,
            'reviewed_by' => Auth::id(),
            'decided_at' => now(),
            'decision_notes' => $notes,
        ])->save();

        app(ApprovalNotifier::class)->swapDecided($request, $decidedBy);
    }

    public function cancel(ShiftSwapRequest $request): void
    {
        $previous = $request->status;

        $request->forceFill(['status' => ShiftSwapRequest::STATUS_CANCELLED])->save();

        app(ApprovalNotifier::class)->swapCancelled($request, $previous);
    }

    /**
     * Write the resulting schedule as manual overrides (preserved by the generator).
     */
    private function apply(ShiftSwapRequest $request): void
    {
        $requester = $request->requester;
        $partner = $request->partner;
        $rDate = $request->requester_date;
        $note = 'Tukar jadwal #'.$request->id;

        $sa = $this->workingShiftId($requester, $rDate);

        if ($request->isCover()) {
            $this->generator->override($requester, $rDate, null, true, $note);
            $this->generator->override($partner, $rDate, $sa, false, $note);

            return;
        }

        $pDate = $request->partner_date;
        $sb = $this->workingShiftId($partner, $pDate);

        if ($rDate->equalTo($pDate)) {
            $this->generator->override($requester, $rDate, $sb, $sb === null, $note);
            $this->generator->override($partner, $pDate, $sa, $sa === null, $note);

            return;
        }

        $this->generator->override($requester, $rDate, null, true, $note);       // requester off on their day
        $this->generator->override($partner, $rDate, $sa, false, $note);         // partner works requester's shift
        $this->generator->override($partner, $pDate, null, true, $note);         // partner off on their day
        $this->generator->override($requester, $pDate, $sb, false, $note);       // requester works partner's shift
    }

    private function workingShiftId(Employee $employee, CarbonInterface $date): ?int
    {
        $schedule = $this->scheduleOn($employee, $date);

        return ($schedule && ! $schedule->is_day_off) ? $schedule->shift_id : null;
    }

    private function isFree(Employee $employee, CarbonInterface $date): bool
    {
        $schedule = $this->scheduleOn($employee, $date);

        return ! $schedule || $schedule->is_day_off;
    }

    private function onLeaveOrHoliday(Employee $employee, CarbonInterface $date): bool
    {
        $dateStr = Carbon::parse($date)->toDateString();

        // Cuti bersama ikut dihitung: tukar jadwal tidak boleh menimpanya menjadi
        // hari kerja (hanya HRD/superadmin yang boleh mengubah cuti bersama).
        return $employee->leaveRequests()->approvedOn($dateStr)->exists()
            || (bool) $this->scheduleOn($employee, $date)?->is_collective_leave;
    }

    private function scheduleOn(Employee $employee, CarbonInterface $date): ?EmployeeSchedule
    {
        return $employee->schedules()->whereDate('work_date', Carbon::parse($date)->toDateString())->first();
    }
}
