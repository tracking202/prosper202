<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\PacingController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

/**
 * GET /reports/pacing refuses what it cannot read, naming the parameter,
 * before it reads anything (CLAUDE.md #4): a budget read as a smaller one,
 * or a platform read as none, would recommend the wrong daily budget and
 * read as an answer. The connection is never opened.
 */
final class PacingControllerTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function refusals(): iterable
    {
        yield 'thousands separator' => [['budget' => '45,000'], 'budget', 'no currency sign or thousands separators'];
        yield 'currency sign' => [['budget' => '$45000'], 'budget', 'A number above zero'];
        yield 'number with text' => [['budget' => '12abc'], 'budget', 'A number above zero'];
        yield 'zero' => [['budget' => '0'], 'budget', 'A number above zero'];
        yield 'negative' => [['target_cpa' => '-5'], 'target_cpa', 'A number above zero'];
        yield 'three decimals' => [['daily_budget' => '1.005'], 'daily_budget', 'up to 2 decimals'];
        yield 'exponent' => [['budget' => '1e5'], 'budget', 'A number above zero'];
        yield 'array' => [['budget' => ['45000']], 'budget', ''];
        yield 'unknown platform' => [['platform' => 'tiktok'], 'platform', 'Valid: none, google, microsoft, meta'];
        yield 'platform in capitals' => [['platform' => 'Google'], 'platform', 'Valid:'];
        yield 'a window' => [['period' => 'thismonth'], 'period', 'it paces the current month'];
        yield 'a start date' => [['time_from' => '2026-12-01'], 'time_from', 'it paces the current month'];
        yield 'an end date' => [['time_to' => '2026-12-01'], 'time_to', 'it paces the current month'];
        yield 'unknown parameter' => [
            ['monthly_budget' => '45000'],
            'monthly_budget',
            'Not a parameter of this report',
        ];
        yield 'misspelt filter' => [['campain_id' => '7'], 'campain_id', 'Not a parameter of this report'];
    }

    /**
     * @dataProvider refusals
     * @param array<string, mixed> $params
     */
    public function testRefusesNamingTheParameter(array $params, string $field, string $says): void
    {
        $controller = new PacingController(mysqli_init(), 1);
        try {
            $controller->pacing($params);
            self::fail('accepted ' . json_encode($params));
        } catch (ValidationException $e) {
            $errors = $e->getFieldErrors();
            self::assertArrayHasKey($field, $errors, $e->getMessage());
            self::assertStringContainsString($says, $errors[$field]);
            self::assertSame(422, $e->getCode());
        }
    }

    public function testTakesEveryFilterAndNoWindow(): void
    {
        $params = PacingController::params();
        $names = ['ppc_network_id', 'ppc_account_id', 'aff_campaign_id', 'show'];
        foreach ([...$names, 'budget', 'target_cpa', 'daily_budget', 'platform'] as $name) {
            self::assertContains($name, $params);
        }
        foreach (['period', 'time_from', 'time_to', 'interval', 'group_by'] as $name) {
            self::assertNotContains($name, $params);
        }
    }
}
