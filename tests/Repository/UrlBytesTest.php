<?php

declare(strict_types=1);

namespace Tests\Repository;

use PHPUnit\Framework\TestCase;
use Prosper202\Repository\UrlBytes;

final class UrlBytesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function urls(): iterable
    {
        yield 'plain' => ['https://a.example/?q=1', 'https://a.example/?q=1'];
        yield 'empty' => ['', ''];
        yield 'UTF-8, escapes and all' => ['/é/😀?x=%E9', '/é/😀?x=%E9'];
        yield 'Latin-1' => ["/caf\xE9?q=1", '/caf%E9?q=1'];
        yield 'a character cut short' => ["/a\xE2\x82", '/a%E2%82'];
        yield 'an overlong slash' => ["/\xC0\xAFx", '/%C0%AFx'];
        yield 'a surrogate' => ["/\xED\xA0\x80", '/%ED%A0%80'];
        yield 'past the last character' => ["/\xF4\x90\x80\x80", '/%F4%90%80%80'];
        yield 'beside a whole one' => ["\xFFé\xFF", '%FFé%FF'];
    }

    /** @dataProvider urls */
    public function testAByteThatIsNoUtf8IsWrittenOut(string $url, string $written): void
    {
        self::assertSame($written, UrlBytes::written($url));
        self::assertSame($written, UrlBytes::written($written), 'and written once');
    }

    public function testALongUrlIsWrittenWhole(): void
    {
        self::assertSame(400003, strlen(UrlBytes::written(str_repeat('a', 400000) . "\xFF")));
        self::assertSame(600000, strlen(UrlBytes::written(str_repeat("\xFF", 200000))));
    }
}
