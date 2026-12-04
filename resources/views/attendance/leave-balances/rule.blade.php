<x-layouts.app title="Aturan Saldo Cuti - {{ config('app.name', 'HRIS') }}" heading="Kuota Cuti">
    <div class="mx-auto max-w-6xl space-y-6">
        <section>
            <p class="text-sm font-medium text-gray-500"><a href="{{ route('attendance.leave-balances.index') }}" class="hover:text-gray-700">Kuota Cuti</a> · Aturan saldo</p>
            <h1 class="mt-1 text-2xl font-semibold text-gray-950">Saldo Cuti Manual (Tanpa Reset Otomatis)</h1>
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
                <p class="text-sm font-semibold text-gray-700">Saat ini: saldo cuti kembali penuh tiap 1 Januari (per tahun kalender).</p>
            @endif
            <p class="mt-3 text-sm text-gray-600">Dengan saldo manual:</p>
            <ul class="mt-2 list-disc pl-5 text-sm text-gray-600">
                <li><span class="font-medium">Tidak ada reset otomatis</span>, baik tanggal 1 Januari maupun saat kontrak diperpanjang. Saldo hanya berkurang saat cuti diambil.</li>
                <li>Saldo hanya bertambah bila <span class="font-medium">HR menambahkannya</span> di halaman Kuota Cuti, dengan keterangan. HR juga bisa mengurangi untuk koreksi. Semua perubahan tercatat di Riwayat dan Log Aktivitas.</li>
                <li>Saat diaktifkan, kuota tahun ini dicatat sebagai <span class="font-medium">saldo awal</span> tiap karyawan aktif, jadi <span class="font-medium">angka sisa di bawah tidak berubah</span>.</li>
                <li>Karyawan baru sesudahnya mulai dari 0 sampai HR menambahkan saldonya.</li>
                <li>Pengguna tidak bisa mengubah saldo cutinya sendiri.</li>
            </ul>
        </section>

        <section class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
            <div class="border-b border-gray-200 px-5 py-3">
                <p class="text-sm font-medium text-gray-800">Sisa cuti saat ini ({{ number_format($rows->count()) }} karyawan aktif)</p>
                <p class="text-xs text-gray-500">{{ $since ? 'Dihitung dari saldo manual.' : 'Angka ini yang akan menjadi sisa setelah saldo manual diaktifkan.' }}</p>
            </div>
            <div class="overflow-x-auto">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Karyawan</th>
                            @foreach ($types as $type)
                                <th class="text-center">Sisa {{ $type->name }}</th>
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
                                @foreach ($types as $type)
                                    <td class="text-center text-sm text-gray-800">{{ $row['remaining'][$type->id] }} hari</td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td colspan="{{ $types->count() + 1 }}" class="cell-empty">Tidak ada karyawan.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        @can('leave-balances.update')
            <section class="rounded-lg border border-gray-200 bg-white p-6 shadow-sm">
                @if ($since)
                    <form method="POST" action="{{ route('attendance.leave-balances.rule.deactivate') }}" data-confirm-message="Kembalikan saldo cuti ke aturan per tahun kalender?" data-confirm-approve="Ya, kembalikan">
                        @csrf
                        @method('DELETE')
                        <p class="text-sm text-gray-600">Mengembalikan ke aturan lama membuat saldo kembali dihitung per 1 Januari. Riwayat penambahan/pengurangan tetap tersimpan tetapi tidak dipakai selama aturan lama berlaku.</p>
                        <button type="submit" class="mt-4 rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 shadow-xs hover:bg-gray-50">Kembalikan ke per tahun kalender</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('attendance.leave-balances.rule.activate') }}" data-confirm-message="Aktifkan saldo cuti manual mulai hari ini?" data-confirm-approve="Ya, aktifkan">
                        @csrf
                        <label class="flex items-start gap-2 text-sm text-gray-700">
                            <input type="checkbox" name="confirm" value="1" class="mt-0.5 size-4 rounded border-gray-300">
                            <span>Saya sudah memeriksa angka sisa di atas.</span>
                        </label>
                        <button type="submit" class="mt-4 rounded-md bg-primary px-5 py-2.5 text-sm font-semibold text-white shadow-xs transition hover:bg-primary-hover">Aktifkan saldo manual mulai hari ini</button>
                    </form>
                @endif
            </section>
        @endcan
    </div>
</x-layouts.app>
