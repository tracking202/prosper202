<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\FatigueController;
use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Report\Fatigue\FatigueModel;
use Tests\Report\Fatigue\FatigueCases;

/**
 * GET /reports/fatigue without a server: its dimensions are joined as the
 * breakdown joins them, every malformed parameter is refused by name before
 * anything is read (CLAUDE.md #4), and the answer carries no figure JSON
 * cannot (an infinite crossing is a null day count).
 */
final class FatigueControllerTest extends TestCase
{
    public function testEachDimensionIsJoinedAndSanitizedAsTheBreakdownDoes(): void
    {
        $breakdowns = (new \ReflectionClassConstant(ReportsController::class, 'BREAKDOWNS'))->getValue();
        $joins = (new \ReflectionClassConstant(FatigueController::class, 'JOINS'))->getValue();
        $dimensionJoin = new \ReflectionMethod(ReportsController::class, 'dimensionJoin');
        self::assertSame(array_keys(FatigueController::DIMENSIONS), array_keys($joins));
        self::assertSame(['ad', ...array_keys(FatigueController::DIMENSIONS)], FatigueController::BY);
        foreach (FatigueController::DIMENSIONS as $name => $dimension) {
            $theirs = $breakdowns[$name];
            unset($theirs['join']);
            self::assertSame($theirs, $dimension, $name);
            self::assertSame($dimensionJoin->invoke(null, $name), $joins[$name], $name);
        }
        self::assertStringContainsString('ref.user_id = de.user_id', $joins['text_ad']);

        $visitor = (new \ReflectionClassConstant(ReportsController::class, 'VISITOR_AUTHORED_BREAKDOWNS'))->getValue();
        self::assertSame(
            array_values(array_intersect(array_keys(FatigueController::DIMENSIONS), $visitor)),
            FatigueController::VISITOR_AUTHORED
        );
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function malformed(): iterable
    {
        yield 'unknown parameter' => [['sort' => 'total_clicks'], 'sort'];
        yield 'unknown by' => [['by' => 'keyword'], 'by'];
        yield 'by in another case' => [['by' => 'AD'], 'by'];
        yield 'target text' => [['target' => 'forty'], 'target'];
        yield 'target zero' => [['target' => '0'], 'target'];
        yield 'target zero decimal' => [['target' => '0.00'], 'target'];
        yield 'target negative' => [['target' => '-5'], 'target'];
        yield 'target exponent' => [['target' => '1e3'], 'target'];
        yield 'target trailing text' => [['target' => '12abc'], 'target'];
        yield 'target comma' => [['target' => '12,50'], 'target'];
        yield 'lead over the cap' => [['lead' => '61'], 'lead'];
        yield 'lead negative' => [['lead' => '-1'], 'lead'];
        yield 'lead decimal' => [['lead' => '2.5'], 'lead'];
        yield 'lead text' => [['lead' => 'soon'], 'lead'];
    }

    /** @dataProvider malformed */
    public function testAMalformedParameterIsRefusedByName(array $params, string $field): void
    {
        // An unconnected handle: a refusal must come before any read.
        $controller = new FatigueController(mysqli_init(), 1);
        try {
            $controller->fatigue($params);
            self::fail('answered ' . json_encode($params));
        } catch (ValidationException $e) {
            self::assertSame([$field], array_keys($e->getFieldErrors()));
        }
    }

    public function testTheAnswerCarriesOnlyWhatJsonCan(): void
    {
        $crossings = ['finite' => 0, 'beyond' => 0, 'surely' => 0, 'maybe' => 0];
        foreach (FatigueCases::all() as $i => $case) {
            $model = FatigueModel::analyze($case['data'], $case['options']);
            $ids = array_fill_keys(array_column($case['data']['ads'], 'name'), 7);
            $answer = FatigueController::present($model, $case['data'], $ids, 'utm_content');
            self::assertNotFalse(json_encode($answer), "case $i: " . json_last_error_msg());
            self::assertCount(count($model['ads']), $answer['data']);
            foreach ($model['ads'] as $j => $ad) {
                $row = $answer['data'][$j];
                self::assertSame($ad['name'], $row['name']);
                self::assertSame(7, $row['id']);
                self::assertSame($ad['status'], $row['status']);
                self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $row['first_day']);
                if ($ad['crossIn'] === null) {
                    self::assertNull($row['crosses_target']);
                    continue;
                }
                if (is_float($ad['crossIn']) && is_infinite($ad['crossIn'])) {
                    $crossings['beyond']++;
                    self::assertNull($row['crosses_target']['in_days'], "case $i: beyond the horizon");
                    self::assertNull($row['crosses_target']['date']);
                } else {
                    $crossings['finite']++;
                    self::assertSame($ad['crossIn'], $row['crosses_target']['in_days']);
                    self::assertSame(gmdate('Y-m-d', $ad['crossDate'] * 86400), $row['crosses_target']['date']);
                }
                if ($ad['crossIn'] === 0) {
                    // Past the target now: "Already" only when even its last week's best would cost more.
                    self::assertSame((bool) $ad['overSure'], $row['crosses_target']['surely'], "case $i");
                    $crossings[$ad['overSure'] ? 'surely' : 'maybe']++;
                } else {
                    self::assertNull($row['crosses_target']['surely'], "case $i");
                }
                if (!$case['data']['has_conv']) {
                    self::assertNull($row['sales']);
                }
            }
            self::assertSame(count($model['ads']), array_sum($answer['summary']['statuses']));
            self::assertSame(array_keys(FatigueModel::RANK), array_keys($answer['summary']['statuses']));
        }
        // Both kinds of crossing are presented, so neither is checked only by its absence.
        self::assertGreaterThan(0, $crossings['finite']);
        self::assertGreaterThan(0, $crossings['beyond']);
        self::assertGreaterThan(0, $crossings['surely']);
        self::assertGreaterThan(0, $crossings['maybe']);
    }
}
