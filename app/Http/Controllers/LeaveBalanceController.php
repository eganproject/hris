<?php

namespace App\Http\Controllers;

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\LeaveBalanceService;
use App\Support\ActivityLogger;
use App\Support\DataScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Saldo cuti per karyawan.
 *
 * - Aturan per tahun (bawaan): kuota tahunan per karyawan; baris khusus disimpan
 *   hanya bila berbeda dari default jenis cuti.
 * - Saldo manual (setelah diaktifkan): tanpa reset otomatis; HR menambah/mengurangi
 *   saldo per karyawan dengan keterangan, dan setiap perubahan tercatat di buku saldo.
 *
 * Perubahan selalu per satu karyawan, dan pengguna tidak bisa mengubah saldonya sendiri.
 */
class LeaveBalanceController extends Controller
{
    public function __construct(private readonly LeaveBalanceService $balances) {}

    public function index(Request $request): View
    {
        $year = $this->resolveYear($request->input('year'));
        $branchId = $request->integer('branch_id') ?: null;
        $departmentId = $request->integer('department_id') ?: null;
        $perPage = min(max((int) $request->input('per_page', 50), 25), 200);
        $manual = $this->balances->manualActive();

        $types = $this->quotaTypes(activeOnly: true);
        $scope = DataScope::forAttendance($request->user());

        $employees = $scope->employees()
            ->active()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->with(['branch', 'department'])
            ->orderBy('full_name')
            ->paginate($perPage)
            ->withQueryString();

        // employee_id => type_id => angka yang ditampilkan
        $cells = [];

        foreach ($employees as $employee) {
            foreach ($types as $type) {
                $cells[$employee->id][$type->id] = $manual
                    ? ['remaining' => $this->balances->remaining($employee, $type, now())]
                    : [
                        'value' => $this->balances->yearQuota($employee, $type, $year),
                        'custom' => $this->balances->override($employee, $type, $year) !== null,
                    ];
            }
        }

        return view('attendance.leave-balances.index', [
            'types' => $types,
            'employees' => $employees,
            'perPage' => $perPage,
            'cells' => $cells,
            'year' => $year,
            'manual' => $manual,
            'manualSince' => $this->balances->manualSince(),
            'selfEmployeeId' => $request->user()->employee?->id,
            'branches' => $scope->branches(),
            'departments' => $scope->departments(),
            'branchId' => $branchId,
            'departmentId' => $departmentId,
        ]);
    }

    /** Simpan kuota tahunan satu karyawan (aturan per tahun). */
    public function update(Request $request): RedirectResponse
    {
        abort_if($this->balances->manualActive(), 409, 'Saldo manual aktif: ubah saldo dengan tombol Tambah/Kurangi.');

        $year = $this->resolveYear($request->input('year'));
        $employee = $this->employeeInScope($request, $request->integer('employee_id'));
        $types = $this->quotaTypes(activeOnly: false)->keyBy('id');

        foreach ((array) $request->input("quota.{$employee->id}", []) as $typeId => $value) {
            $type = $types->get((int) $typeId);

            if (! $type) {
                continue;
            }

            $default = (int) ($type->default_quota_days ?? 0);
            $entered = $value === '' || $value === null ? $default : (int) $value;
            $before = $this->balances->yearQuota($employee, $type, $year);
            $after = max(0, min(365, $entered));

            if ($before === $after) {
                continue;
            }

            $this->balances->setYearQuota($employee, $type, $year, $after);

            ActivityLogger::log('leave-types', 'updated', "Mengubah kuota {$type->name} {$year} {$employee->full_name}: {$before} → {$after} hari.", $employee, [
                'leave_type_id' => $type->id, 'year' => $year, 'from' => $before, 'to' => $after,
            ]);
        }

        return redirect()
            ->route('attendance.leave-balances.index', $request->only('year', 'branch_id', 'department_id', 'per_page', 'page'))
            ->with('status', "Kuota cuti {$employee->full_name} berhasil disimpan.");
    }

    /** Tambah/kurangi saldo manual satu karyawan, dengan keterangan wajib. */
    public function adjust(Request $request, Employee $employee): RedirectResponse
    {
        abort_unless($this->balances->manualActive(), 409, 'Saldo manual belum aktif.');

        $employee = $this->employeeInScope($request, $employee->id);

        $data = $request->validate([
            'leave_type_id' => ['required', 'integer'],
            'days' => ['required', 'integer', 'between:-365,365', 'not_in:0'],
            'note' => ['required', 'string', 'max:200'],
        ], [
            'days.not_in' => 'Isi jumlah hari yang ditambah (mis. 12) atau dikurangi (mis. -2).',
            'days.required' => 'Isi jumlah hari yang ditambah (mis. 12) atau dikurangi (mis. -2).',
            'note.required' => 'Keterangan wajib diisi, mis. "Jatah cuti 2027".',
        ]);

        $type = $this->quotaTypes(activeOnly: false)->firstWhere('id', (int) $data['leave_type_id']);
        abort_unless($type, 404);

        $days = (int) $data['days'];
        $before = $this->balances->remaining($employee, $type, now());
        $this->balances->adjust($employee, $type, $days, trim($data['note']), $request->user());
        $after = $before + $days;

        $verb = $days > 0 ? 'Menambah' : 'Mengurangi';
        ActivityLogger::log('leave-types', 'updated', "{$verb} saldo {$type->name} {$employee->full_name} ".abs($days)." hari ({$before} → {$after}): {$data['note']}", $employee, [
            'leave_type_id' => $type->id, 'days' => $days, 'from' => $before, 'to' => $after, 'note' => $data['note'],
        ]);

        return redirect()
            ->route('attendance.leave-balances.index', $request->only('branch_id', 'department_id', 'per_page', 'page'))
            ->with('status', "Saldo {$type->name} {$employee->full_name}: {$before} → {$after} hari.");
    }

    /** Riwayat buku saldo satu karyawan: penambahan/pengurangan HR dan cuti terpakai. */
    public function history(Request $request, Employee $employee): View
    {
        $employee = $this->employeeInScope($request, $employee->id, allowSelf: true);
        $types = $this->quotaTypes(activeOnly: false);
        $manual = $this->balances->manualActive();
        $since = $this->balances->period(now())->start;

        $entries = LeaveBalanceEntry::query()
            ->where('employee_id', $employee->id)
            ->with(['leaveType', 'creator'])
            ->get()
            ->map(fn (LeaveBalanceEntry $entry) => [
                // Saldo awal berlaku sejak 1 Januari (cuti sejak itu memotongnya),
                // jadi ditaruh di awal buku walau dicatat saat aktivasi.
                'date' => $entry->kind === LeaveBalanceEntry::KIND_OPENING ? $since : $entry->created_at,
                'order' => $entry->kind === LeaveBalanceEntry::KIND_OPENING ? 0 : 2,
                'seq' => $entry->id,
                'type' => $entry->leaveType,
                'days' => $entry->days,
                'label' => $entry->note,
                'by' => $entry->creator?->name,
                'kind' => $entry->kind,
            ]);

        $leaves = LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->whereIn('leave_type_id', $types->pluck('id'))
            ->holdsQuota()
            ->whereDate('start_date', '>=', $since->toDateString())
            ->with('leaveType')
            ->get()
            ->map(fn (LeaveRequest $leave) => [
                'date' => $leave->start_date,
                'order' => 1,
                'seq' => $leave->id,
                'type' => $leave->leaveType,
                'days' => -$leave->days,
                'label' => 'Cuti '.$leave->start_date->translatedFormat('j M Y').($leave->days > 1 ? ' – '.$leave->end_date->translatedFormat('j M Y') : '')
                    .($leave->status === LeaveRequestStatus::Approved ? '' : ' (menunggu persetujuan)'),
                'by' => null,
                'kind' => 'leave',
            ]);

        // Buku saldo: urut tanggal dari yang terlama, dengan sisa berjalan per jenis cuti.
        $running = [];
        $rows = $entries->concat($leaves)
            ->sortBy(fn (array $row) => $row['date']->format('Y-m-d').'-'.$row['order'].'-'.sprintf('%010d', $row['seq']))
            ->values()
            ->map(function (array $row) use (&$running) {
                $typeId = $row['type']?->id ?? 0;
                $running[$typeId] = ($running[$typeId] ?? 0) + $row['days'];

                return [...$row, 'balance' => $running[$typeId]];
            });

        return view('attendance.leave-balances.history', [
            'employee' => $employee,
            'types' => $types,
            'rows' => $rows,
            'manual' => $manual,
            'since' => $since,
            'manualSince' => $this->balances->manualSince(),
            'balances' => $types->mapWithKeys(fn (LeaveType $type) => [$type->id => $this->balances->remaining($employee, $type, now())]),
        ]);
    }

    /**
     * Halaman aturan saldo: penjelasan saldo manual, pratinjau sisa per karyawan, dan
     * tombol aktifkan/kembalikan. Melihatnya tidak mengubah apa pun.
     */
    public function rule(Request $request): View
    {
        $scope = DataScope::forAttendance($request->user());
        $types = $this->quotaTypes(activeOnly: true);

        $rows = $scope->employees()
            ->active()
            ->with('department')
            ->orderBy('full_name')
            ->get()
            ->map(fn (Employee $employee) => [
                'employee' => $employee,
                'remaining' => $types->mapWithKeys(fn (LeaveType $type) => [$type->id => $this->balances->remaining($employee, $type, now())]),
            ]);

        return view('attendance.leave-balances.rule', [
            'types' => $types,
            'rows' => $rows,
            'since' => $this->balances->manualSince(),
        ]);
    }

    public function activate(Request $request): RedirectResponse
    {
        abort_if($this->balances->manualActive(), 409, 'Saldo manual sudah aktif.');

        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Centang konfirmasi dulu sebelum mengaktifkan.']);

        $since = $this->balances->activateManual($request->user())->toDateString();

        ActivityLogger::log('settings', 'updated', "Mengaktifkan saldo cuti manual (tanpa reset otomatis) mulai {$since}.", null, ['since' => $since]);

        return redirect()
            ->route('attendance.leave-balances.index')
            ->with('status', 'Saldo cuti manual sudah aktif. Angka sisa cuti tidak berubah; mulai sekarang saldo hanya bertambah bila HR menambahkannya.');
    }

    public function deactivate(Request $request): RedirectResponse
    {
        $since = $this->balances->manualSince();
        abort_unless($since, 409, 'Saldo manual belum aktif.');

        $this->balances->deactivateManual();

        ActivityLogger::log('settings', 'updated', 'Mengembalikan saldo cuti ke aturan per tahun kalender.', null, ['since' => $since->toDateString()]);

        return redirect()
            ->route('attendance.leave-balances.rule')
            ->with('status', 'Saldo cuti kembali dihitung per tahun kalender.');
    }

    /**
     * Karyawan dalam cakupan pengguna, dan bukan dirinya sendiri (kecuali sekadar
     * melihat riwayat).
     */
    private function employeeInScope(Request $request, int $employeeId, bool $allowSelf = false): Employee
    {
        $employee = DataScope::forAttendance($request->user())->employees()->whereKey($employeeId)->first();
        abort_unless($employee, 404);

        if (! $allowSelf && $request->user()->employee?->id === $employee->id) {
            throw ValidationException::withMessages(['employee_id' => 'Anda tidak bisa mengubah saldo cuti Anda sendiri.']);
        }

        return $employee;
    }

    private function quotaTypes(bool $activeOnly)
    {
        return LeaveType::query()
            ->when($activeOnly, fn ($q) => $q->where('is_active', true))
            ->where('counts_against_balance', true)
            ->orderBy('name')
            ->get();
    }

    private function resolveYear(?string $value): int
    {
        $year = (int) $value;

        return $year >= 2000 && $year <= 2100 ? $year : (int) now()->year;
    }
}
