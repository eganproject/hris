<x-layouts.app title="Kuota Cuti - {{ config('app.name', 'HRIS') }}" heading="Kuota Cuti">
    <div class="mx-auto max-w-6xl space-y-6">
        <section class="flex flex-col justify-between gap-4 lg:flex-row lg:items-end">
            <div>
                <p class="text-sm font-medium text-gray-500"><a href="{{ route('attendance.leave-types.index') }}" class="hover:text-gray-700">Jenis Cuti</a> · {{ $contractMode ? 'Periode berjalan (per kontrak)' : 'Tahun '.$year }}</p>
                <h1 class="mt-1 text-2xl font-semibold text-gray-950">Kuota Cuti per Karyawan</h1>
                <p class="mt-1 text-sm text-gray-500">
                    @if ($contractMode)
                        Jatah cuti untuk periode yang sedang berjalan tiap karyawan. Saldo kembali penuh saat kontrak baru/perpanjangan dimulai dan tiap 12 bulan sejak mulai kontrak.
                    @else
                        Sesuaikan jatah cuti tahunan tiap karyawan. Kosongkan/samakan dengan default agar mengikuti kuota default.
                    @endif
                </p>
            </div>
            <a href="{{ route('attendance.leave-balances.period') }}" class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 shadow-xs hover:bg-gray-50">Aturan reset saldo</a>
        </section>

        @if (session('status'))
            <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
        @endif

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
            <form method="GET" action="{{ route('attendance.leave-balances.index') }}" class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                @if ($contractMode)
                    <p class="text-sm text-gray-500">Reset per kontrak aktif sejak {{ $contractSince->translatedFormat('j M Y') }}.</p>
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
            {{-- Simpan per karyawan: tiap baris punya form sendiri (input menempel lewat
                 atribut form=""), dan tombolnya baru aktif setelah angka di baris itu
                 diubah. Tidak ada simpan massal, jadi angka yang tidak sengaja tersentuh
                 di baris lain tidak ikut tersimpan. --}}
                <section class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
                    <div class="overflow-x-auto">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Karyawan</th>
                                    @foreach ($types as $type)
                                        <th class="text-center">{{ $type->name }}<br><span class="text-[10px] font-normal normal-case text-gray-400">default {{ $type->default_quota_days ?? 0 }} hari</span></th>
                                    @endforeach
                                    <th class="text-right">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($employees as $employee)
                                    <tr data-quota-row>
                                        <td>
                                            <p class="font-medium text-gray-950">{{ $employee->full_name }}</p>
                                            <p class="mt-0.5 text-xs text-gray-500">{{ $employee->employee_number }} · {{ $employee->department?->name ?? '—' }}</p>
                                            @if ($contractMode)
                                                <p class="mt-0.5 text-xs text-gray-400">Periode {{ $cells[$employee->id]['period']->label() }}</p>
                                            @endif
                                        </td>
                                        @foreach ($types as $type)
                                            @php
                                                $override = $cells[$employee->id][$type->id]['custom'];
                                                $value = $cells[$employee->id][$type->id]['value'];
                                            @endphp
                                            <td class="text-center">
                                                <input type="number" min="0" max="365" form="quota-form-{{ $employee->id }}" data-quota-input data-original="{{ $value }}" name="quota[{{ $employee->id }}][{{ $type->id }}]" value="{{ $value }}" class="w-20 rounded-md border px-2 py-1.5 text-center text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20 {{ $override ? 'border-primary/40 bg-primary-soft' : 'border-gray-300' }}" title="{{ $override ? 'Kuota khusus' : 'Mengikuti default' }}">
                                            </td>
                                        @endforeach
                                        <td class="text-right">
                                            @can('leave-balances.update')
                                                <button type="submit" form="quota-form-{{ $employee->id }}" data-quota-save disabled class="rounded-md bg-primary px-3 py-1.5 text-xs font-semibold text-white shadow-xs transition hover:bg-primary-hover disabled:cursor-not-allowed disabled:opacity-50">Simpan</button>
                                            @endcan
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="{{ $types->count() + 2 }}" class="cell-empty">Tidak ada karyawan pada filter ini.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if ($employees->total() > 0)
                        <div class="flex flex-col gap-3 border-t border-gray-200 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                            <div class="flex items-center gap-3">
                                {{-- Tidak boleh <form> di dalam form Simpan: tag penutupnya menutup form luar lebih awal sehingga tombol Simpan tidak berfungsi. Input di sini menempel ke form terpisah lewat atribut form="". --}}
                                <div class="flex items-center gap-2">
                                    @foreach (request()->except(['per_page', 'page']) as $key => $value)
                                        <input type="hidden" form="balance-per-page-form" name="{{ $key }}" value="{{ $value }}">
                                    @endforeach
                                    <label for="balance_per_page" class="text-xs text-gray-500">Per halaman</label>
                                    <select id="balance_per_page" form="balance-per-page-form" name="per_page" onchange="this.form.submit()" class="rounded-md border border-gray-300 px-2 py-1.5 text-xs shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                                        @foreach ([25, 50, 100, 200] as $option)
                                            <option value="{{ $option }}" @selected(($perPage ?? 50) === $option)>{{ $option }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <span class="text-xs text-gray-500">{{ $employees->firstItem() }}–{{ $employees->lastItem() }} dari {{ number_format($employees->total()) }} karyawan</span>
                            </div>
                            <div>{{ $employees->links() }}</div>
                        </div>
                    @endif
                </section>

                @if ($employees->isNotEmpty())
                    <p class="mt-4 text-xs text-gray-400">Kolom ber-latar menandai kuota khusus (berbeda dari default). Tombol Simpan di tiap baris aktif setelah angka di baris itu diubah, dan hanya menyimpan karyawan tersebut.</p>
                @endif

            @foreach ($employees as $employee)
                <form id="quota-form-{{ $employee->id }}" method="POST" action="{{ route('attendance.leave-balances.update', array_filter(['year' => $year, 'branch_id' => $branchId, 'department_id' => $departmentId, 'per_page' => $perPage, 'page' => $employees->currentPage() > 1 ? $employees->currentPage() : null])) }}" data-confirm-message="Simpan kuota cuti {{ $employee->full_name }}?" data-confirm-approve="Ya, simpan">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="employee_id" value="{{ $employee->id }}">
                </form>
            @endforeach
            <script>
                document.querySelectorAll('[data-quota-row]').forEach((row) => {
                    const inputs = [...row.querySelectorAll('[data-quota-input]')];
                    const button = row.querySelector('[data-quota-save]');
                    const sync = () => {
                        if (button) {
                            button.disabled = ! inputs.some((input) => input.value !== input.dataset.original);
                        }
                    };
                    inputs.forEach((input) => input.addEventListener('input', sync));
                    sync();
                });
            </script>
            <form id="balance-per-page-form" method="GET" action="{{ route('attendance.leave-balances.index') }}"></form>
        @endif
    </div>
</x-layouts.app>
