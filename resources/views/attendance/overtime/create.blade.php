<x-layouts.app title="Buat Lembur - {{ config('app.name', 'HRIS') }}" heading="Buat Lembur">
    <form method="POST" action="{{ route('attendance.overtime.store') }}" class="mx-auto max-w-3xl space-y-6">
        @csrf
        <section class="flex items-center justify-between gap-4">
            <div>
                <h1 class="text-2xl font-semibold text-gray-950">Buat Lembur untuk Karyawan</h1>
                <p class="mt-1 text-sm text-gray-500">Lembur dicatat atas nama karyawan yang dipilih. Karyawan mendapat notifikasi.</p>
            </div>
            <a href="{{ route('attendance.overtime.index') }}" class="rounded-md border border-gray-200 px-4 py-2.5 text-sm font-medium text-gray-700 transition hover:bg-gray-50">Batal</a>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
            <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                <div class="md:col-span-2">
                    <label for="employee_id" class="block text-sm font-medium text-gray-700">Karyawan <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></label>
                    <select id="employee_id" name="employee_id" required class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                        <option value="">— Pilih karyawan —</option>
                        @foreach ($employees as $employee)
                            <option value="{{ $employee->id }}" @selected(old('employee_id') == $employee->id)>{{ $employee->full_name }}{{ $employee->employee_number ? ' · '.$employee->employee_number : '' }} — {{ $employee->manager ? 'atasan: '.$employee->manager->full_name : 'belum ada atasan' }}</option>
                        @endforeach
                    </select>
                    @error('employee_id')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="work_date" class="block text-sm font-medium text-gray-700">Tanggal Lembur <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></label>
                    <input id="work_date" name="work_date" type="date" max="{{ now()->format('Y-m-d') }}" value="{{ old('work_date', now()->format('Y-m-d')) }}" required class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                    @error('work_date')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="start_time" class="block text-sm font-medium text-gray-700">Jam Mulai <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></label>
                        <input id="start_time" name="start_time" type="time" value="{{ old('start_time') }}" required class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                        @error('start_time')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="end_time" class="block text-sm font-medium text-gray-700">Jam Selesai <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></label>
                        <input id="end_time" name="end_time" type="time" value="{{ old('end_time') }}" required class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                        @error('end_time')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                </div>
                <div class="md:col-span-2">
                    <label for="reason" class="block text-sm font-medium text-gray-700">Uraian Pekerjaan <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></label>
                    <textarea id="reason" name="reason" rows="3" maxlength="500" required class="mt-2 block w-full rounded-md border border-gray-300 px-3 py-2.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">{{ old('reason') }}</textarea>
                    @error('reason')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
                <fieldset class="md:col-span-2">
                    <legend class="block text-sm font-medium text-gray-700">Status <span class="field-requirement is-required" aria-label="Wajib diisi">*</span></legend>
                    <div class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <label class="flex cursor-pointer items-start gap-3 rounded-md border border-gray-200 p-3 hover:bg-gray-50">
                            <input type="radio" name="mode" value="approve" required @checked(old('mode') === 'approve') class="mt-1">
                            <span><span class="block text-sm font-medium text-gray-900">Langsung disetujui</span><span class="block text-xs text-gray-500">Langsung masuk rekap lembur, tercatat disetujui HR.</span></span>
                        </label>
                        <label class="flex cursor-pointer items-start gap-3 rounded-md border border-gray-200 p-3 hover:bg-gray-50">
                            <input type="radio" name="mode" value="supervisor" required @checked(old('mode') === 'supervisor') class="mt-1">
                            <span><span class="block text-sm font-medium text-gray-900">Kirim ke atasan</span><span class="block text-xs text-gray-500">Atasan karyawan menyetujui atau menolak seperti pengajuan biasa.</span></span>
                        </label>
                    </div>
                    @error('mode')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                </fieldset>
            </div>
        </section>

        <div class="flex justify-end">
            <button type="submit" class="rounded-md bg-primary px-4 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-primary-hover">Simpan Lembur</button>
        </div>
    </form>
</x-layouts.app>
