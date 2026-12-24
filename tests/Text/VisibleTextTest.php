<?php

declare(strict_types=1);

namespace Tests\Text;

use PHPUnit\Framework\TestCase;
use Prosper202\Text\VisibleText;

/** What draws as nothing, or reorders what is beside it, is written out. */
final class VisibleTextTest extends TestCase
{
    /** @dataProvider hidden */
    public function testAHiddenCharacterIsWrittenOut(int $character): void
    {
        self::assertSame(
            'a' . sprintf('[U+%04X]', $character) . 'b',
            VisibleText::writtenOut('a' . mb_chr($character, 'UTF-8') . 'b')
        );
    }

    /** @return iterable<string, array{int}> */
    public static function hidden(): iterable
    {
        $characters = [
            0x00, 0x09, 0x0A, 0x0D, 0x1B, 0x7F, 0x85, 0xAD, 0x034F, 0x061C, 0x115F, 0x1160, 0x17B4, 0x17B5, 0x180B, 0x180E,
            0x180F, 0x200B, 0x200C, 0x200D, 0x200E, 0x200F, 0x2028, 0x2029, 0x202A, 0x202E, 0x2060, 0x2064, 0x2066, 0x2069,
            0x206F, 0x2800, 0x3164, 0xE000, 0xFE00, 0xFE0F, 0xFEFF, 0xFFA0, 0xFFF9, 0xFFFB, 0xFFFC, 0x1BCA0, 0x1D173,
            0xE0001, 0xE0020, 0xE007F, 0xE0100, 0xE01EF,
        ];
        foreach ($characters as $character) {
            yield sprintf('U+%04X', $character) => [$character];
        }
    }

    public function testWhatAPersonReadsStaysAsItIs(): void
    {
        foreach (['', "Dan\u{2019}s MacBook Pro (16\u{2033})", '日本語のパソコン', 'Müller <b>&amp;', "\u{1F4BB}", 'עברית', "e\u{0301}"] as $text) {
            self::assertSame($text, VisibleText::writtenOut($text));
        }
    }

    public function testWhatIsNotTextIsRefused(): void
    {
        foreach (["\xff", "a\xC3(", "\xED\xA0\x80"] as $bytes) {
            self::assertNull(VisibleText::writtenOut($bytes));
        }
    }
}
