<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\ClickFilterVerdict;

require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';

/**
 * Group Overview by transaction, by goal and source and by match method adds
 * up to Group Overview by campaign, where a repeat visit's outcomes count on
 * the visitor's real click.
 *
 * @group integration
 */
final class RepeatVisitGroupOverviewIntegrationTest extends TestCase
{
    use RepeatVisitFixture;

    public static function setUpBeforeClass(): void
    {
        self::connectScratch();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::cleanUp();
        self::seedAccounts();
    }

    /** @return array<string, array<string, array<string, float>>> Group Overview's rows by level and key */
    private static function groups(string $show): array
    {
        $w = self::window();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/repeat-visit-pages-runner.php', (string) self::USER, $show, (string) $w['from'], (string) $w['to'], 'groups'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($process);
        $answer = json_decode($out, true);
        self::assertSame([0, '', true], [$code, $err, is_array($answer)], $out . $err);

        return $answer;
    }

    /**
     * A click clicked again has a report row for each visit until it is
     * rolled up again. Every level counts both, but match method, which sums
     * the visits first and has the sales once; no level counts them oftener.
     */
    public function testAClickWithTwoReportRowsIsNotCountedForEachOfThemAgain(): void
    {
        $on = ['campaign' => self::ACCUMULATE_CAMPAIGN];
        self::convert(self::click(1, 0, $on), '4', ['transaction_id' => 'a']);
        self::convert(self::click(2, 15, $on + ['reason' => ClickFilterVerdict::REPEAT_VISIT]), '6', ['transaction_id' => 'b']);
        self::q('CREATE TEMPORARY TABLE rv_again AS SELECT * FROM 202_dataengine WHERE click_id = ' . (self::FIRST_CLICK + 1));
        self::q('UPDATE rv_again SET click_time = click_time + 3600');
        $columns = implode(', ', array_diff(array_column(self::$db->query('SHOW COLUMNS FROM 202_dataengine')->fetch_all(MYSQLI_ASSOC), 'Field'), ['id']));
        self::q("INSERT INTO 202_dataengine ($columns) SELECT $columns FROM rv_again");
        self::q('DROP TEMPORARY TABLE rv_again');
        foreach (['all' => [3, 14, 10], 'real' => [2, 20, 10]] as $show => [$leads, $income, $once]) {
            foreach (self::groups($show) as $level => $rows) {
                self::assertEquals([$leads, $level === 'MATCH_METHOD' ? $once : $income],
                    [array_sum(array_column($rows, 'leads')), array_sum(array_column($rows, 'income'))], "$level, show=$show");
            }
        }
    }
}
