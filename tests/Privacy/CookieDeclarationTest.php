<?php

declare(strict_types=1);

namespace Tests\Privacy;

use PHPUnit\Framework\TestCase;
use Prosper202\Identity\IdentityKeys;
use Prosper202\Identity\RequestSignals;
use Prosper202\Identity\VisitorCookieLifetime;
use Prosper202\Lpo\ClickContext;
use Tests\Support\CallArgs;
use Tests\Support\SourceScan;

/**
 * documentation/features/cookie-declaration.md declares every visitor cookie
 * the code sets and no other (HES0), with the lifetimes the code has.
 *
 * Not seen: a cookie set by header() or from a name built elsewhere; those
 * are refused by the count of setcookie() calls read.
 */
final class CookieDeclarationTest extends TestCase
{
    private const PAGE = 'documentation/features/cookie-declaration.md';

    /** Cookies of the people who use Prosper202, not of a visitor. */
    private const NOT_A_VISITORS = ['remember_me'];

    /** A cookie whose name setcookie() is handed in a variable => what it is. */
    private const BY_VARIABLE = [
        '$proofCookie' => 'tracking202itok',
        "\$proofCookie.'_a_'.\$campaign_id" => 'tracking202itok_a_[campaign id]',
    ];

    /** The page's own script, landing.php's createCookie() and p202Store(). */
    private const SCRIPT = [
        'tracking202subid', 'tracking202pci', 'tracking202outbound', ClickContext::COOKIE, 'tracking202p13n', 'tracking202p13nh',
        '_t202SubidOrig', '_t202SubidOrig_[offer id]', '_t202SubidOrig_p[page id]', 'p202lpid', 'p202_consent', 'p202_consent_at', 'p202_consent_ads', 'p202variant_[page id]', 'p202aistep_[page id]',
    ];

    /** Kept by the store's snippet (Shopify\ThemeSnippet). */
    private const OTHER_PAGES = ['t202subid'];

    /** The guide to a privacy policy, which PrivacyPolicyGuideTest holds to the code, names the same. */
    public function testItDeclaresWhatThePrivacyPolicyGuideNames(): void
    {
        $guide = (string) file_get_contents(SourceScan::repoRoot() . '/documentation/features/privacy-policy.md');
        $from = strpos($guide, "\n## Cookies on your tracking domain\n");
        $to = strpos($guide, "\n## Cookies for you and your team\n");
        self::assertIsInt($from);
        self::assertIsInt($to);
        $named = array_map(
            static fn (string $name): string => strtr($name, ['<' => '[', '>' => ']']),
            self::namesIn(substr($guide, $from, $to - $from))
        );
        $declared = self::declared();
        sort($named);
        sort($declared);
        self::assertSame($named, $declared);
    }

    public function testItDeclaresEveryCookieTheServerSetsAndNoOther(): void
    {
        $set = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            foreach (self::setcookies($source) as $argument) {
                $name = self::nameOf($argument, $file);
                if ($name !== null && !in_array($name, self::NOT_A_VISITORS, true)) {
                    $set[$name] = true;
                }
            }
        }
        $set = array_keys($set);
        self::assertGreaterThan(8, count($set), 'the scan saw the cookies');

        $wanted = array_values(array_unique([...$set, ...self::SCRIPT, ...self::OTHER_PAGES]));
        $declared = self::declared();
        sort($wanted);
        sort($declared);
        self::assertSame($wanted, $declared);
    }

    public function testTheScriptSetsWhatIsListedForIt(): void
    {
        $landing = (string) file_get_contents(SourceScan::repoRoot() . '/tracking202/static/landing.php')
            . file_get_contents(SourceScan::repoRoot() . '/202-config/connect2.php')
            . file_get_contents(SourceScan::repoRoot() . '/202-config/static-endpoint-helpers.php')
            . file_get_contents(SourceScan::repoRoot() . '/tracking202/static/record_simple.php')
            . file_get_contents(SourceScan::repoRoot() . '/tracking202/static/record_adv.php');
        foreach (self::SCRIPT as $name) {
            if ($name === ClickContext::COOKIE) {
                self::assertStringContainsString('ClickContext::COOKIE', $landing);
                continue;
            }
            if (str_starts_with($name, '_t202SubidOrig_')) {
                self::assertStringContainsString("P202_SUBID_ORIG + (offer ? '_' + offer : '_p' + p202PurLinkPage)", $landing, $name);
                continue;
            }
            self::assertStringContainsString("'" . explode('[', $name)[0], str_replace('"', "'", $landing), $name);
        }
    }

    public function testItsLifetimesAreTheCodes(): void
    {
        $page = self::page();
        self::assertStringContainsString('[' . VisitorCookieLifetime::DEFAULT_DAYS . '] days from the last visit', $page);
        self::assertStringContainsString("1 to " . VisitorCookieLifetime::MAX_DAYS . ' days', $page);
        self::assertStringContainsString('Holds no number | ' . VisitorCookieLifetime::MAX_DAYS . ' days', $page);
        self::assertStringContainsString('replaced every ' . intdiv(IdentityKeys::HASH_KEY_LIFE, 86400) . ' days', $page);
    }

    /** The setting is where the page says it is: the Go CLI's preference, and the consent card's Advanced part. */
    public function testItNamesTheSettingThatExists(): void
    {
        $root = SourceScan::repoRoot();
        preg_match_all('/`p202 ([a-z -]+?)(?: <user_id>)? --([a-z-]+)/', self::page(), $named, PREG_SET_ORDER);
        self::assertSame([['user prefs update', 'user-pref-visitor-cookie-days']], array_map(static fn (array $m): array => [$m[1], $m[2]], $named));
        self::assertSame(1, preg_match_all('/`p202 /', self::page()), 'the one command the page names');
        self::assertStringContainsString('{name: "user_pref_visitor_cookie_days"', (string) file_get_contents("$root/go-cli/cmd/user_prefs.go"));
        self::assertStringContainsString('Run: "p202 user prefs update"', (string) file_get_contents("$root/go-cli/cmd/search_tasks.go"));
        self::assertMatchesRegularExpression(
            '/>Visitor consent<\/h2>.*<summary>Advanced .*id="user_pref_visitor_cookie_days"/s',
            (string) file_get_contents("$root/202-account/account.php")
        );
        self::assertStringContainsString('Personal Settings, Visitor consent, Advanced', self::page());
    }

    public function testItCallsTheNumbersPseudonymousAndNamesTheController(): void
    {
        $page = self::page();
        self::assertStringContainsString('## Pseudonymous, not anonymous', $page);
        self::assertMatchesRegularExpression('/path mode.*so it is the controller/s', $page);
        self::assertFileExists(SourceScan::repoRoot() . '/tracking202/static/privacy.php');
        self::assertStringContainsString('/tracking202/static/privacy.php', $page);
    }

    /**
     * The first argument of each setcookie() and setrawcookie() call that sets
     * something, as written: PHP sends an empty value as a removal.
     *
     * @return list<string>
     */
    private static function setcookies(string $source): array
    {
        $found = [];
        foreach (CallArgs::calls($source, ['setcookie', 'setrawcookie']) as $call) {
            if ($call['operator'] === '' && !in_array(CallArgs::text($call['args'][1] ?? []), ["''", '""'], true)) {
                $found[] = CallArgs::text($call['args'][0] ?? []);
            }
        }

        return $found;
    }

    private static function nameOf(string $argument, string $file): ?string
    {
        if (array_key_exists($argument, self::BY_VARIABLE)) {
            return self::BY_VARIABLE[$argument];
        }
        if (preg_match('/^self::([A-Z_]+)$/', $argument, $constant) === 1 && $file === '202-config/Identity/RequestSignals.php') {
            return (string) constant(RequestSignals::class . '::' . $constant[1]);
        }
        $name = preg_replace("/'\.\\\$campaign_id(\.')?/", '[campaign id]', $argument);
        if (preg_match("/^'([a-z0-9_\[\] -]+)'?$/i", (string) $name, $literal) === 1) {
            return $literal[1];
        }
        self::fail("$file sets a cookie this test cannot name: $argument");
    }

    /** @return list<string> */
    private static function declared(): array
    {
        return self::namesIn(self::page());
    }

    /** @return list<string> the names in the first cell of each row of a page's tables */
    private static function namesIn(string $page): array
    {
        $names = [];
        foreach (explode("\n", $page) as $line) {
            if (preg_match('/^\| (`[^|]+) \|/', $line, $row) === 1 && preg_match_all('/`([^`]+)`/', $row[1], $cell) > 0) {
                array_push($names, ...$cell[1]);
            }
        }

        return array_values(array_unique($names));
    }

    private static function page(): string
    {
        return (string) preg_replace('/ *\n(?=[^\n|#-])/', ' ', (string) file_get_contents(SourceScan::repoRoot() . '/' . self::PAGE));
    }
}
