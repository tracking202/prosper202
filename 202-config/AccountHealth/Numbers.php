<?php

declare(strict_types=1);

namespace Prosper202\AccountHealth;

/**
 * How the account health check reads and writes numbers. A number that is
 * missing or unreadable is NAN, never 0, so "no conversions column" stays
 * apart from "0 conversions": NAN compares false with everything, as the
 * checks expect.
 */
final class Numbers
{
    private const string DASHES = '/^(--|-|—|–)$/u';

    /** A cell as a number: "$1,234.50", "1.234,50", "(12)", "--" (0). */
    public static function num(string|float|int|null $v): float
    {
        if ($v === null) {
            return NAN;
        }
        $s = self::trim(is_string($v) ? $v : self::text((float) $v));
        if ($s === '') {
            return NAN;
        }
        if (preg_match(self::DASHES, $s) === 1) {
            return 0.0;
        }
        $neg = preg_match('/^\(.*\)$/s', $s) === 1 || str_starts_with($s, '-') || str_starts_with($s, '−');
        $s = (string) preg_replace('/[^0-9.,]/', '', $s);
        if (preg_match('/^[1-9][0-9]{0,2}(\.[0-9]{3})+(,[0-9]+)?$/D', $s) === 1) {
            $s = str_replace('.', '', $s);
            $comma = strpos($s, ',');
            if ($comma !== false) {
                $s = substr_replace($s, '.', $comma, 1);
            }
        } elseif (preg_match('/^[0-9]+,[0-9]{1,2}$/D', $s) === 1) {
            $s = str_replace(',', '.', $s);
        } else {
            $s = str_replace(',', '', $s);
        }
        if (preg_match('/^([0-9]+\.?[0-9]*|\.[0-9]+)/', $s, $m) !== 1) {
            return NAN;
        }
        $x = (float) $m[1];

        return is_finite($x) ? ($neg ? -$x : $x) : NAN;
    }

    /** Nonzero finite measurements, including signed adjustments, show activity. */
    public static function hasActivity(float ...$measurements): bool
    {
        foreach ($measurements as $value) {
            if (is_finite($value) && $value !== 0.0) {
                return true;
            }
        }

        return false;
    }

    /** A share: "38%", "< 10%" (5%), "> 90%" (95%), "0.38", "38.2". */
    public static function share(string|float|null $v): float
    {
        $s = self::trim($v === null ? '' : (is_string($v) ? $v : self::text($v)));
        if ($s === '' || preg_match(self::DASHES, $s) === 1) {
            return NAN;
        }
        if (str_starts_with($s, '<')) {
            return self::num($s) / 200;
        }
        if (str_starts_with($s, '>')) {
            return (100 + self::num($s)) / 200;
        }
        $x = self::num($s);
        if (!is_finite($x)) {
            return NAN;
        }

        return str_contains($s, '%') || $x > 1 ? $x / 100 : $x;
    }

    /** A Quality Score: a whole or decimal number from 1 to 10. */
    public static function qualityScore(string $v): float
    {
        $s = self::trim($v);
        if (preg_match('/^[0-9]+(\.[0-9]+)?$/D', $s) !== 1) {
            return NAN;
        }
        $x = (float) $s;

        return $x >= 1 && $x <= 10 ? $x : NAN;
    }

    public static function finite(float $x): bool
    {
        return is_finite($x);
    }

    /** $x, or 0 when it is missing or 0. */
    public static function orZero(float $x): float
    {
        return is_nan($x) ? 0.0 : $x;
    }

    /** Rounds half up, as the reference does (2.5 is 3, -2.5 is -2). */
    public static function round(float $x): float
    {
        $f = floor($x);

        return $x - $f >= 0.5 ? $f + 1 : $f;
    }

    /**
     * $x with $digits decimals, the tie going to the larger number. The
     * double's decimal expansion is rounded, so 1.005 (stored as 1.00499…)
     * is 1.00 and 1.125 is 1.13. 53 decimals (PHP's most) are exact down to
     * values far below a cent's tie.
     */
    public static function fixed(float $x, int $digits): string
    {
        if (!is_finite($x)) {
            return is_nan($x) ? 'NaN' : ($x > 0 ? 'Infinity' : '-Infinity');
        }
        $neg = $x < 0;
        $exact = sprintf('%.53F', abs($x));
        [$int, $frac] = explode('.', $exact);
        $keep = $int . substr($frac, 0, $digits);
        $next = $frac[$digits] ?? '0';
        if ($next >= '5') {
            $keep = self::increment($keep);
        }
        $intLen = strlen($keep) - $digits;
        $out = $digits > 0 ? substr($keep, 0, $intLen) . '.' . substr($keep, $intLen) : $keep;
        $out = ltrim($out, '0');
        if ($out === '' || $out[0] === '.') {
            $out = '0' . $out;
        }

        return ($neg ? '-' : '') . $out;
    }

    /** A whole number with thousands commas: 12,345. */
    public static function grouped(float $n): string
    {
        return number_format($n, 0, '.', ',');
    }

    /** A number as the reference writes it into a sentence: 110, 30.5, 0.30000000000000004. */
    public static function text(float $x): string
    {
        if (is_nan($x)) {
            return 'NaN';
        }
        if (is_infinite($x)) {
            return $x > 0 ? 'Infinity' : '-Infinity';
        }
        if ($x == floor($x) && abs($x) < 1e21) {
            return sprintf('%.0F', $x == 0 ? 0.0 : $x);
        }

        return (string) json_encode($x, JSON_PRESERVE_ZERO_FRACTION);
    }

    /** Trims the whitespace JavaScript's trim() does, Unicode spaces included. */
    public static function trim(string $s): string
    {
        return (string) preg_replace(
            '/^[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+|[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+$/u',
            '',
            $s
        );
    }

    private static function increment(string $digits): string
    {
        $i = strlen($digits) - 1;
        while ($i >= 0) {
            if ($digits[$i] === '9') {
                $digits[$i] = '0';
                $i--;
                continue;
            }
            $digits[$i] = (string) ((int) $digits[$i] + 1);

            return $digits;
        }

        return '1' . $digits;
    }
}
