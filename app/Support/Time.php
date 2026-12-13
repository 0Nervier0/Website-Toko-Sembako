<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Seluruh aturan jam memakai zona waktu WIB (Asia/Jakarta), apa pun zona waktu server. */
final class Time
{
    public const TZ = 'Asia/Jakarta';

    public const OPEN_HOUR = 7;    // 07.00

    public const CLOSE_HOUR = 21;  // 21.00 (batas akhir jadwal; kirim instan hanya sampai sebelum 21.00)

    public static function now(): CarbonImmutable
    {
        return now()->toImmutable();
    }

    /** @return array{date:string,hour:int,minute:int} */
    public static function jakartaParts(CarbonInterface $at): array
    {
        $j = $at->copy()->setTimezone(self::TZ);

        return ['date' => $j->format('Y-m-d'), 'hour' => (int) $j->format('G'), 'minute' => (int) $j->format('i')];
    }

    public static function isValidDate(mixed $str): bool
    {
        if (! is_string($str) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $str, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** Waktu (instant) dari tanggal + jam lokal WIB */
    public static function jakartaInstant(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', "$date $time:00", self::TZ);
    }

    /** Format ISO seperti Date.prototype.toISOString(): 2026-12-10T05:00:00.000Z */
    public static function iso(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s.v\Z');
    }
}
