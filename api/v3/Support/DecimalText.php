<?php

declare(strict_types=1);

namespace Api\V3\Support;

/**
 * A decimal number as a request states it, read as strictly as a whole
 * number is (Controller::wholeNumber(), QueryInt): one reader for every
 * decimal field, so that two fields of one body agree on what a number's
 * text is.
 *
 * A string is an optional sign, digits, and an optional point followed by
 * digits: "1.5", "-0.25", "+3". Nothing else: no surrounding space, no
 * exponent ("1e1"), no bare point (".5", "10."), no hex or other digits.
 * is_numeric() took all of those. A JSON number arrives as a float; it is
 * read as the shortest decimal that names that float, which is the text the
 * client wrote whenever that text had at most 15 significant digits.
 *
 * The answer is canonical: no leading zero before a digit, no trailing zero
 * in the fraction, no "-0". decimals() of it is how many decimal places the
 * number needs, which a column of fewer places would round away.
 */
final class DecimalText
{
    private function __construct()
    {
    }

    /** The canonical text of $value, or null when it is not a decimal number. */
    public static function of(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? self::canonical(self::shortest($value)) : null;
        }

        return is_string($value) ? self::canonical($value) : null;
    }

    /** How many decimal places a canonical text (of()) has. */
    public static function decimals(string $canonical): int
    {
        $point = strpos($canonical, '.');

        return $point === false ? 0 : strlen($canonical) - $point - 1;
    }

    /**
     * The field error for a value that is a number but has more decimal
     * places than its column keeps: stored, it would be rounded.
     */
    public static function tooFineMessage(string $field, string $canonical, int $scale): string
    {
        return "Field '$field' is stored to $scale decimal place" . ($scale === 1 ? '' : 's')
            . " and $canonical has " . self::decimals($canonical) . ': send at most ' . $scale
            . ' (the value is refused, not rounded)';
    }

    private static function canonical(string $text): ?string
    {
        if (preg_match('/^([+-]?)([0-9]+)(?:\.([0-9]+))?$/D', $text, $m) !== 1) {
            return null;
        }
        $whole = ltrim($m[2], '0');
        $whole = $whole === '' ? '0' : $whole;
        $fraction = rtrim($m[3] ?? '', '0');
        $negative = $m[1] === '-' && ($whole !== '0' || $fraction !== '');

        return ($negative ? '-' : '') . $whole . ($fraction === '' ? '' : '.' . $fraction);
    }

    /**
     * The shortest plain decimal that reads back as $f: tried from one
     * significant digit up, so the answer does not depend on the
     * precision or serialize_precision setting.
     */
    private static function shortest(float $f): string
    {
        for ($digits = 0; $digits < 17; $digits++) {
            $text = sprintf('%.' . $digits . 'e', $f);
            if ((float) $text === $f) {
                break;
            }
        }
        // d.ddde±x as plain digits.
        preg_match('/^(-?)([0-9])(?:\.([0-9]+))?e([+-][0-9]+)$/D', $text, $m);
        $digitsText = $m[2] . ($m[3] ?? '');
        $point = 1 + (int) $m[4];
        if ($point <= 0) {
            $plain = '0.' . str_repeat('0', -$point) . $digitsText;
        } elseif ($point >= strlen($digitsText)) {
            $plain = $digitsText . str_repeat('0', $point - strlen($digitsText));
        } else {
            $plain = substr($digitsText, 0, $point) . '.' . substr($digitsText, $point);
        }

        return $m[1] . $plain;
    }
}
