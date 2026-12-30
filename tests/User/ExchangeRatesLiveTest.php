<?php

declare(strict_types=1);

namespace Tests\User;

use PHPUnit\Framework\TestCase;
use Tests\Support\OfflineRun;

/**
 * The hosted rate service converts FROM `currency` INTO `payout_currency`,
 * the order ExchangeRates::convert() sends. Asked the other way round, a
 * pound campaign became fewer dollars than pounds. Calls the live service,
 * so it runs only with P202_LIVE_RATES=1.
 */
final class ExchangeRatesLiveTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('P202_LIVE_RATES') !== '1') {
            self::markTestSkipped('Set P202_LIVE_RATES=1 to ask the hosted exchange-rate service.');
        }
    }

    public function testAStrongerCurrencyBecomesMoreOfAWeakerOne(): void
    {
        self::assertGreaterThan(10.0, self::convert('GBP', 'USD', '10'), 'GBP 10 in USD');
        self::assertLessThan(100.0, self::convert('JPY', 'USD', '1000'), 'JPY 1000 in USD');
        self::assertLessThan(10.0, self::convert('USD', 'GBP', '10'), 'USD 10 in GBP');
    }

    /** Asked in a process of its own: this one is off the network (OfflineRun). */
    private static function convert(string $from, string $to, string $amount): float
    {
        $process = proc_open(
            [PHP_BINARY, '-r', 'require $argv[1]; echo json_encode(\Prosper202\User\ExchangeRates::convert($argv[2], $argv[3], $argv[4]));',
                dirname(__DIR__, 2) . '/vendor/autoload.php', $from, $to, $amount],
            [1 => ['pipe', 'w']],
            $pipes,
            null,
            OfflineRun::environmentBefore()
        );
        self::assertIsResource($process);
        $answer = json_decode((string) stream_get_contents($pipes[1]), true);
        fclose($pipes[1]);
        proc_close($process);
        self::assertIsString($answer, "the service gave no rate from $from to $to");

        return (float) $answer;
    }
}
