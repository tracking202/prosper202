<?php

declare(strict_types=1);

namespace Prosper202\Report\ClientReport;

/**
 * How a client report writes its figures and dates: money in the account's
 * currency, whole counts with commas, rates as percents, returns as a
 * multiple, changes as "up 12%", and windows as "November 2026" or
 * "Nov 3 to 9, 2026". Dates are Y-m-d strings in the account's timezone.
 */
final class ClientReportFormat
{
    private const array SYMBOLS = [
        'USD' => '$', 'CAD' => 'CA$', 'AUD' => 'A$', 'NZD' => 'NZ$',
        'EUR' => '€', 'GBP' => '£', 'JPY' => '¥', 'INR' => '₹',
    ];

    private const array MONTHS = [
        'January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December',
    ];

    public function __construct(private readonly string $currency)
    {
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function money(?float $x): string
    {
        if ($x === null || !is_finite($x)) {
            return '–';
        }
        $a = abs($x);
        $digits = $a >= 1000 || ($a >= 100 && round($a) === $a) ? 0 : 2;
        $symbol = self::SYMBOLS[$this->currency] ?? $this->currency . ' ';

        return ($x < 0 && round($a, $digits) > 0 ? '-' : '') . $symbol . number_format($a, $digits);
    }

    public static function count(?float $x): string
    {
        return $x === null || !is_finite($x) ? '–' : number_format(round($x));
    }

    /** A fraction as a percent: 0.0345 is 3.45%, 0.25 is 25%. */
    public static function percent(?float $x): string
    {
        if ($x === null || !is_finite($x)) {
            return '–';
        }
        $text = number_format($x * 100, $x < 0.1 ? 2 : 1, '.', ',');
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text . '%';
    }

    /** A return on ad spend: 3.2x. */
    public static function times(?float $x): string
    {
        return $x === null || !is_finite($x) ? '–' : number_format($x, $x >= 10 ? 1 : 2) . 'x';
    }

    /** A change as people say it: "up 12%", "down 4.5%", "flat", or "new" when there was none before. */
    public static function change(?float $pct, bool $new = false): string
    {
        if ($new) {
            return 'new';
        }
        if ($pct === null) {
            return '';
        }
        $a = abs($pct);
        if ($a < 0.005) {
            return 'flat';
        }

        return ($pct > 0 ? 'up ' : 'down ') . self::wholePercent($a, true) . '%';
    }

    /** A fraction as a whole percent, keeping one decimal under 10% when $fine. */
    public static function wholePercent(float $fraction, bool $fine = false): string
    {
        $a = abs($fraction) * 100;
        if ($fine && $a < 10) {
            $text = number_format($a, 1);

            return str_ends_with($text, '.0') ? substr($text, 0, -2) : $text;
        }

        return (string) (int) round($a);
    }

    /** "a 5%" or "an 8%", as the number is said. */
    public static function aPercent(int $n): string
    {
        $an = str_starts_with((string) $n, '8') || $n === 11 || $n === 18;

        return ($an ? 'an ' : 'a ') . $n . '%';
    }

    public static function day(string $ymd, bool $withYear = false): string
    {
        [$y, $m, $d] = self::parts($ymd);

        return substr(self::MONTHS[$m - 1], 0, 3) . ' ' . $d . ($withYear ? ', ' . $y : '');
    }

    public static function monthName(string $ymd): string
    {
        return self::MONTHS[self::parts($ymd)[1] - 1];
    }

    /** A window as a heading: "November 2026", "Nov 3 to 9, 2026", "Oct 28 to Nov 3, 2026". */
    public static function range(string $from, string $to): string
    {
        [$ya, $ma, $da] = self::parts($from);
        [$yb, $mb, $db] = self::parts($to);
        if ($ya === $yb && $ma === 1 && $da === 1 && $mb === 12 && $db === 31) {
            return (string) $ya;
        }
        if ($ya === $yb && $ma === $mb && $da === 1 && $db === self::monthEnd($yb, $mb)) {
            return self::MONTHS[$ma - 1] . ' ' . $ya;
        }
        if ($from === $to) {
            return self::day($from, true);
        }
        if ($ya === $yb && $ma === $mb) {
            return substr(self::MONTHS[$ma - 1], 0, 3) . ' ' . $da . ' to ' . $db . ', ' . $ya;
        }
        if ($ya === $yb) {
            return self::day($from) . ' to ' . self::day($to) . ', ' . $ya;
        }

        return self::day($from, true) . ' to ' . self::day($to, true);
    }

    /** A run of days inside the report: "Nov 3", "Nov 3 to 5", "Oct 30 to Nov 2". */
    public static function span(string $from, string $to): string
    {
        if ($from === $to) {
            return self::day($from);
        }
        [, $ma] = self::parts($from);
        [, $mb, $db] = self::parts($to);

        return $ma === $mb ? self::day($from) . ' to ' . $db : self::day($from) . ' to ' . self::day($to);
    }

    public static function isWholeMonth(string $from, string $to): bool
    {
        [$ya, $ma, $da] = self::parts($from);
        [$yb, $mb, $db] = self::parts($to);

        return $ya === $yb && $ma === $mb && $da === 1 && $db === self::monthEnd($yb, $mb);
    }

    public static function isWholeYear(string $from, string $to): bool
    {
        [$ya, $ma, $da] = self::parts($from);
        [$yb, $mb, $db] = self::parts($to);

        return $ya === $yb && $ma === 1 && $da === 1 && $mb === 12 && $db === 31;
    }

    /** Days from $from to $to, both counted. */
    public static function days(string $from, string $to): int
    {
        return (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a') + 1;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function parts(string $ymd): array
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $ymd, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new \InvalidArgumentException("Not a date: $ymd");
        }

        return [(int) $m[1], (int) $m[2], (int) $m[3]];
    }

    private static function monthEnd(int $y, int $m): int
    {
        return (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t');
    }
}
