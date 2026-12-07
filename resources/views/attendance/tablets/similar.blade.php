<x-layouts.app title="Wajah Mirip - {{ config('app.name', 'HRIS') }}" heading="Tablet Absensi Wajah">
    @php $canUpdate = auth()->user()->can('face-tablets.update'); @endphp
    <div class="mx-auto max-w-6xl space-y-6">
        <section class="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
            <div>
                <p class="text-sm font-medium text-gray-500">Absensi</p>
                <h1 class="mt-1 text-2xl font-semibold text-gray-950">Wajah mirip</h1>
                <p class="mt-1 text-sm text-gray-500">Wajah yang tetap disimpan dari tablet meski mirip karyawan lain, karena HR menyatakan orangnya berbeda. Bandingkan kedua foto. Bila ternyata orang yang sama (salah daftar), hapus wajah yang keliru lalu daftarkan ulang. Saat absen, tablet memakai pengecekan lebih ketat untuk setiap pasangan di sini supaya tidak tertukar.</p>
            </div>
        </section>

        <section class="space-y-4 rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
            @include('attendance.tablets._tabs', ['active' => $tab])
            <div class="flex flex-wrap gap-2 border-t border-gray-100 pt-4">
                <a href="{{ route('attendance.tablets.similar', ['status' => 'open']) }}" @class(['rounded-full px-3 py-1 text-xs font-medium', 'bg-gray-900 text-white' => $status === 'open', 'border border-gray-200 text-gray-700 hover:bg-gray-50' => $status !== 'open'])>Belum dicek</a>
                <a href="{{ route('attendance.tablets.similar', ['status' => 'reviewed']) }}" @class(['rounded-full px-3 py-1 text-xs font-medium', 'bg-gray-900 text-white' => $status === 'reviewed', 'border border-gray-200 text-gray-700 hover:bg-gray-50' => $status !== 'reviewed'])>Sudah dicek</a>
            </div>
        </section>

        <section class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm">
            <div class="overflow-x-auto">
                <table class="data-table">
                    <thead><tr><th>Wajah baru didaftarkan</th><th>Mirip dengan</th><th>Skor</th><th>Dicatat</th><th></th></tr></thead>
                    <tbody>
                        @forelse ($pairs as $pair)
                            <tr>
                                @foreach ([$pair->employee, $pair->similarEmployee] as $person)
                                    <td>
                                        <div class="flex items-center gap-3">
                                            @if ($person?->faceProfile?->photo_path)
                                                <a href="{{ route('attendance.tablets.faces.photo', $person) }}" target="_blank" rel="noopener" title="Buka foto">
                                                    <img src="{{ route('attendance.tablets.faces.photo', $person) }}" alt="Foto wajah {{ $person->full_name }}" class="size-20 rounded object-cover ring-1 ring-gray-200 transition hover:ring-primary">
                                                </a>
                                            @else
                                                <span class="flex size-20 items-center justify-center rounded bg-gray-100 text-xs text-gray-400">Tanpa foto</span>
                                            @endif
                                            <div>
                                                <p class="font-medium text-gray-950">{{ $person?->full_name }}</p>
                                                <p class="mt-0.5 text-xs text-gray-500">{{ $person?->employee_number }}</p>
                                                @if ($canUpdate && $person?->faceProfile?->hasFace())
                                                    <form method="POST" action="{{ route('attendance.tablets.faces.destroy', $person) }}" class="mt-1" onsubmit="return confirm('Hapus data wajah {{ $person->full_name }}? Karyawan harus didaftarkan ulang di tablet.')">
                                                        @csrf @method('DELETE')
                                                        <button type="submit" class="text-xs font-medium text-red-700 hover:underline">Hapus wajah ini</button>
                                                    </form>
                                                @endif
                                            </div>
                                        </div>
                                    </td>
                                @endforeach
                                <td class="text-sm text-gray-700">{{ number_format($pair->score, 2, ',', '.') }}</td>
                                <td class="text-sm text-gray-700">
                                    <p>{{ $pair->created_at->translatedFormat('d M Y H:i') }}</p>
                                    <p class="mt-0.5 text-xs text-gray-500">@if ($pair->tablet)Tablet {{ $pair->tablet->name }}@endif</p>
                                    @if ($pair->reviewed_at)
                                        <p class="mt-0.5 text-xs text-gray-500">Dicek {{ $pair->reviewer?->name ?? '–' }}, {{ $pair->reviewed_at->translatedFormat('d M Y') }}</p>
                                    @endif
                                </td>
                                <td class="text-right">
                                    @if ($canUpdate && ! $pair->reviewed_at)
                                        <form method="POST" action="{{ route('attendance.tablets.similar.review', $pair) }}">
                                            @csrf @method('PATCH')
                                            <button type="submit" class="rounded-md bg-primary px-3 py-1.5 text-sm font-semibold text-white">Sudah dicek, orang berbeda</button>
                                        </form>
                                    @elseif ($pair->reviewed_at)
                                        <x-status-badge tone="success">Sudah dicek</x-status-badge>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="cell-empty">{{ $status === 'open' ? 'Tidak ada wajah mirip yang perlu dicek.' : 'Belum ada pasangan yang dicek.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="border-t border-gray-200 px-5 py-4">{{ $pairs->links() }}</div>
        </section>
    </div>
</x-layouts.app>
