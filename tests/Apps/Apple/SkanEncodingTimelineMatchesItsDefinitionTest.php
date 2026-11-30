<?php

declare(strict_types=1);

namespace Tests\Apps\Apple;

use Api\V3\Apps\Apple\SkanEncodingTimeline;
use PHPUnit\Framework\TestCase;
use Tests\Support\Property;

/**
 * decode() against its definition (documentation/invariants/schema.md,
 * SCHEMA-08): a postback received at R decodes under every meaning its
 * value had at any instant of [R - HORIZON, R], and when it had none, under
 * the first one given after R.
 *
 * decode() looks only at the horizon's start and the span edges inside it.
 * The definition here looks at every instant that can differ: all times in
 * the domain are whole even days, so what is in force is constant across
 * each two-day block and one instant per block is all of them.
 */
final class SkanEncodingTimelineMatchesItsDefinitionTest extends TestCase
{
    private const DAY = 86400;
    private const STEP = 2;
    private const GRID = [0, 20, 48, 70];
    private const LAST = 124;
    private const APP = 7;
    private const FINE = 10;

    /** @return list<array{from: int, until: ?int, goal: int}> */
    private static function spans(array $goals): array
    {
        $out = [];
        foreach (self::GRID as $from) {
            foreach ([...self::GRID, null] as $until) {
                if ($until !== null && $until <= $from) {
                    continue;
                }
                foreach ($goals as $goal) {
                    $out[] = ['from' => $from, 'until' => $until, 'goal' => $goal];
                }
            }
        }

        return $out;
    }

    /** @return \Generator<int, array{list<array{from: int, until: ?int, goal: int}>, list<array{from: int, until: ?int, goal: int}>}> */
    private static function timelines(): \Generator
    {
        $account = self::spans([1, 2]);
        $accountSlots = [[]];
        foreach ($account as $a) {
            $accountSlots[] = [$a];
            foreach ($account as $b) {
                $accountSlots[] = [$a, $b];
            }
        }
        $appSlots = [[]];
        foreach (self::spans([3]) as $a) {
            $appSlots[] = [$a];
        }
        foreach ($accountSlots as $acc) {
            foreach ($appSlots as $app) {
                yield [$app, $acc];
            }
        }
    }

    /** The first listed span of the first slot (the app's, then the account's) covering day $t. */
    private static function inForce(array $slots, int $t): ?int
    {
        foreach ($slots as $spans) {
            foreach ($spans as $span) {
                if ($span['from'] <= $t && ($span['until'] === null || $t < $span['until'])) {
                    return $span['goal'];
                }
            }
        }

        return null;
    }

    public function testDecodeIsEveryMeaningInTheHorizonOrTheFirstOneAfter(): void
    {
        self::assertSame(0, SkanEncodingTimeline::HORIZON_DAYS % self::STEP, 'the horizon is a whole number of blocks');
        $decodes = 0;
        $checked = Property::exhaust(
            'decode() equals the definition at every received time, for the app and for the account-wide read',
            self::timelines(),
            static function (array $timeline) use (&$decodes): void {
                [$app, $account] = $timeline;
                $meanings = [];
                foreach ([[self::APP, $app], [0, $account]] as [$appId, $spans]) {
                    foreach ($spans as $span) {
                        $meanings[] = ['app_id' => $appId, 'fine_value' => self::FINE, 'coarse_value' => null, 'goal_id' => $span['goal'],
                            'revenue_override' => null, 'effective_at' => $span['from'] * self::DAY,
                            'retired_at' => $span['until'] === null ? null : $span['until'] * self::DAY];
                    }
                }
                $real = new SkanEncodingTimeline($meanings);
                foreach ([[self::APP, [$app, $account]], [0, [$account]]] as [$asked, $slots]) {
                    for ($r = 0; $r <= self::LAST; $r += self::STEP) {
                        $held = [];
                        for ($t = $r - SkanEncodingTimeline::HORIZON_DAYS; $t <= $r; $t += self::STEP) {
                            $goal = self::inForce($slots, $t);
                            if ($goal !== null) {
                                $held[$goal] = true;
                            }
                        }
                        if (count($held) === 1) {
                            $expected = [SkanEncodingTimeline::DECODED, array_key_first($held), 1];
                        } elseif (count($held) > 1) {
                            $expected = [SkanEncodingTimeline::AMBIGUOUS, null, count($held)];
                        } else {
                            $expected = [SkanEncodingTimeline::UNDECODED, null, 0];
                            for ($t = $r + self::STEP; $t <= max(self::GRID); $t += self::STEP) {
                                $goal = self::inForce($slots, $t);
                                if ($goal !== null) {
                                    $expected = [SkanEncodingTimeline::DECODED, $goal, 1];
                                    break;
                                }
                            }
                        }
                        $got = $real->decode($asked, self::FINE, null, $r * self::DAY);
                        $decodes++;
                        if ([$got['status'], $got['goal_id'], $got['meanings']] !== $expected) {
                            self::assertSame($expected, [$got['status'], $got['goal_id'], $got['meanings']], "app $asked, received on day $r");
                        }
                    }
                }
            }
        );
        self::assertSame((1 + 20 + 400) * (1 + 10), $checked);
        self::assertSame($checked * 2 * 63, $decodes);
    }
}
