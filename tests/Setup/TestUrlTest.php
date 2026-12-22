<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Setup\TrackingCheck\TestUrl;

/** What a pasted postback or pixel URL would do, read without requesting it. */
final class TestUrlTest extends TestCase
{
    private const ROOT = 'https://t.example.com/tracking202/static/';

    private static function url(string $rest): TestUrl
    {
        $url = TestUrl::parse(self::ROOT . $rest);
        self::assertInstanceOf(TestUrl::class, $url, is_string($url) ? $url : '');

        return $url;
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: ?string}> */
    public static function filled(): array
    {
        return [
            'braces' => ['gpb.php?amount={payout}&subid={aff_sub}&txid={tx}', 'gpb', ['subid' => '77', 'amount' => '1.00', 'txid' => 'T1'], null],
            'hashes do not end the query' => ['gpb.php?amount=#pay#&subid=#s2#&p202_token=abc', 'gpb', ['subid' => '77', 'amount' => '1.00', 'p202_token' => 'abc'], null],
            'percent signs' => ['gpb.php?subid=%subid1%', 'gpb', ['subid' => '77'], null],
            'encoded macros' => ['gpb.php?subid=%7Baff_sub%7D&amount=%7Bpayout%7D', 'gpb', ['subid' => '77', 'amount' => '1.00'], null],
            'subid empty, sid filled' => ['gpb.php?subid=&sid=[=SID=]', 'gpb', ['sid' => '77'], null],
            'an order number by another name, fixed' => ['gpb.php?subid={s}&oid=55', 'gpb', ['subid' => '77', 'oid' => '55'], null],
            'the first name wins' => ['gpb.php?subid={s}&oid={o}&txid={t}', 'gpb', ['subid' => '77', 'txid' => 'T1'], null],
            'a pixel with no SubID reads the cookie' => ['upx.php?amount=2&cid=&subid=', 'upx', ['amount' => '2'], 'tracking202subid=77'],
        ];
    }

    /**
     * @dataProvider filled
     * @param array<string, string> $query
     */
    public function testItIsFilledAsTheNetworkWould(string $rest, string $endpoint, array $query, ?string $cookie): void
    {
        $url = self::url($rest);
        $request = $url->request(77, 'T1');
        self::assertSame($endpoint, $url->endpoint);
        self::assertSame($query, $request['query']);
        self::assertSame($cookie, $request['cookie']);
        self::assertNull($url->problem());
    }

    public function testAnSubidNoNetworkCanFillIsAProblem(): void
    {
        foreach (['gpb.php?amount=1' => 'gives no SubID', 'gpb.php?subid=&sid=' => 'gives no SubID', 'gpb.php?subid=123' => 'fixed number',
            'gpb.php?subid=[[subid]]' => "Prosper202's own token", 'gpx.php?subid=9' => 'fixed number'] as $rest => $says) {
            self::assertStringContainsString($says, (string) self::url($rest)->problem(), $rest);
        }
    }

    public function testNotesNameWhatIsNotTestedAndAnotherHost(): void
    {
        $url = self::url('gpb.php?subid={s}&amount={p}&txid={t}&event=lead&email={email}&empty=');
        self::assertSame(['event', 'email'], $url->notSent());
        self::assertSame(['Not tested: event, email.'], $url->notes('t.example.com'));
        self::assertSame(['Not tested: event, email.'], $url->notes('T.example.com:443'));
        self::assertStringContainsString('is on t.example.com, and your tracking domain is other.example', $url->notes('other.example')[0]);
    }

    public function testATagGivesItsSrcAndAScriptDoesNot(): void
    {
        $url = TestUrl::parse('<iframe height="1" src="' . self::ROOT . 'upx.php?amount=1&amp;subid={s}" seamless></iframe>');
        self::assertInstanceOf(TestUrl::class, $url);
        self::assertSame(['subid' => '77', 'amount' => '1'], $url->request(77, 'T')['query']);
        self::assertStringContainsString('script tag', (string) TestUrl::parse('<script>var vars202={amount:""}</script>'));
    }

    public function testAnythingElseIsRefused(): void
    {
        foreach (['', 'gpb.php?subid=1', 'ftp://t.example.com/tracking202/static/gpb.php', 'https://user:pass@t.example.com/tracking202/static/gpb.php',
            self::ROOT . 'gpb.php/../shopify.php', self::ROOT . 'pb.php?subid={s}', self::ROOT . 'gpb.php?p202_sig=x',
            self::ROOT . 'gpb.php?subid=' . str_repeat('a', TestUrl::MAX_LENGTH)] as $text) {
            self::assertIsString(TestUrl::parse($text), $text);
        }
    }

    /** The order numbers it fills are the ones the endpoints read, in their order. */
    public function testItReadsTheEndpointsOwnNames(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/static-endpoint-helpers.php';
        self::assertSame(P202_ORDER_NUMBER_NAMES, TestUrl::TRANSACTION_NAMES);
    }
}
