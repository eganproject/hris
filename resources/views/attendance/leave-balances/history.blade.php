<x-layouts.app title="Riwayat Saldo Cuti - {{ config('app.name', 'HRIS') }}" heading="Kuota Cuti">
    <div class="mx-auto max-w-4xl space-y-6">
        <section>
            <p class="text-sm font-medium text-gray-500"><a href="{{ route('attendance.leave-balances.index') }}" class="hover:text-gray-700">Kuota Cuti</a> · Riwayat saldo</p>
            <h1 class="mt-1 text-2xl font-semibold text-gray-950">{{ $employee->full_name }}</h1>
            <p class="mt-1 text-sm text-gray-500">{{ $manual ? 'Saldo manual aktif sejak '.$manualSince->translatedFormat('j M Y').'. Cuti yang diambil sejak '.$since->translatedFormat('j M Y').' dihitung dari saldo awal.' : 'Saldo manual belum aktif; saldo masih dihitung per tahun kalender.' }}</p>
        </section>

        <section class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            @foreach ($types as $type)
                <div class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
                    <p class="text-xs text-gray-500">Sisa {{ $type->name }}</p>
                    <p class="mt-1 text-2xl font-semibold {{ $balances[$type->id] <= 0 ? 'text-red-600' : 'text-gray-950' }}">{{ $balances[$type->id] }} <span class="text-sm font-normal text-gray-500">hari</span></p>
                </div>
            @endforeach
        </section>

        <section class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
            <p class="border-b border-gray-200 px-5 py-3 text-xs text-gray-500">Urut dari yang terlama. Kolom Sisa = saldo setelah baris itu.</p>
            <div class="overflow-x-auto">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Jenis</th>
                            <th>Keterangan</th>
                            <th class="text-right">Hari</th>
                            <th class="text-right">Sisa</th>
                            <th>Oleh</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr>
                                <td class="whitespace-nowrap text-sm text-gray-600">{{ $row['date']->translatedFormat('j M Y') }}</td>
                                <td class="text-sm text-gray-800">{{ $row['type']?->name ?? '—' }}</td>
                                <td class="text-sm text-gray-800">{{ $row['label'] }}</td>
                                <td class="whitespace-nowrap text-right text-sm font-semibold {{ $row['days'] < 0 ? 'text-red-600' : 'text-emerald-700' }}">{{ $row['days'] > 0 ? '+' : '' }}{{ $row['days'] }}</td>
                                <td class="whitespace-nowrap text-right text-sm font-medium text-gray-950">{{ $manual ? $row['balance'] : '—' }}</td>
                                <td class="text-sm text-gray-500">{{ $row['by'] ?? ($row['kind'] === 'leave' ? 'Pengajuan cuti' : '—') }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="cell-empty">Belum ada riwayat saldo.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</x-layouts.app>
