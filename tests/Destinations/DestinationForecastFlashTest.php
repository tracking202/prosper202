<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;

/**
 * What Setup › Destinations says beside a conversions API test fire about
 * the account's recent sales: the made-up event can pass where real sales
 * fail, so a forecast with failures is a warning, and one where most fail
 * is an error, with the commonest cause in the reason's own words.
 */
final class DestinationForecastFlashTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-ui.php';
        require_once dirname(__DIR__, 2) . '/tracking202/setup/_includes/destination_panels.php';
    }

    /** @param list<array{status: string, reason: string, n: int}> $reasons */
    private static function flash(int $sales, int $checked, int $send, int $fail, int $held, array $reasons = []): string
    {
        return p202_destination_forecast_flash(['days' => 30, 'sales' => $sales, 'checked' => $checked, 'would_send' => $send,
            'would_fail' => $fail, 'withheld' => $held, 'reasons' => $reasons]);
    }

    public function testFailuresAreSaidPlainlyWithTheirCommonestCause(): void
    {
        $browser = ['status' => 'failed', 'reason' => 'not sent: Meta needs the visitor\'s browser for a website event', 'n' => 3];
        $all = self::flash(3, 3, 0, 3, 0, [$browser]);
        self::assertStringContainsString('alert-danger', $all, 'every sale failing is an error, not a note');
        self::assertStringContainsString('Of your 3 sales of the last 30 days, 0 would be sent with these settings, 3 would fail unsent and 0 would be held back.', $all);
        self::assertStringContainsString('The commonest cause (3): Meta needs the visitor&#039;s browser for a website event.', $all);

        $some = self::flash(450, 200, 190, 5, 5, [['status' => 'withheld', 'reason' => 'withheld: refunded in full before it was sent, so there is no sale to report', 'n' => 5],
            ['status' => 'failed', 'reason' => 'not sent: the conversion\'s click 9 is not found', 'n' => 5]]);
        self::assertStringContainsString('alert-warning', $some, 'a few failing is a warning');
        self::assertStringContainsString('Of your latest 200 sales (of 450 in the last 30 days)', $some);
        self::assertStringContainsString('The commonest cause (5): the conversion&#039;s click 9 is not found.', $some, 'the cause named is a failure\'s, not a held-back sale\'s');
    }

    public function testNoFailureOrNoSalesIsANote(): void
    {
        self::assertStringContainsString('alert-info', self::flash(4, 4, 4, 0, 0));
        self::assertStringNotContainsString('commonest cause', self::flash(4, 4, 3, 0, 1, [['status' => 'withheld', 'reason' => 'withheld: x', 'n' => 1]]));
        self::assertStringContainsString('No sales in the last 30 days', self::flash(0, 0, 0, 0, 0));
        self::assertSame('', p202_destination_forecast_flash(null), 'a destination with no forecast (GA4, Google Ads, ChatGPT Ads) shows none');
    }
}
