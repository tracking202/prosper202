<?php

declare(strict_types=1);

namespace HotPath;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The accounts, links and pages the harness clicks on, and the requests it
 * makes. Everything here is made up: `.example` hosts, documentation and
 * GeoIP-test addresses, public resolvers, invented names. The same seed makes
 * the same requests.
 */
final class Traffic
{
    /** An account tracked in full; one that masks addresses; one under the EU setting whose postbacks need a token; a publisher. */
    private const OPEN = 101;
    private const PRIVATE = 102;
    private const GUARDED = 103;
    private const PUBLISHER = 104;
    private const PUBLIC = 100_000;

    /** What a click request may name: the public ids of the trackers, by the script that reads them. */
    public const DIRECT = ['plain' => 501, 'cloaked' => 502, 'cpa' => 503, 'rotating' => 504, 'private' => 505,
        'guarded' => 506, 'foreign' => 507, 'refusing' => 508, 'isp' => 509];
    public const REDIRECTOR = ['rules' => 521, 'split' => 522, 'cloaked' => 523, 'private' => 524, 'empty' => 525];
    public const PAGE = ['simple' => 531, 'advanced' => 532];
    public const LANDING = ['simple' => 301, 'cloaked' => 302, 'private' => 303, 'rotating' => 304];
    public const ADVANCED = ['advanced' => 311, 'private' => 312];
    public const OFFER = ['plain' => 201, 'cloaked' => 202, 'rotating' => 203, 'private' => 204, 'guarded' => 205];
    public const ROTATOR = ['rules' => 401, 'split' => 402];

    public static function publicId(int $id): int
    {
        return $id + self::PUBLIC;
    }

    public static function seed(\mysqli $db): void
    {
        $insert = static function (string $table, array ...$rows) use ($db): void {
            foreach ($rows as $row) {
                $values = array_map(static fn (mixed $v): string => match (true) {
                    $v === null => 'NULL',
                    is_string($v) => "'" . $db->real_escape_string($v) . "'",
                    default => (string) $v,
                }, $row);
                $db->query("INSERT INTO `$table` (`" . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', $values) . ')');
            }
        };
        $open = self::OPEN;
        $private = self::PRIVATE;
        foreach ([1 => 'UTC', $open => 'America/New_York', $private => 'Asia/Kolkata', self::GUARDED => 'Europe/Berlin',
            self::PUBLISHER => 'UTC'] as $id => $zone) {
            $insert('202_users', ['user_id' => $id, 'user_name' => "hp$id", 'user_pass' => 'x', 'user_email' => "hp$id@example.com",
                'user_dash_email' => '', 'user_timezone' => $zone, 'user_time_register' => 0, 'install_hash' => 'hot-path',
                'user_hash' => '', 'user_public_publisher_id' => "pub$id"]);
        }
        $pref = static fn (int $id, string $privacy, array $more = []): array => ['user_id' => $id, 'user_pref_privacy' => $privacy] + $more;
        $insert(
            '202_users_pref',
            $pref(1, 'disabled'),
            $pref($open, 'disabled', ['user_pref_dynamic_bid' => 1, 'user_pref_same_ip_fallback' => 1]),
            $pref($private, 'all', ['user_keyword_searched_or_bidded' => 'bidded', 'user_pref_referer_data' => 't202ref',
                'user_pref_same_ip_fallback' => 1]),
            $pref(self::GUARDED, 'eu', ['maxmind_isp' => 1]),
            $pref(self::PUBLISHER, 'disabled'),
        );
        foreach ([$open, $private] as $id) {
            $insert('202_postback_auth', ['user_id' => $id, 'auth_mode' => 'off', 'updated_at' => EPOCH]);
        }
        // The publisher the open account's role may credit.
        $db->query("INSERT IGNORE INTO 202_permissions (permission_description) VALUES ('add_users')");
        $db->query("INSERT IGNORE INTO 202_roles (role_id, role_name) VALUES (6, 'Publisher'), (90, 'hot path owner')");
        $db->query('INSERT INTO 202_role_permission (role_id, permission_id) SELECT 90, permission_id FROM 202_permissions'
            . " WHERE permission_description = 'add_users'");
        $insert('202_user_role', ['user_id' => $open, 'role_id' => 90], ['user_id' => self::PUBLISHER, 'role_id' => 6]);
        // A base from before the grants credits by the role alone.
        if ($db->query("SHOW TABLES LIKE '202\\_publisher\\_grants'")->num_rows === 1) {
            $insert('202_publisher_grants', ['user_id' => $open, 'publisher_user_id' => self::PUBLISHER, 'granted_at' => EPOCH]);
        }

        $insert('202_aff_networks', ['aff_network_id' => 51, 'user_id' => $open, 'aff_network_name' => 'network', 'aff_network_time' => 1]);
        $tokens = '&k=[[t202kw]]&c=[[c1]]-[[c2]]&g=[[gclid]]&u=[[utm_source]]&co=[[country_code]]&p=[[payout]]&b=[[cpc]]&t=[[timestamp]]&pub=[[t202pubid]]';
        $campaign = static fn (int $id, int $user, string $query, array $more = []): array => $more + [
            'aff_campaign_id' => $id, 'aff_campaign_id_public' => self::publicId($id), 'user_id' => $user, 'aff_network_id' => 51,
            'aff_campaign_name' => "Offer <$id> & \"co\"", 'aff_campaign_url' => "https://offer.example/$id?s=[[subid]]$query",
            'aff_campaign_payout' => '2.75', 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => 1];
        $insert(
            '202_aff_campaigns',
            $campaign(201, $open, $tokens, ['payout_mode' => 'accumulate']),
            $campaign(202, $open, '#part', ['aff_campaign_cloaking' => 1]),
            $campaign(203, $open, '', ['aff_campaign_rotate' => 1, 'aff_campaign_url_2' => 'https://offer.example/203b?s=[[subid]]',
                'aff_campaign_url_3' => 'https://offer.example/203c']),
            $campaign(204, $private, $tokens),
            $campaign(205, self::GUARDED, ''),
            $campaign(206, $open, '', ['identity_signals' => 0]),
        );
        $page = static fn (int $id, int $user, int $offer, int $type): array => ['landing_page_id' => $id, 'user_id' => $user,
            'landing_page_id_public' => self::publicId($id), 'aff_campaign_id' => $offer, 'landing_page_nickname' => "page $id",
            'landing_page_url' => "https://shop.example/$id?s=[[subid]]", 'landing_page_type' => $type, 'landing_page_time' => 1];
        $insert('202_landing_pages', $page(301, $open, 201, 0), $page(302, $open, 202, 0), $page(303, $private, 204, 0),
            $page(304, $open, 203, 0), $page(311, $open, 0, 1), $page(312, $private, 0, 1));
        $insert('202_text_ads', ['text_ad_id' => 61, 'user_id' => $open, 'aff_campaign_id' => 201, 'landing_page_id' => 0,
            'text_ad_name' => 'ad', 'text_ad_headline' => 'h', 'text_ad_description' => 'd', 'text_ad_display_url' => 'u', 'text_ad_time' => 1]);
        $insert('202_ppc_networks', ['ppc_network_id' => 71, 'user_id' => $open, 'ppc_network_name' => 'source', 'ppc_network_time' => 1],
            ['ppc_network_id' => 72, 'user_id' => $private, 'ppc_network_name' => 'source', 'ppc_network_time' => 1]);
        $account = static fn (int $id, int $user, int $network): array => ['ppc_account_id' => $id, 'user_id' => $user,
            'ppc_network_id' => $network, 'ppc_account_name' => "account $id", 'ppc_account_time' => 1];
        // The last is the open account's under the private account's source.
        $insert('202_ppc_accounts', $account(81, $open, 71), $account(82, $private, 72), $account(83, $open, 72));
        foreach (['adset', 'placement'] as $name) {
            $insert('202_ppc_network_variables', ['ppc_network_id' => 71, 'name' => $name, 'parameter' => $name, 'placeholder' => "{{$name}}"]);
        }
        // An image, an iframe and a script pixel, and a postback to an address no postback may go to.
        foreach ([1 => 'https://px.example/i?c=[[subid]]&k=[[t202kw]]&r=[[random]]', 2 => 'https://px.example/f?c=[[c1]]&t=[[transactionid]]',
            3 => 'https://px.example/s.js?p=[[payout]]', 4 => 'http://127.0.0.1:9/postback?c=[[subid]]'] as $type => $code) {
            $insert('202_ppc_account_pixels', ['pixel_code' => $code, 'pixel_type_id' => $type, 'ppc_account_id' => 81]);
        }
        $insert('202_rotators',
            ['id' => 401, 'public_id' => self::publicId(401), 'user_id' => $open, 'name' => 'rules', 'default_campaign' => 203],
            ['id' => 402, 'public_id' => self::publicId(402), 'user_id' => $open, 'name' => 'split', 'default_url' => 'https://default.example/?s=[[subid]]'],
            ['id' => 403, 'public_id' => self::publicId(403), 'user_id' => $open, 'name' => 'cloaked', 'default_campaign' => 202],
            ['id' => 404, 'public_id' => self::publicId(404), 'user_id' => $private, 'name' => 'private', 'default_lp' => 303],
            ['id' => 405, 'public_id' => self::publicId(405), 'user_id' => $open, 'name' => 'empty']);
        $rule = static function (int $id, int $rotator, array $criteria, array ...$redirects) use ($insert): void {
            $insert('202_rotator_rules', ['id' => $id, 'rotator_id' => $rotator, 'rule_name' => "rule $id",
                'splittest' => count($redirects) > 1 ? 1 : 0, 'status' => 1, 'position' => $id]);
            foreach ($criteria as [$type, $statement, $value]) {
                $insert('202_rotator_rules_criteria', ['rotator_id' => $rotator, 'rule_id' => $id, 'type' => $type,
                    'statement' => $statement, 'value' => $value]);
            }
            foreach ($redirects as $redirect) {
                $insert('202_rotator_rules_redirects', $redirect + ['rule_id' => $id, 'name' => '', 'weight' => '0']);
            }
        };
        $rule(411, 401, [['platform', 'is', 'iOS']], ['redirect_campaign' => 201]);
        $rule(412, 401, [['platform', 'is', 'Linux']], ['redirect_lp' => 301]);
        $rule(413, 401, [['country', 'is', 'United Kingdom(GB)'], ['browser', 'is', 'Chrome']], ['redirect_url' => 'https://gb.example/?s=[[subid]]']);
        $rule(414, 402, [['visitor', 'is', 'unique']], ['redirect_campaign' => 201, 'weight' => '50'],
            ['redirect_campaign' => 202, 'weight' => '30'], ['redirect_lp' => 301, 'weight' => '20']);
        $tracker = static fn (int $id, int $user, int $offer, int $source, array $more = []): array => $more + [
            'tracker_id' => $id, 'user_id' => $user, 'tracker_id_public' => self::publicId($id), 'aff_campaign_id' => $offer,
            'text_ad_id' => 0, 'ppc_account_id' => $source, 'landing_page_id' => 0, 'rotator_id' => 0, 'click_cpc' => '0.25',
            'click_cloaking' => 0, 'tracker_time' => 1];
        $insert(
            '202_trackers',
            $tracker(501, $open, 201, 81, ['text_ad_id' => 61]),
            $tracker(502, $open, 202, 81, ['click_cloaking' => 1]),
            $tracker(503, $open, 201, 0, ['click_cpc' => null, 'click_cpa' => '4.5']),
            $tracker(504, $open, 203, 83),
            $tracker(505, $private, 204, 82),
            $tracker(506, self::GUARDED, 205, 0),
            $tracker(507, $open, 204, 82),
            $tracker(508, $open, 206, 81),
            $tracker(509, self::GUARDED, 205, 0, ['click_cloaking' => 1]),
            $tracker(521, $open, 0, 81, ['rotator_id' => 401]),
            $tracker(522, $open, 0, 81, ['rotator_id' => 402]),
            $tracker(523, $open, 0, 0, ['rotator_id' => 403]),
            $tracker(524, $private, 0, 82, ['rotator_id' => 404]),
            $tracker(525, $open, 0, 0, ['rotator_id' => 405]),
            $tracker(531, $open, 201, 81, ['landing_page_id' => 301]),
            $tracker(532, $open, 0, 81, ['landing_page_id' => 311]),
        );
        $db->query('ALTER TABLE 202_clicks_counter AUTO_INCREMENT = ' . FIRST_CLICK_ID);
    }

    private const AGENTS = [
        'chrome' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        'iphone' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1',
        'linux' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/119.0.0.0 Safari/537.36',
        'android' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/121.0.0.0 Mobile Safari/537.36',
        'firefox' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:121.0) Gecko/20100101 Firefox/121.0',
        'bot' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
        'curl' => 'curl/8.5.0',
        'quote' => "it's\\a \"UA\"' OR '1'='1",
        'none' => '',
    ];

    /** Documentation ranges, MaxMind's test addresses, public resolvers, and two that are no address. */
    private const ADDRESSES = ['81.2.69.142', '81.2.69.160', '2.125.160.216', '216.160.83.56', '89.160.20.112', '175.16.199.1',
        '2001:218::1', '2a02:d280::1', '8.8.8.8', '9.9.9.9', '1.1.1.1', '198.51.100.7', '203.0.113.9', '2001:db8::1', '10.0.0.5',
        'not-an-address', "8.8.8.8' OR 1=1"];

    /** What a visitor, a broken template or an attacker puts in a parameter, as it is in the URL. */
    private const HOSTILE = [
        '%27+OR+1%3D1+--+', '%27%3B+DROP+TABLE+202_clicks%3B--', '%22%3E%3Cscript%3Ealert(1)%3C%2Fscript%3E', '%5C%27', '%5C', "O'Brien",
        '%00', 'a%00b', '%FF%FE', '%F0%9F%98%80', '%C3%A9t%C3%A9', '%2520', 'two%2520words', '%0D%0ALocation:%20https://evil.example', '{keyword}',
        '%5B%5Bsubid%5D%5D', '', '+', '0', '-5', '1e3', '0x1F', '123abc', '+42', '1.5', '99999999999999999999', '%25s%25n', 'NULL', 'true',
        '%E2%80%AE', '..%2F..%2Fetc%2Fpasswd', '%24%7B7*7%7D', '%60id%60',
    ];

    private const KEYWORDS = ['running+shoes', 'RUNNING+shoes', 'running+shoes+', 'cheap%20flights', 'r%C3%A9sum%C3%A9', 'a%26b', '100%25+wool'];
    private const WORDS = ['One', 'one', 'two', 'spring', 'feed', 'Summer%20Sale', 'x-1', 'v2'];
    private const REFERERS = ['', '', 'https://search.example/find?q=searched+words&x=1', 'https://frame.example/f?url=https%3A%2F%2Fpage.example%2Fa',
        'https://news.example/a?t202kw=fromreferer', 'https://shop.example/301?t202id=100531&c1=lp', 'not a url', 'https://q.example/?q=%27', '//'];

    /** The requests a run is made of, by weight. Each names the method below that builds it. */
    public const MIX = [
        'dl.php' => 27, 'rtr.php' => 13, 'record_simple.php' => 9, 'record_adv.php' => 7, 'record.php' => 2, 'pt.php' => 2, 'lp.php' => 5,
        'lpc.php' => 2, 'off.php' => 8, 'offrtr.php' => 3, 'pci.php' => 3, 'cl.php' => 3, 'gpb.php' => 9, 'gpx.php' => 8, 'upx.php' => 6,
        'pb.php' => 4, 'px.php' => 3,
    ];

    private Randomizer $dice;

    /** @var list<string> */
    private array $deck = [];

    public function __construct(int $seed)
    {
        $this->dice = new Randomizer(new Mt19937($seed));
        foreach (self::MIX as $script => $weight) {
            array_push($this->deck, ...array_fill(0, $weight, $script));
        }
    }

    private function chance(int $percent): bool
    {
        return $this->dice->getInt(1, 100) <= $percent;
    }

    private function pick(array $from): mixed
    {
        return $from[$this->dice->pickArrayKeys($from, 1)[0]];
    }

    /** How far the clock moves before the next request: mostly seconds, now and then past a repeat or cookie window. */
    public function step(): int
    {
        $roll = $this->dice->getInt(1, 1000);

        return match (true) {
            $roll <= 700 => $this->dice->getInt(0, 2),
            $roll <= 950 => $this->dice->getInt(3, 600),
            $roll <= 996 => $this->dice->getInt(600, 7200),
            default => $this->dice->getInt(80_000, 100_000),
        };
    }

    /**
     * The next request. `{click:N}` and `{pci:N}` in it stand for the Nth
     * click recorded so far (from 1) and its public id, which each tree fills
     * in with its own.
     *
     * @return array{script: string, method: string, target: string, headers: array<string, string>, body: string, visitor: int}
     */
    public function next(int $clicks, ?string $script = null): array
    {
        $script ??= $this->pick($this->deck);
        $visitor = $this->dice->getInt(1, 60);
        // A visitor keeps an address and a browser, so the same one comes back.
        $face = new Randomizer(new Mt19937($visitor));
        $headers = [
            'User-Agent' => array_values(self::AGENTS)[min($face->getInt(0, 13), $face->getInt(0, 8))],
            'X-Forwarded-For' => self::ADDRESSES[min($face->getInt(0, 40), $face->getInt(0, count(self::ADDRESSES) - 1))],
        ];
        if ($headers['User-Agent'] === '') {
            unset($headers['User-Agent']);
        }
        if (($referer = $this->pick(self::REFERERS)) !== '') {
            $headers['Referer'] = $referer;
        }
        $rare = [
            'Accept-Language' => 'en-GB,en;q=0.8', 'Sec-GPC' => '1', 'X-Forwarded-Proto' => 'https', 'Sec-Fetch-Dest' => 'document',
            'Sec-Fetch-Mode' => 'navigate', 'Sec-CH-UA-Platform' => '"Windows"', 'X-Requested-With' => 'com.example.app',
        ];
        foreach ($rare as $name => $value) {
            if ($this->chance(8)) {
                $headers[$name] = $value;
            }
        }
        $method = 'GET';
        if ($this->chance(3)) {
            $headers[$this->pick(['Sec-Purpose', 'Purpose', 'X-Purpose', 'X-moz'])] = $this->pick(['prefetch', 'prefetch;prerender', 'preview']);
        } elseif ($this->chance(1)) {
            $method = 'HEAD';
        }
        $click = $clicks === 0 ? '0' : '{click:' . $this->recent($clicks) . '}';
        $pci = $clicks === 0 ? '0' : '{pci:' . $this->recent($clicks) . '}';
        $body = '';
        $query = match ($script) {
            'dl.php' => ['t202id=' . $this->id(self::DIRECT), ...$this->clickValues()],
            'rtr.php' => ['t202id=' . $this->id(self::REDIRECTOR), ...$this->clickValues(), ...($this->chance(20) ? ['lpr=1'] : [])],
            'pt.php' => ['t202id=' . $this->id(self::PAGE + self::DIRECT), ...$this->clickValues(),
                ...($this->chance(50) ? ['lpurl=https%3A%2F%2Fshop.example%2F301%3Fx%3D1'] : [])],
            'record_simple.php' => ['lpip=' . $this->id(self::LANDING), ...$this->pageValues()],
            'record_adv.php' => ['lpip=' . $this->id(self::ADVANCED), ...$this->pageValues()],
            'record.php' => ['lpip=' . $this->id(self::LANDING + self::ADVANCED), ...$this->pageValues()],
            'lp.php', 'lpc.php' => ['lpip=' . $this->id(self::LANDING), ...$this->some(['p202lpid=' . $this->hex($visitor), 'c1=over', 'p202_consent=0'], 25)],
            'off.php' => ['acip=' . $this->id(self::OFFER), ...($this->chance(60) ? ["pci=$pci"] : []), ...$this->some(['c1=over', 'gclid=late'], 20)],
            'offrtr.php' => ['rpi=' . $this->id(self::ROTATOR)],
            'pci.php' => ['pci=' . $this->or($pci)],
            'cl.php' => ['pci=' . $this->or($pci), ...($this->chance(30) ? ['202vars=' . rawurlencode(base64_encode('c1=x&gclid=y'))] : [])],
            'pb.php' => ['acip=' . $this->id(self::OFFER), 'subid=' . $this->or($click), ...$this->conversionValues()],
            'px.php' => ['acip=' . $this->id(self::OFFER), ...$this->conversionValues()],
            'gpb.php' => [...$this->named($click), ...$this->conversionValues()],
            'gpx.php', 'upx.php' => [...($this->chance(75) ? $this->named($click) : []),
                ...($this->chance(30) ? ['cid=' . $this->pick(self::OFFER)] : []), ...$this->conversionValues()],
        };
        if ($script === 'gpb.php' && $method === 'GET' && $this->chance(25)) {
            $method = 'POST';
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $body = implode('&', $query);
            $query = $this->chance(30) ? ['amount=9'] : [];
        }
        $directory = str_starts_with($script, 'record') || preg_match('/^(gp|up|p[bx]\.)/', $script) ? 'static' : 'redirect';

        return ['script' => $script, 'method' => $method, 'target' => "/tracking202/$directory/$script" . ($query === [] ? '' : '?' . implode('&', $query)),
            'headers' => $headers, 'body' => $body, 'visitor' => $visitor];
    }

    /** Mostly one of the latest clicks, sometimes any. */
    private function recent(int $clicks): int
    {
        return $this->chance(70) ? $this->dice->getInt(max(1, $clicks - 30), $clicks) : $this->dice->getInt(1, $clicks);
    }

    /** A record's public id; one in 14 is one no record has, or no id at all. */
    private function id(array $ids): string
    {
        return $this->chance(93) ? (string) self::publicId($this->pick($ids)) : $this->or('999999999');
    }

    private function or(string $good): string
    {
        return $this->chance(93) ? $good : rawurlencode(rawurldecode($this->pick(self::HOSTILE)));
    }

    /** What names the visitor's page: the same visitor sends the same one. */
    private function hex(int $visitor): string
    {
        return md5("visitor $visitor");
    }

    /** @param list<string> $of @return list<string> */
    private function some(array $of, int $percent): array
    {
        return array_values(array_filter($of, fn (string $_): bool => $this->chance($percent)));
    }

    private function value(array $usual): string
    {
        return match (true) {
            $this->chance(80) => $this->pick($usual),
            $this->chance(85) => $this->pick(self::HOSTILE),
            default => str_repeat('w', $this->pick([255, 350, 351, 700])),
        };
    }

    /** @return list<string> */
    private function clickValues(): array
    {
        $values = [];
        foreach (['t202kw', 'c1', 'c2', 'c3', 'c4', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'adset', 'placement'] as $name) {
            if ($this->chance(30)) {
                $values[] = ($this->chance(10) ? strtoupper($name) : $name) . ($this->chance(3) ? '[]' : '') . '='
                    . $this->value($name === 't202kw' ? self::KEYWORDS : self::WORDS);
            }
        }
        foreach (['gclid', 'gbraid', 'wbraid', 'msclkid', 'fbclid', 'ttclid', 'oppref'] as $name) {
            if ($this->chance(9)) {
                $values[] = "$name=" . $this->value(['ID' . $this->dice->getInt(1, 200)]);
            }
        }

        return [...$values, ...$this->some([
            't202b=' . $this->value(['0.10', '1.25', '.5']), 't202ref=' . $this->value(['https%3A%2F%2Fref.example%2F']), 'p202_consent=0', 'p202_consent=1',
            'p202_consent=yes', 't202pubid=pub104', 't202pubid=nobody', 'ua=' . rawurlencode(self::AGENTS['iphone']), 'cust_id=c1&cust_sig=bad',
            'keyword=other', 'unknown=' . $this->value(self::WORDS), 'p202lpid=' . $this->hex($this->dice->getInt(1, 60)),
        ], 6)];
    }

    /** @return list<string> */
    private function pageValues(): array
    {
        return [...($this->chance(60) ? ['t202id=' . $this->id(self::DIRECT + self::PAGE)] : []), ...$this->clickValues(),
            ...$this->some(['referer=https%3A%2F%2Fsearch.example%2F%3Fq%3Dfrom%2520page', 'p202lpid=' . $this->hex($this->dice->getInt(1, 60))], 50)];
    }

    /** @return list<string> how a conversion names its click */
    private function named(string $click): array
    {
        return match ($this->dice->getInt(1, 12)) {
            1 => ['sid=' . $click],
            2 => ['subid=' . $this->pick(self::HOSTILE)],
            3 => ['gclid=ID' . $this->dice->getInt(1, 200)],
            4 => ["subid=&sid=$click"],
            5 => ["subid[]=$click"],
            default => ["subid=$click"],
        };
    }

    /** @return list<string> */
    private function conversionValues(): array
    {
        $values = [];
        if ($this->chance(60)) {
            // Few enough ids that one comes back, with the same amount or another.
            $values[] = $this->pick(['t202txid', 'txid', 'order_id', 'oid']) . '=' . $this->value(array_map(static fn (int $n): string => "TX$n", range(1, 150)));
        }
        if ($this->chance(50)) {
            $values[] = 'amount=' . $this->value(['5', '5.00', '12.345', '1e2', '-3', '0', '999999999']);
        }

        return [...$values, ...$this->some([
            'cust=' . $this->value(['alice', 'bob', 'Alice']), 'sku=S1&qty=2&unit_price=1.5&product_name=Thing', 'product_id=P1&qty=0', 'status=reversed',
            'reversal_id=R' . $this->dice->getInt(1, 20), 'event=lead', 'p202_consent=0', 'p202_token=wrong', 'utm_source=late',
        ], 9)];
    }
}
