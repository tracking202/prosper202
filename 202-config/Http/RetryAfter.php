<?php

declare(strict_types=1);

namespace Prosper202\Http;

/** A Retry-After header (RFC 9110: delay-seconds or an HTTP-date). */
final class RetryAfter
{
    /** Seconds from $now, at least 0; null when there is none or it reads as neither. */
    public static function seconds(?string $header, float $now): ?int
    {
        $header = trim((string) $header);
        if (preg_match('/^[0-9]{1,10}$/D', $header) === 1) {
            return (int) $header;
        }
        $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $header, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('D, d M Y H:i:s \G\M\T') !== $header) {
            return null;
        }

        return max(0, $date->getTimestamp() - (int) floor($now));
    }
}
