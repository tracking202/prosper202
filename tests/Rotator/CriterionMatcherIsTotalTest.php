<?php

declare(strict_types=1);

namespace Tests\Rotator;

use PHPUnit\Framework\TestCase;
use Prosper202\Rotator\CriterionMatcher;
use Prosper202\Rotator\VisitorFacts;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * Whatever a criteria row holds, the matcher answers yes or no and the
 * redirect goes on: a stored row nobody validated (a type from another
 * version, a referer pattern that is no pattern, an address that is none)
 * must not end a visitor's click with an error
 * (documentation/invariants/rotator.md, ROTATOR-20).
 */
final class CriterionMatcherIsTotalTest extends TestCase
{
    public function testAnyStoredRowsAndAnyVisitorGetAnAnswerAndEveryNoticeIsAnError(): void
    {
        $text = static function (Randomizer $r): string {
            $from = ['', 'ALL', 'all', 'is', 'is_not', 'US', '(', '[a-', "\x01", '*', '203.0.113.5', '10.1/16', '1.2.3.4/33', '::1/129',
                '-', 'a-b', '999.1.1.1', ',', ' , ', "\xff\xfe", 'true', 'filtered', '(?<n>', str_repeat('(a*)*', 6) . 'b', '%20', '0', "\0"];
            $out = '';
            for ($n = $r->getInt(0, 3), $i = 0; $i < $n; $i++) {
                $out .= $from[$r->getInt(0, count($from) - 1)] . [',', '', ' '][$r->getInt(0, 2)];
            }

            return $out;
        };
        $types = [...array_keys(CriterionMatcher::TYPES), 'unknown', '', 'COUNTRY'];
        $answer = static fn (Randomizer $r): ?bool => [true, false, null][$r->getInt(0, 2)];

        set_error_handler(static function (int $level, string $message): bool {
            throw new \ErrorException($message, 0, $level);
        });
        try {
            Property::forAll(
                'CriterionMatcher::rule() returns a bool for any rows and any visitor, raising nothing',
                static function (Randomizer $r) use ($text, $types, $answer): array {
                    $criteria = [];
                    for ($n = $r->getInt(0, 4), $i = 0; $i < $n; $i++) {
                        $row = ['type' => $types[$r->getInt(0, count($types) - 1)], 'statement' => ['is', 'is_not', '', 'IS'][$r->getInt(0, 3)], 'value' => $text($r)];
                        if ($r->getInt(0, 9) === 0) {
                            unset($row[['type', 'statement', 'value'][$r->getInt(0, 2)]]);
                        }
                        $criteria[] = $row;
                    }
                    $filtered = $answer($r);
                    $fraud = $answer($r);
                    $linked = $r->getInt(0, 3) !== 0;

                    return [$criteria, new VisitorFacts(
                        ['203.0.113.5', '2001:db8::1', '', 'not an address'][$r->getInt(0, 3)],
                        $r->getInt(0, 3) === 0 ? [] : ['country' => $text($r), 'country_code' => ['US', 'DE', ''][$r->getInt(0, 2)],
                            'region' => $text($r), 'city' => $text($r), 'is_european_union' => [true, false, null, 'Unknown'][$r->getInt(0, 3)]],
                        [null, '', 'Comcast Cable, LLC'][$r->getInt(0, 2)],
                        $text($r),
                        $text($r),
                        $text($r),
                        $linked ? ['c1' => $text($r), 'utm_source' => ['nested' => 'array'], 'c2' => '0'] : null,
                        $linked ? $text($r) : null,
                        $linked ? $text($r) : null,
                        static fn (): ?bool => $filtered,
                        static fn (): ?bool => $fraud,
                        $r->getInt(0, 1) === 1,
                    )];
                },
                static function (array $input): void {
                    self::assertIsBool(CriterionMatcher::rule($input[0], $input[1]));
                },
                5000
            );
        } finally {
            restore_error_handler();
        }
    }
}
