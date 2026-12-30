<?php

declare(strict_types=1);

namespace Tests\Analyze;

use Api\V3\Controllers\UsersController;
use PHPUnit\Framework\TestCase;
use Prosper202\Bids\CampaignEconomics;
use Prosper202\Bids\Evidence;
use Prosper202\Database\Connection;
use Tests\Support\ScratchDir;

/**
 * Analyze › Target Bids run as the signed-in account against the scratch
 * database (tests/Setup/fixtures/page-runner.php): the page shows the bids
 * the campaign's own traffic gives, a try shows other figures and saves
 * nothing, a save stores them for the campaign, and a post without the
 * session's token changes nothing.
 *
 * The campaign pays 30 a lead and took 1,000 clicks and 20 leads from two
 * sources: 600 clicks and 18 leads at 0.70 a click, and 400 and 2 at 0.20.
 * A second campaign spent less (100 clicks, 1 lead, 10 of cost), so the
 * page opens on the first when none is picked.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class TargetBidsPageIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use \Tests\Ltv\GrantsLtvRole;

    private const OWNER = 990951;
    private const ROLE = 990951;
    private const PAGE = 'tracking202/analyze/target_bids.php';

    private static string $sessions = '';
    private static int $campaign = 0;
    private static int $smaller = 0;

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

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
        self::$db->query("SET SESSION sql_mode=''");
        self::seed();
        self::$db->query(self::$strict);
        self::$sessions = sys_get_temp_dir() . '/p202-target-bids-page-' . getmypid();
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
            self::$db->close();
            self::$db = null;
        }
        ScratchDir::remove(self::$sessions);
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q("UPDATE 202_users_pref SET user_pref_time_predefined = 'alltime', user_account_currency = 'USD'"
            . ' WHERE user_id = ' . self::OWNER);
        self::q('DELETE FROM 202_currency_changes WHERE user_id = ' . self::OWNER);
        self::q('DELETE FROM 202_campaign_economics WHERE user_id = ' . self::OWNER);
    }

    private static function cleanUp(): void
    {
        $owner = self::OWNER;
        self::revokeLtvRole($owner, self::ROLE);
        self::q("DELETE FROM 202_user_role WHERE user_id = $owner");
        $tables = [
            '202_users', '202_users_pref', '202_aff_campaigns', '202_ppc_networks', '202_dataengine',
            '202_campaign_economics', '202_conversion_logs', '202_currency_changes',
        ];
        foreach ($tables as $table) {
            self::q("DELETE FROM $table WHERE user_id = $owner");
        }
    }

    private static function seed(): void
    {
        $owner = self::OWNER;
        self::user($owner);
        self::row('202_users_pref', ['user_id' => $owner]);
        self::q("UPDATE 202_users SET install_hash = 'bidspage-install', p202_customer_api_key = 'page-runner'"
            . " WHERE user_id = $owner");
        self::grantLtvRole($owner, self::ROLE);
        self::$campaign = self::insert("INSERT INTO 202_aff_campaigns SET user_id = $owner, aff_network_id = 0,"
            . " aff_campaign_name = 'Starter plan', aff_campaign_url = 'https://shop.example/',"
            . ' aff_campaign_payout = 30,'
            . ' aff_campaign_foreign_payout = 0, aff_campaign_time = 0');
        $networks = "INSERT INTO 202_ppc_networks SET user_id = $owner, ppc_network_time = 0, ppc_network_name = ";
        $search = self::insert($networks . "'bidspage search'");
        $social = self::insert($networks . "'bidspage social'");
        self::$smaller = self::insert("INSERT INTO 202_aff_campaigns SET user_id = $owner, aff_network_id = 0,"
            . " aff_campaign_name = 'Trial plan', aff_campaign_url = 'https://shop.example/trial',"
            . ' aff_campaign_payout = 30, aff_campaign_foreign_payout = 0, aff_campaign_time = 0');
        $rows = [
            [99095101, $search, 600, 18, 900, 420, self::$campaign],
            [99095102, $social, 400, 2, 100, 80, self::$campaign],
            [99095103, $search, 100, 1, 30, 10, self::$smaller],
        ];
        foreach ($rows as [$click, $network, $clicks, $leads, $income, $cost, $campaign]) {
            $at = time() - 3600;
            self::q("INSERT INTO 202_dataengine SET user_id = $owner, click_id = $click,"
                . " click_time = $at"
                . ", aff_campaign_id = $campaign, ppc_network_id = $network, country_id = 0,"
                . ' ppc_account_id = 0, landing_page_id = 0, keyword_id = 0, ip_id = 0, click_referer_site_url_id = 0,'
                . " device_id = 0, click_filtered = 0, click_bot = 0, click_lead = $leads, payout = 0,"
                . " clicks = $clicks, click_out = $clicks, leads = $leads, income = $income, cost = $cost");
            self::q("INSERT INTO 202_conversion_logs SET user_id = $owner, click_id = $click, campaign_id = $campaign,
                click_time = $at, conv_time = $at, click_payout = $income, time_difference = '',
                user_agent = '', pixel_type = 0, currency = 'USD', dedupe_key = 'bids-page:$click'");
        }
    }

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     * @param bool $redirects the request ends in a redirect, so prints nothing
     */
    private static function page(array $get = [], array $post = [], bool $redirects = false, string $page = self::PAGE, string &$err = ''): string
    {
        $env = [
            'P202_TEST_REPORT_USER' => (string) self::OWNER,
            'P202_TEST_SESSION_DIR' => self::$sessions,
            'P202_TEST_GET' => (string) json_encode((object) $get),
            'P202_TEST_POST' => (string) json_encode((object) $post),
        ] + getenv();
        $proc = proc_open(
            [
                PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED',
                dirname(__DIR__) . '/Setup/fixtures/page-runner.php', $page,
            ],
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
        self::assertStringNotContainsString('Fatal error', $out . $err, $err);
        self::assertStringNotContainsString('Warning', $err, 'the page warned: ' . $err);
        self::assertSame(
            $redirects,
            trim($out) === '',
            $redirects ? 'a save answers with a redirect, not a page' : 'the page printed nothing: ' . $err
        );

        return $out;
    }

    /** The text of the tile whose label is $label. */
    private static function tile(string $html, string $label): string
    {
        self::assertSame(
            1,
            preg_match(
                '~<div class="p202-tile__label">' . preg_quote($label, '~')
                    . '</div><div class="p202-tile__value">(.*?)</div>~s',
                $html,
                $m
            ),
            "the page has a $label tile"
        );

        return trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** @return array<string, mixed> */
    private static function figures(array $changes): array
    {
        return array_replace([
            'token' => 'SESSION',
            'aff_campaign_id' => (string) self::$campaign,
            'economics_currency_version' => 'USD:0',
            'model' => 'subscription',
            'order_value' => '49',
            'monthly_churn_pct' => '6',
            'repeat_orders_per_year' => '',
            'horizon_months' => '',
            'gross_margin_pct' => '80',
            'payment_fees_pct' => '',
            'refund_rate_pct' => '',
            'fixed_cost_per_customer' => '',
            'conv_rate_pct' => '',
            'close_rate_pct' => '',
            'keep_profit_pct' => '30',
            'current_cpc' => '',
        ], $changes);
    }

    private function saved(): ?array
    {
        return (new CampaignEconomics(new Connection(self::$db)))->load(self::OWNER, self::$campaign);
    }

    public function testThePageShowsTheBidsTheCampaignsTrafficGives(): void
    {
        $html = self::page(['aff_campaign_id' => (string) self::$campaign]);

        // 20 leads in 1,000 clicks, taken at the 20th percentile of its
        // posterior (the other campaign's 1 sale is too few to lean on).
        $rate = Evidence::conversionRate(20, 1000, null, null)['lower'];
        self::assertSame('$' . number_format(35 * $rate, 2), self::tile($html, 'Target CPC'));
        self::assertSame('$0.58', self::tile($html, 'Target CPC'), 'not the 0.70 the raw 2% gave');
        self::assertSame('$35.00', self::tile($html, 'Target cost per customer'));
        self::assertStringContainsString('No ad platforms given', $html, 'no CTR is made up for a platform');
        self::assertStringNotContainsString('Google Search', $html);
        self::assertMatchesRegularExpression('~id="bids-sources".*Too few sales to judge~s', $html, 'social: 2 sales');
        self::assertMatchesRegularExpression('~id="bids-sources".*bidspage search.*bidspage social~s', $html);
        self::assertStringContainsString('id="bids-drivers"', $html);
        self::assertStringContainsString('name="token" value="p202pagerunnertoken"', $html);
        self::assertStringContainsString('Save for this campaign', $html, 'the account may change Setup');
    }

    public function testWithNoCampaignPickedThePageOpensOnTheOneThatSpentMost(): void
    {
        $html = self::page();

        self::assertSame('$0.58', self::tile($html, 'Target CPC'));
        self::assertStringContainsString('Showing the campaign with the most spend in this range', $html);
        self::assertMatchesRegularExpression(
            '~<option value="' . self::$campaign . '" selected>Starter plan</option>~',
            $html
        );
    }

    public function testATryShowsTheFiguresAndSavesNothing(): void
    {
        $html = self::page([], self::figures(['act' => 'try']));

        self::assertStringContainsString('These bids use the figures you tried. Nothing was saved.', $html);
        self::assertSame('$3.84', self::tile($html, 'Target CPC'));
        self::assertSame('6.3 mo', self::tile($html, 'Payback at target'));
        self::assertNull($this->saved());
    }

    public function testASaveStoresTheFiguresForTheCampaign(): void
    {
        self::page([], self::figures(['act' => 'save']), true);

        $saved = $this->saved();
        self::assertNotNull($saved, 'the save stored the figures');
        self::assertSame(
            array_replace(CampaignEconomics::none(), [
                'model' => 'subscription', 'order_value' => 49.0, 'monthly_churn_pct' => 6.0,
                'gross_margin_pct' => 80.0, 'keep_profit_pct' => 30.0,
            ]),
            $saved
        );
        $html = self::page(['aff_campaign_id' => (string) self::$campaign, 'saved' => '1']);
        self::assertSame('$3.84', self::tile($html, 'Target CPC'), 'the saved figures give the bids');
    }

    public function testAPostWithoutTheSessionsTokenChangesNothing(): void
    {
        $html = self::page([], self::figures(['act' => 'save', 'token' => 'not-the-token']));

        self::assertStringContainsString('Invalid or expired form token', $html);
        self::assertNull($this->saved());
    }

    /**
     * A read that fails on the server is logged with its cause, and the page
     * says to try again: never the API's bare "Internal server error".
     *
     * @dataProvider reportPages
     * @param array<string, string> $get
     */
    public function testAReportTheServerCannotReadIsLoggedAndSaysSo(string $page, array $get, string $table, string $says): void
    {
        $err = '';
        self::q("RENAME TABLE $table TO {$table}_away");
        try {
            $html = self::page($get, [], false, $page, $err);
        } finally {
            self::q("RENAME TABLE {$table}_away TO $table");
        }

        self::assertStringContainsString($says . ' could not be worked out. Try again in a moment', $html);
        self::assertStringNotContainsString('Internal server error', $html);
        self::assertMatchesRegularExpression('~Analyze [a-z ]+: the report failed: ~', $err);
        self::assertStringContainsString($table, $err, 'the log names what could not be read');
    }

    /** @return array<string, array{string, array<string, string>, string, string}> */
    public static function reportPages(): array
    {
        return [
            'target bids' => [self::PAGE, [], '202_customers', 'The bids'],
            'cohort curves' => ['tracking202/analyze/cohort_curves.php', [], '202_revenue_events', 'The cohort curves'],
            'payback' => ['tracking202/analyze/payback.php', ['gross_margin_pct' => '80'], '202_revenue_events', 'The payback'],
        ];
    }

    public function testUnreconciledIncomeCannotSetATargetOnThePage(): void
    {
        $click = 99095101;
        self::q("UPDATE 202_dataengine SET income = 901 WHERE user_id = " . self::OWNER . " AND click_id = $click");
        try {
            $html = self::page(['aff_campaign_id' => (string) self::$campaign]);
            self::assertStringContainsString('Campaign revenue could not be verified in the account currency', $html);
            self::assertStringNotContainsString('>Target CPC</div>', $html);
        } finally {
            self::q("UPDATE 202_dataengine SET income = 900 WHERE user_id = " . self::OWNER . " AND click_id = $click");
        }
    }

    public function testAFormFromBeforeACurrencyChangeCannotRestoreItsOldAmounts(): void
    {
        $old = self::figures(['act' => 'save', 'order_value' => '100', 'fixed_cost_per_customer' => '10']);
        self::page([], $old, true);
        $usd = self::page();
        self::assertSame('USD:0', self::formVersion($usd));

        self::changeCurrency('EUR');
        self::assertNull($this->saved()['order_value']);
        self::assertNull($this->saved()['fixed_cost_per_customer']);

        $eur = self::page([], array_replace($old, ['gross_margin_pct' => '70']));
        self::assertStringContainsString('The account currency changed.', $eur);
        self::assertStringStartsWith('EUR:', self::formVersion($eur));
        self::assertNull($this->saved()['order_value']);
        self::assertNull($this->saved()['fixed_cost_per_customer']);
        self::assertSame(80.0, $this->saved()['gross_margin_pct']);

        self::page([], array_replace($old, [
            'economics_currency_version' => self::formVersion($eur),
            'order_value' => '85',
            'fixed_cost_per_customer' => '8',
        ]), true);
        self::assertSame(85.0, $this->saved()['order_value']);
        self::assertSame(8.0, $this->saved()['fixed_cost_per_customer']);

        self::changeCurrency('USD');
        $usdAgain = self::page([], array_replace($old, ['gross_margin_pct' => '71']));
        self::assertStringContainsString('The account currency changed.', $usdAgain);
        self::assertStringStartsWith('USD:', self::formVersion($usdAgain));
        self::assertNotSame(self::formVersion($usd), self::formVersion($usdAgain));
        self::assertNull($this->saved()['order_value']);
        self::assertNull($this->saved()['fixed_cost_per_customer']);
        self::assertSame(80.0, $this->saved()['gross_margin_pct']);

        self::page([], array_replace($old, [
            'economics_currency_version' => self::formVersion($usdAgain),
            'order_value' => '93',
            'fixed_cost_per_customer' => '9',
        ]), true);
        self::assertSame(93.0, $this->saved()['order_value']);
        self::assertSame(9.0, $this->saved()['fixed_cost_per_customer']);
    }

    public function testAStaleTrialCannotRelabelOldCurrencyAmounts(): void
    {
        $trial = self::figures(['act' => 'try', 'order_value' => '100', 'fixed_cost_per_customer' => '10']);
        $usd = self::page([], $trial);
        // The campaign's measured click-to-sale rate, read at its cautious quantile.
        self::assertSame('$7.73', self::tile($usd, 'Target CPC'));
        self::assertStringContainsString('These bids use the figures you tried.', $usd);

        self::changeCurrency('EUR');
        $stale = self::page([], $trial);
        self::assertStringContainsString('The account currency changed.', $stale);
        self::assertStringNotContainsString('These bids use the figures you tried.', $stale);
        self::assertStringNotContainsString('€7.73', $stale);

        $staleCpc = self::page([], array_replace($trial, [
            'order_value' => '',
            'fixed_cost_per_customer' => '',
            'current_cpc' => '2.50',
        ]));
        self::assertStringContainsString('The account currency changed.', $staleCpc);
        self::assertStringNotContainsString('These bids use the figures you tried.', $staleCpc);

        $fresh = self::page([], array_replace($trial, [
            'economics_currency_version' => self::formVersion($stale),
            'order_value' => '85',
            'fixed_cost_per_customer' => '8',
        ]));
        self::assertSame('€6.57', self::tile($fresh, 'Target CPC'));
        self::assertStringContainsString('These bids use the figures you tried.', $fresh);
        self::assertNull($this->saved());
    }

    private static function formVersion(string $html): string
    {
        self::assertSame(1, preg_match('/name="economics_currency_version" value="([^"]+)"/', $html, $matches));

        return $matches[1];
    }

    private static function changeCurrency(string $currency): void
    {
        (new UsersController(self::$db))->updatePreferences(
            self::OWNER,
            ['user_account_currency' => $currency],
            static fn (string $from, string $to, string $payout): array => ['exchange_payout' => $payout]
        );
    }

    public function testABadFigureIsNamedAndNothingIsSaved(): void
    {
        $html = self::page([], self::figures(['act' => 'save', 'order_value' => '49abc']));

        self::assertStringContainsString('The figures were not saved: see the fields marked below.', $html);
        self::assertStringContainsString('is-invalid', $html);
        self::assertNull($this->saved());
    }
}
