<?php

declare(strict_types=1);

namespace Tests\AdCopy;

use PHPUnit\Framework\TestCase;
use Prosper202\AdCopy\AdCopyCheck;

/**
 * Lines of one ad are compared with each other for repeats, so the work grows
 * with the square of an ad's lines. An ad past MAX_LINES_PER_AD is named in
 * skipped, not checked and not dropped unseen.
 */
final class AdCopyLineCapTest extends TestCase
{
    private static function ad(int $lines, string $word): string
    {
        $out = '';
        for ($i = 0; $i < $lines; $i++) {
            $out .= "H: $word sale number $i today\n";
        }

        return $out;
    }

    public function testAnAdAtTheCapIsChecked(): void
    {
        $r = AdCopyCheck::checkCopy(self::ad(AdCopyCheck::MAX_LINES_PER_AD, 'Boot'), ['google']);
        self::assertSame([1, AdCopyCheck::MAX_LINES_PER_AD, []], [$r['summary']['ads'], $r['summary']['lines'], $r['skipped']]);
    }

    public function testAnAdPastTheCapIsNamedInSkippedAndTheOthersAreChecked(): void
    {
        $copy = "Ad 1: Short\n" . self::ad(3, 'Shoe') . "Ad 2: Long\n" . self::ad(AdCopyCheck::MAX_LINES_PER_AD + 1, 'Boot');
        $r = AdCopyCheck::checkCopy($copy, ['google']);
        self::assertSame([1, 3], [$r['summary']['ads'], $r['summary']['lines']]);
        self::assertSame('Ad 1: Short', $r['ads'][0]['label']);
        self::assertCount(1, $r['skipped']);
        self::assertStringStartsWith('Ad 2: Long (', $r['skipped'][0]);
        self::assertStringContainsString((string) (AdCopyCheck::MAX_LINES_PER_AD + 1) . ' lines', $r['skipped'][0]);
    }

    public function testAdsPastTheLineLimitAreCountedAsNotChecked(): void
    {
        $perAd = 50;
        $fit = intdiv(AdCopyCheck::MAX_LINES, $perAd);
        $copy = '';
        for ($a = 0; $a < $fit + 3; $a++) {
            $copy .= "---\n" . self::ad($perAd, 'Ad' . $a);
        }
        $r = AdCopyCheck::checkCopy($copy, ['google']);
        self::assertSame([$fit, $fit * $perAd, 3, []], [$r['summary']['ads'], $r['summary']['lines'], $r['ads_not_checked'], $r['skipped']]);
    }

    public function testTheLargestCopyIsCheckedInBoundedTime(): void
    {
        // One ad of short lines filling the byte limit: about 37,000 lines.
        $copy = '';
        for ($i = 0; strlen($copy) < AdCopyCheck::MAX_COPY_BYTES - 40; $i++) {
            $copy .= "H: Boot sale $i now\n";
        }
        $start = microtime(true);
        $r = AdCopyCheck::checkCopy($copy, ['google']);
        self::assertSame(0, $r['summary']['ads']);
        self::assertCount(1, $r['skipped']);
        self::assertLessThan(10.0, microtime(true) - $start);
    }
}
