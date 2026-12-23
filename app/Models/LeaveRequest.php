<?php

namespace App\Models;

use App\Enums\LeaveRequestStatus;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class LeaveRequest extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'leave_type_id',
        'supervisor_id',
        'start_date',
        'end_date',
        'reason',
        'attachment_path',
        'attachment_name',
        'attachment_mime',
        'attachment_size',
        'status',
        'supervisor_approved_by',
        'supervisor_decided_at',
        'approved_by',
        'decided_at',
        'decision_notes',
        'revised_by',
        'revised_at',
        'revision_note',
        'cancelled_by',
        'cancelled_at',
        'cancel_reason',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'status' => LeaveRequestStatus::class,
            'supervisor_decided_at' => 'datetime',
            'decided_at' => 'datetime',
            'revised_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'attachment_size' => 'integer',
        ];
    }

    /** Disk privat: lampiran hanya boleh keluar lewat rute berotorisasi. */
    public const ATTACHMENT_DISK = 'local';

    /**
     * Batas ukuran lampiran. Disimpan di sini supaya aturan validasi, teks bantuan
     * pada formulir, dan pemeriksaan di browser selalu menyebut angka yang sama —
     * sebelumnya angkanya ditulis ulang di empat tempat dan mudah menyimpang.
     */
    public const ATTACHMENT_MAX_MB = 5;

    /**
     * Sejauh mana karyawan boleh mengisi tanggal mulai ke belakang saat mengajukan
     * sendiri. Sakit atau izin mendadak baru sempat diajukan setelah kejadiannya,
     * jadi pengajuan mandiri tidak bisa dipaksa selalu ke depan. Jendelanya bergulir
     * 30 hari — cukup untuk menyusul kejadian yang belum sempat dicatat, tanpa
     * membuka riwayat lama yang rekap absensinya sudah dipakai.
     */
    public const SELF_BACKDATE_DAYS = 30;

    public function hasAttachment(): bool
    {
        return $this->attachment_path !== null;
    }

    /** Gambar bisa dipratinjau langsung di tab baru; PDF diserahkan ke viewer browser. */
    public function attachmentIsImage(): bool
    {
        return str_starts_with((string) $this->attachment_mime, 'image/');
    }

    public function attachmentSizeLabel(): string
    {
        $bytes = (int) $this->attachment_size;

        return $bytes >= 1048576
            ? round($bytes / 1048576, 1).' MB'
            : max(1, (int) round($bytes / 1024)).' KB';
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'supervisor_id');
    }

    /** HR-level approver (final decision). */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** HR/superadmin yang terakhir mengubah cuti yang sudah disetujui. */
    public function reviser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revised_by');
    }

    /** Pembatal cuti yang sudah disetujui (HR/superadmin). */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function supervisorApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_approved_by');
    }

    /**
     * Approved leave overlapping a date — used by the attendance resolver.
     */
    public function scopeApprovedOn(Builder $query, string $date): void
    {
        $query->where('status', LeaveRequestStatus::Approved->value)
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date);
    }

    /**
     * Requests that still hold quota (approved or in-flight).
     */
    public function scopeHoldsQuota(Builder $query): void
    {
        $query->whereIn('status', [
            LeaveRequestStatus::PendingSupervisor->value,
            LeaveRequestStatus::PendingHr->value,
            LeaveRequestStatus::Approved->value,
        ]);
    }

    /** Jumlah hari yang dihitung, disimpan per instance agar tidak query berulang. */
    private ?int $countedDays = null;

    public function getDaysAttribute(): int
    {
        return $this->countedDays ??= self::countDays($this->employee_id, $this->start_date, $this->end_date);
    }

    /**
     * Hari cuti yang dihitung untuk rentang ini: hari kalender dikurangi hari yang
     * ditandai cuti bersama di jadwal karyawan. Cuti bersama tidak boleh memotong
     * saldo, termasuk ketika jatuh di tengah cuti tahunan yang sudah diajukan.
     */
    public static function countDays(?int $employeeId, DateTimeInterface|string $start, DateTimeInterface|string $end): int
    {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();
        $calendar = (int) $start->diffInDays($end) + 1;

        if (! $employeeId) {
            return $calendar;
        }

        $collective = EmployeeSchedule::query()
            ->where('employee_id', $employeeId)
            ->where('is_collective_leave', true)
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
            ->count();

        return max(0, $calendar - $collective);
    }
}
