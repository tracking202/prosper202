<?php

declare(strict_types=1);

namespace Tests\Edge;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\ClickId;
use Prosper202\Click\ClickRetention;

/**
 * A click the edge sends in leaves the rows the click scripts leave for the
 * same visit, in every table a click is written to, its report rows
 * included. Each case is a visit made to dl.php or rtr.php over HTTP; its
 * rows are read and removed, the visit is sent as the edge would send it, and
 * the rows are read again. Only the ids differ.
 *
 * @group integration
 */
final class EdgeParityIntegrationTest extends TestCase
{
    use EdgeServed;

    private const OWNER = 5201;
    private const MASKED_OWNER = 5202;
    private const PUBLISHER = 5203;
    private const ASKING_OWNER = 5204;
    private const COOKIELESS_OWNER = 5205;
    private const PUBLIC = 100000;
    private const GRANT_ROLE = 5241;
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';
    private const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    private static int $edgeId = ClickId::EDGE_FIRST + 5_200_000;
    private static ?int $addedPermission = null;

    public static function setUpBeforeClass(): void
    {
        if (self::serve()) {
            self::seed();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
        }
        self::stopServing();
    }

    private static function cleanUp(): void
    {
        foreach (self::clickIds() as $id) {
            self::forget($id);
        }
        foreach ([
            '202_trackers' => 'tracker_id', '202_landing_pages' => 'landing_page_id', '202_aff_campaigns' => 'aff_campaign_id',
            '202_rotators' => 'id', '202_rotator_rules' => 'rotator_id', '202_rotator_rules_criteria' => 'rotator_id',
            '202_rotator_rules_redirects' => 'rule_id', '202_ppc_accounts' => 'ppc_account_id',
            '202_ppc_networks' => 'ppc_network_id', '202_ppc_network_variables' => 'ppc_network_id',
            '202_users_pref' => 'user_id', '202_user_role' => 'user_id', '202_publisher_grants' => 'user_id',
            '202_role_permission' => 'role_id', '202_roles' => 'role_id', '202_last_ips' => 'user_id',
            '202_identity_visitors' => 'user_id', '202_identity_signals' => 'user_id', '202_users' => 'user_id',
        ] as $table => $id) {
            self::q("DELETE FROM $table WHERE $id BETWEEN 5200 AND 5299");
        }
        if (self::$addedPermission !== null) {
            self::q('DELETE FROM 202_permissions WHERE permission_id = ' . self::$addedPermission);
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        // Other suites leave clicks with ids the counter has not given out yet.
        self::q('ALTER TABLE 202_clicks_counter AUTO_INCREMENT = ' . (1 + max(array_map(
            static fn (string $table): int => (int) self::one(
                "SELECT MAX(click_id) FROM $table WHERE click_id < " . ClickId::EDGE_FIRST
            ),
            ClickRetention::TABLES
        ))));
        foreach ([[self::OWNER, 'disabled'], [self::MASKED_OWNER, 'all'], [self::PUBLISHER, 'disabled']] as [$user, $privacy]) {
            self::user($user, 'America/New_York');
            self::row('202_users_pref', [
                'user_id' => $user, 'user_pref_privacy' => $privacy, 'user_keyword_searched_or_bidded' => 'searched',
            ]);
        }
        // The three switches apart: one asks for consent and keeps the address, one sets no cookie and does neither.
        foreach ([[self::ASKING_OWNER, 'disabled', 'disabled', 'all'], [self::COOKIELESS_OWNER, 'disabled', 'all', 'disabled']] as [$user, $masking, $cookies, $consent]) {
            self::user($user, 'America/New_York');
            self::row('202_users_pref', [
                'user_id' => $user, 'user_pref_privacy' => 'all', 'user_pref_privacy_masking' => $masking,
                'user_pref_privacy_cookies' => $cookies, 'user_pref_privacy_consent' => $consent,
                'user_keyword_searched_or_bidded' => 'searched',
            ]);
        }
        self::row('202_ppc_networks', [
            'ppc_network_id' => 5211, 'user_id' => self::OWNER, 'ppc_network_name' => 'edge source', 'ppc_network_time' => 1,
        ]);
        self::row('202_ppc_accounts', [
            'ppc_account_id' => 5212, 'user_id' => self::OWNER, 'ppc_network_id' => 5211,
            'ppc_account_name' => 'edge account', 'ppc_account_time' => 1,
        ]);
        foreach (['adset', 'placement'] as $variable) {
            self::row('202_ppc_network_variables', [
                'ppc_network_id' => 5211, 'name' => $variable, 'parameter' => $variable, 'placeholder' => '{' . $variable . '}',
            ]);
        }
        $campaigns = [
            [5221, self::OWNER, 0], [5222, self::OWNER, 1],
            [5223, self::MASKED_OWNER, 0], [5224, self::OWNER, 0],
            [5225, self::ASKING_OWNER, 0], [5226, self::COOKIELESS_OWNER, 0],
        ];
        foreach ($campaigns as [$id, $user, $cloaked]) {
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $id, 'aff_campaign_id_public' => $id + self::PUBLIC, 'user_id' => $user,
                'aff_network_id' => 0, 'aff_campaign_name' => "campaign $id",
                'aff_campaign_url' => "https://offer.example/$id?s=[[subid]]&k=[[t202kw]]", 'aff_campaign_payout' => '2.75',
                'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 1, 'aff_campaign_cloaking' => $cloaked,
            ]);
        }
        self::row('202_landing_pages', [
            'landing_page_id' => 5231, 'user_id' => self::OWNER, 'landing_page_id_public' => 5231 + self::PUBLIC,
            'aff_campaign_id' => 5221, 'landing_page_nickname' => 'page', 'landing_page_url' => 'https://shop.example/landing',
            'landing_page_type' => 0, 'landing_page_time' => 1,
        ]);
        self::row('202_rotators', [
            'id' => 5250, 'public_id' => 5250 + self::PUBLIC, 'user_id' => self::OWNER, 'name' => 'edge redirector',
            'default_campaign' => 5224, 'default_url' => '', 'default_lp' => 0,
        ]);
        foreach ([[5251, 'iOS', ['redirect_campaign' => 5221]], [5252, 'Linux', ['redirect_lp' => 5231]]] as $n => [$rule, $platform, $redirect]) {
            self::row('202_rotator_rules', [
                'id' => $rule, 'rotator_id' => 5250, 'rule_name' => $platform, 'splittest' => 0, 'status' => 1, 'position' => $n,
            ]);
            self::row('202_rotator_rules_criteria', [
                'rotator_id' => 5250, 'rule_id' => $rule, 'type' => 'platform', 'statement' => 'is', 'value' => $platform,
            ]);
            self::row('202_rotator_rules_redirects', [
                'id' => $rule + 10, 'rule_id' => $rule, 'weight' => '0', 'name' => '', ...$redirect,
            ]);
        }
        foreach ([
            [5261, self::OWNER, 5221, 5212, 0, 0, null], [5262, self::OWNER, 5222, 5212, 0, 1, null],
            [5263, self::MASKED_OWNER, 5223, 0, 0, 0, null], [5264, self::OWNER, 5221, 0, 0, 0, '4.50'],
            [5265, self::OWNER, 0, 5212, 5250, 0, null], [5266, self::ASKING_OWNER, 5225, 0, 0, 0, null],
            [5267, self::COOKIELESS_OWNER, 5226, 0, 0, 0, null],
        ] as [$id, $user, $campaign, $account, $rotator, $cloaked, $cpa]) {
            self::row('202_trackers', [
                'tracker_id' => $id, 'user_id' => $user, 'tracker_id_public' => $id + self::PUBLIC,
                'aff_campaign_id' => $campaign, 'text_ad_id' => 0, 'ppc_account_id' => $account, 'landing_page_id' => 0,
                'rotator_id' => $rotator, 'click_cpc' => $cpa === null ? 0.25 : null, 'click_cpa' => $cpa,
                'click_cloaking' => $cloaked, 'tracker_time' => 1,
            ]);
        }
        $grant = 'permission_description = ' . self::str(\Prosper202\Click\PublisherCredit::GRANT_PERMISSION);
        $permission = self::one("SELECT permission_id FROM 202_permissions WHERE $grant");
        if ($permission === null) {
            $permission = self::$addedPermission = self::insert("INSERT INTO 202_permissions SET $grant");
        }
        self::row('202_roles', ['role_id' => self::GRANT_ROLE, 'role_name' => 'edge grant test']);
        self::row('202_role_permission', ['role_id' => self::GRANT_ROLE, 'permission_id' => (int) $permission]);
        self::row('202_user_role', ['user_id' => self::OWNER, 'role_id' => self::GRANT_ROLE]);
        $publisherRole = \Prosper202\Click\PublisherCredit::PUBLISHER_ROLE_ID;
        self::q("INSERT IGNORE INTO 202_roles (role_id, role_name) VALUES ($publisherRole, 'Publisher')");
        self::q("UPDATE 202_users SET install_hash = 'edge-test' WHERE user_id IN (" . self::OWNER . ', ' . self::PUBLISHER . ')');
        self::q("UPDATE 202_users SET user_public_publisher_id = 'epub5203' WHERE user_id = " . self::PUBLISHER);
        self::row('202_user_role', ['user_id' => self::PUBLISHER, 'role_id' => $publisherRole]);
        self::row('202_publisher_grants', [
            'user_id' => self::OWNER, 'publisher_user_id' => self::PUBLISHER, 'granted_at' => 1,
        ]);
    }

    /** @return iterable<string, array{0: string, 1: int, 2: string, 3?: array<string, string>, 4?: string, 5?: string}> */
    public static function visits(): iterable
    {
        yield 'a plain direct link' => ['dl', 5261, ''];
        yield 'every parameter the link reads' => ['dl', 5261, '&c1=One&C2=two%20words&c3=3&c4=%C3%A9t%C3%A9'
            . '&t202kw=running%20shoes&utm_source=src&utm_medium=cpc&utm_campaign=Spring&utm_term=t&utm_content=c'
            . '&gclid=G1&gbraid=B1&wbraid=W1&msclkid=M1&fbclid=F1&ttclid=T1&adset=a%20set&placement=feed', [
                'accept-language' => 'en-GB,en;q=0.8', 'sec-fetch-dest' => 'document', 'sec-fetch-mode' => 'navigate',
                'sec-fetch-site' => 'cross-site', 'sec-ch-ua' => '"Chromium";v="120"', 'sec-ch-ua-platform' => '"Windows"',
                'x-requested-with' => 'com.example.app',
            ]];
        yield 'values longer than their columns' => ['dl', 5261, '&c1=' . str_repeat('c', 400) . '&t202kw=' . str_repeat('k', 400)
            . '&utm_source=' . str_repeat('u', 400) . '&gclid=' . str_repeat('G', 700) . '&adset=' . str_repeat('a', 400)];
        yield 'a searched keyword and a referer' => ['dl', 5261, '&t202kw=bid%20word', [
            'referer' => 'https://search.example/find?q=searched%20words&x=1',
        ]];
        yield 'a referer naming the page it came from' => ['dl', 5261, '&t202kw=k', [
            'referer' => 'https://frame.example/f?url=https%3A%2F%2Fpage.example%2Fa',
        ]];
        yield 'a cloaked campaign' => ['dl', 5262, '&t202kw=cloak'];
        yield 'an account that masks addresses' => ['dl', 5263, '&c1=masked'];
        yield 'an account that masks, IPv6' => ['dl', 5263, '&c1=masked6', [], self::CHROME, '2a00:1450:4001:81b::200e'];
        yield 'a CPA link' => ['dl', 5264, ''];
        yield 'a bot' => ['dl', 5261, '&t202kw=bot', ['user-agent' => self::GOOGLEBOT]];
        yield 'an agent the link names' => ['dl', 5261, '&ua=' . rawurlencode(self::IPHONE)];
        yield 'an AI agent' => ['dl', 5261, '', ['user-agent' => 'Mozilla/5.0 (compatible; ChatGPT-User/1.0; +https://openai.com/bot)']];
        yield 'an AI agent with a browser\'s user agent' => ['dl', 5261, '', ['signature-agent' => '"https://chatgpt.com"']];
        yield 'an AI agent through a redirector' => ['rtr', 5265, '', ['user-agent' => 'Mozilla/5.0 (compatible; Claude-Agent/1.0)']];
        yield 'a driven browser' => ['dl', 5261, '', ['user-agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/120.0.0.0 Safari/537.36']];
        yield 'an AI agent on an account that masks' => ['dl', 5263, '', ['user-agent' => 'Mozilla/5.0 (compatible; Google-Agent; +https://developers.google.com/x)']];
        yield 'an AI agent the link names' => ['dl', 5261, '&ua=' . rawurlencode('Mozilla/5.0 (compatible; ChatGPT-User/1.0; +https://openai.com/bot)')];
        yield 'a browser that refuses, on a repeat link' => ['rtr', 5265, '&lpr=1', ['sec-gpc' => '1']];
        yield 'a publisher\'s link' => ['dl', 5261, '&t202pubid=epub5203'];
        yield 'a visitor who refused' => ['dl', 5261, '&p202_consent=0', ['sec-gpc' => '1']];
        yield 'a visitor who consented' => ['dl', 5263, '&p202_consent=1'];
        yield 'an account that asks first, no answer' => ['dl', 5266, '&c1=asked'];
        yield 'an account that asks first, a yes' => ['dl', 5266, '&c1=yes&p202_consent=1'];
        yield 'an account that asks first, a no' => ['dl', 5266, '&c1=no&p202_consent=0'];
        yield 'an account that asks first, a yes beside the browser\'s refusal' => ['dl', 5266, '&c1=both&p202_consent=1', ['sec-gpc' => '1']];
        yield 'an account that sets no cookie' => ['dl', 5267, '&c1=cookieless'];
        yield 'an account that sets no cookie, a yes' => ['dl', 5267, '&c1=cookieless&p202_consent=1'];
        yield 'a signed customer id that does not verify' => ['dl', 5261, '&cust_id=c1&cust_sig=bad'];
        yield 'a redirector\'s rule to a campaign' => ['rtr', 5265, '&c1=r1&t202kw=rk&utm_source=rs&adset=x&gclid=G2', [
            'user-agent' => self::IPHONE,
        ]];
        yield 'a redirector\'s rule to a page' => ['rtr', 5265, '&C1=notread&c2=r2', [
            'user-agent' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/119.0.0.0 Safari/537.36',
        ]];
        yield 'a redirector\'s default' => ['rtr', 5265, '&c4=d'];
    }

    /**
     * @dataProvider visits
     * @param array<string, string> $headers
     */
    public function testAnEdgeClickLeavesTheRowsOfTheScriptsClick(
        string $script,
        int $tracker,
        string $query,
        array $headers = [],
        string $agent = self::CHROME,
        string $ip = '81.2.69.142'
    ): void {
        self::q('DELETE FROM 202_last_ips WHERE user_id BETWEEN 5200 AND 5299');
        $visitor = md5($query . $tracker);
        [$php, $path, $headers] = self::visit($script, $tracker, $query, $headers + ['user-agent' => $agent], $ip, $visitor);
        $expected = self::rowsOf($php);
        self::assertGreaterThanOrEqual(9, count($expected), 'the click\'s rows are read' . self::serverLog());
        self::assertArrayHasKey('202_dataengine', $expected, 'the click has a report row' . self::serverLog());
        $sent = self::asTheEdgeSendsIt($php, $script, $tracker, $path, $headers, $ip, $visitor);
        $lastIps = self::lastIps();
        self::forget($php);
        self::q('DELETE FROM 202_last_ips WHERE user_id BETWEEN 5200 AND 5299');

        self::assertSame(['stored'], self::statuses([$sent]), self::serverLog());
        $edge = self::rowsOf($sent['id']);
        self::assertSame('1', (string) ($edge['202_edge_clicks'][0]['finished'] ?? ''), self::serverLog());
        unset($edge['202_edge_clicks']);
        self::assertSame($expected, $edge, self::serverLog());
        self::assertSame($lastIps, self::lastIps(), 'the repeat check remembers the same');
        self::assertSame(['already_stored'], self::statuses([$sent]));
        $again = self::rowsOf($sent['id']);
        unset($again['202_edge_clicks']);
        self::assertSame($expected, $again, 'a batch sent again changes nothing');
    }

    /**
     * One visitor withdraws: their earlier click counts as refused, and their
     * cookie, still sent, names nobody until they say yes. An edge's clicks
     * leave what the scripts leave.
     */
    public function testAVisitorWhoWithdrawsIsForgottenAlike(): void
    {
        $rows = static function (string $visitor, bool $edge, bool $atOnce = false): array {
            self::q('DELETE FROM 202_last_ips WHERE user_id BETWEEN 5200 AND 5299');
            $ids = $batch = [];
            foreach (['&c1=before', '&c1=no&p202_consent=0', '&c1=after', '&c1=yes&p202_consent=1'] as $query) {
                [$click, $path, $headers] = self::visit('dl', 5261, $query, ['user-agent' => self::CHROME], '81.2.69.145', $edge ? null : $visitor);
                if ($edge) {
                    $sent = self::asTheEdgeSendsIt($click, 'dl', 5261, $path, $headers, '81.2.69.145', $visitor);
                    self::forget($click);
                    $batch[] = $sent;
                    if (!$atOnce) {
                        self::assertSame(['stored'], self::statuses([$sent]), self::serverLog());
                    }
                    $click = $sent['id'];
                }
                $ids[] = $click;
            }
            if ($atOnce) {
                self::assertSame(array_fill(0, 4, 'stored'), self::statuses($batch), self::serverLog());
            }
            $found = [];
            foreach ($ids as $id) {
                $signals = self::requireScratch()->query('SELECT o.signal_type, s.withdrawn_at IS NOT NULL AS withdrawn FROM 202_identity_observations AS o'
                    . ' LEFT JOIN 202_identity_signals AS s ON s.signal_type = o.signal_type AND s.signal_hash = o.signal_hash'
                    . " WHERE o.click_id = $id ORDER BY o.signal_type")->fetch_all(MYSQLI_ASSOC);
                $found[] = [
                    'refused' => (int) self::one("SELECT COUNT(*) FROM 202_click_consent_refusals WHERE click_id = $id"),
                    'state' => self::one("SELECT state FROM 202_click_consent_states WHERE click_id = $id"),
                    'signals' => $signals,
                ];
                self::forget($id);
            }

            return $found;
        };
        $scripts = $rows(str_repeat('1f', 16), false);
        self::assertSame([1, 1, 0, 0], array_column($scripts, 'refused'), self::serverLog());
        $edge = $rows(str_repeat('2e', 16), true);
        // On a yes the script gives the browser a new id, and an edge sends the one it was told of.
        self::assertCount(1, $scripts[3]['signals']);
        self::assertSame([], $edge[3]['signals'], 'the withdrawn id links nothing');
        $scripts[3]['signals'] = [];
        self::assertSame($scripts, $edge, self::serverLog());
        self::assertSame($scripts, $rows(str_repeat('3d', 16), true, true), 'the four in one batch: ' . self::serverLog());
    }

    /** The second visit from an address is filtered as a repeat by both. */
    public function testARepeatVisitIsFilteredAlike(): void
    {
        self::q('DELETE FROM 202_last_ips WHERE user_id BETWEEN 5200 AND 5299');
        $visitor = str_repeat('cd', 16);
        [$first] = self::visit('dl', 5261, '', ['user-agent' => self::CHROME], '81.2.69.143', $visitor);
        [$second, $path, $headers] = self::visit('dl', 5261, '&c1=again', ['user-agent' => self::CHROME], '81.2.69.143', $visitor);
        $expected = self::rowsOf($second);
        self::assertSame('1', $expected['202_clicks'][0]['click_filtered']);
        self::assertArrayHasKey('202_clicks_filter_reason', $expected);
        $sent = self::asTheEdgeSendsIt($second, 'dl', 5261, $path, $headers, '81.2.69.143', $visitor);
        self::forget($second);
        self::assertSame(['stored'], self::statuses([$sent]), self::serverLog());
        $edge = self::rowsOf($sent['id']);
        unset($edge['202_edge_clicks']);
        self::assertSame($expected, $edge);
        self::forget($first);
    }

    /** ?lpr= rewrites the visitor's last click: an edge re-click of an edge click leaves what rtr.php leaves. */
    public function testAReClickLeavesTheRowsOfTheScriptsReClick(): void
    {
        self::q('DELETE FROM 202_last_ips WHERE user_id BETWEEN 5200 AND 5299');
        $ip = '81.2.69.144';
        $visitor = str_repeat('ab', 16);
        $iphone = ['user-agent' => self::IPHONE];
        [$php, $path, $headers] = self::visit('rtr', 5265, '&c1=first&c2=kept', $iphone, $ip, $visitor);
        $first = self::asTheEdgeSendsIt($php, 'rtr', 5265, $path, $headers, $ip, $visitor);
        sleep(1);
        $chrome = ['user-agent' => self::CHROME];
        [$again, $path, $headers] = self::visit('rtr', 5265, '&lpr=1&c1=second', $chrome, $ip, $visitor);
        self::assertSame($php, $again, 'rtr.php re-clicked the click');
        $expected = self::rowsOf($php);
        self::assertCount(2, $expected['202_clicks']);
        $second = self::asTheEdgeSendsIt($php, 'rtr', 5265, $path, $headers, $ip, $visitor);
        $second = [
            'id' => $first['id'], 'reclick' => true,
            'destination' => str_replace("s={$second['id']}&", "s={$first['id']}&", $second['destination']),
        ] + $second;
        self::forget($php);
        self::q('DELETE FROM 202_last_ips WHERE user_id BETWEEN 5200 AND 5299');

        // The re-click is sent before its click: the click is stored first all the same.
        self::assertSame(['stored', 'stored'], self::statuses([$second, $first]), self::serverLog());
        $edge = self::rowsOf($first['id']);
        self::assertSame(['1', '1'], array_column($edge['202_edge_clicks'], 'finished'));
        unset($edge['202_edge_clicks']);
        self::assertSame($expected, $edge, self::serverLog());
        self::assertSame(['already_stored', 'already_stored'], self::statuses([$first, $second]));
        $edge = self::rowsOf($first['id']);
        unset($edge['202_edge_clicks']);
        self::assertSame($expected, $edge);
    }

    /**
     * @param array<string, string> $headers
     * @return array{int, string, array<string, string>} the click recorded, the path asked for and the headers sent
     */
    private static function visit(string $script, int $tracker, string $query, array $headers, string $ip, ?string $visitor): array
    {
        $before = self::clickIds();
        $path = "/tracking202/redirect/$script.php?t202id=" . ($tracker + self::PUBLIC) . $query;
        $sent = ["X-Forwarded-For: $ip"];
        foreach ($headers as $name => $value) {
            $sent[] = "$name: $value";
        }
        if ($visitor !== null) {
            $sent[] = "Cookie: p202vid=$visitor";
        }
        [$status, $answered] = self::request('GET', $path, $sent);
        self::assertSame(302, $status, $answered . self::serverLog());
        // The visitor is answered before the click is stored; the server takes one request at a time.
        self::request('GET', '/202-css/p202-chrome.css');
        $new = array_values(array_diff(self::clickIds(), $before));
        if ($new === []) {
            $new = [(int) self::one('SELECT click_id FROM 202_clicks WHERE user_id BETWEEN 5200 AND 5299'
                . ' ORDER BY click_time DESC, click_id DESC LIMIT 1')];
        }

        return [$new[0], $path, $headers];
    }

    /**
     * The visit as an edge that made the same choices sends it: what the
     * request said, and which record it was sent to.
     *
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private static function asTheEdgeSendsIt(
        int $clickId,
        string $script,
        int $tracker,
        string $path,
        array $headers,
        string $ip,
        ?string $visitor
    ): array {
        $row = self::requireScratch()->query('SELECT c.*, u.site_url_address, r.click_cloaking, ro.rule_id AS rtr_rule,'
            . ' ro.rule_redirect_id FROM 202_clicks c'
            . ' JOIN 202_clicks_site s ON s.click_id = c.click_id'
            . ' JOIN 202_site_urls u ON u.site_url_id = s.click_redirect_site_url_id'
            . ' JOIN 202_clicks_record r ON r.click_id = c.click_id'
            . " LEFT JOIN 202_clicks_rotator ro ON ro.click_id = c.click_id WHERE c.click_id = $clickId"
            . ' ORDER BY c.click_time DESC LIMIT 1')->fetch_assoc();
        $id = ++self::$edgeId;

        return [
            'id' => $id,
            'at' => (int) $row['click_time'],
            'entry' => $script === 'dl' ? 'direct' : 'redirector',
            'tracker' => $tracker + self::PUBLIC,
            'url' => self::$base . $path,
            'ip' => $ip,
            'headers' => $headers,
            'protocol' => 'HTTP/1.1',
            'campaign_id' => (int) $row['aff_campaign_id'],
            'cpc' => (string) $row['click_cpc'],
            'payout' => (string) $row['click_payout'],
            'destination' => str_replace("s=$clickId&", "s=$id&", $row['site_url_address']),
            'visitor_id' => $visitor,
        ] + ($script === 'dl' ? [] : [
            'landing_page_id' => (int) $row['landing_page_id'], 'rule_id' => (int) $row['rtr_rule'],
            'redirect_id' => (int) $row['rule_redirect_id'],
        ]) + ((int) $row['click_cloaking'] === 1 ? ['public_id' => '1' . str_pad((string) $id, 12, '0', STR_PAD_LEFT) . '123456'] : []);
    }

    /** @return list<int> */
    private static function clickIds(): array
    {
        $rows = self::requireScratch()
            ->query('SELECT DISTINCT click_id FROM 202_clicks WHERE user_id BETWEEN 5200 AND 5299')->fetch_all();

        return array_map(static fn (array $r): int => (int) $r[0], $rows);
    }

    /**
     * Every row that carries the click's id, by table, without the ids that
     * name the click or the row itself, and with the public id's own shape.
     *
     * @return array<string, list<array<string, string|null>>>
     */
    private static function rowsOf(int $clickId): array
    {
        $rows = [];
        foreach (ClickRetention::TABLES as $table) {
            $found = self::requireScratch()->query("SELECT * FROM $table WHERE click_id = $clickId")->fetch_all(MYSQLI_ASSOC);
            foreach ($found as $row) {
                $row = array_diff_key($row, array_flip(['click_id', 'id', 'cpa_tracker_id', 'recorded_at', 'created_at', 'stored_at', 'fingerprint']));
                foreach ($row as $column => $value) {
                    if ($column === 'click_id_public') {
                        $row[$column] = in_array((string) $value, ['', '0'], true) ? 'none' : 'public id';
                    } elseif ($value !== null && str_ends_with($column, '_site_url_id') && (int) $value !== 0) {
                        $address = (string) self::one('SELECT site_url_address FROM 202_site_urls WHERE site_url_id = ' . (int) $value);
                        $address = str_replace("s=$clickId&", 's=the click&', $address);
                        $row[$column] = (string) preg_replace('/pci=\d+/', 'pci=the public id', $address);
                    }
                }
                $rows[$table][] = $row;
            }
            if (isset($rows[$table])) {
                usort($rows[$table], static fn (array $a, array $b): int => json_encode($a) <=> json_encode($b));
            }
        }

        return $rows;
    }

    /** @return list<array<string, string|null>> */
    private static function lastIps(): array
    {
        return self::requireScratch()->query(
            'SELECT user_id, ip_id FROM 202_last_ips WHERE user_id BETWEEN 5200 AND 5299 ORDER BY user_id, ip_id'
        )->fetch_all(MYSQLI_ASSOC);
    }

    private static function forget(int $clickId): void
    {
        foreach (ClickRetention::TABLES as $table) {
            self::q("DELETE FROM $table WHERE click_id = $clickId");
        }
    }
}
