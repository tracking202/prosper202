<?php

declare(strict_types=1);

namespace Tests\Repository;

use PHPUnit\Framework\TestCase;
use Prosper202\Repository\Mysql\MysqlLocationRepository;
use Prosper202\Repository\StoredText;
use Tests\Support\Property;

/**
 * A value cut to its column (documentation/invariants/click.md, CLICK-13):
 * the cut is the start of the value, fits, is the same cut again, and never
 * ends inside a character. A cached lookup cuts, then the repository under
 * it cuts again, and both must name the one row; a cut that split a
 * character stored a value the server changed, which no lookup found again.
 *
 * Every text of up to five pieces from one-, two-, three- and four-byte
 * characters and their broken halves, cut at every width from one to four.
 */
final class StoredTextCutsTest extends TestCase
{
    private const PIECES = ['a', "\xC3\xA9", "\xE2\x82\xAC", "\xF0\x9F\x98\x80", "\xC3", "\xE2\x82", "\xF0\x9F", "\xA9", "\xFF"];

    public function testEveryCutIsAPrefixThatFitsAndIsItsOwnCut(): void
    {
        $checked = Property::exhaust(
            'chars() and bytes() answer a prefix within the width, idempotently, that splits no character',
            (static function (): iterable {
                foreach (self::texts(5) as $text) {
                    for ($max = 1; $max <= 4; $max++) {
                        yield [$text, $max];
                    }
                }
            })(),
            static function (array $case): void {
                [$text, $max] = $case;
                $valid = mb_check_encoding($text, 'UTF-8');

                $chars = StoredText::chars($text, $max);
                self::assertSame($chars, substr($text, 0, strlen($chars)));
                self::assertSame($chars, StoredText::chars($chars, $max));
                $bytes = StoredText::bytes($text, $max);
                self::assertSame($bytes, substr($text, 0, strlen($bytes)));
                self::assertLessThanOrEqual($max, strlen($bytes));
                self::assertSame($bytes, StoredText::bytes($bytes, $max));

                if ($valid) {
                    self::assertTrue(mb_check_encoding($chars, 'UTF-8'));
                    self::assertSame(mb_substr($text, 0, $max, 'UTF-8'), $chars, 'the first characters, as the server counts them');
                    self::assertTrue(mb_check_encoding($bytes, 'UTF-8'));
                    self::assertSame(mb_strcut($text, 0, $max, 'UTF-8'), $bytes, 'the most whole characters the width holds');
                }
            }
        );

        self::assertSame((1 + 9 + 81 + 729 + 6561 + 59049) * 4, $checked);
    }

    /** A site URL and its host as stored are UTF-8, and storing them again changes nothing. */
    public function testAStoredUrlIsUtf8AndStoredAgainIsItself(): void
    {
        $checked = Property::exhaust(
            'storedSiteUrl() and storedDomainHost() answer UTF-8 that is its own stored form',
            (static function (): iterable {
                foreach (self::texts(3) as $text) {
                    yield 'http://ref.test/' . $text;
                    yield 'http://r' . $text . '.test/p';
                    yield $text;
                }
            })(),
            static function (string $url): void {
                $stored = MysqlLocationRepository::storedSiteUrl($url);
                self::assertTrue(mb_check_encoding($stored, 'UTF-8'), bin2hex($url));
                self::assertSame($stored, MysqlLocationRepository::storedSiteUrl($stored));
                if (mb_check_encoding($url, 'UTF-8')) {
                    self::assertSame($url, $stored);
                }
                $host = MysqlLocationRepository::storedDomainHost($url);
                self::assertTrue(mb_check_encoding($host, 'UTF-8'), bin2hex($url));
                // The domain a URL is filed under is the one its stored form is.
                self::assertSame($host, MysqlLocationRepository::storedDomainHost($stored));
            }
        );

        self::assertSame((1 + 9 + 81 + 729) * 3, $checked);
    }

    /** @return iterable<string> */
    private static function texts(int $pieces): iterable
    {
        $level = [''];
        yield '';
        for ($n = 1; $n <= $pieces; $n++) {
            $next = [];
            foreach ($level as $prefix) {
                foreach (self::PIECES as $piece) {
                    $next[] = $prefix . $piece;
                    yield $prefix . $piece;
                }
            }
            $level = $next;
        }
    }
}
