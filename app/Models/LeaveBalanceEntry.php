<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu baris buku saldo cuti manual. Ditulis sekali, tidak pernah diubah: koreksi
 * dilakukan dengan baris baru yang berlawanan tanda.
 */
class LeaveBalanceEntry extends Model
{
    public const KIND_OPENING = 'opening';

    public const KIND_ADJUSTMENT = 'adjustment';

    /** @var list<string> */
    protected $fillable = ['employee_id', 'leave_type_id', 'days', 'kind', 'note', 'created_by'];

    protected function casts(): array
    {
        return ['days' => 'integer'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
