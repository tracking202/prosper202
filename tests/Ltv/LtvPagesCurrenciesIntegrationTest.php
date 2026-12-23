<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Tests\Support\ScratchDir;

/**
 * The Customer LTV pages of a EUR account with a customer paid in EUR and
 * USD: every amount has its currency's symbol, the dollars are on a line of
 * their own, and no page prints the two added (130, or 25 of MRR). Each page
 * runs as the account in a process of its own.
 *
 * Needs a 202-config.php (connect.php exits without one) and P202_TEST_DB_*.
 *
 * @group integration
 */
final class LtvPagesCurrenciesIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;
    use GrantsLtvRole;

    private const USER = 990971;
    private const ANN = 97101;
    private const COMPANY = 97102;
    private const PRODUCT = 97103;
    private const TABLES = ['202_revenue_line_items', '202_revenue_events', '202_subscriptions', '202_customers', '202_companies', '202_products'];

    private static string $sessions = '';

    /** @var list<string>|null 202_version as this class found it, put back after */
    private static ?array $versions = null;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        if (!is_file($root . '/202-config.php')) {
            self::markTestSkipped('No 202-config.php: connect.php would exit before any page ran.');
        }
        if (!self::connectScratch()) {
            return;
        }
        require_once $root . '/202-config/version.php';
        self::$versions = array_column(self::$db->query('SELECT version FROM 202_version')->fetch_all(MYSQLI_ASSOC), 'version');
        self::q('DELETE FROM 202_version');
        self::row('202_version', ['version' => PROSPER202_VERSION]);
        self::cleanUp();
        self::user(self::USER);
        self::row('202_users_pref', ['user_id' => self::USER, 'user_account_currency' => 'EUR']);
        self::grantLtvRole(self::USER, self::USER);
        self::q("UPDATE 202_users SET p202_customer_api_key = 'page-runner' WHERE user_id = " . self::USER);
        self::$sessions = sys_get_temp_dir() . '/p202-ltv-currencies-' . getmypid();
        if (!is_dir(self::$sessions) && !mkdir(self::$sessions, 0700)) {
            throw new \RuntimeException('could not create ' . self::$sessions);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::q('DELETE FROM 202_version');
            foreach (self::$versions ?? [] as $version) {
                self::row('202_version', ['version' => $version]);
            }
        }
        ScratchDir::remove(self::$sessions);
    }

    private static function cleanUp(): void
    {
        self::revokeLtvRole(self::USER, self::USER);
        foreach ([...self::TABLES, '202_users_pref', '202_users'] as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
    }

    /** Ann paid EUR 100 and 30 more, and has a EUR 20 subscription and one of 5; the second of each in $other. */
    private static function seed(string $other): void
    {
        self::requireScratch();
        $t = time();
        $own = ['user_id' => self::USER, 'created_at' => $t];
        foreach (self::TABLES as $table) {
            self::q("DELETE FROM $table WHERE user_id = " . self::USER);
        }
        self::row('202_companies', $own + ['company_id' => self::COMPANY, 'name' => 'Acme', 'normalized_name' => 'acme', 'updated_at' => $t]);
        self::row('202_products', $own + ['product_id' => self::PRODUCT, 'external_product_id' => 'sku', 'name' => 'Book', 'price' => 7, 'currency' => $other, 'updated_at' => $t]);
        self::row('202_customers', $own + ['customer_id' => self::ANN, 'primary_ref' => 'ann-1', 'first_name' => 'Ann', 'company' => 'Acme',
            'company_id' => self::COMPANY, 'first_seen_time' => $t, 'last_activity_time' => $t, 'order_count' => 2, 'total_revenue' => 130,
            'mrr' => 25, 'active_subscription_count' => 2, 'updated_at' => $t]);
        foreach ([[100, 20, 'EUR'], [30, 5, $other]] as $i => [$amount, $mrr, $currency]) {
            self::row('202_revenue_events', $own + ['event_id' => 971100 + $i, 'customer_id' => self::ANN, 'event_type' => 'purchase',
                'amount' => $amount, 'currency' => $currency, 'occurred_at' => $t, 'source' => 'api']);
            self::row('202_revenue_line_items', $own + ['event_id' => 971100 + $i, 'product_id' => self::PRODUCT, 'quantity' => 1, 'amount' => $amount]);
            self::row('202_subscriptions', $own + ['customer_id' => self::ANN, 'external_sub_id' => "sub-$i", 'plan_name' => "Plan $i", 'amount' => $mrr, 'mrr' => $mrr,
                'currency' => $currency, 'status' => 'active', 'started_at' => $t, 'current_period_start' => $t, 'current_period_end' => $t + 86400, 'updated_at' => $t]);
        }
    }

    /** @return iterable<string, array{string, array<string, string>, list<string>}> page, query, what a mixed account's page says */
    public static function pages(): iterable
    {
        $customer = ['customer_id' => (string) self::ANN];
        yield 'the report' => ['tracking202/ajax/sort_ltv.php', [], ['Revenue €100.00 USD 30.00', 'Avg LTV –', 'MRR €20.00 USD 5.00', 'Part of this revenue was recorded in other currencies']];
        yield 'the overview tiles' => ['tracking202/ajax/ltv_snapshot.php', [], ['€100.00 USD 30.00', '–', '€20.00 USD 5.00']];
        yield 'a customer' => ['tracking202/ajax/ltv_customer.php', $customer, ['Lifetime Revenue €100.00 USD 30.00', 'Avg Order –', 'MRR €20.00 USD 5.00', '$30.00', '$5.00']];
        yield 'companies' => ['tracking202/ajax/ltv_companies.php', [], ['€100.00 USD 30.00', '€20.00 USD 5.00']];
        yield 'a company' => ['tracking202/ajax/ltv_company.php', ['company' => 'Acme'], ['€100.00 USD 30.00', '€20.00 USD 5.00']];
        yield 'products' => ['tracking202/ajax/ltv_products.php', [], ['€100.00 USD 30.00', '$7.00']];
        yield 'subscriptions' => ['tracking202/ajax/ltv_subscriptions.php', [], ['MRR €20.00 USD 5.00', 'ARR €240.00', '€100.00 USD 30.00', '$5.00']];
        yield 'the download' => ['tracking202/analyze/ltv_download.php', [], ['100.00 0.00 2 20.00 EUR', '30.00 0.00 5.00 USD']];
    }

    /**
     * @dataProvider pages
     * @param array<string, string> $query
     * @param list<string> $says
     */
    public function testAPageShowsEachCurrencyApart(string $page, array $query, array $says): void
    {
        self::seed('USD');
        $text = self::readPage($page, $query);
        foreach ($says as $said) {
            self::assertStringContainsString($said, $text);
        }
        self::assertDoesNotMatchRegularExpression('/(?<!\d)(130\.00|25\.00|65\.00)/', $text, 'EUR and USD added');
    }

    /**
     * Ann, paid in euros alone, pays USD 500 and starts a USD 50 subscription
     * while the page is between reading her account's currencies and its
     * sums: the page is the one from before the sale. Read apart, it showed
     * the dollars as 500 more euros.
     *
     * @dataProvider pages
     * @param array<string, string> $query
     */
    public function testASaleRecordedWhileAPageIsReadIsNotOnIt(string $page, array $query): void
    {
        self::seed('EUR');
        $before = self::readPage($page, $query);
        $t = time();
        self::q('LOCK TABLES 202_customers WRITE, 202_revenue_line_items WRITE');
        try {
            [$proc, $pipes] = self::startPage($page, $query);
            self::waitUntilAThreadWaitsForTheLock();
            $other = mysqli_connect((string) getenv('P202_TEST_DB_HOST'), (string) getenv('P202_TEST_DB_USER'), (string) getenv('P202_TEST_DB_PASS'),
                (string) getenv('P202_TEST_DB_NAME'), (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
            $other->query("INSERT INTO 202_revenue_events (event_id, user_id, created_at, customer_id, currency, event_type, amount, occurred_at, source)
                VALUES (971120, " . self::USER . ", $t, " . self::ANN . ", 'USD', 'purchase', 500, $t, 'api')");
            $other->query('INSERT INTO 202_subscriptions (user_id, created_at, customer_id, currency, external_sub_id, amount, mrr, status, started_at, current_period_start, current_period_end, updated_at)
                VALUES (' . self::USER . ", $t, " . self::ANN . ", 'USD', 'sub-mid', 50, 50, 'active', $t, $t, $t + 86400, $t)");
            $other->close();
            self::row('202_revenue_line_items', ['user_id' => self::USER, 'created_at' => $t, 'event_id' => 971120, 'product_id' => self::PRODUCT, 'quantity' => 1, 'amount' => 500]);
            self::q('UPDATE 202_customers SET total_revenue = total_revenue + 500, order_count = order_count + 1, mrr = mrr + 50, active_subscription_count = active_subscription_count + 1
                WHERE customer_id = ' . self::ANN);
        } finally {
            self::q('UNLOCK TABLES');
        }
        self::assertSame($before, self::finishPage($page, $proc, $pipes));
        self::assertStringContainsString('500.00', self::readPage($page, $query), 'the next one shows the sale');
    }

    /** The page has read its currencies and stands at the sums. */
    private static function waitUntilAThreadWaitsForTheLock(): void
    {
        for ($i = 0; $i < 200; $i++) {
            foreach (self::$db->query('SHOW PROCESSLIST')->fetch_all(MYSQLI_ASSOC) as $thread) {
                if ($thread['db'] === getenv('P202_TEST_DB_NAME') && str_contains((string) $thread['State'], 'metadata lock')) {
                    return;
                }
            }
            usleep(50000);
        }
        self::fail('the page did not reach the locked table');
    }

    /** A sale in dollars refunded in full leaves no revenue in them, and is still said beside the euros refunded. */
    public function testARefundInAnotherCurrencyIsShown(): void
    {
        self::seed('USD');
        foreach ([[-10, 'EUR'], [-30, 'USD']] as $i => [$amount, $currency]) {
            self::row('202_revenue_events', ['user_id' => self::USER, 'created_at' => time(), 'event_id' => 971110 + $i, 'customer_id' => self::ANN,
                'event_type' => 'refund', 'amount' => $amount, 'currency' => $currency, 'occurred_at' => time(), 'source' => 'api']);
        }
        self::q('UPDATE 202_customers SET total_revenue = 90, refunded_amount = 40 WHERE customer_id = ' . self::ANN);
        foreach (['tracking202/ajax/sort_ltv.php' => [], 'tracking202/ajax/ltv_customer.php' => ['customer_id' => (string) self::ANN]] as $page => $query) {
            $text = self::readPage($page, $query);
            self::assertStringContainsString('Revenue €90.00 USD 30.00 refunded €10.00 refunded', $text, $page);
        }
    }

    /** The synced profile's average is no figure at all, rather than 0, where the customers paid in two currencies. */
    public function testTheSyncedProfileLeavesOutAnAverageItCannotSay(): void
    {
        require_once dirname(__DIR__, 2) . '/202-config/Messaging/OfferProfile.class.php';
        self::seed('USD');
        $ltv = self::profileLtv();
        self::assertArrayNotHasKey('avg_ltv', $ltv);
        self::assertSame([100.0, 20.0, 1, true], [$ltv['total_revenue'], $ltv['mrr'], $ltv['customers'], $ltv['uses_ltv']]);
        self::seed('EUR');
        self::assertSame(130.0, self::profileLtv()['avg_ltv']);
    }

    /** @return array<string, mixed> */
    private static function profileLtv(): array
    {
        $mode = (string) (self::$db->query('SELECT @@SESSION.sql_mode')->fetch_row()[0] ?? '');
        self::q("SET SESSION sql_mode = ''"); // as the app's connection has it
        try {
            $ltv = \OfferProfile::compute(self::$db, self::USER, time())['ltv'];
        } finally {
            self::q("SET SESSION sql_mode = '$mode'");
        }
        self::assertNull(\OfferProfile::lastComputeFailed());

        return $ltv;
    }

    /**
     * @dataProvider pages
     * @param array<string, string> $query
     */
    public function testAnAccountWithOneCurrencySeesOneFigureInIt(string $page, array $query): void
    {
        self::seed('EUR');
        $text = self::readPage($page, $query);
        self::assertMatchesRegularExpression('/130\.00/', $text);
        self::assertStringNotContainsString('USD', $text);
        self::assertStringNotContainsString('other currencies', $text);
        self::assertStringNotContainsString('$', $text);
    }

    /** The page's text, tags as spaces. @param array<string, string> $query */
    private static function readPage(string $page, array $query): string
    {
        return self::finishPage($page, ...self::startPage($page, $query));
    }

    /**
     * @param array<string, string> $query
     * @return array{resource, array<int, resource>}
     */
    private static function startPage(string $page, array $query): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED', dirname(__DIR__) . '/Setup/fixtures/page-runner.php', $page],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['P202_TEST_REPORT_USER' => (string) self::USER, 'P202_TEST_SESSION_DIR' => self::$sessions, 'P202_TEST_GET' => (string) json_encode((object) $query),
                'P202_TEST_POST' => (string) json_encode((object) ($page === 'tracking202/ajax/ltv_company.php' ? $query + ['token' => 'SESSION'] : [])), 'P202_TEST_AJAX' => '1'] + getenv()
        );
        self::assertIsResource($proc);

        return [$proc, $pipes];
    }

    /**
     * @param resource $proc
     * @param array<int, resource> $pipes
     */
    private static function finishPage(string $page, $proc, array $pipes): string
    {
        $html = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), "$page: $err");
        self::assertStringNotContainsString('PHP Warning', $err, $page);
        $html = (string) preg_replace('#<script\b.*?</script>#s', ' ', $html);

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode((string) preg_replace('/<[^>]+>/', ' ', $html), ENT_QUOTES | ENT_HTML5)));
    }
}
