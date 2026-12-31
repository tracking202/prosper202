<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ChannelMixController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

/**
 * GET /reports/channel-mix refuses what it cannot read, naming the parameter,
 * before it reads anything (CLAUDE.md #4): a margin read as another would set
 * the wrong break-even and move budget the wrong way, and a window or a
 * traffic source filter it ignored would read as an answer for them. The
 * connection is never opened.
 */
final class ChannelMixControllerTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function refusals(): iterable
    {
        yield 'too few weeks' => [['weeks' => '19'], 'weeks', ''];
        yield 'too many weeks' => [['weeks' => '157'], 'weeks', ''];
        yield 'weeks with text' => [['weeks' => '52w'], 'weeks', ''];
        yield 'fractional weeks' => [['weeks' => '52.5'], 'weeks', ''];
        yield 'unknown measure' => [['sales' => 'profit'], 'sales', 'Valid: revenue, conversions'];
        yield 'measure in capitals' => [['sales' => 'Revenue'], 'sales', 'Valid:'];
        yield 'measure as a list' => [['sales' => ['revenue']], 'sales', 'Takes one value'];
        yield 'margin zero' => [['margin' => '0'], 'margin', 'above 0 and at most 100'];
        yield 'margin over 100' => [['margin' => '100.01'], 'margin', 'above 0 and at most 100'];
        yield 'margin with a sign' => [['margin' => '40%'], 'margin', 'no % sign'];
        yield 'margin as a share' => [['margin' => '.4'], 'margin', 'percentage'];
        yield 'margin three decimals' => [['margin' => '42.555'], 'margin', 'up to 2 decimals'];
        yield 'margin exponent' => [['margin' => '4e1'], 'margin', 'percentage'];
        yield 'margin negative' => [['margin' => '-40'], 'margin', 'percentage'];
        yield 'margin as a list' => [['margin' => ['40']], 'margin', 'Takes one value'];
        yield 'a window' => [['period' => 'last30'], 'period', 'it reads whole weeks back from this one'];
        yield 'a start' => [['time_from' => '1700000000'], 'time_from', 'it reads whole weeks back from this one'];
        yield 'an end' => [['time_to' => '1700000000'], 'time_to', 'set how many with weeks (20 to 156)'];
        yield 'a traffic source' => [
            ['ppc_network_id' => '3'],
            'ppc_network_id',
            'it splits sales across every traffic source',
        ];
        yield 'an interval' => [['interval' => 'day'], 'interval', 'Not a parameter of this report'];
        yield 'misspelt filter' => [['campain_id' => '7'], 'campain_id', 'Not a parameter of this report'];
    }

    /**
     * @dataProvider refusals
     * @param array<string, mixed> $params
     */
    public function testRefusesNamingTheParameter(array $params, string $field, string $says): void
    {
        $controller = new ChannelMixController(mysqli_init(), 1);
        try {
            $controller->channelMix($params);
            self::fail('accepted ' . json_encode($params));
        } catch (ValidationException $e) {
            $errors = $e->getFieldErrors();
            self::assertArrayHasKey($field, $errors, $e->getMessage());
            self::assertStringContainsString($says, $errors[$field]);
            self::assertSame(422, $e->getCode());
        }
    }

    public function testTakesEveryFilterButTheTrafficSourceAndNoWindow(): void
    {
        $params = ChannelMixController::params();
        foreach (['ppc_account_id', 'aff_campaign_id', 'show', 'keyword', 'weeks', 'sales', 'margin'] as $name) {
            self::assertContains($name, $params);
        }
        foreach (['ppc_network_id', 'period', 'time_from', 'time_to', 'interval', 'group_by'] as $name) {
            self::assertNotContains($name, $params);
        }
    }
}
