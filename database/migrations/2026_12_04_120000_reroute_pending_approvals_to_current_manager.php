<?php

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\OvertimeApproval;
use App\Services\ApproverRouting;
use Illuminate\Database\Migrations\Migration;

/**
 * Perbaikan data sekali jalan: pengajuan cuti/izin/sakit dan lembur yang masih
 * menunggu tapi tertambat ke atasan lama (atau ke HR karena dulu belum ada atasan)
 * dipindahkan ke atasan langsung karyawan yang berlaku sekarang. Tanpa notifikasi;
 * pengajuan muncul di daftar persetujuan atasan yang baru.
 */
return new class extends Migration
{
    public function up(): void
    {
        $employeeIds = LeaveRequest::query()
            ->whereIn('status', [LeaveRequestStatus::PendingSupervisor->value, LeaveRequestStatus::PendingHr->value])
            ->pluck('employee_id')
            ->merge(OvertimeApproval::query()->where('status', OvertimeApproval::STATUS_PENDING)->pluck('employee_id'))
            ->unique()
            ->filter();

        $routing = app(ApproverRouting::class);

        Employee::query()->whereIn('id', $employeeIds)->each(
            fn (Employee $employee) => $routing->reroutePending($employee, notify: false)
        );
    }

    public function down(): void
    {
        // Perbaikan data; tidak ada yang perlu dikembalikan.
    }
};
