<?php

declare(strict_types=1);

namespace Tests\Edge;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Edge\EdgeConfig;
use Prosper202\Edge\EdgeKeys;
use Prosper202\Setup\TestAccount;
use Prosper202\Setup\TrackingCheck\TestFixtures;
use Tests\Support\ScratchDir;

/**
 * The configuration an edge redirects from: a change made on a Setup page,
 * through the API or in code is a new version seconds later, what the edge
 * then fetches sends visitors where dl.php and rtr.php do, and it carries
 * nothing an edge has no use for. How soon an edge serves it is the edge's
 * half, and is not tested here.
 *
 * @group integration
 */
final class EdgeConfigIntegrationTest extends TestCase
{
    use EdgeServed;

    private const OWNER = 5301;
    private const OTHER = 5302;
    private const PUBLIC = 100000;
    private const ROLE = 5341;
    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1';

    /** Written beside what the edge is given; none of it may reach it. */
    private const PRIVATE = [
        'pass' => 'private-pass-hash', 'email' => 'private@owner.example', 'install' => 'private-install-hash',
        'customer' => 'private-customer-key', 'ipqs' => 'private-ipqs-key', 'campaign' => 'private campaign name',
        'page' => 'private page name', 'redirector' => 'private redirector name', 'rule' => 'private rule name',
        'account' => 'private account name',
    ];

    private static string $sessions = '';
    private static string $apiKey = '';
    /** @var list<string>|null */
    private static ?array $versions = null;
    /** @var list<int> */
    private static array $addedPermissions = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::serve()) {
            return;
        }
        require_once dirname(__DIR__, 2) . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = $found instanceof \mysqli_result ? array_column($found->fetch_all(MYSQLI_ASSOC), 'version') : [];
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        self::$sessions = sys_get_temp_dir() . '/p202-edge-config-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            foreach (self::$addedPermissions as $permission) {
                self::q('DELETE FROM 202_permissions WHERE permission_id = ' . $permission);
            }
            self::q('DELETE FROM 202_version');
            foreach (self::$versions ?? [] as $version) {
                self::row('202_version', ['version' => $version]);
            }
            ScratchDir::remove(self::$sessions);
        }
        self::stopServing();
    }

    private static function cleanUp(): void
    {
        self::q('DELETE FROM 202_rotator_rules_criteria WHERE rule_id BETWEEN 5300 AND 5399');
        foreach ([
            '202_trackers' => 'user_id', '202_landing_pages' => 'user_id', '202_aff_campaigns' => 'user_id',
            '202_rotators' => 'user_id', '202_rotator_rules' => 'rotator_id', '202_rotator_rules_redirects' => 'rule_id',
            '202_ppc_accounts' => 'user_id', '202_users_pref' => 'user_id', '202_user_role' => 'user_id',
            '202_role_permission' => 'role_id', '202_roles' => 'role_id', '202_api_keys' => 'user_id', '202_users' => 'user_id',
        ] as $table => $id) {
            self::q("DELETE FROM $table WHERE $id BETWEEN 5300 AND 5399");
        }
    }

    private static function seed(): void
    {
        self::cleanUp();
        self::q('DELETE FROM 202_edge_config');
        self::q('DELETE FROM 202_edge_config_changes');
        foreach ([self::OWNER, self::OTHER] as $user) {
            self::user($user);
            self::row('202_users_pref', [
                'user_id' => $user, 'user_pref_privacy' => 'disabled', 'user_account_currency' => 'USD',
                'ipqs_api_key' => self::PRIVATE['ipqs'],
            ]);
            self::q('UPDATE 202_users SET user_pass = ' . self::str(self::PRIVATE['pass']) . ', user_email = ' . self::str(self::PRIVATE['email'])
                . ', install_hash = ' . self::str(self::PRIVATE['install']) . ', p202_customer_api_key = ' . self::str(self::PRIVATE['customer'])
                . ", user_public_publisher_id = 'pub$user' WHERE user_id = $user");
        }
        self::row('202_roles', ['role_id' => self::ROLE, 'role_name' => 'edge config test']);
        foreach (['access_to_setup_section', 'access_to_personal_settings', 'add_rotator'] as $name) {
            $permission = self::one("SELECT permission_id FROM 202_permissions WHERE permission_description = '$name'");
            if ($permission === null) {
                $permission = self::$addedPermissions[] = self::insert("INSERT INTO 202_permissions SET permission_description = '$name'");
            }
            self::row('202_role_permission', ['role_id' => self::ROLE, 'permission_id' => (int) $permission]);
        }
        self::row('202_user_role', ['user_id' => self::OWNER, 'role_id' => self::ROLE]);
        self::$apiKey = bin2hex(random_bytes(32));
        self::q('INSERT INTO 202_api_keys (user_id, api_key, scope, label, created_at) VALUES (' . self::OWNER . ', '
            . self::str(self::$apiKey) . ', NULL, NULL, ' . time() . ')');
        self::row('202_ppc_accounts', [
            'ppc_account_id' => 5312, 'user_id' => self::OWNER, 'ppc_network_id' => 5311,
            'ppc_account_name' => self::PRIVATE['account'], 'ppc_account_time' => 1,
        ]);
        foreach ([
            [5321, self::OWNER, ['aff_campaign_cloaking' => 0]],
            [5322, self::OWNER, ['aff_campaign_rotate' => 1, 'aff_campaign_url_2' => 'https://offer.example/5322b', 'aff_campaign_url_4' => 'https://offer.example/5322d', 'aff_campaign_cloaking' => 1]],
            [5323, self::OTHER, []],
            [5324, self::OWNER, ['aff_campaign_url_2' => 'https://offer.example/not-in-turn']],
            [5325, self::OWNER, []],
        ] as [$id, $user, $more]) {
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $id, 'aff_campaign_id_public' => $id + self::PUBLIC, 'user_id' => $user, 'aff_network_id' => 0,
                'aff_campaign_name' => self::PRIVATE['campaign'], 'aff_campaign_url' => "https://offer.example/$id",
                'aff_campaign_payout' => '2.75', 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 1, ...$more,
            ]);
        }
        foreach ([[5331, self::OWNER], [5332, self::OTHER], [5333, self::OWNER]] as [$id, $user]) {
            self::row('202_landing_pages', [
                'landing_page_id' => $id, 'user_id' => $user, 'landing_page_id_public' => $id + self::PUBLIC, 'aff_campaign_id' => 5321,
                'landing_page_nickname' => self::PRIVATE['page'], 'landing_page_url' => "https://shop.example/$id",
                'landing_page_type' => 0, 'landing_page_time' => 1,
            ]);
        }
        self::row('202_rotators', [
            'id' => 5350, 'public_id' => 5350 + self::PUBLIC, 'user_id' => self::OWNER, 'name' => self::PRIVATE['redirector'],
            'default_campaign' => 5324, 'default_url' => '', 'default_lp' => 0,
        ]);
        // Made in another order than they are tried in; 5353 is off, and 5354 leads to another user's campaign.
        foreach ([[5351, 'Windows', 2, 1, ['redirect_lp' => 5331]], [5352, 'iOS', 1, 1, ['redirect_campaign' => 5321]],
            [5353, 'iOS', 0, 0, ['redirect_url' => 'https://off.example/']], [5354, 'iOS', 0, 1, ['redirect_campaign' => 5323]]] as [$rule, $platform, $place, $on, $to]) {
            self::row('202_rotator_rules', [
                'id' => $rule, 'rotator_id' => 5350, 'rule_name' => self::PRIVATE['rule'], 'splittest' => 0, 'status' => $on, 'position' => $place,
            ]);
            self::row('202_rotator_rules_criteria', [
                'rotator_id' => 5350, 'rule_id' => $rule, 'type' => 'platform', 'statement' => 'is', 'value' => "Another, $platform",
            ]);
            self::row('202_rotator_rules_redirects', ['id' => $rule + 10, 'rule_id' => $rule, 'weight' => '0', 'name' => '', ...$to]);
        }
        foreach ([[5361, 5321, 0, -1], [5362, 5322, 0, -1], [5363, 5323, 0, -1], [5364, 0, 5350, -1], [5366, 5321, 0, 1]] as [$id, $campaign, $rotator, $cloaked]) {
            self::row('202_trackers', [
                'tracker_id' => $id, 'user_id' => self::OWNER, 'tracker_id_public' => $id + self::PUBLIC, 'aff_campaign_id' => $campaign,
                'text_ad_id' => 0, 'ppc_account_id' => 5312, 'landing_page_id' => 0, 'rotator_id' => $rotator, 'click_cpc' => 0.25,
                'click_cloaking' => $cloaked, 'tracker_time' => 1,
            ]);
        }
    }

    /** @return array{int, string, array<string, mixed>} status, headers, what is under data */
    private static function edge(string $path, array $headers = []): array
    {
        [$status, $head, $body] = self::request('GET', '/api/v3/edge/' . $path, ['Authorization: Bearer ' . self::$key, ...$headers]);
        if (stripos($head, 'content-encoding: gzip') !== false) {
            $body = (string) gzdecode($body);
        }

        return [$status, $head, (array) (json_decode($body, true)['data'] ?? [])];
    }

    private static function version(): string
    {
        [$status, , $data] = self::edge('config/version');
        self::assertSame(200, $status, self::serverLog());

        return (string) $data['version'];
    }

    private static function serverLog(): string
    {
        return ' ' . (string) file_get_contents(self::$log);
    }

    /** Lets the changes noted so far be old enough to publish. */
    private static function later(): void
    {
        self::q('UPDATE 202_edge_config_changes SET changed_at = changed_at - ' . EdgeConfig::GATHER);
    }

    private static function notes(): int
    {
        return (int) self::one('SELECT COUNT(*) FROM 202_edge_config_changes');
    }

    /** @return array<string, mixed>|null */
    private static function named(array $rows, int $id): ?array
    {
        $found = array_values(array_filter($rows, static fn (array $row): bool => $row['id'] === $id));

        return $found[0] ?? null;
    }

    public function testAnEditThroughTheApiIsPublishedOnceItsSecondsAreUp(): void
    {
        self::seed();
        $before = self::version();
        self::assertSame($before, self::version(), 'nothing changed');
        [, , $held] = self::edge('config');
        self::assertSame($before, $held['version']);
        self::assertSame(['https://offer.example/5321'], self::named($held['campaigns'], 5321)['urls']);

        foreach (['https://offer.example/first', 'https://offer.example/second'] as $url) {
            [$status, , $body] = self::request('PATCH', '/api/v3/campaigns/5321', [
                'Authorization: Bearer ' . self::$apiKey, 'Content-Type: application/json',
            ], (string) json_encode(['aff_campaign_url' => $url]));
            self::assertSame(200, $status, $body . self::serverLog());
        }
        self::assertSame($before, self::version(), 'edits are gathered');
        $wait = microtime(true) + EdgeConfig::GATHER + 1;
        do {
            usleep(200000);
            $after = self::version();
        } while ($after === $before && microtime(true) < $wait);
        self::assertNotSame($before, $after, 'the two edits were not published ' . EdgeConfig::GATHER . ' seconds after the first');
        [, , $now] = self::edge('config', ['If-None-Match: "' . $before . '"']);
        self::assertSame($after, $now['version']);
        self::assertSame(['https://offer.example/second'], self::named($now['campaigns'], 5321)['urls']);
        self::assertSame($after, self::version(), 'both edits are one version');
    }

    public function testWhatAPageSavesReachesTheEdgeAndThePageSaysHowSoon(): void
    {
        self::seed();
        $before = self::version();
        $html = $this->page('tracking202/setup/rotator.php', ['rotator_name' => 'Added in Setup', 'token' => 'SESSION']);
        self::assertSame('1', self::one("SELECT COUNT(*) FROM 202_rotators WHERE user_id = " . self::OWNER . " AND name = 'Added in Setup'"), substr(strip_tags($html), 0, 2000));
        self::assertGreaterThan(0, self::notes(), 'the page\'s writes were not noted');
        self::later();
        self::assertNotSame($before, self::version());

        $says = 'A change here can take about 15 seconds to reach your edge.';
        $pages = ['aff_campaigns', 'landing_pages', 'rotator', 'get_trackers', 'ppc_accounts'];
        foreach ($pages as $page) {
            self::assertSame(1, substr_count($this->page("tracking202/setup/$page.php"), $says), "$page.php does not say it once");
        }
        self::assertSame(1, substr_count($this->page('202-account/account.php'), $says), 'the privacy setting does not say it once');

        self::withoutAnEdge(function () use ($pages): void {
            foreach ([...array_map(static fn (string $p): string => "tracking202/setup/$p.php", $pages), '202-account/account.php'] as $page) {
                self::assertStringNotContainsString('your edge', $this->page($page), "$page speaks of an edge there is none of");
            }
        });
    }

    public function testAnEdgeSendsVisitorsWhereTheScriptsDo(): void
    {
        self::seed();
        [, , $snapshot] = self::edge('config');
        foreach ([['dl', 5361, ''], ['dl', 5362, ''], ['rtr', 5364, self::IPHONE], ['rtr', 5364, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'],
            ['rtr', 5364, 'Mozilla/5.0 (X11; Linux x86_64; rv:120.0) Gecko/20100101 Firefox/120.0']] as [$script, $tracker, $agent]) {
            [$status, $head] = self::request('GET', "/tracking202/redirect/$script.php?t202id=" . ($tracker + self::PUBLIC), [
                'X-Forwarded-For: 203.0.113.' . random_int(1, 250), 'User-Agent: ' . $agent,
            ]);
            self::assertSame(302, $status, $head . self::serverLog());
            preg_match('/^location: (\S+)/mi', $head, $m);
            [$urls, $cloaked] = self::choices($snapshot, $tracker + self::PUBLIC, $agent);
            if ($cloaked) {
                self::assertStringContainsString('/tracking202/redirect/cl.php', $m[1], "tracker $tracker");
            } else {
                self::assertContains(preg_replace('/\?.*/', '', $m[1]), $urls, "tracker $tracker for $agent");
            }
            self::assertNotSame([], $urls);
        }
        // Another user's campaign: dl.php has nowhere to send the visitor, and neither has the edge.
        self::assertNull(self::named($snapshot['trackers'], 5363 + self::PUBLIC));
        self::assertNotSame(302, self::request('GET', '/tracking202/redirect/dl.php?t202id=' . (5363 + self::PUBLIC))[0]);
        self::request('GET', '/202-css/p202-chrome.css');
        self::forgetClicks();
    }

    /**
     * What an edge reads out of the snapshot for a visitor.
     *
     * @return array{list<string>, bool} where they may be sent, and whether through the cloaked hop
     */
    private static function choices(array $snapshot, int $tracker, string $agent): array
    {
        $link = self::named($snapshot['trackers'], $tracker) ?? [];
        $campaign = static function (int $id) use ($snapshot): array {
            $found = self::named($snapshot['campaigns'], $id) ?? [];

            return [$found['urls'], $found['cloaked']];
        };
        if ($link['redirector_id'] === 0) {
            return [$campaign($link['campaign_id'])[0], $link['cloaked']];
        }
        $platform = str_contains($agent, 'iPhone') ? 'iOS' : (str_contains($agent, 'Windows') ? 'Windows' : 'Linux');
        $redirector = self::named($snapshot['redirectors'], $link['redirector_id']) ?? [];
        $to = $redirector['default'];
        foreach ($redirector['rules'] as $rule) {
            if (in_array($platform, $rule['criteria'][0]['values'], true)) {
                $to = $rule['redirects'][0];
                break;
            }
        }
        if ($to['landing_page_id'] > 0) {
            return [[self::named($snapshot['landing_pages'], $to['landing_page_id'])['url']], false];
        }

        return $to['campaign_id'] > 0 ? $campaign($to['campaign_id']) : [[$to['url']], false];
    }

    private static function forgetClicks(): void
    {
        $ids = self::$db->query('SELECT click_id FROM 202_clicks WHERE user_id = ' . self::OWNER);
        self::assertInstanceOf(\mysqli_result::class, $ids);
        foreach (array_column($ids->fetch_all(MYSQLI_ASSOC), 'click_id') as $id) {
            foreach (\Prosper202\Click\ClickRetention::TABLES as $table) {
                self::q("DELETE FROM $table WHERE click_id = " . (int) $id);
            }
        }
    }

    public function testTheSnapshotHoldsWhatRedirectsNeedAndNothingElse(): void
    {
        self::seed();
        [$status, $head, $data] = self::edge('config', ['Accept-Encoding: gzip']);
        self::assertSame(200, $status, self::serverLog());
        self::assertStringContainsStringIgnoringCase('content-encoding: gzip', $head);
        self::assertSame(self::edge('config')[2], $data, 'packed and not');
        self::assertSame(['version', 'published_at', 'install_id', 'accounts', 'trackers', 'redirectors', 'campaigns', 'landing_pages'], array_keys($data));
        $keys = [
            'accounts' => ['id', 'privacy', 'cookies', 'consent', 'visitor_cookie_days', 'dynamic_bid', 'keyword', 'referer', 'isp_rules', 'publisher_id'],
            'trackers' => ['id', 'account_id', 'campaign_id', 'redirector_id', 'traffic_source_account_id', 'cpc', 'cpa', 'cloaked'],
            'redirectors' => ['id', 'account_id', 'rules', 'default'],
            'campaigns' => ['id', 'account_id', 'urls', 'payout', 'cloaked', 'identity_signals'],
            'landing_pages' => ['id', 'account_id', 'url'],
        ];
        foreach ($keys as $list => $names) {
            self::assertNotSame([], $data[$list]);
            foreach ($data[$list] as $row) {
                self::assertSame($names, array_keys($row), $list);
            }
        }
        $text = (string) json_encode($data, JSON_UNESCAPED_SLASHES);
        $secrets = self::$db->query('SELECT secret_value FROM 202_deployment_secrets WHERE secret_name <> \'api_state_epoch\'');
        self::assertInstanceOf(\mysqli_result::class, $secrets);
        $private = [...self::PRIVATE, self::$apiKey, self::$key, 'https://off.example/', ...array_column($secrets->fetch_all(MYSQLI_ASSOC), 'secret_value')];
        foreach ($private as $value) {
            self::assertStringNotContainsString((string) $value, $text);
        }

        // What no link leads to stays here, another user's records among it.
        $ids = static fn (string $list): array => array_values(array_filter(array_column($data[$list], 'id'), static fn (int $id): bool => $id >= 5300 && $id < 5400));
        self::assertSame([self::OWNER], $ids('accounts'));
        self::assertSame([5321, 5322, 5324], $ids('campaigns'));
        self::assertSame([5331], $ids('landing_pages'));
        self::assertSame([5352, 5351], array_column((array) self::named($data['redirectors'], 5350)['rules'], 'id'), 'in the order they are tried');
        self::assertSame(
            [['type' => 'platform', 'statement' => 'is', 'values' => ['Another', 'iOS']]],
            self::named($data['redirectors'], 5350)['rules'][0]['criteria']
        );
        self::q("UPDATE 202_rotator_rules_criteria SET value = 'iOS, all' WHERE rule_id = 5352");
        self::assertSame(['ALL'], self::named(self::edge('config')[2]['redirectors'], 5350)['rules'][0]['criteria'][0]['values'], 'every visitor, however it is stored');
        self::assertSame(['https://offer.example/5322', 'https://offer.example/5322b', 'https://offer.example/5322d'], self::named($data['campaigns'], 5322)['urls']);
        self::assertSame(['https://offer.example/5324'], self::named($data['campaigns'], 5324)['urls']);
        self::assertSame([false, true, true], array_map(
            static fn (int $id): bool => self::named($data['trackers'], $id + self::PUBLIC)['cloaked'],
            [5361, 5362, 5366]
        ));

        // The stricter of the account's setting and the install's.
        self::q("UPDATE 202_users_pref SET user_pref_privacy = 'all' WHERE user_id = " . self::OWNER);
        self::assertSame('all', self::named(self::edge('config')[2]['accounts'], self::OWNER)['privacy']);
        self::q("UPDATE 202_users_pref SET user_pref_privacy = 'disabled' WHERE user_id = " . self::OWNER);
        // A database CI has just made has no user 1.
        $hasInstall = (int) self::one('SELECT COUNT(*) FROM 202_users_pref WHERE user_id = 1') > 0;
        if (!$hasInstall) {
            self::row('202_users_pref', ['user_id' => 1]);
        }
        self::q("UPDATE 202_users_pref SET user_pref_privacy = 'eu' WHERE user_id = 1");
        try {
            self::assertSame('eu', self::named(self::edge('config')[2]['accounts'], self::OWNER)['privacy']);
        } finally {
            self::q($hasInstall
                ? "UPDATE 202_users_pref SET user_pref_privacy = 'disabled' WHERE user_id = 1"
                : 'DELETE FROM 202_users_pref WHERE user_id = 1');
        }
    }

    public function testEachPrivacySwitchAndTheCookiesLifetimeReachTheEdge(): void
    {
        self::seed();
        $shown = static fn (): array => array_intersect_key(
            (array) self::named(self::edge('config')[2]['accounts'], self::OWNER),
            array_flip(['privacy', 'cookies', 'consent', 'visitor_cookie_days'])
        );
        self::q("UPDATE 202_users_pref SET user_pref_privacy = 'all', user_pref_privacy_masking = 'all', user_pref_privacy_cookies = 'disabled',"
            . " user_pref_privacy_consent = 'eu', user_pref_visitor_cookie_days = 30 WHERE user_id = " . self::OWNER);
        self::assertSame(['privacy' => 'all', 'cookies' => 'disabled', 'consent' => 'eu', 'visitor_cookie_days' => 30], $shown(), self::serverLog());
        // An older version wrote its one setting since: it is every purpose's.
        self::q("UPDATE 202_users_pref SET user_pref_privacy = 'disabled' WHERE user_id = " . self::OWNER);
        self::assertSame(['privacy' => 'disabled', 'cookies' => 'disabled', 'consent' => 'disabled', 'visitor_cookie_days' => 30], $shown());
    }

    /** The edge sends no consent cookie, so an account that reads everyone's is answered here. */
    public function testLinksOfAnAccountThatReadsEveryonesConsentCookiesAreLeftToTheInstall(): void
    {
        self::seed();
        self::q("UPDATE 202_users_pref SET user_pref_consent_signals = 'restricted' WHERE user_id = " . self::OWNER);
        self::assertNotNull(self::named(self::edge('config')[2]['trackers'], 5361 + self::PUBLIC));
        self::q("UPDATE 202_users_pref SET user_pref_consent_signals = 'all' WHERE user_id = " . self::OWNER);
        self::assertNotContains(self::OWNER, array_column(self::edge('config')[2]['trackers'], 'account_id'));
    }

    /** Only the install can sign a referral token. */
    public function testLinksThatCarryAReferralTokenAreLeftToTheInstall(): void
    {
        self::seed();
        $listed = static fn (): array => array_values(array_intersect(
            array_column(self::edge('config')[2]['trackers'], 'id'),
            array_map(static fn (int $id): int => $id + self::PUBLIC, [5361, 5362, 5364, 5366])
        ));
        $all = array_map(static fn (int $id): int => $id + self::PUBLIC, [5361, 5362, 5364, 5366]);
        self::q('INSERT INTO 202_referral_settings (user_id, emit_token, updated_at) VALUES (' . self::OWNER . ', 0, 1)');
        try {
            self::assertSame($all, $listed(), self::serverLog());
            self::q('UPDATE 202_referral_settings SET emit_token = 1 WHERE user_id = ' . self::OWNER);
            self::assertSame([], $listed());
        } finally {
            self::q('DELETE FROM 202_referral_settings WHERE user_id = ' . self::OWNER);
        }

        // One of a campaign's URLs asks for it: the link, and the redirect that leads there.
        self::q("UPDATE 202_aff_campaigns SET aff_campaign_url_4 = 'https://offer.example/x?r=[[T202REF]]' WHERE aff_campaign_id = 5322");
        self::q('UPDATE 202_rotator_rules_redirects SET redirect_campaign = 5322 WHERE id = 5362');
        self::q("UPDATE 202_landing_pages SET landing_page_url = 'https://shop.example/?r=[[t202ref]]' WHERE landing_page_id = 5331");
        self::q("UPDATE 202_rotators SET default_campaign = 0, default_url = 'https://off.example/?r=[[t202ref]]' WHERE id = 5350");
        $data = self::edge('config')[2];
        self::assertSame(array_values(array_diff($all, [5362 + self::PUBLIC])), $listed());
        $redirector = (array) self::named($data['redirectors'], 5350);
        self::assertNull($redirector['default']);
        self::assertSame([
            ['id' => 5362, 'weight' => 0, 'campaign_id' => 0, 'url' => null, 'landing_page_id' => 0],
            ['id' => 5361, 'weight' => 0, 'campaign_id' => 0, 'url' => null, 'landing_page_id' => 0],
        ], array_merge(...array_column($redirector['rules'], 'redirects')));
        self::assertNull(self::named($data['campaigns'], 5322));
        self::assertNull(self::named($data['landing_pages'], 5331));
    }

    /** An edge that answered it would hold the click back, and the check would find none. */
    public function testATrackingChecksOwnLinkIsLeftToTheInstall(): void
    {
        self::seed();
        $account = TestAccount::idFor(self::OWNER);
        try {
            $link = (new TestFixtures(self::$db))->trackerPublicId($account);
            self::assertSame((string) $account, self::one("SELECT user_id FROM 202_trackers WHERE tracker_id_public = $link"));
            [$status, , $data] = self::edge('config');
            self::assertSame(200, $status, self::serverLog());
            self::assertNull(self::named($data['trackers'], $link));
            self::assertNotNull(self::named($data['trackers'], 5361 + self::PUBLIC));
            foreach (['trackers', 'redirectors', 'campaigns', 'landing_pages'] as $list) {
                self::assertNotContains($account, array_column($data[$list], 'account_id'), $list);
            }
        } finally {
            foreach (['202_trackers', '202_aff_campaigns', '202_aff_networks'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $account");
            }
        }
    }

    public function testAVersionAlreadyHeldIsNotSentAgain(): void
    {
        self::seed();
        [, $head, $data] = self::edge('config');
        self::assertStringContainsStringIgnoringCase('etag: "' . $data['version'] . '"', $head);
        foreach (['"' . $data['version'] . '"', 'W/"' . $data['version'] . '"'] as $held) {
            [$status, , $body] = self::request('GET', '/api/v3/edge/config', ['Authorization: Bearer ' . self::$key, 'If-None-Match: ' . $held]);
            self::assertSame([304, ''], [$status, $body]);
        }
        self::assertSame(200, self::edge('config', ['If-None-Match: "x' . $data['version'] . '"'])[0]);
    }

    public function testOnlyTheEdgeReadsIt(): void
    {
        foreach (['config', 'config/version'] as $path) {
            foreach (['', self::$apiKey, EdgeKeys::PREFIX . str_repeat('0', 64)] as $key) {
                [$status, , $body] = self::request('GET', '/api/v3/edge/' . $path, $key === '' ? [] : ['Authorization: Bearer ' . $key]);
                self::assertContains($status, [401, 404], $body);
                self::assertStringNotContainsString('"version"', $body);
            }
            self::assertSame(404, self::request('POST', '/api/v3/edge/' . $path, ['Authorization: Bearer ' . self::$key], '{}')[0]);
        }
    }

    public function testAChangeNothingNotedIsFoundWhenTheTwoAreCompared(): void
    {
        self::seed();
        [, , $held] = self::edge('config');
        self::q("UPDATE 202_aff_campaigns SET aff_campaign_url = 'https://offer.example/by-hand' WHERE aff_campaign_id = 5321");
        self::assertSame(0, self::notes(), 'written round every seam');
        self::assertSame($held['version'], self::version(), 'not looked for on every request');
        self::q('UPDATE 202_edge_config SET checked_at = checked_at - ' . EdgeConfig::CHECK_EVERY);
        $after = self::version();
        self::assertNotSame($held['version'], $after);
        self::assertSame(['https://offer.example/by-hand'], self::named(self::edge('config')[2]['campaigns'], 5321)['urls']);
        self::q('UPDATE 202_edge_config SET checked_at = checked_at - ' . EdgeConfig::CHECK_EVERY);
        self::assertSame($after, self::version(), 'the same contents are the same version');
    }

    /** @return iterable<string, array{\Closure(\mysqli): void}> each way a statement reaches the server */
    public static function seams(): iterable
    {
        $sql = 'UPDATE 202_trackers SET click_cpc = 0.5 WHERE tracker_id = ';
        yield 'Connection' => [static function (\mysqli $db) use ($sql): void {
            $conn = new Connection($db);
            $stmt = $conn->prepareWrite($sql . '?');
            $conn->bind($stmt, 'i', [5361]);
            self::assertSame(1, $conn->executeUpdate($stmt), 'the count is the write\'s');
        }];
        yield '_mysqli_query()' => [static function (\mysqli $db) use ($sql): void {
            self::assertTrue(_mysqli_query($db, $sql . '5361'));
            self::assertSame(1, $db->affected_rows);
        }];
        foreach (['StatementHelpers' => \Api\V3\Support\StatementHelpers::class, 'MysqliStatements' => \Api\V3\Support\MysqliStatements::class] as $name => $trait) {
            yield $name => [static function (\mysqli $db) use ($trait, $sql): void {
                $holder = $trait === \Api\V3\Support\StatementHelpers::class
                    ? new class ($db) {
                        use \Api\V3\Support\StatementHelpers;

                        public function __construct(private readonly \mysqli $db)
                        {
                        }

                        public function write(string $sql): void
                        {
                            $this->execute($this->prepare($sql), 'write');
                        }
                    }
                    : new class ($db) {
                        use \Api\V3\Support\MysqliStatements;

                        public function __construct(private readonly \mysqli $db)
                        {
                        }

                        public function write(string $sql): void
                        {
                            $this->execute($this->prepare($sql), 'write');
                        }
                    };
                $holder->write($sql . '5361');
                self::assertSame('0.50000', self::one('SELECT click_cpc FROM 202_trackers WHERE tracker_id = 5361'));
            }];
        }
        yield 'the upgrade\'s runner' => [static function (\mysqli $db) use ($sql): void {
            require_once dirname(__DIR__, 2) . '/202-config/functions-upgrade.php';
            self::assertTrue(_upgrade_query_run($db, $sql . '5361', static fn () => null, static fn () => false));
        }];
    }

    /**
     * @dataProvider seams
     * @param \Closure(\mysqli): void $write
     */
    public function testEveryWayToTheServerNotesTheChange(\Closure $write): void
    {
        self::seed();
        $write(self::$db);
        self::assertSame(1, self::notes());

        self::seed();
        self::withoutAnEdge(static function () use ($write): void {
            $write(self::$db);
            self::assertSame(0, self::notes(), 'an install with no edge writes nothing for one');
        });
    }

    public function testAnInsertsIdIsStillTheInserts(): void
    {
        self::seed();
        self::assertTrue(_mysqli_query(self::$db, "INSERT INTO 202_rotators SET name = 'id', public_id = 1, user_id = " . self::OWNER));
        $id = (string) self::$db->insert_id;
        self::assertSame(self::one("SELECT id FROM 202_rotators WHERE name = 'id' AND user_id = " . self::OWNER), $id);
        self::assertSame(1, self::notes());
    }

    public function testAChangeTakenBackIsNotPublished(): void
    {
        self::seed();
        $before = self::version();
        $conn = new Connection(self::$db);
        try {
            $conn->transaction(static function () use ($conn): void {
                $conn->executeUpdate($conn->prepareWrite('DELETE FROM 202_trackers WHERE tracker_id = 5361'));
                self::assertSame(1, self::notes());
                throw new \DomainException('undone');
            });
        } catch (\DomainException) {
        }
        self::assertSame(0, self::notes());
        self::assertSame($before, self::version());
    }

    public function testNoReadAndNoOtherTablesWriteIsNoted(): void
    {
        self::seed();
        foreach ([
            'SELECT * FROM 202_trackers WHERE tracker_id = 5361',
            'UPDATE 202_users_pref SET user_pref_show = \'all\' WHERE user_id = ' . self::OWNER,
        ] as $sql) {
            self::assertNotFalse(_mysqli_query(self::$db, $sql));
        }
        self::assertSame(0, self::notes());
    }

    public function testTurningTheEdgeOffLeavesNothingPublished(): void
    {
        self::seed();
        self::version();
        self::assertTrue(_mysqli_query(self::$db, 'UPDATE 202_trackers SET click_cpc = 0.5 WHERE tracker_id = 5361'));
        try {
            (new EdgeKeys(new Connection(self::$db)))->revokeAll(time());
            self::assertSame(['0', '0'], [self::one('SELECT COUNT(*) FROM 202_edge_config'), self::one('SELECT COUNT(*) FROM 202_edge_config_changes')]);
        } finally {
            self::$key = (new EdgeKeys(new Connection(self::$db)))->issue(1, time())['key'];
        }
        self::assertSame(200, self::edge('config/version')[0]);
    }

    /** @param \Closure(): void $do */
    private static function withoutAnEdge(\Closure $do): void
    {
        (new EdgeKeys(new Connection(self::$db)))->revokeAll(time());
        try {
            $do();
        } finally {
            self::$key = (new EdgeKeys(new Connection(self::$db)))->issue(1, time())['key'];
        }
    }

    /** @param array<string, string> $post */
    private function page(string $page, array $post = []): string
    {
        $proc = proc_open(
            [
                PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED',
                '-d', 'log_errors=0', dirname(__DIR__) . '/Setup/fixtures/page-runner.php', $page,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [
                'P202_TEST_CONSTANTS' => '{}', 'P202_TEST_REPORT_USER' => (string) self::OWNER, 'P202_TEST_SESSION_DIR' => self::$sessions,
                'P202_TEST_GET' => '{}', 'P202_TEST_POST' => (string) json_encode((object) $post),
            ] + getenv()
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertNotSame(2, proc_close($proc), "the runner could not set up: $err");
        self::assertStringNotContainsString('Fatal error', $out . $err, $err);

        return $out;
    }
}
