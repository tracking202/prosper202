<?php

declare(strict_types=1);

namespace Tests\License;

use PHPUnit\Framework\TestCase;
use Prosper202\License\PaidLicence;
use Prosper202\License\ShellAccessCache;

/**
 * Whether a key's licence is paid, read from the licence record only: paid
 * or not within the grace period, and unknown (null) for anything else, which
 * the sign-in page reads as "show the ad".
 */
final class PaidLicenceTest extends TestCase
{
    private const KEY = 'paid-licence-test-key';
    private const NOW = 1_900_000_000;

    private MemoryLicenceAnswerStore $answers;

    protected function setUp(): void
    {
        $this->answers = new MemoryLicenceAnswerStore();
    }

    private function said(bool $paid, int $ago): void
    {
        $this->answers->saveAnswer(hash('sha256', self::KEY), ShellAccessCache::QUESTION_PAID, $paid, self::NOW - $ago);
    }

    /** @return iterable<string, array{?bool, int, ?bool}> */
    public static function answers(): iterable
    {
        yield 'paid an hour ago' => [true, 3600, true];
        yield 'free an hour ago' => [false, 3600, false];
        yield 'paid 29 days ago' => [true, 29 * 86400, true];
        yield 'paid 31 days ago: too old to count' => [true, 31 * 86400, null];
        yield 'free 31 days ago: unknown, not free' => [false, 31 * 86400, null];
        yield 'paid in the future (a clock step)' => [true, -60, null];
        yield 'nothing recorded' => [null, 0, null];
    }

    /** @dataProvider answers */
    public function testTheRecordedAnswerWithinTheGracePeriodDecides(?bool $said, int $ago, ?bool $paid): void
    {
        if ($said !== null) {
            $this->said($said, $ago);
        }
        self::assertSame($paid, PaidLicence::ofKey($this->answers, self::KEY, self::NOW));
    }

    public function testTheKeyIsReadTrimmedAsTheRecordersStoreIt(): void
    {
        $this->said(true, 60);
        self::assertTrue(PaidLicence::ofKey($this->answers, '  ' . self::KEY . "\n", self::NOW));
    }

    public function testNoKeyOrAnUnreadableRecordIsUnknown(): void
    {
        $this->said(true, 60);
        self::assertNull(PaidLicence::ofKey($this->answers, '', self::NOW), 'no key on the install');
        $this->answers->unreadable = true;
        self::assertNull(PaidLicence::ofKey($this->answers, self::KEY, self::NOW), 'a read that failed');
    }

    /** The validity record is another question: a valid free key is not paid. */
    public function testAValidKeyIsNotAPaidOne(): void
    {
        $this->answers->saveAnswer(hash('sha256', self::KEY), ShellAccessCache::QUESTION_VALID, true, self::NOW - 60);
        self::assertNull(PaidLicence::ofKey($this->answers, self::KEY, self::NOW));
    }

    /** What the sign-in and the CLI gate record is what this reads. */
    public function testTheLicenceServicesAnswerIsWhatItReads(): void
    {
        ShellAccessCache::recordLicence($this->answers, self::KEY, ['valid' => true, 'paid' => true]);
        self::assertTrue(PaidLicence::ofKey($this->answers, self::KEY));
        ShellAccessCache::recordLicence($this->answers, self::KEY, ['valid' => true, 'paid' => false]);
        self::assertFalse(PaidLicence::ofKey($this->answers, self::KEY));
        ShellAccessCache::recordLicence($this->answers, self::KEY, ['valid' => true, 'paid' => true]);
        ShellAccessCache::recordLicence($this->answers, self::KEY, ['valid' => false, 'paid' => false]);
        self::assertFalse(PaidLicence::ofKey($this->answers, self::KEY), 'a refused key is not paid');
        ShellAccessCache::invalidate(self::KEY);
    }
}
