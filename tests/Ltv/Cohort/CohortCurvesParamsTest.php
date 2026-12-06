<?php

declare(strict_types=1);

namespace Tests\Ltv\Cohort;

use Api\V3\Controllers\CohortCurvesController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMysqliConnection;

/**
 * GET /reports/cohort-curves reads its parameters strictly and refuses before
 * anything is read: an unknown key, a `by` it does not group by, months out of
 * range, a margin or discount that is out of range or not a plain number
 * (CLAUDE.md #4: `80abc` is not 80), and a page larger than the kind of row
 * allows.
 */
final class CohortCurvesParamsTest extends TestCase
{
    /** @return list<array{array<string, mixed>, string, string}> params, refused field, sentence */
    public static function refusals(): array
    {
        $margin = 'A number above 0 and at most 100: your gross margin as a percent of revenue, for example 80;'
            . ' lifetime value is revenue when it is left out';
        $discount = 'A number at least 0 and at most 50: a yearly rate future revenue is discounted at, as a percent';

        return [
            [['limt' => '5'], 'limt', 'is not accepted here (accepted: ' . implode(', ', CohortCurvesController::PARAMS) . ')'],
            [['by' => 'landing_page'], 'by', 'Valid values: cohort, ppc_network, ppc_account, campaign'],
            [['by' => ['cohort']], 'by', 'Valid values: cohort, ppc_network, ppc_account, campaign'],
            [['gross_margin_pct' => '0'], 'gross_margin_pct', $margin],
            [['gross_margin_pct' => '100.5'], 'gross_margin_pct', $margin],
            [['gross_margin_pct' => '80abc'], 'gross_margin_pct', $margin],
            [['gross_margin_pct' => '-5'], 'gross_margin_pct', $margin],
            [['gross_margin_pct' => '1e2'], 'gross_margin_pct', $margin],
            [['gross_margin_pct' => ['80']], 'gross_margin_pct', $margin],
            [['discount_rate_pct' => '51'], 'discount_rate_pct', $discount],
            [['discount_rate_pct' => '5%'], 'discount_rate_pct', $discount],
        ];
    }

    public function testEachBadParameterIsRefusedByNameBeforeAnythingIsRead(): void
    {
        foreach (self::refusals() as $i => [$params, $field, $sentence]) {
            $conn = new FakeMysqliConnection();
            try {
                (new CohortCurvesController($conn, 7))->curves($params);
                self::fail("case $i: answered instead of refusing");
            } catch (ValidationException $e) {
                self::assertSame([$field => $sentence], $e->getFieldErrors(), "case $i");
            }
            self::assertSame([], $conn->preparedSql, "case $i: nothing was read");
        }
    }

    public function testNumbersOutsideTheirRangeAreRefused(): void
    {
        $cases = [
            [['months' => '1'], 'months'],
            [['months' => '61'], 'months'],
            [['months' => '12abc'], 'months'],
            [['limit' => '61'], 'limit'],
            [['limit' => '0'], 'limit'],
            [['by' => 'campaign', 'limit' => '51'], 'limit'],
            [['offset' => '-1'], 'offset'],
        ];
        foreach ($cases as [$params, $field]) {
            $conn = new FakeMysqliConnection();
            try {
                (new CohortCurvesController($conn, 7))->curves($params);
                self::fail(json_encode($params) . ' was taken');
            } catch (ValidationException $e) {
                self::assertSame([$field], array_keys($e->getFieldErrors()), json_encode($params));
            }
            self::assertSame([], $conn->preparedSql);
        }
    }
}
