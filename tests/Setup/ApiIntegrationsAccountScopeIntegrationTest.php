<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Setup\DniNetworks;
use Tests\Support\ScratchDir;

/**
 * Account › API integrations shows the signed-in account's own Direct Network
 * Integrations, and no network's key (CLAUDE.md #27, #5); nor any of the
 * account's other integration secrets, and a card left empty keeps its secret
 * (#25).
 *
 * The page read `WHERE user_id = '1'`: every admin of an install saw account
 * 1's networks, never their own, with each key in a Reveal attribute and the
 * importing ones' keys in the progress poller's inline JSON.
 *
 * A (USER) holds access_to_api_integrations and one network; B (OTHER) holds
 * another, and account 1 a third. Each page runs as A in a process of its
 * own (fixtures/page-runner.php), with the hosted DNI service unreachable (a
 * proxy on a closed port), so nothing leaves the machine: the page then
 * offers no form to add a network, and the progress endpoint answers 502
 * once it has built its request. DniNetworksReadOnlyTheAccountsTest is the
 * structural half; tests/live/dni-own-account.sh drives the forms over HTTP.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class ApiIntegrationsAccountScopeIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 990081;
    private const OTHER = 990082;
    private const ROLE = 990081;
    private const MY_KEY = 'my-own-dni-key-0001-wxyz';
    private const THEIR_KEY = 'their-dni-key-0002-abcd';
    /** A network of account 1's, the one the page used to list: a row only, user 1 need not exist. */
    private const OWNERS_NETWORK = 990083;
    private const OWNERS_KEY = 'owner-dni-key-0003-efgh';
    private const PAGE = '202-account/api-integrations.php';
    private const NOT_FOUND = 'That network was not found; nothing was changed.';
    private const NOT_YOURS = 'That DNI network is not one of yours, or it was removed.';
    /** The runner's session secret for ShownSettings, so a version can be made here. */
    private const SHOWN_SECRET = 'a0b1c2d3e4f5061728394a5b6c7d8e9fa0b1c2d3e4f5061728394a5b6c7d8e9f';

    /** @var array<string, string> the account's integration secrets as seeded; ipqs_api_key is left unsaved */
    private const SECRETS = [
        'cb_key' => 'it-clickbank-secret-CB01',
        'zaxaa_api_signature' => 'zx-short',
        'user_slack_incoming_webhook' => 'https://hooks.slack.com/services/T0/B0/it-slack-SL01',
        'jvzoo_ipn_secret_key' => 'it-jvzoo-secret-JV01',
        'paykickstart_ipn_secret_keys' => "it-paykickstart-PK01\npk-8char",
        'shopify_webhook_secret' => 'it-shopify-webhook-secret-SH01',
    ];

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    /** @var list<int> the permission rows this class added */
    private static array $addedPermissions = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any page ran.'
                . ' tests/run-integration-suites.sh writes one.');
        }
        if (!self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/version.php';
        $found = self::$db->query('SELECT version FROM 202_version');
        $rows = $found instanceof \mysqli_result ? $found->fetch_all(MYSQLI_ASSOC) : [];
        self::$versions = array_column($rows, 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        self::cleanUp();
        self::seed();
        self::$sessions = sys_get_temp_dir() . '/p202-page-runner-dni-' . getmypid();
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
        ScratchDir::remove(self::$sessions);
    }

    private static function cleanUp(): void
    {
        $tables = ['202_user_role', '202_users_pref', '202_users', '202_dni_networks', '202_aff_networks'];
        foreach ([self::USER, self::OTHER] as $user) {
            foreach ($tables as $table) {
                self::q("DELETE FROM $table WHERE user_id = $user");
            }
        }
        self::q('DELETE FROM 202_dni_networks WHERE id = ' . self::OWNERS_NETWORK);
        self::q('DELETE FROM 202_role_permission WHERE role_id = ' . self::ROLE);
        self::q('DELETE FROM 202_roles WHERE role_id = ' . self::ROLE);
        foreach (self::$addedPermissions as $permission) {
            self::q('DELETE FROM 202_permissions WHERE permission_id = ' . $permission);
        }
        self::$addedPermissions = [];
    }

    private static function seed(): void
    {
        foreach ([self::USER, self::OTHER] as $user) {
            self::user($user);
            self::row('202_users_pref', ['user_id' => $user]);
        }
        self::seedSecrets();
        self::q("UPDATE 202_users SET p202_customer_api_key = 'page-runner'"
            . ' WHERE user_id IN (' . self::USER . ', ' . self::OTHER . ')');
        self::row('202_roles', ['role_id' => self::ROLE, 'role_name' => 'integrations test']);
        $name = 'access_to_api_integrations';
        $found = self::$db->query("SELECT permission_id FROM 202_permissions WHERE permission_description = '$name'");
        $permission = $found instanceof \mysqli_result ? ($found->fetch_row()[0] ?? null) : null;
        if ($permission === null) {
            $permission = self::insert("INSERT INTO 202_permissions SET permission_description = '$name'");
            self::$addedPermissions[] = $permission;
        }
        self::row('202_role_permission', ['role_id' => self::ROLE, 'permission_id' => (int) $permission]);
        self::row('202_user_role', ['user_id' => self::USER, 'role_id' => self::ROLE]);

        // All still importing, so all would be in the poller's data.
        self::network(self::OWNERS_NETWORK, 1, 'owner', 'Owner DNI', self::OWNERS_KEY);
        self::network(self::OTHER, self::OTHER, 'their', 'Their DNI', self::THEIR_KEY);
        self::network(self::USER, self::USER, 'mine', 'My DNI', self::MY_KEY);
    }

    private static function network(int $id, int $user, string $networkId, string $name, string $key): void
    {
        self::row('202_dni_networks', [
            'id' => $id, 'user_id' => $user, 'networkId' => $networkId, 'shortDescription' => $name, 'favIcon' => '',
            'apiKey' => $key, 'name' => $name, 'type' => 'HasOffers', 'time' => time(), 'processed' => 0,
        ]);
    }

    /**
     * What a page printed, run as $user, with the hosted service unreachable.
     *
     * @param array<string, string> $get
     * @param array<string, mixed> $post a POST's fields, when it is one
     */
    private static function page(string $page, array $get = [], array $post = [], int $user = self::USER): string
    {
        self::requireScratch();
        $closed = 'http://127.0.0.1:9';
        $env = [
            'P202_TEST_REPORT_USER' => (string) $user,
            'P202_TEST_SESSION_DIR' => self::$sessions,
            'P202_TEST_GET' => (string) json_encode((object) $get),
            'P202_TEST_POST' => (string) json_encode((object) $post),
            'P202_TEST_SHOWN_SECRET' => self::SHOWN_SECRET,
            // A settings form posts the version of what it showed: open the page first, as a browser does.
            'P202_TEST_OPEN_FIRST' => $post === [] ? '' : (string) json_encode((object) $get),
            'https_proxy' => $closed, 'HTTPS_PROXY' => $closed, 'http_proxy' => $closed, 'HTTP_PROXY' => $closed,
            'all_proxy' => '', 'ALL_PROXY' => '', 'no_proxy' => '', 'NO_PROXY' => '',
        ] + getenv();
        $runner = __DIR__ . '/fixtures/page-runner.php';
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED', $runner, $page],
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

    private static function assertNoKey(string $out, string $page): void
    {
        self::assertStringNotContainsString(self::OWNERS_KEY, $out, "$page put account 1's DNI key into the page");
        self::assertStringNotContainsString(self::THEIR_KEY, $out, "$page put another account's DNI key into the page");
        self::assertStringNotContainsString(self::MY_KEY, $out, "$page put the account's own DNI key into the page");
        self::assertStringNotContainsString('data-p202-value', $out, "$page has a key behind Reveal");
        self::assertStringNotContainsString('var processing', $out, 'the poller is handed no network data');
    }

    /** @return array<string, string> a network's row as stored */
    private static function stored(int $id): array
    {
        $found = self::$db->query("SELECT networkId, name, apiKey, processed FROM 202_dni_networks WHERE id = $id");
        self::assertInstanceOf(\mysqli_result::class, $found, (string) self::$db->error);
        $row = $found->fetch_assoc();
        self::assertIsArray($row);

        return array_map('strval', $row);
    }

    public function testThePageListsTheAccountsOwnNetworksAndNoKey(): void
    {
        $out = self::page(self::PAGE);
        self::assertStringContainsString('My DNI (HasOffers)', $out, 'the account\'s own network is listed');
        self::assertStringNotContainsString('Their DNI', $out, 'another account\'s network is not');
        self::assertStringNotContainsString('Owner DNI', $out, 'nor account 1\'s, which the page listed to everyone');
        self::assertStringContainsString('Saved, ends in wxyz', $out, 'the key is shown as saved, by its last four');
        $progress = 'data-dni-progress="';
        self::assertStringContainsString($progress . self::USER . '"', $out, 'its import progress is shown');
        self::assertStringNotContainsString($progress . self::OTHER . '"', $out);
        self::assertStringNotContainsString($progress . self::OWNERS_NETWORK . '"', $out);
        self::assertStringContainsString('1 network connected', $out);
        self::assertNoKey($out, 'API integrations');
    }

    public function testAnotherAccountsNetworkOpensNoEdit(): void
    {
        $out = self::page(self::PAGE, ['edit_dni_network' => (string) self::OTHER]);
        self::assertStringContainsString(self::NOT_YOURS, $out);
        self::assertStringNotContainsString('Their DNI', $out);
        self::assertStringNotContainsString('name="editing_dni_network_id"', $out);
        self::assertNoKey($out, 'the edit of another account\'s network');

        $own = self::page(self::PAGE, ['edit_dni_network' => (string) self::USER]);
        self::assertStringNotContainsString('not one of yours', $own, 'the account\'s own opens');
        self::assertNoKey($own, 'the edit of the account\'s own network');

        $typo = self::page(self::PAGE, ['edit_dni_network' => self::USER . 'abc']);
        self::assertStringContainsString(self::NOT_YOURS, $typo, 'an id read exactly: `12abc` is not network 12');
    }

    /**
     * The offer browser reads the network id exactly: anything but the whole
     * number is refused before a row is read. Setting up an offer
     * on a network with no campaign category answers 409 before anything is
     * sent to the service, so the answer says which row was read.
     */
    public function testTheOfferBrowserReadsTheNetworkIdExactly(): void
    {
        $page = 'tracking202/ajax/dni_get_offers.php';
        $setup = static fn (string $dni): string => self::page($page, ['dni' => $dni, 'offer_id' => '5', 'setup_offer' => '1'], ['token' => 'SESSION']);
        $noCategory = 'This network has no campaign category yet.';
        $unread = 'That network id could not be read.';

        // The offer browser is on Setup › Campaigns.
        $grant = "permission_description = 'access_to_setup_section'";
        $found = self::$db->query("SELECT permission_id FROM 202_permissions WHERE $grant");
        $permission = $found instanceof \mysqli_result ? ($found->fetch_row()[0] ?? null) : null;
        if ($permission === null) {
            $permission = self::insert("INSERT INTO 202_permissions SET $grant");
            self::$addedPermissions[] = $permission;
        }
        self::row('202_role_permission', ['role_id' => self::ROLE, 'permission_id' => (int) $permission]);
        try {
            $own = $setup((string) self::USER);
            self::assertStringContainsString($noCategory, $own, 'the account\'s own network is read');
            self::assertStringNotContainsString($unread, $own);

            foreach ([self::USER . 'abc', ' ' . self::USER, '0' . self::USER, self::USER . '.0', '-' . self::USER] as $typo) {
                $out = $setup($typo);
                self::assertStringContainsString($unread, $out, "`$typo` is refused");
                self::assertStringNotContainsString($noCategory, $out, "`$typo` is not network " . self::USER);
            }
            $offer = self::page($page, ['dni' => self::USER . 'abc', 'get_offer' => '1', 'offer_id' => '5']);
            self::assertStringContainsString($unread, $offer, 'a read of an offer is refused the same');
            self::assertNoKey($offer, 'the offer browser');
        } finally {
            self::q('DELETE FROM 202_role_permission WHERE role_id = ' . self::ROLE . ' AND permission_id = ' . (int) $permission);
        }
    }

    /** @return array<string, string> an edit's fields, the key left empty to keep the saved one */
    private static function edit(int $id, string $network): array
    {
        return [
            'token' => 'SESSION', 'dni_network' => $network, 'dni_network_type' => 'HasOffers',
            'dni_network_name' => 'Renamed (HasOffers)', 'dni_network_api_key' => '',
            'dni_network_affiliate_id' => 'null',
            'editing_dni_network' => '1', 'editing_dni_network_id' => (string) $id,
        ];
    }

    public function testAnEditThatKeepsTheKeyKeepsOnlyTheAccountsOwn(): void
    {
        $theirs = self::stored(self::OTHER);
        $out = self::page(self::PAGE, ['edit_dni_network' => (string) self::OTHER], self::edit(self::OTHER, 'their'));
        self::assertStringContainsString(self::NOT_FOUND, $out, 'another account\'s key is not kept for this one');
        self::assertSame($theirs, self::stored(self::OTHER));
        self::assertNoKey($out, 'the refused edit');

        $mine = self::stored(self::USER);
        // The hosted service is unreachable here, so the page renders no network form to post from:
        // the edit carries the version of the network as the edit form shows it.
        $_SESSION['p202_shown_secret'] = self::SHOWN_SECRET;
        $shown = \Prosper202\User\ShownSettings::version('dni_network', [
            'network' => DniNetworks::oneFor(self::requireScratch(), self::USER, self::USER),
        ]);
        unset($_SESSION['p202_shown_secret']);
        $edit = self::edit(self::USER, 'their') + ['p202_shown' => ['dni_network' => $shown]];
        $out = self::page(self::PAGE, ['edit_dni_network' => (string) self::USER], $edit);
        $different = 'A different network needs its own API key: paste it to save the change.';
        self::assertStringContainsString($different, $out, 'a saved key is not sent to another network');
        self::assertSame($mine, self::stored(self::USER));
        self::assertNoKey($out, 'the refused edit');
    }

    public function testRemovingAnotherAccountsNetworkRemovesNothing(): void
    {
        self::page(self::PAGE, [], ['token' => 'SESSION', 'delete_dni_network' => (string) self::OTHER]);
        self::assertSame('Their DNI', self::stored(self::OTHER)['name']);
    }

    public function testTheReadsAreTheAccountsAndTheProgressRequestCarriesOnlyItsKeys(): void
    {
        $db = self::requireScratch();
        $listed = DniNetworks::listFor($db, self::USER);
        self::assertSame([self::USER], array_column($listed, 'id'));
        self::assertArrayNotHasKey('apiKey', $listed[0]);
        self::assertNotContains(self::MY_KEY, $listed[0]);
        self::assertNull(DniNetworks::oneFor($db, self::USER, self::OTHER));
        self::assertSame(['', self::NOT_FOUND], DniNetworks::keptKey($db, self::USER, self::OTHER, 'their'));
        self::assertSame(['', self::NOT_FOUND], DniNetworks::keptKey($db, self::USER, self::OWNERS_NETWORK, 'owner'));
        self::assertSame([self::MY_KEY, null], DniNetworks::keptKey($db, self::USER, self::USER, 'mine'));
        $elsewhere = DniNetworks::keptKey($db, self::USER, self::USER, 'their');
        self::assertSame('', $elsewhere[0], 'a key is kept only for the network it was saved for');

        self::q("UPDATE 202_users SET install_hash = 'their-hash' WHERE user_id = " . self::OTHER);
        self::q("UPDATE 202_users SET install_hash = 'my-hash' WHERE user_id = " . self::USER);
        $request = DniNetworks::progressRequest($db, self::USER, 'host');
        self::assertNull(DniNetworks::progressRequest($db, 990089, 'host'), 'an account with no row asks nothing');
        self::assertSame(['host' => 'host', 'install_hash' => 'my-hash', 'networks' => [
            ['id' => self::USER, 'networkId' => 'mine', 'api_key' => self::MY_KEY, 'type' => 'HasOffers'],
        ]], $request);
    }

    private static function seedSecrets(): void
    {
        $set = ["cb_verified = 1", "ipqs_api_key = ''"];
        foreach (self::SECRETS as $column => $value) {
            if ($column !== 'shopify_webhook_secret') {
                $set[] = "$column = '" . self::$db->real_escape_string($value) . "'";
            }
        }
        self::q('UPDATE 202_users_pref SET ' . implode(', ', $set) . ' WHERE user_id = ' . self::USER);
        // The Shopify secret is in the sealed store, not a column.
        self::q('DELETE FROM 202_integration_secrets WHERE user_id = ' . self::USER);
        self::q('DELETE FROM 202_integration_secret_events WHERE user_id = ' . self::USER);
        \Tests\Support\StoredShopifySecret::set(self::$db, self::USER, self::SECRETS['shopify_webhook_secret']);
    }

    /** @return array<string, string> the account's integration columns as stored */
    private static function secrets(): array
    {
        $found = self::$db->query('SELECT cb_key, cb_verified, zaxaa_api_signature, user_slack_incoming_webhook,'
            . ' jvzoo_ipn_secret_key, ipqs_api_key, paykickstart_ipn_secret_keys'
            . ' FROM 202_users_pref WHERE user_id = ' . self::USER);
        self::assertInstanceOf(\mysqli_result::class, $found, (string) self::$db->error);
        $row = $found->fetch_assoc();
        self::assertIsArray($row);
        $row['shopify_webhook_secret'] = \Tests\Support\StoredShopifySecret::of(self::$db, self::USER);
        $row['shopify_sealed'] = (string) self::$db->query('SELECT sealed FROM 202_integration_secrets WHERE user_id = '
            . self::USER)->fetch_row()[0];

        return array_map('strval', $row);
    }

    private static function assertNoSecret(string $out, string $what, string ...$more): void
    {
        $paykickstart = explode("\n", self::SECRETS['paykickstart_ipn_secret_keys']);
        foreach ([...array_values(self::SECRETS), ...$paykickstart, ...$more] as $secret) {
            self::assertStringNotContainsString($secret, $out, "$what put a secret into the page");
        }
    }

    /** A save that took redirects: the page is not rendered again (user 1's absence may print a notice). */
    private static function assertRedirected(string $out, string $what): void
    {
        self::assertStringNotContainsString('p202-panel', $out, $what);
    }

    /** @return array<string, string> a card's Save, with $value in its field */
    private static function save(string $flag, string $field, string $value): array
    {
        return ['token' => 'SESSION', $flag => '1', $field => $value];
    }

    /** Saving replaces the whole list, so a card with a saved one says to paste them all. */
    public function testACardThatTakesSeveralSecretsCountsThemAndSaysTheyAreReplacedTogether(): void
    {
        $says = 'Saving replaces every saved one: paste them all.';
        self::assertStringNotContainsString($says, self::page(self::PAGE), 'nothing saved, nothing replaced');
        $two = ['whsec_PageTestSigningSecret0001', 'whsec_PageTestSigningSecret0002'];
        \Tests\Support\StoredShopifySecret::set(self::$db, self::USER, implode("\n", $two), 'stripe_webhook_secrets');
        $out = self::page(self::PAGE);
        self::assertNoSecret($out, 'the Stripe card', ...$two);
        self::assertMatchesRegularExpression('~signing secret:</span>\s*<span data-saved-secret>2 saved<~', $out);
        self::assertSame(1, substr_count($out, $says));
    }

    public function testNoIntegrationSecretReachesThePage(): void
    {
        $out = self::page(self::PAGE);
        self::assertNoSecret($out, 'API integrations');
        self::assertStringContainsString('Saved, ends in CB01', $out, 'ClickBank\'s key, by its last four');
        self::assertStringContainsString('Saved, ends in SL01', $out, 'the Slack webhook');
        self::assertStringContainsString('Saved, ends in JV01', $out, 'the JVZIPN key');
        self::assertStringContainsString('Saved, ends in SH01', $out, 'the Shopify webhook secret');
        self::assertStringNotContainsString('-short', $out, 'a short key shows no ending');
        self::assertMatchesRegularExpression('~Zaxaa API signature:</span>\s*<span data-saved-secret>Saved<~', $out);
        self::assertMatchesRegularExpression('~IPQualityScore API key:</span>\s*<span data-saved-secret>Not saved<~', $out);
        $neverSent = 'Visitors from the EU, the EEA, the UK and Switzerland, and visitors whose country is unknown,'
            . ' are never sent and are not scored.';
        self::assertStringContainsString($neverSent, $out, 'the IPQS card says who is never sent');
        self::assertStringNotContainsString('in real time', $out, 'and no longer promises real-time redirects');
        self::assertStringContainsString("Key ending \u{2026}PK01", $out, 'a long PayKickstart key by its last four');
        self::assertStringContainsString('>Key 2<', $out, 'a short one by its place');
        self::assertStringNotContainsString('8char', $out);
        $fields = 'cb_key|zaxaa_api_signature|user_slack_incoming_webhook|jvzoo_ipn_secret_key|ipqs_api_key'
            . '|shopify_webhook_secret';
        self::assertSame(0, preg_match('~name="(?:' . $fields . ')"[^>]*value="[^"]~', $out), 'no field is filled in');
        self::assertStringContainsString('New ClickBank secret key', $out, 'a saved one is replaced, not shown');
        self::assertMatchesRegularExpression('~name="ipqs_api_key" required~', $out, 'one not saved is asked for');
    }

    /**
     * ZG15: the Telegram card shows the chat and never the token, keeps what
     * is saved when a new bot cannot be tried, and removes it.
     */
    public function testTheTelegramCardShowsTheChatAndRemovesTheBot(): void
    {
        $token = '123456789:AAsecretTokenPart_-secretTokenPart1';
        $store = new \Prosper202\Security\IntegrationSecretStore(new \Prosper202\Database\Connection(self::requireScratch()));
        $name = \Prosper202\Notifications\TelegramBot::NAME;
        $card = static function (string $out): string {
            self::assertSame(
                1,
                preg_match('~<section class="p202-panel h-100" id="telegram">.*?</section>~s', $out, $m)
            );

            return $m[0];
        };
        $post = static fn (string $action, string $token = '', string $chat = ''): array =>
            ['token' => 'SESSION', 'telegram_action' => $action, 'telegram_token' => $token, 'telegram_chat' => $chat];
        $none = $card(self::page(self::PAGE));
        self::assertStringContainsString('Not connected', $none);
        self::assertStringNotContainsString('value="remove"', $none);

        $store->put(self::USER, $name, $token . ' -1001234567890', 0, self::USER, 'page', time());
        try {
            $saved = self::page(self::PAGE);
            self::assertStringContainsString('<span data-telegram-chat>-1001234567890</span>', $card($saved));
            self::assertStringNotContainsString('secretTokenPart', $saved);

            foreach (
                [
                'a token that is none' => [$post('save', 'xoxb-mistyped-secret'), 'This is not a bot&#039;s token.'],
                'a chat that is none' => [$post('save', '', 'my group'), 'A chat ID is a whole number'],
                'no answer from Telegram' => [
                    $post('save', '987654321:AAotherTokenPart_-otherTokenPart12', '7'),
                    'so nothing was saved: ',
                ],
                ] as $what => [$posted, $why]
            ) {
                $out = self::page(self::PAGE, [], $posted);
                self::assertStringContainsString($why, $card($out), $what);
                self::assertStringNotContainsString('mistyped-secret', $out);
                self::assertStringNotContainsString('TokenPart', $out);
                self::assertSame($token . ' -1001234567890', $store->open(self::USER, $name, time())?->current, $what);
            }

            self::assertRedirected(self::page(self::PAGE, [], $post('remove')), 'removed');
            self::assertNull($store->open(self::USER, $name, time()));
            self::assertStringContainsString('Not connected', $card(self::page(self::PAGE)));
        } finally {
            self::q('DELETE FROM 202_integration_secrets WHERE user_id = ' . self::USER . " AND secret_name = '$name'");
        }
    }

    /** The JVZoo card's postback URL is the account's own, and an account that takes only signed postbacks is told it is refused. */
    public function testTheJvzooCardShowsTheAffiliatePostbackUrl(): void
    {
        $shown = static function (): array {
            $out = self::page(self::PAGE);
            self::assertSame(1, preg_match('~<details[^>]*data-jvzoo-s2s>.*?</details>~s', $out, $card));
            self::assertSame(1, preg_match('~data-p202-copy="([^"]+gpb\.php[^"]+)"~', $card[0], $url), $card[0]);

            return [$card[0], html_entity_decode($url[1])];
        };
        [$card, $url] = $shown();
        $store = new \Prosper202\Conversion\PostbackAuth\PostbackAuthStore(new \Prosper202\Database\Connection(self::requireScratch()));
        $token = (string) $store->ensureCredentials(self::USER, time())->token;
        self::assertSame(32, strlen($token));
        $root = substr($url, 0, (int) strpos($url, 'gpb.php'));
        self::assertMatchesRegularExpression('~^https?://[^/]+/(?:.*/)?tracking202/static/$~', $root);
        self::assertSame(\Prosper202\Setup\PostbackCode::jvzooAffiliate($root, $token), $url);
        self::assertStringContainsString('Use this or the Affiliate IPN URL for a product, not both.', $card);
        self::assertStringNotContainsString('data-jvzoo-s2s-refused', $card);

        self::q("UPDATE 202_postback_auth SET auth_mode = 'signed' WHERE user_id = " . self::USER);
        try {
            self::assertStringContainsString('data-jvzoo-s2s-refused', $shown()[0]);
        } finally {
            self::q('DELETE FROM 202_postback_auth WHERE user_id = ' . self::USER);
        }
    }

    public function testAnEmptyFieldKeepsEachSavedSecret(): void
    {
        $before = self::secrets();
        $cards = [
            ['change_cb_key', 'cb_key'],
            ['change_zaxaa_api_signature', 'zaxaa_api_signature'],
            ['change_user_slack_incoming_webhook', 'user_slack_incoming_webhook'],
            ['change_jvzoo_secret_key', 'jvzoo_ipn_secret_key'],
            ['change_shopify_webhook_secret', 'shopify_webhook_secret'],
        ];
        foreach ($cards as [$flag, $field]) {
            foreach (['', '   '] as $empty) {
                $out = self::page(self::PAGE, [], self::save($flag, $field, $empty));
                self::assertRedirected($out, "$field left empty is kept, with no error");
                self::assertSame($before, self::secrets(), "$field left empty changes nothing (cb_verified neither)");
            }
        }

        $out = self::page(self::PAGE, [], self::save('change_ipqs_api_key', 'ipqs_api_key', ''));
        $empty = 'IPQualityScore API key can&#039;t be empty!';
        self::assertStringContainsString($empty, $out, 'nothing saved, nothing kept');
        self::assertNoSecret($out, 'the refused save');
    }

    public function testANewValueReplacesTheSavedOneAndARefusedOneIsNotWrittenBack(): void
    {
        try {
            $out = self::page(self::PAGE, [], self::save('change_cb_key', 'cb_key', 'it-clickbank-rotated-CB02'));
            self::assertRedirected($out, 'a new ClickBank key is saved');
            $after = self::secrets();
            self::assertSame('it-clickbank-rotated-CB02', $after['cb_key']);
            self::assertSame('0', $after['cb_verified'], 'a new ClickBank key is unverified');

            $refused = "it-jvzoo-typed\x01-JV03";
            $out = self::page(self::PAGE, [], self::save('change_jvzoo_secret_key', 'jvzoo_ipn_secret_key', $refused));
            self::assertStringContainsString('has a character that is not text', $out, 'JVZooKey::parse() decides');
            self::assertStringNotContainsString('it-jvzoo-typed', $out, 'what was posted is not written back');
            self::assertNoSecret($out, 'the refused JVZoo save');
            self::assertSame(self::SECRETS['jvzoo_ipn_secret_key'], self::secrets()['jvzoo_ipn_secret_key']);

            $new = self::save('change_jvzoo_secret_key', 'jvzoo_ipn_secret_key', '  it-jvzoo-new-JV04  ');
            $out = self::page(self::PAGE, [], $new);
            self::assertRedirected($out, 'a new JVZoo key is saved');
            self::assertSame('it-jvzoo-new-JV04', self::secrets()['jvzoo_ipn_secret_key'], 'trimmed, as it signs');

            self::q("UPDATE 202_users_pref SET jvzoo_ipn_secret_key = 'two\\nlines-of-key'"
                . ' WHERE user_id = ' . self::USER);
            $out = self::page(self::PAGE, [], self::save('change_jvzoo_secret_key', 'jvzoo_ipn_secret_key', ''));
            self::assertStringContainsString('The saved key cannot be used.', $out, 'an unusable key is not kept');
            self::assertStringNotContainsString('lines-of-key', $out);

            $refused = 'it shopify typed with spaces';
            $out = self::page(self::PAGE, [], self::save('change_shopify_webhook_secret', 'shopify_webhook_secret', $refused));
            self::assertStringContainsString('has a space or a character', $out, 'ShopifyWebhookSecret::parse() decides');
            self::assertStringNotContainsString('typed with spaces', $out, 'what was posted is not written back');
            self::assertSame(self::SECRETS['shopify_webhook_secret'], self::secrets()['shopify_webhook_secret']);

            $listed = ['token' => 'SESSION', 'change_shopify_webhook_secret' => '1', 'shopify_webhook_secret' => ['x']];
            $out = self::page(self::PAGE, [], $listed);
            self::assertStringContainsString('arrived as a list', $out, 'refused by name, not kept as "nothing changed"');
            self::assertSame(self::SECRETS['shopify_webhook_secret'], self::secrets()['shopify_webhook_secret']);

            $new = self::save('change_shopify_webhook_secret', 'shopify_webhook_secret', ' it-shopify-rotated-secret-SH02 ');
            self::assertRedirected(self::page(self::PAGE, [], $new), 'a new Shopify secret is saved');
            self::assertSame('it-shopify-rotated-secret-SH02', self::secrets()['shopify_webhook_secret'], 'trimmed');
            self::assertStringNotContainsString('SH02', self::secrets()['shopify_sealed'], 'sealed at rest');
            $store = new \Prosper202\Security\IntegrationSecretStore(new \Prosper202\Database\Connection(self::$db));
            self::assertSame(['it-shopify-rotated-secret-SH02'], $store->open(self::USER, 'shopify_webhook_secret', time())?->accepted(),
                'replaced with no overlap: the old one stops');

            // Kept verifying for the overlap when asked; a value that is not on or off is refused.
            $odd = $new + ['shopify_keep_old' => 'yes'];
            $odd['shopify_webhook_secret'] = 'it-shopify-rotated-secret-SH03';
            self::assertStringContainsString('arrived as something other than on or off', self::page(self::PAGE, [], $odd));
            self::assertSame('it-shopify-rotated-secret-SH02', self::secrets()['shopify_webhook_secret']);
            $kept = ['shopify_keep_old' => '1', 'shopify_webhook_secret' => 'it-shopify-rotated-secret-SH03'] + $new;
            self::assertRedirected(self::page(self::PAGE, [], $kept), 'rotated with the overlap');
            self::assertSame(['it-shopify-rotated-secret-SH03', 'it-shopify-rotated-secret-SH02'],
                $store->open(self::USER, 'shopify_webhook_secret', time())?->accepted());
            $page = self::page(self::PAGE);
            self::assertStringContainsString('The secret it replaced keeps verifying until', $page);
            self::assertStringContainsString('Saved, ends in SH03', $page);
            self::assertNoSecret($page, 'the rotated card', 'it-shopify-rotated-secret-SH02', 'it-shopify-rotated-secret-SH03');
            self::assertSame(['set', 'replaced', 'rotated'], array_column(self::$db->query('SELECT action FROM 202_integration_secret_events'
                . ' WHERE user_id = ' . self::USER . " AND secret_name = 'shopify_webhook_secret' ORDER BY event_id")->fetch_all(MYSQLI_ASSOC), 'action'));

            // One sealed under a key the server does not have is said so, never shown as none or as a hint.
            self::q("UPDATE 202_integration_secrets SET key_id = 'external:00000000deadbeef' WHERE user_id = " . self::USER);
            $page = self::page(self::PAGE);
            self::assertStringContainsString('Secret unreadable', $page);
            self::assertStringContainsString('Could not be read (the server', $page);
            self::assertStringNotContainsString('ends in SH03', $page);
        } finally {
            self::seedSecrets();
        }
    }

    /** A Shopify save from a page that showed an older sealed secret than the store's saves nothing (ShownSettings). */
    public function testAShopifySaveOverANewerSecretIsRefused(): void
    {
        $store = new \Prosper202\Security\IntegrationSecretStore(new \Prosper202\Database\Connection(self::requireScratch()));
        try {
            $_SESSION['p202_shown_secret'] = self::SHOWN_SECRET;
            $shown = \Prosper202\User\ShownSettings::version('shopify', [
                'version' => $store->version(self::USER, 'shopify_webhook_secret'),
            ]);
            unset($_SESSION['p202_shown_secret']);
            // Saved from another session after this page opened: the same value again still moves the version.
            $store->put(self::USER, 'shopify_webhook_secret', self::SECRETS['shopify_webhook_secret'], 0, self::USER, 'page', time());

            $stale = self::save('change_shopify_webhook_secret', 'shopify_webhook_secret', 'it-shopify-stale-tab-SH09')
                + ['p202_shown' => ['shopify' => $shown]];
            // The refusal is the guard's own: its flash, queued in the session the save ran in.
            $staleFlashes = static fn (): int => count(array_filter(
                glob(self::$sessions . '/sess_*') ?: [],
                static fn (string $f): bool => str_contains((string) file_get_contents($f), 'changed in another window or session after this page')
            ));
            $before = $staleFlashes();
            $out = self::page(self::PAGE, [], $stale);
            self::assertStringNotContainsString('it-shopify-stale-tab', $out);
            self::assertSame(self::SECRETS['shopify_webhook_secret'], self::secrets()['shopify_webhook_secret'],
                'the newer secret is kept');
            self::assertSame($before + 1, $staleFlashes(), 'refused as a save over a newer version');

            $fresh = self::save('change_shopify_webhook_secret', 'shopify_webhook_secret', 'it-shopify-fresh-tab-SH10');
            self::assertRedirected(self::page(self::PAGE, [], $fresh), 'a save from the page as it is now is made');
            self::assertSame('it-shopify-fresh-tab-SH10', self::secrets()['shopify_webhook_secret']);
        } finally {
            unset($_SESSION['p202_shown_secret']);
            self::seedSecrets();
        }
    }

    /** The JVZoo card's choice for the 1.9.56 URL: affiliate unless saved, saved per account, anything else refused. */
    public function testTheJvzooChoiceForTheUrlWithNoRoleIsSaved(): void
    {
        $column = \Prosper202\PaymentNotification\JVZoo\JVZooRole::ROLELESS_COLUMN;
        $choice = static function () use ($column): string {
            $found = self::$db->query("SELECT $column FROM 202_users_pref WHERE user_id = " . self::USER);
            self::assertInstanceOf(\mysqli_result::class, $found);

            return (string) $found->fetch_row()[0];
        };
        try {
            self::assertSame('affiliate', $choice(), 'unset is affiliate');
            $out = self::page(self::PAGE);
            self::assertStringContainsString('How should the 1.9.56 JVZIPN URL', $out);
            self::assertMatchesRegularExpression('~value="affiliate" checked~', $out);
            self::assertStringContainsString('I sell my own product on JVZoo (vendor)', $out);

            $out = self::page(self::PAGE, [], ['token' => 'SESSION', 'change_jvzoo_roleless_role' => '1', $column => 'vendor']);
            self::assertRedirected($out, 'vendor is saved');
            self::assertSame('vendor', $choice());
            self::assertMatchesRegularExpression('~value="vendor" checked~', self::page(self::PAGE));

            $out = self::page(self::PAGE, [], ['token' => 'SESSION', 'change_jvzoo_roleless_role' => '1', $column => 'seller']);
            self::assertSame('vendor', $choice(), 'a value that is neither changes nothing');
            $out = self::page(self::PAGE, [], ['change_jvzoo_roleless_role' => '1', $column => 'affiliate']);
            self::assertSame('vendor', $choice(), 'no token, nothing saved');

            $out = self::page(self::PAGE, [], ['token' => 'SESSION', 'change_jvzoo_roleless_role' => '1', $column => 'affiliate']);
            self::assertRedirected($out, 'affiliate is saved');
            self::assertSame('affiliate', $choice());
        } finally {
            self::q("UPDATE 202_users_pref SET $column = 'affiliate' WHERE user_id = " . self::USER);
        }
    }

    /**
     * The payment cards say what recorded nothing: a card whose
     * notifications are held for their currency names the currency and
     * links the setting and the log, and once the account counts in it
     * offers one button that records them; the JVZoo card of an account
     * whose 1.9.56 URL gets a vendor's notifications offers one button that
     * reads it as a vendor's. With nothing held or logged neither shows,
     * and the 1.9.56 choice is closed.
     */
    public function testThePaymentCardsSayWhatRecordedNothingAndTheirButtonsFixIt(): void
    {
        self::requireScratch();
        $column = \Prosper202\PaymentNotification\JVZoo\JVZooRole::ROLELESS_COLUMN;
        $log = new \Prosper202\InboundLog\InboundLog(self::$db);
        $append = static function (
            string $endpoint,
            int $status,
            string $outcome,
            string $reason,
            array $fields = [],
            int $user = self::USER
        ) use ($log): void {
            self::assertTrue($log->append(
                new \Prosper202\InboundLog\Entry($endpoint, 'POST', $status, $outcome, $reason, $user, fields: $fields)
            ));
        };
        $held = new \Prosper202\PaymentNotification\HeldNotifications(self::$db);
        $hold = static function (string $id, int $click, int $user = self::USER) use ($held): void {
            $order = new \Prosper202\PaymentNotification\Notification(
                \Prosper202\PaymentNotification\NotificationKind::SALE,
                'orders/paid',
                $id,
                null,
                '25.00',
                'EUR',
                $click
            );
            $request = new \Prosper202\PaymentNotification\InboundRequest('POST', 'application/json', []);
            $shopify = new \Prosper202\PaymentNotification\Shopify\ShopifyAdapter(self::$db);
            self::assertTrue($held->hold($user, $shopify, $order, $request, time()));
        };
        $disclosure = static fn (string $open): string
            => '~<details class="p202-disclosure mt-3"' . $open . ' data-jvzoo-roleless-disclosure>~';
        $setting = '202-account/account.php#currency">change the account currency to EUR</a>';
        $save = ['token' => 'SESSION', 'change_jvzoo_roleless_role' => '1', $column => 'vendor'];
        $field = \Prosper202\PaymentNotification\JVZoo\JVZooAdapter::ROLELESS_LOG_FIELD;
        $users = self::USER . ', ' . self::OTHER;
        $click = 99008101;
        $clean = static function () use ($users, $click): void {
            self::q("DELETE FROM 202_inbound_log WHERE user_id IN ($users)");
            self::q("DELETE FROM 202_held_payment_notifications WHERE user_id IN ($users)");
            self::q("DELETE FROM 202_conversion_logs WHERE click_id = $click");
            foreach (['202_clicks', '202_clicks_record', '202_click_latest_visits', '202_dataengine'] as $table) {
                self::q("DELETE FROM $table WHERE click_id = $click");
            }
        };
        $clean();
        try {
            $out = self::page(self::PAGE);
            self::assertStringNotContainsString('data-currency-mismatch', $out);
            self::assertStringNotContainsString('data-held-recordable', $out);
            self::assertStringNotContainsString('data-jvzoo-roleless-notice', $out);
            self::assertMatchesRegularExpression($disclosure(''), $out);

            (new \Prosper202\Click\MysqlClickRepository(new \Prosper202\Database\Connection(self::$db)))->recordClick(
                new \Prosper202\Click\ClickRecord(clickId: $click, userId: self::USER, clickTime: time() - 600)
            );
            $hold('SH-1001', $click);
            $hold('SH-1002', $click);
            // Another account's held notifications and traffic are not this account's.
            $hold('SH-2001', $click, self::OTHER);
            $append('jvzoo', 400, 'malformed', 'refused', [$field => 'affiliate'], self::OTHER);
            $out = self::page(self::PAGE);
            self::assertSame(1, substr_count($out, 'data-currency-mismatch'));
            self::assertStringContainsString('data-currency-mismatch="shopify"', $out);
            $warning = '<strong>2 notifications from Shopify in EUR recorded nothing</strong>';
            self::assertStringContainsString($warning, $out);
            self::assertStringContainsString('this account counts in USD', $out);
            self::assertStringContainsString($setting, $out);
            // This role has API Integrations and not Setup: no link to a log it cannot open
            // (CurrencyMismatchNoticeLinksTest draws it for a role that can).
            self::assertStringNotContainsString('inbound_log.php?outcome=currency_mismatch', $out);
            self::assertStringNotContainsString('data-held-recordable', $out);
            self::assertStringNotContainsString('data-jvzoo-roleless-notice', $out);

            // The account now counts in EUR: the warning goes, and the card offers to record them.
            self::q("UPDATE 202_users_pref SET user_account_currency = 'EUR' WHERE user_id = " . self::USER);
            $out = self::page(self::PAGE);
            self::assertStringNotContainsString('data-currency-mismatch', $out);
            self::assertStringContainsString('<strong>2 notifications in EUR are held</strong>', $out);
            $button = '~<form method="post" action="[^"]*#shopify" class="mt-2" data-record-held>(.*?)</form>~s';
            self::assertSame(1, preg_match($button, $out, $form));
            self::assertStringContainsString('name="token"', $form[1]);
            self::assertStringContainsString('name="record_held_notifications" value="shopify"', $form[1]);

            // No token: nothing recorded. With it: both orders, on the click, once however often it is pressed.
            self::page(self::PAGE, [], ['record_held_notifications' => 'shopify']);
            self::assertSame(2, $held->counts(self::USER)['shopify']['EUR']['count']);
            $record = ['token' => 'SESSION', 'record_held_notifications' => 'shopify'];
            self::assertRedirected(self::page(self::PAGE, [], $record), 'the button records the held orders');
            self::page(self::PAGE, [], $record);
            $found = self::$db->query('SELECT transaction_id, user_id, source FROM 202_conversion_logs'
                . " WHERE click_id = $click ORDER BY conv_id");
            self::assertInstanceOf(\mysqli_result::class, $found);
            self::assertSame(
                [['SH-1001', (string) self::USER, 'shopify'], ['SH-1002', (string) self::USER, 'shopify']],
                $found->fetch_all(MYSQLI_NUM)
            );
            self::assertSame([], $held->counts(self::USER));
            self::assertSame(1, $held->counts(self::OTHER)['shopify']['EUR']['count']);
            self::assertStringNotContainsString('data-held-recordable', self::page(self::PAGE));
            self::page(self::PAGE, [], ['token' => 'SESSION', 'record_held_notifications' => 'jvzoo']);

            $append('jvzoo', 200, 'recorded', 'Recorded.', [$field => 'vendor_no_affiliate']);
            $append('jvzoo', 400, 'malformed', 'refused', [$field => 'affiliate']);
            $append('jvzoo', 400, 'malformed', 'refused', [$field => 'affiliate']);
            // A test moves no money, and a URL that names its role is not the 1.9.56 URL.
            $append('jvzoo', 200, 'test', 'A test.', [$field => 'affiliate']);
            $append('jvzoo', 400, 'malformed', 'refused');
            $out = self::page(self::PAGE);
            self::assertStringContainsString('data-jvzoo-roleless-notice', $out);
            self::assertStringContainsString('1 named no affiliate and was read as a vendor’s; 2 named an affiliate,'
                . ' were read as an affiliate’s and recorded nothing.', $out);
            self::assertMatchesRegularExpression($disclosure(' open'), $out);
            $button = '~<form method="post" action="[^"]*#jvzoo" class="mt-2" data-jvzoo-read-as-vendor>(.*?)</form>~s';
            self::assertSame(1, preg_match($button, $out, $form));
            self::assertStringContainsString('name="token"', $form[1]);
            self::assertStringContainsString('name="change_jvzoo_roleless_role" value="1"', $form[1]);
            self::assertStringContainsString('name="' . $column . '" value="vendor"', $form[1]);

            // The button's post: saved, and the card stops asking.
            self::assertRedirected(self::page(self::PAGE, [], $save), 'the button saves vendor');
            $out = self::page(self::PAGE);
            self::assertMatchesRegularExpression('~value="vendor" checked~', $out);
            self::assertStringNotContainsString('data-jvzoo-roleless-notice', $out);
        } finally {
            self::q("UPDATE 202_users_pref SET $column = 'affiliate', user_account_currency = 'USD'"
                . ' WHERE user_id = ' . self::USER);
            $clean();
        }
    }

    /**
     * The postback card's "who would be refused" notes link Setup › Inbound
     * Log only for a role that opens it: a role with API Integrations and no
     * Setup would land on the page that shows it the Shopify refunds alone.
     * 51 senders that came without the token, each its own campaign, so the
     * card both says they are refused and that more are not listed.
     */
    public function testTheReadinessNotesLinkTheLogOnlyForASetupRole(): void
    {
        self::requireScratch();
        $campaigns = [];
        $now = time();
        try {
            self::q('INSERT INTO 202_postback_auth SET user_id = ' . self::USER
                . ", auth_mode = 'token', updated_at = $now ON DUPLICATE KEY UPDATE auth_mode = 'token'");
            for ($i = 0; $i <= \Prosper202\Conversion\PostbackAuth\PostbackAuthReadiness::MAX_SENDERS; $i++) {
                $public = 99008700 + $i;
                $campaigns[] = self::insert('INSERT INTO 202_aff_campaigns SET user_id = ' . self::USER
                    . ", aff_network_id = 0, aff_campaign_name = 'Demo store offer $i'"
                    . ", aff_campaign_url = 'https://shop.example.com/', aff_campaign_payout = 0, aff_campaign_time = 1"
                    . ", aff_campaign_foreign_payout = 0, aff_campaign_id_public = $public");
                self::q('INSERT INTO 202_inbound_log SET user_id = ' . self::USER
                    . ", received_at = $now, endpoint = 'pb',"
                    . " method = 'GET', http_status = 403, outcome = 'unauthenticated', auth = 'none',"
                    . ' fields = ' . self::str((string) json_encode(['acip' => (string) $public])));
            }

            $integrationsOnly = self::page(self::PAGE);
            self::assertStringContainsString('data-postback-ready="no"', $integrationsOnly, 'sanity: refused');
            $more = 'more with fewer requests are not listed';
            self::assertStringContainsString($more, $integrationsOnly, 'sanity: more than are listed');
            self::assertStringNotContainsString('inbound_log.php?outcome=unauthenticated', $integrationsOnly);
            self::assertStringNotContainsString('setup/inbound_log.php"', $integrationsOnly);

            $grant = "permission_description = 'access_to_setup_section'";
            $found = self::$db->query("SELECT permission_id FROM 202_permissions WHERE $grant");
            $setup = $found instanceof \mysqli_result ? ($found->fetch_row()[0] ?? null) : null;
            if ($setup === null) {
                $setup = self::insert("INSERT INTO 202_permissions SET $grant");
                self::$addedPermissions[] = $setup;
            }
            self::row('202_role_permission', ['role_id' => self::ROLE, 'permission_id' => (int) $setup]);
            $withSetup = self::page(self::PAGE);
            self::assertStringContainsString('inbound_log.php?outcome=unauthenticated', $withSetup);
            self::assertStringContainsString('setup/inbound_log.php">Inbound Log</a> has every request', $withSetup);
        } finally {
            self::q('DELETE FROM 202_role_permission WHERE role_id = ' . self::ROLE . ' AND permission_id IN'
                . ' (SELECT permission_id FROM 202_permissions'
                . " WHERE permission_description = 'access_to_setup_section')");
            self::q('DELETE FROM 202_inbound_log WHERE user_id = ' . self::USER);
            self::q('DELETE FROM 202_postback_auth WHERE user_id = ' . self::USER);
            if ($campaigns !== []) {
                self::q('DELETE FROM 202_aff_campaigns WHERE aff_campaign_id IN (' . implode(', ', $campaigns) . ')');
            }
        }
    }

    public function testTheProgressEndpointAsksAboutTheAccountsOwnNetworks(): void
    {
        $endpoint = '202-account/ajax/dni.php';
        $out = self::page($endpoint, ['getProgress' => 'true']);
        $sent = 'it built a request for the account\'s importing network and sent it';
        self::assertSame('The DNI service could not be reached.', trim($out), $sent);

        self::q('UPDATE 202_dni_networks SET processed = 1 WHERE id = ' . self::USER);
        try {
            $none = self::page($endpoint, ['getProgress' => 'true']);
        } finally {
            self::q('UPDATE 202_dni_networks SET processed = 0 WHERE id = ' . self::USER);
        }
        self::assertSame('{"data":[]}', trim($none), 'another account\'s importing network is not asked about');

        $refused = self::page($endpoint, ['getProgress' => 'true'], [], self::OTHER);
        $permission = "does not have the 'access_to_api_integrations' permission";
        self::assertStringContainsString($permission, $refused, 'the endpoint asks for the page\'s permission');
    }
}
