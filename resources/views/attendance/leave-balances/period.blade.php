<x-layouts.app title="Aturan Reset Saldo Cuti - {{ config('app.name', 'HRIS') }}" heading="Kuota Cuti">
    <div class="mx-auto max-w-6xl space-y-6">
        <section>
            <p class="text-sm font-medium text-gray-500"><a href="{{ route('attendance.leave-balances.index') }}" class="hover:text-gray-700">Kuota Cuti</a> · Aturan reset saldo</p>
            <h1 class="mt-1 text-2xl font-semibold text-gray-950">Reset Saldo Cuti per Kontrak</h1>
        </section>

        @if (session('status'))
            <div class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{{ session('status') }}</div>
        @endif
        @if ($errors->any())
            <div class="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $errors->first() }}</div>
        @endif

        <section class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
            @if ($since)
                <p class="text-sm font-semibold text-emerald-700">Aktif sejak {{ $since->translatedFormat('j F Y') }}</p>
            @else
                <p class="text-sm font-semibold text-gray-700">Saat ini: saldo cuti direset tiap 1 Januari (per tahun kalender).</p>
            @endif
            <p class="mt-3 text-sm text-gray-600">Dengan aturan per kontrak:</p>
            <ul class="mt-2 list-disc pl-5 text-sm text-gray-600">
                <li>Saldo kembali penuh saat <span class="font-medium">kontrak baru atau perpanjangan</span> dimulai.</li>
                <li>Untuk karyawan tetap (PKWTT) dan kontrak lebih dari 1 tahun, saldo kembali penuh <span class="font-medium">tiap 12 bulan sejak tanggal mulai kontrak</span>.</li>
                <li>Periode yang sedang berjalan saat diaktifkan <span class="font-medium">tidak berubah angkanya</span>: dihitung dari 1 Januari tahun ini dengan kuota tahun ini, dan baru kembali penuh pada reset kontrak berikutnya. Tidak ada lagi reset tanggal 1 Januari.</li>
                <li>Data pengajuan, persetujuan, dan absensi lama tidak diubah. Aturan ini bisa dikembalikan ke per tahun kalender kapan saja.</li>
            </ul>
        </section>

        <section class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
                <p class="text-xs text-gray-500">Karyawan aktif</p>
                <p class="mt-1 text-2xl font-semibold text-gray-950">{{ number_format($summary['total']) }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
                <p class="text-xs text-gray-500">Sisa cuti {{ $since ? 'berbeda dari aturan tahunan' : 'akan berubah' }}</p>
                <p class="mt-1 text-2xl font-semibold {{ $summary['changed'] ? 'text-amber-700' : 'text-gray-950' }}">{{ number_format($summary['changed']) }}</p>
            </div>
            <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
                <p class="text-xs text-gray-500">Tanpa kontrak berlaku hari ini</p>
                <p class="mt-1 text-2xl font-semibold {{ $summary['noContract'] ? 'text-red-700' : 'text-gray-950' }}">{{ number_format($summary['noContract']) }}</p>
            </div>
        </section>

        @if (! $since && $summary['noContract'] > 0)
            <div class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                Karyawan tanpa kontrak berlaku hari ini tetap memakai periode sampai 31 Desember, lalu per tahun kalender sampai kontraknya dicatat. Sebaiknya lengkapi tanggal kontraknya dulu.
            </div>
        @endif

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
            <form method="GET" action="{{ route('attendance.leave-balances.period') }}" class="flex flex-col gap-2 sm:flex-row sm:items-center">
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
                <label class="flex items-center gap-2 text-sm text-gray-600">
                    <input type="checkbox" name="issues" value="1" @checked($onlyIssues) onchange="this.form.submit()" class="size-4 rounded border-gray-300">
                    Hanya yang berubah / tanpa kontrak
                </label>
            </form>
        </section>

        <section class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Karyawan</th>
                            <th>Kontrak berlaku</th>
                            <th>Periode saldo</th>
                            <th>Reset berikutnya</th>
                            @foreach ($types as $type)
                                <th class="text-center">Sisa {{ $type->name }}<br><span class="text-[10px] font-normal normal-case text-gray-400">{{ $since ? 'per tahun → per kontrak' : 'sekarang → setelah aktif' }}</span></th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <td>
                                    <p class="font-medium text-gray-950">{{ $row['employee']->full_name }}</p>
                                    <p class="mt-0.5 text-xs text-gray-500">{{ $row['employee']->employee_number }} · {{ $row['employee']->department?->name ?? '—' }}</p>
                                </td>
                                <td class="whitespace-nowrap text-sm">
                                    @if ($row['contract'])
                                        <span class="font-medium text-gray-800">{{ $row['contract']->contract_type }}</span>
                                        <span class="block text-xs text-gray-500">{{ $row['contract']->start_date->translatedFormat('j M Y') }} – {{ $row['contract']->end_date?->translatedFormat('j M Y') ?? 'tanpa batas' }}</span>
                                    @else
                                        <span class="text-xs font-medium text-red-700">Tidak ada</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap text-xs text-gray-600">{{ $row['period']->label() }}</td>
                                <td class="whitespace-nowrap text-sm font-medium text-gray-800">{{ $row['period']->nextReset()->translatedFormat('j M Y') }}</td>
                                @foreach ($types as $type)
                                    @php $cell = $row['cells'][$type->id]; @endphp
                                    <td class="whitespace-nowrap text-center text-sm">
                                        @if ($cell['now'] === $cell['after'])
                                            <span class="text-gray-800">{{ $cell['now'] }}</span>
                                        @else
                                            <span class="text-gray-400">{{ $cell['now'] }}</span> → <span class="font-semibold text-amber-700">{{ $cell['after'] }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="{{ $types->count() + 4 }}" class="cell-empty">Tidak ada karyawan pada filter ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @if (! $since && $summary['changed'] > 0)
            <p class="text-xs text-gray-500">Angka bisa berbeda hanya bila karyawan sudah mengajukan cuti yang tanggalnya jatuh setelah 31 Desember tapi masih sebelum reset kontraknya: cuti itu kini ikut periode yang sedang berjalan.</p>
        @endif

        @can('leave-balances.update')
            <section class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
                @if ($since)
                    <form method="POST" action="{{ route('attendance.leave-balances.period.deactivate') }}" onsubmit="return confirm('Kembalikan saldo cuti ke aturan per tahun kalender?')">
                        @csrf
                        @method('DELETE')
                        <p class="text-sm text-gray-600">Mengembalikan ke aturan lama membuat saldo kembali dihitung per 1 Januari. Kuota khusus yang diisi per periode kontrak tidak dipakai selama aturan lama berlaku.</p>
                        <button type="submit" class="mt-4 rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 shadow-xs hover:bg-gray-50">Kembalikan ke per tahun kalender</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('attendance.leave-balances.period.activate') }}">
                        @csrf
                        <label class="flex items-start gap-2 text-sm text-gray-700">
                            <input type="checkbox" name="confirm" value="1" class="mt-0.5 size-4 rounded border-gray-300">
                            <span>Saya sudah memeriksa daftar di atas dan tanggal kontrak karyawan sudah benar.</span>
                        </label>
                        <button type="submit" class="mt-4 rounded-md bg-primary px-5 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-primary-hover">Aktifkan reset per kontrak mulai hari ini</button>
                    </form>
                @endif
            </section>
        @endcan
    </div>
</x-layouts.app>
