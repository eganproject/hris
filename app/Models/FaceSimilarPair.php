<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dua karyawan yang wajahnya mirip menurut tablet, tetapi oleh HR dinyatakan
 * orang berbeda saat pendaftaran wajah. Ditinjau di web; tablet memakai selisih
 * yang lebih besar saat absen untuk pasangan ini.
 */
class FaceSimilarPair extends Model
{
    /** @var list<string> */
    protected $fillable = ['employee_id', 'similar_employee_id', 'score', 'tablet_id'];

    protected function casts(): array
    {
        return [
            'score' => 'float',
            'reviewed_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function similarEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'similar_employee_id');
    }

    public function tablet(): BelongsTo
    {
        return $this->belongsTo(AttendanceTablet::class, 'tablet_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Semua pasangan yang melibatkan karyawan ini (di sisi mana pun). */
    public function scopeInvolving(Builder $query, int $employeeId): Builder
    {
        return $query->where(fn ($q) => $q->where('employee_id', $employeeId)->orWhere('similar_employee_id', $employeeId));
    }
}
