<?php

declare(strict_types=1);

namespace Tests\Destinations;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Prosper202\Destinations\RefundRate;
use Prosper202\Learning\LearningContext;
use Prosper202\Learning\PairedGate;
use Prosper202\Learning\Subject;
use Tests\Apps\Android\AndroidDatabase;

/**
 * The refund rate learned from an account's own sales on a real server: a
 * thin account keeps the default, steady refunds beat it, and a backtest
 * counts only the refunds recorded by each origin, so refunds that came in
 * only lately are not read as known in the past.
 *
 * @group integration
 */
final class RefundRateIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    private const NOW = 1_780_000_000;
    private const UNIT = RefundRate::UNIT_SECONDS;

    private int $nextConv = 1;

    protected function setUp(): void
    {
        $this->databaseSetUp();
        $this->nextConv = 1;
    }

    private function context(int $user = 1): LearningContext
    {
        return new LearningContext($this->conn, $user, new DateTimeZone('UTC'), new DateTimeImmutable('@' . self::NOW), microtime(true) + 30);
    }

    /** A paid sale of $payout made $age seconds ago, and a refund of $refund of it recorded $refundAge seconds ago. */
    private function sale(int $age, string $payout, ?string $refund = null, ?int $refundAge = null, int $user = 1): void
    {
        $sale = $this->nextConv++;
        $time = self::NOW - $age;
        self::fixture("INSERT INTO 202_conversion_logs SET conv_id=$sale, click_id=$sale, campaign_id=30, click_payout='$payout', user_id=$user,
            click_time=$time, conv_time=$time, time_difference='', pixel_type=0, user_agent='', dedupe_key='s$sale', currency='USD'");
        if ($refund !== null) {
            $id = $this->nextConv++;
            $at = self::NOW - (int) $refundAge;
            self::fixture("INSERT INTO 202_conversion_logs SET conv_id=$id, click_id=$sale, campaign_id=30, click_payout='$refund', user_id=$user,
                click_time=$time, conv_time=$at, time_difference='', pixel_type=0, user_agent='', dedupe_key='r$id', currency='USD', reverses_conv_id=$sale");
        }
    }

    /** Ten sales a unit over every unit the learner reads, each 10% refunded in the unit it was made. */
    private function steadyRefunds(int $user = 1): void
    {
        for ($unit = 0; $unit < RefundRate::MATURE_UNITS + RefundRate::BACKTEST_UNITS + RefundRate::TRAIN_UNITS; $unit++) {
            for ($i = 0; $i < 10; $i++) {
                $age = $unit * self::UNIT + 3600 + $i * 60;
                $this->sale($age, '20.00', '-2.00', $age - 1800, $user);
            }
        }
    }

    public function testAThinAccountKeepsTheDefault(): void
    {
        for ($unit = 2; $unit < 14; $unit++) {
            $this->sale($unit * self::UNIT + 3600, '20.00', '-20.00', $unit * self::UNIT);
        }
        self::assertNull((new RefundRate())->learn($this->context(), Subject::account()), 'twelve sales fit nothing, refunded or not');
        self::assertSame(['rate' => 0.0], (new RefundRate())->expertDefault(Subject::account()));
    }

    public function testSteadyRefundsAreLearnedAndBeatTheDefault(): void
    {
        $this->steadyRefunds();
        // Another account's sales, all refunded, are not this account's.
        for ($i = 0; $i < 40; $i++) {
            $this->sale(3 * self::UNIT + $i * 60, '50.00', '-50.00', 3 * self::UNIT, 2);
        }
        $setting = new RefundRate();
        $ctx = $this->context();
        $candidate = $setting->learn($ctx, Subject::account());
        self::assertNotNull($candidate);
        self::assertSame(['rate' => 0.1], $candidate->value);
        $verdict = PairedGate::judge($setting->backtest($ctx, Subject::account(), $candidate));
        self::assertTrue($verdict->accepted, $verdict->reason);
        self::assertSame(RefundRate::BACKTEST_UNITS, $verdict->units);
    }

    public function testRefundsRecordedOnlyLatelyAreNotKnownToTheBacktest(): void
    {
        // The same sales and refunds, but every refund recorded in the last unit.
        for ($unit = 0; $unit < RefundRate::MATURE_UNITS + RefundRate::BACKTEST_UNITS + RefundRate::TRAIN_UNITS; $unit++) {
            for ($i = 0; $i < 10; $i++) {
                $this->sale($unit * self::UNIT + 3600 + $i * 60, '20.00', '-2.00', 600);
            }
        }
        $setting = new RefundRate();
        $ctx = $this->context();
        $candidate = $setting->learn($ctx, Subject::account());
        self::assertSame(['rate' => 0.1], $candidate?->value, 'known now');
        $backtest = $setting->backtest($ctx, Subject::account(), $candidate);
        self::assertSame($backtest->lossDefault, $backtest->lossLearned, 'each origin fits on the refunds known then: none');
        self::assertFalse(PairedGate::judge($backtest)->accepted);
    }

    public function testADeletedOrUnpaidRefundIsNotCounted(): void
    {
        $this->steadyRefunds();
        self::fixture('UPDATE 202_conversion_logs SET deleted = 1 WHERE reverses_conv_id IS NOT NULL AND conv_id % 8 = 0');
        self::fixture('UPDATE 202_conversion_logs SET payable = 0 WHERE reverses_conv_id IS NOT NULL AND conv_id % 8 = 4');
        $rate = (new RefundRate())->learn($this->context(), Subject::account())?->value['rate'];
        self::assertSame(0.05, $rate, 'half the refunds count');
    }
}
