<?php

declare(strict_types=1);

namespace Prosper202\Consent\Signals;

/** The bits of a base64url consent string segment, big-endian. A read past the end answers null, never 0. */
final class BitString
{
    /** Far longer than any segment a consent tool writes; a cookie is at most about 4 KB. */
    private const MAX_CHARACTERS = 8192;

    private function __construct(private readonly string $bits)
    {
    }

    /** Null for anything but base64url without padding. */
    public static function fromBase64Url(string $text): ?self
    {
        if ($text === '' || strlen($text) > self::MAX_CHARACTERS || preg_match('/^[A-Za-z0-9_-]+$/D', $text) !== 1) {
            return null;
        }
        $alphabet = array_flip(str_split('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_'));
        $bits = '';
        foreach (str_split($text) as $character) {
            $bits .= str_pad(decbin($alphabet[$character]), 6, '0', STR_PAD_LEFT);
        }

        return new self($bits);
    }

    public function length(): int
    {
        return strlen($this->bits);
    }

    public function int(int $at, int $width): ?int
    {
        return $at < 0 || $at + $width > strlen($this->bits) ? null : (int) bindec(substr($this->bits, $at, $width));
    }

    /**
     * A GPP Range (Fibonacci): Int(12) items, each a bit (0 one id, 1 a
     * group), the Fibonacci-coded distance from the last id and, for a group,
     * its Fibonacci-coded length.
     *
     * @return list<int>|null the ids, or null when it does not read
     */
    public function fibonacciRange(int $at): ?array
    {
        $items = $this->int($at, 12);
        if ($items === null) {
            return null;
        }
        $at += 12;
        $ids = [];
        $last = 0;
        for ($i = 0; $i < $items; $i++) {
            $group = $this->int($at, 1);
            $start = $this->fibonacci($at + 1);
            if ($group === null || $start === null) {
                return null;
            }
            [$offset, $at] = $start;
            $last += $offset;
            $ids[] = $last;
            if ($group === 1) {
                $length = $this->fibonacci($at);
                // Section ids are small: a longer group is not a header this reads.
                if ($length === null || $length[0] > 255) {
                    return null;
                }
                $at = $length[1];
                for ($n = 0; $n < $length[0]; $n++) {
                    $ids[] = ++$last;
                }
            }
        }

        return $ids;
    }

    /** @return array{int, int}|null the value coded at $at, and where the next field starts */
    private function fibonacci(int $at): ?array
    {
        $value = 0;
        [$weight, $next] = [1, 2];
        $before = 0;
        for ($i = 0; $i < 32; $i++) {
            $bit = $this->int($at + $i, 1);
            if ($bit === null) {
                return null;
            }
            if ($bit === 1 && $before === 1) {
                return [$value, $at + $i + 1];
            }
            $value += $bit * $weight;
            [$weight, $next] = [$next, $weight + $next];
            $before = $bit;
        }

        return null;
    }
}
