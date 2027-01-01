<?php

declare(strict_types=1);

namespace Tests\Conversion\PostbackQueue;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\PostbackQueue\Receipt;
use Prosper202\Conversion\PostbackQueue\UnreadableReceipt;

final class ReceiptTest extends TestCase
{
    private const LOG = [
        'click_id' => 7, 'user_id' => '3', 'conv_time' => 1700000000, 'ip' => '192.0.2.0', 'pixel_type' => 2, 'user_agent' => 'net',
        'click_payout' => '5.10', 'source' => 'postback', 'once_per_click' => false, 'notify_traffic_source' => true,
        'reversal' => false, 'reversal_ref' => '', 'event_name' => null, 'expected_campaign_id' => null, 'consent_withheld' => false,
        'once_per_click_strict' => false, 'confirmed_by' => ConfirmedBy::SIGNATURE,
    ];

    private static function receipt(array $log = [], string $amount = '5.10', string $id = 'T', array $request = []): ?Receipt
    {
        return Receipt::of(
            $log + self::LOG,
            MatchMethod::AD_CLICK_ID,
            '1.5',
            true,
            $amount,
            $id,
            ['customer_ref' => 'c-9'],
            [['sku' => 'A', 'quantity' => 2]],
            $request
        );
    }

    public function testWhatIsKeptIsWhatTheWriterWasOwed(): void
    {
        $kept = Receipt::decode(self::receipt(request: ['cust' => 'c-9', 'cust_sig' => 'aa', 'amount' => '5.10'])?->encode());
        self::assertSame([7, 3], [$kept->clickId(), $kept->userId()]);
        self::assertSame(array_intersect_key(self::LOG, $kept->log), $kept->log);
        self::assertSame(
            [MatchMethod::AD_CLICK_ID, '1.5', true, '5.10', 'T', ['customer_ref' => 'c-9'], [['sku' => 'A', 'quantity' => 2]], ['cust' => 'c-9', 'cust_sig' => 'aa']],
            [$kept->matchedBy, $kept->clickCpa, $kept->usePixelPayout, $kept->clickPayout, $kept->transactionId, $kept->customer, $kept->items, $kept->identity]
        );
    }

    public function testWhatProvedTheRequestIsKept(): void
    {
        foreach (ConfirmedBy::cases() as $by) {
            self::assertSame($by, Receipt::decode(self::receipt(['confirmed_by' => $by])?->encode())->confirmedBy);
        }
        $log = self::LOG;
        unset($log['confirmed_by']);
        $kept = Receipt::of($log, MatchMethod::CLICK_ID, '', false, '', 'T', [], [], []);
        self::assertSame(ConfirmedBy::NOT_RECORDED, $kept?->confirmedBy);
        $said = json_decode((string) $kept->encode(), true);
        foreach (['yes', null, 1, 'TOKEN'] as $unknown) {
            try {
                Receipt::decode((string) json_encode(['confirmed_by' => $unknown] + $said));
                self::fail('read ' . var_export($unknown, true));
            } catch (UnreadableReceipt $e) {
                self::assertStringContainsString('what proved it', $e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        self::receipt(['confirmed_by' => 'token']);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1?: string, 2?: string}> */
    public static function decidedByTheWriter(): iterable
    {
        yield 'a reversal' => [['reversal' => true]];
        yield 'a reversal id' => [['reversal_ref' => 'r1']];
        yield 'an event' => [['event_name' => 'signup']];
        yield 'a refusal of consent' => [['consent_withheld' => true]];
        yield 'a legacy PurLink' => [['expected_campaign_id' => 4]];
        yield 'a field added later' => [['something_new' => 1]];
        yield 'a negative amount' => [[], '-1'];
        yield 'an amount out of range' => [[], '99999999999'];
        yield 'an amount that is not a decimal' => [[], '1e3'];
        yield 'no id and no once per click' => [[], '1', ''];
        yield 'no click' => [['click_id' => 0]];
    }

    /** @dataProvider decidedByTheWriter */
    public function testAnAnswerThatDependsOnTheWriterIsNotKept(array $log, string $amount = '5', string $id = 'T'): void
    {
        self::assertNotNull(self::receipt([], '5', 'T'));
        self::assertNull(self::receipt($log, $amount, $id));
    }

    public function testBytesThatCannotBeKeptWholeAreNotKept(): void
    {
        self::assertNull(self::receipt(['user_agent' => "\xff\xfe"])?->encode());
    }

    public function testAKeptReceiptThatLostAPartIsRefused(): void
    {
        $kept = json_decode((string) self::receipt()?->encode(), true);
        foreach ([null, '{', '[]', ...array_map(static fn (string $part): string => (string) json_encode(array_diff_key($kept, [$part => 1])), array_keys($kept))] as $json) {
            try {
                Receipt::decode($json);
                self::fail('read ' . var_export($json, true));
            } catch (UnreadableReceipt) {
                self::addToAssertionCount(1);
            }
        }
    }
}
