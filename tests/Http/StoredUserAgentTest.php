<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Prosper202\Http\StoredUserAgent;

final class StoredUserAgentTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function agents(): iterable
    {
        yield 'Chrome on Windows' => [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.6478.127 Safari/537.36',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537 Chrome/126 Safari/537',
        ];
        yield 'a phone model' => [
            'Mozilla/5.0 (Linux; Android 14; SM-S921B Build/UP1A.231005.007) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.6478.71 Mobile Safari/537.36',
            'Mozilla/5.0 (Linux; Android 14; K) AppleWebKit/537 Chrome/126 Mobile Safari/537',
        ];
        yield 'an app browser names the device after the brackets' => [
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/21F90 [FBAN/FBIOS;FBAV/468.1.0.33.107;FBDV/iPhone14,5;FBOP/80]',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 17 like Mac OS X) AppleWebKit/605 Mobile',
        ];
        yield 'Firefox' => [
            'Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:127.0) Gecko/20100101 Firefox/127.0',
            'Mozilla/5.0 (X11; Linux x86_64) Gecko Firefox/127',
        ];
        yield 'a crawler' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Mozilla/5.0 (compatible; Googlebot/2)'];
        yield 'a script' => ['python-requests/2.31.0 user=jane@example.com', 'python-requests/2'];
        yield 'a name on its own' => ['jane@example.com', ''];
        yield 'nothing' => ['', ''];
        yield 'text in the browser\'s place' => ["Mozilla/5.0 (jane@example.com) id=42 \x00<b>", 'Mozilla/5.0'];
    }

    /** @dataProvider agents */
    public function testOnlyTheFamiliesAndMajorVersionsAreKept(string $sent, string $kept): void
    {
        self::assertSame($kept, StoredUserAgent::reduce($sent));
        self::assertSame($kept, StoredUserAgent::reduce($kept), 'reducing twice changes nothing');
        self::assertSame($sent, StoredUserAgent::fromServer(['HTTP_USER_AGENT' => $sent], false), 'as sent where nothing is held back');
        self::assertSame($kept, StoredUserAgent::fromServer(['HTTP_USER_AGENT' => $sent], true));
    }

    public function testAHugeOneIsBounded(): void
    {
        self::assertLessThan(300, strlen(StoredUserAgent::reduce('Mozilla/5.0 ' . str_repeat('Chrome/1 Edg/2 (', 90000))));
    }

    /** A user agent handed on to be read, and not stored. */
    private const READ_ONLY = [
        'rtr.php' => 'redirect_process() is given it for ClickAgent::forRequest(), which stores the AI agent it names',
    ];

    /** Every conversion endpoint stores the visitor's user agent through the one helper. */
    public function testEveryEndpointStoresItThroughTheHelper(): void
    {
        $root = dirname(__DIR__, 2);
        $stored = [];
        foreach ([...glob("$root/tracking202/static/*.php") ?: [], ...glob("$root/tracking202/redirect/*.php") ?: []] as $file) {
            $tokens = array_values(array_filter(
                \PhpToken::tokenize((string) file_get_contents($file)),
                static fn (\PhpToken $t): bool => !$t->isIgnorable()
            ));
            foreach ($tokens as $i => $token) {
                if ($token->is(T_CONSTANT_ENCAPSED_STRING) && trim($token->text, '\'"') === 'user_agent' && $tokens[$i + 1]->text === '=>') {
                    $stored[basename($file)][] = implode('', array_map(static fn (\PhpToken $t): string => $t->text, array_slice($tokens, $i + 2, 4)));
                }
            }
        }
        ksort($stored);
        self::assertSame(array_keys(self::READ_ONLY), array_values(array_intersect(array_keys(self::READ_ONLY), array_keys($stored))));
        self::assertCount(1, $stored['rtr.php']);
        self::assertSame(
            array_fill_keys(['gpb.php', 'gpx.php', 'pb.php', 'px.php', 'upx.php'], ['p202StoredUserAgent(),']),
            array_diff_key($stored, self::READ_ONLY)
        );
    }
}
