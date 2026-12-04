<?php

namespace App\Http\Controllers;

use App\Actions\DeactivateExpiredContracts;
use App\Exports\EmployeesExport;
use App\Exports\EmployeeTemplateExport;
use App\Http\Requests\EmployeeRequest;
use App\Http\Requests\ResignEmployeeRequest;
use App\Imports\EmployeesImport;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\JobPosition;
use App\Models\LeaveType;
use App\Models\SchedulePattern;
use App\Models\User;
use App\Services\LeaveBalanceService;
use App\Services\OfficeHoursTransition;
use App\Services\PunchIngestionService;
use App\Support\ActivityLogger;
use App\Support\DataScope;
use App\Support\ImportErrorStore;
use App\Support\LeaveReport;
use App\Support\RoleGuard;
use App\Support\UploadMessages;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class EmployeeManagementController extends Controller
{
    public function __construct(private readonly OfficeHoursTransition $officeHours) {}

    /**
     * Penyaring daftar karyawan. Satu daftar dipakai bersama halaman daftar dan
     * export, supaya file yang diunduh selalu berisi baris yang sama dengan layar.
     */
    private const LIST_FILTERS = [
        'search', 'branch_id', 'department_id', 'job_position_id',
        'role_id', 'status', 'exit_reason', 'contract',
        'office_hours', 'schedule',
    ];

    /** Pilihan penyaring "Jam Kerja" — nilainya juga dibaca Employee::matchingFilters. */
    private const OFFICE_HOURS_OPTIONS = [
        'yes' => 'Ikut jam kantor',
        'no' => 'Dijadwalkan / shift',
    ];

    /**
     * Pilihan penyaring "Jadwal Bulan Ini". Hanya satu nilai untuk saat ini: yang
     * dicari HR adalah siapa yang belum terjadwal, bukan siapa yang sudah.
     */
    private const SCHEDULE_OPTIONS = [
        'none' => 'Belum ada jadwal',
    ];

    public function index(Request $request): View
    {
        $this->deactivateExpiredContractsDaily();

        $user = $request->user();
        $filters = $request->only(self::LIST_FILTERS);
        $perPage = min(max((int) $request->input('per_page', 15), 10), 100);

        // Shared filtering so the summary cards always reflect the same dataset the
        // table shows. Applied to a fresh query for each card count. The scope comes
        // first: the filters can only narrow it further, never widen it.
        $applyFilters = fn (Builder $query): Builder => $query
            ->visibleTo($user)
            ->matchingFilters($filters);

        $employees = $applyFilters(
            Employee::query()
                ->with(['branch', 'departments', 'jobPosition', 'currentContract', 'latestContract'])
                // Lets each row decide whether "Hapus" may be offered at all.
                ->withHistoryFlags()
        )
            ->latest('join_date')
            ->paginate($perPage)
            ->withQueryString();

        return view('employees.index', [
            'employees' => $employees,
            'branches' => $this->scopedBranches($user),
            'departments' => $this->scopedDepartments($user),
            'jobPositions' => JobPosition::query()->where('is_active', true)->orderBy('name')->get(),
            'roles' => Role::query()->where('guard_name', 'web')->orderBy('name')->get(),
            'hasNoScope' => $user->hasNoDataScope(User::SCOPE_BYPASS_EMPLOYEES),
            'summary' => [
                'total' => $applyFilters(Employee::query())->count(),
                'active' => $applyFilters(Employee::query())->active()->count(),
                'inactive' => $applyFilters(Employee::query())->where('employment_status', 'inactive')->count(),
                'locations' => (int) $applyFilters(Employee::query())->whereNotNull('branch_id')->distinct()->count('branch_id'),
                'expiring_contracts' => EmployeeContract::query()->expiringWithin(30)
                    ->whereIn('employee_id', $applyFilters(Employee::query())->select('id'))->count(),
            ],
            'filters' => $filters,
            'perPage' => $perPage,
            // Feeds the bulk "ikut jam kantor" panel.
            'officePatterns' => $this->officePatterns(),
            'statuses' => Employee::employmentStatusLabels(),
            'exitReasons' => Employee::exitReasonLabels(),
            'officeHoursOptions' => self::OFFICE_HOURS_OPTIONS,
            'scheduleOptions' => self::SCHEDULE_OPTIONS,
            'contractTypes' => ['PKWT', 'PKWTT', 'Probation', 'Internship'],
        ]);
    }

    /**
     * A user may only act on employees inside their data scope — route-model binding
     * would otherwise hand them anyone whose id they can guess.
     */
    private function authorizeScope(Employee $employee): void
    {
        abort_unless($employee->isVisibleTo(auth()->user()), 403);
    }

    /**
     * Someone with no scope at all sees nobody, so they also cannot add anybody —
     * the record would land outside their own view.
     */
    private function abortIfNoScope(): void
    {
        abort_if(
            auth()->user()->hasNoDataScope(User::SCOPE_BYPASS_EMPLOYEES),
            403,
            'Cakupan akses Anda belum diatur. Hubungi admin untuk menetapkan lokasi kerja / divisi Anda.',
        );
    }

    /**
     * @return Collection<int, Branch>
     */
    private function scopedBranches(User $user)
    {
        $branchIds = $user->seesAllData(User::SCOPE_BYPASS_EMPLOYEES) ? [] : $user->accessBranchIds();

        return Branch::query()
            ->where('is_active', true)
            ->when($branchIds !== [], fn ($query) => $query->whereIn('id', $branchIds))
            ->orderBy('city')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, Department>
     */
    private function scopedDepartments(User $user)
    {
        $departmentIds = $user->seesAllData(User::SCOPE_BYPASS_EMPLOYEES) ? [] : $user->accessDepartmentIds();

        return Department::query()
            ->where('is_active', true)
            ->when($departmentIds !== [], fn ($query) => $query->whereIn('id', $departmentIds))
            ->orderBy('name')
            ->get();
    }

    public function create(): View
    {
        $this->abortIfNoScope();

        return view('employees.create', $this->formOptions());
    }

    public function store(EmployeeRequest $request): RedirectResponse
    {
        $this->abortIfNoScope();

        DB::transaction(function () use ($request) {
            $employee = Employee::query()->create($this->employeePayload($request));
            $this->syncDepartments($request, $employee);

            $contract = $employee->contracts()->create($this->contractPayload($request));
            $this->syncContractDocument($contract, $request->file('contract_document'));
            $this->syncLoginAccount($request, $employee);
            $this->syncMachinePins($employee, $request->validated('machine_pins', []));
            $this->syncLeaveBalances($employee, $request->input('leave_balance', []), $request->input('leave_balance_original', []));

            $employee->recordEvent('joined', 'Bergabung sebagai karyawan.', $employee->join_date);
            $employee->recordEvent(
                'contract_created',
                "Kontrak {$contract->contract_number} ({$contract->contract_type}) dibuat.",
                $contract->start_date,
                ['contract_number' => $contract->contract_number],
            );

            // Created straight as Nonaktif: run the exit flow so the reason/date are
            // recorded and the contract is closed, consistent with the edit form.
            if ($request->validated('employment_status') === 'inactive') {
                $exitDate = $request->date('exit_date')->startOfDay();

                $employee->markAsExited(
                    $request->validated('exit_reason'),
                    $exitDate,
                    $request->validated('exit_notes'),
                );

                $employee->recordEvent(
                    'exited',
                    'Dibuat dengan status keluar — '.($employee->exit_reason_label ?? $employee->exit_reason).'.',
                    $exitDate,
                    ['exit_reason' => $employee->exit_reason],
                );
            }
        });

        return redirect()
            ->route('employees.index')
            ->with('status', 'Data karyawan berhasil dibuat.');
    }

    /**
     * Download the blank .xlsx import template (data sheet + instructions sheet).
     */
    public function importTemplate(): BinaryFileResponse
    {
        return Excel::download(new EmployeeTemplateExport, 'template-import-karyawan.xlsx');
    }

    /**
     * Export the employee list (honouring the current filters) to .xlsx.
     */
    public function export(Request $request): BinaryFileResponse
    {
        // The export must never be a way around the scope the list applies.
        return Excel::download(
            new EmployeesExport($request->only(self::LIST_FILTERS), $request->user()),
            'data-karyawan-'.now()->format('Y-m-d').'.xlsx',
        );
    }

    /**
     * Import employees from the filled-in .xlsx/.csv template. Validation is
     * all-or-nothing: if any row is invalid, nothing is saved and the row-level
     * errors are flashed back so the import modal can show them.
     */
    public function import(Request $request): RedirectResponse
    {
        $request->validate(
            ['file' => UploadMessages::excelRules()],
            UploadMessages::excel(),
            ['file' => 'file Excel'],
        );

        $this->abortIfNoScope();

        $user = $request->user();
        $unrestricted = $user->seesAllData(User::SCOPE_BYPASS_EMPLOYEES);

        // A scoped importer can only file people into the locations/divisions they
        // already have access to (and cannot create new ones through the import).
        $allowedBranches = $unrestricted || $user->accessBranchIds() === []
            ? null
            : $this->scopedBranches($user)->map(fn (Branch $branch) => strtolower(trim($branch->name)))->values()->all();

        $allowedDepartments = $unrestricted || $user->accessDepartmentIds() === []
            ? null
            : $this->scopedDepartments($user)->map(fn (Department $department) => strtolower(trim($department->name)))->values()->all();

        $import = new EmployeesImport($allowedBranches, $allowedDepartments, $user);

        try {
            Excel::import($import, $request->file('file'));
        } catch (\Throwable $exception) {
            report($exception);

            return back()->with('import_errors', ['Gagal membaca file. Pastikan file sesuai template. ('.$exception->getMessage().')']);
        }

        if ($import->errors() !== []) {
            $token = ImportErrorStore::put($request->file('file'), $import->rowErrors());

            return back()
                ->with('import_errors', $import->errors())
                ->with('import_error_token', $token);
        }

        return redirect()
            ->route('employees.index')
            ->with('status', "Berhasil mengimpor {$import->imported()} data karyawan.");
    }

    /**
     * Download a copy of the just-uploaded file annotated with the import errors:
     * offending cells highlighted, a per-row "Kesalahan" column, plus a sheet
     * listing every problem and the column it belongs to.
     */
    public function importErrors(string $token): BinaryFileResponse
    {
        return ImportErrorStore::download($token);
    }

    public function show(Request $request, Employee $employee, LeaveReport $leaveReport): View
    {
        $this->authorizeScope($employee);

        // Sisa cuti tahun berjalan, dihitung sama dengan Rekap Cuti. Tautan ke riwayat
        // hanya ditawarkan kepada yang memang boleh membuka Detail Cuti — halaman itu
        // punya izin dan cakupan (garis atasan) sendiri, dan tautan yang berujung 403
        // lebih buruk daripada tidak ada tautan.
        $leaveYear = (int) now()->year;
        $user = $request->user();

        $employee->load([
            'branch',
            'department',
            'departments',
            'jobPosition',
            'user.roles',
            'contracts' => fn ($query) => $query->latest('start_date'),
            'events' => fn ($query) => $query->latest('occurred_at')->latest('id'),
            'events.causer',
            'deviceMappings.device.branch',
        ]);

        return view('employees.show', [
            'employee' => $employee,
            'contractTypes' => ['PKWT', 'PKWTT', 'Probation', 'Internship'],
            'leaveYear' => $leaveYear,
            'leaveSummary' => $leaveReport->employeeHistory($employee, $leaveYear)['balances'],
            'canOpenLeaveDetail' => $user->can('reports.leave.view') && DataScope::forTeam($user)->allows($employee),
        ]);
    }

    public function edit(Employee $employee): View
    {
        $this->authorizeScope($employee);

        $employee->load('currentContract', 'user.roles', 'deviceMappings.device', 'leaveBalances', 'departments');

        return view('employees.edit', [
            'employee' => $employee,
            ...$this->formOptions($employee),
        ]);
    }

    public function update(EmployeeRequest $request, Employee $employee): RedirectResponse
    {
        $this->authorizeScope($employee);

        $oldPhotoPath = $employee->photo_path;
        $wasActive = ! $employee->isInactive();
        $desiredStatus = $request->validated('employment_status');

        // Dibaca sebelum tersimpan: hanya PERPINDAHAN ke jam kantor yang membereskan
        // penjadwalan lama. Menyimpan ulang formulir orang yang memang sudah jam
        // kantor tidak boleh diam-diam menghapus jadwal, karena tombolnya tidak
        // disentuh pada penyimpanan itu.
        $wasFollowingOfficeHours = (bool) $employee->follows_office_hours;
        $officeHoursCleanup = ['assignments' => 0, 'days' => 0];

        // Exit and reactivation are now driven by the "Status Kepegawaian" field:
        // Aktif → Nonaktif runs the exit flow; Nonaktif → Aktif reactivates.
        $isExitViaEdit = $wasActive && $desiredStatus === 'inactive';
        $isReactivateViaEdit = ! $wasActive && $desiredStatus === 'active';

        // Diperiksa sebelum apa pun tersimpan: menonaktifkan orang yang masih memegang
        // aset perusahaan membuat barangnya kehilangan penanggung jawab sekaligus
        // menghilangkannya dari daftar karyawan aktif — dua hal yang bersama-sama
        // membuatnya tidak pernah tertagih.
        if ($isExitViaEdit && $blocked = $this->assetsStillHeld($employee)) {
            return back()->withInput()->with('error', $blocked);
        }

        DB::transaction(function () use ($request, $employee, $isExitViaEdit, $isReactivateViaEdit, $wasFollowingOfficeHours, &$officeHoursCleanup) {
            $employee->update($this->employeePayload($request));
            $this->syncDepartments($request, $employee);

            // Baru sekarang ikut jam kantor: hentikan penugasan pola yang tersisa dan
            // buang jadwal ke depan yang sudah terlanjur dibuat, supaya pola jam
            // kantornya benar-benar berlaku dan bukan cuma jadi label.
            if ($employee->follows_office_hours && ! $wasFollowingOfficeHours) {
                $officeHoursCleanup = $this->officeHours->apply([$employee]);
            }

            // A plain edit keeps working on the contract already stored (active, or the
            // most recent one for an employee whose contract has ended/expired) so its
            // details are corrected in place. Only a reactivation starts a fresh
            // contract, leaving the closed one intact as history.
            $contract = $isReactivateViaEdit
                ? $employee->contracts()->make()
                : ($employee->editableContract() ?? $employee->contracts()->make());

            $contract->fill($this->contractPayload($request));
            $contract->save();

            $this->syncContractDocument(
                $contract,
                $request->file('contract_document'),
                $request->boolean('contract_document_remove'),
            );

            $this->syncLoginAccount($request, $employee);
            $this->syncMachinePins($employee, $request->validated('machine_pins', []));
            $this->syncLeaveBalances($employee, $request->input('leave_balance', []), $request->input('leave_balance_original', []));

            // Status set to Nonaktif: process the exit here (record reason/date and
            // close the current contract) so the user stays on the edit form.
            if ($isExitViaEdit) {
                $exitDate = $request->date('exit_date')->startOfDay();

                $employee->markAsExited(
                    $request->validated('exit_reason'),
                    $exitDate,
                    $request->validated('exit_notes'),
                );

                $employee->recordEvent(
                    'exited',
                    'Diproses keluar saat edit — '.($employee->exit_reason_label ?? $employee->exit_reason).'.',
                    $exitDate,
                    ['exit_reason' => $employee->exit_reason],
                );
            } elseif ($isReactivateViaEdit) {
                // Ensure the reactivated employee has a valid active contract.
                $contract->forceFill(['status' => 'active'])->save();

                $employee->reactivate();

                $employee->recordEvent(
                    'reactivated',
                    "Diaktifkan kembali saat edit dengan kontrak {$contract->contract_number}.",
                    now(),
                    ['contract_number' => $contract->contract_number],
                );
            }
        });

        if ($request->hasFile('photo') && $oldPhotoPath && $oldPhotoPath !== $employee->photo_path) {
            Storage::disk('public')->delete($oldPhotoPath);
        }

        return redirect()
            ->route('employees.index')
            ->with('status', match (true) {
                $isExitViaEdit => 'Data karyawan diperbarui dan status akhir (keluar) berhasil diproses.',
                $isReactivateViaEdit => 'Data karyawan diperbarui dan karyawan berhasil diaktifkan kembali.',
                default => 'Data karyawan berhasil diperbarui.',
            }.$this->officeHoursCleanupNote($officeHoursCleanup));
    }

    /**
     * Kalimat tambahan yang menyebut apa saja yang ikut dibereskan saat seseorang
     * dipindah ke jam kantor. Penghentian penugasan dan penghapusan jadwal terjadi di
     * luar layar, jadi angkanya harus dilaporkan — bukan disimpan diam-diam.
     *
     * @param  array{assignments: int, days: int}  $cleanup
     */
    private function officeHoursCleanupNote(array $cleanup): string
    {
        if ($cleanup['assignments'] === 0 && $cleanup['days'] === 0) {
            return '';
        }

        $parts = [];

        if ($cleanup['assignments'] > 0) {
            $parts[] = "{$cleanup['assignments']} penugasan pola dihentikan";
        }

        if ($cleanup['days'] > 0) {
            $parts[] = "{$cleanup['days']} hari jadwal ke depan dibersihkan";
        }

        return ' '.implode(' dan ', $parts).' karena kini ikut jam kantor.';
    }

    /**
     * Deleting an employee cascades away their attendance, punches, schedules, leave
     * and overtime — history that payroll and audits rely on. So it is only allowed
     * while the record is still "empty"; anyone who has worked here is exited
     * (Nonaktif) instead.
     */
    public function destroy(Employee $employee): RedirectResponse
    {
        $this->authorizeScope($employee);

        if ($employee->hasOperationalHistory()) {
            return redirect()
                ->route('employees.index')
                ->with('bulk_error', "{$employee->full_name} sudah memiliki riwayat absensi/jadwal/cuti, jadi tidak bisa dihapus. Gunakan Proses Keluar (Nonaktif) agar riwayatnya tetap tersimpan.");
        }

        $employee->delete();

        return redirect()
            ->route('employees.index')
            ->with('status', 'Data karyawan berhasil dihapus.');
    }

    public function resign(ResignEmployeeRequest $request, Employee $employee): RedirectResponse
    {
        $this->authorizeScope($employee);

        if ($blocked = $this->assetsStillHeld($employee)) {
            return back()->with('error', $blocked);
        }

        DB::transaction(function () use ($request, $employee) {
            $employee->loadMissing('currentContract', 'user');

            $exitDate = $request->date('exit_date')->startOfDay();

            $employee->markAsExited(
                $request->validated('exit_reason'),
                $exitDate,
                $request->validated('exit_notes'),
            );

            $employee->recordEvent(
                'exited',
                'Diproses keluar — '.($employee->exit_reason_label ?? $employee->exit_reason).'.',
                $exitDate,
                ['exit_reason' => $employee->exit_reason],
            );
        });

        return redirect()
            ->route('employees.index')
            ->with('status', 'Status akhir karyawan berhasil diperbarui.');
    }

    public function renewContract(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorizeScope($employee);

        $wasInactive = $employee->isInactive();

        $validator = Validator::make($request->all(), [
            'contract_number' => ['required', 'string', 'max:100', 'unique:employee_contracts,contract_number'],
            'contract_type' => ['required', 'string', Rule::in(['PKWT', 'PKWTT', 'Probation', 'Internship'])],
            'start_date' => ['required', 'date'],
            'end_date' => [Rule::requiredIf(fn () => $request->input('contract_type') !== 'PKWTT'), 'nullable', 'date', 'after_or_equal:start_date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'contract_document' => ['nullable', 'file', 'mimes:pdf', 'max:'.(EmployeeContract::DOCUMENT_MAX_MB * 1024)],
        ], [
            'end_date.required' => 'Tanggal selesai kontrak wajib diisi untuk jenis kontrak selain PKWTT.',
            ...UploadMessages::pdf('contract_document', EmployeeContract::DOCUMENT_MAX_MB, 'Dokumen kontrak'),
        ]);

        if ($validator->fails()) {
            // Flash the employee so the list page can re-open the right modal with errors.
            return back()
                ->withErrors($validator)
                ->withInput()
                ->with('renew_employee', [
                    'id' => $employee->id,
                    'name' => $employee->full_name,
                    'mode' => $wasInactive ? 'reactivate' : 'renew',
                ]);
        }

        $validated = $validator->validated();

        $document = $request->file('contract_document');

        DB::transaction(function () use ($validated, $employee, $wasInactive, $document) {
            $employee->loadMissing('currentContract', 'user');

            // Renewing a contract for someone who has left = rehire: reactivate them
            // (exit details are cleared; the timeline keeps the history).
            if ($wasInactive) {
                $employee->reactivate();
            }

            $previous = $employee->currentContract;

            if ($previous) {
                $previous->forceFill(['status' => 'renewed'])->save();
            }

            $new = $employee->contracts()->create([
                'contract_number' => $validated['contract_number'],
                'contract_type' => $validated['contract_type'],
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'] ?? null,
                'status' => 'active',
                'notes' => $validated['notes'] ?? null,
            ]);

            // Dokumen menempel pada kontrak barunya; kontrak lama tetap memegang
            // dokumennya sendiri sebagai riwayat.
            $this->syncContractDocument($new, $document);

            if ($wasInactive) {
                $employee->recordEvent(
                    'reactivated',
                    "Diaktifkan kembali dengan kontrak baru {$new->contract_number}.",
                    $new->start_date,
                    ['to' => $new->contract_number],
                );
            } else {
                $employee->recordEvent(
                    'contract_renewed',
                    $previous
                        ? "Kontrak diperpanjang dari {$previous->contract_number} ke {$new->contract_number}."
                        : "Kontrak {$new->contract_number} dibuat.",
                    $new->start_date,
                    ['from' => $previous?->contract_number, 'to' => $new->contract_number],
                );
            }
        });

        return redirect()
            ->to($request->boolean('from_list') ? route('employees.index') : route('employees.show', $employee))
            ->with('status', $wasInactive
                ? 'Karyawan berhasil diaktifkan kembali dengan kontrak baru.'
                : 'Kontrak berhasil diperpanjang.');
    }

    /**
     * Bulk "proses keluar". The list page walks the checklisted employees one by one
     * (a per-employee wizard) and posts an entry per employee, so each may have its
     * own reason/date/notes. Already-exited rows (or an exit date before the join
     * date) are skipped.
     */
    public function bulkExit(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
            'entries.*.exit_reason' => ['required', 'string', Rule::in(array_keys(Employee::exitReasonLabels()))],
            'entries.*.exit_date' => ['required', 'date', 'before_or_equal:today'],
            'entries.*.exit_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return back()->with('bulk_error', $validator->errors()->first());
        }

        $entries = $validator->validated()['entries'];
        // Out-of-scope ids simply do not resolve, so they are skipped like any other
        // ineligible row instead of being acted on.
        $employees = Employee::query()
            ->whereIn('id', collect($entries)->pluck('employee_id'))
            ->visibleTo($request->user())
            ->get()
            ->keyBy('id');
        $processed = 0;
        $skipped = 0;

        DB::transaction(function () use ($entries, $employees, &$processed, &$skipped) {
            foreach ($entries as $entry) {
                $employee = $employees->get((int) $entry['employee_id']);
                $exitDate = Carbon::parse($entry['exit_date'])->startOfDay();

                if (! $employee || $employee->isInactive() || ($employee->join_date && $exitDate->lt($employee->join_date))) {
                    $skipped++;

                    continue;
                }

                // Baris yang masih memegang aset dilewati, bukan menggagalkan seluruh
                // proses massal: satu orang yang belum mengembalikan laptop tidak boleh
                // menahan puluhan proses keluar lain yang sudah beres.
                if ($employee->openAssetCount() > 0) {
                    $skipped++;

                    continue;
                }

                $employee->loadMissing('currentContract', 'user');
                $employee->markAsExited($entry['exit_reason'], $exitDate, $entry['exit_notes'] ?? null);

                $employee->recordEvent(
                    'exited',
                    'Diproses keluar (massal) — '.($employee->exit_reason_label ?? $employee->exit_reason).'.',
                    $exitDate,
                    ['exit_reason' => $employee->exit_reason],
                );

                $processed++;
            }
        });

        return redirect()
            ->route('employees.index')
            ->with('status', "Proses keluar massal: {$processed} karyawan diproses"
                .($skipped > 0 ? ", {$skipped} dilewati (sudah keluar / tanggal tidak valid)" : '').'.');
    }

    /**
     * Bulk "perpanjang kontrak", filled per employee by the list-page wizard. Each
     * entry carries its own (unique) contract number and terms; uniqueness is checked
     * across the batch and against existing contracts before anything is saved.
     * Employees who have left are reactivated (rehired), mirroring the single-row flow.
     */
    public function bulkRenew(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
            'entries.*.contract_number' => ['required', 'string', 'max:100'],
            'entries.*.contract_type' => ['required', 'string', Rule::in(['PKWT', 'PKWTT', 'Probation', 'Internship'])],
            'entries.*.start_date' => ['required', 'date'],
            'entries.*.end_date' => ['nullable', 'date'],
            'entries.*.notes' => ['nullable', 'string', 'max:1000'],
            // Opsional, dan berbeda per karyawan: wizard-nya memang mengumpulkan data
            // satu per satu, jadi tiap entri boleh membawa dokumennya sendiri.
            'entries.*.contract_document' => ['nullable', 'file', 'mimes:pdf', 'max:'.(EmployeeContract::DOCUMENT_MAX_MB * 1024)],
        ], [
            ...UploadMessages::pdf('entries.*.contract_document', EmployeeContract::DOCUMENT_MAX_MB, 'Dokumen kontrak'),
        ]);

        if ($validator->fails()) {
            return back()->with('bulk_error', $validator->errors()->first());
        }

        $entries = $validator->validated()['entries'];

        // Per-entry business rules (end date requirement/order).
        foreach ($entries as $entry) {
            if ($entry['contract_type'] !== 'PKWTT' && empty($entry['end_date'])) {
                return back()->with('bulk_error', "Kontrak \"{$entry['contract_number']}\": tanggal selesai wajib diisi untuk jenis selain PKWTT.");
            }

            if (! empty($entry['end_date']) && $entry['end_date'] < $entry['start_date']) {
                return back()->with('bulk_error', "Kontrak \"{$entry['contract_number']}\": tanggal selesai tidak boleh sebelum tanggal mulai.");
            }
        }

        // Contract numbers must be unique within the batch and against existing rows.
        $numbers = collect($entries)->pluck('contract_number');
        $clash = $numbers->duplicates()->first()
            ?? EmployeeContract::query()->whereIn('contract_number', $numbers->all())->value('contract_number');

        if ($clash) {
            return back()->with('bulk_error', "Nomor kontrak \"{$clash}\" duplikat atau sudah dipakai. Pastikan setiap karyawan memakai nomor unik.");
        }

        // Out-of-scope ids simply do not resolve, so they are skipped like any other
        // ineligible row instead of being acted on.
        $employees = Employee::query()
            ->whereIn('id', collect($entries)->pluck('employee_id'))
            ->visibleTo($request->user())
            ->get()
            ->keyBy('id');
        $processed = 0;

        DB::transaction(function () use ($entries, $employees, &$processed) {
            foreach ($entries as $entry) {
                $employee = $employees->get((int) $entry['employee_id']);

                if (! $employee) {
                    continue;
                }

                $wasInactive = $employee->isInactive();
                $employee->loadMissing('currentContract');

                if ($wasInactive) {
                    $employee->reactivate();
                }

                $previous = $employee->currentContract;

                if ($previous) {
                    $previous->forceFill(['status' => 'renewed'])->save();
                }

                $type = $entry['contract_type'];
                $new = $employee->contracts()->create([
                    'contract_number' => $entry['contract_number'],
                    'contract_type' => $type,
                    'start_date' => $entry['start_date'],
                    'end_date' => $type === 'PKWTT' ? null : ($entry['end_date'] ?? null),
                    'status' => 'active',
                    'notes' => $entry['notes'] ?? null,
                ]);

                // Dokumen menempel pada kontrak baru milik karyawan ini saja.
                $this->syncContractDocument($new, $entry['contract_document'] ?? null);

                $employee->recordEvent(
                    $wasInactive ? 'reactivated' : 'contract_renewed',
                    $wasInactive
                        ? "Diaktifkan kembali dengan kontrak baru {$new->contract_number} (massal)."
                        : ($previous
                            ? "Kontrak diperpanjang dari {$previous->contract_number} ke {$new->contract_number} (massal)."
                            : "Kontrak {$new->contract_number} dibuat (massal)."),
                    $new->start_date,
                    ['from' => $previous?->contract_number, 'to' => $new->contract_number],
                );

                $processed++;
            }
        });

        return redirect()
            ->route('employees.index')
            ->with('status', "Perpanjang kontrak massal: {$processed} karyawan diproses.");
    }

    /**
     * Bulk delete the checklisted employees. Anyone who already has operational
     * history is skipped rather than silently wiped — see destroy().
     */
    public function bulkDestroy(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', 'exists:employees,id'],
        ], [], ['employee_ids' => 'karyawan terpilih']);

        if ($validator->fails()) {
            return back()->with('bulk_error', $validator->errors()->first());
        }

        $employees = Employee::query()
            ->whereIn('id', $validator->validated()['employee_ids'])
            ->visibleTo($request->user())
            ->withHistoryFlags()
            ->get();

        $count = 0;
        /** @var list<string> $skipped */
        $skipped = [];

        DB::transaction(function () use ($employees, &$count, &$skipped) {
            foreach ($employees as $employee) {
                if ($employee->hasOperationalHistory()) {
                    $skipped[] = $employee->full_name;

                    continue;
                }

                $employee->delete();
                $count++;
            }
        });

        $redirect = redirect()->route('employees.index');

        if ($skipped !== []) {
            $redirect->with('bulk_error', count($skipped).' karyawan dilewati karena sudah punya riwayat absensi/jadwal/cuti ('.implode(', ', $skipped).'). Gunakan Proses Keluar (Nonaktif) untuk mereka.');
        }

        return $redirect->with('status', "{$count} karyawan berhasil dihapus.");
    }

    /**
     * Bulk toggle "Ikuti jam kantor" for the checklisted employees. Marked employees
     * follow the default office pattern without being scheduled; unmarking hands them
     * back to manual scheduling. Out-of-scope ids simply don't resolve and are skipped.
     */
    public function bulkOfficeHours(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'employee_ids' => ['required', 'array', 'min:1'],
            'employee_ids.*' => ['integer', 'exists:employees,id'],
            'follows' => ['required', 'boolean'],
            'office_pattern_id' => [
                'nullable',
                'integer',
                // deleted_at ikut dicek: Rule::exists menembak tabel langsung, jadi pola
                // yang sudah diarsipkan masih akan lolos kalau tidak disebut di sini.
                Rule::exists('schedule_patterns', 'id')->where('is_active', true)->where('is_office_pattern', true)->whereNull('deleted_at'),
            ],
        ], [
            'office_pattern_id.exists' => 'Pola jam kantor yang dipilih tidak tersedia. Daftarkan dulu polanya di menu Pengaturan.',
        ], ['employee_ids' => 'karyawan terpilih']);

        if ($validator->fails()) {
            return back()->with('bulk_error', $validator->errors()->first());
        }

        $follows = $request->boolean('follows');

        // Mengembalikan ke penjadwalan manual selalu mengosongkan polanya; menandai
        // tanpa memilih pola berarti "ikut pola default global".
        $patternId = $follows ? ($validator->validated()['office_pattern_id'] ?? null) : null;

        // Diambil sebagai model dulu, bukan langsung di-update massal: pembersihan di
        // bawah butuh karyawannya satu per satu, dan id di luar cakupan pengguna harus
        // gugur di sini juga supaya tidak ikut dibereskan.
        $employees = Employee::query()
            ->whereIn('id', $validator->validated()['employee_ids'])
            ->visibleTo($request->user())
            ->get();

        $updated = $employees->count();

        // Satu transaksi: penandaan dan pembersihannya harus jadi atau gagal bersama,
        // karena setengah jalan berarti orangnya berlabel jam kantor tapi jadwal
        // lamanya masih menang — persis keadaan yang mau dihilangkan.
        $cleanup = DB::transaction(function () use ($employees, $follows, $patternId) {
            Employee::query()
                ->whereIn('id', $employees->modelKeys())
                ->update(['follows_office_hours' => $follows, 'office_pattern_id' => $patternId]);

            if (! $follows) {
                return ['assignments' => 0, 'days' => 0];
            }

            // Update massal tidak menyentuh model yang sudah di tangan, dan pembersihan
            // menghitung ulang absensi lewat model itu — dengan atribut basi, resolver
            // masih mengira orangnya bukan karyawan jam kantor dan mengabaikan polanya.
            //
            // Berbeda dari formulir edit, aksi ini tidak melakukan apa pun selain
            // menekan tombolnya, jadi pembersihan berlaku untuk semua yang dicentang —
            // termasuk yang sudah bertanda jam kantor tapi masih menyisakan
            // penjadwalan lama.
            return $this->officeHours->apply($employees->fresh());
        });

        $pattern = $patternId ? SchedulePattern::query()->find($patternId) : null;

        // Mass update tidak memicu event model, jadi aksi massal harus mencatat
        // dirinya sendiri — kalau tidak, perubahan pada banyak orang sekaligus justru
        // yang paling tidak berjejak.
        ActivityLogger::log(
            'employees',
            'updated',
            $follows
                ? "Menandai {$updated} karyawan mengikuti jam kantor (".($pattern ? "pola {$pattern->name}" : 'pola default').').'.$this->officeHoursCleanupNote($cleanup)
                : "Mengembalikan {$updated} karyawan ke penjadwalan manual.",
            null,
            [
                'karyawan' => $employees->pluck('full_name')->all(),
                'ikut_jam_kantor' => $follows,
                'pola' => $pattern?->name,
                'penugasan_dihentikan' => $cleanup['assignments'],
                'hari_jadwal_dibersihkan' => $cleanup['days'],
            ],
        );

        return redirect()
            ->route('employees.index')
            ->with('status', $follows
                ? "{$updated} karyawan ditandai mengikuti jam kantor (".($pattern ? "pola {$pattern->name}" : 'pola default').').'.$this->officeHoursCleanupNote($cleanup)
                : "{$updated} karyawan dikembalikan ke penjadwalan manual.");
    }

    /**
     * Auto-deactivate employees with an expired contract, at most once per day so it
     * runs during normal usage even when no scheduler/cron is configured.
     */
    private function deactivateExpiredContractsDaily(): void
    {
        $key = 'employees:auto-deactivate:'.now()->toDateString();

        if (! Cache::add($key, true, now()->endOfDay())) {
            return;
        }

        try {
            app(DeactivateExpiredContracts::class)->run();
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Pola yang boleh dipilih untuk karyawan "ikut jam kantor" — didaftarkan di
     * Pengaturan. Dipakai form tambah/ubah karyawan dan panel aksi massal.
     */
    private function officePatterns(?Employee $employee = null)
    {
        $patterns = SchedulePattern::query()->officeCandidates()->orderBy('name')->get(['id', 'name', 'type']);

        // Pola yang sedang dipakai karyawan ini harus tetap ada di daftar walau sudah
        // dicabut dari kandidat atau diarsipkan. Tanpa itu pilihannya jatuh ke "ikuti
        // pola default", dan sekali simpan orangnya pindah pola tanpa diminta.
        $current = $employee?->office_pattern_id;

        if ($current && ! $patterns->contains('id', $current)) {
            $missing = SchedulePattern::withTrashed()->find($current, ['id', 'name', 'type', 'deleted_at']);

            if ($missing) {
                $patterns->push($missing);
            }
        }

        return $patterns;
    }

    private function formOptions(?Employee $employee = null): array
    {
        $user = auth()->user();
        $unrestricted = $user->seesAllData(User::SCOPE_BYPASS_EMPLOYEES);
        $branchIds = $unrestricted ? [] : $user->accessBranchIds();
        $departmentIds = $unrestricted ? [] : $user->accessDepartmentIds();

        // The placement pickers only offer what the user is allowed to manage, so an
        // employee can never be filed outside their scope by accident.
        $branches = Branch::query()
            ->with(['activeDepartments' => fn ($query) => $query->where('departments.is_active', true)->orderBy('name')])
            ->where('is_active', true)
            ->when($branchIds !== [], fn ($query) => $query->whereIn('id', $branchIds))
            ->orderBy('city')
            ->orderBy('name')
            ->get();
        $departments = Department::query()
            ->with(['activeJobPositions' => fn ($query) => $query->where('job_positions.is_active', true)->orderBy('name')])
            ->where('is_active', true)
            ->when($departmentIds !== [], fn ($query) => $query->whereIn('id', $departmentIds))
            ->orderBy('name')
            ->get();

        return [
            'branches' => $branches,
            'departments' => $departments,
            'jobPositions' => JobPosition::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(),
            'placementCatalog' => [
                'branches' => $branches->mapWithKeys(fn (Branch $branch) => [
                    $branch->id => $branch->activeDepartments->pluck('id')->values(),
                ]),
                'departments' => $departments->mapWithKeys(fn (Department $department) => [
                    $department->id => $department->activeJobPositions->pluck('id')->values(),
                ]),
            ],
            // Hanya role yang boleh diberikan pengguna ini (RoleGuard), ditambah role yang
            // sudah terpasang supaya pilihannya tetap tampil apa adanya.
            'roles' => RoleGuard::assignableRoles($user)
                ->merge($employee?->user?->roles ?? [])
                ->unique('id')
                ->sortBy('name')
                ->values(),
            'leaveTypes' => LeaveType::query()->where('is_active', true)->where('counts_against_balance', true)->orderBy('name')->get(),
            // Atasan langsung: yang ditawarkan adalah karyawan aktif — ditambah atasan
            // yang memang sudah tercatat untuk orang ini sekalipun ia sudah keluar.
            // Tanpa pengecualian itu pilihannya tidak ada di daftar, <select> jatuh ke
            // "— Tidak ada —", dan sekadar membuka lalu menyimpan formulir diam-diam
            // menghapus atasannya.
            'managers' => Employee::query()
                ->visibleTo($user)
                ->where(fn ($query) => $query
                    ->active()
                    ->when($employee?->manager_id, fn ($q, $managerId) => $q->orWhere('employees.id', $managerId)))
                ->orderBy('full_name')
                ->get(['id', 'full_name', 'employee_number']),
            'devices' => Device::query()->with('branch')->orderBy('name')->get(),
            'officePatterns' => $this->officePatterns($employee),
            'statuses' => Employee::employmentStatusLabels(),
            'exitReasons' => Employee::exitReasonLabels(),
            'contractTypes' => ['PKWT', 'PKWTT', 'Probation', 'Internship'],
            'contractStatuses' => EmployeeContract::statusLabels(),
            'closingContractStatuses' => EmployeeContract::closingStatuses(),
        ];
    }

    /**
     * Sync the employee's fingerprint-machine PIN mappings from the form. Each row is
     * a device (null = any machine) + PIN. Assigning a PIN also back-fills punches
     * already received under it (see PunchIngestionService); removed rows are deleted.
     *
     * @param  array<int, array{device_id?: mixed, machine_user_id?: mixed}>  $rows
     */
    private function syncMachinePins(Employee $employee, array $rows): void
    {
        $ingestion = app(PunchIngestionService::class);
        $kept = [];

        foreach ($rows as $row) {
            $pin = trim((string) ($row['machine_user_id'] ?? ''));

            if ($pin === '') {
                continue;
            }

            $deviceId = ($row['device_id'] ?? null) ?: null;
            $device = $deviceId ? Device::find($deviceId) : null;

            $ingestion->assignPin($employee, $device, $pin);
            $kept[] = (int) $deviceId.'|'.$pin;
        }

        // Drop mappings the user removed from the form.
        foreach ($employee->deviceMappings()->get() as $mapping) {
            if (! in_array((int) $mapping->device_id.'|'.$mapping->machine_user_id, $kept, true)) {
                $mapping->delete();
            }
        }
    }

    /**
     * Simpan kuota cuti tahun ini per jenis cuti. Sama dengan layar Kuota Cuti: baris
     * khusus hanya disimpan bila berbeda dari default jenis cuti, dan hanya kolom yang
     * angkanya diubah dari saat formulir dibuka.
     *
     * Tidak menyimpan apa pun saat saldo manual aktif (saldo diubah lewat Kuota Cuti,
     * dengan keterangan), atau bila karyawan ini adalah pengguna itu sendiri.
     *
     * @param  array<int|string, mixed>  $balances  leaveTypeId => quota
     * @param  array<int|string, mixed>  $originals  leaveTypeId => quota saat formulir dibuka
     */
    private function syncLeaveBalances(Employee $employee, array $balances, array $originals = []): void
    {
        $service = app(LeaveBalanceService::class);

        if ($balances === [] || $service->manualActive() || auth()->user()?->employee?->id === $employee->id) {
            return;
        }

        $types = LeaveType::query()
            ->where('counts_against_balance', true)
            ->get()
            ->keyBy('id');

        foreach ($balances as $typeId => $value) {
            $type = $types->get((int) $typeId);

            if (! $type) {
                continue;
            }

            $default = (int) ($type->default_quota_days ?? 0);
            $entered = ($value === '' || $value === null) ? $default : (int) $value;

            if (array_key_exists($typeId, $originals) && (string) $originals[$typeId] === (string) $entered) {
                continue;
            }

            $service->setYearQuota($employee, $type, (int) now()->year, max(0, min(365, $entered)));
        }
    }

    /**
     * Divisi karyawan disimpan di pivot sebagai himpunan setara. Tidak ada divisi
     * utama; department_id sekadar denormalisasi (salah satu divisi) untuk pembacaan
     * nilai-tunggal lama — selalu diambil dari divisi pertama.
     */
    private function syncDepartments(EmployeeRequest $request, Employee $employee): void
    {
        $employee->departments()->sync($this->divisionIds($request));
    }

    /**
     * @return list<int>
     */
    private function divisionIds(EmployeeRequest $request): array
    {
        return collect($request->validated('department_ids', []))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function employeePayload(EmployeeRequest $request): array
    {
        $payload = $request->safe()->only([
            'branch_id',
            'job_position_id',
            'manager_id',
            'full_name',
            'email',
            'phone',
            'identity_number',
            'birth_date',
            'join_date',
            'employment_status',
            'address',
        ]);

        // department_id = salah satu divisi (yang pertama), untuk pembacaan lama.
        $payload['department_id'] = $this->divisionIds($request)[0] ?? null;

        // Checkbox: absen kalau tidak dicentang, jadi selalu tetapkan eksplisit.
        $payload['follows_office_hours'] = $request->boolean('follows_office_hours');

        // Pilihan pola hanya berarti saat karyawannya ikut jam kantor; dikosongkan
        // saat toggle mati agar tidak diam-diam hidup lagi kalau nanti dinyalakan.
        $payload['office_pattern_id'] = $payload['follows_office_hours']
            ? ($request->validated('office_pattern_id') ?: null)
            : null;

        if ($request->hasFile('photo')) {
            $payload['photo_path'] = $request->file('photo')->store('employees/photos', 'public');
        }

        return $payload;
    }

    /**
     * Pasang, ganti, atau lepas dokumen kontrak.
     *
     * Dipanggil setelah kontraknya tersimpan, bukan lewat contractPayload(): berkas
     * disimpan per karyawan, dan pada pembuatan karyawan baru id-nya belum ada saat
     * payload disusun. Tanpa berkas baru dan tanpa permintaan hapus, dokumen yang
     * sudah ada sengaja dibiarkan — menyimpan ulang formulir tidak boleh menghapus
     * kontrak yang sudah diunggah hanya karena kolom berkasnya kosong.
     */
    private function syncContractDocument(EmployeeContract $contract, ?UploadedFile $file, bool $remove = false): void
    {
        if (! $file && ! $remove) {
            return;
        }

        // Berkas lama dibuang lebih dulu, baik saat diganti maupun saat dilepas, agar
        // disk tidak menyimpan berkas yatim yang tak bisa dijangkau rute mana pun.
        $contract->deleteDocumentFile();

        $contract->forceFill($file
            ? EmployeeContract::documentColumnsFor($file, $contract->employee_id)
            : EmployeeContract::emptyDocumentColumns()
        )->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function contractPayload(EmployeeRequest $request): array
    {
        return [
            'contract_number' => $request->validated('contract_number'),
            'contract_type' => $request->validated('contract_type'),
            'start_date' => $request->validated('contract_start_date'),
            'end_date' => $request->validated('contract_end_date'),
            'status' => $request->validated('contract_status'),
            'notes' => $request->validated('contract_notes'),
        ];
    }

    private function syncLoginAccount(EmployeeRequest $request, Employee $employee): void
    {
        if (! $request->filled('email')) {
            return;
        }

        $employee->loadMissing('jobPosition.defaultRole', 'user.roles');

        $chosenRole = Role::query()->find($request->validated('login_role_id'));
        $user = $employee->user;

        if (! $user && ! $request->filled('login_password')) {
            return;
        }

        // Akun baru memakai role pilihan, atau role default jabatan. Akun yang sudah
        // ada hanya diganti role-nya bila memang dipilih role lain di form — kalau
        // tidak, menyimpan form (yang hanya menampilkan role pertama) menghapus
        // role tambahan yang diatur di Kontrol Akses.
        $role = $user
            ? ($chosenRole && ! $user->roles->contains('id', $chosenRole->id) ? $chosenRole : null)
            : ($chosenRole ?: $employee->jobPosition?->defaultRole);

        $user ??= new User;

        $user->fill([
            'name' => $employee->full_name,
            'email' => $request->validated('email'),
        ]);

        if ($request->filled('login_password')) {
            $user->password = $request->validated('login_password');
        }

        $user->save();

        $employee->forceFill(['user_id' => $user->id])->save();

        if ($role) {
            $user->syncRoles([$role->name]);
        }
    }

    /**
     * Kalimat penolakan bila karyawan masih memegang aset perusahaan — atau null bila
     * ia memang sudah tidak memegang apa-apa.
     */
    private function assetsStillHeld(Employee $employee): ?string
    {
        $count = $employee->openAssetCount();

        if ($count === 0) {
            return null;
        }

        return "{$employee->full_name} masih tercatat memegang {$count} aset perusahaan. "
            .'Catat dulu pengembaliannya di menu Aset sebelum memproses keluar, agar barangnya tidak kehilangan penanggung jawab.';
    }
}
