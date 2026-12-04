<x-layouts.app title="Kuota Cuti - {{ config('app.name', 'HRIS') }}" heading="Kuota Cuti">
    <div class="mx-auto max-w-6xl space-y-6">
        <section class="flex flex-col justify-between gap-4 lg:flex-row lg:items-end">
            <div>
                <p class="text-sm font-medium text-gray-500"><a href="{{ route('attendance.leave-types.index') }}" class="hover:text-gray-700">Jenis Cuti</a> · {{ $manual ? 'Saldo manual' : 'Tahun '.$year }}</p>
                <h1 class="mt-1 text-2xl font-semibold text-gray-950">{{ $manual ? 'Saldo Cuti per Karyawan' : 'Kuota Cuti per Karyawan' }}</h1>
                <p class="mt-1 text-sm text-gray-500">
                    @if ($manual)
                        Saldo tidak reset otomatis. Isi jumlah hari untuk menambah (mis. 12) atau mengurangi (mis. -2), beserta keterangannya.
                    @else
                        Sesuaikan jatah cuti tahunan tiap karyawan. Kosongkan/samakan dengan default agar mengikuti kuota default.
                    @endif
                </p>
            </div>
            <a href="{{ route('attendance.leave-balances.rule') }}" class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 shadow-xs hover:bg-gray-50">Aturan saldo</a>
        </section>

        @if (session('status'))
            <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>
        @endif

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
            <form method="GET" action="{{ route('attendance.leave-balances.index') }}" class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                @if ($manual)
                    <p class="text-sm text-gray-500">Saldo manual aktif sejak {{ $manualSince->translatedFormat('j M Y') }}.</p>
                @else
                    <div class="flex items-center gap-2">
                        <a href="{{ route('attendance.leave-balances.index', array_merge(request()->query(), ['year' => $year - 1])) }}" class="rounded-md border border-gray-200 px-3 py-2 text-sm text-gray-600 hover:bg-gray-50">‹</a>
                        <span class="rounded-md border border-gray-300 px-4 py-2 text-sm font-medium text-gray-800">{{ $year }}</span>
                        <a href="{{ route('attendance.leave-balances.index', array_merge(request()->query(), ['year' => $year + 1])) }}" class="rounded-md border border-gray-200 px-3 py-2 text-sm text-gray-600 hover:bg-gray-50">›</a>
                        <input type="hidden" name="year" value="{{ $year }}">
                    </div>
                @endif
                <div class="flex flex-col gap-2 sm:flex-row">
                    <select name="branch_id" onchange="this.form.submit()" class="rounded-md border border-gray-300 px-3 py-2 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                        <option value="">Semua lokasi</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}" @selected($branchId === $branch->id)>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                    <select name="department_id" onchange="this.form.submit()" class="rounded-md border border-gray-300 px-3 py-2 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                        <option value="">Semua divisi</option>
                        @foreach ($departments as $department)
                            <option value="{{ $department->id }}" @selected($departmentId === $department->id)>{{ $department->name }}</option>
                        @endforeach
                    </select>
                </div>
            </form>
        </section>

        @if ($types->isEmpty())
            <div class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                Belum ada jenis cuti yang "memakai kuota". <a href="{{ route('attendance.leave-types.index') }}" class="font-medium underline">Atur jenis cuti</a> dulu.
            </div>
        @else
            @php
                $canUpdate = auth()->user()->can('leave-balances.update');
                $redirectQuery = array_filter(['year' => $manual ? null : $year, 'branch_id' => $branchId, 'department_id' => $departmentId, 'per_page' => $perPage, 'page' => $employees->currentPage() > 1 ? $employees->currentPage() : null]);
            @endphp
            {{-- Simpan per karyawan: tiap baris punya form sendiri (input menempel lewat
                 atribut form=""), dan tombolnya baru aktif setelah baris itu diisi/diubah.
                 Tidak ada simpan massal, jadi baris lain tidak pernah ikut tersimpan. --}}
            <section class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Karyawan</th>
                                @foreach ($types as $type)
                                    <th class="text-center">{{ $manual ? 'Sisa '.$type->name : $type->name }}@unless ($manual)<br><span class="text-[10px] font-normal normal-case text-gray-400">default {{ $type->default_quota_days ?? 0 }} hari</span>@endunless</th>
                                @endforeach
                                @if ($manual && $canUpdate)
                                    <th>Tambah / kurangi</th>
                                @endif
                                <th class="text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($employees as $employee)
                                @php $isSelf = $selfEmployeeId === $employee->id; @endphp
                                <tr data-quota-row>
                                    <td>
                                        <p class="font-medium text-gray-950">{{ $employee->full_name }}</p>
                                        <p class="mt-0.5 text-xs text-gray-500">{{ $employee->employee_number }} · {{ $employee->department?->name ?? '—' }}</p>
                                    </td>
                                    @foreach ($types as $type)
                                        @php $cell = $cells[$employee->id][$type->id]; @endphp
                                        <td class="text-center">
                                            @if ($manual)
                                                <span class="text-base font-semibold {{ $cell['remaining'] <= 0 ? 'text-red-600' : 'text-gray-950' }}">{{ $cell['remaining'] }}</span> <span class="text-xs text-gray-500">hari</span>
                                            @else
                                                <input type="number" min="0" max="365" form="quota-form-{{ $employee->id }}" data-quota-input data-original="{{ $cell['value'] }}" name="quota[{{ $employee->id }}][{{ $type->id }}]" value="{{ $cell['value'] }}" @disabled($isSelf || ! $canUpdate) class="w-20 rounded-md border px-2 py-1.5 text-center text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20 {{ $cell['custom'] ? 'border-primary/40 bg-primary-soft' : 'border-gray-300' }}" title="{{ $cell['custom'] ? 'Kuota khusus' : 'Mengikuti default' }}">
                                            @endif
                                        </td>
                                    @endforeach
                                    @if ($manual && $canUpdate)
                                        <td>
                                            @if ($isSelf)
                                                <span class="text-xs text-gray-400">Saldo sendiri tidak bisa diubah.</span>
                                            @else
                                                <div class="flex items-center gap-2">
                                                    @if ($types->count() > 1)
<div style="width: 11rem; flex-shrink: 0">
                                                        <select form="quota-form-{{ $employee->id }}" name="leave_type_id" class="rounded-md border border-gray-300 px-2 py-1.5 text-xs shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                                                            @foreach ($types as $type)
                                                                <option value="{{ $type->id }}">{{ $type->name }}</option>
                                                            @endforeach
                                                        </select>
                                                        </div>
                                                    @else
                                                        <input type="hidden" form="quota-form-{{ $employee->id }}" name="leave_type_id" value="{{ $types->first()->id }}">
                                                    @endif
                                                    <input type="number" min="-365" max="365" step="1" form="quota-form-{{ $employee->id }}" name="days" data-adjust-days placeholder="+/- hari" class="w-24 rounded-md border border-gray-300 px-2 py-1.5 text-center text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                                                    <input type="text" maxlength="200" form="quota-form-{{ $employee->id }}" name="note" data-adjust-note placeholder="Keterangan, mis. Jatah 2027" class="w-44 rounded-md border border-gray-300 px-2 py-1.5 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                                                </div>
                                            @endif
                                        </td>
                                    @endif
                                    <td class="whitespace-nowrap text-right">
                                        @if ($canUpdate && ! $isSelf)
                                            <button type="submit" form="quota-form-{{ $employee->id }}" data-quota-save disabled class="rounded-md bg-primary px-3 py-1.5 text-xs font-semibold text-white shadow-xs transition hover:bg-primary-hover disabled:cursor-not-allowed disabled:opacity-50">Simpan</button>
                                        @endif
                                        @if ($manual)
                                            <a href="{{ route('attendance.leave-balances.history', $employee) }}" class="ml-2 text-xs font-medium text-primary hover:underline">Riwayat</a>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="{{ $types->count() + 3 }}" class="cell-empty">Tidak ada karyawan pada filter ini.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if ($employees->total() > 0)
                    <div class="flex flex-col gap-3 border-t border-gray-200 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <div class="flex items-center gap-3">
                            <form method="GET" action="{{ route('attendance.leave-balances.index') }}" class="flex items-center gap-2">
                                @foreach (request()->except(['per_page', 'page']) as $key => $value)
                                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                                @endforeach
                                <label for="balance_per_page" class="text-xs text-gray-500">Per halaman</label>
                                <select id="balance_per_page" name="per_page" onchange="this.form.submit()" class="rounded-md border border-gray-300 px-2 py-1.5 text-xs shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                                    @foreach ([25, 50, 100, 200] as $option)
                                        <option value="{{ $option }}" @selected(($perPage ?? 50) === $option)>{{ $option }}</option>
                                    @endforeach
                                </select>
                            </form>
                            <span class="text-xs text-gray-500">{{ $employees->firstItem() }}–{{ $employees->lastItem() }} dari {{ number_format($employees->total()) }} karyawan</span>
                        </div>
                        <div>{{ $employees->links() }}</div>
                    </div>
                @endif
            </section>

            @if ($employees->isNotEmpty())
                <p class="text-xs text-gray-400">
                    @if ($manual)
                        Tombol Simpan aktif setelah jumlah hari dan keterangan diisi, dan hanya mengubah karyawan di baris itu. Setiap perubahan tercatat di Riwayat dan Log Aktivitas.
                    @else
                        Kolom ber-latar menandai kuota khusus (berbeda dari default). Tombol Simpan di tiap baris aktif setelah angka di baris itu diubah, dan hanya menyimpan karyawan tersebut.
                    @endif
                </p>
            @endif

            @foreach ($employees as $employee)
                @continue($selfEmployeeId === $employee->id)
                @if ($manual)
                    <form id="quota-form-{{ $employee->id }}" method="POST" action="{{ route('attendance.leave-balances.adjust', ['employee' => $employee] + $redirectQuery) }}" data-confirm-message="Ubah saldo cuti {{ $employee->full_name }}?" data-confirm-approve="Ya, simpan">
                        @csrf
                    </form>
                @else
                    <form id="quota-form-{{ $employee->id }}" method="POST" action="{{ route('attendance.leave-balances.update', $redirectQuery) }}" data-confirm-message="Simpan kuota cuti {{ $employee->full_name }}?" data-confirm-approve="Ya, simpan">
                        @csrf
                        @method('PUT')
                        <input type="hidden" name="employee_id" value="{{ $employee->id }}">
                    </form>
                @endif
            @endforeach
            <script>
                document.querySelectorAll('[data-quota-row]').forEach((row) => {
                    const button = row.querySelector('[data-quota-save]');
                    const quotaInputs = [...row.querySelectorAll('[data-quota-input]')];
                    const days = row.querySelector('[data-adjust-days]');
                    const note = row.querySelector('[data-adjust-note]');
                    const sync = () => {
                        if (! button) {
                            return;
                        }
                        button.disabled = days
                            ? ! (days.value !== '' && Number(days.value) !== 0 && note && note.value.trim() !== '')
                            : ! quotaInputs.some((input) => input.value !== input.dataset.original);
                    };
                    [...quotaInputs, days, note].filter(Boolean).forEach((input) => input.addEventListener('input', sync));
                    sync();
                });
            </script>
        @endif
    </div>
</x-layouts.app>
