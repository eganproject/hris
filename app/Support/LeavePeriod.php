<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Rentang tanggal tempat saldo cuti dihitung.
 *
 * - calendar : 1 Januari – 31 Desember (aturan per tahun).
 * - manual   : sejak 1 Januari tahun saldo manual diaktifkan, tanpa akhir (tanpa reset).
 */
final class LeavePeriod
{
    public function __construct(
        public readonly string $kind,
        public readonly CarbonImmutable $start,
        public readonly ?CarbonImmutable $end,
        /** Tahun kuota (aturan per tahun); null pada saldo manual. */
        public readonly ?int $legacyYear = null,
    ) {}

    public function isManual(): bool
    {
        return $this->kind === 'manual';
    }
}
