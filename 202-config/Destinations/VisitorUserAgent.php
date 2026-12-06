<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\InboundLog\InboundReplay;

/**
 * The visitor's browser as a conversion's own request named it, or null:
 * only a conversion pixel loaded by the visitor's browser (pixel_type 1, the
 * image pixel, or 3, the universal pixel, under a source that is a pixel)
 * carries the visitor's user agent. A postback, an API call, an upload or a
 * conversion recorded again from the inbound log carries a server's, which
 * is not the visitor and is never sent as theirs.
 */
final class VisitorUserAgent
{
    private const BROWSER_SOURCES = [ConversionSource::PIXEL, ConversionSource::UNIVERSAL_PIXEL, ConversionSource::LEGACY_PIXEL];
    private const BROWSER_PIXEL_TYPES = [1, 3];
    private const MAX_LENGTH = 512;

    private function __construct()
    {
    }

    /** From 202_conversion_logs' source, pixel_type and user_agent as read. */
    public static function of(mixed $source, mixed $pixelType, mixed $userAgent): ?string
    {
        $kind = is_string($source) ? ConversionSource::tryFrom($source) : null;
        if ($kind === null || !in_array($kind, self::BROWSER_SOURCES, true)) {
            return null;
        }
        $type = is_int($pixelType) ? $pixelType : (is_string($pixelType) && preg_match('/\A[0-9]{1,3}\z/D', $pixelType) === 1 ? (int) $pixelType : null);
        if ($type === null || !in_array($type, self::BROWSER_PIXEL_TYPES, true)) {
            return null;
        }
        if (!is_string($userAgent)) {
            return null;
        }
        $agent = trim($userAgent);
        if ($agent === '' || $agent === InboundReplay::USER_AGENT || strlen($agent) > self::MAX_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $agent) === 1) {
            return null;
        }

        return $agent;
    }
}
