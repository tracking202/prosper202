<?php

declare(strict_types=1);

namespace Prosper202\Text;

/**
 * Words from outside, with every character that draws as nothing or reorders
 * its neighbours written out as [U+202E], so what a person reads is what was
 * sent. The set is 202-js/p202-proposals.js's, on one line: line breaks and
 * tabs are written out too.
 */
final class VisibleText
{
    /** Controls, format, unassigned and private characters; line and paragraph separators; the ones that draw blank. */
    private const HIDDEN = '/[\p{C}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}'
        . '\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{FFFC}\x{FFFD}\x{E0100}-\x{E01EF}]/u';

    /** $text written out, or null when it is not UTF-8. */
    public static function writtenOut(string $text): ?string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return null;
        }
        return preg_replace_callback(
            self::HIDDEN,
            static fn (array $m): string => sprintf('[U+%04X]', mb_ord($m[0], 'UTF-8')),
            $text
        );
    }
}
