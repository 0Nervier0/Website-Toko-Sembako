<?php

namespace App\Support;

/**
 * Pembantu kecil agar validasi input persis sama dengan versi Node.js
 * (Number(), Number.isInteger(), String.trim(), panjang string ala JavaScript).
 */
final class Js
{
    private const WS = '[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

    /** String.prototype.trim(); bukan string → '' */
    public static function trim(mixed $v): string
    {
        if (! is_string($v)) {
            return '';
        }
        $out = preg_replace('/^'.self::WS.'+|'.self::WS.'+$/u', '', $v);

        return $out ?? trim($v);
    }

    /** Panjang string seperti JavaScript (unit UTF-16). */
    public static function len(string $s): int
    {
        if ($s === '') {
            return 0;
        }
        $u = @mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');

        return is_string($u) ? intdiv(strlen($u), 2) : mb_strlen($s, 'UTF-8');
    }

    /** Number(v) */
    public static function num(mixed $v): int|float
    {
        if ($v === null) {
            return 0;
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return self::normalize($v);
        }
        if (is_string($v)) {
            $t = self::trim($v);
            if ($t === '') {
                return 0;
            }
            if (preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/', $t)) {
                return self::normalize((float) $t);
            }
            if ($t === 'Infinity' || $t === '+Infinity') {
                return INF;
            }
            if ($t === '-Infinity') {
                return -INF;
            }

            return NAN;
        }

        return NAN;
    }

    /** Number.isInteger(n) */
    public static function isInt(int|float $n): bool
    {
        return is_int($n) || (is_finite($n) && floor($n) === $n);
    }

    /** String(v || '') untuk nilai skalar */
    public static function str(mixed $v): string
    {
        if ($v === null || $v === false || $v === '' || $v === 0) {
            return '';
        }
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        if ($v === true) {
            return 'true';
        }

        return '';
    }

    private static function normalize(float $f): int|float
    {
        if (is_finite($f) && floor($f) === $f && abs($f) <= PHP_INT_MAX) {
            return (int) $f;
        }

        return $f;
    }
}
