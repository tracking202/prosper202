<?php

declare(strict_types=1);

namespace Prosper202\AdCopy;

/**
 * Counting ad text the way the ad platforms count it. A character is what a
 * reader sees as one (an accented letter or an emoji with a skin tone is
 * one); Google, Microsoft and TikTok count a double-width character (Chinese,
 * Japanese, Korean, full-width forms and emoji) as 2.
 *
 * Every function takes valid UTF-8: AdCopyCheck refuses anything else before
 * it gets here, since a PCRE call on invalid UTF-8 answers null.
 */
final class AdCopyText
{
    /** Marks, joiners and variation selectors that belong to the character before them. */
    private const string EXTEND = '[\p{Mn}\p{Me}\p{Mc}\x{200C}\x{200D}\x{FE00}-\x{FE0F}\x{1F3FB}-\x{1F3FF}\x{E0020}-\x{E007F}]';

    /**
     * One user-perceived character. PCRE's own \X is not used: the PCRE2
     * PHP 8.3 ships (10.42) joins an emoji with a skin tone to the emoji
     * after it.
     */
    private const string GRAPHEME = '/\r\n'
        . '|[\x{1F1E6}-\x{1F1FF}]{2}'
        . '|\p{Extended_Pictographic}(?:\x{200D}\p{Extended_Pictographic}|' . self::EXTEND . ')*'
        . '|[\x{1100}-\x{115F}]+[\x{1160}-\x{11A7}]*[\x{11A8}-\x{11FF}]*'
        . '|.' . self::EXTEND . '*/su';

    /**
     * @return list<string>
     */
    public static function graphemes(string $text): array
    {
        if ($text === '') {
            return [];
        }
        if (preg_match_all(self::GRAPHEME, $text, $m) === false) {
            throw new \InvalidArgumentException('Ad text is not valid UTF-8');
        }

        return $m[0];
    }

    public static function isWide(string $grapheme): bool
    {
        // One byte is one ASCII character, never wide; most ad text is these, so they skip the tests below.
        if (strlen($grapheme) === 1) {
            return false;
        }
        $cp = mb_ord($grapheme, 'UTF-8');
        if ($cp === false) {
            return false;
        }
        if (($cp >= 0x1100 && $cp <= 0x115F) || ($cp >= 0x2E80 && $cp <= 0x303E) || ($cp >= 0x3041 && $cp <= 0x33FF)
            || ($cp >= 0x3400 && $cp <= 0x4DBF) || ($cp >= 0x4E00 && $cp <= 0x9FFF) || ($cp >= 0xA000 && $cp <= 0xA4CF)
            || ($cp >= 0xAC00 && $cp <= 0xD7A3) || ($cp >= 0xF900 && $cp <= 0xFAFF) || ($cp >= 0xFE30 && $cp <= 0xFE4F)
            || ($cp >= 0xFF01 && $cp <= 0xFF60) || ($cp >= 0xFFE0 && $cp <= 0xFFE6) || ($cp >= 0x1F000 && $cp <= 0x1FAFF)
            || ($cp >= 0x20000 && $cp <= 0x3FFFD)) {
            return true;
        }

        // A symbol drawn as an emoji is wide: one drawn so by default (✨ ✅ ⭐) unless FE0E asks for
        // text, one FE0F asks for (❤️, where ❤ alone is text), and a keycap (1️⃣).
        return str_contains($grapheme, "\u{20E3}")
            || (preg_match('/^\p{Emoji_Presentation}/u', $grapheme) === 1 && !str_contains($grapheme, "\u{FE0E}"))
            || (preg_match('/\p{Extended_Pictographic}/u', $grapheme) === 1 && str_contains($grapheme, "\u{FE0F}"));
    }

    /**
     * @param 'plain'|'wide' $how
     */
    public static function count(string $text, string $how): int
    {
        $graphemes = self::graphemes($text);
        if ($how === 'plain') {
            return count($graphemes);
        }
        $n = 0;
        foreach ($graphemes as $g) {
            $n += self::isWide($g) ? 2 : 1;
        }

        return $n;
    }

    public static function wideCount(string $text): int
    {
        $n = 0;
        foreach (self::graphemes($text) as $g) {
            if (self::isWide($g)) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Dynamic text: {KeyWord:Running Shoes} counts as its default; text
     * with no default ({LOCATION(City)}, {COUNTDOWN(...)}) has no fixed
     * length, is left out of the count and is named in `unknown`.
     *
     * @return array{text: string, unknown: list<string>}
     */
    public static function resolveDynamic(string $text): array
    {
        $unknown = [];
        $out = preg_replace_callback('/\{([^{}]*)\}/u', static function (array $m) use (&$unknown): string {
            $inner = $m[1];
            if (preg_match('/^\s*(global_)?countdown\s*\(/iu', $inner) === 1) {
                $unknown[] = $m[0];

                return '';
            }
            $colon = strpos($inner, ':');
            if ($colon !== false) {
                return substr($inner, $colon + 1);
            }
            $unknown[] = $m[0];

            return '';
        }, $text);
        if ($out === null) {
            throw new \InvalidArgumentException('Ad text is not valid UTF-8');
        }

        return ['text' => $out, 'unknown' => $unknown];
    }

    /** Trims what JavaScript's String.prototype.trim does: Unicode spaces and the byte-order mark. */
    public static function trim(string $text): string
    {
        return self::replace('/^[\s\x{FEFF}]+|[\s\x{FEFF}]+$/uD', '', $text);
    }

    public static function lower(string $text): string
    {
        return mb_strtolower($text, 'UTF-8');
    }

    public static function length(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }

    /**
     * preg_replace on text already known to be UTF-8, for a pattern written
     * here: null can only mean a broken pattern or input, so it throws.
     *
     * @param string|list<string> $pattern
     */
    public static function replace(string|array $pattern, string $to, string $text, int $limit = -1): string
    {
        $out = preg_replace($pattern, $to, $text, $limit);
        if ($out === null) {
            throw new \InvalidArgumentException('Ad text could not be read: ' . preg_last_error_msg());
        }

        return $out;
    }

    /**
     * The lines of $text one at a time, split at each \n with a \r before
     * it dropped, without holding them all.
     *
     * @return \Generator<int, string>
     */
    public static function eachLine(string $text): \Generator
    {
        $start = 0;
        while (($nl = strpos($text, "\n", $start)) !== false) {
            $end = $nl > $start && $text[$nl - 1] === "\r" ? $nl - 1 : $nl;
            yield substr($text, $start, $end - $start);
            $start = $nl + 1;
        }
        yield substr($text, $start);
    }

    /**
     * @return list<string> every match of $pattern, whole
     */
    public static function matchAll(string $pattern, string $text): array
    {
        if (preg_match_all($pattern, $text, $m) === false) {
            throw new \InvalidArgumentException('Ad text could not be read: ' . preg_last_error_msg());
        }

        return $m[0];
    }
}
