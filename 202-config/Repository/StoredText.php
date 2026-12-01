<?php

declare(strict_types=1);

namespace Prosper202\Repository;

use InvalidArgumentException;
use Prosper202\Database\Connection;
use RuntimeException;

/**
 * A value as its column keeps it. Looked up uncut, a value longer than its
 * column never finds the row it was stored as, so every lookup cuts first.
 */
final class StoredText
{
    /** A whole UTF-8 sequence, or any other single byte. */
    private const CHARACTER = '(?:[\xC0-\xDF][\x80-\xBF]'
        . '|[\xE0-\xEF][\x80-\xBF]{2}'
        . '|[\xF0-\xF7][\x80-\xBF]{3}'
        . '|[\s\S])';

    /** The start of a UTF-8 sequence that the end of the string cuts short. */
    private const SPLIT_TAIL = '/(?:[\xC0-\xDF]'
        . '|[\xE0-\xEF][\x80-\xBF]?'
        . '|[\xF0-\xF7][\x80-\xBF]{0,2})\z/';

    private function __construct()
    {
    }

    /**
     * Cut to $max bytes, less a UTF-8 character the cut splits.
     */
    public static function bytes(string $value, int $max): string
    {
        if ($max < 1) {
            throw new InvalidArgumentException(
                'A column holds at least one byte, not ' . $max
            );
        }
        if (strlen($value) <= $max) {
            return $value;
        }

        $cut = preg_replace(self::SPLIT_TAIL, '', substr($value, 0, $max));
        if ($cut === null) {
            throw new RuntimeException(
                'Cutting a value to its column failed: ' . preg_last_error_msg()
            );
        }

        return $cut;
    }

    /**
     * Cut to $max characters. A byte that starts no whole UTF-8 sequence
     * counts as one character and is kept.
     */
    public static function chars(string $value, int $max): string
    {
        if ($max < 1) {
            throw new InvalidArgumentException(
                'A column holds at least one character, not ' . $max
            );
        }
        if (strlen($value) <= $max) {
            return $value;
        }

        // No character is longer than four bytes, so the first $max of them
        // lie in the first 4 * $max bytes and are read there as in the whole.
        $head = substr($value, 0, 4 * $max);
        if (preg_match_all('/' . self::CHARACTER . '/', $head, $found) === false) {
            throw new RuntimeException(
                'Cutting a value to its column failed: ' . preg_last_error_msg()
            );
        }

        return implode('', array_slice($found[0], 0, $max));
    }

    /**
     * A value already cut for its utf8mb4 column (chars() or bytes()), cut
     * again to what the column receives through $conn
     * (invariants/click.md CLICK-30). On a UTF-8 connection that is the
     * value. On any other the server reads each byte as one character and
     * converts it: a VARCHAR($width) then holds $width bytes of the value,
     * and a TEXT holds $width bytes of the converted text, in which a byte
     * of 0x80 or more takes two or three (latin1's exactly, others at most
     * three). Cut only for the UTF-8 width, a value of non-ASCII characters
     * overflowed the column: under a strict sql_mode the row was refused,
     * under another the server cut it and the lookup never found it again.
     * An ASCII value is the same in every unit, and the connection is not
     * asked about it.
     */
    public static function forConnection(Connection $conn, string $stored, int $width, bool $bytesColumn): string
    {
        if ($width < 1) {
            throw new InvalidArgumentException('A column holds at least one character, not ' . $width);
        }
        if (preg_match('/[\x80-\xFF]/', $stored) !== 1 || str_starts_with($conn->characterSet(), 'utf8')) {
            return $stored;
        }
        if (!$bytesColumn) {
            return self::bytes($stored, $width);
        }
        $latin1 = $conn->characterSet() === 'latin1';
        $total = 0;
        $length = strlen($stored);
        for ($i = 0; $i < $length; $i++) {
            $total += self::convertedBytes(ord($stored[$i]), $latin1);
            if ($total > $width) {
                return $i === 0 ? '' : self::bytes($stored, $i);
            }
        }

        return $stored;
    }

    /** Bytes one byte of a single-byte connection takes in a utf8mb4 column. */
    private static function convertedBytes(int $byte, bool $latin1): int
    {
        if ($byte < 0x80) {
            return 1;
        }
        if (!$latin1 || $byte >= 0xA0) {
            return $latin1 ? 2 : 3;
        }
        // latin1 is cp1252: 0x80-0x9F are mostly U+20xx (three bytes); the
        // rest, and the five cp1252 leaves undefined (U+0081 ...), two.
        return in_array($byte, [0x81, 0x83, 0x88, 0x8A, 0x8C, 0x8D, 0x8E, 0x8F, 0x90, 0x98, 0x9A, 0x9C, 0x9D, 0x9E, 0x9F], true) ? 2 : 3;
    }
}
