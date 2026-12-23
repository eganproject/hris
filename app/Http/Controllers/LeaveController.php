<?php

namespace App\Http\Controllers;

use App\Enums\LeaveRequestStatus;
use App\Http\Requests\ReviseLeaveRequest;
use App\Http\Requests\StoreLeaveRequest;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\LeaveWorkflow;
use App\Support\ApprovalNotifier;
use App\Support\DataScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LeaveController extends Controller
{
    public function __construct(private readonly LeaveWorkflow $workflow) {}

    /**
     * Daftar pengajuan cuti/izin, dipersempit ke bawahan seperti Absensi Harian dan
     * Jadwal Kerja: seorang atasan mengurus cuti timnya sendiri, bukan cuti seisi
     * perusahaan. Pengecualiannya diatur per akun lewat Kontrol Akses.
     */
    public function index(Request $request): View
    {
        $perPage = min(max((int) $request->input('per_page', 15), 10), 100);

        $scope = DataScope::forTeam($request->user());
        $filters = $request->only(['search', 'status', 'leave_type_id', 'branch_id', 'department_id', 'date_from', 'date_to']);

        $leaveRequests = LeaveRequest::query()
            ->with(['employee', 'leaveType', 'supervisor', 'approver', 'reviser', 'canceller'])
            ->tap(fn ($query) => $scope->constrain($query))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['leave_type_id'] ?? null, fn ($query, $typeId) => $query->where('leave_type_id', $typeId))
            ->when($filters['branch_id'] ?? null, fn ($query, $branchId) => $query->whereHas('employee', fn ($q) => $q->byBranch($branchId)))
            ->when($filters['department_id'] ?? null, fn ($query, $deptId) => $query->whereHas('employee', fn ($q) => $q->byDepartment($deptId)))
            // Rentang tanggal: tampilkan cuti yang periodenya beririsan dengan rentang.
            ->when($filters['date_from'] ?? null, fn ($query, $from) => $query->whereDate('end_date', '>=', $from))
            ->when($filters['date_to'] ?? null, fn ($query, $to) => $query->whereDate('start_date', '<=', $to))
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->whereHas('employee', fn ($query) => $query->where('full_name', 'like', "%{$search}%")
                    ->orWhere('employee_number', 'like', "%{$search}%"));
            })
            ->latest('start_date')
            ->paginate($perPage)
            ->withQueryString();

        return view('attendance.leave.index', [
            'leaveRequests' => $leaveRequests,
            'filters' => $filters,
            'perPage' => $perPage,
            'statuses' => LeaveRequestStatus::options(),
            'leaveTypes' => LeaveType::query()->orderBy('name')->get(),
            'branches' => $scope->branches(),
            'departments' => $scope->departments(),
            'hasNoScope' => $scope->isEmpty(),
            'hasNoTeam' => $scope->hasNoTeam(),
        ]);
    }

    public function create(Request $request): View
    {
        return view('attendance.leave.create', [
            'employees' => DataScope::forTeam($request->user())->employees()->active()->orderBy('full_name')->get(),
            'leaveTypes' => LeaveType::query()->where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(StoreLeaveRequest $request): RedirectResponse
    {
        $employee = Employee::findOrFail($request->integer('employee_id'));
        DataScope::forTeam($request->user())->authorize($employee);

        $leave = $this->workflow->submit($employee, $request->validated());

        // Diajukan HR, bukan oleh karyawannya sendiri — beri tahu yang bersangkutan.
        app(ApprovalNotifier::class)->leaveFiledForEmployee($leave);

        return redirect()->route('attendance.leave.index')->with('status', 'Pengajuan cuti/izin berhasil dibuat.');
    }

    /**
     * Jalan keluar HR: putuskan pengajuan yang belum final, langsung selesai.
     *
     * Alur normalnya diputuskan atasan; layar ini tetap ada untuk karyawan yang belum
     * punya atasan dan untuk membereskan pengajuan lama yang terlanjur mengantre di
     * HR. Pengajuan yang sudah final tidak pernah disentuh lagi — dua pengguna HR
     * yang membuka daftar bersamaan tidak boleh sama-sama "memutuskan".
     */
    public function approve(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        DataScope::forTeam($request->user())->authorize($leaveRequest->employee);
        $this->denySelfDecision($request, $leaveRequest);
        abort_unless($leaveRequest->status->isPending(), 403);

        $this->workflow->approve($leaveRequest, auth()->user());

        return redirect()->route('attendance.leave.index')->with('status', 'Pengajuan disetujui.');
    }

    public function reject(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        DataScope::forTeam($request->user())->authorize($leaveRequest->employee);
        $this->denySelfDecision($request, $leaveRequest);
        abort_unless($leaveRequest->status->isPending(), 403);

        $this->workflow->reject($leaveRequest, auth()->user(), $request->string('decision_notes')->toString() ?: null);

        return redirect()->route('attendance.leave.index')->with('status', 'Pengajuan ditolak.');
    }

    /**
     * Setujui beberapa pengajuan sekaligus dari daftar (checklist). Setiap baris tetap
     * melewati aturan yang sama seperti approve() satuan: dalam cakupan, masih pending,
     * dan bukan pengajuan milik pengambil keputusan sendiri. Baris yang tak memenuhi
     * dilewati, bukan menggagalkan seluruh proses.
     */
    public function bulkApprove(Request $request): RedirectResponse
    {
        $ids = $request->input('ids', []);

        if (! is_array($ids) || $ids === []) {
            return back()->with('error', 'Pilih minimal satu pengajuan untuk disetujui.');
        }

        $scope = DataScope::forTeam($request->user());
        $userId = $request->user()->id;

        $leaveRequests = LeaveRequest::query()->whereIn('id', $ids)->with('employee')->get();

        $approved = 0;
        $skipped = 0;

        foreach ($leaveRequests as $leaveRequest) {
            $isSelf = $leaveRequest->employee?->user_id !== null && $leaveRequest->employee->user_id === $userId;

            if (! $scope->allows($leaveRequest->employee) || ! $leaveRequest->status->isPending() || $isSelf) {
                $skipped++;

                continue;
            }

            $this->workflow->approve($leaveRequest, $request->user());

            $approved++;
        }

        $message = "{$approved} pengajuan disetujui.";

        if ($skipped > 0) {
            $message .= " {$skipped} dilewati (di luar wewenang Anda, sudah final, atau pengajuan Anda sendiri).";
        }

        return redirect()->route('attendance.leave.index')->with('status', $message);
    }

    /**
     * Formulir ubah/batalkan cuti yang SUDAH disetujui (HR & superadmin, izin
     * leave.revise). Kasus umumnya: karyawan ingin membatalkan atau menggeser cuti
     * yang terlanjur disetujui atasan.
     */
    public function edit(Request $request, LeaveRequest $leaveRequest): View
    {
        $this->authorizeRevision($request, $leaveRequest);

        return view('attendance.leave.edit', [
            'leave' => $leaveRequest->load(['employee', 'leaveType', 'supervisor', 'approver', 'reviser']),
            'leaveTypes' => LeaveType::query()
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', $leaveRequest->leave_type_id))
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function update(ReviseLeaveRequest $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->authorizeRevision($request, $leaveRequest);

        $data = $request->validated();
        $this->workflow->revise($leaveRequest, $data, $request->user(), $data['revision_note']);

        return redirect()->route('attendance.leave.index')->with('status', 'Cuti/izin diperbarui. Karyawan dan atasannya sudah diberi tahu.');
    }

    public function cancel(Request $request, LeaveRequest $leaveRequest): RedirectResponse
    {
        $this->authorizeRevision($request, $leaveRequest);

        $data = $request->validate(
            ['cancel_reason' => ['required', 'string', 'max:1000']],
            ['cancel_reason.required' => 'Tulis alasan pembatalan — karyawan dan atasannya akan menerimanya.'],
        );

        $this->workflow->cancel($leaveRequest, $request->user(), $data['cancel_reason']);

        return redirect()->route('attendance.leave.index')->with('status', 'Cuti/izin dibatalkan. Saldo dan absensinya sudah dikembalikan.');
    }

    /**
     * Hanya cuti berstatus Disetujui, dalam cakupan data pengguna, dan bukan cuti
     * miliknya sendiri (HR tidak mengubah keputusan atas cutinya sendiri).
     */
    private function authorizeRevision(Request $request, LeaveRequest $leaveRequest): void
    {
        DataScope::forTeam($request->user())->authorize($leaveRequest->employee);
        abort_unless($leaveRequest->status === LeaveRequestStatus::Approved, 403, 'Hanya cuti/izin yang sudah disetujui yang bisa diubah atau dibatalkan di sini.');
        abort_if(
            $leaveRequest->employee?->user_id !== null && $leaveRequest->employee->user_id === $request->user()->id,
            403,
            'Anda tidak bisa mengubah atau membatalkan cuti/izin Anda sendiri.',
        );
    }

    /**
     * Pemisahan wewenang: seseorang tidak boleh memutuskan (setujui/tolak) pengajuan
     * cuti/izin miliknya sendiri — harus diputuskan HR/atasan lain.
     */
    private function denySelfDecision(Request $request, LeaveRequest $leaveRequest): void
    {
        abort_if(
            $leaveRequest->employee?->user_id !== null && $leaveRequest->employee->user_id === $request->user()->id,
            403,
            'Anda tidak bisa memutuskan pengajuan cuti/izin Anda sendiri.',
        );
    }
}
