<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchFiles;

/**
 * The Setup and Get Links pages name a campaign, category, traffic source and
 * its account, landing page, text ad, redirector or network integration only
 * when it is the account's own (CLAUDE.md #27).
 *
 * A tracker names its campaign, landing page, text ad, traffic source
 * account and redirector by id; a category names its network integration, a
 * traffic source account its source and a campaign its category. Before
 * 229df10 nothing stopped one naming another account's record, and those
 * rows remain in installs. The pages joined each on its id alone, so Get
 * Links listed another account's landing page by name and built this
 * account's tracking link on that page's URL with that source's variables,
 * Campaigns showed another account's network integration, Update › CPC
 * filed this account's traffic source account under another account's
 * source, and the home page's Get Started card counted a source and a
 * category that are not this account's as done.
 *
 * Account A (USER) has a tracker naming B's (OTHER's) campaign, landing
 * page, text ad and traffic source account, a tracker on B's redirector, a
 * category on B's network integration, and a traffic source account and a
 * campaign filed under B's source and category. Each page runs as A in a
 * process of its own (fixtures/page-runner.php), as the web server runs it.
 *
 * Not here: the endpoints whose foreign names went only into Slack notices
 * (generate_tracking_link.php, get_landing_code.php, ajax/rotator.php).
 * tests/live/account-scoped-pages.sh drives them over HTTP, with the notices
 * captured.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class SetupPagesAccountScopeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990071;
    private const OTHER = 990072;
    /** A's own records that name OTHER's. */
    private const STRAY = 990073;
    private const LINK_ON_THEIRS = 99007119;
    private const LINK_ON_THEIR_REDIRECTOR = 99007129;
    private const LINK_ON_MINE = 99007139;
    private const ROLE = 990071;
    private const MY_REDIRECTOR = 990101;

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var list<int> the permission rows this class added */
    private static array $addedPermissions = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any page ran. tests/run-integration-suites.sh writes one.');
        }
        if (!self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        self::$versions = array_column($found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [], 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        self::cleanUp();
        self::seed();
        self::$sessions = sys_get_temp_dir() . '/p202-page-runner-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            if (self::$versions !== null) {
                self::q('DELETE FROM 202_version');
                foreach (self::$versions as $version) {
                    self::row('202_version', ['version' => $version]);
                }
            }
        }
        if (self::$sessions !== '' && is_dir(self::$sessions)) {
            ScratchFiles::removeDirectory(self::$sessions, 'sess_*');
        }
    }

    private static function cleanUp(): void
    {
        foreach ([self::USER, self::OTHER] as $user) {
            foreach (['202_user_role', '202_users_pref', '202_users', '202_aff_networks', '202_aff_campaigns', '202_ppc_networks', '202_ppc_accounts',
                '202_landing_pages', '202_text_ads', '202_rotators', '202_trackers', '202_dni_networks'] as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
        self::q('DELETE FROM 202_ppc_network_variables WHERE ppc_variable_id IN (' . self::OTHER . ', ' . self::USER . ')');
        $rotators = self::OTHER . ', ' . self::MY_REDIRECTOR;
        self::q("DELETE FROM 202_rotator_rules_redirects WHERE id IN ($rotators) OR rule_id IN ($rotators)");
        self::q("DELETE FROM 202_rotator_rules_criteria WHERE id IN ($rotators) OR rotator_id IN ($rotators)");
        self::q("DELETE FROM 202_rotator_rules WHERE id IN ($rotators) OR rotator_id IN ($rotators)");
        self::q('DELETE FROM 202_role_permission WHERE role_id = ' . self::ROLE);
        self::q('DELETE FROM 202_roles WHERE role_id = ' . self::ROLE);
        foreach (self::$addedPermissions as $permission) {
            self::q('DELETE FROM 202_permissions WHERE permission_id = ' . $permission);
        }
        self::$addedPermissions = [];
    }

    private static function seed(): void
    {
        $t = time();
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::row('202_users_pref', ['user_id' => $user]);
        }
        // A licence key on file (the session has already validated it).
        self::q("UPDATE 202_users SET p202_customer_api_key = 'page-runner' WHERE user_id = " . self::USER);
        // A role that may use Setup and remove a redirector.
        self::row('202_roles', ['role_id' => self::ROLE, 'role_name' => 'scope test']);
        foreach (['access_to_setup_section', 'remove_rotator'] as $name) {
            $found = self::$db->query(
                "SELECT permission_id FROM 202_permissions WHERE permission_description = '$name'"
            );
            $permission = $found instanceof \mysqli_result ? ($found->fetch_row()[0] ?? null) : null;
            if ($permission === null) {
                $permission = self::insert("INSERT INTO 202_permissions SET permission_description = '$name'");
                self::$addedPermissions[] = $permission;
            }
            self::row('202_role_permission', ['role_id' => self::ROLE, 'permission_id' => (int) $permission]);
        }
        self::row('202_user_role', ['user_id' => self::USER, 'role_id' => self::ROLE]);

        // OTHER's records.
        $o = self::OTHER;
        self::row('202_aff_networks', ['aff_network_id' => $o, 'user_id' => $o, 'aff_network_name' => 'Their Category', 'aff_network_time' => $t]);
        self::row('202_aff_campaigns', ['aff_campaign_id' => $o, 'user_id' => $o, 'aff_network_id' => $o, 'aff_campaign_name' => 'Their Offer',
            'aff_campaign_url' => 'https://their.example/offer', 'aff_campaign_payout' => 9, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => $t]);
        self::row('202_ppc_networks', ['ppc_network_id' => $o, 'user_id' => $o, 'ppc_network_name' => 'Their Source', 'ppc_network_time' => $t]);
        self::row('202_ppc_accounts', ['ppc_account_id' => $o, 'user_id' => $o, 'ppc_network_id' => $o, 'ppc_account_name' => 'Their Account', 'ppc_account_time' => $t]);
        self::row('202_landing_pages', ['landing_page_id' => $o, 'user_id' => $o, 'aff_campaign_id' => $o, 'landing_page_nickname' => 'Their Page',
            'landing_page_url' => 'https://their.example/page', 'landing_page_time' => $t]);
        self::row('202_text_ads', ['text_ad_id' => $o, 'user_id' => $o, 'aff_campaign_id' => $o, 'landing_page_id' => 0, 'text_ad_name' => 'Their Ad',
            'text_ad_headline' => 'h', 'text_ad_description' => 'd', 'text_ad_display_url' => 'u', 'text_ad_time' => $t]);
        self::row('202_rotators', ['id' => $o, 'public_id' => $o, 'user_id' => $o, 'name' => 'Their Rotator']);
        self::row('202_ppc_network_variables', ['ppc_variable_id' => $o, 'ppc_network_id' => $o, 'name' => 'Their Var', 'parameter' => 'theirvar', 'placeholder' => '{theirvar}']);
        self::row('202_dni_networks', ['id' => $o, 'user_id' => $o, 'networkId' => 'their', 'shortDescription' => 'Their DNI',
            'favIcon' => 'https://their.example/dni.ico', 'apiKey' => 'their-key', 'name' => 'Their DNI', 'type' => 'x', 'time' => $t, 'processed' => 1]);

        // A's records: a category on OTHER's network integration, and a
        // traffic source account and a campaign filed under OTHER's parents.
        $a = self::USER;
        $s = self::STRAY;
        self::row('202_aff_networks', ['aff_network_id' => $a, 'user_id' => $a, 'aff_network_name' => 'My Category', 'aff_network_time' => $t, 'dni_network_id' => $o]);
        self::row('202_ppc_accounts', ['ppc_account_id' => $s, 'user_id' => $a, 'ppc_network_id' => $o, 'ppc_account_name' => 'My Stray Account', 'ppc_account_time' => $t]);
        self::row('202_aff_campaigns', ['aff_campaign_id' => $s, 'user_id' => $a, 'aff_network_id' => $o, 'aff_campaign_name' => 'My Stray Offer',
            'aff_campaign_url' => 'https://mine.example/offer', 'aff_campaign_payout' => 9, 'aff_campaign_foreign_payout' => 0, 'aff_campaign_time' => $t]);
        // A's links: one on OTHER's campaign, landing page, text ad and
        // account; one on OTHER's redirector.
        self::row('202_trackers', ['tracker_id' => $a, 'user_id' => $a, 'tracker_id_public' => self::LINK_ON_THEIRS, 'aff_campaign_id' => $o,
            'text_ad_id' => $o, 'ppc_account_id' => $o, 'landing_page_id' => $o, 'rotator_id' => 0, 'click_cpc' => 0.1, 'click_cloaking' => 0, 'tracker_time' => $t]);
        self::row('202_trackers', ['tracker_id' => $s, 'user_id' => $a, 'tracker_id_public' => self::LINK_ON_THEIR_REDIRECTOR, 'aff_campaign_id' => 0,
            'text_ad_id' => 0, 'ppc_account_id' => 0, 'landing_page_id' => 0, 'rotator_id' => $o, 'click_cpc' => 0.1, 'click_cloaking' => 0, 'tracker_time' => $t]);
        // And one wholly A's: its landing page has a port, a query and a
        // fragment, and its source a variable.
        self::row('202_ppc_networks', ['ppc_network_id' => $a, 'user_id' => $a, 'ppc_network_name' => 'My Source', 'ppc_network_time' => $t]);
        self::row('202_ppc_accounts', ['ppc_account_id' => $a, 'user_id' => $a, 'ppc_network_id' => $a, 'ppc_account_name' => 'My Account', 'ppc_account_time' => $t]);
        self::row('202_ppc_network_variables', ['ppc_variable_id' => $a, 'ppc_network_id' => $a, 'name' => 'My Var', 'parameter' => 'myvar', 'placeholder' => '{mine}']);
        self::row('202_landing_pages', ['landing_page_id' => $a, 'user_id' => $a, 'aff_campaign_id' => 0, 'landing_page_nickname' => 'My Page',
            'landing_page_url' => 'https://mine.example:8443/lp?x=1#top', 'landing_page_time' => $t]);
        self::row('202_trackers', ['tracker_id' => $a + 20, 'user_id' => $a, 'tracker_id_public' => self::LINK_ON_MINE, 'aff_campaign_id' => 0,
            'text_ad_id' => 0, 'ppc_account_id' => $a, 'landing_page_id' => $a, 'rotator_id' => 0, 'click_cpc' => 0.1, 'click_cloaking' => 0, 'tracker_time' => $t]);
        // A redirector of A's own: something to link to, so Get Links shows its form.
        self::row('202_rotators', ['id' => $a, 'public_id' => $a, 'user_id' => $a, 'name' => 'My Rotator']);
        // A rule, a criterion and a redirect on OTHER's redirector and on
        // another of A's, each keyed by its redirector's id.
        $mine = self::MY_REDIRECTOR;
        self::row('202_rotators', ['id' => $mine, 'public_id' => $mine, 'user_id' => $a, 'name' => 'My Second Rotator']);
        foreach ([$o, $mine] as $r) {
            self::row('202_rotator_rules', ['id' => $r, 'rotator_id' => $r, 'rule_name' => 'rule', 'splittest' => 0, 'status' => 1]);
            self::row('202_rotator_rules_criteria', ['id' => $r, 'rotator_id' => $r, 'rule_id' => $r,
                'type' => 'country', 'statement' => 'is', 'value' => 'US']);
            self::row('202_rotator_rules_redirects', ['id' => $r, 'rule_id' => $r,
                'redirect_url' => 'https://example.com/', 'weight' => 100, 'name' => 'to']);
        }
    }

    /**
     * What a page printed, run as A.
     *
     * @param array<string, string> $get
     * @param array<string, string> $post a POST's fields, when it is one
     * @param array<string, string> $env more of the page's environment
     */
    private static function page(string $page, array $get = [], array $post = [], array $env = []): string
    {
        self::requireScratch();
        $env = $env + [
            'P202_TEST_REPORT_USER' => (string) self::USER,
            'P202_TEST_SESSION_DIR' => self::$sessions,
            'P202_TEST_GET' => (string) json_encode((object) $get),
            'P202_TEST_POST' => (string) json_encode((object) $post),
        ] + getenv();
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED', __DIR__ . '/fixtures/page-runner.php', $page],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertNotSame(2, $code, "the runner could not set up: $err");
        self::assertStringNotContainsString('Fatal error', $out . $err, "$page: $err");
        self::assertStringNotContainsStringIgnoringCase('database error', $out, "$page: $err");

        return $out;
    }

    /** Another account's name, URL or setting anywhere in what a page printed. */
    private static function assertShowsNothingOfTheOtherAccount(string $out, string $page): void
    {
        preg_match_all('/Their [A-Z][A-Za-z]+|their\.example[^"<\s]*|theirvar/', $out, $m);
        self::assertSame([], array_values(array_unique($m[0])), "$page showed another account's records");
    }

    public function testGetLinksListsTheAccountsLinksNamingNothingOfAnotherAccount(): void
    {
        $out = self::page('tracking202/setup/get_trackers.php');
        self::assertStringContainsString((string) self::LINK_ON_THEIRS, $out, 'the link on another account\'s records is still listed');
        self::assertStringContainsString((string) self::LINK_ON_THEIR_REDIRECTOR, $out, 'and so is the one on another account\'s redirector');
        self::assertShowsNothingOfTheOtherAccount($out, 'Get Links');
        // Neither has a link to give: not one on another account's landing
        // page URL, and not a direct link it was never made as.
        self::assertStringNotContainsString('t202id=' . self::LINK_ON_THEIRS, $out, 'the link on another account\'s landing page offers no link to copy');
        self::assertStringNotContainsString('t202id=' . self::LINK_ON_THEIR_REDIRECTOR, $out, 'nor does the one on another account\'s redirector');
        self::assertStringContainsString('no landing page', $out);
        self::assertStringContainsString('no redirector', $out);
    }

    /**
     * A landing page link is the one GET /trackers/{id}/url gives: the page's
     * port kept, the id and the source's variables before its fragment. This
     * list wrote `t202kw=` with no `&` onto the id, after the fragment, and
     * dropped the port and the variables.
     */
    public function testGetLinksGivesALandingPageLinkAsTheApiBuildsIt(): void
    {
        $out = self::page('tracking202/setup/get_trackers.php');
        $link = 'https://mine.example:8443/lp?x=1&t202id=' . self::LINK_ON_MINE . '&myvar={mine}&t202kw=#top';
        self::assertSame(\Api\V3\Controllers\TrackersController::buildLandingPageUrl('https://mine.example:8443/lp?x=1#top', self::LINK_ON_MINE, '&myvar={mine}&t202kw='), $link);
        self::assertStringContainsString('data-p202-copy="' . htmlspecialchars($link, ENT_QUOTES) . '"', $out, 'the link to copy');
    }

    /**
     * Get Links' one press: its form carries every link the list gives to
     * copy, and its own fields, posted to Check Links, check each of them.
     */
    public function testGetLinksPostsItsOwnLinksToCheckLinks(): void
    {
        $out = self::page('tracking202/setup/get_trackers.php');
        self::assertSame(1, preg_match('~<form[^>]*action="[^"]*check_links\.php"[^>]*>(.*?)</form>~s', $out, $form), 'the form that checks the list');
        self::assertSame(1, preg_match('~<textarea name="links" hidden>(.*?)</textarea>~s', $form[1], $area));
        self::assertSame(1, preg_match('~name="token" value="([^"]+)"~', $form[1], $token), 'the form carries the token');
        $links = explode("\n", html_entity_decode($area[1], ENT_QUOTES));
        preg_match_all('~data-p202-copy="([^"]*t202id=[^"]*)"~', $out, $copy);
        $given = array_values(array_unique(array_map(static fn (string $l): string => html_entity_decode($l, ENT_QUOTES), $copy[1])));
        self::assertNotSame([], $given);
        foreach ($given as $link) {
            self::assertContains($link, $links, 'each link the list gives is checked');
        }
        self::assertStringContainsString('t202id=' . self::LINK_ON_MINE, $area[1]);

        $checked = self::page('tracking202/setup/check_links.php', [], ['links' => html_entity_decode($area[1], ENT_QUOTES), 'token' => html_entity_decode($token[1], ENT_QUOTES)]);
        $n = count($links);
        self::assertStringContainsString('>' . $n . ' link' . ($n === 1 ? '' : 's') . ' checked</h2>', $checked, 'every link posted was checked');
        self::assertStringContainsString('Tracker ' . self::LINK_ON_MINE . ':', $checked, 'the account\'s link is held to its tracker');
    }

    public function testGetLinksOpensTheAccountsLinkToEdit(): void
    {
        $out = self::page('tracking202/setup/get_trackers.php', ['edit_tracker_id' => (string) self::LINK_ON_MINE]);
        self::assertStringContainsString('Edit tracking link', $out);
        self::assertStringNotContainsString('That tracking link is not one of yours', $out);
        self::assertStringContainsString('name="tracker_id" value="' . self::LINK_ON_MINE . '"', $out);
    }

    /** @return iterable<string, array{string}> the link's public id as a format, `%d` */
    public static function idsThatNameNoLink(): iterable
    {
        // The sanitizing read kept a sign and a dash and dropped letters and
        // spaces, and MySQL read what was left as a number: the first five
        // opened the link.
        yield 'letters after the id' => ['%dabc'];
        yield 'a zero before the id' => ['0%d'];
        yield 'a sign before the id' => ['+%d'];
        yield 'a dash after the id' => ['%d-1'];
        yield 'a space before the id' => [' %d'];
        yield 'a decimal point' => ['%d.0'];
        yield 'zero' => ['0'];
        yield 'an id no link has' => ['999999999'];
    }

    /**
     * Get Links opens a link to edit by its public id read exactly: anything
     * else opens no link, as one that is not the account's opens none.
     *
     * @dataProvider idsThatNameNoLink
     */
    public function testGetLinksOpensNoLinkForAnythingButItsPublicId(string $format): void
    {
        $id = sprintf($format, self::LINK_ON_MINE);
        $out = self::page('tracking202/setup/get_trackers.php', ['edit_tracker_id' => $id]);
        self::assertStringContainsString('Get a tracking link', $out);
        self::assertStringNotContainsString('name="edit_tracker"', $out, 'no link was opened to edit');
        $refused = 'That tracking link is not one of yours, or it was removed';
        self::assertStringContainsString($refused, $out, 'and the page says so');
    }

    /** A redirector, its rules, their criteria and redirects, as "rows/rules/criteria/redirects". */
    private static function redirectorRows(int $id): string
    {
        $found = self::$db->query("SELECT CONCAT((SELECT COUNT(*) FROM 202_rotators WHERE id = $id), '/',
            (SELECT COUNT(*) FROM 202_rotator_rules WHERE rotator_id = $id), '/',
            (SELECT COUNT(*) FROM 202_rotator_rules_criteria WHERE rotator_id = $id), '/',
            (SELECT COUNT(*) FROM 202_rotator_rules_redirects WHERE rule_id = $id))");
        self::assertInstanceOf(\mysqli_result::class, $found, (string) self::$db->error);

        return (string) $found->fetch_row()[0];
    }

    /**
     * Removing a redirector removes its rules, their criteria and redirects,
     * and only when it is the account's. The page deleted the rules and
     * criteria by the redirector's id alone after the redirector's own
     * delete, which names the account, had matched nothing: another
     * account's redirector kept its row and lost its rules, and every
     * redirect was left behind.
     */
    public function testRemovingARedirectorRemovesOnlyTheAccountsOwn(): void
    {
        $remove = static fn (int $id): string => self::page('tracking202/setup/rotator.php', [
            'delete_rotator_id' => (string) $id, 'delete_rotator_name' => 'x', 'token' => 'p202pagerunnertoken',
        ]);
        self::assertSame('1/1/1/1', self::redirectorRows(self::OTHER));
        $out = $remove(self::OTHER);
        self::assertStringContainsString('That redirector was not found on this account. Nothing was removed.', $out);
        $theirs = self::redirectorRows(self::OTHER);
        self::assertSame('1/1/1/1', $theirs, 'another account\'s redirector keeps its rules, criteria and redirects');

        self::assertSame('1/1/1/1', self::redirectorRows(self::MY_REDIRECTOR));
        $answer = $remove(self::MY_REDIRECTOR);
        self::assertSame('', $answer, 'the account\'s own is removed, and the page answers with a redirect');
        $mine = self::redirectorRows(self::MY_REDIRECTOR);
        self::assertSame('0/0/0/0', $mine, 'with its rules, criteria and redirects');
    }

    /** A redirector's name. */
    private static function redirectorName(int $id): ?string
    {
        $found = self::$db->query("SELECT name FROM 202_rotators WHERE id = $id");
        self::assertInstanceOf(\mysqli_result::class, $found, (string) self::$db->error);
        $row = $found->fetch_row();

        return $row === null ? null : (string) $row[0];
    }

    /**
     * A redirector is renamed only when it is the account's. The rename's
     * UPDATE named the account, so another account's was left as it was,
     * and the page said "Redirector renamed".
     */
    public function testRenamingARedirectorRenamesOnlyTheAccountsOwn(): void
    {
        $rename = static fn (int $id): string => self::page('tracking202/setup/rotator.php', [], [
            'edit_rotator' => '1', 'rotator_id' => (string) $id, 'rotator_name' => 'Renamed', 'token' => 'SESSION',
        ]);
        $out = $rename(self::OTHER);
        self::assertStringContainsString('That redirector was not found on this account. Nothing was saved.', $out);
        self::assertSame('Their Rotator', self::redirectorName(self::OTHER), 'another account\'s keeps its name');

        $answer = $rename(self::USER);
        self::assertSame('', $answer, 'the account\'s own is renamed, and the page answers with a redirect');
        self::assertSame('Renamed', self::redirectorName(self::USER));
        self::q("UPDATE 202_rotators SET name = 'My Rotator' WHERE id = " . self::USER);
    }

    /** A traffic source's owner and name, as "user_id|name|time". */
    private static function source(int $id): string
    {
        $found = self::$db->query("SELECT CONCAT(user_id, '|', ppc_network_name, '|', ppc_network_time)"
            . " FROM 202_ppc_networks WHERE ppc_network_id = $id");
        self::assertInstanceOf(\mysqli_result::class, $found, (string) self::$db->error);

        return (string) ($found->fetch_row()[0] ?? '');
    }

    /**
     * A traffic source is renamed only when it is the account's. The rename
     * named the source by its posted id alone and set user_id to the
     * session's, so another account's source was renamed and moved into
     * this account, and the page said it was saved.
     */
    public function testRenamingATrafficSourceRenamesOnlyTheAccountsOwn(): void
    {
        // The page tags the new name at my.tracking202.com once a save
        // succeeds; that call goes to a closed port here, not out.
        $closed = 'http://127.0.0.1:9';
        $offline = ['https_proxy' => $closed, 'HTTPS_PROXY' => $closed, 'no_proxy' => '', 'NO_PROXY' => ''];
        $refused = 'That traffic source was not found on this account. Nothing was saved.';
        $rename = static fn (int $id, string $name): string => self::page(
            'tracking202/setup/ppc_accounts.php',
            ['edit_ppc_network_id' => (string) $id, 'edit_ppc_network_name' => 'x'],
            ['ppc_network_id' => (string) $id, 'ppc_network_name' => $name, 'token' => 'SESSION'],
            $offline
        );
        $theirs = self::source(self::OTHER);
        self::assertStringStartsWith(self::OTHER . '|Their Source|', $theirs);
        $out = $rename(self::OTHER, 'Taken');
        self::assertSame($theirs, self::source(self::OTHER), 'another account\'s source is as it was');
        self::assertStringContainsString($refused, $out);

        foreach (['0', '-' . self::OTHER, '0' . self::OTHER, self::OTHER . 'abc', ''] as $notAnId) {
            $out = self::page(
                'tracking202/setup/ppc_accounts.php',
                ['edit_ppc_network_id' => (string) self::USER],
                ['ppc_network_id' => $notAnId, 'ppc_network_name' => 'Taken', 'token' => 'SESSION'],
                $offline
            );
            self::assertStringContainsString($refused, $out, "ppc_network_id '$notAnId'");
        }
        self::assertSame($theirs, self::source(self::OTHER));
        self::assertStringStartsWith(self::USER . '|My Source|', self::source(self::USER));

        $rename(self::USER, 'My Renamed Source');
        $own = self::source(self::USER);
        self::assertStringStartsWith(self::USER . '|My Renamed Source|', $own, 'the account\'s own is renamed');
        self::q("UPDATE 202_ppc_networks SET ppc_network_name = 'My Source' WHERE ppc_network_id = " . self::USER);
    }

    public function testCampaignsShowNoOtherAccountsNetworkIntegration(): void
    {
        $out = self::page('tracking202/setup/aff_campaigns.php');
        self::assertStringContainsString('My Category', $out);
        self::assertStringNotContainsString('data-dni-id', $out, 'the category offers no search of another account\'s network integration');
        self::assertStringNotContainsString('offers loading', $out, 'nor says its offers are loading');
        self::assertShowsNothingOfTheOtherAccount($out, 'Campaigns');
    }

    public function testUpdateCpcFilesNoAccountUnderAnotherAccountsSource(): void
    {
        $out = self::page('function:p202_update_traffic_lists');
        $lists = json_decode($out, true);
        self::assertIsArray($lists, $out);
        $accounts = [];
        foreach ($lists['accounts'] as $source) {
            array_push($accounts, ...array_keys($source['options'] ?? []));
        }
        self::assertSame([self::USER], $accounts, 'an account under another account\'s source is left out, as one under a deleted source is; the account under its own is listed: ' . $out);
        self::assertShowsNothingOfTheOtherAccount($out, 'Update › CPC');
    }

    public function testGetStartedCountsOnlyTheAccountsOwnSourcesAndCategories(): void
    {
        $out = self::page('202-account/index.php');
        self::assertStringContainsString('id="p202-getting-started"', $out, 'A has no source or category of its own: the Get Started card is still shown');
        self::assertMatchesRegularExpression('/Add a traffic source/', $out, 'with its first step not done');
    }

    /**
     * Check my page reads only the account's own landing page: another
     * account's is refused before any fetch, and the account's own is
     * fetched from its saved URL (mine.example never resolves).
     */
    public function testCheckMyPageReadsOnlyTheAccountsOwnLandingPage(): void
    {
        $check = static fn (int $id): string => self::page('tracking202/ajax/check_landing_code.php', [],
            ['landing_page_id' => (string) $id, 'token' => 'p202pagerunnertoken'], ['P202_TEST_AJAX' => '1']);

        $theirs = $check(self::OTHER);
        self::assertStringContainsString('That landing page is not yours, or it was removed.', $theirs);
        self::assertShowsNothingOfTheOtherAccount($theirs, 'Check my page');

        self::q('UPDATE 202_landing_pages SET landing_page_id_public = ' . self::USER . ' WHERE landing_page_id = ' . self::USER);
        try {
            $mine = $check(self::USER);
        } finally {
            self::q('UPDATE 202_landing_pages SET landing_page_id_public = NULL WHERE landing_page_id = ' . self::USER);
        }
        self::assertStringNotContainsString('not yours', $mine);
        self::assertStringContainsString('Your page was not fetched: mine.example does not resolve to an address from this server.', $mine);

        self::assertStringContainsString('Choose a landing page', $check(0), 'an id that is not one is refused by name');
    }
}
