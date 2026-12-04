<?php

namespace App\Services;

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Support\LeavePeriod;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Saldo cuti per karyawan per jenis cuti.
 *
 * Saldo dihitung per PERIODE (lihat LeavePeriod). Selama aturan "reset per kontrak"
 * belum diaktifkan, periodenya selalu tahun kalender — persis perilaku lama. Setelah
 * diaktifkan pada tanggal X:
 *
 *  - tahun-tahun sebelum tahun X tetap per tahun kalender;
 *  - periode yang sedang berjalan saat X diperpanjang dari 1 Januari tahun X sampai
 *    reset kontrak berikutnya, dengan kuota tahun X — jadi angka sisa hari itu tidak
 *    berubah (kecuali cuti tahun depan yang sudah terlanjur diajukan, yang kini ikut
 *    periode ini);
 *  - sesudahnya, saldo kembali penuh tiap 12 bulan sejak tanggal mulai kontrak dan
 *    setiap kali kontrak baru/perpanjangan dimulai.
 *
 * Tidak ada baris data lama yang diubah oleh aktivasi; yang disimpan hanya tanggal X.
 */
class LeaveBalanceService
{
    public const SETTING_CONTRACT_SINCE = 'leave.contract_period_since';

    /** Tanggal aktivasi tiruan untuk pratinjau; false = baca dari pengaturan. */
    private CarbonImmutable|null|false $sinceOverride = false;

    /** @var array<int, Collection<int, EmployeeContract>> */
    private array $contracts = [];

    /** @var array<int, CarbonImmutable> */
    private array $transitionEnds = [];

    /**
     * Salinan service yang menghitung seolah aturan kontrak aktif sejak $since
     * (null = seolah belum aktif). Dipakai halaman pratinjau sebelum aktivasi.
     */
    public function simulate(?DateTimeInterface $since): self
    {
        $copy = new self;
        $copy->sinceOverride = $since ? CarbonImmutable::instance($since)->startOfDay() : null;
        $copy->contracts = $this->contracts;

        return $copy;
    }

    public function contractModeSince(): ?CarbonImmutable
    {
        if ($this->sinceOverride !== false) {
            return $this->sinceOverride;
        }

        $value = Setting::get(self::SETTING_CONTRACT_SINCE);

        return $value ? CarbonImmutable::parse($value)->startOfDay() : null;
    }

    public function contractModeActive(): bool
    {
        return $this->contractModeSince() !== null;
    }

    /**
     * Tanggal patokan untuk "tahun X": hari ini bila tahun berjalan, 31 Desember bila
     * tahun lalu, 1 Januari bila tahun depan. Dipakai pemanggil lama yang berpikir
     * per tahun (laporan, halaman Kuota Cuti mode kalender).
     */
    public static function referenceDate(int $year): CarbonImmutable
    {
        $today = CarbonImmutable::today();

        return match (true) {
            $year === $today->year => $today,
            $year < $today->year => CarbonImmutable::create($year, 12, 31),
            default => CarbonImmutable::create($year, 1, 1),
        };
    }

    public function period(Employee $employee, DateTimeInterface|int $at): LeavePeriod
    {
        $date = is_int($at) ? self::referenceDate($at) : CarbonImmutable::instance($at)->startOfDay();
        $since = $this->contractModeSince();

        if (! $since || $date->year < $since->year) {
            return $this->calendar($date->year);
        }

        $transitionEnd = $this->transitionEnd($employee, $since);

        if ($date->lte($transitionEnd)) {
            return new LeavePeriod('transition', CarbonImmutable::create($since->year, 1, 1), $transitionEnd, $since->year);
        }

        $floor = $transitionEnd->addDay();
        $contract = $this->contractOn($employee, $date);

        if ($contract) {
            [$start, $end] = $this->contractSlice($contract, $date);

            return new LeavePeriod('contract', $start->max($floor), $end, null, $contract->id);
        }

        // Tanpa kontrak berlaku: sementara per tahun kalender, dipotong oleh periode
        // sebelumnya dan oleh kontrak berikutnya bila sudah tercatat.
        $start = CarbonImmutable::create($date->year, 1, 1)->max($floor);
        $end = CarbonImmutable::create($date->year, 12, 31);
        $next = $this->contractsOf($employee)
            ->first(fn (EmployeeContract $c) => CarbonImmutable::instance($c->start_date)->gt($date));

        if ($next) {
            $end = $end->min(CarbonImmutable::instance($next->start_date)->subDay());
        }

        return new LeavePeriod('gap', $start, $end);
    }

    /**
     * Jatah dalam hari untuk periode yang memuat $at: kuota khusus karyawan, else
     * default jenis cuti. Jenis tanpa kuota mengembalikan 0 (dianggap tak terbatas).
     */
    public function quota(Employee $employee, LeaveType $type, DateTimeInterface|int $at): int
    {
        if (! $type->counts_against_balance) {
            return 0;
        }

        return $this->override($employee, $type, $this->period($employee, $at))?->quota_days
            ?? $type->default_quota_days
            ?? 0;
    }

    /** Baris kuota khusus untuk periode itu, bila ada. */
    public function override(Employee $employee, LeaveType $type, LeavePeriod $period): ?LeaveBalance
    {
        return $this->overrideQuery($employee, $type, $period)->first();
    }

    /**
     * Simpan kuota untuk periode yang memuat $at. Sama dengan default = baris khusus
     * dibuang, supaya karyawan kembali mengikuti default jenis cuti.
     */
    public function setQuota(Employee $employee, LeaveType $type, DateTimeInterface|int $at, int $days): void
    {
        $period = $this->period($employee, $at);
        $default = (int) ($type->default_quota_days ?? 0);

        if ($days === $default) {
            $this->overrideQuery($employee, $type, $period)->delete();

            return;
        }

        LeaveBalance::query()->updateOrCreate(
            [
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'year' => $period->legacyYear ?? $period->start->year,
                'period_start' => $period->legacyYear ? null : $period->start->toDateString(),
            ],
            ['quota_days' => $days],
        );
    }

    /**
     * Hari yang sudah terpakai dalam periode — disetujui plus yang masih menunggu,
     * supaya pengajuan yang sedang jalan tidak bisa dipesan dua kali.
     */
    public function used(Employee $employee, LeaveType $type, DateTimeInterface|int $at, ?int $exceptId = null): int
    {
        return $this->sumDays(
            $this->requestsInPeriod($employee, $type, $this->period($employee, $at))->holdsQuota()
                ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId)),
        );
    }

    /** Hari cuti yang sudah DISETUJUI dalam periode (dipakai laporan). */
    public function approvedUsed(Employee $employee, LeaveType $type, DateTimeInterface|int $at): int
    {
        return $this->sumDays(
            $this->requestsInPeriod($employee, $type, $this->period($employee, $at))
                ->where('status', LeaveRequestStatus::Approved->value),
        );
    }

    public function remaining(Employee $employee, LeaveType $type, DateTimeInterface|int $at, ?int $exceptId = null): int
    {
        return $this->quota($employee, $type, $at) - $this->used($employee, $type, $at, $exceptId);
    }

    /** Kontrak yang berlaku pada tanggal itu (yang mulai paling akhir bila bertindihan). */
    public function contractOn(Employee $employee, DateTimeInterface $date): ?EmployeeContract
    {
        $day = CarbonImmutable::instance($date)->startOfDay();

        return $this->contractsOf($employee)
            ->filter(fn (EmployeeContract $c) => CarbonImmutable::instance($c->start_date)->lte($day)
                && ($c->end_date === null || CarbonImmutable::instance($c->end_date)->gte($day)))
            ->last();
    }

    private function calendar(int $year): LeavePeriod
    {
        return new LeavePeriod('calendar', CarbonImmutable::create($year, 1, 1), CarbonImmutable::create($year, 12, 31), $year);
    }

    /**
     * Akhir periode peralihan: akhir potongan-12-bulan kontrak yang berlaku pada hari
     * aktivasi. Tanpa kontrak saat itu, peralihan berakhir 31 Desember tahun aktivasi.
     */
    private function transitionEnd(Employee $employee, CarbonImmutable $since): CarbonImmutable
    {
        $key = $employee->id;

        if (! isset($this->transitionEnds[$key])) {
            $contract = $this->contractOn($employee, $since);

            if ($contract) {
                $this->transitionEnds[$key] = $this->contractSlice($contract, $since)[1];
            } else {
                // Belum berkontrak saat aktivasi (mis. karyawan baru yang kontraknya
                // mulai akhir tahun): peralihan berhenti sehari sebelum kontrak itu,
                // supaya kontraknya langsung memulai periode penuh 12 bulan.
                $end = CarbonImmutable::create($since->year, 12, 31);
                $next = $this->contractsOf($employee)
                    ->first(fn (EmployeeContract $c) => CarbonImmutable::instance($c->start_date)->gt($since));

                if ($next && CarbonImmutable::instance($next->start_date)->lte($end)) {
                    $end = CarbonImmutable::instance($next->start_date)->subDay();
                }

                $this->transitionEnds[$key] = $end;
            }
        }

        return $this->transitionEnds[$key];
    }

    /**
     * Potongan 12 bulan kontrak yang memuat $date.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function contractSlice(EmployeeContract $contract, CarbonImmutable $date): array
    {
        $start = CarbonImmutable::instance($contract->start_date)->startOfDay();
        $years = (int) floor($start->diffInYears($date));
        $sliceStart = $start->addYearsNoOverflow($years);

        if ($sliceStart->gt($date)) {
            $sliceStart = $start->addYearsNoOverflow(--$years);
        }

        $sliceEnd = $start->addYearsNoOverflow($years + 1)->subDay();

        if ($contract->end_date !== null) {
            $sliceEnd = $sliceEnd->min(CarbonImmutable::instance($contract->end_date)->startOfDay());
        }

        return [$sliceStart, $sliceEnd];
    }

    /** @return Collection<int, EmployeeContract> urut tanggal mulai, tanpa yang dibatalkan */
    private function contractsOf(Employee $employee): Collection
    {
        return $this->contracts[$employee->id] ??= $employee->contracts()
            ->whereNotNull('start_date')
            ->where('status', '!=', 'cancelled')
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();
    }

    private function overrideQuery(Employee $employee, LeaveType $type, LeavePeriod $period)
    {
        return LeaveBalance::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->when(
                $period->legacyYear,
                fn ($q) => $q->where('year', $period->legacyYear)->whereNull('period_start'),
                fn ($q) => $q->whereDate('period_start', $period->start->toDateString()),
            );
    }

    private function requestsInPeriod(Employee $employee, LeaveType $type, LeavePeriod $period)
    {
        return LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->whereDate('start_date', '>=', $period->start->toDateString())
            ->whereDate('start_date', '<=', $period->end->toDateString());
    }

    private function sumDays($query): int
    {
        return (int) $query->get()->sum(fn (LeaveRequest $request) => $request->days);
    }
}
