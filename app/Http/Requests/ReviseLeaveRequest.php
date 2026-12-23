<?php

namespace App\Http\Requests;

use App\Models\LeaveRequest;
use App\Support\LeaveGuard;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * HR/superadmin mengubah cuti yang sudah disetujui. Aturannya sama dengan saat
 * membuat pengajuan (tidak beririsan, saldo cukup), dengan pengajuan ini sendiri
 * dikecualikan dari hitungan — harinya akan diganti, bukan ditambah.
 */
class ReviseLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var LeaveRequest $leave */
        $leave = $this->route('leaveRequest');

        // Batas mundur sama dengan saat HR membuat pengajuan (awal bulan lalu), tetapi
        // cuti lama yang memang sudah dimulai sebelum itu tetap boleh dipertahankan.
        $earliest = min(
            now()->subMonthNoOverflow()->startOfMonth()->toDateString(),
            $leave->start_date->toDateString(),
        );

        return [
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'start_date' => ['required', 'date', 'after_or_equal:'.$earliest],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'revision_note' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var LeaveRequest $leave */
            $leave = $this->route('leaveRequest');

            if ($leave->employee) {
                LeaveGuard::check(
                    $validator,
                    $leave->employee,
                    $this->integer('leave_type_id'),
                    $this->input('start_date'),
                    $this->input('end_date'),
                    $leave->id,
                );
            }
        }];
    }

    public function messages(): array
    {
        return [
            'start_date.after_or_equal' => 'Tanggal mulai tidak boleh lebih awal dari awal bulan lalu.',
            'revision_note.required' => 'Tulis alasan perubahan — karyawan dan atasannya akan menerimanya.',
        ];
    }

    public function attributes(): array
    {
        return [
            'leave_type_id' => 'jenis cuti',
            'start_date' => 'tanggal mulai',
            'end_date' => 'tanggal selesai',
            'revision_note' => 'alasan perubahan',
        ];
    }
}
