<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\FirstVisit;
use Prosper202\Click\LatestVisit;
use Prosper202\Database\Connection;
use Random\Randomizer;
use Tests\Support\Property;

/**
 * A click counts once, under its latest visit
 * (documentation/invariants/click.md, CLICK-21): after any order of clicks,
 * re-clicks (the same second included, a clock that went back included) and
 * repairs, the click's record is its greatest click_time, exactly one of its
 * rows is its latest visit, and that is the row every single-click read
 * takes. A click with two latest rows is two clicks in every report sum; one
 * with none is in no report.
 *
 * The writes here are MysqlClickRepository::writeVisitRows()'s rule (a
 * re-click in a second the click has a row at rewrites that row) followed by
 * LatestVisit::refresh(), as recordReClick() runs them; the reads are the
 * real LatestVisit SQL. tests/proofs/click/latest_visit_model.py walks every
 * order of the same operations up to its bound.
 *
 * @group integration
 */
final class LatestVisitIsOneRowIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990721;
    private const CLICK = 99072101;

    public static function setUpBeforeClass(): void
    {
        if (self::connectScratch()) {
            self::cleanUp();
        }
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
    }

    private static function cleanUp(): void
    {
        foreach (['202_clicks', '202_clicks_rotator', '202_click_latest_visits'] as $table) {
            self::q("DELETE FROM $table WHERE click_id = " . self::CLICK);
        }
    }

    public function testAfterAnyOrderOfVisitsTheClickHasOneLatestRow(): void
    {
        Property::forAllSequences(
            'the record is the greatest click_time, one row is latest, and the single-click reads take it',
            static function (): \stdClass {
                self::cleanUp();

                return (object) ['times' => [], 'campaign' => 0];
            },
            // [operation, the visit's second]: a clock that goes back is a smaller second after a larger one.
            static fn (Randomizer $r, int $i): array => [$r->getInt(0, 5) === 0 ? 'repair' : 'visit', 1000 + $r->getInt(0, 3)],
            static function (\stdClass $click, array $operation): void {
                [$name, $time] = $operation;
                $conn = new Connection(self::requireScratch());
                if ($name === 'visit') {
                    $campaign = ++$click->campaign;
                    if (!in_array($time, $click->times, true)) {
                        self::q('INSERT INTO 202_clicks (click_id, user_id, aff_campaign_id, ppc_account_id, click_cpc, click_time)'
                            . ' VALUES (' . self::CLICK . ', ' . self::USER . ", $campaign, 0, 0, $time)");
                    } else {
                        self::q("UPDATE 202_clicks SET aff_campaign_id = $campaign WHERE click_id = " . self::CLICK
                            . ' AND user_id = ' . self::USER . " AND click_time = $time");
                    }
                    $reClick = $click->times !== [];
                    $click->times[] = $time;
                    if ($reClick) {
                        LatestVisit::refresh($conn, self::CLICK);
                    }
                } elseif ($click->times !== []) {
                    LatestVisit::refresh($conn, self::CLICK);
                } else {
                    return;
                }

                $latest = max($click->times);
                $rows = self::column('SELECT click_time FROM 202_clicks WHERE click_id = ' . self::CLICK . ' ORDER BY click_time');
                $seconds = array_values(array_unique($click->times));
                sort($seconds);
                self::assertSame($seconds, $rows, 'one row a second');

                $record = self::column('SELECT click_time FROM 202_click_latest_visits WHERE click_id = ' . self::CLICK);
                if (count($click->times) > 1 || $name === 'repair') {
                    self::assertSame([$latest], $record);
                }
                self::assertSame(
                    [$latest],
                    self::column('SELECT c.click_time FROM 202_clicks AS c WHERE c.click_id = ' . self::CLICK . ' AND ' . LatestVisit::isLatest('c')),
                    'exactly one row is the latest visit'
                );
                self::assertSame([$latest], self::column('SELECT c.click_time FROM ' . LatestVisit::of((string) self::CLICK) . ' AS c'));
                self::assertSame([min($click->times)], self::column('SELECT c.click_time FROM ' . FirstVisit::of((string) self::CLICK) . ' AS c'));
            },
            60,
            10
        );
    }

    /** @return list<int> */
    private static function column(string $sql): array
    {
        $result = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, self::$db->error);

        return array_map(static fn (array $row): int => (int) $row[0], $result->fetch_all());
    }
}
