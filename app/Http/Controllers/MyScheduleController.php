<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreShiftSwapRequest;
use App\Models\Employee;
use App\Models\ShiftSwapRequest;
use App\Services\ShiftSwapService;
use App\Support\LeaveCalendar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MyScheduleController extends Controller
{
    public function __construct(private readonly ShiftSwapService $swaps) {}

    /** Jumlah baris per halaman pada daftar pengajuan & riwayat. */
    private const PER_PAGE = 15;

    public function index(Request $request): View
    {
        $employee = $this->employee();

        // Dua tab dari satu daftar yang sama. Sebelumnya panel ini hanya memuat
        // pengajuan MILIK SENDIRI: begitu seseorang menyetujui atau menolak permintaan
        // rekannya, permintaan itu lenyap dari layarnya — tidak ada satu pun tempat
        // untuk memeriksa lagi apa yang pernah ia setujui. Sekarang keduanya masuk,
        // dibedakan kolom "Peran".
        $tab = $request->input('tab') === 'riwayat' ? 'riwayat' : 'berjalan';

        $involving = fn () => ShiftSwapRequest::query()->involving($employee->id);

        $swaps = $involving()
            ->when(
                $tab === 'riwayat',
                fn ($query) => $query->whereNotIn('status', ShiftSwapRequest::ACTIVE_STATUSES),
                fn ($query) => $query->whereIn('status', ShiftSwapRequest::ACTIVE_STATUSES),
            )
            ->with(['requester', 'partner', 'reviewer'])
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $windowStart = now()->startOfDay();
        $windowEnd = now()->addDays(14)->startOfDay();

        return view('attendance.my-schedule.index', [
            'employee' => $employee,
            'schedule' => $employee->schedules()
                ->whereDate('work_date', '>=', $windowStart->toDateString())
                ->whereDate('work_date', '<=', $windowEnd->toDateString())
                ->with('shift')
                ->orderBy('work_date')
                ->get(),
            // Cuti/izin yang menyentuh window 14 hari, dari sumber yang sama dengan
            // halaman "Jadwal Saya" agar hari yang sama tidak tampil berbeda.
            'calendar' => LeaveCalendar::for($employee, $windowStart, $windowEnd),
            'tab' => $tab,
            'swaps' => $swaps,
            'activeCount' => $involving()->whereIn('status', ShiftSwapRequest::ACTIVE_STATUSES)->count(),
            'historyCount' => $involving()->whereNotIn('status', ShiftSwapRequest::ACTIVE_STATUSES)->count(),
            'pendingForMe' => $employee->swapRequestsAsPartner()
                ->where('status', ShiftSwapRequest::STATUS_PENDING_PARTNER)
                ->with('requester')
                ->latest('id')
                ->get(),
            // Sebagai atasan: tukar jadwal bawahan yang sudah diterima rekannya.
            'teamPending' => ShiftSwapRequest::query()
                ->where('supervisor_id', $employee->id)
                ->where('status', ShiftSwapRequest::STATUS_PENDING_SUPERVISOR)
                ->with(['requester', 'partner'])
                ->orderBy('requester_date')
                ->get(),
            // Tukar shift hanya antar rekan selokasi & berbagi minimal satu divisi.
            'colleagues' => Employee::query()
                ->active()
                ->where('id', '!=', $employee->id)
                ->when($employee->branch_id, fn ($query) => $query->where('branch_id', $employee->branch_id))
                ->when(
                    $employee->departmentIds() !== [],
                    fn ($query) => $query->whereHas('departments', fn ($q) => $q->whereIn('departments.id', $employee->departmentIds())),
                )
                ->orderBy('full_name')
                ->get(),
            'types' => ShiftSwapRequest::typeLabels(),
        ]);
    }

    public function store(StoreShiftSwapRequest $request): RedirectResponse
    {
        $this->swaps->submit($this->employee(), $request->validated());

        return redirect()->route('my-schedule.index')->with('status', 'Permintaan tukar jadwal terkirim ke rekan.');
    }

    public function respond(ShiftSwapRequest $swap): RedirectResponse
    {
        abort_unless($swap->partner_id === $this->employee()->id && $swap->isPendingPartner(), 403);

        $accept = request()->string('decision')->toString() === 'accept';
        $this->swaps->partnerRespond($swap, $accept);

        return redirect()->route('my-schedule.index')->with('status', self::respondMessage($swap->fresh(), $accept));
    }

    /** Teks setelah rekan menjawab; dipakai juga oleh API aplikasi HP. */
    public static function respondMessage(ShiftSwapRequest $swap, bool $accept): string
    {
        if (! $accept) {
            return 'Anda menolak permintaan tukar.';
        }

        return $swap->isPendingSupervisor()
            ? 'Anda menyetujui, diteruskan ke atasan '.($swap->requester?->full_name ?? 'pengaju').'.'
            : 'Anda menyetujui, diteruskan ke HR.';
    }

    /** Atasan langsung pengaju menyetujui; jadwal langsung diterapkan. */
    public function approve(Request $request, ShiftSwapRequest $swap): RedirectResponse
    {
        $this->authorizeSupervisor($swap);

        $conflicts = $this->swaps->approve($swap, $request->string('decision_notes')->toString() ?: null, 'atasan');

        if ($conflicts !== []) {
            return redirect()->route('my-schedule.index')->with('error', 'Tidak bisa disetujui: '.implode(' ', $conflicts));
        }

        return redirect()->route('my-schedule.index')->with('status', 'Tukar jadwal disetujui & jadwal sudah diperbarui.');
    }

    public function reject(Request $request, ShiftSwapRequest $swap): RedirectResponse
    {
        $this->authorizeSupervisor($swap);

        $this->swaps->reject($swap, $request->string('decision_notes')->toString() ?: null, 'atasan');

        return redirect()->route('my-schedule.index')->with('status', 'Tukar jadwal ditolak.');
    }

    private function authorizeSupervisor(ShiftSwapRequest $swap): void
    {
        $me = $this->employee();

        // Pemisahan wewenang: pihak yang terlibat tidak memutuskan permintaannya sendiri.
        abort_if(in_array($me->id, [$swap->requester_id, $swap->partner_id], true), 403, 'Anda tidak bisa memutuskan tukar jadwal yang melibatkan Anda sendiri.');
        abort_unless($swap->supervisor_id === $me->id && $swap->isPendingSupervisor(), 403);
    }

    public function cancel(ShiftSwapRequest $swap): RedirectResponse
    {
        abort_unless($swap->requester_id === $this->employee()->id && ! $swap->isSettled(), 403);

        $this->swaps->cancel($swap);

        return redirect()->route('my-schedule.index')->with('status', 'Permintaan tukar dibatalkan.');
    }

    private function employee(): Employee
    {
        $employee = auth()->user()->employee;

        abort_unless($employee, 403, 'Akun Anda belum tertaut ke data karyawan.');

        return $employee;
    }
}
