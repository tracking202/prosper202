<?php

declare(strict_types=1);

namespace Prosper202\Consent\Signals;

/**
 * An IAB Global Privacy Platform string (the __gpp cookie): its TCF section,
 * and whether any of its US sections says the visitor opted out.
 *
 * Header and section format from "Consent String Specification". US field
 * positions from the published section specifications as IAB Tech Lab's own
 * encoder writes them (@iabgpp/cmpapi 3.2.0; GppStringTest's vectors are its
 * output), and usnat version 3 from the US National specification of
 * November 2026. A version not listed here is unreadable, not guessed.
 */
final class GppString
{
    private const HEADER_TYPE = 3;
    private const HEADER_VERSION = 1;
    private const TCF_EU = 2;
    private const USP_V1 = 6;
    private const US_NAT = 7;

    /** Each US section's opt-outs of sale, of sharing and of targeted advertising: section id => bit positions. */
    private const OPT_OUTS = [
        7 => [18, 20, 22],
        8 => [12, 14],
        9 => [12, 14], 10 => [12, 14], 12 => [12, 14], 13 => [12, 14], 14 => [12, 14], 15 => [12, 14],
        16 => [12, 14], 17 => [12, 14], 19 => [12, 14], 20 => [12, 14], 21 => [12, 14], 22 => [12, 14], 23 => [12, 14],
        11 => [14, 16], 18 => [14, 16],
        24 => [16, 18], 25 => [16, 18], 26 => [16, 18], 27 => [16, 18],
    ];

    /** Sections whose second segment, if any, is not Global Privacy Control. */
    private const WITHOUT_GPC = [9, 11, 13, 25, 26, 27];

    private function __construct()
    {
    }

    /**
     * @param string|null $applicable the __gpp_sid cookie: the sections in
     *        force. Null or unreadable, every section in the string counts.
     * @return array{tcf: ?SignalAnswer, us: ?SignalAnswer}
     */
    public static function answers(string $string, ?string $applicable): array
    {
        $unreadable = ['tcf' => SignalAnswer::Unreadable, 'us' => SignalAnswer::Unreadable];
        $parts = explode('~', $string);
        $header = BitString::fromBase64Url(array_shift($parts));
        if ($header === null || $header->int(0, 6) !== self::HEADER_TYPE || $header->int(6, 6) !== self::HEADER_VERSION) {
            return $unreadable;
        }
        $ids = $header->fibonacciRange(12);
        if ($ids === null || count($ids) !== count($parts)) {
            return $unreadable;
        }
        $inForce = $applicable !== null && preg_match('/^\d{1,3}(?:[,_]\d{1,3})*$/D', $applicable) === 1
            ? array_map(intval(...), preg_split('/[,_]/', $applicable) ?: [])
            : $ids;
        $tcf = [];
        $us = [];
        foreach (array_combine($ids, $parts) as $id => $section) {
            if (!in_array($id, $inForce, true)) {
                continue;
            }
            if ($id === self::TCF_EU) {
                $tcf[] = TcfString::answer($section);
            } elseif ($id === self::USP_V1) {
                $us[] = UsPrivacyString::answer($section);
            } elseif (isset(self::OPT_OUTS[$id])) {
                $us[] = self::usSection($id, $section);
            }
        }

        return ['tcf' => SignalAnswer::strictest(...$tcf), 'us' => SignalAnswer::strictest(...$us)];
    }

    private static function usSection(int $id, string $section): SignalAnswer
    {
        $segments = explode('.', $section);
        $core = BitString::fromBase64Url($segments[0]);
        if ($core === null) {
            return SignalAnswer::Unreadable;
        }
        $version = $core->int(0, 6);
        if ($id === self::US_NAT && $version === self::US_NAT && $core->int(6, 6) === 3) {
            // Version 3: a header segment (section id, version, subsections), then the core.
            array_shift($segments);
            $core = BitString::fromBase64Url($segments[0] ?? '');
            $positions = [8];
        } elseif ($version === 1 || ($id === self::US_NAT && $version === 2)) {
            $positions = self::OPT_OUTS[$id];
        } else {
            return SignalAnswer::Unreadable;
        }
        $answer = SignalAnswer::Yes;
        foreach ($positions as $at) {
            $value = $core?->int($at, 2);
            if ($value === null || $value === 3) {
                return SignalAnswer::Unreadable;
            }
            $answer = $value === 1 ? SignalAnswer::No : $answer;
        }
        // Global Privacy Control, in a segment of its own.
        $rest = in_array($id, self::WITHOUT_GPC, true) ? [] : array_slice($segments, 1);
        foreach ($rest as $segment) {
            $bits = BitString::fromBase64Url($segment);
            if ($bits === null) {
                return SignalAnswer::Unreadable;
            }
            if ($bits->int(0, 2) === 1 && $bits->int(2, 1) === 1) {
                $answer = SignalAnswer::No;
            }
        }

        return $answer;
    }
}
