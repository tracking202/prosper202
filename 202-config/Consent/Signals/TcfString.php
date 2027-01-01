<?php

declare(strict_types=1);

namespace Prosper202\Consent\Signals;

/**
 * The core segment of an IAB TCF v2 consent string (the euconsent-v2 cookie,
 * and the tcfeuv2 section of a GPP string). Field positions from "Consent
 * string and vendor list formats v2", "The Core String".
 */
final class TcfString
{
    private const IS_SERVICE_SPECIFIC = 138;
    private const PURPOSES_CONSENT = 152;
    /** PurposesConsent and the fields after it, up to MaxVendorId's end. */
    private const SHORTEST_CORE = 230;
    /** The publisher's own purposes: SegmentType Int(3), then PubPurposesConsent. */
    private const PUBLISHER_SEGMENT = 3;
    /** Storing on the device, and measuring content: what landing.php asks the page's tool for. */
    private const PURPOSES = [1, 7];

    private function __construct()
    {
    }

    public static function answer(string $string): SignalAnswer
    {
        $segments = explode('.', $string);
        $core = BitString::fromBase64Url($segments[0]);
        if ($core === null || $core->int(0, 6) !== 2 || $core->length() < self::SHORTEST_CORE) {
            return SignalAnswer::Unreadable;
        }
        // Global-scope strings are no longer valid.
        if ($core->int(self::IS_SERVICE_SPECIFIC, 1) !== 1) {
            return SignalAnswer::Unreadable;
        }
        // Per purpose, the general consent or the publisher's own, as landing.php reads the page's tool.
        $sets = [[$core, self::PURPOSES_CONSENT]];
        foreach (array_slice($segments, 1) as $segment) {
            $bits = BitString::fromBase64Url($segment);
            if ($bits !== null && $bits->int(0, 3) === self::PUBLISHER_SEGMENT) {
                $sets[] = [$bits, 3];
            }
        }
        foreach (self::PURPOSES as $purpose) {
            $given = false;
            foreach ($sets as [$bits, $at]) {
                $given = $given || $bits->int($at + $purpose - 1, 1) === 1;
            }
            if (!$given) {
                return SignalAnswer::No;
            }
        }

        return SignalAnswer::Yes;
    }
}
