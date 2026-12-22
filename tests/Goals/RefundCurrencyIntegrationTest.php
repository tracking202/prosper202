<?php

declare(strict_types=1);

namespace Tests\Goals;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\ReversalException;
use Prosper202\Conversion\MysqlConversionRepository;

/**
 * A refund states its amount in the currency its campaign is paid in, and
 * the sale it takes back can be recorded in the account's: whichever of the
 * two arrives first, the refund comes off in the sale's money.
 *
 * @group integration
 */
final class RefundCurrencyIntegrationTest extends TestCase
{
    use GoalDatabase {
        setUp as private goalSetUp;
    }

    private const T = 1_650_000_000;

    /** campaign currency => [payout in it, the same in euros, one of it in euros, two goals' euros] */
    private const PAID_IN = [
        'JPY' => ['2000', '12.00', '0.0060000000', ['8', '4']],
        'USD' => ['10', '9.00', '0.9000000000', ['6', '3']],
        'EUR' => ['9', '9.00', null, ['6', '3']],
    ];

    protected function setUp(): void
    {
        $this->goalSetUp();
        foreach (['202_exchange_rates', '202_users_pref', '202_currency_changes'] as $table) {
            self::fixture('DELETE FROM ' . $table);
        }
        $this->account('EUR');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            foreach (['202_exchange_rates', '202_users_pref', '202_currency_changes'] as $table) {
                self::fixture('DELETE FROM ' . $table);
            }
            self::$db->close();
            self::$db = null;
        }
    }

    private function account(string $currency): void
    {
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, user_account_currency='$currency' ON DUPLICATE KEY UPDATE user_account_currency='$currency'");
    }

    private function rate(string $from, string $to, string $rate): void
    {
        self::fixture("REPLACE INTO 202_exchange_rates SET from_currency='$from', to_currency='$to', rate=$rate, fetched_at=" . time());
    }

    /** Campaign 7 of an account in euros, paid in $currency, and its click 100. */
    private function shop(string $currency, string $mode = 'accumulate'): void
    {
        [$paid, $euros, $rate] = self::PAID_IN[$currency];
        $this->campaign(7, $mode, $euros);
        self::fixture("UPDATE 202_aff_campaigns SET aff_campaign_currency='$currency', aff_campaign_foreign_payout="
            . ($rate === null ? '0' : $paid) . ' WHERE aff_campaign_id=7');
        if ($rate !== null) {
            $this->rate($currency, 'EUR', $rate);
        }
        $this->click(100, 7);
        // A new click carries its campaign's payout.
        foreach (['202_clicks', '202_clicks_spy'] as $table) {
            self::fixture("UPDATE $table SET click_payout=$euros WHERE click_id=100");
        }
    }

    /** @param array<string, mixed> $data */
    private function postback(array $data = []): array
    {
        return (new MysqlConversionRepository($this->conn))->record(
            1,
            $data + ['click_id' => 100, 'transaction_id' => 'ORD-1', 'source' => 'postback'],
            MatchMethod::CLICK_ID
        );
    }

    /** The sale ORD-1 in one of the ways it can be recorded. */
    private function sale(string $as, string $currency): void
    {
        [$paid, $euros, , $two] = self::PAID_IN[$currency];
        match ($as) {
            'at the campaign payout' => $this->postback(),
            'stating its amount' => $this->postback(['payout' => $paid]),
            'one goal', 'two goals' => $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]),
        };
    }

    private function goals(string $as, string $currency): void
    {
        [, $euros, , $two] = self::PAID_IN[$currency];
        foreach (['one goal' => [$euros], 'two goals' => $two][$as] ?? [] as $i => $amount) {
            $this->goal(7, ['name' => 'Paid ' . $i, 'trigger' => ['event' => 'sale'], 'value' => ['type' => 'fixed', 'amount' => $amount]]);
        }
    }

    /** @return list<string> the live reversals as "-12.00000 EUR (-2000.00000 JPY)" */
    private function takenBack(): array
    {
        $rows = self::$db->query('SELECT click_payout, currency, stated_amount, stated_currency FROM 202_conversion_logs'
            . ' WHERE click_id=100 AND reverses_conv_id IS NOT NULL AND deleted=0 ORDER BY conv_id')->fetch_all(MYSQLI_ASSOC);

        return array_map(static fn (array $r): string => $r['click_payout'] . ' ' . $r['currency']
            . ($r['stated_amount'] !== null ? ' (' . $r['stated_amount'] . ' ' . $r['stated_currency'] . ')' : ''), $rows);
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function sales(): iterable
    {
        foreach (array_keys(self::PAID_IN) as $currency) {
            foreach (['at the campaign payout', 'one goal', 'two goals', 'stating its amount'] as $as) {
                foreach (['accumulate', 'replace'] as $mode) {
                    foreach ([true, false] as $refundFirst) {
                        yield "$currency, $as, $mode, " . ($refundFirst ? 'refund first' : 'sale first') => [$currency, $as, $mode, $refundFirst];
                    }
                }
            }
        }
    }

    /** @dataProvider sales */
    public function testAFullRefundLeavesNothingInEitherOrder(string $currency, string $as, string $mode, bool $refundFirst): void
    {
        $this->shop($currency, $mode);
        $this->goals($as, $currency);
        [$paid] = self::PAID_IN[$currency];
        $refund = ['payout' => '-' . $paid];

        if ($refundFirst) {
            $this->postback($refund);
        }
        $this->sale($as, $currency);
        if (!$refundFirst) {
            $this->postback($refund);
        }

        self::assertSame([
            'JPY' => ['two goals' => ['-8.00000 EUR (-1333.33333 JPY)', '-4.00000 EUR (-666.66667 JPY)'], '' => ['-12.00000 EUR (-2000.00000 JPY)']],
            'USD' => ['two goals' => ['-6.00000 EUR (-6.66667 USD)', '-3.00000 EUR (-3.33333 USD)'], '' => ['-9.00000 EUR (-10.00000 USD)']],
            'EUR' => ['two goals' => ['-6.00000 EUR', '-3.00000 EUR'], '' => ['-9.00000 EUR']],
        ][$currency][$as === 'two goals' && $mode === 'accumulate' ? $as : ($as === 'two goals' ? 'replacing' : '')]
            ?? $this->replacing($currency), $this->takenBack());
        self::assertSame('0.00000', $this->clickState(100)['payout']);
        self::assertTrue($this->postback($refund)['duplicate'], 'a retry');
        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    /**
     * On a replacing campaign the goal that counts, the second, is taken back first.
     *
     * @return list<string>
     */
    private function replacing(string $currency): array
    {
        return [
            'JPY' => ['-4.00000 EUR (-666.66667 JPY)', '-8.00000 EUR (-1333.33333 JPY)'],
            'USD' => ['-3.00000 EUR (-3.33333 USD)', '-6.00000 EUR (-6.66667 USD)'],
            'EUR' => ['-3.00000 EUR', '-6.00000 EUR'],
        ][$currency];
    }

    /**
     * Without two goals on a replacing campaign: half of the sale is more
     * than the one goal that counts there.
     *
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function halves(): iterable
    {
        foreach (self::sales() as $name => $sale) {
            if ([$sale[1], $sale[2]] !== ['two goals', 'replace']) {
                yield $name => $sale;
            }
        }
    }

    /** @dataProvider halves */
    public function testAHalfRefundLeavesHalf(string $currency, string $as, string $mode, bool $refundFirst): void
    {
        $this->shop($currency, $mode);
        $this->goals($as, $currency);
        [$paid, $euros] = self::PAID_IN[$currency];
        $refund = ['payout' => '-' . ((float) $paid / 2)];

        if ($refundFirst) {
            $this->postback($refund);
        }
        $this->sale($as, $currency);
        if (!$refundFirst) {
            $this->postback($refund);
        }

        self::assertCount(1, $this->takenBack());
        self::assertSame(number_format((float) $euros / 2, 5, '.', ''), $this->clickState(100)['payout']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function movingRates(): iterable
    {
        foreach (['at the campaign payout', 'one goal', 'stating its amount'] as $as) {
            yield "$as, refund first" => [$as, true];
            yield "$as, sale first" => [$as, false];
        }
        yield 'two goals, refund first' => ['two goals', true];
    }

    /** @dataProvider movingRates */
    public function testAFullRefundLeavesNothingWhenTheRateMovesInBetween(string $as, bool $refundFirst): void
    {
        $this->shop('JPY');
        $this->goals($as, 'JPY');
        $steps = [fn () => $this->postback(['payout' => '-2000']), fn () => $this->sale($as, 'JPY')];
        [$first, $second] = $refundFirst ? $steps : array_reverse($steps);
        $first();
        $this->rate('JPY', 'EUR', '0.0080000000');
        $second();

        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    /** @dataProvider orders */
    public function testMoreThanTheSaleRecordedIsTakenAtTheSameRate(bool $refundFirst): void
    {
        $this->shop('JPY');
        $this->goals('two goals', 'JPY');
        $steps = [fn () => $this->postback(['payout' => '-3000']), fn () => $this->sale('two goals', 'JPY')];
        foreach ($refundFirst ? $steps : array_reverse($steps) as $step) {
            $step();
        }

        self::assertSame(['-14.00000 EUR (-2333.33333 JPY)', '-4.00000 EUR (-666.66667 JPY)'], $this->takenBack());
        self::assertSame('-6.00000', $this->clickState(100)['payout']);
    }

    /** @return iterable<string, array{bool}> */
    public static function orders(): iterable
    {
        yield 'refund first' => [true];
        yield 'sale first' => [false];
    }

    /**
     * A goal that takes its value from the event records what the event sent
     * as it was sent, so the refund the same network states is read so too.
     *
     * @dataProvider orders
     */
    public function testARefundOfAGoalValuedByItsEventIsReadAsTheEventWas(bool $refundFirst): void
    {
        $this->shop('JPY');
        $this->goal(7, ['name' => 'Fixed', 'trigger' => ['event' => 'sale'], 'value' => ['type' => 'fixed', 'amount' => '5']]);
        $this->goal(7, ['name' => 'Order value', 'trigger' => ['event' => 'sale'], 'value' => ['type' => 'from_property']]);
        $steps = [
            fn () => $this->postback(['payout' => '-2000']),
            fn () => $this->ingest(100, [$this->event('e1', 'sale', self::T, [], 2000, true, 'ORD-1')]),
        ];
        foreach ($refundFirst ? $steps : array_reverse($steps) as $step) {
            $step();
        }

        self::assertSame(['-2000.00000 EUR'], $this->takenBack());
        self::assertSame('5.00000', $this->clickState(100)['payout'], 'the goal the refund states nothing of');
    }

    /** @dataProvider orders */
    public function testAGoalTheCampaignPaysItsOwnAmountForIsConvertedAsTheCampaignIs(bool $refundFirst): void
    {
        $this->shop('JPY');
        $this->goal(7, ['name' => 'Order value', 'trigger' => ['event' => 'sale'], 'value' => ['type' => 'from_property']], '12');
        $steps = [
            fn () => $this->postback(['payout' => '-2000']),
            fn () => $this->ingest(100, [$this->event('e1', 'sale', self::T, [], 2000, true, 'ORD-1')]),
        ];
        foreach ($refundFirst ? $steps : array_reverse($steps) as $step) {
            $step();
        }

        self::assertSame(['-12.00000 EUR (-2000.00000 JPY)'], $this->takenBack());
        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    private function refusalOf(callable $refund): string
    {
        try {
            $refund();
        } catch (ReversalException $e) {
            return $e->kind;
        }

        return 'recorded';
    }

    public function testARefundWithNoRateToItsSaleIsRefusedAndRecordedOnceThereIsOne(): void
    {
        $this->shop('JPY');
        $this->goals('two goals', 'JPY');
        $this->sale('two goals', 'JPY');
        self::fixture('DELETE FROM 202_exchange_rates');
        $before = $this->ledger(100);

        self::assertSame(ReversalException::NO_RATE, $this->refusalOf(fn () => $this->postback(['payout' => '-2000'])));
        self::assertSame($before, $this->ledger(100));
        self::assertSame('12.00000', $this->clickState(100)['payout']);

        // A rate kept only the other way round is one too.
        $this->rate('EUR', 'JPY', '160.0000000000');
        $this->postback(['payout' => '-1600']);
        self::assertSame(['-8.00000 EUR (-1280.00000 JPY)', '-2.00000 EUR (-320.00000 JPY)'], $this->takenBack());
        self::assertSame('2.00000', $this->clickState(100)['payout']);
    }

    public function testWithNoRateARefundThatStatesNoAmountStillTakesTheSaleBack(): void
    {
        $this->shop('JPY');
        $this->goals('two goals', 'JPY');
        $this->sale('two goals', 'JPY');
        self::fixture('DELETE FROM 202_exchange_rates');

        $this->postback(['reversal' => true]);
        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    /** The sale is recorded whether or not its early refund can be taken off it. */
    public function testAnEarlyRefundWithNoRateToItsSaleStaysAsItWasRecorded(): void
    {
        $this->shop('JPY');
        self::fixture('DELETE FROM 202_exchange_rates');
        $refund = $this->postback(['payout' => '-2000']);
        self::assertSame('JPY', $refund['currency'], 'recorded as sent');

        $sale = $this->postback(['payout' => '7.50', 'source' => 'api']);

        self::assertFalse($sale['duplicate']);
        self::assertSame([], $this->takenBack());
        self::assertSame(['0', '0'], array_column($this->ledger(100), 'deleted'), 'both rows stand, each in its own currency');

        // At the campaign's payout the payout itself says the rate.
        $this->postback(['transaction_id' => 'ORD-2', 'payout' => '-2000']);
        $this->postback(['transaction_id' => 'ORD-2']);
        self::assertSame(['-12.00000 EUR (-2000.00000 JPY)'], $this->takenBack());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function resent(): iterable
    {
        yield 'one goal, the amount again' => ['one goal', true];
        yield 'two goals, the amount again' => ['two goals', true];
        yield 'one goal, no amount' => ['one goal', false];
        yield 'two goals, no amount' => ['two goals', false];
    }

    /**
     * An early refund left on file for want of a rate is the network's to
     * send again: recorded then, it is taken once.
     *
     * @dataProvider resent
     */
    public function testAnEarlyRefundLeftOnFileCountsOnceWhenItIsSentAgain(string $as, bool $stated): void
    {
        $this->shop('JPY');
        $this->goals($as, 'JPY');
        self::fixture('DELETE FROM 202_exchange_rates');
        self::fixture('UPDATE 202_aff_campaigns SET aff_campaign_payout=11 WHERE aff_campaign_id=7');
        $early = $this->postback(['payout' => '-2000']);
        $this->sale($as, 'JPY');
        self::assertSame([], $this->takenBack());
        $before = $this->ledger(100);
        self::assertSame(ReversalException::NO_RATE, $this->refusalOf(fn () => $this->postback(['payout' => '-2000'])));
        self::assertSame($before, $this->ledger(100), 'refused, it leaves the one on file');

        if ($stated) {
            $this->rate('JPY', 'EUR', '0.0060000000');
        }
        $refund = $stated ? ['payout' => '-2000'] : ['reversal' => true];
        self::assertFalse($this->postback($refund)['duplicate']);
        self::assertSame('0.00000', $this->clickState(100)['payout']);
        $deleted = array_column($this->ledger(100), 'deleted', 'conv_id');
        self::assertSame('1', (string) $deleted[$early['convId']]);

        $rows = $this->ledger(100);
        self::assertTrue($this->postback($refund)['duplicate'], 'and once more');
        self::assertSame($rows, $this->ledger(100));
    }

    /** @return iterable<string, array{string, array<string, mixed>, array<string, mixed>, string, bool}> */
    public static function anotherRefund(): iterable
    {
        foreach (['stating its amount', 'one goal', 'two goals'] as $as) {
            // 9 EUR sold, 4 USD of a refund on file as sent beside it.
            yield "$as, a part under another reference" => [
                $as, ['payout' => '-4', 'reversal_ref' => 'r1'], ['payout' => '-2', 'reversal_ref' => 'r2'], '3.20000', true];
            yield "$as, another part, neither with a reference" => [$as, ['payout' => '-4'], ['payout' => '-2'], '3.20000', true];
            yield "$as, the API's beside a payment platform's" => [
                $as, ['payout' => '-4', 'source' => 'clickbank', 'currency' => 'USD'], ['payout' => '-4', 'source' => 'api'], '1.00000', true];
            yield "$as, the same reference" => [
                $as, ['payout' => '-4', 'reversal_ref' => 'r1'], ['payout' => '-4', 'reversal_ref' => 'r1'], '5.40000', false];
            yield "$as, the rest of the sale under another reference" => [
                $as, ['payout' => '-4', 'reversal_ref' => 'r1'], ['payout' => '-10', 'reversal_ref' => 'r2'], '0.00000', false];
            yield "$as, all of it, no amount stated" => [
                $as, ['payout' => '-4', 'reversal_ref' => 'r1'], ['reversal' => true, 'reversal_ref' => 'r2'], '0.00000', false];
        }
        yield 'a payment platform takes back all of it' => ['stating its amount', ['payout' => '-4'],
            ['payout' => '9', 'source' => 'clickbank', 'reversal' => true, 'cap_at_sale' => true, 'reverses_partially' => true], '0.00000', false];
        yield 'a payment platform takes back a part' => ['stating its amount', ['payout' => '-4'],
            ['payout' => '4', 'source' => 'clickbank', 'reversal' => true, 'cap_at_sale' => true, 'reverses_partially' => true], '1.00000', true];
    }

    /**
     * An early refund left on file is deleted only by the same refund sent
     * again, or once all of the sale is taken back.
     *
     * @param array<string, mixed> $early
     * @param array<string, mixed> $later
     * @dataProvider anotherRefund
     */
    public function testAnotherRefundLeavesTheEarlyOneOnFile(string $as, array $early, array $later, string $left, bool $stands): void
    {
        $this->shop('USD');
        $this->goals($as, 'USD');
        self::fixture('DELETE FROM 202_exchange_rates');
        self::fixture('UPDATE 202_aff_campaigns SET aff_campaign_payout=11 WHERE aff_campaign_id=7');
        $first = $this->postback($early);
        if ($as === 'stating its amount') {
            $this->postback(['payout' => '9', 'source' => 'api']);
        } else {
            $this->sale($as, 'USD');
        }
        self::assertSame([], $this->takenBack());
        self::assertSame('5.00000', $this->clickState(100)['payout'], 'the refund counts as it was sent');
        $this->rate('USD', 'EUR', '0.9000000000');

        self::assertFalse($this->postback($later)['duplicate']);
        self::assertSame($left, $this->clickState(100)['payout']);
        $deleted = array_column($this->ledger(100), 'deleted', 'conv_id');
        self::assertSame($stands ? '0' : '1', (string) $deleted[$first['convId']]);
    }

    /** Of two refunds left on file, the one that can be taken off the sale takes the other with it, once nothing is left. */
    public function testAnEarlyRefundWithNoRateGoesWhenAnotherTookTheWholeSale(): void
    {
        $this->shop('USD');
        self::fixture('DELETE FROM 202_exchange_rates');
        self::fixture('UPDATE 202_aff_campaigns SET aff_campaign_payout=11 WHERE aff_campaign_id=7');
        $this->postback(['payout' => '-4']);
        $this->postback(['payout' => '-9', 'source' => 'clickbank', 'currency' => 'EUR']);

        $this->postback(['payout' => '9', 'source' => 'api']);
        self::assertSame(['-9.00000 EUR'], $this->takenBack());
        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    public function testAnEarlyRefundWithNoCurrencyRecordedIsNotGivenItsSales(): void
    {
        $this->shop('JPY');
        $refund = $this->postback(['payout' => '-2000']);
        self::fixture("UPDATE 202_conversion_logs SET currency='', stated_amount=NULL, stated_currency=NULL WHERE conv_id=" . $refund['convId']);

        self::assertFalse($this->postback()['duplicate']);
        self::assertSame([], $this->takenBack());
    }

    public function testARefundOfASaleWithNoCurrencyRecordedIsRecordedBesideItAsStated(): void
    {
        $this->shop('JPY');
        $sale = $this->postback(['payout' => '2000']);
        self::fixture("UPDATE 202_conversion_logs SET click_payout=2000, currency='', stated_amount=NULL, stated_currency=NULL WHERE conv_id=" . $sale['convId']);

        $this->postback(['payout' => '-2000']);
        self::assertSame(['-2000.00000 '], $this->takenBack());
    }

    /** An account in dollars with a campaign paid in $campaign, a sale at its payout, and then the change to euros. */
    private function soldInDollarsThenEuros(string $campaign): void
    {
        $this->account('USD');
        $this->campaign(7, 'accumulate', '10.00');
        self::fixture("UPDATE 202_aff_campaigns SET aff_campaign_currency='$campaign', aff_campaign_foreign_payout="
            . ($campaign === 'USD' ? '0' : '9.00') . ' WHERE aff_campaign_id=7');
        $this->click(100, 7);
        $this->postback(['conv_time' => self::T]);
    }

    private function moveToEuros(): void
    {
        $updates = \Prosper202\User\CurrencyChange::plan($this->conn, 1, 'EUR', 'USD', static fn (): array => ['exchange_payout' => '9.00']);
        $this->conn->transaction(function () use ($updates): void {
            $this->account('EUR');
            \Prosper202\User\CurrencyChange::apply($this->conn, $updates);
            \Prosper202\User\CurrencyChange::record($this->conn, 1, 'USD', 'EUR', time() - 60);
        });
    }

    public function testASaleFromBeforeAChangeOfCurrencyIsRefundedInItsOwn(): void
    {
        $this->soldInDollarsThenEuros('USD');
        $this->moveToEuros();
        $this->rate('USD', 'EUR', '0.9000000000');

        $this->postback(['payout' => '-10']);
        self::assertSame(['-10.00000 USD'], $this->takenBack(), 'its campaign still pays dollars');
        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    public function testASaleInTheAccountsEarlierCurrencyIsRefundedFromACampaignPaidInItsNewOne(): void
    {
        $this->soldInDollarsThenEuros('EUR');
        $this->moveToEuros();

        self::assertSame(ReversalException::NO_RATE, $this->refusalOf(fn () => $this->postback(['payout' => '-9'])));
        // The next refresh asks for the pair, though no campaign is paid in dollars any more.
        $this->refreshRates(['USD>EUR' => '90000.00']);
        $this->postback(['payout' => '-9']);
        self::assertSame(['-10.00000 USD (-9.00000 EUR)'], $this->takenBack());
        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    /** Rates are kept into the account's currency, so two others meet through it. */
    public function testARefundInAThirdCurrencyIsConvertedThroughTheAccounts(): void
    {
        $this->soldInDollarsThenEuros('USD');
        $this->moveToEuros();
        self::fixture("UPDATE 202_aff_campaigns SET aff_campaign_currency='JPY', aff_campaign_foreign_payout=1500 WHERE aff_campaign_id=7");
        $this->refreshRates(['USD>EUR' => '90000.00', 'JPY>EUR' => '600.00']);

        $this->postback(['payout' => '-1500']);
        self::assertSame(['-10.00000 USD (-1500.00000 JPY)'], $this->takenBack());
    }

    /** @param array<string, string> $answers what 100000 of the pair's first is in its second */
    private function refreshRates(array $answers): void
    {
        $asked = [];
        \Prosper202\Conversion\Ledger\ExchangeRateCache::refresh($this->conn, static function (string $from, string $to) use ($answers, &$asked): ?string {
            $asked[] = "$from>$to";

            return $answers["$from>$to"] ?? null;
        }, time());
        sort($asked);
        $expected = array_keys($answers);
        sort($expected);
        self::assertSame($expected, $asked);
    }

    public function testACampaignThatDoesNotSayItsCurrencyIsRefundedAsStated(): void
    {
        $this->soldInDollarsThenEuros('USD');
        self::fixture('UPDATE 202_aff_campaigns SET aff_campaign_deleted=1 WHERE aff_campaign_id=7');
        $this->moveToEuros();
        $this->rate('USD', 'EUR', '0.9000000000');

        $this->postback(['payout' => '-10']);
        self::assertSame(['-10.00000 USD'], $this->takenBack());
    }

    public function testACampaignsNewCurrencyDoesNotChangeHowASaleThatStatedItsAmountIsRefunded(): void
    {
        $this->shop('JPY');
        $this->postback(['payout' => '2000']);
        self::fixture("UPDATE 202_aff_campaigns SET aff_campaign_currency='USD', aff_campaign_foreign_payout=10 WHERE aff_campaign_id=7");
        $this->rate('USD', 'EUR', '0.9000000000');

        $this->postback(['payout' => '-1000']);
        self::assertSame(['-6.00000 EUR (-1000.00000 JPY)'], $this->takenBack());
    }

    public function testARefundIsReadInItsSalesCampaignsCurrencyAfterAReClickOnAnother(): void
    {
        $this->shop('JPY');
        $this->postback();
        $this->campaign(8, 'accumulate', '3.00');
        self::fixture("UPDATE 202_aff_campaigns SET aff_campaign_currency='EUR', aff_campaign_foreign_payout=0 WHERE aff_campaign_id=8");
        self::fixture('UPDATE 202_clicks SET aff_campaign_id=8 WHERE click_id=100');

        $this->postback(['payout' => '-2000']);
        self::assertSame(['-12.00000 EUR (-2000.00000 JPY)'], $this->takenBack());
    }

    /** @return iterable<string, array{array<string, mixed>, list<string>}> */
    public static function otherCallers(): iterable
    {
        yield 'the API states the sale\'s currency' => [['payout' => '-6', 'source' => 'api'], ['-6.00000 EUR']];
        yield 'a payment platform\'s was checked against the sale\'s' => [
            ['payout' => '6', 'source' => 'zaxaa', 'reversal' => true, 'cap_at_sale' => true], ['-6.00000 EUR']];
        yield 'one that states more is capped' => [
            ['payout' => '40', 'source' => 'clickbank', 'reversal' => true, 'cap_at_sale' => true, 'reverses_partially' => true], ['-12.00000 EUR']];
        yield 'a named currency is that one' => [['payout' => '-1000', 'source' => 'api', 'currency' => 'JPY'], ['-6.00000 EUR (-1000.00000 JPY)']];
        yield 'named, and capped in the sale\'s' => [
            ['payout' => '4000', 'source' => 'zaxaa', 'currency' => 'JPY', 'reversal' => true, 'cap_at_sale' => true], ['-12.00000 EUR']];
        yield 'named, the sale\'s own' => [['payout' => '-6', 'currency' => 'EUR'], ['-6.00000 EUR']];
    }

    /**
     * @param array<string, mixed> $refund
     * @param list<string> $taken
     * @dataProvider otherCallers
     */
    public function testOtherCallersRefunds(array $refund, array $taken): void
    {
        $this->shop('JPY');
        $this->postback();

        $this->postback($refund);
        self::assertSame($taken, $this->takenBack());
    }

    /** @return iterable<string, array{string, string, list<string>, string}> */
    public static function twoRefunds(): iterable
    {
        yield 'each of the whole sale, a postback\'s sale' => ['postback', '-9', ['-9.00000 EUR'], '0.00000'];
        yield 'each of the whole sale, the platform\'s sale' => ['clickbank', '-9', ['-9.00000 EUR'], '0.00000'];
        yield 'each of a part, the platform\'s sale' => ['clickbank', '-3', ['-3.00000 EUR', '-3.00000 EUR'], '3.00000'];
    }

    /**
     * Two reports of a refund, the network's and the payment platform's, can
     * both come before the sale: the sale is recorded, and taken back once.
     *
     * @param list<string> $taken
     * @dataProvider twoRefunds
     */
    public function testTwoRefundsBeforeTheSaleDoNotStopIt(string $soldBy, string $each, array $taken, string $left): void
    {
        $this->shop('EUR');
        $this->postback(['payout' => $each]);
        $platform = $this->postback(['payout' => $each, 'source' => 'clickbank']);
        self::assertFalse($platform['duplicate']);

        $sale = $this->postback(['payout' => '9', 'source' => $soldBy]);
        self::assertFalse($sale['duplicate']);
        self::assertSame($taken, $this->takenBack());
        self::assertSame($left, $this->clickState(100)['payout']);

        $rows = $this->ledger(100);
        self::assertTrue($this->postback(['payout' => '9', 'source' => $soldBy])['duplicate'], 'a retry of the sale');
        self::assertTrue($this->postback(['payout' => $each])['duplicate'], 'and of the network\'s refund');
        self::assertSame($rows, $this->ledger(100));
    }
}
