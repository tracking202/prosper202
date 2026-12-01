<?php

declare(strict_types=1);

namespace Tests\Attribution;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionReports;
use Prosper202\Attribution\AttributionRollup;
use Prosper202\Attribution\ModelType;
use Prosper202\Report\RollupDirty;
use Random\Randomizer;
use Tests\Attribution\Support\AttributionDatabase;
use Tests\Support\Property;
use Tests\Support\Shrink;

/**
 * A breakdown by any click dimension sums to its totals: one row per click,
 * the one LatestVisit::rowEach() chooses (documentation/invariants/rollup.md,
 * ROLLUP-17).
 *
 * The rows are written as a database written before 1.9.79 holds them: a
 * click's visits in any seconds, two or three of them in one second with
 * different campaigns, sources and costs, a record of the latest visit or
 * none (the backfill has not reached it). Conversions credit one click or
 * two, under the default model and a last-touch one, and the rollup is
 * summed at any point between the writes, each write marking what it
 * changes as the real writers do.
 *
 * After every sequence, for every dimension, both models, both cohorts, and
 * the rollup used and not: the credit and revenue the rows sum are the
 * totals' (every credited click has a row here; a credit whose click is gone
 * is in the totals only, as ClickRetention keeps it); the two paths answer
 * the same rows; and the clicks and cost every dimension sums are the ones
 * counted here, in PHP, one row of each click's latest second, chosen by the
 * order LatestVisit::orderBy() names.
 *
 * @group integration
 */
final class BreakdownsSumToTheirTotalsIntegrationTest extends TestCase
{
    use AttributionDatabase;

    private const HOUR = 480_000;
    private const NOW = (self::HOUR + 100) * 3600;
    /** Seconds a visit or a conversion is at: two share one, and three hours. */
    private const TIMES = [self::HOUR * 3600 + 10, self::HOUR * 3600 + 20, (self::HOUR + 1) * 3600 + 5, (self::HOUR + 2) * 3600 + 7];
    private const CLICKS = [101, 102, 103];

    private int $model = 0;
    private int $default = 0;
    private int $conversions = 0;
    private int $checked = 0;

    public function testEveryBreakdownSumsToItsTotalsAfterAnySequence(): void
    {
        $this->default = $this->defaultModelId();
        $this->model = $this->addModel('Last', ModelType::LAST_TOUCH);
        foreach ([1, 2, 3] as $id) {
            $this->campaign($id);
        }
        $ties = 0;
        Property::forAll(
            'a breakdown by any click dimension sums to its totals, whatever the rows',
            static function (Randomizer $r): array {
                $ops = [];
                for ($n = $r->getInt(1, 10), $i = 0; $i < $n; $i++) {
                    $kind = $r->getInt(0, 9);
                    $ops[] = match (true) {
                        // [visit, click, time, campaign, source, cpc, bot, record the latest visit]
                        $kind <= 4 => ['visit', self::CLICKS[$r->getInt(0, 2)], self::TIMES[$r->getInt(0, 3)],
                            $r->getInt(1, 3), $r->getInt(0, 2), ['0.10000', '0.25000', '0.05000'][$r->getInt(0, 2)],
                            $r->getInt(0, 5) === 0 ? 1 : 0, $r->getInt(0, 3) !== 0],
                        // [convert, converting click, earlier touch, conv_time, amount in cents]
                        $kind <= 7 => ['convert', self::CLICKS[$r->getInt(0, 2)], self::CLICKS[$r->getInt(0, 2)],
                            self::TIMES[$r->getInt(0, 3)], $r->getInt(1, 9999)],
                        default => ['build'],
                    };
                }

                return $ops;
            },
            function (array $ops) use (&$ties): void {
                $this->resetRows();
                foreach ($ops as $op) {
                    $this->apply($op);
                }
                if ((int) self::scalar('SELECT COUNT(*) FROM (SELECT 1 FROM 202_clicks GROUP BY click_id, click_time HAVING COUNT(*) > 1) t') > 0) {
                    $ties++;
                }
                $this->assertBreakdownsSumToTheirTotals();
            },
            30,
            Shrink::list(...)
        );
        self::assertGreaterThan(0, $ties, 'no sequence held two rows of a click in one second');
        self::assertGreaterThan(0, $this->checked);
    }

    /**
     * Sums made before the fix are stale (CLAUDE.md #31): the 1.9.81 rung
     * queues every built hour for a background re-sum
     * (AttributionRollup::markEveryBuiltHour()). A queued hour is not dirty:
     * reports keep reading the rollup, off only where it was off before, and
     * once the worker has summed it again a breakdown equals the full
     * computation. A second run of the step adds nothing.
     */
    public function testTheUpgradeSumsEveryBuiltHourAgainInTheBackground(): void
    {
        $this->default = $this->defaultModelId();
        $this->model = $this->addModel('Last', ModelType::LAST_TOUCH);
        $this->campaign(1);
        $this->campaign(2);
        $this->resetRows();
        foreach ([1, 2] as $campaign) {
            // Two rows of click 101 in its latest second, each latest.
            $this->apply(['visit', 101, self::TIMES[0], $campaign, 0, '0.10000', 0, false]);
        }
        $this->apply(['convert', 101, 101, self::TIMES[0], 1000]);
        $this->apply(['visit', 102, self::TIMES[2], 2, 1, '0.25000', 0, true]);
        $this->apply(['convert', 102, 102, self::TIMES[2], 300]);
        $this->build();
        $range = [self::HOUR * 3600, (self::HOUR + 3) * 3600 - 1];
        $breakdown = function (bool $rollup) use ($range): array {
            $reports = new AttributionReports($this->conn, $rollup);
            $all = $reports->breakdownAll(1, $this->model, null, $this->default, 'campaign', ...$range, ...[AttributionReports::COHORT_CONVERSION, 'UTC']);

            return [$all, $reports->lastServedHours()];
        };
        $credit = static fn (array $all): int => array_sum(array_map(static fn (array $r): int => self::units($r['attributed_conversions'], 8), $all['rows']));
        [$right] = $breakdown(true);
        self::assertSame(200_000_000, $credit($right));

        // The hour as a build before the fix left it: click 101's credit once for each row.
        self::fixture('UPDATE 202_attribution_rollup SET n = 2, credit = 2, revenue = 20 WHERE part = ' . AttributionRollup::PART_CREDITS
            . ' AND dim = ' . AttributionRollup::DIMENSION_CODES['campaign'] . ' AND model_id = ' . $this->model
            . ' AND grain = 0 AND bucket = ' . self::HOUR);
        [$stale] = $breakdown(true);
        self::assertSame(300_000_000, $credit($stale), 'the stale sum is served while the hour is clean');

        // Accounts with a built frontier: this one, and one never summed past hour 0.
        self::fixture('INSERT INTO 202_attribution_rollup_state SET user_id = 2, built_through_hour = 0, updated_at = 1');
        self::assertSame(1, AttributionRollup::markEveryBuiltHour($this->conn));
        self::assertSame(0, AttributionRollup::markEveryBuiltHour($this->conn), 'a second run adds nothing');
        $built = (int) self::scalar('SELECT built_through_hour FROM 202_attribution_rollup_state WHERE user_id = 1');
        self::assertSame([['1', '0', (string) ($built - 1)]], array_map('array_values', self::all('SELECT user_id, hour_from, hour_to FROM 202_attribution_rollup_resum')));
        self::assertSame(0, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup_dirty'), 'nothing is dirty');

        // Right after the upgrade: still served from the rollup, as it was.
        [$after, $served] = $breakdown(true);
        self::assertGreaterThan(0, $served, 'served from the rollup');
        self::assertEquals($stale, $after, 'the same answer as before the upgrade');

        // The worker sums the queue again; then the rollup is the full computation.
        $this->build();
        self::assertSame(0, (int) self::scalar('SELECT COUNT(*) FROM 202_attribution_rollup_resum'), 'the queue is done');
        [$summed, $served] = $breakdown(true);
        [$full] = $breakdown(false);
        self::assertGreaterThan(0, $served, 'read from the rollup');
        self::assertSame(200_000_000, $credit($summed), 'each credit once');
        self::assertEquals($full, $summed, 'the rollup equals the full computation');
        $this->resetRows();
    }

    /** @param list<mixed> $op */
    private function apply(array $op): void
    {
        if ($op[0] === 'visit') {
            self::fixture('INSERT INTO 202_clicks SET click_id = ' . $op[1] . ', user_id = 1, aff_campaign_id = ' . $op[3]
                . ', ppc_account_id = ' . $op[4] . ', landing_page_id = 0, click_payout = 0, click_cpc = ' . $op[5]
                . ', click_bot = ' . $op[6] . ', click_time = ' . $op[2]);
            // Recorded as LatestVisit::refresh() records it, and always once a record exists: only rows
            // written before 1.9.79 have none.
            if ($op[7] || (int) self::scalar('SELECT COUNT(*) FROM 202_click_latest_visits WHERE click_id = ' . $op[1]) > 0) {
                self::fixture('INSERT INTO 202_click_latest_visits (click_id, click_time) SELECT click_id, MAX(click_time)'
                    . ' FROM 202_clicks WHERE click_id = ' . $op[1] . ' GROUP BY click_id'
                    . ' ON DUPLICATE KEY UPDATE click_time = GREATEST(202_click_latest_visits.click_time, VALUES(click_time))');
            }
            RollupDirty::click($this->conn, 1, $op[1]);
        } elseif ($op[0] === 'convert') {
            $this->credit($op[1], $op[2], $op[3], $op[4]);
        } else {
            $this->build();
        }
    }

    /** One conversion: a credit of 1 on $click, or 0.5 and 0.5 with $earlier, under both models. */
    private function credit(int $click, int $earlier, int $convTime, int $amount): void
    {
        if ((int) self::scalar("SELECT COUNT(*) FROM 202_clicks WHERE click_id IN ($click, $earlier)") === 0) {
            return;
        }
        if ((int) self::scalar("SELECT COUNT(*) FROM 202_clicks WHERE click_id = $earlier") === 0) {
            $earlier = $click;
        }
        if ((int) self::scalar("SELECT COUNT(*) FROM 202_clicks WHERE click_id = $click") === 0) {
            $click = $earlier;
        }
        $conv = 9000 + ++$this->conversions;
        $revenue = self::fiveDecimals($amount * 1000);
        $half = self::fiveDecimals(intdiv($amount * 1000, 2));
        $rest = self::fiveDecimals(self::units($revenue, 5) - self::units($half, 5));
        self::fixture("INSERT INTO 202_conversion_logs SET conv_id = $conv, click_id = $click, campaign_id = 1, user_id = 1,
            click_payout = $revenue, click_time = $convTime, conv_time = $convTime, dedupe_key = 'k$conv'");
        $touches = $earlier === $click ? [[$click, '1.00000000', $revenue]] : [[$earlier, '0.50000000', $half], [$click, '0.50000000', $rest]];
        foreach ([$this->default, $this->model] as $model) {
            foreach ($touches as $position => [$id, $credit, $money]) {
                self::fixture("INSERT INTO 202_attribution_credits SET conv_id = $conv, model_id = $model, click_id = $id,
                    position = $position, credit = $credit, revenue = $money, conv_time = $convTime");
            }
        }
        foreach ($touches as $position => [$id]) {
            self::fixture("INSERT INTO 202_attribution_journeys SET conv_id = $conv, position = $position, click_id = $id, click_time = $convTime");
        }
        self::fixture("INSERT INTO 202_attribution_journey_meta SET conv_id = $conv, user_id = 1, conv_time = $convTime,
            touches = " . count($touches) . ', built_lookback_days = 30, built_at = 1, truncated = 0, identified = 1');
        RollupDirty::timeRange($this->conn, 1, $convTime, $convTime);
    }

    private function build(): void
    {
        $rollup = new AttributionRollup($this->conn, static fn (): int => self::NOW);
        $rollup->sync(1);
        $rollup->resolveDirtyClicks(self::NOW + 60);
        $rollup->rebuildDirty(1, self::NOW + 60);
        $rollup->advance(1, self::NOW + 60);
        $rollup->resumQueued(1, self::NOW + 60);
    }

    private function resetRows(): void
    {
        foreach (['202_clicks', '202_click_latest_visits', '202_conversion_logs', '202_attribution_credits',
            '202_attribution_journeys', '202_attribution_journey_meta', '202_attribution_rollup', '202_attribution_rollup_state',
            '202_attribution_rollup_overrides', '202_attribution_rollup_dirty', '202_attribution_rollup_dirty_clicks',
            '202_attribution_rollup_resum'] as $t) {
            self::fixture("DELETE FROM $t");
        }
    }

    private function assertBreakdownsSumToTheirTotals(): void
    {
        $this->build();
        [$clicks, $cost] = self::countedHere();
        $from = self::HOUR * 3600;
        $to = (self::HOUR + 4) * 3600 - 1;
        foreach (array_keys(AttributionRollup::DIMENSION_CODES) as $dimension) {
            foreach ([$this->model, null] as $model) {
                foreach ([AttributionReports::COHORT_CONVERSION, AttributionReports::COHORT_CLICK] as $cohort) {
                    $answers = [];
                    foreach ([true, false] as $rollup) {
                        $reports = new AttributionReports($this->conn, $rollup);
                        $all = $reports->breakdownAll(1, $model, null, $this->default, $dimension, $from, $to, $cohort, 'UTC');
                        $where = "$dimension, model " . ($model ?? 'effective') . ", $cohort cohort, rollup " . ($rollup ? 'on' : 'off');
                        self::assertSame(
                            self::units($all['totals']['attributed_conversions'], 8),
                            array_sum(array_map(static fn (array $r): int => self::units($r['attributed_conversions'], 8), $all['rows'])),
                            "credit: $where"
                        );
                        self::assertSame(
                            self::units($all['totals']['attributed_revenue'], 5),
                            array_sum(array_map(static fn (array $r): int => self::units($r['attributed_revenue'], 5), $all['rows'])),
                            "revenue: $where"
                        );
                        self::assertSame($clicks, array_sum(array_column($all['rows'], 'clicks')), "clicks: $where");
                        self::assertSame($cost, array_sum(array_map(static fn (array $r): int => self::units($r['cost'], 5), $all['rows'])), "cost: $where");
                        $answers[] = $all;
                        $this->checked++;
                    }
                    self::assertEquals($answers[0], $answers[1], "the rollup and the full computation: $dimension");
                }
            }
        }
    }

    /**
     * The clicks and cost of a breakdown counted here: each click's rows at
     * or after its recorded latest visit (every row when none is recorded),
     * one row per second, the first in LatestVisit's order, bots left out.
     *
     * @return array{int, int}
     */
    private static function countedHere(): array
    {
        $latest = [];
        foreach (self::all('SELECT click_id, click_time FROM 202_click_latest_visits') as $r) {
            $latest[(int) $r['click_id']] = (int) $r['click_time'];
        }
        $seconds = [];
        foreach (self::all('SELECT click_id, click_time, aff_campaign_id, ppc_account_id, landing_page_id, click_cpc, click_bot FROM 202_clicks') as $r) {
            $id = (int) $r['click_id'];
            if ((int) $r['click_time'] < ($latest[$id] ?? 0)) {
                continue;
            }
            $seconds[$id . '@' . $r['click_time']][] = $r;
        }
        $clicks = 0;
        $cost = 0;
        foreach ($seconds as $rows) {
            usort($rows, static fn (array $a, array $b): int => [(int) $a['aff_campaign_id'], (int) $a['ppc_account_id'],
                (int) $a['landing_page_id'], self::units($a['click_cpc'], 5), (int) $a['click_bot']]
                <=> [(int) $b['aff_campaign_id'], (int) $b['ppc_account_id'], (int) $b['landing_page_id'],
                    self::units($b['click_cpc'], 5), (int) $b['click_bot']]);
            if ((int) $rows[0]['click_bot'] === 0) {
                $clicks++;
                $cost += self::units($rows[0]['click_cpc'], 5);
            }
        }

        return [$clicks, $cost];
    }

    private static function fiveDecimals(int $units): string
    {
        return sprintf('%d.%05d', intdiv($units, 100000), $units % 100000);
    }

    private static function units(mixed $amount, int $places): int
    {
        self::assertMatchesRegularExpression('/^\d+\.\d{' . $places . '}$/D', (string) $amount);

        return (int) str_replace('.', '', (string) $amount);
    }
}

