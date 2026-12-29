<?php

declare(strict_types=1);

namespace Tests\Integrations;

use PHPUnit\Framework\TestCase;
use Prosper202\Integrations\Health;
use Prosper202\Integrations\Registry;
use Tests\Support\FakeMysqliConnection;

/**
 * The sample a connection's test walks through is one the provider's URL
 * would take: signed with the secret it verifies with, and no other, and read
 * as a sale on the click it names, at every URL the provider is given.
 */
final class SampleNotificationsTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function urls(): iterable
    {
        foreach (Registry::inbound() as $id => $manifest) {
            foreach ($manifest->inbound->endpoints ?? [] as $endpoint) {
                yield $endpoint->key => [$id, $endpoint->key];
            }
        }
    }

    /** @dataProvider urls */
    public function testASampleVerifiesWithItsSecretAloneAndReadsAsASale(string $id, string $endpoint): void
    {
        $adapter = Registry::get($id)->inbound?->adapter(new FakeMysqliConnection(), $endpoint);
        self::assertNotNull($adapter);
        // The clock's: a signature that states its time is refused once it is old.
        $now = time();
        $sample = $adapter->sample('the-right-secret-123', 4711, $now);

        self::assertNull($adapter->verify($sample, [7 => ['another-secret-12345']]), 'a secret that did not sign it verified it');
        $verified = $adapter->verify($sample, [7 => ['another-secret-12345'], 9 => ['the-right-secret-123']]);
        self::assertSame([9], $verified?->accounts());

        $sale = $adapter->parse($sample);
        self::assertTrue($sale->kind->records());
        self::assertSame(4711, $sale->clickId);
        self::assertEqualsWithDelta(1.0, (float) $sale->amount, 0.0);
        self::assertStringContainsString((string) $now, (string) $sale->transactionId);
        self::assertStringNotContainsString('the-right-secret-123', serialize([$sample->fields, $sample->body, $sample->headers]));
    }

    public function testTheStatusIsTheNewestTrysAndHalfFailedIsFailing(): void
    {
        self::assertSame(Health::WAITING, Health::statusOf([]));
        self::assertSame(Health::WORKING, Health::statusOf([true, false, false, false]));
        self::assertSame(Health::SOME_FAILED, Health::statusOf([false, true, true]));
        self::assertSame(Health::FAILING, Health::statusOf([false, true]));
        self::assertSame(Health::FAILING, Health::statusOf([false]));
    }

    public function testAnErrorRateIsAnsweredOnlyWhereTriesWereMade(): void
    {
        self::assertNull((new Health(Health::WAITING, '', seen: 0))->toArray()['recent']);
        self::assertSame(['tries' => 3, 'failed' => 1, 'error_rate' => 0.3333, 'since' => 5],
            (new Health(Health::WORKING, '', seen: 3, failed: 1, since: 5))->toArray()['recent']);
    }
}
