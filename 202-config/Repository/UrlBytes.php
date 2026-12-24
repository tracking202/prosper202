<?php

declare(strict_types=1);

namespace Prosper202\Repository;

use RuntimeException;

/**
 * A URL as text a database takes.
 */
final class UrlBytes
{
    /** A character of well-formed UTF-8 (Unicode, table 3-7). */
    private const UTF8 = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]'
        . '|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]'
        . '|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

    private function __construct()
    {
    }

    /**
     * $url with each byte that is no UTF-8 written as %XX, which is how a URL
     * spells it. Sent as it is, a permissive server cuts the URL at that
     * byte and a strict one refuses it.
     */
    public static function written(string $url): string
    {
        if (mb_check_encoding($url, 'UTF-8')) {
            return $url;
        }
        $written = preg_replace_callback(
            '/((?:' . self::UTF8 . ')++)|[\s\S]/',
            static fn (array $m): string => ($m[1] ?? '') !== '' ? $m[1] : sprintf('%%%02X', ord($m[0])),
            $url
        );
        if ($written === null) {
            throw new RuntimeException('Writing out the bytes of a URL failed: ' . preg_last_error_msg());
        }

        return $written;
    }
}
