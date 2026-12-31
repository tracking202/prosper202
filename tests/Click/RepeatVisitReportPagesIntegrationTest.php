<?php

declare(strict_types=1);

namespace Tests\Click;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Click\Filter\ClickFilterVerdict;
use Prosper202\Conversion\MysqlConversionRepository;

require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';

/**
 * The report pages count a repeat visit's outcomes where the REST summary
 * does: Overview, Analyze, Breakdown, Day and Week Parting, Group Overview
 * (its ledger levels too), Rotator Breakdown and the Visitors list. Each
 * page runs in a child process (fixtures/repeat-visit-pages-runner.php).
 *
 * @group integration
 */
final class RepeatVisitReportPagesIntegrationTest extends TestCase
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
        $repeat = ['reason' => ClickFilterVerdict::REPEAT_VISIT];
        // A sale moved onto a real click that had converted (replaced there).
        $real = self::click(1, 0);
        self::convert($real, '10', ['transaction_id' => 'own']);
        self::convert(self::click(2, 15, $repeat), '25', ['transaction_id' => 'moved']);
        // Two sales added up, hours apart, by postbacks that lift the filter.
        $real = self::click(3, 60, ['campaign' => self::ACCUMULATE_CAMPAIGN, 'cpa' => true, 'cpc' => '0']);
        self::convert($real, '3', ['transaction_id' => 'a'], cpa: '1.5');
        self::convert(
            self::click(4, 135, $repeat + ['campaign' => self::ACCUMULATE_CAMPAIGN, 'cpa' => true, 'cpc' => '0']),
            '4',
            ['transaction_id' => 'b'],
            cpa: '1.5'
        );
        // No real click on the campaign: it counts where it happened.
        self::convert(self::click(5, 200, $repeat + ['campaign' => self::SECOND_CAMPAIGN]), '7', ['transaction_id' => 'c']);
        // A real click with a repeat visit whose only conversion was deleted.
        $kept = self::click(6, 220, ['visitor' => 6, 'ip' => self::SECOND_IP]);
        self::convert($kept, '6', ['transaction_id' => 'kept']);
        $gone = self::convert(self::click(7, 230, $repeat + ['visitor' => 6, 'ip' => self::SECOND_IP]), '99', ['transaction_id' => 'gone']);
        (new MysqlConversionRepository(self::conn()))->softDelete($gone, self::USER);
        // A bot's sale is nobody's.
        self::convert(self::click(8, 240, ['bot' => 1]), '1000', ['transaction_id' => 'bot']);
    }

    /** @return array<string, array<string, float|int|string>> */
    private static function pages(string $show): array
    {
        $w = self::window();
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/repeat-visit-pages-runner.php', (string) self::USER, $show, (string) $w['from'], (string) $w['to']],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($process);
        $answer = json_decode($out, true);
        self::assertSame([0, true], [$code, is_array($answer)], $out . $err);

        return $answer;
    }

    /** @return iterable<string, array{string, array<string, float>}> */
    public static function shows(): iterable
    {
        yield 'real' => ['real', ['clicks' => 3.0, 'leads' => 4.0, 'income' => 45.0, 'cost' => 2.5]];
        yield 'filtered' => ['filtered', ['clicks' => 5.0, 'leads' => 1.0, 'income' => 1000.0, 'cost' => 2.0]];
        yield 'all' => ['all', ['clicks' => 8.0, 'leads' => 7.0, 'income' => 1055.0, 'cost' => 6.0]];
    }

    /**
     * @dataProvider shows
     * @param array<string, float> $expected
     */
    public function testEveryPageTotalsWhatTheApiDoes(string $show, array $expected): void
    {
        $w = self::window();
        $summary = (new ReportsController(self::requireScratch(), self::USER))
            ->summary(['time_from' => (string) $w['from'], 'time_to' => (string) $w['to'], 'show' => $show])['data'];
        self::assertEquals($expected, [
            'clicks' => (float) $summary['total_clicks'], 'leads' => (float) $summary['total_leads'],
            'income' => (float) $summary['total_income'], 'cost' => (float) $summary['total_cost'],
        ]);

        $pages = self::pages($show);
        self::assertSame(['count' => (int) $expected['clicks'], 'listed' => (int) $expected['clicks']], $pages['visitors']);
        unset($pages['visitors']);
        self::assertCount(12, $pages);
        foreach ($pages as $page => $total) {
            self::assertEqualsWithDelta($expected, $total, 0.00001, "show=$show $page");
        }
    }
}
