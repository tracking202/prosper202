<?php

declare(strict_types=1);

namespace Tests\Ltv;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Connection;
use Prosper202\Ltv\LtvQuery;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlLtvRepository;
use Prosper202\Ltv\MysqlSubscriptionRepository;
use Prosper202\Ltv\MysqlWebhookRepository;
use Tests\Support\FakeMysqliConnection;

/**
 * Pure-logic guards: predictive-LTV caps, MRR normalization, period math,
 * webhook SSRF validation, and custom-field filter limits. No database.
 */
final class LtvGuardsTest extends TestCase
{
    public function testCustomFieldFilterParamsRecoversDottedKeysFromNormalizedGet(): void
    {
        // PHP rewrites '.' -> '_' in $_GET keys, so over HTTP the documented
        // cf.* filters arrive as cf_* and a str_starts_with('cf.') check would
        // silently drop them. The controller recovers the ORIGINAL dotted keys
        // from the raw query string (needed to disambiguate the field key from
        // the .min/.max bound).
        $controller = new \Api\V3\Controllers\LtvController(new FakeMysqliConnection(), 7);
        $method = new \ReflectionMethod($controller, 'customFieldFilterParams');
        $method->setAccessible(true);

        $prev = $_SERVER['QUERY_STRING'] ?? null;
        try {
            // HTTP: $_GET normalized to cf_*, raw query keeps the dots.
            $_SERVER['QUERY_STRING'] = 'period=last30&cf.vip=true&cf.spend.min=100&cf.tier_name=gold';
            $http = $method->invoke($controller, [
                'period' => 'last30', 'cf_vip' => 'true', 'cf_spend_min' => '100', 'cf_tier_name' => 'gold',
            ]);
            self::assertSame(
                ['cf.vip' => 'true', 'cf.spend.min' => '100', 'cf.tier_name' => 'gold'],
                $http,
                'HTTP cf.* filters recovered with dots intact'
            );

            // URL-encoded values decode.
            $_SERVER['QUERY_STRING'] = 'cf.city=New%20York';
            self::assertSame(['cf.city' => 'New York'], $method->invoke($controller, ['cf_city' => 'New York']));

            // CLI / internal callers pass dotted keys directly (no query string).
            unset($_SERVER['QUERY_STRING']);
            self::assertSame(
                ['cf.vip' => 'true', 'cf.spend.max' => '500'],
                $method->invoke($controller, ['cf.vip' => 'true', 'cf.spend.max' => '500'])
            );
        } finally {
            if ($prev === null) {
                unset($_SERVER['QUERY_STRING']);
            } else {
                $_SERVER['QUERY_STRING'] = $prev;
            }
        }
    }

    public function testPredictCapsUnboundedSubscriberValueAndEchoesInputs(): void
    {
        $read = new FakeMysqliConnection();
        // summary(): high repeat rate (should cap at 0.95).
        $read->whenQueryContainsReturnRows('FROM 202_customers c', [[
            'customers' => 100,
            'total_revenue' => 5000.0,
            'refunded_amount' => 0.0,
            'total_orders' => 500,
            'avg_ltv' => 50.0,
            'aov' => 10.0,
            'repeat_customers' => 99,
            'purchasing_customers' => 100,
            'repeat_rate' => 0.99,
            'mrr' => 500.0,
            'active_subscriptions' => 40,
        ]]);
        // mrr(): zero churn (should floor at 1%/mo and then cap at 60x MRR).
        // The account-wide MRR is DOUBLE the scoped summary's — the pool
        // projection must use the scoped figure, only churn comes from here.
        $read->whenQueryContainsReturnRows('FROM 202_subscriptions', [[
            'mrr' => 1000.0,
            'active' => 40,
            'trialing' => 0,
            'past_due' => 0,
            'paused' => 0,
            'canceled_total' => 0,
            'canceled_90d' => 0,
        ]]);

        $repo = new MysqlLtvRepository(new Connection(new FakeMysqliConnection(), $read));
        $result = $repo->predict(new LtvQuery(7));

        self::assertSame('account', $result['basis']);
        // aov 10 / (1 - 0.95) = 200 (capped repeat rate).
        self::assertEqualsWithDelta(200.0, $result['predicted_ltv_per_customer'], 0.001);
        // SCOPED mrr 500 / floor(0.01) = 50000 -> capped at 60 * 500 = 30000.
        // (60 * account mrr would be 60000 — the scoped figure must win.)
        self::assertEqualsWithDelta(30000.0, $result['predicted_subscriber_pool_value'], 0.001);
        self::assertContains('repeat_rate_capped_at_0.95', $result['caps_applied']);
        self::assertContains('churn_floored_at_1pct_monthly', $result['caps_applied']);
        self::assertContains('subscriber_ltv_capped_at_60_months_mrr', $result['caps_applied']);
        self::assertSame(100, $result['inputs']['customers']);
    }

    public function testCustomerSearchEscapesLikeAndSegmentsAreAllowlisted(): void
    {
        $read = new FakeMysqliConnection();
        $repo = new MysqlLtvRepository(new Connection(new FakeMysqliConnection(), $read));

        $repo->customers(new LtvQuery(7), 'total_revenue', 'DESC', 50, 0, '50%_off', 'subscribers');

        $queries = $read->statementsContaining('ORDER BY c.total_revenue');
        self::assertCount(1, $queries);
        self::assertStringContainsString('c.primary_ref LIKE ?', $queries[0]->sql);
        self::assertStringContainsString('c.active_subscription_count > 0', $queries[0]->sql);
        self::assertContains('%50\%\_off%', $queries[0]->boundValues, 'LIKE metacharacters must be escaped');
        self::assertSame('issssii', $queries[0]->boundTypes, 'user + 4 search terms + limit/offset');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('segment');
        $repo->customers(new LtvQuery(7), 'total_revenue', 'DESC', 50, 0, null, 'bogus');
    }

    public function testBreakdownJoinsAdSpendForCacInWindow(): void
    {
        $read = new FakeMysqliConnection();
        $repo = new MysqlLtvRepository(new Connection(new FakeMysqliConnection(), $read));

        $repo->breakdown(new LtvQuery(7, 1700000000, 1700086400), 'campaign', 25, 0);

        $queries = $read->statementsContaining('SUM(sc.click_cpc)');
        self::assertCount(1, $queries);
        self::assertStringContainsString('ltv_cac', $queries[0]->sql);
        // Bind order follows SQL text: spend subquery (user, from, to), then
        // the customer scope (user, from, to), then limit/offset.
        self::assertSame('iiiiiiii', $queries[0]->boundTypes);
        self::assertSame([7, 1700000000, 1700086400, 7, 1700000000, 1700086400, 25, 0], $queries[0]->boundValues);
    }

    public function testPagedBreakdownsBreakRevenueTiesByIdForStablePaging(): void
    {
        // total_revenue ties (often 0) have no defined order, so LIMIT/OFFSET
        // pages could skip some rows and repeat others. The grouped id breaks it.
        $cases = [
            'campaign' => 'ORDER BY total_revenue DESC, ref.aff_campaign_id ASC',
            'ppc_account' => 'ORDER BY total_revenue DESC, ref.ppc_account_id ASC',
            'landing_page' => 'ORDER BY total_revenue DESC, ref.landing_page_id ASC',
            'product' => 'ORDER BY total_revenue DESC, pc.product_id ASC',
        ];
        foreach ($cases as $breakdown => $order) {
            $read = new FakeMysqliConnection();
            $repo = new MysqlLtvRepository(new Connection(new FakeMysqliConnection(), $read));

            $repo->breakdown(new LtvQuery(7), $breakdown, 50, 50);

            $queries = $read->statementsContaining('LIMIT ? OFFSET ?');
            self::assertCount(1, $queries, $breakdown);
            $pattern = '/' . preg_quote($order, '/') . '\s+LIMIT \? OFFSET \?$/';
            self::assertMatchesRegularExpression($pattern, $queries[0]->sql, $breakdown);
        }
    }

    public function testCohortsBucketByMonthsSinceAcquisition(): void
    {
        $read = new FakeMysqliConnection();
        $read->whenQueryContainsReturnRows('cohort_month', [[
            'cohort_month' => '2026-06', 'customers' => 2,
            'm0' => 30.0, 'm1' => 15.0, 'm2' => 0.0, 'm3' => 0.0, 'm4' => 0.0, 'm5_plus' => 0.0,
            'total_revenue' => 45.0,
        ]]);
        $repo = new MysqlLtvRepository(new Connection(new FakeMysqliConnection(), $read));

        $rows = $repo->cohorts(7, 6, 1767225600);
        self::assertCount(1, $rows);
        self::assertSame(22.5, $rows[0]['ltv_per_customer'], 'per-customer LTV is derived from the cohort totals');

        $queries = $read->statementsContaining('TIMESTAMPDIFF(MONTH');
        self::assertCount(1, $queries);
        self::assertStringContainsString('merged_into_customer_id IS NULL', $queries[0]->sql);
        self::assertSame('ii', $queries[0]->boundTypes);
    }

    public function testLtvQueryRejectsMoreThanThreeCustomFieldFilters(): void
    {
        $filter = ['fieldId' => 1, 'column' => 'value_number', 'op' => '>=', 'value' => 1];

        $this->expectException(\RuntimeException::class);
        new LtvQuery(7, null, null, [$filter, $filter, $filter, $filter]);
    }

    public function testLtvQueryRejectsUnknownFilterColumnsAndOperators(): void
    {
        $this->expectException(\RuntimeException::class);
        new LtvQuery(7, null, null, [
            ['fieldId' => 1, 'column' => 'value_text; DROP TABLE x', 'op' => '=', 'value' => 'a'],
        ]);
    }

    public function testMrrNormalization(): void
    {
        self::assertEqualsWithDelta(10.0, MysqlSubscriptionRepository::normalizeMrr(10.0, 'month', 1), 0.001);
        self::assertEqualsWithDelta(10.0, MysqlSubscriptionRepository::normalizeMrr(120.0, 'year', 1), 0.001);
        self::assertEqualsWithDelta(5.0, MysqlSubscriptionRepository::normalizeMrr(10.0, 'month', 2), 0.001);
        // Weekly: 10 / (7/30.4375) ≈ 43.48/mo.
        self::assertEqualsWithDelta(43.482, MysqlSubscriptionRepository::normalizeMrr(10.0, 'week', 1), 0.01);
    }

    public function testAdvancePeriodUsesCalendarMonths(): void
    {
        $jan15 = (int) mktime(0, 0, 0, 1, 15, 2026);
        $advanced = MysqlSubscriptionRepository::advancePeriod($jan15, 'month', 1, date_default_timezone_get());
        self::assertSame((int) mktime(0, 0, 0, 2, 15, 2026), $advanced);
    }

    /**
     * A period advances on the account's wall clock whatever PHP's default
     * zone is: the API never sets it, so it is the server's php.ini
     * (documentation/invariants/time.md, TIME-22).
     */
    public function testAdvancePeriodStepsInTheAccountsZoneNotPhpsDefault(): void
    {
        $before = date_default_timezone_get();
        $ny = new \DateTimeZone('America/New_York');
        $at = static fn (string $local, \DateTimeZone $z): int => (new \DateTimeImmutable($local, $z))->getTimestamp();
        try {
            foreach (['America/New_York', 'Pacific/Auckland', 'Asia/Kolkata', 'UTC'] as $phpZone) {
                date_default_timezone_set($phpZone);
                // 2026-03-08: New York's clocks go forward; UTC's do not.
                $t = $at('2026-03-08 00:00:00', new \DateTimeZone('UTC'));
                self::assertSame(86400, MysqlSubscriptionRepository::advancePeriod($t, 'day', 1, 'UTC') - $t, "php.ini $phpZone, account UTC");
                $t = $at('2026-03-08 00:00:00', $ny);
                self::assertSame(82800, MysqlSubscriptionRepository::advancePeriod($t, 'day', 1, 'America/New_York') - $t, "php.ini $phpZone, account New York");
                // Three months local, across the change, land on local midnight.
                $t = $at('2026-01-15 00:00:00', $ny);
                self::assertSame($at('2026-04-15 00:00:00', $ny), MysqlSubscriptionRepository::advancePeriod($t, 'month', 3, 'America/New_York'), "php.ini $phpZone");
                $t = $at('2026-01-31 00:00:00', new \DateTimeZone('Asia/Kolkata'));
                self::assertSame($at('2026-03-03 00:00:00', new \DateTimeZone('Asia/Kolkata')), MysqlSubscriptionRepository::advancePeriod($t, 'month', 1, 'Asia/Kolkata'), "php.ini $phpZone");
                self::assertSame($at('2027-01-31 00:00:00', new \DateTimeZone('Asia/Kolkata')), MysqlSubscriptionRepository::advancePeriod($t, 'year', 1, 'Asia/Kolkata'));
                self::assertSame($t + 14 * 86400, MysqlSubscriptionRepository::advancePeriod($t, 'week', 2, 'Asia/Kolkata'));
            }
        } finally {
            date_default_timezone_set($before);
        }
    }

    public function testWebhookGuardRejectsNonHttpsAndPrivateAddresses(): void
    {
        foreach ([
            'http://example.com/hook'                   => 'must start with https://',
            'https://127.0.0.1/hook'                    => 'loopback',
            'https://10.0.0.5/hook'                     => 'private',
            'https://192.168.1.1/hook'                  => 'private',
            'https://169.254.169.254/hook'              => 'link-local',
            'https://168.63.129.16/hook'                => 'metadata',
            'https://[::ffff:169.254.169.254]/hook'     => 'link-local',
            'https://[::ffff:127.0.0.1]/hook'           => 'loopback',
            'https://[64:ff9b::a9fe:a9fe]/hook'         => 'link-local',
            'https://hooks.example.com@10.0.0.1/hook'   => 'not in the form',
            'https://2130706433/hook'                   => 'dotted form',
            'https://printer.local/hook'                => 'local name',
            'https://example.com:8080/hook'             => 'only sent to port 443 or 8443',
            'not a url'                                 => 'must start with https://',
        ] as $url => $why) {
            self::assertStringContainsString($why, (string) MysqlWebhookRepository::urlRefusal($url), $url);
        }
        // A name is not looked up where a webhook is saved: a resolver that
        // stalls would hold the request. It is resolved when each delivery
        // is sent (DeliverySenderTest).
        self::assertNull(MysqlWebhookRepository::urlRefusal('https://this-host-must-not-be-looked-up.invalid/hook'));
        self::assertNull(MysqlWebhookRepository::urlRefusal('https://hooks.example.com:8443/hook'));
        // A query straight after the host is checked as the root path it means.
        self::assertNull(MysqlWebhookRepository::urlRefusal('https://hooks.example.com?token=x'));
        self::assertSame('https://hooks.example.com/?token=x', MysqlWebhookRepository::sendableUrl('https://hooks.example.com?token=x'));
        self::assertSame('https://hooks.example.com:8443/?a=b', MysqlWebhookRepository::sendableUrl('https://hooks.example.com:8443?a=b'));
        self::assertSame('https://hooks.example.com/p?a=b', MysqlWebhookRepository::sendableUrl('https://hooks.example.com/p?a=b'));
        self::assertSame('https://hooks.example.com/?@10.0.0.1/', MysqlWebhookRepository::sendableUrl('https://hooks.example.com?@10.0.0.1/'));
        self::assertStringContainsString('not in the form', (string) MysqlWebhookRepository::urlRefusal('https://hooks.example.com@10.0.0.1?x'));
    }

    public function testTheOperatorsAllowlistIsHonouredAtSavingAndOneThatDoesNotParseAdmitsNothing(): void
    {
        $refusal = static fn (string $url, string $allow): string
            => (string) MysqlWebhookRepository::urlRefusal($url, $allow);
        self::assertNull(MysqlWebhookRepository::urlRefusal('https://10.20.0.5/hook', '10.20.0.0/16'));
        self::assertStringContainsString('link-local', $refusal('https://[::ffff:169.254.169.254]/hook', '0.0.0.0/0'));
        self::assertStringContainsString('private', $refusal('https://10.20.0.5/hook', '10.20.0.0/x'));
        self::assertSame('', $refusal('https://8.8.8.8/hook', '10.20.0.0/x'), 'a public address is still saved');
    }

    /**
     * The Landing Page Optimizer's bridge config can move a webhook to
     * another URL; the move is held to the rules a new webhook is, before
     * the URL is written, and a refusal keeps the URL the webhook has.
     */
    public function testTheBridgeConfigHoldsAHookUrlToTheWebhookRules(): void
    {
        $code = '';
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/202-cronjobs/bridge_config.php');
        foreach (\PhpToken::tokenize($source) as $t) {
            if (!$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                $code .= $t->text;
            }
        }
        self::assertStringContainsString(
            '{$refused=MysqlWebhookRepository::urlRefusal($newUrl);if($refused!==null){'
            . 'thrownewRuntimeException(\'hook_url refused: \'.$refused);}'
            . '$update=$conn->prepareWrite(\'UPDATE 202_ltv_webhooks SET webhook_url = ?',
            $code
        );
        self::assertSame(1, substr_count($code, 'SET webhook_url'), 'one write of the URL, the checked one');
    }

    public function testReservedIdempotencyPrefixesAreRejected(): void
    {
        // Ordinary caller keys pass; only the LEADING internal namespaces are
        // reserved ('subscribe-...' is fine, 'sub:...' is not).
        MysqlCustomerRepository::assertExternalIdempotencyKey('order-123');
        MysqlCustomerRepository::assertExternalIdempotencyKey('subscribe-2024');
        $this->addToAssertionCount(2);

        foreach (['void:conv:5', 'void-nc:conv:5', 'backfill:conv:9', 'sub:1:renewal:tx'] as $key) {
            try {
                MysqlCustomerRepository::assertExternalIdempotencyKey($key);
                self::fail($key . ' must be rejected — it squats an internal namespace');
            } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
                // A failed assertion is the test's verdict, never the error this catch is for.
                throw $failed;
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('reserved', $e->getMessage());
            }
        }
    }

    public function testXlsCellsNeutralizeSpreadsheetFormulas(): void
    {
        require_once __DIR__ . '/../../tracking202/ajax/ltv_helpers.php';

        self::assertSame("'=HYPERLINK(\"http://evil\")", p202_ltv_xls_cell('=HYPERLINK("http://evil")'));
        self::assertSame("'+1+2", p202_ltv_xls_cell('+1+2'));
        self::assertSame("'-2+3", p202_ltv_xls_cell('-2+3'));
        self::assertSame("'@SUM(A1)", p202_ltv_xls_cell('@SUM(A1)'));
        self::assertSame("'\tleading-tab", p202_ltv_xls_cell("\tleading-tab"));
        self::assertSame('Acme Inc', p202_ltv_xls_cell('Acme Inc'), 'ordinary values pass through untouched');
        self::assertSame('jane@example.com', p202_ltv_xls_cell('jane@example.com'), 'only a LEADING @ is dangerous');
        self::assertSame('', p202_ltv_xls_cell(''));
    }

    public function testWebhookSignatureIsHmacSha256(): void
    {
        $body = '{"event":"revenue.recorded"}';
        $expected = 'sha256=' . hash_hmac('sha256', $body, 'secret-1');
        self::assertSame($expected, MysqlWebhookRepository::signature($body, 'secret-1'));
    }

    public function testEmailDigestAliasValuesCanonicalize(): void
    {
        $md5 = md5('person@example.com');
        $sha = hash('sha256', 'person@example.com');

        // Digests are case-insensitive hex: canonical form is lowercase.
        self::assertSame($md5, \Prosper202\Ltv\MysqlCustomerRepository::canonicalizeAliasValue('email_md5', strtoupper($md5)));
        self::assertSame($sha, \Prosper202\Ltv\MysqlCustomerRepository::canonicalizeAliasValue('email_sha256', strtoupper($sha)));

        // Case-sensitive identifier types pass through untouched.
        self::assertSame('ABC-123', \Prosper202\Ltv\MysqlCustomerRepository::canonicalizeAliasValue('merchant_id', 'ABC-123'));
        self::assertSame('MiXeD', \Prosper202\Ltv\MysqlCustomerRepository::canonicalizeAliasValue('custom', 'MiXeD'));

        // Malformed digests are rejected explicitly (wrong length, non-hex).
        foreach ([['email_md5', $sha], ['email_sha256', $md5], ['email_md5', 'zz' . substr($md5, 2)]] as [$type, $bad]) {
            try {
                \Prosper202\Ltv\MysqlCustomerRepository::canonicalizeAliasValue($type, $bad);
                self::fail("malformed $type digest must be rejected");
            } catch (\PHPUnit\Framework\AssertionFailedError $failed) {
                // A failed assertion is the test's verdict, never the error this catch is for.
                throw $failed;
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('hex digest', $e->getMessage());
            }
        }
    }
}
