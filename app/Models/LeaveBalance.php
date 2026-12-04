<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveBalance extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'employee_id',
        'leave_type_id',
        'year',
        'period_start',
        'quota_days',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'period_start' => 'date',
            'quota_days' => 'integer',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }
}
