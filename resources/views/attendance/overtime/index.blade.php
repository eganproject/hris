<x-layouts.app title="Pemantauan Lembur - {{ config('app.name', 'HRIS') }}" heading="Pemantauan Lembur">
    <div class="mx-auto max-w-6xl space-y-6">
        <section class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
            <div class="min-w-0">
                <p class="text-sm font-medium text-gray-500">Lembur · {{ $month->translatedFormat('F Y') }}</p>
                <h1 class="mt-1 text-2xl font-semibold text-gray-950">Pemantauan Lembur</h1>
                <p class="mt-1 text-sm text-gray-500">Lembur diajukan karyawan (atau dibuatkan HR) dan disetujui atasan langsung. Lembur yang disetujui masuk ke rekap.</p>
                @if ($pendingCount > 0)
                    <x-status-badge tone="warning" class="mt-3">{{ $pendingCount }} menunggu atasan</x-status-badge>
                @endif
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                <a href="{{ route('attendance.overtime.recap', ['month' => $month->format('Y-m'), 'branch_id' => $branchId]) }}" class="inline-flex items-center gap-2 whitespace-nowrap rounded-md border border-gray-200 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">
                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M15.5 2A1.5 1.5 0 0 0 14 3.5v13a1.5 1.5 0 0 0 1.5 1.5h1a1.5 1.5 0 0 0 1.5-1.5v-13A1.5 1.5 0 0 0 16.5 2h-1ZM9.5 6A1.5 1.5 0 0 0 8 7.5v9A1.5 1.5 0 0 0 9.5 18h1a1.5 1.5 0 0 0 1.5-1.5v-9A1.5 1.5 0 0 0 10.5 6h-1ZM3.5 10A1.5 1.5 0 0 0 2 11.5v5A1.5 1.5 0 0 0 3.5 18h1A1.5 1.5 0 0 0 6 16.5v-5A1.5 1.5 0 0 0 4.5 10h-1Z"/></svg>
                    Rekap Lembur
                </a>
                <a href="{{ route('attendance.overtime.export', request()->except(['page', 'per_page'])) }}" class="inline-flex items-center gap-2 whitespace-nowrap rounded-md bg-emerald-600 px-3 py-2 text-sm font-medium text-white shadow-xs hover:bg-emerald-700" title="Unduh Excel sesuai bulan & filter yang sedang tampil">
                    <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10.75 2.75a.75.75 0 0 0-1.5 0v8.69L6.53 8.72a.75.75 0 0 0-1.06 1.06l4 4a.75.75 0 0 0 1.06 0l4-4a.75.75 0 1 0-1.06-1.06l-2.72 2.72V2.75Z"/><path d="M3.5 12.75a.75.75 0 0 0-1.5 0v2.5A2.75 2.75 0 0 0 4.75 18h10.5A2.75 2.75 0 0 0 18 15.25v-2.5a.75.75 0 0 0-1.5 0v2.5c0 .69-.56 1.25-1.25 1.25H4.75c-.69 0-1.25-.56-1.25-1.25v-2.5Z"/></svg>
                    Export Excel
                </a>
                @can('overtime.update')
                    <a href="{{ route('attendance.overtime.create') }}" class="inline-flex items-center gap-2 whitespace-nowrap rounded-md bg-primary px-3 py-2 text-sm font-semibold text-white shadow-xs hover:bg-primary-hover">
                        <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10.75 4.75a.75.75 0 0 0-1.5 0v4.5h-4.5a.75.75 0 0 0 0 1.5h4.5v4.5a.75.75 0 0 0 1.5 0v-4.5h4.5a.75.75 0 0 0 0-1.5h-4.5v-4.5Z"/></svg>
                        Buat Lembur
                    </a>
                @endcan
            </div>
        </section>

        @if (session('status'))
            <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
        @endif

        <x-scope-notice :has-no-scope="$hasNoScope" :has-no-team="$hasNoTeam"/>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
            <form method="GET" action="{{ route('attendance.overtime.index') }}" class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-6 lg:items-end">
                <div class="flex items-center gap-2 lg:col-span-2">
                    <a href="{{ route('attendance.overtime.index', array_merge(request()->query(), ['month' => $prevMonth])) }}" class="shrink-0 rounded-md border border-gray-200 px-3 py-2 text-sm text-gray-600 hover:bg-gray-50" title="Bulan sebelumnya">‹</a>
                    <input type="month" name="month" value="{{ $month->format('Y-m') }}" onchange="this.form.submit()" class="min-w-0 flex-1 rounded-md border border-gray-300 px-3 py-2 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                    <a href="{{ route('attendance.overtime.index', array_merge(request()->query(), ['month' => $nextMonth])) }}" class="shrink-0 rounded-md border border-gray-200 px-3 py-2 text-sm text-gray-600 hover:bg-gray-50" title="Bulan berikutnya">›</a>
                </div>
                <select name="status" onchange="this.form.submit()" class="rounded-md border border-gray-300 px-3 py-2 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                    <option value="">Semua status</option>
                    @foreach ($statuses as $value => $label)
                        <option value="{{ $value }}" @selected($status === $value)>{{ $label }}</option>
                    @endforeach
                </select>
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
                <input name="search" value="{{ $search }}" placeholder="Cari nama / NIK" class="rounded-md border border-gray-300 px-3 py-2 text-sm shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
            </form>
        </section>

        <section class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="data-table">
                    <thead><tr><th>Karyawan</th><th>Tanggal</th><th>Jam</th><th>Diajukan</th><th>Disetujui</th><th>Atasan</th><th>Status</th></tr></thead>
                    <tbody>
                        @forelse ($requests as $req)
                            <tr>
                                <td><p class="font-medium text-gray-950">{{ $req->employee?->full_name }}</p><p class="mt-0.5 text-xs text-gray-500">{{ $req->employee?->employee_number }}@if ($req->filed_by) · Dibuat HR{{ $req->filer ? ' ('.$req->filer->name.')' : '' }}@endif</p></td>
                                <td class="text-sm text-gray-700">{{ $req->work_date->translatedFormat('D, d M') }}</td>
                                <td class="text-sm text-gray-600">{{ $req->time_range_label ?? '—' }}</td>
                                <td class="text-sm text-gray-700">{{ intdiv($req->requested_minutes, 60) }}j {{ $req->requested_minutes % 60 }}m</td>
                                <td class="text-sm font-medium text-gray-800">{{ $req->status === 'approved' ? intdiv($req->approved_minutes, 60).'j '.($req->approved_minutes % 60).'m' : '—' }}</td>
                                <td class="text-sm text-gray-600">{{ $req->supervisor?->full_name ?? '—' }}</td>
                                <td><x-status-badge :tone="$req->status_tone">{{ $req->status_label }}</x-status-badge></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="cell-empty">Belum ada pengajuan lembur pada bulan ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($requests->total() > 0)
                <div class="flex flex-col gap-3 border-t border-gray-200 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="flex items-center gap-3">
                        <form method="GET" action="{{ route('attendance.overtime.index') }}" class="flex items-center gap-2">
                            @foreach (request()->except(['per_page', 'page']) as $key => $value)
                                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                            @endforeach
                            <label for="overtime_per_page" class="text-xs text-gray-500">Per halaman</label>
                            <select id="overtime_per_page" name="per_page" onchange="this.form.submit()" class="rounded-md border border-gray-300 px-2 py-1.5 text-xs shadow-xs outline-none focus:border-primary focus:ring-2 focus:ring-primary/20">
                                @foreach ([25, 50, 100, 200] as $option)
                                    <option value="{{ $option }}" @selected(($perPage ?? 50) === $option)>{{ $option }}</option>
                                @endforeach
                            </select>
                        </form>
                        <span class="text-xs text-gray-500">{{ $requests->firstItem() }}–{{ $requests->lastItem() }} dari {{ number_format($requests->total()) }} pengajuan</span>
                    </div>
                    <div>{{ $requests->links() }}</div>
                </div>
            @endif
        </section>
    </div>
</x-layouts.app>
