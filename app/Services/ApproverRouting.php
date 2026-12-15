<?php

namespace App\Services;

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\OvertimeApproval;
use App\Models\ShiftSwapRequest;
use App\Support\ApprovalNotifier;

/**
 * Menjaga pengajuan yang masih menunggu tetap mengarah ke atasan langsung yang
 * BERLAKU sekarang.
 *
 * Atasan pengajuan (supervisor_id) dicatat saat pengajuan dibuat. Kalau atasan
 * karyawan kemudian diganti — atau baru diisi setelah karyawan terlanjur mengajukan
 * — pengajuannya tetap tertambat ke atasan lama (atau ke HR), sehingga atasan yang
 * baru tidak melihatnya dan tidak bisa menyetujuinya. Kelas ini memindahkan
 * pengajuan yang belum diputuskan ke atasan yang sekarang.
 */
class ApproverRouting
{
    /**
     * @return int jumlah pengajuan (cuti/izin/sakit + lembur + tukar jadwal) yang dipindahkan
     */
    public function reroutePending(Employee $employee, bool $notify = true): int
    {
        $managerId = $employee->manager_id && $employee->manager_id !== $employee->id
            ? $employee->manager_id
            : null;

        $moved = 0;

        $leaves = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where(function ($q): void {
                $q->where('status', LeaveRequestStatus::PendingSupervisor->value)
                    // "Menunggu HR" karena dulu belum punya atasan. Sisa antrean alur
                    // dua tahap lama (sudah diputuskan atasan, menunggu HR) dibiarkan.
                    ->orWhere(fn ($q) => $q->where('status', LeaveRequestStatus::PendingHr->value)
                        ->whereNull('supervisor_decided_at')
                        ->whereNull('supervisor_approved_by'));
            })
            ->get();

        foreach ($leaves as $leave) {
            $status = $managerId ? LeaveRequestStatus::PendingSupervisor : LeaveRequestStatus::PendingHr;

            if ($leave->supervisor_id === $managerId && $leave->status === $status) {
                continue;
            }

            $leave->update(['supervisor_id' => $managerId, 'status' => $status]);
            $moved++;

            if ($notify) {
                app(ApprovalNotifier::class)->leaveRerouted($leave->fresh());
            }
        }

        $overtimes = OvertimeApproval::query()
            ->where('employee_id', $employee->id)
            ->where('status', OvertimeApproval::STATUS_PENDING)
            ->where(fn ($q) => $managerId
                ? $q->whereNull('supervisor_id')->orWhere('supervisor_id', '!=', $managerId)
                : $q->whereNotNull('supervisor_id'))
            ->get();

        foreach ($overtimes as $overtime) {
            $overtime->update(['supervisor_id' => $managerId]);
            $moved++;

            if ($notify && $managerId) {
                app(ApprovalNotifier::class)->overtimeRequested($overtime->fresh());
            }
        }

        // Tukar jadwal yang sudah diterima rekan, diajukan karyawan ini.
        $swaps = ShiftSwapRequest::query()
            ->where('requester_id', $employee->id)
            ->awaitingDecision()
            ->get();

        foreach ($swaps as $swap) {
            $swap->setRelation('requester', $employee);

            if (app(ShiftSwapService::class)->reroute($swap, $notify)) {
                $moved++;
            }
        }

        return $moved;
    }
}
