<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback;

use Api\V3\Controllers\PaybackController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMysqliConnection;

/**
 * GET /reports/payback reads its parameters strictly and refuses before anything
 * is read: an unknown key, a dimension it does not group by, a gross margin
 * out of range or not a plain number (CLAUDE.md #4: `80abc` is not 80), and a
 * window named twice. A margin left out is the one the account saved, and is
 * refused only when none is.
 */
final class PaybackParamsTest extends TestCase
{
    /** @return list<array{array<string, mixed>, string, string}> params, refused field, sentence */
    public static function refusals(): array
    {
        $ok = ['gross_margin_pct' => '80'];

        return [
            [['limt' => '5'] + $ok, 'limt',
                'is not accepted here (accepted: ' . implode(', ', PaybackController::PARAMS) . ')'],
            [['by' => 'landing_page'] + $ok, 'by', 'Valid values: ppc_network, ppc_account, campaign'],
            [['by' => ['ppc_network']] + $ok, 'by', 'Valid values: ppc_network, ppc_account, campaign'],
            [['gross_margin_pct' => '0'], 'gross_margin_pct',
                'A number above 0 and at most 100: your gross margin as a percent of revenue, for example 80'],
            [['gross_margin_pct' => '100.5'], 'gross_margin_pct',
                'A number above 0 and at most 100: your gross margin as a percent of revenue, for example 80'],
            [['gross_margin_pct' => '80abc'], 'gross_margin_pct',
                'A number above 0 and at most 100: your gross margin as a percent of revenue, for example 80'],
            [['gross_margin_pct' => '-5'], 'gross_margin_pct',
                'A number above 0 and at most 100: your gross margin as a percent of revenue, for example 80'],
            [['gross_margin_pct' => ['80']], 'gross_margin_pct',
                'A number above 0 and at most 100: your gross margin as a percent of revenue, for example 80'],
            [['annual_discount_pct' => '20'] + $ok, 'annual_discount_pct',
                'is not accepted here (accepted: ' . implode(', ', PaybackController::PARAMS) . ')'],
            [['other_spend' => '1e3'] + $ok, 'other_spend',
                'A number at least 0 and at most 1000000000000: spend no click carries (salaries, tools)'
                . ' in the window'],
            [['period' => 'last30', 'time_from' => '2026-11-01'] + $ok, 'period',
                'Leave period out when time_from or time_to names the window'],
        ];
    }

    public function testEachBadParameterIsRefusedByNameBeforeAnythingIsRead(): void
    {
        foreach (self::refusals() as $i => [$params, $field, $sentence]) {
            $conn = new FakeMysqliConnection();
            try {
                (new PaybackController($conn, 7))->payback($params);
                self::fail("case $i: answered instead of refusing");
            } catch (ValidationException $e) {
                self::assertSame([$field => $sentence], $e->getFieldErrors(), "case $i");
            }
            self::assertSame([], $conn->preparedSql, "case $i: nothing was read");
        }
    }

    public function testAMarginLeftOutIsRefusedOnlyWhenNoneIsSaved(): void
    {
        $conn = new FakeMysqliConnection();
        $conn->whenQueryContainsReturnRows('user_payback_margin_pct', []);
        try {
            (new PaybackController($conn, 7))->payback(['time_from' => '1764547200', 'time_to' => '1764633600']);
            self::fail('answered with no margin given or saved');
        } catch (ValidationException $e) {
            $sentence = 'Required: your gross margin as a percent of revenue, above 0 and at most 100, for example 80'
                . ' for software. Prosper202 knows your revenue, not what it costs you to deliver it. Save it once on'
                . ' Analyze › Payback and it is used whenever this is left out.';
            self::assertSame(['gross_margin_pct' => $sentence], $e->getFieldErrors());
        }
        self::assertCount(1, $conn->preparedSql, 'only the saved margin was read');
        self::assertStringContainsString('user_payback_margin_pct', $conn->preparedSql[0]);
        self::assertSame([7], $conn->statementsContaining('user_payback_margin_pct')[0]->boundValues);
    }

    public function testASavedMarginOutOfRangeIsAReadFailureNotARefusal(): void
    {
        $conn = new FakeMysqliConnection();
        $conn->whenQueryContainsReturnRows('user_payback_margin_pct', [['user_payback_margin_pct' => '0.00']]);
        $this->expectException(\Api\V3\Exception\DatabaseException::class);
        (new PaybackController($conn, 7))->payback(['time_from' => '1764547200', 'time_to' => '1764633600']);
    }

    public function testHorizonOutsideItsRangeIsRefused(): void
    {
        foreach (['11', '241', '60.5', 'abc'] as $horizon) {
            $conn = new FakeMysqliConnection();
            try {
                (new PaybackController($conn, 7))->payback(['gross_margin_pct' => '80', 'horizon_months' => $horizon]);
                self::fail("horizon_months=$horizon was taken");
            } catch (ValidationException $e) {
                self::assertSame(['horizon_months'], array_keys($e->getFieldErrors()), "horizon_months=$horizon");
            }
            self::assertSame([], $conn->preparedSql);
        }
    }
}
