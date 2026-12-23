<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Tests\Support\BeginsASnapshot;

/**
 * GET /reports/late-sales sets its own window (days, history), so the
 * reports' window is refused by name rather than read as narrowing it; and
 * each of its own parameters is refused, naming itself, before any read.
 */
final class LateSalesParamsTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>, string}> */
    public static function refused(): iterable
    {
        yield 'period' => [['period' => 'last7'], 'period'];
        yield 'time_from' => [['time_from' => '100'], 'time_from'];
        yield 'time_to' => [['time_to' => '100'], 'time_to'];
        yield 'no days' => [['days' => '0'], 'days'];
        yield 'too many days' => [['days' => (string) (ReportsController::LATE_SALES_MAX_DAYS + 1)], 'days'];
        yield 'days with letters' => [['days' => '7d'], 'days'];
        yield 'a horizon inside the hourly part' => [['horizon' => '2'], 'horizon'];
        yield 'a horizon past 120 days' => [['horizon' => '121'], 'horizon'];
        yield 'a short history' => [['history' => '6'], 'history'];
        yield 'an unknown curve' => [['fallback_curve' => 'slow'], 'fallback_curve'];
        yield 'a curve in capitals' => [['fallback_curve' => 'DAYS'], 'fallback_curve'];
        yield 'a list for a value' => [['days' => ['7']], 'days'];
    }

    /**
     * @dataProvider refused
     * @param array<string, mixed> $params
     */
    public function testItRefusesNamingTheParameter(array $params, string $field): void
    {
        $db = BeginsASnapshot::on($this->createMock(\mysqli::class));
        $db->expects(self::never())->method('prepare');
        try {
            (new ReportsController($db, 1))->lateSales($params, 1796212800);
            self::fail('accepted ' . json_encode($params));
        } catch (ValidationException $e) {
            self::assertSame([$field], array_keys($e->getFieldErrors()));
        }
    }

    public function testItTakesTheFiltersButNotTheWindow(): void
    {
        $params = ReportsController::reportParams('late-sales');

        self::assertContains('ppc_network_id', $params);
        self::assertContains('aff_campaign_id', $params);
        self::assertContains('fallback_curve', $params);
        self::assertNotContains('period', $params);
        self::assertNotContains('time_from', $params);
    }
}
