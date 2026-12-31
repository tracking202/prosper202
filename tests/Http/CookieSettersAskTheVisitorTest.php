<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Tests\Support\CallArgs;
use Tests\Support\SourceScan;

/**
 * A visitor who opted out, refused or sends Global Privacy Control is set no
 * tracking cookie: every function that sets one asks
 * p202MayRecogniseVisitor() in its first statement and does the rest inside
 * it, or is listed with why. p202CookiesAllowed() is the switches' half of
 * that answer and knows nothing of the visitor's own, so it is asked only
 * where ASKS_THE_SWITCHES says why. A function that only removes cookies
 * (REMOVES) asks nothing; a setter may call one first, for a visitor who
 * refused (REFUSED_FIRST). Two session cookies are set after a refusal as
 * well (OF_THE_PAGES_CLICK).
 *
 * It reads that the question comes first, not what is asked of its answer.
 */
final class CookieSettersAskTheVisitorTest extends TestCase
{
    /** file => how many setcookie() calls, and why none of them asks. */
    private const OTHER = [
        '202-config/Identity/RequestSignals.php' => [4, 'the opt-out cookie itself, and the visitor id, which ClickIdentity sends for a visitor it recognised'],
        '202-config/functions-auth.php' => [2, 'the operator\'s own sign-in'],
        '202-config/Privacy/VisitorPrivacy.php' => [2, 'removes cookies'],
    ];

    private const ASKS_THE_SWITCHES = [
        '202-config/connect2.php' => [5, 'the two setters of OF_THE_PAGES_CLICK, p202MayRecogniseVisitor() itself, p202ClickIdentity(), which asks whether the visitor is asked first, and p202MayGuessClickByAddress(), which reads the refusal itself'],
        'tracking202/redirect/lp.php' => [1, 'whether the visitor is asked first'],
        'tracking202/redirect/lpc.php' => [1, 'whether the visitor is asked first'],
    ];

    /** They name the page's own click to its links, so a refused visitor's sale is withheld with it (RefusedVisitClick). */
    private const OF_THE_PAGES_CLICK = ['setPCIdCookie', 'setOutboundCookie'];

    private const QUESTION = 'if (p202MayRecogniseVisitor($_GET, true)) {';

    /** Functions of connect2.php whose every setcookie() sends the empty value, which removes. */
    private const REMOVES = ['p202ForgetClickCookies'];

    private const REFUSED_FIRST = 'if (p202VisitorRefused($click_id, $_GET)) {' . "\n"
        . '        p202ForgetClickCookies($campaign_id);' . "\n" . '    } else';

    /** @return array<string, string> each function of the source that calls setcookie() or setrawcookie(), and its body */
    private static function setters(string $source): array
    {
        $setters = [];
        preg_match_all('/^function (\w+)\([^{]*\n?\{\n(.*?)^\}/ms', $source, $functions, PREG_SET_ORDER);
        foreach ($functions as [, $name, $body]) {
            if (CallArgs::calls("<?php\n" . $body, ['setcookie', 'setrawcookie']) !== []) {
                $setters[$name] = $body;
            }
        }

        return $setters;
    }

    public function testEveryTrackingCookieIsSetOnlyForAVisitorWhoMayBeRecognised(): void
    {
        $seen = $asked = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            $count = count(CallArgs::calls($source, ['setcookie', 'setrawcookie']));
            if ($count > 0 && $path !== '202-config/connect2.php') {
                $seen[$path] = $count;
            }
            $count = count(CallArgs::calls($source, ['p202CookiesAllowed']));
            if ($count > 0) {
                $asked[$path] = $count;
            }
        }
        self::assertEqualsCanonicalizing(array_map(static fn (array $row): int => $row[0], self::OTHER), $seen);
        self::assertSame(array_keys(self::OTHER), array_values(array_intersect(array_keys(self::OTHER), array_keys($seen))));
        ksort($asked);
        self::assertSame(
            array_map(static fn (array $row): int => $row[0], self::ASKS_THE_SWITCHES),
            $asked,
            'ask p202MayRecogniseVisitor($get, true): a visitor who opted out is not known to p202CookiesAllowed()'
        );

        $source = SourceScan::phpFiles()['202-config/connect2.php'];
        $setters = self::setters($source);
        self::assertSame(['p202ForgetClickCookies', 'setClickIdCookie', 'setPCIdCookie', 'setOutboundCookie'], array_keys($setters));
        self::assertSame(
            count(CallArgs::calls($source, ['setcookie', 'setrawcookie'])),
            array_sum(array_map(static fn (string $body): int => count(CallArgs::calls("<?php\n" . $body, ['setcookie', 'setrawcookie'])), $setters)),
            'every setcookie() of connect2.php is in a function this reads'
        );
        foreach (self::REMOVES as $name) {
            foreach (CallArgs::calls("<?php\n" . $setters[$name], ['setcookie', 'setrawcookie']) as $call) {
                self::assertSame("''", CallArgs::text($call['args'][1] ?? []), "$name() only removes cookies");
            }
            unset($setters[$name]);
        }
        foreach ($setters as $name => $body) {
            $asks = ltrim($body);
            $asks = str_starts_with($asks, self::REFUSED_FIRST) ? substr($asks, strlen(self::REFUSED_FIRST)) : $asks;
            $question = in_array($name, self::OF_THE_PAGES_CLICK, true) ? 'if (p202CookiesAllowed($_GET)) {' : self::QUESTION;
            self::assertStringStartsWith($question, $asks, "$name() asks first");
            self::assertMatchesRegularExpression('/\n    \}\n\z/', $body, "$name() does nothing after the question");
            self::assertStringNotContainsString("\n    }\n", substr($body, 0, -strlen("    }\n")), "$name() has one block");
        }
    }
}
