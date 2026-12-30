<?php

declare(strict_types=1);

namespace Tests\Consent;

use Prosper202\Click\ClickRetention;
use Prosper202\Lpo\ClickContext;
use Prosper202\Ltv\MysqlWebhookRepository;
use Tests\Support\AssembledStrings;
use Tests\Support\CallArgs;
use Tests\Support\SourceScan;
use Tests\TestCase;

/**
 * documentation/features/privacy-policy.md lists every cookie and stored item
 * the code sets, and nothing it does not: operators copy that list into a
 * privacy policy.
 *
 * Read from the shipped PHP and JavaScript: setcookie()/setrawcookie(), the
 * landing page's createCookie(), p202Store('set', ...) and
 * p202ClickCookieJs(), and localStorage, sessionStorage and document.cookie.
 * A use of any of these the scan cannot read is a failure, not a pass; the
 * few whose name is only known at run time are in BY_HAND.
 *
 * The page's words on what a deleted click leaves behind, what the signed
 * cookie holds and what the Maxx pairing is sent are held to the code's own
 * lists: something new in one fails until the page describes it.
 *
 * Not held: how long each is kept, when consent holds it back, what a
 * third party's script or Maxx's loader sets, and a cookie set by code that
 * names none of the above (one written by the web server, say).
 */
final class PrivacyPolicyGuideTest extends TestCase
{
    private const PAGE = 'documentation/features/privacy-policy.md';

    private const SERVER = 'cookie from the server: ';
    private const SCRIPT = 'cookie from a script: ';
    private const STORAGE = 'browser storage: ';

    /** The page's sections the code answers for, and how what each lists is set ('' as its row says). */
    private const SECTIONS = [
        '## Cookies on your tracking domain' => self::SERVER,
        '## Cookies on your landing pages' => self::SCRIPT,
        "## Kept in the browser's storage" => self::STORAGE,
        '## Cookies for you and your team' => '',
    ];

    /**
     * Sites whose name only the running code knows: file, the name as
     * written, how many such sites the file has, and what they set. An empty
     * list is a wrapper, whose callers are read instead.
     */
    private const BY_HAND = [
        ['tracking202/static/landing.php', 'name', 1, []],            // createCookie()'s own document.cookie
        ['tracking202/static/landing.php', 'key', 1, []],             // p202Store()'s own setItem
        ['202-config/connect2.php', "' . substr(\$arguments, 1, -1) . '", 1, []], // p202ClickCookieJs()'s own createCookie
        ['tracking202/static/landing.php', 'p202SubidOrigName(offer)', 1, ['_t202SubidOrig_*', '_t202SubidOrig_p*']],
        ['202-js/p202-ui.js', 'key', 1, ['p202-disclosure:*']],
        ['202-config/session-settings.php', 'p202_session_name()', 1, ['P202SESSID']],
    ];

    /** header() calls whose header is a variable: file, and why none of them is a cookie. */
    private const HEADERS_BY_HAND = [
        'api/v3/index.php' => 'the Android install intake answers Retry-After and nothing else',
    ];

    /** Every table a deleted click leaves behind: the page's words for it, or null when it holds nothing of a visitor's. */
    private const KEPT = [
        '202_clicks_counter' => null,
        '202_conversion_logs' => 'IP address and browser of the request that reported it',
        '202_purlink_goal_subjects' => 'Conversions',
        '202_attribution_journeys' => 'the ads credited',
        '202_attribution_credits' => 'the ads credited',
        '202_attribution_rollup_dirty_clicks' => null,
        '202_attribution_backfill' => null,
        '202_postback_queue' => 'Postbacks answered before they are recorded',
        '202_reclick_backfill' => null,
        '202_repeat_visit_backfill' => null,
        '202_ipqs_progress' => null,
        '202_identity_merges' => 'links between visits',
        '202_app_installs' => 'App installs',
        '202_revenue_events' => 'their orders',
        '202_engagement_events' => 'what they did on your',
        '202_personalization_tokens' => null, // purged at the cookie's own 30 days
        '202_customers' => 'Customers',
        '202_users_pref' => null,
        '202_inbound_log' => 'log of requests',
        '202_held_payment_notifications' => 'A payment notification',
        '202_payment_references' => 'Which click a Stripe or Digistore24 order belongs to',
        '202_edge_state' => null,
        '202_edge_refusals' => null, // an id no click has, and why; no address and no URL
        '202_provider_receipt_claims' => 'a hash of its receipt number',
        '202_referral_documents' => 'Receipts a store signed',
        '202_shopify_pending_refunds' => null,
    ];

    /** Every claim of the tracking202ctx token, and the page's words for it. */
    private const CLAIMS = [
        'v' => null, 't' => null, 'sid' => "click's number", 'acc' => 'traffic source account', 'cmp' => 'campaign',
        'lp' => 'landing page', 'kw' => 'keyword', 'c1' => '`c1` to `c4`', 'c2' => '`c1` to `c4`',
        'c3' => '`c1` to `c4`', 'c4' => '`c1` to `c4`', 'cc' => 'country',
    ];

    /** Every event a webhook can be sent, and the Maxx section's words for it. */
    private const MAXX_EVENTS = [
        'conversion.recorded' => 'every conversion of your account',
        'customer.updated' => 'number of each customer, order and subscription',
        'revenue.recorded' => 'number of each customer, order and subscription',
        'subscription.changed' => 'number of each customer, order and subscription',
        'engagement.recorded' => 'known customers do on your pages',
        'alert.conversions_stopped' => 'money-loss alerts',
        'alert.spend_without_conversions' => 'money-loss alerts',
        'alert.postback_refusals_spiked' => 'money-loss alerts',
        'alert.click_ids_missing' => 'money-loss alerts',
        'alert.link_down' => 'money-loss alerts',
        'alert.link_changed' => 'money-loss alerts',
        'alert.test' => 'money-loss alerts',
    ];

    /** @var list<string> */
    private array $unread = [];

    /** @var array<string, int> "file name-as-written" => sites */
    private array $byHand = [];

    public function testThePageListsWhatTheCodeSetsAndNothingElse(): void
    {
        $set = [self::SERVER . 'PHPSESSID' => 'the PHP session'];
        $files = 0;
        foreach (self::sources() as $file => $source) {
            $files++;
            foreach ($this->namesSetIn($file, $source) as $name) {
                $set[$name] ??= $file;
            }
        }
        self::assertGreaterThan(500, $files, 'the scan read the tree');
        self::assertSame([], $this->unread, "a cookie or stored item is set in a way this test cannot read.\n"
            . 'Name it with a literal or a constant, or add the site to BY_HAND with what it sets');
        foreach (self::BY_HAND as [$file, $written, $sites]) {
            self::assertSame($sites, $this->byHand[$file . ' ' . $written] ?? 0, "$file: sites that set a name written as $written");
        }

        $listed = self::listed(array_keys($set));
        $missing = [];
        foreach ($set as $name => $where) {
            if (!in_array($name, $listed, true)) {
                $missing[] = "$name (set in $where)";
            }
        }
        self::assertSame([], $missing, 'set by the code and not listed in ' . self::PAGE);
        self::assertSame([], array_values(array_diff($listed, array_keys($set))), 'listed in ' . self::PAGE . ' and set by nothing');
    }

    public function testThePageNamesWhatADeletedClickLeavesBehind(): void
    {
        self::assertHeld(self::KEPT, array_keys(ClickRetention::KEPT), self::section('## How long it is kept, and deleting it'));
    }

    public function testThePageNamesWhatTheSignedCookieHolds(): void
    {
        $click = ['acc' => 1, 'cmp' => 1, 'lp' => 1, 'kw' => 'k', 'c1' => '1', 'c2' => '2', 'c3' => '3', 'c4' => '4', 'cc' => 'DE'];
        $row = preg_match('/^\| `tracking202ctx` .*$/m', self::page(), $m) === 1 ? $m[0] : '';

        self::assertHeld(self::CLAIMS, array_keys(ClickContext::claims('1', $click, [], 1)), $row);
    }

    public function testThePageNamesWhatTheMaxxPairingIsSent(): void
    {
        $pairing = file_get_contents(SourceScan::repoRoot() . '/202-account/api-integrations.php');
        self::assertIsString($pairing);
        $subscribed = [];
        foreach (CallArgs::calls($pairing, ['create']) as $call) {
            if (CallArgs::text($call['args'][1] ?? []) === '$lpo_hook_url') {
                $subscribed[] = CallArgs::text($call['args'][2] ?? []);
            }
        }
        self::assertSame(["['*']"], $subscribed, 'the pairing subscribes to every event; if it no longer does, say so on ' . self::PAGE);

        self::assertHeld(self::MAXX_EVENTS, MysqlWebhookRepository::KNOWN_EVENTS, self::section('## Maxx, the landing page optimizer'));
    }

    /**
     * @param array<string, string|null> $words
     * @param list<string> $code
     */
    private static function assertHeld(array $words, array $code, string $text): void
    {
        self::assertNotSame('', $text);
        self::assertSame([], array_diff($code, array_keys($words)), 'new in the code: say on ' . self::PAGE . ' what it holds of a visitor');
        self::assertSame([], array_diff(array_keys($words), $code), 'gone from the code');
        $text = str_replace('**', '', (string) preg_replace('/\s+/', ' ', $text));
        foreach (array_filter($words) as $name => $said) {
            self::assertStringContainsString($said, $text, "$name is not described on " . self::PAGE);
        }
    }

    private static function section(string $heading): string
    {
        $from = strpos(self::page(), "\n$heading\n");

        return $from === false ? '' : (string) strstr(substr(self::page(), $from + 1) . "\n## ", "\n## ", true);
    }

    public function testEveryListedItemSaysWhatItIsForAndHowLongItIsKept(): void
    {
        foreach (array_merge(...array_values(self::rows())) as $row) {
            self::assertGreaterThanOrEqual(4, count($row), implode(' | ', $row));
            foreach ($row as $cell) {
                self::assertNotSame('', $cell, 'an empty cell beside ' . $row[0]);
            }
        }
    }

    public function testTheSampleWordingIsMarkedAsNotLegalAdvice(): void
    {
        $page = self::page();
        $sample = strstr($page, '## Sample wording');
        self::assertIsString($sample);
        self::assertStringContainsString('**Sample only, not legal advice.**', $sample);
        self::assertStringContainsString('**This is not legal advice.**', (string) strstr($page, '## ', true));
    }

    /**
     * Each spelling the scan must read, or refuse.
     *
     * @dataProvider spellings
     * @param list<string> $names
     */
    public function testTheScanReadsOrRefusesEverySpelling(string $file, string $source, array $names, bool $refused): void
    {
        $kinds = [self::SERVER, self::SCRIPT, self::STORAGE];
        self::assertSame($names, str_replace($kinds, '', $this->namesSetIn($file, $source)));
        self::assertSame($refused, $this->unread !== [], implode("\n", $this->unread));
    }

    /** @return iterable<string, array{string, string, list<string>, bool}> */
    public static function spellings(): iterable
    {
        yield 'php literal' => ['a.php', '<?php setcookie("one", $v);', ['one'], false];
        yield 'php upper case, qualified' => ['a.php', '<?php \SetCookie("one", $v);', ['one'], false];
        yield 'php raw' => ['a.php', '<?php setrawcookie("one", $v);', ['one'], false];
        yield 'php named argument' => ['a.php', '<?php setcookie(value: $v, name: "one");', ['one'], false];
        yield 'php joined' => ['a.php', '<?php setcookie("one_" . $id . "-x", $v);', ['one_*-x'], false];
        yield 'php interpolated' => ['a.php', '<?php setcookie("one_$id", $v);', ['one_*'], false];
        yield 'php constant' => [
            'a.php', '<?php setcookie(\Prosper202\Identity\RequestSignals::VISITOR_COOKIE, $v);', ['p202vid'], false,
        ];
        yield 'php variable' => ['a.php', '<?php $n = "one"; setcookie($n . "_a_" . $id, $v);', ['one_a_*'], false];
        yield 'php variable set twice' => ['a.php', '<?php $n = "one"; $n = f(); setcookie($n, $v);', [], true];
        yield 'php removal' => ['a.php', '<?php function f($n) { setcookie($n, \'\', 1); }', [], false];
        yield 'php variable never set' => ['a.php', '<?php function f($n) { setcookie($n, 1); }', [], true];
        yield 'php spread' => ['a.php', '<?php setcookie(...$all);', [], true];
        yield 'php callable string' => ['a.php', '<?php call_user_func("setcookie", "one", 1);', [], true];
        yield 'php imported under another name' => ['a.php', '<?php use function setcookie as c; c("one", 1);', [], true];
        yield 'php header' => ['a.php', '<?php header("set-cookie: one=1");', [], true];
        yield 'php named session' => ['a.php', '<?php session_name("one");', [], true];
        yield 'php comment' => ['a.php', '<?php // setcookie("one", 1); localStorage.setItem("two", 1)', [], false];
        yield 'php click cookies' => ['a.php', '<?php echo p202ClickCookieJs(["one" => $v, "two" => $w], $_GET);', ['one', 'two'], false];
        yield 'php click cookies from a variable' => ['a.php', '<?php echo p202ClickCookieJs($all, $_GET);', [], true];
        yield 'php click cookies, one unnamed' => ['a.php', '<?php echo p202ClickCookieJs(["one" => $v, ...$all], $_GET);', ['one'], true];
        yield 'php click cookies joined' => ['a.php', '<?php echo p202ClickCookieJs(["one" => $v] + $all);', [], true];
        yield 'php click cookies, two lists' => ['a.php', '<?php echo p202ClickCookieJs(["one" => $v] + ["two" => $w]);', [], true];
        yield 'page script in php' => ['a.php', '<p></p><script>localStorage.setItem("one", 1)</script>', ['one'], false];
        yield 'script in a php string' => ['a.php', '<?php return \'createCookie(\\\'one\\\',\' . $v . \',30);\';', ['one'], false];
        yield 'js literal' => ['a.js', 'window.localStorage.setItem("one", v);', ['one'], false];
        yield 'js session storage, spaced' => ['a.js', "sessionStorage . setItem ( 'one', v);", ['one'], false];
        yield 'js variable' => ['a.js', "var K = 'one';\nlocalStorage.setItem(K, v);", ['one'], false];
        yield 'js name put in by php' => ['a.php', '<?php echo "createCookie(\'" . $n . "\',1);";', [], true];
        yield 'js joined' => ['a.js', "const K = 'one-' + id;\nlocalStorage.setItem(K, v);", ['one-*'], false];
        yield 'js variable set again' => ['a.js', "var K = 'one'; K = f(); localStorage.setItem(K, v);", [], true];
        yield 'js unknown variable' => ['a.js', 'localStorage.setItem(k, v);', [], true];
        yield 'js property' => ['a.js', 'localStorage.one = v;', [], true];
        yield 'js index' => ['a.js', 'localStorage["one"] = v;', [], true];
        yield 'js alias' => ['a.js', 'var s = localStorage; s.setItem("one", v);', [], true];
        yield 'js storage by name' => ['a.js', 'window["localStorage"].setItem("one", v);', [], true];
        yield 'js cookie' => ['a.js', "document.cookie = 'one=' + v;", ['one'], false];
        yield 'js cookie, template' => ['a.js', 'document.cookie = `one=${v}`;', [], true];
        yield 'js cookie by index' => ['a.js', "document['cookie'] = 'one=1';", [], true];
        yield 'js cookie of another document' => ['a.js', "parent.doc.cookie = 'one=1';", ['one'], false];
        yield 'js cookie store' => ['a.js', "cookieStore.set('one', v);", [], true];
        yield 'js indexed db' => ['a.js', "indexedDB.open('one');", [], true];
        yield 'js cookie read' => ['a.js', "var c = document.cookie.split(';'); if (document.cookie === '') {}", [], false];
        yield 'js helper' => ['a.js', "createCookie('one', v, 3); eraseCookie('two'); createCookie('three', '', -1);", ['one'], false];
        yield 'js helper alias' => ['a.js', "var c = createCookie; c('one', v);", [], true];
        yield 'js store helper' => ['a.js', "p202Store('get', 'one'); p202Store('set', 'two', v);", ['two'], false];
        yield 'js store helper, unknown act' => ['a.js', "p202Store(op, 'two', v);", [], true];
        yield 'js reads' => ['a.js', "localStorage.getItem('one'); localStorage.removeItem('one');", [], false];
        yield 'js comment line' => ['a.js', "// localStorage.setItem('one')\n/* document.cookie = 'two=' */\nf();", [], false];
        yield 'js after a glob in a string' => ['a.js', "f('*/*'); localStorage.setItem('one', v); g('/**/');", ['one'], false];
        yield 'js helper, by its published name' => ['a.js', "window.createCookie('one', v, 3);", ['one'], false];
        yield 'js parameter of the same name' => ['a.js', "function a() { var K = 'one'; } function b(K) { localStorage.setItem(K, v); }", [], true];
        yield 'js arrow parameter of the same name' => ['a.js', "var K = 'one'; l.forEach(K => localStorage.setItem(K, v));", [], true];
        yield 'js variable added to' => ['a.js', "var K = 'one'; K += '_x'; localStorage.setItem(K, v);", [], true];
        yield 'js variable of a loop' => ['a.js', "var K = 'one'; for (K of l) { localStorage.setItem(K, v); }", [], true];
        yield 'js variable destructured' => ['a.js', "var K = 'one'; [K] = l; localStorage.setItem(K, v);", [], true];
        yield 'js cookie after a comment' => ['a.js', "document.cookie /* x */ = 'one=1';", ['one'], false];
        yield 'js cookie destructured' => ['a.js', "[document.cookie] = l;", [], true];
        yield 'js cookie of a loop' => ['a.js', "for (document.cookie of l) {}", [], true];
        yield 'js cookie, index joined' => ['a.js', "document['coo' + 'kie'] = 'one=1';", [], true];
        yield 'js cookie by Reflect' => ['a.js', "Reflect.set(document, 'cookie', 'one=1');", [], true];
        yield 'js cookie by assign' => ['a.js', "Object.assign(document, {cookie: 'one=1'});", [], true];
        yield 'js storage prototype' => ['a.js', "Storage.prototype.setItem.call(s, 'one', v);", [], true];
        yield 'js cache' => ['a.js', "caches.open('one');", [], true];
        yield 'js window name' => ['a.js', "window.name = 'one';", [], true];
        yield 'php header joined' => ['a.php', '<?php header("Set-" . "Cookie: one=1");', [], true];
        yield 'php header from a variable' => ['a.php', '<?php header($line);', [], true];
        yield 'php other header' => ['a.php', '<?php header("Location: " . $url);', [], false];
        yield 'php meta header' => ['a.php', '<meta http-equiv="Set-Cookie" content="one=1">', [], true];
        yield 'php callable joined' => ['a.php', '<?php $f = "set" . "cookie"; $f("one", 1);', [], true];
        yield 'php session named by setting' => ['a.php', '<?php ini_set("session.name", "one");', [], true];
        yield 'php session named by option' => ['a.php', '<?php session_start(["name" => "one"]);', [], true];
        yield 'php session read' => ['a.php', '<?php session_start(["read_and_close" => true]); session_start();', [], false];
        yield 'php variable of a loop' => ['a.php', '<?php $n = "one"; foreach ($l as $k => $n) { setcookie($n, 1); }', [], true];
        yield 'php parameter of the same name' => [
            'a.php', '<?php function a() { $n = "one"; } function b(string $n) { setcookie($n, 1); }', [], true,
        ];
        yield 'php variable added to' => ['a.php', '<?php $n = "one"; $n .= "_x"; setcookie($n, 1);', [], true];
        yield 'php variable destructured' => ['a.php', '<?php $n = "one"; [$m, [$n]] = $l; setcookie($n, 1);', [], true];
        yield 'php variable by reference' => ['a.php', '<?php $n = "one"; $m = &$n; $m = "two"; setcookie($n, 1);', [], true];
    }

    /** @return list<string> */
    private function namesSetIn(string $file, string $source): array
    {
        $names = [];
        if (str_ends_with($file, '.php')) {
            $names = $this->namesSetByPhp($file, $source);
            $script = '';
            foreach (token_get_all($source) as $token) {
                $script .= is_array($token)
                    ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1])
                    : $token;
            }
            $source = $script;
        }

        return array_values(array_unique([...$names, ...$this->namesSetByScript($file, $source)]));
    }

    /** @return list<string> */
    private function namesSetByPhp(string $file, string $source): array
    {
        $names = [];
        $calls = CallArgs::calls($source, ['setcookie', 'setrawcookie']);
        $called = 0;
        foreach ($calls as $call) {
            if ($call['operator'] !== '') {
                continue;
            }
            $called++;
            if (CallArgs::text($call['args'][1] ?? []) === "''") {
                continue; // PHP sends an empty value as a removal
            }
            $written = self::nameArgument($call['args']);
            $name = $this->phpName($source, $written);
            $byHand = $name === null ? $this->namesByHand($file, trim(CallArgs::text($written))) : null;
            if ($byHand !== null) {
                array_push($names, ...array_map(static fn (string $hand): string => self::SERVER . $hand, $byHand));
            } elseif ($name === null) {
                $this->unread[] = "$file:{$call['line']}: {$call['name']}() with a name this test cannot read";
            } else {
                $names[] = self::SERVER . $name;
            }
        }
        foreach (CallArgs::calls($source, ['p202ClickCookieJs']) as $call) {
            $keys = self::arrayKeys($call['args'][0] ?? []);
            $read = array_map(fn (array $key): ?string => $this->phpName($source, $key), $keys);
            if ($keys === [] || in_array(null, $read, true)) {
                $this->unread[] = "$file:{$call['line']}: p202ClickCookieJs() with names this test cannot read";
            }
            foreach (array_filter($read, 'is_string') as $name) {
                $names[] = self::SCRIPT . $name;
            }
        }
        $removed = array_column(CallArgs::calls($source, ['header_remove']), 'line');
        foreach (AssembledStrings::of($source) as $text) {
            if (strcasecmp($text['text'], 'set-cookie') === 0 && in_array($text['line'], $removed, true)) {
                continue; // taken off the answer
            }
            if (preg_match('/set-cookie|^\\\\*set(raw)?cookie$/i', $text['text']) === 1) {
                $this->unread[] = "$file:{$text['line']}: a cookie set through a header or a callable's name";
            }
            if (strtolower($text['text']) === 'session.name') {
                $this->unread[] = "$file:{$text['line']}: session.name gives the session cookie another name";
            }
        }
        foreach (CallArgs::calls($source, ['header', 'session_start']) as $call) {
            $argument = CallArgs::text($call['args'][0] ?? []);
            if ($call['operator'] === '' && $call['name'] === 'header' && !isset(self::HEADERS_BY_HAND[$file]) && preg_match('/^(?:string:)?\s*[$(]/', $argument) === 1) {
                $this->unread[] = "$file:{$call['line']}: header() with a header this test cannot read";
            }
            if ($call['operator'] === '' && $call['name'] === 'session_start' && preg_match('/^(?:options:)?\s*(?:\[.*[\'"]name[\'"]|[^\[\s])/s', $argument) === 1) {
                $this->unread[] = "$file:{$call['line']}: session_start() with options this test cannot read";
            }
        }
        // Every other mention: a callable by name, an import.
        $mentions = 0;
        $tokens = token_get_all($source);
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            $callee = SourceScan::callableName($token[0], $token[1]);
            if (in_array($callee, ['setcookie', 'setrawcookie'], true)) {
                $before = self::beside($tokens, $i, -1);
                if (!in_array($before, ['->', '?->', '::', 'function'], true) || self::beside($tokens, $i, 1) !== '(') {
                    $mentions++;
                }
            }
            if ($callee === 'session_name' && self::beside($tokens, $i, 1) === '('
                && self::beside($tokens, self::next($tokens, $i), 1) !== ')') {
                $given = CallArgs::calls($source, ['session_name']);
                $given = array_values(array_filter($given, static fn (array $call): bool => $call['operator'] === '' && $call['line'] === $token[2]));
                $byHand = count($given) === 1 ? $this->namesByHand($file, trim(CallArgs::text($given[0]['args'][0] ?? []))) : null;
                if ($byHand !== null) {
                    array_push($names, ...array_map(static fn (string $hand): string => self::SERVER . $hand, $byHand));
                    continue;
                }
                $this->unread[] = "$file:{$token[2]}: session_name() gives the session cookie another name";
            }
            if ($token[0] === T_INLINE_HTML && stripos($token[1], 'set-cookie') !== false) {
                $this->unread[] = "$file:{$token[2]}: a cookie set through a header or a callable's name";
            }
        }
        if ($mentions !== $called) {
            $this->unread[] = "$file: setcookie() named $mentions times and called $called";
        }

        return $names;
    }

    /** @return list<string> */
    private function namesSetByScript(string $file, string $source): array
    {
        // Comments that begin a line. One further in is read as code, which can only refuse too much.
        $source = (string) preg_replace('~^[ \t]*(?://[^\n]*|/\*.*?\*/)~ms', '', $source);
        $source = str_replace(["\\'", '\\"'], ["'", '"'], $source);
        $names = [];

        $sites = [];
        preg_match_all('/\b(?:localStorage|sessionStorage|indexedDB|cookieStore)\b\s*(\.\s*\w+\s*\(?|)/', $source, $uses, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($uses as $use) {
            $member = (string) preg_replace('/\s+/', '', $use[1][0]);
            if ($member === '.setItem(' && preg_match('/^(local|session)Storage/', $use[0][0]) === 1) {
                $sites[] = [self::STORAGE, self::argument($source, $use[0][1] + strlen($use[0][0]))];
            } elseif (!in_array($member, ['.getItem(', '.removeItem(', '.key(', '.length'], true)) {
                $this->unread[] = "$file: browser storage used as " . trim(substr($source, $use[0][1], 60));
            }
        }
        $gap = '(?:\s|\/\*.*?\*\/)*';
        preg_match_all('/(?:\.' . $gap . 'cookie\b|\[\s*[\'"`]cookie[\'"`]\s*\])' . $gap . '([-+*\/%&|^?<>]*=(?![=>])\s*)?/s', $source, $cookies, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($cookies as $use) {
            $at = $use[0][1] + strlen($use[0][0]);
            // An element of a destructuring, or a loop's own target, is written too.
            if (str_starts_with($use[0][0], '[') || (!isset($use[1]) && preg_match('/\G(?:[^\n;(){}\[\]]*[\]}]\s*=(?![=>])|(?:of|in)\b)/', $source, $target, 0, $at) === 1)) {
                $this->unread[] = "$file: a cookie reached as " . trim(substr($source, $use[0][1], 60));
            } elseif (isset($use[1])) {
                $sites[] = [self::SCRIPT, preg_match('/\G([\'"])([^\'"=;]+)=/', $source, $literal, 0, $at) === 1
                    ? "'" . $literal[2] . "'"
                    : (preg_match('/\G(\w+)\s*\+\s*([\'"])=\2/', $source, $variable, 0, $at) === 1 ? $variable[1] : trim(substr($source, $at, 40)))];
            }
        }
        // Ways to a cookie or a store that name neither as a property.
        $others = '/(?<!\$)\bdocument\s*\[|\bReflect\s*\.\s*set\s*\(\s*document\b|\bObject\s*\.\s*assign\s*\(\s*document\b'
            . '|\bStorage\s*\.\s*prototype\b|\bcaches\s*[.\[]|\bserviceWorker\b|\bopenDatabase\b|\bwindow\s*\.\s*name\s*=(?!=)/';
        preg_match_all($others, $source, $reached, PREG_OFFSET_CAPTURE);
        foreach ($reached[0] as [, $at]) {
            $this->unread[] = "$file: a cookie or stored item reached as " . trim(substr($source, $at, 60));
        }
        preg_match_all('/(function\s+|window\.)?\bcreateCookie\b\s*(\(|=\s*createCookie\s*;)?/', $source, $helpers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($helpers as $use) {
            if (str_starts_with($use[1][0] ?? '', 'function') || str_starts_with($use[2][0] ?? '', '=')) {
                continue; // its declaration, and its one published name
            }
            if (($use[2][0] ?? '') !== '(') {
                $this->unread[] = "$file: createCookie used as " . trim(substr($source, $use[0][1], 60));
                continue;
            }
            $at = $use[0][1] + strlen($use[0][0]);
            $name = self::argument($source, $at);
            // An empty value that expired a day ago removes the cookie.
            if (preg_match('/\G\s*,\s*([\'"])\1\s*,\s*-1\s*\)/', $source, $erases, 0, $at + strlen($name)) !== 1) {
                $sites[] = [self::SCRIPT, $name];
            }
        }
        preg_match_all('/(function\s+)?\bp202Store\b\s*(\(\s*)?(?:([\'"])(get|set|del)\3\s*,)?/', $source, $stores, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($stores as $use) {
            if (($use[1][0] ?? '') !== '') {
                continue;
            }
            if (($use[4][0] ?? '') === '') {
                $this->unread[] = "$file: p202Store used as " . trim(substr($source, $use[0][1], 60));
            } elseif ($use[4][0] === 'set') {
                $sites[] = [self::STORAGE, self::argument($source, $use[0][1] + strlen($use[0][0]))];
            }
        }

        foreach ($sites as [$kind, $written]) {
            $written = trim($written);
            $name = self::scriptName($source, $written);
            if ($name !== null) {
                $names[] = $kind . $name;
                continue;
            }
            $byHand = $this->namesByHand($file, $written);
            if ($byHand === null) {
                $this->unread[] = "$file: a cookie or stored item named $written";
                continue;
            }
            array_push($names, ...array_map(static fn (string $hand): string => $kind . $hand, $byHand));
        }

        return $names;
    }

    /** @return list<string>|null what BY_HAND says a site sets, counted; null when it is not there */
    private function namesByHand(string $file, string $written): ?array
    {
        foreach (self::BY_HAND as [$handFile, $handWritten, , $names]) {
            if ($handFile === $file && $handWritten === $written) {
                $key = "$file $written";
                $this->byHand[$key] = ($this->byHand[$key] ?? 0) + 1;

                return $names;
            }
        }

        return null;
    }

    /** The first argument written at $at, up to its comma or closing bracket. */
    private static function argument(string $source, int $at): string
    {
        $depth = 0;
        $quote = '';
        for ($i = $at, $n = strlen($source); $i < $n; $i++) {
            $c = $source[$i];
            if ($quote !== '') {
                $quote = $c === $quote ? '' : $quote;
            } elseif ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
            } elseif (($c === ',' || $c === ')') && $depth === 0) {
                break;
            } else {
                $depth += (int) in_array($c, ['(', '[', '{'], true) - (int) in_array($c, [')', ']', '}'], true);
            }
        }

        return substr($source, $at, $i - $at);
    }

    /** A script's expression as a name, `*` for each part only known at run time; null when no part is. */
    private static function scriptName(string $source, string $written, int $depth = 0): ?string
    {
        if (preg_match('/^[A-Za-z_$][\w$]*$/', $written) === 1) {
            $quoted = preg_quote($written, '/');
            // Written once, where it is declared.
            if ($depth > 3 || preg_match_all('/(?<![\w$.])' . $quoted . '\s*=(?![=>])/', $source) !== 1
                || preg_match('/\b(?:var|let|const)\s+' . $quoted . '\s*=\s*([^;,\n]+)[;,]/', $source, $declared) !== 1
                || self::scriptGivesItAnotherValue($source, $quoted)) {
                return null;
            }

            return self::scriptName($source, trim($declared[1]), $depth + 1);
        }
        $name = '';
        $known = false;
        foreach (preg_split('/\s*\+\s*/', $written) ?: [] as $part) {
            if (preg_match('/^([\'"])([\w:.-]*)\1$/', $part, $literal) === 1) {
                $name .= $literal[2];
                $known = true;
            } else {
                $name .= '*';
            }
        }

        return $known ? $name : null;
    }

    /** Whether a script's variable is written other than by `=`: a parameter of the same name is another variable. */
    private static function scriptGivesItAnotherValue(string $source, string $quoted): bool
    {
        $name = '(?<![\w$.])' . $quoted . '(?![\w$])';
        foreach ([
            $name . '\s*(?:\+\+|--|(?:[-+*\/%&|^]|\*\*|<<|>>>?|&&|\|\||\?\?)=)',
            '(?:\+\+|--)\s*' . $name,
            '\bfor\s*(?:await\s*)?\(\s*(?:(?:var|let|const)\s+)?' . $name . '\s+(?:of|in)\b',
            '\bfunction\b[^(]*\([^)]*' . $name . '[^)]*\)',
            '\([^()]*' . $name . '[^()]*\)\s*=>',
            $name . '\s*=>',
            '\bcatch\s*\([^)]*' . $name,
            '\b(?!(?:if|while|switch|for|with)\b)[A-Za-z_$][\w$]*\s*\([^()]*' . $name . '[^()]*\)\s*\{',
            '[\[{][^\[\]{}]*' . $name . '[^\[\]{}]*[\]}]\s*(?:=(?![=>])|(?:of|in)\b)',
        ] as $write) {
            if (preg_match('/' . $write . '/', $source) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<list<mixed>> $args
     * @return list<mixed>
     */
    private static function nameArgument(array $args): array
    {
        foreach ($args as $arg) {
            if (is_array($arg[0] ?? null) && strtolower($arg[0][1]) === 'name' && ($arg[1] ?? null) === ':') {
                return array_slice($arg, 2);
            }
        }

        return ($args[0][1] ?? null) === ':' ? [] : $args[0] ?? [];
    }

    /**
     * A PHP expression as a name, `*` for each part only known at run time;
     * null when it is not strings, constants and once-set variables joined.
     *
     * @param list<mixed> $tokens
     */
    private function phpName(string $source, array $tokens, int $depth = 0): ?string
    {
        $name = '';
        $known = false;
        foreach (self::joined($tokens) as $part) {
            $text = trim(CallArgs::text($part));
            if ($text === '') {
                return null;
            }
            $value = null;
            if (count($part) === 1 && is_array($part[0]) && $part[0][0] === T_CONSTANT_ENCAPSED_STRING) {
                $value = stripslashes(substr($text, 1, -1));
            } elseif (preg_match('/^"([^"\\\\]*)"$/', $text, $assembled) === 1) {
                $value = (string) preg_replace('/\{\$[^}]*\}|\$\w+(?:->\w+|\[\w+\])?/', '*', $assembled[1]);
            } elseif (preg_match('/^\\\\?[\w\\\\]+::\w+$/', $text) === 1) {
                $constant = $this->constant($source, $text);
                if ($constant === null) {
                    return null;
                }
                $value = $constant;
            } elseif (preg_match('/^\$\w+$/', $text) === 1 && $depth < 3) {
                $value = $this->phpVariable($source, $text, $depth);
            } elseif (str_starts_with($text, '...')) {
                return null;
            }
            $known = $known || ($value !== null && trim($value, '*') !== '');
            $name .= $value ?? '*';
        }

        return $known ? $name : null;
    }

    private function phpVariable(string $source, string $variable, int $depth): ?string
    {
        $tokens = self::tokens(substr($source, (int) strpos($source, '<?php') + 5));
        $value = null;
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[1] === $variable && self::phpGivesItAnotherValue($tokens, $i)) {
                return null;
            }
            if (!is_array($token) || $token[1] !== $variable || ($tokens[$i + 1] ?? null) !== '=') {
                continue;
            }
            if ($value !== null) {
                return null; // set in two places
            }
            $value = [];
            for ($j = $i + 2; isset($tokens[$j]) && $tokens[$j] !== ';'; $j++) {
                $value[] = $tokens[$j];
            }
        }

        return $value === null ? null : $this->phpName($source, $value, $depth + 1);
    }

    /**
     * Whether the variable at $at is written there other than by `=`: a
     * parameter or a captured reference, a loop's or a catch's target, an
     * element of a destructuring, `global`, `static`, `&`, `++`, `.=` and the
     * like. A by-reference argument of a call is not seen.
     *
     * @param list<mixed> $tokens without whitespace
     */
    private static function phpGivesItAnotherValue(array $tokens, int $at): bool
    {
        $id = static fn (int $i): int|string => is_array($tokens[$i] ?? '') ? $tokens[$i][0] : ($tokens[$i] ?? '');
        $next = $id($at + 1);
        $before = $id($at - 1);
        if (
            in_array($next, [T_INC, T_DEC, '['], true) || in_array($before, [T_INC, T_DEC, T_AS, T_GLOBAL, T_STATIC, T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, '$'], true)
            || (is_array($tokens[$at + 1] ?? '') && preg_match('/^[^=!<>]+=$/', $tokens[$at + 1][1]) === 1)
        ) {
            return true;
        }
        // Each bracket around it, outwards: what opens it says what it holds.
        for ($i = $at - 1, $depth = 0; $i >= 0; $i--) {
            $t = $id($i);
            if (in_array($t, [')', ']', '}'], true)) {
                $depth++;
            } elseif (in_array($t, ['(', '[', '{', T_CURLY_OPEN], true) && $depth-- === 0) {
                $depth = 0;
                if ($t === '{') {
                    return false;
                }
                $opens = $id($i - 1) === T_STRING ? $id($i - 2) : $id($i - 1);
                if (in_array($id($i - 1), [T_FUNCTION, T_FN, T_CATCH, T_LIST], true) || $opens === T_FUNCTION || $id($i - 2) === T_FUNCTION) {
                    return true;
                }
                if ($t === '[') {
                    for ($j = $i, $inner = 0; isset($tokens[$j]); $j++) {
                        $inner += (int) ($id($j) === '[') - (int) ($id($j) === ']');
                        if ($inner === 0) {
                            break;
                        }
                    }
                    if ($id($j + 1) === '=' || $id($i - 1) === T_AS) {
                        return true;
                    }
                }
                if ($id($i - 1) === T_FOREACH && in_array(T_AS, array_map($id, range($i, $at)), true)) {
                    return true;
                }
            } elseif ($t === ';' && $depth === 0) {
                return false;
            }
        }

        return false;
    }

    private function constant(string $source, string $expression): ?string
    {
        foreach (\PhpToken::tokenize($source) as $at => $token) {
            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                && $token->text === strstr($expression, '::', true)) {
                $value = AssembledStrings::constantAt($source, $expression, $at);
                if (is_string($value)) {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * The keys of an array literal, each as its tokens: an element with none
     * (`...$more` is one) as []. [] when it is not a literal.
     *
     * @param list<mixed> $arg
     * @return list<list<mixed>>
     */
    private static function arrayKeys(array $arg): array
    {
        $depth = 0;
        foreach ($arg as $i => $token) {
            $depth += (int) in_array($token, ['(', '['], true) - (int) in_array($token, [')', ']'], true);
            if ($depth === 0 && ($arg[0] !== '[' || $i < count($arg) - 1)) {
                return []; // not one literal and nothing else
            }
        }
        $keys = [];
        foreach (self::joined(array_slice($arg, 1, -1), ',') as $element) {
            if ($element === []) {
                continue; // a trailing comma
            }
            $arrow = array_search(T_DOUBLE_ARROW, array_map(static fn ($t) => is_array($t) ? $t[0] : $t, $element), true);
            $keys[] = $arrow === false ? [] : array_slice($element, 0, $arrow);
        }

        return $keys;
    }

    /**
     * @param list<mixed> $tokens
     * @return list<list<mixed>> the operands of $operator at the expression's own level
     */
    private static function joined(array $tokens, string $operator = '.'): array
    {
        $parts = [[]];
        $depth = 0;
        foreach ($tokens as $token) {
            if ($token === $operator && $depth === 0) {
                $parts[] = [];
                continue;
            }
            $depth += (int) in_array($token, ['(', '['], true) - (int) in_array($token, [')', ']'], true);
            $parts[count($parts) - 1][] = $token;
        }

        return $parts;
    }

    /** @return list<mixed> */
    private static function tokens(string $code): array
    {
        return array_values(array_filter(
            array_slice(token_get_all('<?php ' . $code), 1),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
    }

    /** @param list<mixed> $tokens */
    private static function next(array $tokens, int $at, int $step = 1): int
    {
        do {
            $at += $step;
        } while (is_array($tokens[$at] ?? null) && in_array($tokens[$at][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true));

        return $at;
    }

    /** @param list<mixed> $tokens */
    private static function beside(array $tokens, int $at, int $step): string
    {
        $token = $tokens[self::next($tokens, $at, $step)] ?? '';

        return strtolower(is_array($token) ? $token[1] : $token);
    }

    /** @return iterable<string, string> the PHP and JavaScript an install serves, third-party libraries aside */
    private static function sources(): iterable
    {
        yield from SourceScan::phpFiles();
        $root = SourceScan::repoRoot();
        foreach (['202-account', '202-charts', '202-config', '202-js', '202-Mobile', 'api', 'tracking202'] as $dir) {
            if (!is_dir("$root/$dir")) {
                continue;
            }
            $tree = new \RecursiveIteratorIterator(SourceScan::tree("$root/$dir"));
            foreach ($tree as $entry) {
                $file = substr($entry->getPathname(), strlen($root) + 1);
                if (preg_match('/\.(?:js|jsx|mjs|html?)$/', $file) !== 1 || str_starts_with($file, '202-js/vendor/')) {
                    continue;
                }
                $source = file_get_contents($entry->getPathname());
                self::assertIsString($source, "$file could not be read");
                yield $file => $source;
            }
        }
    }

    private static function page(): string
    {
        $page = file_get_contents(SourceScan::repoRoot() . '/' . self::PAGE);
        self::assertIsString($page);

        return $page;
    }

    /** @return array<string, list<list<string>>> the rows of each section's table */
    private static function rows(): array
    {
        $rows = [];
        foreach (array_keys(self::SECTIONS) as $heading) {
            $section = strstr(self::page(), "\n$heading\n");
            self::assertIsString($section, self::PAGE . " has no section $heading");
            $section = explode("\n## ", substr($section, strlen($heading) + 2))[0];
            preg_match_all('/^\|(.+)\|$/m', $section, $lines);
            self::assertGreaterThan(2, count($lines[1]), "$heading has a table");
            foreach (array_slice($lines[1], 2) as $line) {
                $rows[$heading][] = array_map('trim', explode('|', $line));
            }
        }

        return $rows;
    }

    /**
     * @param list<string> $set what the code sets
     * @return list<string>
     */
    private static function listed(array $set): array
    {
        $names = [];
        foreach (self::rows() as $heading => $rows) {
            foreach ($rows as $row) {
                self::assertGreaterThan(0, preg_match_all('/`([^`]+)`/', $row[0], $spans), 'a row names no cookie: ' . $row[0]);
                foreach ($spans[1] as $name) {
                    $name = (string) preg_replace('/<[^>]+>/', '*', $name);
                    $kind = self::SECTIONS[$heading];
                    if ($kind === '') {
                        self::assertContains($row[1], ['Cookie', 'Storage'], $row[0]);
                        $kind = $row[1] === 'Storage' ? self::STORAGE
                            : (in_array(self::SCRIPT . $name, $set, true) ? self::SCRIPT : self::SERVER);
                    }
                    $names[] = $kind . $name;
                }
            }
        }

        return array_values(array_unique($names));
    }
}
