<?php

declare(strict_types=1);

namespace Tests\Click\Filter;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\AddressRange;
use Prosper202\Click\Filter\ClickFilterDecision;
use Prosper202\Click\Filter\ClickFilterEntry;
use Prosper202\Click\Filter\ClickFilterSettings;
use Prosper202\Click\Filter\ClickFilterVerdict;
use Tests\Support\Property;

/**
 * The click filter's whole decision table
 * (documentation/invariants/click.md, CLICK-12): every setting, every kind
 * of list entry and every answer of the three checks. The verdict is the
 * first of: an "always count" entry, an "always filter" entry, a sign-in
 * address, a crawler range, a repeat visit; and a check is asked only when
 * it is switched on and nothing before it decided. The repeat check records
 * the address when it does not filter, so asking it for a click another rule
 * already decided would make that visitor's next click a repeat.
 */
final class ClickFilterDecisionTruthTableTest extends TestCase
{
    public function testEveryCombinationDecidesByTheFirstRuleAndAsksNoFurther(): void
    {
        $bits = [false, true];
        $checked = Property::exhaust(
            'decide() is the first rule that applies, and asks only the checks before it that are switched on',
            (static function () use ($bits): iterable {
                foreach ($bits as $signOn) {
                    foreach ($bits as $crawlerOn) {
                        foreach ($bits as $repeatOn) {
                            foreach (array_keys(ClickFilterSettings::WINDOWS) as $window) {
                                foreach ([null, ClickFilterEntry::COUNT, ClickFilterEntry::FILTER] as $entry) {
                                    foreach ($bits as $signedIn) {
                                        foreach ($bits as $crawler) {
                                            foreach ($bits as $repeat) {
                                                yield [$signOn, $crawlerOn, $repeatOn, $window, $entry, $signedIn, $crawler, $repeat];
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            })(),
            static function (array $case): void {
                [$signOn, $crawlerOn, $repeatOn, $window, $action, $signedIn, $crawler, $repeat] = $case;
                $settings = new ClickFilterSettings($signOn, $crawlerOn, $repeatOn, $window);
                $entry = $action === null ? null : new ClickFilterEntry(7, AddressRange::parse('203.0.113.0/24'), $action, '', 1);
                $asked = [];
                $verdict = ClickFilterDecision::decide(
                    $settings,
                    $entry,
                    static function () use (&$asked, $signedIn): bool {
                        $asked[] = 'sign_in';

                        return $signedIn;
                    },
                    static function () use (&$asked, $crawler): bool {
                        $asked[] = 'crawler';

                        return $crawler;
                    },
                    static function (?int $within) use (&$asked, $repeat): bool {
                        $asked[] = ['repeat', $within];

                        return $repeat;
                    }
                );

                $expectAsked = [];
                if ($action === ClickFilterEntry::COUNT) {
                    $expect = [false, null, 7];
                } elseif ($action === ClickFilterEntry::FILTER) {
                    $expect = [true, ClickFilterVerdict::FILTER_LIST, 7];
                } else {
                    $expect = [false, null, null];
                    $within = $window === ClickFilterSettings::DEFAULT_WINDOW ? null : ClickFilterSettings::WINDOWS[$window];
                    foreach (
                        [
                            [$signOn, 'sign_in', $signedIn, ClickFilterVerdict::SIGN_IN_ADDRESS],
                            [$crawlerOn, 'crawler', $crawler, ClickFilterVerdict::CRAWLER_RANGE],
                            [$repeatOn, ['repeat', $within], $repeat, ClickFilterVerdict::REPEAT_VISIT],
                        ] as [$on, $name, $answer, $reason]
                    ) {
                        if (!$on) {
                            continue;
                        }
                        $expectAsked[] = $name;
                        if ($answer) {
                            $expect = [true, $reason, null];
                            break;
                        }
                    }
                }

                self::assertSame($expect, [$verdict->filtered, $verdict->reason, $verdict->entryId]);
                self::assertSame($expectAsked, $asked);
                self::assertSame($verdict->filtered ? 1 : 0, $verdict->flag());
            }
        );

        self::assertSame(2 ** 3 * 4 * 3 * 2 ** 3, $checked);
    }
}
