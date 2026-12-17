<?php

namespace App\Http\Controllers;

use App\Models\AttendanceCorrection;
use App\Services\AttendanceResolver;
use App\Support\ApprovalNotifier;
use App\Support\DataScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AttendanceCorrectionController extends Controller
{
    public function __construct(private readonly AttendanceResolver $resolver) {}

    public function index(Request $request): View
    {
        $status = $request->string('status')->toString() ?: 'pending';
        $perPage = min(max((int) $request->input('per_page', 15), 10), 100);
        $branchId = $request->integer('branch_id') ?: null;
        $departmentId = $request->integer('department_id') ?: null;
        $search = $request->string('search')->toString() ?: null;
        $dateFrom = $request->string('date_from')->toString() ?: null;
        $dateTo = $request->string('date_to')->toString() ?: null;

        $scope = DataScope::forTeam($request->user());

        $corrections = AttendanceCorrection::query()
            ->with(['employee', 'reviewer'])
            ->tap(fn ($query) => $scope->constrain($query))
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($branchId, fn ($q) => $q->whereHas('employee', fn ($e) => $e->byBranch($branchId)))
            ->when($departmentId, fn ($q) => $q->whereHas('employee', fn ($e) => $e->byDepartment($departmentId)))
            ->when($search, fn ($q, $s) => $q->whereHas('employee', fn ($e) => $e
                ->where('full_name', 'like', "%{$s}%")
                ->orWhere('employee_number', 'like', "%{$s}%")))
            ->when($dateFrom, fn ($q, $d) => $q->whereDate('work_date', '>=', $d))
            ->when($dateTo, fn ($q, $d) => $q->whereDate('work_date', '<=', $d))
            ->orderByRaw("status = 'pending' desc")
            ->latest('work_date')
            ->paginate($perPage)
            ->withQueryString();

        return view('attendance.corrections.index', [
            'corrections' => $corrections,
            'status' => $status,
            'filters' => compact('search', 'branchId', 'departmentId', 'dateFrom', 'dateTo'),
            'branches' => $scope->branches(),
            'departments' => $scope->departments(),
            'hasNoScope' => $scope->isEmpty(),
            'hasNoTeam' => $scope->hasNoTeam(),
            'pendingCount' => AttendanceCorrection::query()
                ->pending()
                ->tap(fn ($query) => $scope->constrain($query))
                ->count(),
        ]);
    }

    /**
     * Approve: apply the requested times to the resolved attendance for that day.
     */
    public function approve(Request $request, AttendanceCorrection $correction): RedirectResponse
    {
        DataScope::forTeam($request->user())->authorize($correction->employee);
        $this->denySelfDecision($request, $correction);
        abort_unless($correction->isPending(), 403);

        // Absensi diubah lebih dulu, status koreksi menyusul. Tanpa transaksi,
        // kegagalan di antaranya meninggalkan jam absensi yang sudah berubah dengan
        // koreksi yang masih "menunggu" — sehingga bisa disetujui untuk kedua kalinya.
        DB::transaction(function () use ($correction) {
            $this->applyCorrection($correction);
        });

        app(ApprovalNotifier::class)->correctionDecided($correction);

        return redirect()->route('attendance.corrections.index')->with('status', 'Koreksi disetujui & absensi diperbarui.');
    }

    public function reject(Request $request, AttendanceCorrection $correction): RedirectResponse
    {
        DataScope::forTeam($request->user())->authorize($correction->employee);
        $this->denySelfDecision($request, $correction);
        abort_unless($correction->isPending(), 403);

        $correction->forceFill([
            'status' => AttendanceCorrection::STATUS_REJECTED,
            'reviewed_by' => auth()->id(),
            'decided_at' => now(),
            'decision_notes' => $request->string('decision_notes')->toString() ?: null,
        ])->save();

        app(ApprovalNotifier::class)->correctionDecided($correction);

        return redirect()->route('attendance.corrections.index')->with('status', 'Koreksi ditolak.');
    }

    /**
     * Setujui beberapa koreksi sekaligus dari daftar (checklist). Setiap baris tetap
     * melewati aturan approve() satuan: dalam cakupan, masih pending, bukan milik
     * sendiri. Baris yang tak memenuhi dilewati.
     */
    public function bulkApprove(Request $request): RedirectResponse
    {
        $ids = $request->input('ids', []);

        if (! is_array($ids) || $ids === []) {
            return back()->with('error', 'Pilih minimal satu koreksi untuk disetujui.');
        }

        $scope = DataScope::forTeam($request->user());
        $userId = $request->user()->id;

        $corrections = AttendanceCorrection::query()->whereIn('id', $ids)->with('employee')->get();

        $approved = 0;
        $skipped = 0;

        foreach ($corrections as $correction) {
            $isSelf = $correction->employee?->user_id !== null && $correction->employee->user_id === $userId;

            if (! $scope->allows($correction->employee) || ! $correction->isPending() || $isSelf) {
                $skipped++;

                continue;
            }

            // Satu transaksi per baris, bukan satu untuk seluruh daftar: baris yang
            // gagal tidak boleh ikut membatalkan baris lain yang sudah sah diproses.
            DB::transaction(function () use ($correction, $userId) {
                $this->applyCorrection($correction, $userId);
            });

            app(ApprovalNotifier::class)->correctionDecided($correction);

            $approved++;
        }

        $message = "{$approved} koreksi disetujui & absensi diperbarui.";

        if ($skipped > 0) {
            $message .= " {$skipped} dilewati (di luar wewenang Anda, sudah diputuskan, atau milik Anda sendiri).";
        }

        return redirect()->route('attendance.corrections.index')->with('status', $message);
    }

    /**
     * Terapkan koreksi ke absensi hari itu lalu tandai koreksinya disetujui. Dipakai
     * oleh approve() satuan maupun bulkApprove(), supaya keduanya tidak bisa berbeda
     * dalam apa yang ditulis. Pemanggil yang membungkusnya dalam transaksi.
     */
    private function applyCorrection(AttendanceCorrection $correction, ?int $reviewerId = null): void
    {
        // Jam yang tidak diajukan tetap memakai jam yang sudah tercatat. Pengajuan
        // "jam pulang saja" tidak boleh menghapus jam masuk dari tablet/mesin, dan
        // sebaliknya. Kolom kosong di formulir artinya "tidak diubah".
        $existing = $correction->employee->attendances()
            ->whereDate('work_date', Carbon::parse($correction->work_date)->toDateString())
            ->first();

        $this->resolver->resolve(
            $correction->employee,
            $correction->work_date,
            $this->hm($correction->requested_clock_in) ?? $existing?->clock_in?->format('H:i'),
            $this->hm($correction->requested_clock_out) ?? $existing?->clock_out?->format('H:i'),
            'Koreksi disetujui: '.$correction->reason,
        );

        $correction->forceFill([
            'status' => AttendanceCorrection::STATUS_APPROVED,
            'reviewed_by' => $reviewerId ?? auth()->id(),
            'decided_at' => now(),
        ])->save();
    }

    /** "08:00:00" / "08:00" -> "08:00"; kosong -> null. */
    private function hm(mixed $time): ?string
    {
        $time = trim((string) $time);

        return $time === '' ? null : substr($time, 0, 5);
    }

    /** Pemisahan wewenang: tidak bisa memutuskan koreksi absensi milik sendiri. */
    private function denySelfDecision(Request $request, AttendanceCorrection $correction): void
    {
        abort_if(
            $correction->employee?->user_id !== null && $correction->employee->user_id === $request->user()->id,
            403,
            'Anda tidak bisa memutuskan koreksi absensi Anda sendiri.',
        );
    }
}
