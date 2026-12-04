<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Satu periode saldo cuti: rentang tanggal tempat kuota berlaku dan cuti dihitung.
 *
 * - calendar   : 1 Januari – 31 Desember (aturan lama, dan semua tahun sebelum aturan kontrak aktif).
 * - transition : periode peralihan saat aturan kontrak diaktifkan — dari 1 Januari tahun
 *                aktivasi sampai reset kontrak berikutnya. Kuotanya tetap kuota tahun itu,
 *                sehingga angka sisa yang sedang berjalan tidak berubah.
 * - contract   : 12 bulan sejak tanggal mulai kontrak (berulang tiap ulang tahun kontrak,
 *                dan dimulai ulang saat kontrak baru/perpanjangan).
 * - gap        : tanggal yang tidak tercakup kontrak mana pun setelah aturan aktif.
 */
final class LeavePeriod
{
    public function __construct(
        public readonly string $kind,
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
        /** Tahun baris kuota lama (period_start null) yang dipakai; null = kuota per periode. */
        public readonly ?int $legacyYear = null,
        public readonly ?int $contractId = null,
    ) {}

    public function contains(\DateTimeInterface $date): bool
    {
        $day = CarbonImmutable::instance($date)->startOfDay();

        return $day->betweenIncluded($this->start, $this->end);
    }

    /** Tanggal saldo kembali penuh (hari setelah periode ini berakhir). */
    public function nextReset(): CarbonImmutable
    {
        return $this->end->addDay();
    }

    public function label(): string
    {
        return $this->start->translatedFormat('j M Y').' – '.$this->end->translatedFormat('j M Y');
    }
}
