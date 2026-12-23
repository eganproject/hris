<?php

namespace App\Http\Controllers;

use App\Services\CollectiveLeaveService;
use App\Support\ActivityLogger;
use App\Support\DataScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Tetapkan atau batalkan cuti bersama sekaligus untuk banyak karyawan dari halaman
 * Jadwal Kerja. Hanya untuk pemegang izin collective-leave.update (bawaan: HRD &
 * superadmin). Cuti bersama tidak memotong saldo cuti karyawan.
 */
class CollectiveLeaveController extends Controller
{
    /** Batas rentang sekali simpan, supaya satu klik tidak menulis ribuan baris. */
    public const MAX_DAYS = 31;

    public function __construct(private readonly CollectiveLeaveService $service) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['apply', 'clear'])],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [], [
            'start_date' => 'tanggal mulai',
            'end_date' => 'tanggal selesai',
            'branch_id' => 'lokasi',
            'department_id' => 'divisi',
            'note' => 'keterangan',
        ]);

        $from = Carbon::parse($data['start_date'])->startOfDay();
        $to = Carbon::parse($data['end_date'])->startOfDay();

        if ($from->diffInDays($to) + 1 > self::MAX_DAYS) {
            return back()->withInput()->withErrors(['end_date' => 'Rentang cuti bersama paling lama '.self::MAX_DAYS.' hari sekali simpan.']);
        }

        $scope = DataScope::forTeam($request->user());
        abort_if($scope->isEmpty(), 403);

        $employees = $scope->employees()
            ->active()
            ->when($data['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', $id))
            ->when($data['department_id'] ?? null, fn ($q, $id) => $q->byDepartment($id))
            ->orderBy('id')
            ->get();

        $range = $from->equalTo($to)
            ? $from->translatedFormat('d M Y')
            : $from->translatedFormat('d M Y').' – '.$to->translatedFormat('d M Y');

        if ($data['action'] === 'apply') {
            $count = $this->service->apply($employees, $from, $to, $data['note'] ?? null);
            $status = "Cuti bersama {$range} ditetapkan untuk {$employees->count()} karyawan. Saldo cuti tidak berkurang.";
            $description = "Menetapkan cuti bersama {$range} untuk {$employees->count()} karyawan";
        } else {
            $count = $this->service->clear($employees, $from, $to);
            $status = $count > 0
                ? "Cuti bersama {$range} dibatalkan ({$count} hari-karyawan). Jadwal kembali mengikuti pola."
                : "Tidak ada cuti bersama pada {$range} untuk karyawan yang dipilih.";
            $description = "Membatalkan cuti bersama {$range} ({$count} hari-karyawan)";
        }

        ActivityLogger::log('schedules', $data['action'] === 'apply' ? 'created' : 'deleted', $description, null, [
            'cuti_bersama' => $data['action'],
            'dari' => $from->toDateString(),
            'sampai' => $to->toDateString(),
            'lokasi_id' => $data['branch_id'] ?? null,
            'divisi_id' => $data['department_id'] ?? null,
            'karyawan' => $employees->count(),
            'hari_karyawan' => $count,
        ]);

        return redirect()
            ->route('attendance.schedules.index', array_filter([
                'month' => $from->format('Y-m'),
                'branch_id' => $data['branch_id'] ?? null,
                'department_id' => $data['department_id'] ?? null,
            ]))
            ->with('status', $status);
    }
}
