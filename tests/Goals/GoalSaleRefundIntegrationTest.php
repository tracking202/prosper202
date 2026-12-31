<?php

declare(strict_types=1);

namespace Tests\Goals;

use Api\V3\Controllers\ConversionsController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\ReversalException;
use Prosper202\Conversion\MysqlConversionRepository;

/**
 * A refund of a sale that goals recorded: one event under one transaction id
 * can reach several goals, each with a row of its own, and the refund takes
 * back every paid one of them, once.
 *
 * @group integration
 */
final class GoalSaleRefundIntegrationTest extends TestCase
{
    use GoalDatabase;

    private const T = 1_650_000_000;

    /** A tracked goal and paid goals of these amounts, all reached by `sale`. */
    private function shop(string $mode, string ...$paid): void
    {
        $this->campaign(7, $mode);
        $this->click(100, 7);
        $this->goal(7, ['name' => 'Seen', 'trigger' => ['event' => 'sale']], false);
        foreach ($paid as $i => $amount) {
            $this->goal(7, ['name' => 'Paid ' . $i, 'trigger' => ['event' => 'sale'], 'value' => ['type' => 'fixed', 'amount' => $amount]]);
        }
    }

    /** @param array<string, mixed> $more */
    private function refund(string $transaction, array $more = ['reversal' => true]): array
    {
        return (new MysqlConversionRepository($this->conn))->record(
            1,
            ['click_id' => 100, 'transaction_id' => $transaction, 'source' => 'postback'] + $more,
            MatchMethod::CLICK_ID
        );
    }

    private function refusal(callable $refund): string
    {
        try {
            $refund();
        } catch (ReversalException $e) {
            return $e->kind;
        }
        self::fail('the refund was recorded');
    }

    /** @return iterable<string, array{string}> */
    public static function modes(): iterable
    {
        yield 'accumulating' => ['accumulate'];
        yield 'replacing' => ['replace'];
    }

    /** @dataProvider modes */
    public function testARefundTakesBackThePaidGoalAndNotTheTrackedOne(string $mode): void
    {
        $this->shop($mode, '49');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);
        self::assertSame('49.00000', $this->clickState(100)['payout']);

        $refund = $this->refund('ORD-1');
        self::assertSame('0.00000', $this->clickState(100)['payout']);
        self::assertCount(3, $this->ledger(100), 'the tracked row, the paid row and one reversal');

        $again = $this->refund('ORD-1');
        self::assertTrue($again['duplicate']);
        self::assertSame($refund['convId'], $again['convId']);
        self::assertCount(3, $this->ledger(100));
    }

    /** @dataProvider modes */
    public function testARefundTakesBackEveryPaidGoalOfTheSaleOnce(string $mode): void
    {
        $this->shop($mode, '30', '5');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);
        self::assertSame($mode === 'accumulate' ? '35.00000' : '5.00000', $this->clickState(100)['payout']);

        $this->refund('ORD-1');
        self::assertSame('0.00000', $this->clickState(100)['payout']);
        $rows = $this->ledger(100);
        self::assertSame(['-30.00000', '-5.00000'], $this->takenBack());

        self::assertTrue($this->refund('ORD-1')['duplicate'], 'a retry');
        self::assertSame($rows, $this->ledger(100));
        self::assertSame(ReversalException::CONFLICT, $this->refusal(fn () => $this->refund('ORD-1', ['reversal' => true, 'reversal_ref' => 'RF-2'])));
        self::assertSame($rows, $this->ledger(100), 'a second, different refund of it takes nothing');
    }

    /** @return list<string> the live reversals' amounts, largest first */
    private function takenBack(): array
    {
        $amounts = array_column(self::$db->query('SELECT click_payout FROM 202_conversion_logs WHERE click_id = 100'
            . ' AND reverses_conv_id IS NOT NULL AND deleted = 0 ORDER BY click_payout, conv_id')->fetch_all(MYSQLI_ASSOC), 'click_payout');

        return array_values($amounts);
    }

    public function testAPartialRefundTakesBackItsAmountAcrossThePaidGoals(): void
    {
        $this->shop('accumulate', '30', '5');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);

        $this->refund('ORD-1', ['payout' => '-32']);
        self::assertSame('3.00000', $this->clickState(100)['payout']);
        self::assertSame(['-30.00000', '-2.00000'], $this->takenBack());
        self::assertTrue($this->refund('ORD-1', ['payout' => '-32'])['duplicate'], 'a retry');
        self::assertSame('3.00000', $this->clickState(100)['payout']);
        self::assertSame(ReversalException::CONFLICT, $this->refusal(
            fn () => $this->refund('ORD-1', ['payout' => '-3', 'reversal_ref' => 'RF-2'])
        ));
    }

    public function testAPartialRefundWithinOneGoalWritesOneReversal(): void
    {
        $this->shop('accumulate', '30', '5');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);

        $this->refund('ORD-1', ['payout' => '-12']);
        self::assertSame(['-12.00000'], $this->takenBack());
        self::assertSame('23.00000', $this->clickState(100)['payout']);
    }

    public function testAPartialRefundOnAReplacingCampaignComesOffTheGoalThatCounts(): void
    {
        $this->shop('replace', '30', '5');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);

        $this->refund('ORD-1', ['payout' => '-4']);
        self::assertSame('1.00000', $this->clickState(100)['payout']);
    }

    public function testASaleNoGoalPaidForHasNothingToTakeBack(): void
    {
        $this->shop('accumulate');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);

        self::assertSame(ReversalException::NO_TARGET, $this->refusal(fn () => $this->refund('ORD-1')));
        self::assertSame(ReversalException::NO_TARGET, $this->refusal(fn () => $this->refund('ORD-1', ['payout' => '-20'])));
        self::assertCount(1, $this->ledger(100));
        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    public function testAnotherSaleOnTheClickAndAnotherEventUnderTheIdKeepTheirMoney(): void
    {
        $this->campaign(7);
        $this->click(100, 7);
        $this->goal(7, ['name' => 'Sale', 'trigger' => ['event' => 'sale'], 'value' => ['type' => 'fixed', 'amount' => '30'],
            'repeat' => ['mode' => 'each', 'max' => 10]]);
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'SUB-1')]);
        $this->ingest(100, [$this->event('e2', 'sale', self::T + 60, [], null, false, 'SUB-1')]);
        $this->ingest(100, [$this->event('e3', 'sale', self::T + 90, [], null, false, 'ORD-9')]);
        self::assertSame('90.00000', $this->clickState(100)['payout']);

        $this->refund('SUB-1');
        self::assertSame('60.00000', $this->clickState(100)['payout'], 'the first payment under the id, not its renewal');
    }

    public function testADeletedGoalRowIsNotTakenBackAgain(): void
    {
        $this->shop('accumulate', '30', '5');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);
        $first = array_values(array_filter($this->ledger(100), static fn (array $r): bool => $r['click_payout'] === '30.00000'))[0];
        (new MysqlConversionRepository($this->conn))->softDelete((int) $first['conv_id'], 1);

        $this->refund('ORD-1');
        self::assertSame(['-5.00000'], $this->takenBack());
        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    /** @dataProvider modes */
    public function testARefundThatComesBeforeItsSaleIsTakenOffEveryPaidGoal(string $mode): void
    {
        $this->shop($mode, '30', '5');
        $this->refund('ORD-1', ['payout' => '-35']);
        self::assertSame('-35.00000', $this->clickState(100)['payout']);

        $sale = [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')];
        $this->ingest(100, $sale);
        self::assertSame('0.00000', $this->clickState(100)['payout']);
        self::assertSame(['-30.00000', '-5.00000'], $this->takenBack());

        $rows = $this->ledger(100);
        $this->ingest(100, $sale);
        self::assertTrue($this->refund('ORD-1', ['payout' => '-35'])['duplicate'], 'a retry of the refund');
        self::assertSame($rows, $this->ledger(100));
    }

    public function testARefundOfADeletedGoalSaleIsRefused(): void
    {
        $this->shop('accumulate', '30');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);
        foreach ($this->ledger(100) as $row) {
            (new MysqlConversionRepository($this->conn))->softDelete((int) $row['conv_id'], 1);
        }

        self::assertSame(ReversalException::NO_TARGET, $this->refusal(fn () => $this->refund('ORD-1', ['payout' => '-30'])));
    }

    /** @param array<string, mixed> $more */
    private function send(array $more = []): array
    {
        return (new ConversionsController(self::$db, 1))->create(['click_id' => 100, 'transaction_id' => 'ORD-1'] + $more);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function apiRefunds(): iterable
    {
        foreach (self::modes() as $name => [$mode]) {
            yield $name . ', after the sale' => [$mode, false];
            yield $name . ', before the sale' => [$mode, true];
        }
    }

    /** @dataProvider apiRefunds */
    public function testTheApiAnswersARetriedRefundWithTheOneRecorded(string $mode, bool $refundFirst): void
    {
        $this->shop($mode, '30', '5');
        $refund = $refundFirst ? ['payout' => '-35'] : ['status' => 'reversed', 'payout' => 35];
        $sale = [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')];
        if (!$refundFirst) {
            $this->ingest(100, $sale);
        }
        $first = $this->send($refund);
        self::assertArrayNotHasKey('duplicate', $first);
        if ($refundFirst) {
            $this->ingest(100, $sale);
        }
        self::assertSame(['-30.00000', '-5.00000'], $this->takenBack());
        $rows = $this->ledger(100);

        $again = $this->send($refund);
        self::assertTrue($again['duplicate']);
        if (!$refundFirst) {
            self::assertSame($first['data']['conv_id'], $again['data']['conv_id']);
        }
        self::assertTrue($this->send(['status' => 'reversed'])['duplicate'], 'stating no amount');
        // One goal's part is not what the refund stated.
        foreach ([30, 5, 34] as $other) {
            try {
                $this->send(['status' => 'reversed', 'payout' => $other]);
                self::fail($other . ' was answered as the refund of 35');
            } catch (ValidationException $e) {
                self::assertStringContainsString('payout recorded -35.00000, sent -' . $other . '.00000', $e->getMessage());
            }
        }
        self::assertSame($rows, $this->ledger(100));
        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    public function testARetriedRefundIsTheSameOneAfterAGoalOfItsSaleIsDeleted(): void
    {
        $this->shop('accumulate', '30', '5');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);
        $first = $this->send(['status' => 'reversed', 'payout' => 10]);
        $sold = array_values(array_filter($this->ledger(100), static fn (array $r): bool => $r['click_payout'] === '30.00000'))[0];
        (new MysqlConversionRepository($this->conn))->softDelete((int) $sold['conv_id'], 1);

        $again = $this->send(['status' => 'reversed', 'payout' => 10]);
        self::assertTrue($again['duplicate']);
        self::assertSame($first['data']['conv_id'], $again['data']['conv_id']);
        self::assertSame('5.00000', $this->clickState(100)['payout']);
    }

    public function testARefundOfAPartIsCompleteForItsReference(): void
    {
        $this->shop('accumulate', '30', '5');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);
        $first = $this->send(['status' => 'reversed', 'payout' => 10]);

        $again = $this->send(['status' => 'reversed']);
        self::assertTrue($again['duplicate']);
        self::assertSame($first['data']['conv_id'], $again['data']['conv_id']);
        self::assertSame('25.00000', $this->clickState(100)['payout']);
    }

    /** An earlier version took back one goal of the sale: the refund sent again takes the other. */
    public function testARefundThatTookOneWholeGoalIsFinishedByItsRetry(): void
    {
        $this->shop('accumulate', '30', '5');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);
        $this->refund('ORD-1');
        self::fixture("DELETE FROM 202_conversion_logs WHERE click_id = 100 AND click_payout = '-5.00000'");

        self::assertFalse($this->refund('ORD-1')['duplicate']);
        self::assertSame(['-30.00000', '-5.00000'], $this->takenBack());
        self::assertSame('0.00000', $this->clickState(100)['payout']);
    }

    public function testARetryOfADeletedRefundIsRefused(): void
    {
        $this->shop('accumulate', '30', '5');
        $this->ingest(100, [$this->event('e1', 'sale', self::T, [], null, false, 'ORD-1')]);
        $first = $this->send(['status' => 'reversed', 'payout' => 35]);
        (new MysqlConversionRepository($this->conn))->softDelete((int) $first['data']['conv_id'], 1);

        $this->expectException(ConflictException::class);
        $this->send(['status' => 'reversed', 'payout' => 35]);
    }
}
