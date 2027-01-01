<?php

declare(strict_types=1);

namespace Tests\StaticEndpoint;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\RevenueUploadImporter;
use Tests\Support\FakeMysqliConnection;

/**
 * The request-side helpers the conversion ledger added to the static
 * endpoints: which click a pixel names, whether a postback is a reversal,
 * and the one traffic-source sender.
 */
final class LedgerEndpointHelpersTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!class_exists('DataEngine', false)) {
            eval('class DataEngine {
                public function setDirtyHour($click_id) {}
                public function getSummary($s,$e,$p,$u=1,$up=false,$n=false) { return ""; }
            }');
        }
        if (!function_exists('replaceTokens')) {
            // The real one lives in connect2.php, which needs a database. The
            // sender is tested for what it does with the URLs; token
            // expansion is replaceTokens()'s own business.
            eval('function replaceTokens($url, $tokens = [], $fillblanks = 0) {
                foreach ($tokens as $k => $v) { $url = str_ireplace("[[" . $k . "]]", rawurlencode((string) $v), (string) $url); }
                return $url;
            }');
        }
        require_once __DIR__ . '/../../202-config/static-endpoint-helpers.php';
    }

    // --- which click a pixel names -----------------------------------------

    /**
     * @dataProvider clickRequests
     * @param array<string, mixed> $get
     * @param array<string, mixed> $cookies
     * @param array{click_id: int|null, malformed: string|null} $expected
     */
    public function testClickIdFromRequest(array $get, array $cookies, int $cid, array $expected): void
    {
        $found = p202ClickIdFromRequest($get, $cookies, $cid);
        self::assertSame($expected, ['click_id' => $found['click_id'], 'malformed' => $found['malformed']]);
        if ($found['click_id'] === null) {
            self::assertNull($found['method'], 'no click, no method');
        }
    }

    /**
     * How the click was found, which the conversion keeps (MatchMethod):
     * the parameter, or a cookie, by where the click id came from.
     *
     * @dataProvider methodRequests
     * @param array<string, mixed> $get
     * @param array<string, mixed> $cookies
     */
    public function testTheClickIsFoundByItsParameterOrACookie(array $get, array $cookies, int $cid, MatchMethod $method): void
    {
        self::assertSame($method, p202ClickIdFromRequest($get, $cookies, $cid)['method']);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, int, MatchMethod}> */
    public static function methodRequests(): iterable
    {
        yield 'subid' => [['subid' => '42'], ['tracking202subid' => '9'], 0, MatchMethod::CLICK_ID];
        yield 'sid' => [['sid' => '7'], [], 0, MatchMethod::CLICK_ID];
        yield 'the campaign cookie' => [[], ['tracking202subid_a_5' => '8'], 5, MatchMethod::COOKIE];
        yield 'the general cookie' => [['subid' => ''], ['tracking202subid' => '9'], 0, MatchMethod::COOKIE];
        yield 'a cookie\'s -legacy twin' => [[], ['tracking202subid-legacy' => '9'], 5, MatchMethod::COOKIE];
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, int, array{click_id: int|null, malformed: string|null}}> */
    public static function clickRequests(): iterable
    {
        $none = ['click_id' => null, 'malformed' => null];
        yield 'subid wins' => [['subid' => '42', 'sid' => '7'], ['tracking202subid' => '9'], 0, ['click_id' => 42, 'malformed' => null]];
        yield 'sid when no subid' => [['sid' => '7'], [], 0, ['click_id' => 7, 'malformed' => null]];
        yield 'campaign cookie before the general one' => [[], ['tracking202subid_a_5' => '8', 'tracking202subid' => '9'], 5, ['click_id' => 8, 'malformed' => null]];
        yield 'campaign cookie ignored without a campaign' => [[], ['tracking202subid_a_0' => '8', 'tracking202subid' => '9'], 0, ['click_id' => 9, 'malformed' => null]];
        yield 'general cookie' => [[], ['tracking202subid' => '9'], 0, ['click_id' => 9, 'malformed' => null]];
        yield 'nothing names a click' => [[], [], 0, $none];
        yield 'an unfilled template value is absent' => [['subid' => ''], ['tracking202subid' => '9'], 0, ['click_id' => 9, 'malformed' => null]];
        // V4KD: the network's macro left in place names nothing, as an empty value; a cookie may still name it.
        $cookie = ['tracking202subid' => '9'];
        $malformed = static fn (string $name): array => ['click_id' => null, 'malformed' => $name];
        yield 'an unfilled [[subid]] is absent' => [['subid' => '[[subid]]'], $cookie, 0, ['click_id' => 9] + $none];
        yield 'an unfilled network macro is absent' => [['subid' => '{aff_sub}', 'sid' => '%25s2%25'], [], 0, $none];
        yield 'a blank subid is absent' => [['subid' => '  ', 'sid' => '7'], [], 0, ['click_id' => 7] + $none];
        yield 'a macro with text beside it is refused' => [['subid' => '{aff_sub}x'], $cookie, 0, $malformed('subid')];
        yield 'a cookie holding a macro is refused' => [
            [],
            ['tracking202subid' => '[[subid]]'],
            0,
            $malformed('tracking202subid'),
        ];
        yield 'a fractional subid is refused, not cast' => [['subid' => '123.9'], ['tracking202subid' => '9'], 0, ['click_id' => null, 'malformed' => 'subid']];
        yield 'a malformed cookie is refused, not skipped' => [[], ['tracking202subid' => 'abc'], 0, ['click_id' => null, 'malformed' => 'tracking202subid']];
        yield 'zero is not a click' => [['subid' => '0'], [], 0, ['click_id' => null, 'malformed' => 'subid']];
        yield 'an array is not a click' => [['subid' => ['1']], [], 0, ['click_id' => null, 'malformed' => 'subid']];
        // Plain HTTP: the Secure cookie never exists, its -legacy twin does (ClickCookie).
        yield 'the campaign cookie\'s -legacy twin' => [
            [],
            ['tracking202subid_a_5-legacy' => '8', 'tracking202subid-legacy' => '9'],
            5,
            ['click_id' => 8, 'malformed' => null],
        ];
        $click = static fn (int $id): array => ['click_id' => $id, 'malformed' => null];
        yield 'the general cookie\'s -legacy twin' => [[], ['tracking202subid-legacy' => '9'], 5, $click(9)];
        $both = ['tracking202subid' => '9', 'tracking202subid-legacy' => '7'];
        yield 'the cookie before its twin' => [[], $both, 0, $click(9)];
        yield 'a malformed twin is refused too' => [
            [],
            ['tracking202subid-legacy' => 'abc'],
            0,
            ['click_id' => null, 'malformed' => 'tracking202subid'],
        ];
    }

    // --- reversals ---------------------------------------------------------

    public function testReversalIsMarkedByStatusAndCarriesTheNetworksRef(): void
    {
        self::assertSame(['reversal' => true, 'reversal_ref' => 'R-9'], p202ExtractReversal(['status' => ' Reversed ', 'reversal_id' => 'R-9']));
        self::assertTrue(p202ExtractReversal(['status' => 'RFND'])['reversal'], 'JVZoo\'s {transaction_type} on a refund');
        self::assertFalse(p202ExtractReversal(['status' => 'SALE'])['reversal'], 'and on a sale');
        self::assertFalse(p202ExtractReversal(['status' => '{transaction_type}'])['reversal'], 'a placeholder nobody filled');
        self::assertSame(['reversal' => false, 'reversal_ref' => ''], p202ExtractReversal(['status' => 'approved']));
        self::assertSame(['reversal' => false, 'reversal_ref' => ''], p202ExtractReversal([]));
        self::assertSame(['reversal' => false, 'reversal_ref' => ''], p202ExtractReversal(['status' => ['reversed']]));
    }

    // --- the traffic-source sender -----------------------------------------

    public function testEveryPixelOfTheAccountFiresWithTheTransactionId(): void
    {
        $db = new FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('FROM 202_ppc_account_pixels WHERE ppc_account_id = ?', [
            ['pixel_code' => 'https://img.example/p?tx=[[transactionid]]', 'pixel_type_id' => 1],
            ['pixel_code' => 'https://s2s.example/a?tx=[[transactionid]] https://s2s.example/b?id=[[subid]]', 'pixel_type_id' => 4],
            ['pixel_code' => '<script>track("[[subid]]")</script>', 'pixel_type_id' => 5],
        ]);
        $fetched = [];
        $out = p202FireTrafficSourcePixels($db, 3, ['subid' => '77', 'transactionid' => 'A&B'], function (string $url) use (&$fetched): bool {
            $fetched[] = $url;
            return true;
        }, consent: \Prosper202\Conversion\AdPlatformConsent::given());

        self::assertSame(['https://s2s.example/a?tx=A%26B', 'https://s2s.example/b?id=77'], $fetched, 'every server-to-server URL, tokens filled');
        self::assertSame(2, $out['server_calls']);
        self::assertSame(0, $out['server_failures']);
        self::assertSame([1, 4, 5], $out['types']);
        self::assertStringContainsString("<img src='https://img.example/p?tx=A%26B'", $out['markup']);
        self::assertStringContainsString('track("77")', $out['markup'], 'raw code gets its tokens replaced');
        $stmt = $db->statementsContaining('202_ppc_account_pixels');
        self::assertSame([3], $stmt[0]->boundValues);
    }

    public function testAFailedServerCallIsCountedNotHidden(): void
    {
        $db = new FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('FROM 202_ppc_account_pixels', [['pixel_code' => 'https://s2s.example/a', 'pixel_type_id' => 4]]);
        $out = p202FireTrafficSourcePixels($db, 3, [], static fn (string $url): bool => false, consent: \Prosper202\Conversion\AdPlatformConsent::given());
        self::assertSame(1, $out['server_failures']);
    }

    public function testMarkupAttributesAreEscaped(): void
    {
        $db = new FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('FROM 202_ppc_account_pixels', [['pixel_code' => "https://x.example/'onerror='alert(1)", 'pixel_type_id' => 1]]);
        $out = p202FireTrafficSourcePixels($db, 3, [], static fn (string $url): bool => true, consent: \Prosper202\Conversion\AdPlatformConsent::given());
        self::assertStringNotContainsString("'onerror='", $out['markup']);
    }

    /** A visitor who refused consent, or an answer nobody gave, gets no pixel of any type (AdPlatformConsent). */
    public function testNoPixelFiresWithoutConsent(): void
    {
        foreach ([
            'refused' => \Prosper202\Conversion\AdPlatformConsent::refused('on the conversion\'s request'),
            'unread' => \Prosper202\Conversion\AdPlatformConsent::unread('test'),
            'not passed' => null,
        ] as $case => $consent) {
            $db = new FakeMysqliConnection();
            $db->whenQueryContainsReturnRows('FROM 202_ppc_account_pixels WHERE ppc_account_id = ?', [
                ['pixel_code' => 'https://img.example/p', 'pixel_type_id' => 1],
                ['pixel_code' => 'https://s2s.example/a', 'pixel_type_id' => 4],
                ['pixel_code' => '<script>t()</script>', 'pixel_type_id' => 5],
                ['pixel_code' => '123456789012345', 'pixel_type_id' => 6],
            ]);
            $fetched = [];
            $out = p202FireTrafficSourcePixels($db, 3, ['subid' => '77'], function (string $url) use (&$fetched): bool {
                $fetched[] = $url;
                return true;
            }, true, static fn (): bool => true, $consent);
            self::assertSame('', $out['markup'], "$case: no browser pixel, Meta Purchase included");
            self::assertSame([], $fetched, "$case: no server postback");
            self::assertSame(0, $out['server_calls'], $case);
            self::assertSame([1, 4, 5, 6], $out['types'], "$case: what the account has is still said");
            self::assertStringStartsWith('withheld: ', (string) $out['withheld'], $case);
        }
        $db = new FakeMysqliConnection();
        $db->whenQueryContainsReturnRows('FROM 202_ppc_account_pixels WHERE ppc_account_id = ?', [['pixel_code' => 'https://img.example/p', 'pixel_type_id' => 1]]);
        $given = p202FireTrafficSourcePixels($db, 3, [], null, false, null, \Prosper202\Conversion\AdPlatformConsent::given());
        self::assertStringContainsString('img.example', $given['markup'], 'the control: consent given, it fires');
        self::assertNull($given['withheld']);
    }

    public function testNoAccountFiresNothing(): void
    {
        $db = new FakeMysqliConnection();
        $out = p202FireTrafficSourcePixels($db, 0, []);
        self::assertSame(['markup' => '', 'types' => [], 'server_calls' => 0, 'server_failures' => 0, 'browser_skipped' => 0, 'server_skipped' => 0, 'withheld' => null], $out);
        self::assertSame([], $db->statements);
    }

    // --- revenue upload amounts ---------------------------------------------

    /** @dataProvider uploadAmounts */
    public function testUploadAmounts(string $cell, ?string $amount, string $currency = 'USD', ?string $reason = null): void
    {
        self::assertSame(
            [$amount, $amount === null ? $reason ?? 'the commission is not a number' : null],
            RevenueUploadImporter::parseAmount($cell, $currency)
        );
    }

    /** @return iterable<string, array{0: string, 1: string|null, 2?: string, 3?: string}> */
    public static function uploadAmounts(): iterable
    {
        yield 'plain' => ['12.5', '12.50000'];
        yield 'dollar sign' => ['$12.50', '12.50000'];
        yield 'thousands separator' => ['$1,234.56', '1234.56000'];
        yield 'thousands separators, no decimals' => ['999,999', '999999.00000'];
        // Past what a conversion row's decimal(11,5) holds: refused with the
        // line, never stored clamped to 999999.99999 (Y5N2).
        yield 'more than a conversion holds' => ['1,000,000', null];
        yield 'negative with a thousands separator' => ['-1,234.50', '-1234.50000'];
        yield 'spaces' => [' 3 ', '3.00000'];
        // A comma is a thousands separator only between groups of three
        // digits. Deleting it wherever it stood read a decimal comma as
        // a separator: "12,50" was 1250 and "1.234,56" 1.23456.
        yield 'decimal comma' => ['12,50', null];
        yield 'decimal comma, one digit' => ['12,5', null];
        yield 'decimal comma after a thousands point' => ['1.234,56', null];
        yield 'comma before two digits' => ['1,23', null];
        yield 'comma before four digits' => ['1,2345', null];
        yield 'group of four before a comma' => ['1234,567', null];
        yield 'comma after the decimal point' => ['1.234,567', null];
        yield 'leading comma' => [',123', null];
        yield 'trailing comma' => ['123,', null];
        yield 'two commas together' => ['1,,234', null];
        // No thousands group starts with 0: "0,125" is a decimal comma.
        yield 'decimal comma of three digits after 0' => ['0,125', null];
        yield 'leading zero before a comma' => ['01,234', null];
        yield 'negative (a charge-back line)' => ['-4.00', '-4.00000'];
        yield 'empty' => ['', null];
        yield 'text' => ['pending', null];
        yield 'two points' => ['1.2.3', null];
        yield 'exponent' => ['1e3', null];
        yield 'negative, before the sign' => ['-$5.00', '-5.00000'];
        yield 'negative, after the sign' => ['$-5.00', '-5.00000'];
        yield 'negative twice' => ['-$-5.00', null];
        // The account's currency is written with its own signs; another
        // currency's is not the account's money, whatever the number.
        yield 'the code after the number' => ['12.50 USD', '12.50000'];
        yield 'euros on a euro account' => ["\u{20AC}1,234.56", '1234.56000', 'EUR'];
        yield 'euros after the number' => ["12.50\u{00A0}\u{20AC}", '12.50000', 'EUR'];
        yield 'plain on a euro account' => ['12.50', '12.50000', 'EUR'];
        $notEuros = "the commission has characters beside the number that are not read as your account's currency (EUR)";
        yield 'dollars on a euro account' => ['$12.50', null, 'EUR', $notEuros];
        yield 'dollars with a thousands separator on a euro account' => ['$1,234.56', null, 'EUR', $notEuros];
        yield 'pounds on a dollar account' => ["\u{00A3}12.50", null, 'USD', "the commission has characters beside the number that are not read as your account's currency (USD)"];
        foreach (['in brackets' => '($12.50)', 'a share' => '5%', 'rupees' => 'Rs.12'] as $name => $cell) {
            yield $name . ' on a dollar account' => [$cell, null, 'USD', "the commission has characters beside the number that are not read as your account's currency (USD)"];
        }
        yield 'dollars on an Australian account' => ['A$12.50', '12.50000', 'AUD'];
    }
}
