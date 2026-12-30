<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\SentAmount;
use Prosper202\Setup\TrackingCheck\TestUrl;

/** What a pasted postback or pixel URL would do, read without requesting it. */
final class TestUrlTest extends TestCase
{
    private const ROOT = 'https://t.example.com/tracking202/static/';

    private static function url(string $rest, string $base = ''): TestUrl
    {
        $url = TestUrl::parse(self::ROOT . $rest, ['aff_sub3'], $base);
        self::assertInstanceOf(TestUrl::class, $url, is_string($url) ? $url : '');

        return $url;
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, string>, 3: ?string}> */
    public static function filled(): array
    {
        return [
            'braces' => ['gpb.php?amount={payout}&subid={aff_sub}&txid={tx}', 'gpb', ['subid' => '77', 'amount' => '1.00', 'txid' => 'T1'], null],
            'hashes do not end the query' => ['gpb.php?amount=#pay#&subid=#s2#&p202_token=abc', 'gpb', ['subid' => '77', 'amount' => '1.00', 'p202_token' => 'abc'], null],
            'a saved postback is named before its token' => ['gpb.php?subid={s}&p202_postback=0123456789abcdef01234567&p202_token=abc', 'gpb',
                ['subid' => '77', 'p202_postback' => '0123456789abcdef01234567', 'p202_token' => 'abc'], null],
            'percent signs' => ['gpb.php?subid=%subid1%', 'gpb', ['subid' => '77'], null],
            'encoded macros' => ['gpb.php?subid=%7Baff_sub%7D&amount=%7Bpayout%7D', 'gpb', ['subid' => '77', 'amount' => '1.00'], null],
            'subid empty, sid filled' => ['gpb.php?subid=&sid=[=SID=]', 'gpb', ['sid' => '77'], null],
            'an order number by another name, fixed' => ['gpb.php?subid={s}&oid=55', 'gpb', ['subid' => '77', 'oid' => '55'], null],
            'the first name wins' => ['gpb.php?subid={s}&oid={o}&txid={t}', 'gpb', ['subid' => '77', 'txid' => 'T1'], null],
            'text around the amount\'s macro stays' => ['gpb.php?subid={s}&amount=USD{payout}', 'gpb', ['subid' => '77', 'amount' => 'USD1.00'], null],
            'triple braces are one macro' => ['gpb.php?subid={{{s}}}&amount={1}', 'gpb', ['subid' => '77', 'amount' => '1.00'], null],
            'a postback reads sid when subid is no click id' => ['gpb.php?subid=c{s}&sid={s}', 'gpb', ['sid' => '77'], null],
            'no SubID, an ad click id' => ['gpb.php?subid=&amount=2&gclid={g}', 'gpb', ['amount' => '2', 'gclid' => 'T1'], null],
            'our own token arrives unfilled, as no SubID' => ['gpb.php?subid=[[subid]]&msclkid=%m%', 'gpb', ['msclkid' => 'T1'], null],
            'a parameter the account lists' => ['gpb.php?subid=&aff_sub3={x}', 'gpb', ['gclid' => 'T1'], null],
            'a SubID goes before an ad click id' => ['gpb.php?subid={s}&gclid={g}', 'gpb', ['subid' => '77'], null],
            'a pixel reads its cookie before an ad click id' => ['gpx.php?subid=[[subid]]&gclid={g}', 'gpx', [], 'tracking202subid=77'],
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
        self::assertSame($cookie, $request['sent_cookie']);
        self::assertNull($url->problem());
    }

    public function testAnSubidNoNetworkCanFillIsAProblem(): void
    {
        foreach (['gpb.php?amount=1' => 'gives no SubID', 'gpb.php?subid=&sid=' => 'gives no SubID', 'gpb.php?subid=123' => 'fixed number',
            'gpb.php?subid=[[subid]]' => "Prosper202's own token", 'gpx.php?subid=9' => 'fixed number',
            'gpb.php?subid=c{s}' => 'would arrive as c123', 'gpx.php?subid=c{s}&sid={s}' => 'would arrive as c123', 'gpb.php?subid=25abc' => 'names no click',
            // Asked for no click by the endpoint either: a number, our own token, a name nobody lists, a SubID that is there.
            'gpb.php?gclid=123' => 'gives no SubID', 'gpb.php?gclid=[[gclid]]' => 'gives no SubID', 'gpb.php?aff_sub4={x}' => 'gives no SubID',
            'gpb.php?subid=c{s}&gclid={g}' => 'would arrive as c123'] as $rest => $says) {
            self::assertStringContainsString($says, (string) self::url($rest)->problem(), $rest);
        }
    }

    public function testNotesNameWhatIsNotTestedAndAnotherHost(): void
    {
        $url = self::url('gpb.php?subid={s}&amount={p}&txid={t}&event=lead&email={email}&empty=');
        self::assertSame(['event', 'email'], $url->notSent());
        foreach (['', 'https://t.example.com/', 'http://T.example.com:443/', 'https://t.example.com//'] as $base) {
            $same = self::url('gpb.php?subid={s}&amount={p}&txid={t}&event=lead&email={email}&empty=', $base);
            self::assertSame([null, ['Not tested: event, email.']], [$same->problem(), $same->notes()], $base);
        }
        foreach (['https://other.example/' => 'goes to other.example.', 'https://t.example.com:8443/' => 'goes to t.example.com:8443.',
            'https://other.example/p202/' => 'goes to other.example/p202.'] as $base => $says) {
            $other = self::url('gpb.php?subid={s}', $base);
            self::assertNull($other->problem(), $base);
            self::assertStringContainsString('This URL goes to t.example.com, and the one in Setup › Postback / Pixel ' . $says, $other->notes()[0]);
        }
    }

    public function testAnotherPathOnThisInstallsHostIsAProblem(): void
    {
        $base = 'https://t.example.com/p202/';
        self::assertStringContainsString('at /p202/tracking202/static/gpb.php', (string) self::url('gpb.php?subid={s}', $base)->problem());
        foreach (['/p202/tracking202/static/' => true, '//p202//tracking202/static/' => true, '/old/tracking202/static/' => false, '/P202/tracking202/static/' => false] as $path => $right) {
            $url = TestUrl::parse('https://t.example.com' . $path . 'gpb.php?subid={s}', [], $base);
            self::assertInstanceOf(TestUrl::class, $url);
            self::assertSame($right, $url->problem() === null, $path);
        }
    }

    public function testOurOwnTokensAreNotTakenForTheNetworksMacros(): void
    {
        $url = self::url('gpb.php?subid={s}&amount=[[payout]]&txid=[[transactionid]]');
        self::assertSame(['subid' => '77', 'amount' => '[[payout]]', 'txid' => '[[transactionid]]'], $url->request(77, 'T1')['query']);
        self::assertStringStartsWith("The conversion was recorded, but not its amount: amount=[[payout]] is Prosper202's own token", (string) $url->amountProblem());
        self::assertStringContainsString("txid=[[transactionid]] is Prosper202's own token", implode(' ', $url->notes()));
    }

    public function testAUrlThatTakesASaleBackIsNotAConversionsUrl(): void
    {
        self::assertStringContainsString('takes a sale back', (string) self::url('gpb.php?subid={s}&txid={t}&status=Reversed')->problem());
        self::assertNull(self::url('gpb.php?subid={s}&status={status}')->problem());
        self::assertNull(self::url('gpx.php?subid={s}&status=reversed')->problem(), 'a pixel reads no status');
    }

    /** The endpoints refuse a saved postback named badly in every mode, so no network could report through it. */
    public function testASavedPostbackNamedBadlyIsAProblem(): void
    {
        foreach (['p202_postback=' => 'is not a saved postback', 'p202_postback={id}' => 'is not a saved postback',
            'p202_postback=0123456789abcdef01234567&p202_postback=0123456789abcdef01234567' => 'is sent 2 times',
            'p202.postback=0123456789abcdef01234567' => 'written exactly so'] as $rest => $says) {
            self::assertStringContainsString($says, (string) self::url('gpb.php?subid={s}&' . $rest)->problem(), $rest);
        }
        self::assertSame([], self::url('gpb.php?subid={s}&P202_POSTBACK=0123456789abcdef01234567')->notSent());
    }

    /** The endpoints refuse an amount that is not a number, so the URL is not one that works. */
    public function testAnAmountTheEndpointsRefuseIsSentAsItArrivesAndNamed(): void
    {
        $refused = ['$25' => '$25', '1,50' => '1,50', '25USD' => '25USD', '25 USD' => '25 USD', '€25' => '€25',
            '${{payout}}' => '$1.00', '{payout}USD' => '1.00USD', '{payout}{currency}' => '1.001.00', '1e3' => '1e3'];
        foreach ($refused as $pasted => $sent) {
            $url = self::url('gpb.php?subid={s}&txid={t}&amount=' . urlencode($pasted));
            self::assertSame($sent, $url->request(77, 'T1')['amount'], $pasted);
            self::assertStringStartsWith('The conversion was refused: amount=' . $pasted, (string) $url->amountProblem());
            self::assertNotNull(SentAmount::of($sent)->refusal, 'the endpoints\' own reading of ' . $sent);
            self::assertStringNotContainsString('will be worth', implode(' ', $url->notes()), $pasted);
        }
        foreach (['', '0', '12.50', '.5', '-5', '{payout}', '#pay#', 'xxC1xx', '{payout:2}', '$payout'] as $pasted) {
            self::assertNull(self::url('gpb.php?subid={s}&amount=' . urlencode($pasted))->amountProblem(), $pasted);
        }
    }

    public function testAValueTakenForAMacroIsSaidToBeAGuess(): void
    {
        $guesses = ['amount=xxC1xx' => 'took amount=xxC1xx for', 'amount=1&sid=clickid' => 'took sid=clickid for',
            'amount=${payout}' => 'took amount=${payout} for', 'amount=pay&txid=order' => 'took amount=pay and txid=order for'];
        foreach ($guesses as $rest => $says) {
            $subid = str_contains($rest, 'sid=') ? '' : '{s}';
            self::assertStringContainsString($says, implode(' ', self::url('gpb.php?subid=' . $subid . '&' . $rest)->notes()), $rest);
        }
        foreach (['amount={p}&txid=%t%', 'amount=$25&txid=5', 'amount=[p]'] as $rest) {
            self::assertStringNotContainsString('The test took', implode(' ', self::url('gpb.php?subid={s}&' . $rest)->notes()), $rest);
        }
    }

    public function testNotesSayWhatNamesTheClickWhenNoSubidDoes(): void
    {
        $notes = static fn (string $rest): string => implode(' ', self::url($rest)->notes());
        self::assertStringContainsString('matched by the ad click id in gclid', $notes('gpb.php?gclid={g}'));
        self::assertStringNotContainsString('settings list', $notes('gpb.php?gclid={g}'));
        self::assertStringContainsString('aff_sub3 is one of the parameters your settings list', $notes('gpb.php?aff_sub3={x}'));
        self::assertStringNotContainsString('cookie', $notes('gpb.php?gclid={g}') . $notes('gpb.php?amount=1'));
        self::assertStringContainsString('the ad click id in gclid has to name the click', $notes('gpx.php?gclid={g}'));
        self::assertStringContainsString("Prosper202's own token", $notes('gpx.php?subid=[[subid]]'));
        self::assertSame(['gclid' => 'T1'], self::url('gpb.php?aff_sub3={x}')->clickQuery('T1'));
        self::assertSame([], self::url('gpb.php?subid={s}&gclid={g}')->clickQuery('T1'));
        self::assertSame([], self::url('gpx.php?gclid={g}')->clickQuery('T1'));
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
            self::ROOT . 'gpb.php?amount=1&amp;subid={s}', self::ROOT . 'gpb.php?subid={s}&%FF=1', self::ROOT . 'gpb.php?subid=[[%FF]]',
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
