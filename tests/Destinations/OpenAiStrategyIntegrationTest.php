<?php

declare(strict_types=1);

namespace Tests\Destinations;

use Api\V3\Controllers\DestinationsController;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationForm;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\OpenAiAdsDestination;
use Prosper202\Destinations\OpenAiStrategy\StrategyRead;
use Tests\Apps\Android\AndroidDatabase;

/**
 * The ChatGPT Ads optimization strategy against a real server: a sale waits
 * out the hold, then goes as the goal event or, when a rule excludes it, as
 * the custom event; the reads replay the same rules over the stored sales,
 * and the API's strategy change keeps the other settings.
 *
 * @group integration
 */
final class OpenAiStrategyIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    /** @var list<array<string, mixed>> */
    private array $bodies = [];

    protected function setUp(): void
    {
        $this->databaseSetUp();
        foreach (['202_destinations', '202_destination_deliveries', '202_customers', '202_clicks_advance', '202_clicks_site', '202_site_urls', '202_spend_ledger', '202_ad_platform_conversions'] as $t) {
            self::$db->query('TRUNCATE TABLE ' . $t);
        }
        self::fixture('DELETE FROM 202_currency_changes WHERE user_id IN (1, 2)');
        self::fixture('DELETE FROM 202_users WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users SET user_id=1, user_name='store-owner', user_email='owner@example.com', user_active=1, user_deleted=0");
        self::fixture("INSERT INTO 202_users SET user_id=2, user_name='other', user_email='other@example.com', user_active=1, user_deleted=0");
        self::fixture('DELETE FROM 202_users_pref WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, user_pref_privacy='disabled', user_account_currency='USD'");
        self::fixture("INSERT INTO 202_users_pref SET user_id=2, user_pref_privacy='disabled', user_account_currency='USD'");
        self::fixture('DELETE FROM 202_ppc_accounts WHERE ppc_account_id = 70');
        self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id=70, user_id=1, ppc_network_id=1, ppc_account_name='ChatGPT', ppc_account_deleted=0");
        foreach ([9 => 'c-9', 10 => 'c-10'] as $id => $ref) {
            self::fixture("INSERT INTO 202_customers SET customer_id=$id, user_id=1, primary_ref='$ref', first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        }
        $this->campaign(31, null);
        self::fixture("INSERT INTO 202_site_urls SET site_url_id=11, site_domain_id=1, site_url_address='https://shop.example.com/spring'");
        $this->bodies = [];
    }

    private function store(?callable $resolver = null): DestinationStore
    {
        $guard = new WebhookGuard($resolver ?? static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
        $transport = function (array $options): array {
            $this->bodies[] = json_decode((string) $options[CURLOPT_POSTFIELDS], true);

            return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => '{}'];
        };

        return new DestinationStore(new Connection(self::$db), [OpenAiAdsDestination::TYPE => new OpenAiAdsDestination(new WebhookSender($guard, $transport))]);
    }

    private function queue(DestinationStore $store): DestinationQueue
    {
        return new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
    }

    /** @param array<string, mixed> $optimize */
    private function destination(DestinationStore $store, ?array $optimize, ?float $refundRate = null): int
    {
        $settings = ['pixel_id' => 'px_4821', 'scope' => 'all', 'event_type' => 'order_created'];
        if ($refundRate !== null) {
            $settings['refund_rate'] = $refundRate;
        }
        $id = (int) $store->create(
            1,
            OpenAiAdsDestination::TYPE,
            'ChatGPT Ads',
            $settings,
            ['conversions_api_key' => 'oai-capi-Key_0123456789abcdef'],
            time(),
        )['destination_id'];
        if ($optimize !== null) {
            $store->setStrategy(1, $id, $optimize, time() - 60);
        }

        return $id;
    }

    private function sale(int $click, string $tx, string $payout, ?int $customer): int
    {
        $this->click($click, 31);
        self::fixture("INSERT INTO 202_clicks_site SET click_id=$click, click_landing_site_url_id=11");
        $convId = (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => $click, 'payout' => $payout, 'transaction_id' => $tx, 'source' => 'api',
        ], MatchMethod::CLICK_ID)['convId'];
        if ($customer !== null) {
            self::fixture("UPDATE 202_conversion_logs SET customer_id=$customer WHERE conv_id=$convId");
        }

        return $convId;
    }

    private function refund(int $click, string $tx, string $payout, string $ref = '1'): int
    {
        return (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => $click,
            'transaction_id' => $tx,
            'payout' => $payout,
            'reversal_ref' => $ref,
            'reverses_partially' => true,
            'source' => 'api',
        ], MatchMethod::CLICK_ID)['convId'];
    }

    /** @return list<array{conv_id: string, status: string, last_error: ?string}> */
    private static function deliveries(int $destinationId): array
    {
        return self::$db->query("SELECT conv_id, status, last_error FROM 202_destination_deliveries WHERE destination_id = $destinationId AND kind = 'conversion' ORDER BY conv_id")->fetch_all(MYSQLI_ASSOC);
    }

    public function testASaleWaitsOutTheHoldThenGoesAsTheGoalOrAsTheCustomEventWhenARuleExcludesIt(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 3, 'min_value' => '10.00']);
        $first = $this->sale(100, 'ORD-1', '40.00', 9);
        $repeat = $this->sale(101, 'ORD-2', '40.00', 9);
        $small = $this->sale(102, 'ORD-3', '5.00', 10);
        $refunded = $this->sale(103, 'ORD-4', '40.00', null);
        $this->click(104, 31);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 103, 'payout' => '-30.00', 'transaction_id' => 'ORD-4', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $queue = $this->queue($store);

        $early = $queue->sendDue(20, 5, time() + 60);
        self::assertSame(0, $early['sent'], json_encode($early));
        self::assertSame([], $this->bodies, 'nothing goes before the wait ends');
        foreach (self::deliveries($dest) as $d) {
            self::assertSame('pending', $d['status']);
            self::assertStringContainsString('3-day wait', (string) $d['last_error']);
        }

        $after = time() + 3 * 86400 + 120;
        $out = $queue->sendDue(20, 5, $after);
        self::assertSame(4, $out['sent'], json_encode([$out, self::deliveries($dest)]));
        $byId = [];
        foreach ($this->bodies as $body) {
            $event = $body['events'][0];
            $byId[$event['id']] = [$event['type'], $event['custom_event_name'] ?? null, $event['data']['amount'] ?? null];
        }
        self::assertSame(['order_created', null, 4000], $byId['ORD-1'], 'a new customer above the minimum is the goal');
        self::assertSame(['custom', 'p202_sale', 4000], $byId['ORD-2'], 'the same customer again is not');
        self::assertSame(['custom', 'p202_sale', 500], $byId['ORD-3'], 'below the minimum');
        self::assertSame(['custom', 'p202_sale', 1000], $byId['ORD-4'], 'refunded 75% during the wait, sent at what is left');
        self::assertCount(4, array_unique([$first, $repeat, $small, $refunded]));
    }

    public function testQualifiedRevenueAndProfitBypassTheFixedRefundRateAfterTheHold(): void
    {
        $store = $this->store();
        $strategy = [
            'enabled' => true,
            'hold_days' => 3,
            'max_refund_pct' => 25,
            'min_value' => '75.00',
            'min_profit' => '30.00',
            'margin_pct' => 40,
        ];
        $profit = $this->destination($store, $strategy + ['value' => 'profit'], 0.1);
        $revenue = $this->destination($store, $strategy + ['value' => 'revenue'], 0.1);
        $plain = $this->destination($store, null, 0.1);
        $sale = $this->sale(120, 'QUALIFIED-100', '100.00', 9);
        $this->refund(120, 'QUALIFIED-100', '-20.00');
        $saleTime = (int) self::$db->query("SELECT conv_time FROM 202_conversion_logs WHERE conv_id=$sale")->fetch_row()[0];
        $until = $saleTime + 3 * 86400;
        $queue = $this->queue($store);

        $early = $queue->sendDue(20, 5, $saleTime + 60);
        self::assertSame([1, 2], [$early['sent'], $early['retrying']], json_encode($early));
        self::assertSame(7200, $this->bodies[0]['events'][0]['data']['amount']);
        self::assertSame('sent', self::deliveries($plain)[0]['status']);
        foreach ([$profit, $revenue] as $id) {
            $row = self::$db->query(
                "SELECT status, attempts, next_attempt_at FROM 202_destination_deliveries WHERE destination_id=$id"
            )->fetch_assoc();
            self::assertSame(['pending', 0, $until], [$row['status'], (int) $row['attempts'], (int) $row['next_attempt_at']]);
        }
        self::assertSame(0, array_sum($queue->sendDue(20, 5, $until - 1)));

        $this->bodies = [];
        $mature = $queue->sendDue(20, 5, $until);
        self::assertSame([2, 0], [$mature['sent'], $mature['retrying']], json_encode($mature));
        self::assertEqualsCanonicalizing([3200, 8000], array_map(
            static fn (array $body): int => $body['events'][0]['data']['amount'],
            $this->bodies,
        ));
        foreach ($this->bodies as $body) {
            self::assertSame('order_created', $body['events'][0]['type']);
            self::assertSame('USD', $body['events'][0]['data']['currency']);
        }
    }

    public function testTheLearnedRefundRateAppliesOnlyToOrdinaryEvents(): void
    {
        self::fixture("DELETE FROM 202_learned_settings WHERE user_id IN (1, 2) AND setting_key='refund_rate'");
        self::fixture("INSERT INTO 202_learned_settings SET user_id=1, setting_key='refund_rate', subject_kind='account',
            subject_id=0, learner_version=1, status='learned', value_json='{\"rate\":0.2}', default_json='{\"rate\":0}',
            fitted_at=" . time() . ', checked_at=' . time());
        self::fixture("INSERT INTO 202_learned_settings SET user_id=2, setting_key='refund_rate', subject_kind='account',
            subject_id=0, learner_version=1, status='learned', value_json='{\"rate\":0.5}', default_json='{\"rate\":0}',
            fitted_at=" . time() . ', checked_at=' . time());
        try {
            $store = $this->store();
            $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'value' => 'profit', 'margin_pct' => 40]);
            $this->destination($store, null);
            $this->sale(121, 'LEARNED-100', '100.00', 9);
            $this->refund(121, 'LEARNED-100', '-20.00');

            $out = $this->queue($store)->sendDue(20, 5, time() + 60);
            self::assertSame(2, $out['sent'], json_encode($out));
            self::assertEqualsCanonicalizing([3200, 6400], array_map(
                static fn (array $body): int => $body['events'][0]['data']['amount'],
                $this->bodies,
            ));
        } finally {
            self::fixture("DELETE FROM 202_learned_settings WHERE user_id IN (1, 2) AND setting_key='refund_rate'");
        }
    }

    public function testTheRefundThresholdBoundaryUsesStrategyProfitForTheFallbackOrWithholdsIt(): void
    {
        $store = $this->store();
        $strategy = [
            'enabled' => true,
            'hold_days' => 0,
            'max_refund_pct' => 20,
            'value' => 'profit',
            'margin_pct' => 40,
        ];
        $custom = $this->destination($store, $strategy, 0.1);
        $withheld = $this->destination($store, $strategy + ['others' => 'withhold'], 0.1);
        $this->sale(122, 'BOUNDARY-100', '100.00', 9);
        $this->refund(122, 'BOUNDARY-100', '-20.00');

        $out = $this->queue($store)->sendDue(20, 5, time() + 60);
        self::assertSame([1, 1], [$out['sent'], $out['withheld']], json_encode($out));
        self::assertCount(1, $this->bodies);
        $event = $this->bodies[0]['events'][0];
        self::assertSame(['custom', 'p202_sale', 3200], [$event['type'], $event['custom_event_name'], $event['data']['amount']]);
        self::assertSame('sent', self::deliveries($custom)[0]['status']);
        self::assertStringContainsString('optimize.others is withhold', (string) self::deliveries($withheld)[0]['last_error']);
    }

    public function testProfitWithoutAMarginNeverFallsBackToDiscountedRevenue(): void
    {
        self::fixture('DELETE FROM 202_campaign_economics WHERE user_id=1 AND aff_campaign_id=31');
        self::fixture('UPDATE 202_users_pref SET user_payback_margin_pct=NULL WHERE user_id=1');
        $store = $this->store();
        $strategy = ['enabled' => true, 'hold_days' => 0, 'value' => 'profit'];
        $this->destination($store, $strategy, 0.1);
        $this->destination($store, $strategy + ['min_profit' => '1.00'], 0.1);
        $this->sale(123, 'NO-MARGIN', '100.00', 9);

        $out = $this->queue($store)->sendDue(20, 5, time() + 60);
        self::assertSame(2, $out['sent'], json_encode($out));
        self::assertEqualsCanonicalizing(['order_created', 'custom'], array_map(
            static fn (array $body): string => $body['events'][0]['type'],
            $this->bodies,
        ));
        foreach ($this->bodies as $body) {
            self::assertArrayNotHasKey('amount', $body['events'][0]['data']);
            self::assertArrayNotHasKey('currency', $body['events'][0]['data']);
        }
    }

    public function testAZeroValueEventWithoutRefundsStillSendsWithoutMoney(): void
    {
        $store = $this->store();
        $strategy = [
            'enabled' => true,
            'hold_days' => 0,
            'margin_pct' => 40,
            'min_value' => '75.00',
            'min_profit' => '30.00',
        ];
        $this->destination($store, $strategy + ['value' => 'revenue'], 0.1);
        $this->destination($store, $strategy + ['value' => 'profit'], 0.1);
        $this->destination($store, null, 0.1);
        $this->sale(129, 'NO-MONEY', '0.00', 9);

        $out = $this->queue($store)->sendDue(20, 5, time() + 60);
        self::assertSame([3, 0], [$out['sent'], $out['withheld']], json_encode($out));
        self::assertCount(3, $this->bodies);
        foreach ($this->bodies as $body) {
            self::assertSame('order_created', $body['events'][0]['type']);
            self::assertArrayNotHasKey('amount', $body['events'][0]['data']);
            self::assertArrayNotHasKey('currency', $body['events'][0]['data']);
        }
    }

    public function testDisabledStrategiesAndSalesBeforeActivationUseExpectedKeptRevenueImmediately(): void
    {
        $store = $this->store();
        $strategy = ['hold_days' => 3, 'value' => 'profit', 'margin_pct' => 40];
        $off = $this->destination($store, ['enabled' => false] + $strategy, 0.1);
        $before = $this->destination($store, null, 0.1);
        $sale = $this->sale(124, 'BEFORE-ACTIVATION', '100.00', 9);
        $this->refund(124, 'BEFORE-ACTIVATION', '-20.00');
        $saleTime = (int) self::$db->query("SELECT conv_time FROM 202_conversion_logs WHERE conv_id=$sale")->fetch_row()[0];
        $store->setStrategy(1, $before, ['enabled' => true] + $strategy, $saleTime + 1);

        $out = $this->queue($store)->sendDue(20, 5, $saleTime + 60);
        self::assertSame([2, 0], [$out['sent'], $out['retrying']], json_encode($out));
        self::assertCount(2, $this->bodies);
        foreach ($this->bodies as $body) {
            self::assertSame(['order_created', 7200], [$body['events'][0]['type'], $body['events'][0]['data']['amount']]);
        }
        self::assertSame('sent', self::deliveries($off)[0]['status']);
        self::assertSame('sent', self::deliveries($before)[0]['status']);
    }

    public function testAFullRefundBeforeDispatchIsWithheldAndALaterRefundCreatesNoOpenAiCorrection(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 3], 0.1);
        $this->sale(125, 'FULL-BEFORE', '100.00', 9);
        $this->refund(125, 'FULL-BEFORE', '-100.00');
        $this->sale(126, 'LATE-REFUND', '100.00', 10);
        $now = time() + 3 * 86400 + 60;
        $queue = $this->queue($store);

        $out = $queue->sendDue(20, 5, $now);
        self::assertSame([1, 1], [$out['sent'], $out['withheld']], json_encode($out));
        self::assertCount(1, $this->bodies);
        self::assertSame('LATE-REFUND', $this->bodies[0]['events'][0]['id']);
        self::assertSame(10000, $this->bodies[0]['events'][0]['data']['amount']);
        self::assertStringContainsString('refunded in full', (string) self::deliveries($dest)[0]['last_error']);

        $this->refund(126, 'LATE-REFUND', '-100.00');
        self::assertSame(0, (int) self::$db->query(
            "SELECT COUNT(*) FROM 202_destination_deliveries WHERE destination_id=$dest AND kind='correction'"
        )->fetch_row()[0]);
        self::assertSame(0, array_sum($queue->sendDue(20, 5, $now + 60)));
        self::assertCount(1, $this->bodies);
    }

    public function testTheHistoricalPreviewIgnoresAFullRefundAfterTheHoldButTheLiveSendWithholdsIt(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, [
            'enabled' => true, 'hold_days' => 3, 'max_refund_pct' => 25,
            'value' => 'profit', 'margin_pct' => 40, 'min_value' => '75.00', 'min_profit' => '30.00',
        ], 0.1);
        $sale = $this->sale(127, 'HISTORICAL', '100.00', 9);
        $this->refund(127, 'HISTORICAL', '-20.00');
        $later = $this->refund(127, 'HISTORICAL', '-80.00', '2');
        $saleTime = (int) self::$db->query("SELECT conv_time FROM 202_conversion_logs WHERE conv_id=$sale")->fetch_row()[0];
        $afterHold = $saleTime + 3 * 86400 + 1;
        self::fixture("UPDATE 202_conversion_logs SET conv_time=$afterHold WHERE conv_id=$later");
        $queue = $this->queue($store);
        $destination = $queue->forStrategy(1, $dest);
        self::assertNotNull($destination);

        $look = $queue->strategyLook($destination, $sale, $destination['settings']['optimize']);
        self::assertSame('decided', $look['kind'], json_encode($look));
        self::assertTrue($look['decision']->goal);
        self::assertSame(['80.00000', '32.00000'], [$look['decision']->net, $look['decision']->amount]);
        $out = $queue->sendDue(20, 5, $afterHold + 60);
        self::assertSame([0, 1], [$out['sent'], $out['withheld']], json_encode($out));
        self::assertSame([], $this->bodies);
        self::assertStringContainsString('refunded in full', (string) self::deliveries($dest)[0]['last_error']);
    }

    public function testAPartialRefundDuringResolutionRebuildsTheStrategyEventFromTheRawNet(): void
    {
        $this->assertRefundDuringResolution('-20.00', 3200);
    }

    public function testAFullRefundDuringResolutionPreventsTheStrategyEventFromBeingSent(): void
    {
        $this->assertRefundDuringResolution('-100.00', null);
    }

    private function assertRefundDuringResolution(string $refund, ?int $amount): void
    {
        $other = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306),
        );
        try {
            $recorded = false;
            $store = $this->store(static function (string $host) use ($other, $refund, &$recorded): array {
                if (!$recorded) {
                    (new MysqlConversionRepository(new Connection($other)))->record(1, [
                        'click_id' => 128,
                        'transaction_id' => 'STRATEGY-AT-HANDOFF',
                        'payout' => $refund,
                        'source' => 'api',
                    ], MatchMethod::CLICK_ID);
                    $recorded = true;
                }

                return ['203.0.113.10'];
            });
            $dest = $this->destination($this->store(), [
                'enabled' => true, 'hold_days' => 0, 'max_refund_pct' => 20, 'value' => 'profit', 'margin_pct' => 40,
            ], 0.1);
            $sale = $this->sale(128, 'STRATEGY-AT-HANDOFF', '100.00', 9);
            $queue = $this->queue($store);
            $now = time() + 60;

            $first = $queue->sendDue(20, 5, $now);
            self::assertTrue($recorded);
            self::assertSame(1, (int) self::$db->query(
                "SELECT COUNT(*) FROM 202_conversion_logs WHERE reverses_conv_id=$sale AND click_payout=$refund"
            )->fetch_row()[0]);
            self::assertSame([0, 1], [$first['sent'], $first['retrying']], json_encode($first));
            self::assertSame([], $this->bodies);
            self::assertSame('pending', self::deliveries($dest)[0]['status']);
            self::assertStringContainsString('sale changed', (string) self::deliveries($dest)[0]['last_error']);
            self::assertSame(0, (int) self::$db->query(
                "SELECT attempts FROM 202_destination_deliveries WHERE destination_id=$dest"
            )->fetch_row()[0]);

            $second = $queue->sendDue(20, 5, $now + 1);
            if ($amount === null) {
                self::assertSame(1, $second['withheld'], json_encode($second));
                self::assertSame([], $this->bodies);
                self::assertStringContainsString('refunded in full', (string) self::deliveries($dest)[0]['last_error']);
            } else {
                self::assertSame([1, 0], [$second['sent'], $second['retrying']], json_encode($second));
                self::assertCount(1, $this->bodies);
                $event = $this->bodies[0]['events'][0];
                self::assertSame(['custom', 'p202_sale', $amount], [$event['type'], $event['custom_event_name'], $event['data']['amount']]);
                self::assertSame(1, (int) self::$db->query(
                    "SELECT attempts FROM 202_destination_deliveries WHERE destination_id=$dest"
                )->fetch_row()[0]);
            }
        } finally {
            $other->close();
        }
    }

    public function testASaleInAnotherCurrencyIsNotComparedWithTheMinimums(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'min_value' => '10.00']);
        $plain = $this->destination($store, ['enabled' => true, 'hold_days' => 0]);
        $this->sale(110, 'ORD-USD', '40.00', 21);
        $eur = $this->sale(111, 'ORD-EUR', '40.00', 22);
        self::fixture("UPDATE 202_conversion_logs SET currency='EUR' WHERE conv_id=$eur");

        $out = $this->queue($store)->sendDue(20, 5, time() + 120);
        self::assertSame(4, $out['sent'], json_encode([$out, self::deliveries($dest), self::deliveries($plain)]));
        $types = [];
        foreach ($this->bodies as $body) {
            $event = $body['events'][0];
            $types[$event['id']][] = [$event['type'], $event['data']['currency'] ?? null];
        }
        self::assertSame([['order_created', 'USD'], ['order_created', 'USD']], $types['ORD-USD']);
        self::assertContains(['custom', 'EUR'], $types['ORD-EUR'], 'a 40 EUR sale is not judged against a 10.00 USD minimum');
        self::assertContains(['order_created', 'EUR'], $types['ORD-EUR'], 'with no minimum, the currency decides nothing');
    }

    public function testWithheldSalesAreNotSentWhenOthersIsWithhold(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'others' => 'withhold']);
        $this->sale(100, 'ORD-1', '40.00', 9);
        $this->sale(101, 'ORD-2', '40.00', 9);
        $this->queue($store)->sendDue(20, 5, time() + 5);
        self::assertCount(1, $this->bodies);
        self::assertSame('ORD-1', $this->bodies[0]['events'][0]['id']);
        $held = array_values(array_filter(self::deliveries($dest), static fn (array $d): bool => $d['status'] === 'withheld'));
        self::assertCount(1, $held);
        self::assertStringStartsWith(DestinationQueue::STRATEGY_HELD, (string) $held[0]['last_error']);
        self::assertStringContainsString('optimize.others is withhold', (string) $held[0]['last_error']);
    }

    public function testTheReadReplaysTheRulesOverStoredSalesWithEveryPart(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, null);
        $this->sale(100, 'ORD-1', '40.00', 9);
        $this->sale(101, 'ORD-2', '40.00', 9);
        $this->sale(102, 'ORD-3', '5.00', 10);
        self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1', campaign_ref='cmpn_1', ad_group_ref='adgrp_1', ad_ref='ad_1',
            hour_start=" . (intdiv(time(), 3600) * 3600 - 7200) . ", spend=120.000000, impressions=900, platform_clicks=30, currency='USD', created_at=1, updated_at=1");

        $read = (new StrategyRead(new Connection(self::$db), $store, $this->queue($store)))->read(1, $dest, StrategyRead::PARTS, null, null, 30, time() + 4 * 86400);
        self::assertNotNull($read);
        self::assertSame([false, 'switched_on'], [$read['on'], $read['read_as']]);
        self::assertSame(3, $read['preview']['checked'], json_encode($read['preview']));
        self::assertSame(2, $read['preview']['goal']['n'], 'ORD-1 and ORD-3 (no minimum by default): ' . json_encode($read['preview']));
        self::assertSame(1, $read['preview']['excluded']['n']);
        self::assertSame('returning_customer', $read['preview']['excluded']['reasons'][0]['code']);
        self::assertStringContainsString('no margin set', (string) $read['target'][0]['reason'], 'no margin: no profit, so no target');
        self::assertNull($read['target'][0]['suggested']);
        self::assertCount(1, $read['ad_groups']['ad_groups'], json_encode($read['ad_groups']));
        self::assertSame('120.00', $read['ad_groups']['ad_groups'][0]['spend']);
        self::assertArrayHasKey('attribution', $read);

        $store->setStrategy(1, $dest, ['enabled' => false, 'margin_pct' => 40], time());
        $target = (new StrategyRead(new Connection(self::$db), $store, $this->queue($store)))->read(1, $dest, ['target'], null, null, 30, time() + 4 * 86400)['target'][0];
        self::assertSame([2, 2, 28, null], [$target['events'], $target['customers'], $target['needed'], $target['suggested']], 'fewer than 30 goal events: how many more, and no target: ' . json_encode($target));

        self::assertNull((new StrategyRead(new Connection(self::$db), $store, $this->queue($store)))->read(2, $dest, ['preview'], null, null, 30, time()), 'another account\'s destination reads as none');
    }

    public function testThirtyGoalEventsMeasureATargetBelowTheirProfit(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, null);
        $store->setStrategy(1, $dest, ['enabled' => false, 'margin_pct' => 40], time());
        for ($i = 0; $i < 30; $i++) {
            $customer = 200 + $i;
            self::fixture("INSERT INTO 202_customers SET customer_id=$customer, user_id=1, primary_ref='c-$customer', first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
            $this->sale(300 + $i, 'T-' . $i, $i % 2 === 0 ? '50.00' : '150.00', $customer);
        }
        $target = (new StrategyRead(new Connection(self::$db), $store, $this->queue($store)))->read(1, $dest, ['target'], null, null, 30, time() + 4 * 86400)['target'][0];
        self::assertSame([30, 30, null, 'measured'], [$target['events'], $target['customers'], $target['needed'], $target['source']], json_encode($target));
        // Profit 20 or 60, half each: mean 40, and a 90% range around it.
        self::assertSame('40.00', $target['value']['mean']);
        self::assertSame('40.00', $target['breakeven']);
        self::assertLessThan(40.0, (float) $target['value']['low']);
        self::assertGreaterThan(40.0, (float) $target['value']['high']);
        self::assertEqualsWithDelta((float) $target['value']['low'] * 0.7, (float) $target['suggested'], 0.006, 'the low end less 30%');
    }

    public function testTheApiChangeKeepsTheOtherSettingsAndADryRunChangesNothing(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, null);
        $controller = new DestinationsController(self::$db, 1);
        $dry = $controller->setStrategy($dest, ['optimize' => ['enabled' => true]], true)['data'];
        self::assertTrue($dry['dry_run']);
        self::assertNull($dry['change']['optimize']['from']);
        self::assertTrue($dry['change']['optimize']['to']['enabled']);
        self::assertArrayNotHasKey('optimize', $store->get(1, $dest)['settings']);

        $controller->setStrategy($dest, ['optimize' => ['enabled' => true, 'hold_days' => 2]], false);
        $settings = $store->get(1, $dest)['settings'];
        self::assertSame([2, 'px_4821', 'order_created'], [$settings['optimize']['hold_days'], $settings['pixel_id'], $settings['event_type']]);
        try {
            $controller->setStrategy($dest, ['optimize' => ['enabled' => true], 'pixel_id' => 'px_1'], false);
            self::fail('a strategy change carries only the strategy');
        } catch (ValidationException) {
            self::assertSame('px_4821', $store->get(1, $dest)['settings']['pixel_id']);
        }
    }

    public function testThePageEditSetsTheStrategyAndAnEditWithoutItsFieldsKeepsIt(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, null);
        $type = $store->type(OpenAiAdsDestination::TYPE);
        $form = ['name' => 'ChatGPT Ads', 'all_campaigns' => '1', 'pixel_id' => 'px_4821', 'event_type' => 'order_created', 'custom_event_name' => '', 'scope' => 'all', 'ppc_account_id' => ''];
        $strategy = ['opt_present' => '1', 'opt_enabled' => '1', 'opt_hold_days' => '2', 'opt_max_refund_pct' => '', 'opt_new_customers_only' => '1',
            'opt_min_value' => '25.00', 'opt_min_profit' => '', 'opt_value' => 'profit', 'opt_margin_pct' => '35', 'opt_others' => 'withhold'];

        $store->update(1, $dest, DestinationForm::patch($form + $strategy, $store->get(1, $dest), $type), time(), true);
        $optimize = $store->get(1, $dest)['settings']['optimize'];
        self::assertSame([true, 2, 50, true, '25.00000', 'profit', 35, 'withhold'], [$optimize['enabled'], $optimize['hold_days'], $optimize['max_refund_pct'],
            $optimize['new_customers_only'], $optimize['min_value'], $optimize['value'], $optimize['margin_pct'], $optimize['others']], 'a blank refund share takes the default');
        $since = $optimize['since'];
        self::assertIsInt($since, 'switching it on stamps when');

        // A save of the same form keeps it on, and keeps when it was switched on.
        $store->update(1, $dest, DestinationForm::patch($form + $strategy, $store->get(1, $dest), $type), time() + 5, true);
        self::assertSame($since, $store->get(1, $dest)['settings']['optimize']['since']);

        // An edit that does not carry the strategy's fields (a form without them) leaves it as it is.
        $store->update(1, $dest, DestinationForm::patch(['name' => 'Renamed'] + $form, $store->get(1, $dest), $type), time() + 10, true);
        $kept = $store->get(1, $dest);
        self::assertSame(['Renamed', true, '25.00000'], [$kept['name'], $kept['settings']['optimize']['enabled'], $kept['settings']['optimize']['min_value']]);

        // Unticking switches it off and keeps the settings for next time.
        $store->update(1, $dest, DestinationForm::patch(['opt_enabled' => ''] + $strategy + $form, $store->get(1, $dest), $type), time() + 15, true);
        $off = $store->get(1, $dest)['settings']['optimize'];
        self::assertSame([false, '25.00000'], [$off['enabled'], $off['min_value']]);

        foreach (['opt_others' => 'send', 'opt_value' => 'margin', 'opt_hold_days' => '2.5', 'opt_margin_pct' => '35%'] as $key => $bad) {
            try {
                DestinationForm::patch([$key => $bad] + $strategy + $form, $store->get(1, $dest), $type);
                self::fail($key . ' ' . $bad . ' is refused, never read as a default');
            } catch (DestinationInputException $e) {
                self::assertStringStartsWith('settings.optimize.', $e->field);
            }
        }
        try {
            $store->update(1, $dest, DestinationForm::patch(['opt_hold_days' => '7'] + $strategy + $form, $store->get(1, $dest), $type), time() + 20, true);
            self::fail('a wait past 6 days is refused by the store');
        } catch (DestinationInputException) {
            self::assertFalse($store->get(1, $dest)['settings']['optimize']['enabled'], 'nothing was written');
        }
    }
}
