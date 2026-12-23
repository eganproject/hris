<x-layouts.app title="Ubah Cuti/Izin - {{ config('app.name', 'HRIS') }}" heading="Ubah Cuti/Izin">
    <div class="mx-auto max-w-3xl space-y-6">
        <section class="flex items-center justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold text-gray-950">Ubah / Batalkan Cuti</h1>
                <p class="mt-1 text-sm text-gray-500">{{ $leave->employee?->full_name }} · {{ $leave->employee?->employee_number }}</p>
            </div>
            <a href="{{ route('attendance.leave.index') }}" class="rounded-md border border-gray-200 px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50">Kembali</a>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-5 text-sm shadow-sm">
            <div class="flex flex-wrap items-center gap-2">
                <x-status-badge :tone="$leave->status->tone()">{{ $leave->status->label() }}</x-status-badge>
                <span class="font-medium text-gray-950">{{ $leave->leaveType?->name }}</span>
                <span class="text-gray-600">{{ $leave->start_date->format('d M Y') }} – {{ $leave->end_date->format('d M Y') }} ({{ $leave->days }} hari)</span>
            </div>
            <p class="mt-2 text-xs text-gray-500">
                @if ($leave->supervisor) Atasan: {{ $leave->supervisor->full_name }} · @endif
                Disetujui oleh {{ $leave->approver?->name ?? '-' }}@if ($leave->decided_at), {{ $leave->decided_at->format('d M Y H:i') }}@endif
            </p>
            @if ($leave->revised_at)
                <p class="mt-1 text-xs text-gray-500">Terakhir diubah {{ $leave->reviser?->name ?? 'HR' }}, {{ $leave->revised_at->format('d M Y H:i') }}: {{ $leave->revision_note }}</p>
            @endif
        </section>

        <form method="POST" action="{{ route('attendance.leave.update', $leave) }}" class="space-y-4">
            @csrf @method('PUT')
            <section class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
                <h2 class="text-base font-semibold text-gray-950">Ubah cuti</h2>
                <p class="mt-1 text-sm text-gray-500">Status tetap Disetujui. Saldo dan absensi menyesuaikan tanggal yang baru.</p>
                <div class="mt-5 grid grid-cols-1 gap-5 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <label for="leave_type_id" class="block text-sm font-medium text-gray-700">Jenis <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></label>
                        <select id="leave_type_id" name="leave_type_id" required class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                            @foreach ($leaveTypes as $type)
                                <option value="{{ $type->id }}" @selected(old('leave_type_id', $leave->leave_type_id) == $type->id)>{{ $type->name }}</option>
                            @endforeach
                        </select>
                        @error('leave_type_id')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="start_date" class="block text-sm font-medium text-gray-700">Tanggal Mulai <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></label>
                        <input id="start_date" name="start_date" type="date" value="{{ old('start_date', $leave->start_date->format('Y-m-d')) }}" required class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                        @error('start_date')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="end_date" class="block text-sm font-medium text-gray-700">Tanggal Selesai <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></label>
                        <input id="end_date" name="end_date" type="date" value="{{ old('end_date', $leave->end_date->format('Y-m-d')) }}" required class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                        @error('end_date')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div class="md:col-span-2">
                        <label for="reason" class="block text-sm font-medium text-gray-700">Alasan cuti (dari karyawan)</label>
                        <textarea id="reason" name="reason" rows="2" class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">{{ old('reason', $leave->reason) }}</textarea>
                        @error('reason')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div class="md:col-span-2">
                        <label for="revision_note" class="block text-sm font-medium text-gray-700">Alasan perubahan <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></label>
                        <textarea id="revision_note" name="revision_note" rows="2" required placeholder="Mis. karyawan minta digeser karena ada pekerjaan mendesak" class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">{{ old('revision_note') }}</textarea>
                        <p class="mt-1 text-xs text-gray-500">Dikirim ke karyawan dan atasannya.</p>
                        @error('revision_note')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="mt-5 flex justify-end">
                    <button type="submit" class="rounded-md bg-primary px-4 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-primary-hover">Simpan perubahan</button>
                </div>
            </section>
        </form>

        <form id="batal" method="POST" action="{{ route('attendance.leave.cancel', $leave) }}" data-confirm-message="Batalkan cuti {{ $leave->employee?->full_name }} ({{ $leave->start_date->format('d M Y') }} – {{ $leave->end_date->format('d M Y') }})? Saldo dikembalikan dan absensi hari tersebut kembali sesuai data absen." data-confirm-approve="Ya, batalkan cuti">
            @csrf @method('PATCH')
            <section class="rounded-lg border border-red-200 bg-white p-6 shadow-sm">
                <h2 class="text-base font-semibold text-red-700">Batalkan cuti</h2>
                <p class="mt-1 text-sm text-gray-500">Status menjadi Dibatalkan, saldo cuti kembali, dan absensi hari tersebut kembali sesuai data absen.</p>
                <div class="mt-4">
                    <label for="cancel_reason" class="block text-sm font-medium text-gray-700">Alasan pembatalan <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></label>
                    <textarea id="cancel_reason" name="cancel_reason" rows="2" required placeholder="Mis. karyawan membatalkan cutinya" class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">{{ old('cancel_reason') }}</textarea>
                    <p class="mt-1 text-xs text-gray-500">Dikirim ke karyawan dan atasannya.</p>
                    @error('cancel_reason')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
                <div class="mt-5 flex justify-end">
                    <button type="submit" class="rounded-md bg-red-600 px-4 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-red-700">Batalkan cuti</button>
                </div>
            </section>
        </form>
    </div>
</x-layouts.app>
