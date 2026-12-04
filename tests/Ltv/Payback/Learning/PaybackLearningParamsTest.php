<?php

declare(strict_types=1);

namespace Tests\Ltv\Payback\Learning;

use Api\V3\Controllers\PaybackController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMysqliConnection;

/**
 * The cost ceiling's two parameters are read strictly (CLAUDE.md #4) and
 * refused by name before anything is read, and a model refresh takes no
 * body and no parameters.
 */
final class PaybackLearningParamsTest extends TestCase
{
    /** @return list<array{array<string, mixed>, string}> */
    public static function refusals(): array
    {
        $ok = ['gross_margin_pct' => '80'];

        return [
            [['payback_window_months' => '0'] + $ok, 'payback_window_months'],
            [['payback_window_months' => '61'] + $ok, 'payback_window_months'],
            [['payback_window_months' => '12abc'] + $ok, 'payback_window_months'],
            [['payback_window_months' => '6.5'] + $ok, 'payback_window_months'],
            [['payback_window_months' => ['12']] + $ok, 'payback_window_months'],
            [['target_ltv_cac' => '0'] + $ok, 'target_ltv_cac'],
            [['target_ltv_cac' => '100.5'] + $ok, 'target_ltv_cac'],
            [['target_ltv_cac' => '3x'] + $ok, 'target_ltv_cac'],
            [['target_ltv_cac' => '1e1'] + $ok, 'target_ltv_cac'],
            [['target_ltv_cac' => ['3']] + $ok, 'target_ltv_cac'],
        ];
    }

    public function testTheCeilingsParametersAreRefusedByNameBeforeAnythingIsRead(): void
    {
        foreach (self::refusals() as $i => [$params, $field]) {
            $conn = new FakeMysqliConnection();
            try {
                (new PaybackController($conn, 7))->payback($params);
                self::fail("case $i: answered instead of refusing");
            } catch (ValidationException $e) {
                self::assertSame([$field], array_keys($e->getFieldErrors()), "case $i");
            }
            self::assertSame([], $conn->preparedSql, "case $i: nothing was read");
        }
    }

    public function testARefreshTakesNoBodyAndNoParameters(): void
    {
        foreach ([[['force' => true], []], [[], ['currency' => 'EUR']]] as $i => [$payload, $params]) {
            $conn = new FakeMysqliConnection();
            try {
                (new PaybackController($conn, 7))->refreshLearning($payload, $params);
                self::fail("case $i: fitted instead of refusing");
            } catch (ValidationException $e) {
                self::assertSame(array_keys($payload + $params), array_keys($e->getFieldErrors()), "case $i");
            }
            self::assertSame([], $conn->preparedSql, "case $i: nothing was read");
        }
    }
}
