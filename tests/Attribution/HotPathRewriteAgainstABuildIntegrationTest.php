<?php

declare(strict_types=1);

namespace Tests\Attribution;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionRollup;
use Prosper202\Attribution\ModelType;
use Prosper202\Database\Connection;
use Prosper202\Report\RollupDirty;
use Tests\Attribution\Support\AttributionDatabase;

/**
 * A redirect that rewrites a young click without a mark leaves no clean
 * summed hour stale, however long its transaction stays open
 * (documentation/invariants/rollup.md, ROLLUP-09; the model is
 * tests/proofs/rollup/hot_path_seal.py).
 *
 * The redirect is a second, real connection running what the click path
 * runs: RollupDirty::rewriteNeedsMark() under the click's transaction, then
 * the rewrite of the click's campaign. The worker's run is the real one.
 *
 * - Open across the build: the redirect decided while its click was young
 *   and its transaction stays open for hours of the worker's clock. The
 *   build cannot take the fence, sums nothing and defers the account; once
 *   the redirect commits, the next run sums the new campaign.
 * - After the fence: the redirect decides and commits after the build took
 *   its fence and its snapshot (at the build's last clock read), so the
 *   build sums the old campaign; the conversion hour holding the click is
 *   left dirty, and the next run sums the new one.
 *
 * @group integration
 */
final class HotPathRewriteAgainstABuildIntegrationTest extends TestCase
{
    use AttributionDatabase;

    private const CLICK = 777;
    /** The worker's clock when it builds. */
    private const BUILD = 1_728_000_000 + 30 * 3600;
    /** The conversion, in an hour sealed at BUILD; its click is later (a conversion can be dated before its click). */
    private const CONV = self::BUILD - 5 * 3600 + 17;

    private ?\mysqli $redirect = null;
    private int $model = 0;

    protected function tearDown(): void
    {
        if ($this->redirect !== null) {
            $this->redirect->query('ROLLBACK');
            $this->redirect->close();
            $this->redirect = null;
        }
    }

    private function seed(int $clickTime): void
    {
        $this->model = $this->addModel('Last', ModelType::LAST_TOUCH);
        $this->campaign(1);
        $this->campaign(9);
        $this->click(self::CLICK, 1, $clickTime);
        self::fixture('INSERT INTO 202_conversion_logs SET conv_id = 1, click_id = ' . self::CLICK . ', campaign_id = 1, user_id = 1,'
            . ' click_payout = 5, click_time = ' . $clickTime . ', conv_time = ' . self::CONV . ", dedupe_key = 'k1'");
        foreach ([$this->defaultModelId(), $this->model] as $model) {
            self::fixture("INSERT INTO 202_attribution_credits SET conv_id = 1, model_id = $model, click_id = " . self::CLICK
                . ', position = 0, credit = 1, revenue = 5, conv_time = ' . self::CONV);
        }
        self::fixture('INSERT INTO 202_attribution_journeys SET conv_id = 1, position = 0, click_id = ' . self::CLICK . ', click_time = ' . $clickTime);
        self::fixture('INSERT INTO 202_attribution_journey_meta SET conv_id = 1, user_id = 1, conv_time = ' . self::CONV
            . ', touches = 1, built_lookback_days = 30, built_at = 1, truncated = 0, identified = 1');
        (new AttributionRollup($this->conn, static fn (): int => self::BUILD))->sync(1);

        $this->redirect = mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        $this->redirect->query('SET SESSION innodb_lock_wait_timeout = 5');
    }

    /** The click path's rewrite, left open: true when it skipped the mark. */
    private function rewrite(int $now): bool
    {
        $conn = new Connection($this->redirect);
        self::assertTrue($this->redirect->begin_transaction());
        $first = (int) $this->redirect->query('SELECT MIN(click_time) FROM 202_clicks WHERE click_id = ' . self::CLICK)->fetch_row()[0];
        $marks = RollupDirty::rewriteNeedsMark($conn, 1, $first, static fn (): int => $now);
        if ($marks) {
            RollupDirty::click($conn, 1, self::CLICK);
        }
        self::assertTrue($this->redirect->query('UPDATE 202_clicks SET aff_campaign_id = 9 WHERE click_id = ' . self::CLICK));

        return !$marks;
    }

    /** The conversion hour's credit by campaign, as summed: campaign => credit; null when the hour is dirty. */
    private static function summed(int $model): ?array
    {
        $hour = intdiv(self::CONV, 3600);
        if ((int) self::scalar("SELECT COUNT(*) FROM 202_attribution_rollup_dirty WHERE user_id = 1 AND hour_from <= $hour AND hour_to >= $hour") > 0) {
            return null;
        }
        $out = [];
        foreach (self::all('SELECT dim_key, credit FROM 202_attribution_rollup WHERE user_id = 1 AND part = ' . AttributionRollup::PART_CREDITS
            . ' AND dim = ' . AttributionRollup::DIMENSION_CODES['campaign'] . " AND model_id = $model AND grain = 0 AND bucket = $hour") as $r) {
            $out[(string) $r['dim_key']] = (string) $r['credit'];
        }

        return $out;
    }

    private function runAt(int $clock): \Prosper202\Attribution\RollupReport
    {
        return (new AttributionRollup($this->conn, static fn (): int => $clock))->run(60);
    }

    public function testARedirectOpenAcrossTheBuildHoldsTheBuildBack(): void
    {
        $clickTime = self::BUILD - 9 * 3600;
        $this->seed($clickTime);
        // Decided while the click was young, then open for nine hours of the worker's clock.
        self::assertTrue($this->rewrite($clickTime + 60), 'the redirect skipped the mark');
        $wait = self::scalar('SELECT @@SESSION.innodb_lock_wait_timeout');

        $report = $this->runAt(self::BUILD);
        self::assertSame(1, $report->accountsDeferred, 'the build could not take the fence');
        self::assertSame(0, $report->hoursBuilt);
        self::assertSame(0, (int) self::scalar('SELECT built_through_hour FROM 202_attribution_rollup_state WHERE user_id = 1'));
        self::assertSame($wait, self::scalar('SELECT @@SESSION.innodb_lock_wait_timeout'), 'the worker\'s lock wait is put back');

        self::assertTrue($this->redirect->commit());
        $this->runAt(self::BUILD);
        self::assertGreaterThan(intdiv(self::CONV, 3600), (int) self::scalar('SELECT built_through_hour FROM 202_attribution_rollup_state WHERE user_id = 1'));
        self::assertSame(['9' => '1.00000000'], self::summed($this->model), 'summed with the rewrite');
    }

    public function testARedirectAfterTheFenceLeavesTheHourDirty(): void
    {
        // Young at the build's clock: the redirect may skip its mark then.
        $clickTime = self::BUILD - 1800;
        $this->seed($clickTime);
        $skipped = null;
        // The clock reads the build makes inside a transaction: the first is under the fence, the second its
        // frontier's updated_at, after the sums were read. The redirect decides and commits at the second.
        $inside = 0;
        $rollup = new AttributionRollup($this->conn, function () use (&$inside, &$skipped): int {
            if ($this->conn->inTransaction() && ++$inside === 2) {
                $skipped = $this->rewrite(self::BUILD);
                self::assertTrue($this->redirect->commit());
            }

            return self::BUILD;
        });
        $rollup->run(60);
        self::assertGreaterThanOrEqual(2, $inside, 'the fence, then the frontier');
        self::assertTrue($skipped, 'the redirect skipped the mark, after the fence');
        self::assertSame('1', self::scalar('SELECT aff_campaign_id = 9 FROM 202_clicks WHERE click_id = ' . self::CLICK));
        self::assertNull(self::summed($this->model), 'the conversion hour is left dirty');

        // Once the click is old, the hour is summed with the rewrite and left clean.
        $this->runAt(self::BUILD + 3 * 3600);
        self::assertSame(['9' => '1.00000000'], self::summed($this->model));
    }
}
