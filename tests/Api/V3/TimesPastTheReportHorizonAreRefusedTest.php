<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ConversionsController;
use Api\V3\Controllers\LtvController;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\LtvBody;
use PHPUnit\Framework\TestCase;
use Prosper202\Report\LocalTime;
use Tests\Support\FakeMysqliConnection;

/**
 * A time a caller states for a revenue event or a conversion is no later
 * than LocalTime converts with the offset in force at it
 * (LocalTime::latestConvertible(), documentation/invariants/time.md,
 * TIME-16). Past that the SQL takes the zone's last listed offset: a revenue
 * event at 2030-08-01T04:30Z for an account in New York, asked in 2026, was
 * in the July cohort. The three writers that take such a time from a caller
 * refuse it with a 422 naming the field and the limit, before anything is
 * written; every other writer of the columns LocalTime reads stamps the
 * server's clock or refuses a future time already (the catalogue lists them).
 */
final class TimesPastTheReportHorizonAreRefusedTest extends TestCase
{
    public function testTheLimitIsWhereTheOffsetsStop(): void
    {
        $now = 1_796_000_000;
        $offsets = LocalTime::offsets('America/New_York', $now);
        self::assertLessThanOrEqual(LocalTime::latestConvertible($now), $offsets[count($offsets) - 1][0]);

        // The reproduction: past the limit the SQL's offset is not the zone's.
        $past = 1_911_789_000; // 2030-08-01T04:30:00Z
        self::assertGreaterThan(LocalTime::latestConvertible($now), $past);
        $last = $offsets[count($offsets) - 1][1];
        self::assertSame('2030-07', gmdate('Y-m', $past + $last), 'the SQL dates it in July');
        self::assertSame('2030-08', (new \DateTimeImmutable('@' . $past))->setTimezone(new \DateTimeZone('America/New_York'))->format('Y-m'));
    }

    public function testASubscriptionEventIsReadUpToTheLimitAndNoFurther(): void
    {
        $now = 1_796_000_000;
        $limit = LocalTime::latestConvertible($now);
        self::assertSame([], LtvBody::subscriptionEvent(['occurred_at' => $limit], $now));
        $errors = LtvBody::subscriptionEvent(['occurred_at' => $limit + 1], $now);
        self::assertSame(['occurred_at'], array_keys($errors));
        self::assertStringContainsString("0 to $limit", $errors['occurred_at']);
        self::assertStringContainsString('732 days ahead', $errors['occurred_at']);
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function writers(): iterable
    {
        yield 'POST /ltv/revenue' => ['revenue', 'occurred_at', ['event_type' => 'purchase', 'amount' => 10, 'customer_ref' => 'c1']];
        yield 'POST /ltv/subscriptions/{id}/events' => ['subscriptionEvent', 'occurred_at', ['event_type' => 'renewal']];
        yield 'POST /conversions' => ['conversion', 'conv_time', ['click_id' => 5]];
    }

    /**
     * @dataProvider writers
     * @param array<string, mixed> $rest
     */
    public function testATimePastTheLimitIsRefusedNamingTheFieldAndTheLimit(string $handler, string $field, array $rest): void
    {
        $conn = new FakeMysqliConnection();
        $at = LocalTime::latestConvertible(time()) + 3600;
        try {
            $this->send($handler, $conn, [$field => $at] + $rest);
            self::fail("$handler($field=$at) answered instead of refusing");
        } catch (ValidationException $e) {
            self::assertSame([$field], array_keys($e->getFieldErrors()), "the 422 names $field");
            self::assertMatchesRegularExpression('/^A whole number, 0 to \d+: a unix time no more than 732 days ahead/', $e->getFieldErrors()[$field]);
        }
        foreach ($conn->preparedSql as $sql) {
            self::assertDoesNotMatchRegularExpression('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql, 'nothing was written');
        }
    }

    /**
     * @dataProvider writers
     * @param array<string, mixed> $rest
     */
    public function testATimeWithinTheLimitIsNotRefusedForIt(string $handler, string $field, array $rest): void
    {
        $at = LocalTime::latestConvertible(time()) - 3600;
        try {
            $this->send($handler, new FakeMysqliConnection(), [$field => $at] + $rest);
        } catch (ValidationException $e) {
            self::assertArrayNotHasKey($field, $e->getFieldErrors());
        } catch (\Throwable) {
            // The fake has no rows for what follows the check.
        }
        $this->addToAssertionCount(1);
    }

    /** @param array<string, mixed> $payload */
    private function send(string $handler, FakeMysqliConnection $conn, array $payload): void
    {
        match ($handler) {
            'revenue' => (new LtvController($conn, 7))->recordRevenue($payload),
            'subscriptionEvent' => (new LtvController($conn, 7))->subscriptionEvent('s1', $payload),
            'conversion' => (new ConversionsController($conn, 7))->create($payload),
        };
    }
}
