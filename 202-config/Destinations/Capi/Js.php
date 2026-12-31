<?php

declare(strict_types=1);

namespace Prosper202\Destinations\Capi;

/**
 * JavaScript's reading of a JSON value, for PayloadCheck: the checker the
 * browser tool runs decides on truthiness, String() and unary +, and its
 * findings must be the same here. Objects are stdClass and arrays are lists,
 * as json_decode() without the associative flag gives them.
 */
final class Js
{
    private function __construct()
    {
    }

    /** `v.key`: undefined (null here) on anything but an object. */
    public static function get(mixed $value, string $key): mixed
    {
        return $value instanceof \stdClass && property_exists($value, $key) ? $value->{$key} : null;
    }

    public static function truthy(mixed $value): bool
    {
        return match (true) {
            $value === null, $value === false, $value === '', $value === 0 => false,
            is_float($value) => $value !== 0.0 && !is_nan($value),
            default => true,
        };
    }

    public static function isArray(mixed $value): bool
    {
        return is_array($value);
    }

    /** `Object.keys(v).length`. */
    public static function keyCount(mixed $value): int
    {
        return match (true) {
            $value instanceof \stdClass => count(get_object_vars($value)),
            is_array($value) => count($value),
            is_string($value) => self::length($value),
            default => 0,
        };
    }

    /** A string's .length: UTF-16 code units. */
    public static function length(string $value): int
    {
        $utf16 = mb_convert_encoding($value, 'UTF-16LE', 'UTF-8');

        return intdiv(strlen($utf16), 2);
    }

    /** `String(v)`. */
    public static function string(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            $value === true => 'true',
            $value === false => 'false',
            is_int($value), is_float($value) => self::number($value),
            is_string($value) => $value,
            is_array($value) => implode(',', array_map(static fn (mixed $v): string => $v === null ? '' : self::string($v), $value)),
            default => '[object Object]',
        };
    }

    /** A number as JavaScript prints it. */
    public static function number(int|float $n): string
    {
        if (is_int($n)) {
            return (string) $n;
        }
        if (is_nan($n)) {
            return 'NaN';
        }
        if (is_infinite($n)) {
            return $n > 0 ? 'Infinity' : '-Infinity';
        }
        if ($n == 0.0) {
            return '0';
        }
        if (floor($n) === $n && abs($n) < 1e21) {
            return sprintf('%.0f', $n);
        }
        $text = var_export($n, true);
        if (str_contains($text, 'E')) {
            [$mantissa, $exponent] = explode('E', $text);
            $mantissa = preg_replace('/\.0\z/', '', $mantissa);

            return $mantissa . 'e' . ($exponent[0] === '-' ? '' : '+') . ltrim($exponent, '+');
        }

        return $text;
    }

    /** Unary `+v`. */
    public static function toNumber(mixed $value): float
    {
        return match (true) {
            $value === null => 0.0,
            $value === true => 1.0,
            $value === false => 0.0,
            is_int($value), is_float($value) => (float) $value,
            is_string($value) => self::stringToNumber($value),
            is_array($value) => self::stringToNumber(self::string($value)),
            default => NAN,
        };
    }

    /** `String(s == null ? '' : s).trim()`. */
    public static function trim(mixed $value): string
    {
        $text = $value === null ? '' : self::string($value);

        return preg_replace('/\A[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+|[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+\z/u', '', $text) ?? trim($text);
    }

    private static function stringToNumber(string $value): float
    {
        $text = self::trim($value);
        if ($text === '') {
            return 0.0;
        }
        if (preg_match('/\A[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?\z/', $text) === 1) {
            return (float) $text;
        }
        if (preg_match('/\A0[xX][0-9a-fA-F]+\z/', $text) === 1) {
            return (float) hexdec(substr($text, 2));
        }
        if (preg_match('/\A0[bB][01]+\z/', $text) === 1) {
            return (float) bindec(substr($text, 2));
        }
        if (preg_match('/\A0[oO][0-7]+\z/', $text) === 1) {
            return (float) octdec(substr($text, 2));
        }
        if (preg_match('/\A[+-]?Infinity\z/', $text) === 1) {
            return $text[0] === '-' ? -INF : INF;
        }

        return NAN;
    }
}
