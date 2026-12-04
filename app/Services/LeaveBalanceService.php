<?php

namespace App\Services;

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveBalanceEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Models\User;
use App\Support\LeavePeriod;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Saldo cuti per karyawan per jenis cuti.
 *
 * Dua aturan:
 *
 *  - Per tahun kalender (bawaan, perilaku lama): jatah = kuota tahun itu (kuota
 *    khusus karyawan, else default jenis cuti), terpakai = cuti yang mulai tahun itu.
 *
 *  - Saldo manual (setelah diaktifkan pada tanggal X): TIDAK ada reset otomatis.
 *    Jatah = jumlah baris buku saldo (leave_balance_entries): saldo awal = kuota tahun
 *    X saat aktivasi, ditambah/dikurangi HR sesudahnya. Terpakai = semua cuti yang
 *    mulai sejak 1 Januari tahun X. Jadi angka sisa saat aktivasi tidak berubah, dan
 *    sesudahnya saldo hanya bertambah bila HR menambahkannya. Tahun-tahun sebelum
 *    tahun X tetap dihitung per tahun kalender.
 */
class LeaveBalanceService
{
    public const SETTING_MANUAL_SINCE = 'leave.manual_balance_since';

    public function manualSince(): ?CarbonImmutable
    {
        $value = Setting::get(self::SETTING_MANUAL_SINCE);

        return $value ? CarbonImmutable::parse($value)->startOfDay() : null;
    }

    public function manualActive(): bool
    {
        return $this->manualSince() !== null;
    }

    /**
     * Tanggal patokan untuk "tahun X": hari ini bila tahun berjalan, 31 Desember bila
     * tahun lalu, 1 Januari bila tahun depan.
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

    public function period(DateTimeInterface|int $at): LeavePeriod
    {
        $date = is_int($at) ? self::referenceDate($at) : CarbonImmutable::instance($at)->startOfDay();
        $since = $this->manualSince();

        if ($since && $date->year >= $since->year) {
            return new LeavePeriod('manual', CarbonImmutable::create($since->year, 1, 1), null);
        }

        return new LeavePeriod('calendar', CarbonImmutable::create($date->year, 1, 1), CarbonImmutable::create($date->year, 12, 31), $date->year);
    }

    /**
     * Jatah dalam hari. Jenis tanpa kuota mengembalikan 0 (dianggap tak terbatas).
     */
    public function quota(Employee $employee, LeaveType $type, DateTimeInterface|int $at): int
    {
        if (! $type->counts_against_balance) {
            return 0;
        }

        $period = $this->period($at);

        if ($period->isManual()) {
            return (int) LeaveBalanceEntry::query()
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $type->id)
                ->sum('days');
        }

        return $this->yearQuota($employee, $type, $period->legacyYear);
    }

    /** Kuota tahun kalender (aturan lama): kuota khusus karyawan, else default. */
    public function yearQuota(Employee $employee, LeaveType $type, int $year): int
    {
        return $this->override($employee, $type, $year)?->quota_days
            ?? $type->default_quota_days
            ?? 0;
    }

    public function override(Employee $employee, LeaveType $type, int $year): ?LeaveBalance
    {
        return LeaveBalance::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->where('year', $year)
            ->first();
    }

    /**
     * Atur kuota tahunan (aturan per tahun kalender saja). Sama dengan default =
     * baris khusus dibuang, supaya karyawan kembali mengikuti default jenis cuti.
     */
    public function setYearQuota(Employee $employee, LeaveType $type, int $year, int $days): void
    {
        if ($days === (int) ($type->default_quota_days ?? 0)) {
            LeaveBalance::query()
                ->where(['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year])
                ->delete();

            return;
        }

        LeaveBalance::query()->updateOrCreate(
            ['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'year' => $year],
            ['quota_days' => $days],
        );
    }

    /** Tambah (positif) atau kurangi (negatif) saldo manual. */
    public function adjust(Employee $employee, LeaveType $type, int $days, string $note, ?User $actor): LeaveBalanceEntry
    {
        return LeaveBalanceEntry::query()->create([
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'days' => $days,
            'kind' => LeaveBalanceEntry::KIND_ADJUSTMENT,
            'note' => $note,
            'created_by' => $actor?->id,
        ]);
    }

    /**
     * Aktifkan saldo manual hari ini: tiap karyawan aktif mendapat saldo awal sebesar
     * kuota tahun ini, sehingga angka sisanya tidak berubah. Baris saldo awal dari
     * aktivasi sebelumnya (bila pernah dimatikan lalu diaktifkan lagi) diganti.
     */
    public function activateManual(?User $actor): CarbonImmutable
    {
        $since = CarbonImmutable::today();
        $year = $since->year;

        DB::transaction(function () use ($since, $year, $actor) {
            LeaveBalanceEntry::query()->where('kind', LeaveBalanceEntry::KIND_OPENING)->delete();

            $types = LeaveType::query()->where('counts_against_balance', true)->get();

            Employee::query()->active()->orderBy('id')->each(function (Employee $employee) use ($types, $year, $actor) {
                foreach ($types as $type) {
                    LeaveBalanceEntry::query()->create([
                        'employee_id' => $employee->id,
                        'leave_type_id' => $type->id,
                        'days' => $this->yearQuota($employee, $type, $year),
                        'kind' => LeaveBalanceEntry::KIND_OPENING,
                        'note' => "Saldo awal: kuota {$year}",
                        'created_by' => $actor?->id,
                    ]);
                }
            });

            Setting::set(self::SETTING_MANUAL_SINCE, $since->toDateString());
        });

        return $since;
    }

    public function deactivateManual(): void
    {
        Setting::set(self::SETTING_MANUAL_SINCE, '');
    }

    /**
     * Hari yang sudah terpakai — disetujui plus yang masih menunggu, supaya pengajuan
     * yang sedang jalan tidak bisa dipesan dua kali.
     */
    public function used(Employee $employee, LeaveType $type, DateTimeInterface|int $at, ?int $exceptId = null): int
    {
        return $this->sumDays(
            $this->requestsInPeriod($employee, $type, $this->period($at))->holdsQuota()
                ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId)),
        );
    }

    /** Hari cuti yang sudah DISETUJUI (dipakai laporan). */
    public function approvedUsed(Employee $employee, LeaveType $type, DateTimeInterface|int $at): int
    {
        return $this->sumDays(
            $this->requestsInPeriod($employee, $type, $this->period($at))
                ->where('status', LeaveRequestStatus::Approved->value),
        );
    }

    public function remaining(Employee $employee, LeaveType $type, DateTimeInterface|int $at, ?int $exceptId = null): int
    {
        return $this->quota($employee, $type, $at) - $this->used($employee, $type, $at, $exceptId);
    }

    private function requestsInPeriod(Employee $employee, LeaveType $type, LeavePeriod $period)
    {
        return LeaveRequest::query()
            ->where('employee_id', $employee->id)
            ->where('leave_type_id', $type->id)
            ->whereDate('start_date', '>=', $period->start->toDateString())
            ->when($period->end, fn ($q) => $q->whereDate('start_date', '<=', $period->end->toDateString()));
    }

    private function sumDays($query): int
    {
        return (int) $query->get()->sum(fn (LeaveRequest $request) => $request->days);
    }
}
