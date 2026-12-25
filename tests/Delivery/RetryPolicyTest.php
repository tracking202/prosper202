<?php

declare(strict_types=1);

namespace Tests\Delivery;

use PHPUnit\Framework\TestCase;
use Prosper202\Delivery\RetryPolicy;
use Prosper202\Http\RetryAfter;

/** How long a failed delivery waits, and what a receiver's Retry-After changes. */
final class RetryPolicyTest extends TestCase
{
    public function testTheTriesSpanAboutThreeDays(): void
    {
        $longest = $shortest = 0;
        for ($attempt = 1; $attempt < RetryPolicy::MAX_ATTEMPTS; $attempt++) {
            $longest += RetryPolicy::backoff($attempt);
            $shortest += RetryPolicy::backoff($attempt) * (100 - RetryPolicy::JITTER_PERCENT) / 100;
        }
        self::assertSame(268260, $longest, '74.5 hours');
        self::assertGreaterThan(59 * 3600, $shortest);
        self::assertSame([60, 120, 240], array_map(RetryPolicy::backoff(...), [1, 2, 3]));
        self::assertSame(RetryPolicy::LONGEST_WAIT, RetryPolicy::backoff(PHP_INT_MAX));
    }

    public function testAWaitIsShortenedAtRandomNeverLengthened(): void
    {
        $waits = [];
        for ($i = 0; $i < 400; $i++) {
            $waits[] = RetryPolicy::delay(10);
        }
        self::assertGreaterThan(50, count(array_unique($waits)), 'two receivers that failed together are not tried together');
        self::assertLessThanOrEqual(RetryPolicy::LONGEST_WAIT, max($waits));
        self::assertGreaterThanOrEqual(RetryPolicy::LONGEST_WAIT * 0.8, min($waits));
    }

    public function testARetryAfterLengthensAWaitUpToTheLongest(): void
    {
        self::assertSame(900, RetryPolicy::delay(1, 900));
        self::assertSame(RetryPolicy::LONGEST_WAIT, RetryPolicy::delay(1, 86400 * 30), 'bounded');
        self::assertGreaterThanOrEqual(768, RetryPolicy::delay(5, 1), 'and never shortens one');
        self::assertGreaterThanOrEqual(48, RetryPolicy::delay(1, 0));
    }

    /** @dataProvider headers */
    public function testARetryAfterHeaderIsReadInBothItsForms(?string $header, ?int $seconds): void
    {
        self::assertSame($seconds, RetryAfter::seconds($header, 1700000000.6));
    }

    /** @return array<string, array{?string, ?int}> */
    public static function headers(): array
    {
        return [
            'seconds' => ['120', 120],
            'spaced' => [' 120 ', 120],
            'a date' => ['Tue, 14 Nov 2023 22:15:20 GMT', 120],
            'a date gone by' => ['Tue, 14 Nov 2023 22:00:00 GMT', 0],
            'none' => [null, null],
            'empty' => ['', null],
            'negative' => ['-5', null],
            'a fraction' => ['1.5', null],
            'no such date' => ['Tue, 31 Feb 2023 22:15:20 GMT', null],
            'words' => ['soon', null],
            'too many digits' => [str_repeat('9', 40), null],
        ];
    }
}
