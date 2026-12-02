<?php

declare(strict_types=1);

namespace Tests\AdCopy;

use PHPUnit\Framework\TestCase;
use Prosper202\AdCopy\AdCopyCheck;

final class AdCopyFieldRulesTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function lineIssues(array $answer, int $line = 0): array
    {
        return $answer['ads'][0]['lines'][$line]['issues'];
    }

    public function testTikTokRefusesAdTextPast100(): void
    {
        $r = AdCopyCheck::checkCopy('Ad text: ' . str_repeat('Comfortable boots ', 6) . 'today', ['tiktok']);
        $line = $r['ads'][0]['lines'][0];
        self::assertSame(113, $line['counts'][0]['count']);
        self::assertTrue($line['counts'][0]['hard']);
        self::assertSame('fix', $line['status']);
        self::assertSame(['len'], array_column(self::lineIssues($r), 'code'));
        self::assertSame(1, $r['summary']['over_hard_limit']);
        self::assertSame(0, $r['summary']['cut_off']);
    }

    public function testTikTokCountsADoubleWidthCharacterAsTwo(): void
    {
        $r = AdCopyCheck::checkCopy('Ad text: ' . str_repeat('靴', 51), ['tiktok']);
        self::assertSame(102, $r['ads'][0]['lines'][0]['counts'][0]['count']);
        self::assertSame('fix', $r['ads'][0]['lines'][0]['status']);
    }

    public function testAPinToPositionZeroIsAPositionThatDoesNotExist(): void
    {
        $copy = "H: Boots for every trail [pin 0]\nH: Waterproof hiking boots\nH: Free returns on boots\n"
            . "D: Dry feet on every trail this season.\nD: Order today and get free returns.";
        $r = AdCopyCheck::checkCopy($copy, ['google']);
        $codes = array_column($r['ads'][0]['issues'], 'code');
        self::assertContains('pinpos', $codes);
        self::assertNotContains('pinfill', $codes);
    }
}
