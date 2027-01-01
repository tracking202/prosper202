<?php

declare(strict_types=1);

namespace Tests\Lpo;

use PHPUnit\Framework\TestCase;
use Prosper202\Lpo\SiteSnippet;

/** The loader tag is built from the pairing webhook's address, and from nothing else. */
final class SiteSnippetTest extends TestCase
{
    private const KEY = 'p202_abcdefghABCDEFGH12345678abcdefgh';

    public function testTheTagLoadsTheWorkersLoaderWithTheSiteKey(): void
    {
        self::assertSame(
            '<script async src="https://edge.example.workers.dev/b.js" data-site="' . self::KEY . '"></script>',
            SiteSnippet::fromHookUrl('https://edge.example.workers.dev/v1/hooks/p202?site=' . self::KEY, self::KEY)
        );
        self::assertSame(
            '<script async src="https://edge.example:8443/b.js" data-site="' . self::KEY . '"></script>',
            SiteSnippet::fromHookUrl('https://edge.example:8443/v1/hooks/p202?site=' . self::KEY, self::KEY)
        );
        self::assertSame(
            '<script async src="https://edge.example/lpo/b.js" data-site="' . self::KEY . '"></script>',
            SiteSnippet::fromHookUrl('https://edge.example/lpo/v1/hooks/p202?site=' . self::KEY, self::KEY),
            'a worker under a path, as the optimizer joins its base'
        );
    }

    public function testAKeyIsEscapedNotTrusted(): void
    {
        $key = 'pk_live_"><b>';
        self::assertSame(
            '<script async src="https://edge.example/b.js" data-site="pk_live_&quot;&gt;&lt;b&gt;"></script>',
            SiteSnippet::fromHookUrl('https://edge.example/v1/hooks/p202?site=' . $key, $key)
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function notThePairingWebhook(): iterable
    {
        $hook = '/v1/hooks/p202?site=' . self::KEY;
        yield 'another key' => ['https://edge.example/v1/hooks/p202?site=p202_other', self::KEY];
        yield 'a key that only ends the same' => ['https://edge.example/v1/hooks/p202?site=x' . self::KEY, self::KEY];
        yield 'no key' => ['https://edge.example/v1/hooks/p202?site=', ''];
        yield 'another path' => ['https://edge.example/hook', self::KEY];
        yield 'http' => ['http://edge.example' . $hook, self::KEY];
        yield 'credentials' => ['https://user:pw@edge.example' . $hook, self::KEY];
        yield 'a query before it' => ['https://edge.example?x=1' . $hook, self::KEY];
        yield 'a fragment before it' => ['https://edge.example/#x' . $hook, self::KEY];
        yield 'a quote in the path' => ['https://edge.example/a"b' . $hook, self::KEY];
        yield 'no host' => ['https://' . $hook, self::KEY];
        yield 'not a URL' => ['javascript:alert(1)' . $hook, self::KEY];
        yield 'a quote in the host' => ['https://edge.example"' . $hook, self::KEY];
    }

    /** @dataProvider notThePairingWebhook */
    public function testAnAddressThatIsNotThePairingWebhookBuildsNoTag(string $hookUrl, string $key): void
    {
        self::assertNull(SiteSnippet::fromHookUrl($hookUrl, $key));
    }
}
