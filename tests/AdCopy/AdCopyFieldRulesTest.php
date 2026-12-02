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

    /**
     * An emoji drawn as one by default counts 2 wherever its code point
     * sits, not only in the U+1Fxxx blocks; a keycap is an emoji too, and a
     * symbol asked for as text (FE0E) is not.
     *
     * @return array<string, array{string, int}>
     */
    public static function emoji(): array
    {
        return [
            'sparkles' => ["\u{2728}", 101],
            'check mark' => ["\u{2705}", 101],
            'star' => ["\u{2B50}", 101],
            'watch' => ["\u{231A}", 101],
            'keycap' => ["1\u{FE0F}\u{20E3}", 101],
            'heart as emoji' => ["\u{2764}\u{FE0F}", 101],
            'heart as text' => ["\u{2764}", 100],
            'sparkles as text' => ["\u{2728}\u{FE0E}", 100],
        ];
    }

    /** @dataProvider emoji */
    public function testTikTokCountsAnEmojiAsTwo(string $emoji, int $count): void
    {
        $r = AdCopyCheck::checkCopy('Ad text: ' . str_repeat('a', 99) . $emoji, ['tiktok']);
        $line = $r['ads'][0]['lines'][0];
        self::assertSame($count, $line['counts'][0]['count']);
        self::assertSame($count > 100 ? 'fix' : 'fits', $line['status']);
        self::assertSame($count > 100 ? 1 : 0, $r['summary']['over_hard_limit']);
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
