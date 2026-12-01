<?php

declare(strict_types=1);

namespace Tests\Click;

use PHPUnit\Framework\TestCase;

/**
 * ROTATOR-24 and ROTATOR-25 (documentation/invariants/rotator.md), through
 * the real redirect scripts served by `php -S` over the scratch database (the
 * 202-config.php the integration job writes).
 *
 * Every click on a redirector gets exactly one outcome: the redirect of the
 * first active rule that matches and has a destination the account can send
 * it to, else the default, else (rtr.php) a 404 with no click recorded.
 * Decided for every list of up to two rules drawn from five kinds (inactive,
 * matching with a destination, not matching, matching with only another
 * account's campaign, matching with no destination), with a default and
 * without: 62 redirectors, each asked through rtr.php and offrtr.php.
 * offrtr.php answered 200 with an empty page where rtr.php answers 404.
 *
 * @group integration
 */
final class RedirectorRoutesEveryClickServedIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const OWNER = 5701;
    private const OTHER = 5702;
    private const OWN_CAMPAIGN = 57001;
    private const OTHER_CAMPAIGN = 57002;
    private const SEED = 57099;
    private const MONETIZER = 57098;
    private const MONETIZER_DEFAULT = 57097;
    private const FIRST = 57100;
    private const PUBLIC = 900000;
    private const KINDS = ['off', 'hit', 'miss', 'dead', 'empty'];

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $log = '';
    private static int $click = 0;

    /** @var list<array{int, list<string>, bool}> rotator id, rule kinds in order, whether it has a default */
    private static array $redirectors = [];

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::$db = null; // no config for the served tree: skipped, as without a database

            return;
        }
        self::seed();

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        self::$log = (string) tempnam(sys_get_temp_dir(), 'p202srv');
        self::$server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . self::$log,
                '-S', "127.0.0.1:$port", '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        self::$base = "http://127.0.0.1:$port";
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);
            if ($socket !== false) {
                fclose($socket);
                break;
            }
            usleep(100000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        if (self::$log !== '') {
            @unlink(self::$log);
        }
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
            self::$db = null;
        }
    }

    private static function cleanUp(): void
    {
        self::q('DELETE rr FROM 202_rotator_rules_redirects rr JOIN 202_rotator_rules r ON r.id = rr.rule_id'
            . ' WHERE r.rotator_id BETWEEN 57000 AND 57999');
        self::q('DELETE FROM 202_rotator_rules_criteria WHERE rotator_id BETWEEN 57000 AND 57999');
        self::q('DELETE FROM 202_rotator_rules WHERE rotator_id BETWEEN 57000 AND 57999');
        foreach (['202_trackers' => 'tracker_id', '202_rotators' => 'id', '202_aff_campaigns' => 'aff_campaign_id'] as $table => $id) {
            self::q("DELETE FROM $table WHERE $id BETWEEN 57000 AND 57999");
        }
        self::q('DELETE FROM 202_users_pref WHERE user_id IN (' . self::OWNER . ', ' . self::OTHER . ')');
        self::q('DELETE FROM 202_users WHERE user_id IN (' . self::OWNER . ', ' . self::OTHER . ')');
    }

    /** @return list<list<string>> every list of 0 to 2 rule kinds */
    private static function ruleLists(): array
    {
        $lists = [[]];
        foreach (self::KINDS as $a) {
            $lists[] = [$a];
            foreach (self::KINDS as $b) {
                $lists[] = [$a, $b];
            }
        }

        return $lists;
    }

    private static function seed(): void
    {
        self::cleanUp();
        foreach ([self::OWNER, self::OTHER] as $user) {
            self::user($user);
            self::q("INSERT INTO 202_users_pref SET user_id = $user, user_pref_privacy = 'disabled'");
        }
        foreach ([self::OWN_CAMPAIGN => self::OWNER, self::OTHER_CAMPAIGN => self::OTHER] as $id => $user) {
            self::row('202_aff_campaigns', [
                'aff_campaign_id' => $id, 'aff_campaign_id_public' => $id + self::PUBLIC, 'user_id' => $user,
                'aff_network_id' => 0, 'aff_campaign_name' => "campaign $id", 'aff_campaign_url' => "https://campaign$id.example/",
                'aff_campaign_payout' => 1, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => time(),
            ]);
        }
        // A redirector with a default only, whose click offrtr.php is asked about.
        self::redirector(self::SEED, [], true);
        // ROTATOR-25: a rule whose one destination is the auto-monetizer, as the Setup page stored one before it stopped offering it.
        self::redirector(self::MONETIZER, ['monetizer'], true);
        self::redirector(self::MONETIZER_DEFAULT, [], false, 'true');
        $id = self::FIRST;
        foreach (self::ruleLists() as $kinds) {
            foreach ([true, false] as $default) {
                self::redirector($id, $kinds, $default);
                self::$redirectors[] = [$id, $kinds, $default];
                $id++;
            }
        }
    }

    /** @param list<string> $kinds */
    private static function redirector(int $id, array $kinds, bool $default, ?string $monetizer = null): void
    {
        self::row('202_rotators', [
            'id' => $id, 'public_id' => $id + self::PUBLIC, 'user_id' => self::OWNER, 'name' => "rotator $id",
            'default_url' => $default ? "https://default$id.example/" : null, 'default_campaign' => null, 'default_lp' => null,
            'auto_monetizer' => $monetizer,
        ]);
        self::row('202_trackers', [
            'tracker_id' => $id, 'user_id' => self::OWNER, 'tracker_id_public' => $id + self::PUBLIC,
            'aff_campaign_id' => 0, 'text_ad_id' => 0, 'ppc_account_id' => 0, 'landing_page_id' => 0,
            'rotator_id' => $id, 'click_cloaking' => 0, 'tracker_time' => time(),
        ]);
        foreach ($kinds as $at => $kind) {
            $rule = self::insert("INSERT INTO 202_rotator_rules SET rotator_id = $id, rule_name = '$kind $at', splittest = 0,"
                . ' status = ' . ($kind === 'off' ? 0 : 1) . ', position = ' . ($at + 1));
            $value = $kind === 'miss' ? 'XX' : 'ALL';
            self::q("INSERT INTO 202_rotator_rules_criteria SET rotator_id = $id, rule_id = $rule, type = 'country', statement = 'is', value = '$value'");
            $redirect = match ($kind) {
                'off', 'hit', 'miss' => ['redirect_url' => "https://$kind$at-$id.example/", 'redirect_campaign' => null],
                'dead' => ['redirect_url' => null, 'redirect_campaign' => self::OTHER_CAMPAIGN],
                'monetizer' => ['redirect_url' => null, 'redirect_campaign' => null, 'auto_monetizer' => 'true'],
                'empty' => null,
            };
            if ($redirect !== null) {
                self::row('202_rotator_rules_redirects', $redirect + ['rule_id' => $rule, 'redirect_lp' => null, 'auto_monetizer' => null,
                    'weight' => '100', 'name' => '']);
            }
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        if (self::$base === '') {
            self::fail('the redirect scripts could not be served');
        }
    }

    /** @return array{int, string} status, headers */
    private static function get(string $path, string $cookie = ''): array
    {
        $ch = curl_init(self::$base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIE => $cookie,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0 Safari/537.36']);
        $out = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        return [$status, substr($out, 0, $size)];
    }

    private static function location(string $headers): ?string
    {
        return preg_match('~^Location: ([^\r\n]*)~mi', $headers, $m) === 1 ? $m[1] : null;
    }

    private static function clicks(): int
    {
        return (int) self::$db->query('SELECT COUNT(*) FROM 202_clicks WHERE user_id = ' . self::OWNER)->fetch_row()[0];
    }

    private function serverLog(): string
    {
        return "\nserver log:\n" . (string) @file_get_contents(self::$log);
    }

    /**
     * Where the invariant sends a click on redirector $id: the first active
     * matching rule with a usable destination, else the default; null for
     * nowhere.
     *
     * @param list<string> $kinds
     */
    private static function expected(int $id, array $kinds, bool $default): ?string
    {
        foreach ($kinds as $at => $kind) {
            if ($kind === 'hit') {
                return "https://hit$at-$id.example/";
            }
        }

        return $default ? "https://default$id.example/" : null;
    }

    public function testEveryClickOnARedirectorLinkHasExactlyOneOutcome(): void
    {
        $checked = 0;
        foreach (self::$redirectors as [$id, $kinds, $default]) {
            $before = self::clicks();
            [$status, $headers] = self::get('/tracking202/redirect/rtr.php?t202id=' . ($id + self::PUBLIC));
            $expected = self::expected($id, $kinds, $default);
            $case = 'rules [' . implode(', ', $kinds) . '], ' . ($default ? 'a default' : 'no default') . ":\n$headers" . $this->serverLog();
            if ($expected === null) {
                self::assertSame(404, $status, $case);
                self::assertNull(self::location($headers), $case);
                self::assertSame($before, self::clicks(), 'no click recorded: ' . $case);
            } else {
                self::assertSame(302, $status, $case);
                self::assertSame($expected, self::location($headers), $case);
                self::assertSame($before + 1, self::clicks(), 'one click recorded: ' . $case);
            }
            $checked++;
        }
        self::assertSame(62, $checked);
    }

    public function testEveryOfferClickThroughARedirectorHasExactlyOneOutcome(): void
    {
        [$status] = self::get('/tracking202/redirect/rtr.php?t202id=' . (self::SEED + self::PUBLIC));
        self::assertSame(302, $status, $this->serverLog());
        $click = (int) self::$db->query('SELECT MAX(click_id) FROM 202_clicks WHERE user_id = ' . self::OWNER)->fetch_row()[0];
        self::assertGreaterThan(0, $click);

        $checked = 0;
        foreach (self::$redirectors as [$id, $kinds, $default]) {
            $before = self::clicks();
            [$status, $headers] = self::get('/tracking202/redirect/offrtr.php?rpi=' . ($id + self::PUBLIC), 'tracking202subid=' . $click);
            $expected = self::expected($id, $kinds, $default);
            $case = 'rules [' . implode(', ', $kinds) . '], ' . ($default ? 'a default' : 'no default') . ":\n$headers" . $this->serverLog();
            self::assertSame($before, self::clicks(), 'an offer click records no new click: ' . $case);
            if ($expected === null) {
                self::assertSame(404, $status, $case);
                self::assertNull(self::location($headers), $case);
            } else {
                self::assertSame(302, $status, $case);
                self::assertSame($expected, self::location($headers), $case);
            }
            $checked++;
        }
        self::assertSame(62, $checked);
    }

    /**
     * ROTATOR-25: a rule's auto-monetizer destination, and a redirector's
     * auto-monetizer default, send the visitor to the monetizer from both
     * scripts. rtr.php built the rule's as type "monetizer", which its
     * redirect tests as "auto_monetizer", and answered an empty Location;
     * it answered the default with a 404.
     */
    public function testTheAutoMonetizerSendsTheVisitorSomewhereFromBothScripts(): void
    {
        [$status] = self::get('/tracking202/redirect/rtr.php?t202id=' . (self::SEED + self::PUBLIC));
        self::assertSame(302, $status, $this->serverLog());
        $click = (int) self::$db->query('SELECT MAX(click_id) FROM 202_clicks WHERE user_id = ' . self::OWNER)->fetch_row()[0];

        foreach ([self::MONETIZER => 'a rule', self::MONETIZER_DEFAULT => 'the default'] as $id => $which) {
            $before = self::clicks();
            [$status, $headers] = self::get('/tracking202/redirect/rtr.php?t202id=' . ($id + self::PUBLIC));
            self::assertSame(302, $status, "rtr.php, $which:\n$headers" . $this->serverLog());
            self::assertSame('http://prosper202.com', self::location($headers), "rtr.php, $which");
            self::assertSame($before + 1, self::clicks());

            [$status, $headers] = self::get('/tracking202/redirect/offrtr.php?rpi=' . ($id + self::PUBLIC), 'tracking202subid=' . $click);
            self::assertSame(302, $status, "offrtr.php, $which:\n$headers" . $this->serverLog());
            self::assertSame('http://prosper202.com', self::location($headers), "offrtr.php, $which");
        }
    }
}
