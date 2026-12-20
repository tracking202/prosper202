<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;

/**
 * The ChatGPT Ads optimization strategy on Setup › Destinations: its fields
 * show the stored strategy (or the defaults, off), a refused save shows what
 * was posted, and the preview says what would have counted and why.
 */
final class DestinationStrategyPanelTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/functions-ui.php';
        require_once dirname(__DIR__, 2) . '/tracking202/setup/_includes/setup_ui.php';
        require_once dirname(__DIR__, 2) . '/tracking202/setup/_includes/destination_panels.php';
    }

    public function testFieldsStartOffWithTheDefaultsAndShowAStoredStrategy(): void
    {
        $blank = p202_destination_strategy_fields(4, [], null, []);
        self::assertStringContainsString('name="opt_present" value="1"', $blank);
        self::assertDoesNotMatchRegularExpression('/name="opt_enabled" value="1" checked/', $blank, 'off until switched on');
        self::assertMatchesRegularExpression('/name="opt_new_customers_only" value="1" checked/', $blank, 'new customers only is the default');
        self::assertStringContainsString('name="opt_hold_days" value="3"', $blank);
        self::assertStringContainsString('name="opt_max_refund_pct" value="50"', $blank);
        self::assertStringContainsString('<option value="custom" selected', $blank);

        self::assertStringContainsString('this percentage or more', $blank);
        self::assertStringContainsString('Both minimums use the account currency', $blank);
        self::assertStringContainsString('sales in other currencies do not qualify', $blank);

        $stored = p202_destination_strategy_fields(4, ['optimize' => ['enabled' => true, 'hold_days' => 1, 'new_customers_only' => false, 'min_value' => '25.00000', 'others' => 'withhold', 'value' => 'profit', 'margin_pct' => 35]], null, []);
        self::assertMatchesRegularExpression('/name="opt_enabled" value="1" checked/', $stored);
        self::assertDoesNotMatchRegularExpression('/name="opt_new_customers_only" value="1" checked/', $stored);
        self::assertStringContainsString('name="opt_hold_days" value="1"', $stored);
        self::assertStringContainsString('name="opt_min_value" value="25.00000"', $stored);
        self::assertStringContainsString('name="opt_margin_pct" value="35"', $stored);
        self::assertStringContainsString('<option value="withhold" selected', $stored);
        self::assertStringContainsString('<option value="profit" selected', $stored);

        $posted = p202_destination_strategy_fields(4, ['optimize' => ['enabled' => true, 'hold_days' => 1]], ['opt_hold_days' => '9', 'opt_others' => 'later'], ['settings.optimize.hold_days' => 'hold_days must be 0 to 6.']);
        self::assertStringContainsString('name="opt_hold_days" value="9"', $posted, 'a refused save shows what was typed');
        self::assertStringContainsString('hold_days must be 0 to 6.', $posted);
        self::assertDoesNotMatchRegularExpression('/name="opt_enabled" value="1" checked/', $posted, 'an unticked box stays unticked');
        self::assertStringContainsString('<option value="later" selected', $posted, 'a value the form does not list is offered, selected');
    }

    public function testCustomEventExplainsWhyThereIsNoPreview(): void
    {
        $message = 'Choose a standard event before previewing the strategy.';
        $html = p202_destination_strategy_flash(['preview' => null, 'target' => [], 'strategy_unavailable' => $message]);
        self::assertStringContainsString($message, $html);
        self::assertStringNotContainsString('switched on', $html);
    }

    public function testThePreviewSaysWhatWouldCountAndWhy(): void
    {
        $read = ['on' => false, 'preview' => [
            'days' => 30, 'sales' => 12, 'checked' => 12,
            'goal' => ['n' => 8, 'amount' => ['USD' => '640.00']],
            'excluded' => ['n' => 3, 'net' => ['USD' => '90.00'], 'reasons' => [['code' => 'returning', 'words' => 'a returning customer', 'n' => 2, 'net' => []], ['code' => 'refunded', 'words' => 'refunded', 'n' => 1, 'net' => []]]],
            'not_sent' => ['n' => 1, 'reasons' => []],
            'notes' => ['order_created would go as the goal about 1.9 times a week in all, under 10.'],
        ], 'target' => [
            ['event_type' => 'order_created', 'suggested' => null, 'reason' => 'Only 8 goal events to measure from; 22 more are needed before a target can be measured.', 'notes' => []],
        ]];
        $flash = p202_destination_strategy_flash($read);
        self::assertStringContainsString('If the strategy were switched on with these settings, of 12 sales of the last 30 days, 8 would go as the goal (640.00 USD) and 3 would not count (90.00 USD).', $flash);
        self::assertStringContainsString('Not counted: 2 a returning customer; 1 refunded.', $flash);
        self::assertStringContainsString('1 would not be sent for other reasons', $flash);
        self::assertStringContainsString('alert-warning', $flash, 'too few goal events is a warning');
        self::assertStringContainsString('not suggested yet. Only 8 goal events', $flash, 'no number is guessed from too few');

        $read['target'] = [['event_type' => 'order_created', 'suggested' => '38.40', 'value' => ['mean' => '60.00', 'low' => '48.00', 'high' => '72.00'], 'notes' => ['Set the target at 38.40 USD or lower.']]];
        self::assertStringContainsString('Target cost per order_created: Each is worth 48.00 to 72.00 in profit (80% range). Set the target at 38.40 USD or lower.', p202_destination_strategy_flash($read));

        self::assertStringContainsString('nothing to preview yet', p202_destination_strategy_flash(['on' => true, 'preview' => ['days' => 30, 'checked' => 0, 'goal' => [], 'excluded' => []]]));
        $read['preview'] = ['days' => 30, 'checked' => 0, 'goal' => [], 'excluded' => []];
        $empty = p202_destination_strategy_flash($read);
        self::assertStringContainsString('nothing to preview yet', $empty);
        self::assertStringContainsString('Set the target at 38.40 USD or lower.', $empty);
        $read['target'] = [['event_type' => 'order_created', 'reason' => 'Too few sales over 90 days.']];
        self::assertStringContainsString('Too few sales over 90 days.', p202_destination_strategy_flash($read));
        self::assertSame('', p202_destination_strategy_flash(['on' => true]));
    }
}
