<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftSwapRequest extends Model
{
    public const STATUS_PENDING_PARTNER = 'pending_partner';

    /** Rekan sudah menerima, menunggu atasan langsung si pengaju. */
    public const STATUS_PENDING_SUPERVISOR = 'pending_supervisor';

    /**
     * Jalan keluar: pengaju tidak punya atasan (atau atasannya adalah rekan
     * tukarnya sendiri), jadi HR yang memutuskan.
     */
    public const STATUS_PENDING_HR = 'pending_hr';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const TYPE_SWAP = 'swap';

    public const TYPE_COVER = 'cover';

    public const TYPE_DAYOFF = 'dayoff';

    /** @var list<string> */
    protected $fillable = [
        'requester_id',
        'requester_date',
        'partner_id',
        'partner_date',
        'type',
        'reason',
        'attachment_path',
        'attachment_name',
        'attachment_mime',
        'attachment_size',
        'status',
        'partner_responded_at',
        'supervisor_id',
        'reviewed_by',
        'decided_at',
        'decision_notes',
    ];

    protected function casts(): array
    {
        return [
            'requester_date' => 'date',
            'partner_date' => 'date',
            'partner_responded_at' => 'datetime',
            'decided_at' => 'datetime',
            'attachment_size' => 'integer',
        ];
    }

    /** Disk privat: bukti hanya boleh keluar lewat rute berotorisasi. */
    public const ATTACHMENT_DISK = 'local';

    /**
     * Batas ukuran bukti. Satu konstanta dipakai aturan validasi, teks bantuan pada
     * formulir, dan pemeriksaan di browser — supaya ketiganya tidak pernah menyebut
     * angka yang berbeda.
     */
    public const ATTACHMENT_MAX_MB = 5;

    public function hasAttachment(): bool
    {
        return $this->attachment_path !== null;
    }

    public function attachmentSizeLabel(): string
    {
        $bytes = (int) $this->attachment_size;

        return $bytes >= 1048576
            ? round($bytes / 1048576, 1).' MB'
            : max(1, (int) round($bytes / 1024)).' KB';
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'requester_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'partner_id');
    }

    /** Atasan langsung pengaju yang diminta memutuskan. */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'supervisor_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPendingPartner(): bool
    {
        return $this->status === self::STATUS_PENDING_PARTNER;
    }

    public function isPendingSupervisor(): bool
    {
        return $this->status === self::STATUS_PENDING_SUPERVISOR;
    }

    /** Rekan sudah menerima; tinggal keputusan atasan (atau HR bila tanpa atasan). */
    public function isAwaitingDecision(): bool
    {
        return in_array($this->status, self::DECISION_STATUSES, true);
    }

    public function isPendingHr(): bool
    {
        return $this->status === self::STATUS_PENDING_HR;
    }

    public function scopePendingHr(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING_HR);
    }

    public function scopeAwaitingDecision(Builder $query): void
    {
        $query->whereIn('status', self::DECISION_STATUSES);
    }

    /** Status setelah rekan menerima: menunggu atasan, atau HR bila tanpa atasan. */
    public const DECISION_STATUSES = [self::STATUS_PENDING_SUPERVISOR, self::STATUS_PENDING_HR];

    /** Status yang masih menunggu keputusan siapa pun. */
    public const ACTIVE_STATUSES = [self::STATUS_PENDING_PARTNER, self::STATUS_PENDING_SUPERVISOR, self::STATUS_PENDING_HR];

    public function isSettled(): bool
    {
        return ! in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    /** Pengajuan yang menyangkut karyawan ini, entah sebagai pengaju atau rekan. */
    public function scopeInvolving(Builder $query, int $employeeId): void
    {
        $query->where(fn (Builder $inner) => $inner
            ->where('requester_id', $employeeId)
            ->orWhere('partner_id', $employeeId));
    }

    public function isCover(): bool
    {
        return $this->type === self::TYPE_COVER;
    }

    public static function typeLabels(): array
    {
        return [
            self::TYPE_SWAP => 'Tukar Shift',
            self::TYPE_COVER => 'Ambil Alih (Cover)',
            self::TYPE_DAYOFF => 'Tukar Hari Libur',
        ];
    }

    public function getTypeLabelAttribute(): string
    {
        return self::typeLabels()[$this->type] ?? $this->type;
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING_PARTNER => 'Menunggu Rekan',
            self::STATUS_PENDING_SUPERVISOR => 'Menunggu Atasan',
            self::STATUS_PENDING_HR => 'Menunggu HR',
            self::STATUS_APPROVED => 'Disetujui',
            self::STATUS_REJECTED => 'Ditolak',
            self::STATUS_CANCELLED => 'Dibatalkan',
            default => $this->status,
        };
    }

    public function getStatusToneAttribute(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING_PARTNER, self::STATUS_PENDING_SUPERVISOR, self::STATUS_PENDING_HR => 'warning',
            self::STATUS_APPROVED => 'success',
            self::STATUS_REJECTED => 'danger',
            self::STATUS_CANCELLED => 'neutral',
            default => 'neutral',
        };
    }
}
