<?php

declare(strict_types=1);

namespace Prosper202\User\TwoFactor;

/** Base32 (RFC 4648) without padding: letters and 2 to 7, so nothing typed by hand is read as 0/O or 1/I. */
final class Base32
{
    public const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private function __construct()
    {
    }

    public static function encode(#[\SensitiveParameter] string $bytes): string
    {
        $out = '';
        $buffer = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $buffer = ($buffer << 8) | ord($bytes[$i]);
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out .= self::ALPHABET[($buffer >> $bits) & 31];
            }
            $buffer &= (1 << $bits) - 1;
        }

        return $bits === 0 ? $out : $out . self::ALPHABET[($buffer << (5 - $bits)) & 31];
    }
}
