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
use Prosper202\Conversion\TrafficSourcePixels;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationForm;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\OpenAiAdsDestination;
use Prosper202\Destinations\OpenAiStrategy\AdGroupThemes;
use Prosper202\Destinations\OpenAiStrategy\StrategyRead;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\Payback\PaybackMargin;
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
    /** @var list<int> fake transport statuses for successive requests */
    private array $responseStatuses = [];
    private ?\Closure $duringLookup = null;
    private ?\Closure $duringTransport = null;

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
        $this->responseStatuses = [];
        $this->duringLookup = null;
    }

    private function store(): DestinationStore
    {
        $guard = new WebhookGuard(function (string $host): array {
            $duringLookup = $this->duringLookup;
            $this->duringLookup = null;
            $duringLookup?->__invoke();

            return ['203.0.113.10'];
        }, '203.0.113.0/24');
        $transport = function (array $options): array {
            $this->bodies[] = json_decode((string) $options[CURLOPT_POSTFIELDS], true);

            $duringTransport = $this->duringTransport;
            $this->duringTransport = null;
            $duringTransport?->__invoke();

            return ['status' => array_shift($this->responseStatuses) ?? 200, 'error' => null,
                'primary_ip' => '203.0.113.10', 'location' => null, 'body' => '{}'];
        };

        return new DestinationStore(new Connection(self::$db), [OpenAiAdsDestination::TYPE => new OpenAiAdsDestination(new WebhookSender($guard, $transport))]);
    }

    private function queue(DestinationStore $store): DestinationQueue
    {
        return new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
    }

    /**
     * @param array<string, mixed>|null $optimize
     * @param array<string, mixed> $settings
     */
    private function destination(DestinationStore $store, ?array $optimize, array $settings = []): int
    {
        $settings += ['pixel_id' => 'px_4821', 'scope' => 'all', 'event_type' => 'order_created'];
        $id = (int) $store->create(1, OpenAiAdsDestination::TYPE, 'ChatGPT Ads', $settings, ['conversions_api_key' => 'oai-capi-Key_0123456789abcdef'], time())['destination_id'];
        if ($optimize !== null) {
            $store->setStrategy(1, $id, $optimize, time() - 60);
        }

        return $id;
    }

    private function sale(int $click, string $tx, string $payout, ?int $customer, int $campaignId = 31): int
    {
        $this->click($click, $campaignId);
        self::fixture("INSERT INTO 202_clicks_site SET click_id=$click, click_landing_site_url_id=11");
        $convId = (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => $click, 'payout' => $payout, 'transaction_id' => $tx, 'source' => 'api',
        ], MatchMethod::CLICK_ID)['convId'];
        if ($customer !== null) {
            self::fixture("UPDATE 202_conversion_logs SET customer_id=$customer WHERE conv_id=$convId");
        }

        return $convId;
    }

    /** @return list<array{conv_id: string, status: string, last_error: ?string}> */
    private static function deliveries(int $destinationId): array
    {
        return self::$db->query("SELECT conv_id, status, last_error FROM 202_destination_deliveries WHERE destination_id = $destinationId AND kind = 'conversion' ORDER BY conv_id")->fetch_all(MYSQLI_ASSOC);
    }

    private function pixel(int $convId, int $click, string $tx, string $payout, string $pixelId = 'px_4821'): ?string
    {
        $conn = new Connection(self::$db);
        $tokens = TrafficSourcePixels::withConversionEventId($conn, ['payout' => $payout], 1, $click, $convId, $tx);

        return TrafficSourcePixels::chatGptAdsEvent($conn, 70, $pixelId, $tokens, 'USD');
    }

    public function testASaleWaitsOutTheHoldThenGoesAsTheGoalOrAsTheCustomEventWhenARuleExcludesIt(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 3, 'min_value' => '10.00']);
        $first = $this->sale(100, 'ORD-1', '40.00', 9);
        $repeat = $this->sale(101, 'ORD-2', '40.00', 9);
        $small = $this->sale(102, 'ORD-3', '5.00', 10);
        $refunded = $this->sale(103, 'ORD-4', '40.00', null);
        $fullyRefunded = $this->sale(104, 'ORD-5', '40.00', null);
        foreach ([[$first, 100, 'ORD-1'], [$refunded, 103, 'ORD-4'], [$fullyRefunded, 104, 'ORD-5']] as [$convId, $click, $tx]) {
            self::assertNull($this->pixel($convId, $click, $tx, '40.00'), 'strategy sales never emit a browser conversion image');
        }
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $repo->record(1, [
            'click_id' => 103, 'payout' => '-30.00', 'transaction_id' => 'ORD-4', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $repo->record(1, [
            'click_id' => 104, 'payout' => '-40.00', 'transaction_id' => 'ORD-5', 'source' => 'api',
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
        self::assertArrayNotHasKey('ORD-5', $byId, 'a full refund never goes to ChatGPT Ads');
        self::assertCount(5, array_unique([$first, $repeat, $small, $refunded, $fullyRefunded]));
    }

    public function testPixelsStillSendWhenNoStrategyAppliesToTheConversion(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, null);
        $early = $this->sale(100, 'BEFORE', '40.00', null);
        $before = $this->pixel($early, 100, 'BEFORE', '40.00');
        self::assertStringContainsString('event=order_created&amp;event_id=BEFORE', (string) $before);
        self::assertStringContainsString('data%5Bamount%5D=4000', (string) $before);

        $store->setStrategy(1, $dest, ['enabled' => true, 'others' => 'withhold'], time() + 1);
        self::assertSame($before, $this->pixel($early, 100, 'BEFORE', '40.00'), 'a conversion made before the strategy keeps its pixel');
        $managed = $this->sale(101, 'MANAGED', '40.00', null);
        self::fixture('UPDATE 202_conversion_logs SET conv_time = conv_time + 60 WHERE conv_id = ' . $managed);
        self::assertNull($this->pixel($managed, 101, 'MANAGED', '40.00'));
        self::assertStringContainsString('pid=px_other&amp;event=order_created', (string) $this->pixel($managed, 101, 'MANAGED', '40.00', 'px_other'));

        $store->setStrategy(1, $dest, ['enabled' => false], time() + 120);
        self::assertStringContainsString('event=order_created&amp;event_id=MANAGED', (string) $this->pixel($managed, 101, 'MANAGED', '40.00'));

        $this->campaign(32, null);
        $settings = $store->get(1, $dest)['settings'];
        $settings['campaign_ids'] = [32];
        $settings['optimize'] = ['enabled' => true];
        $store->update(1, $dest, ['settings' => $settings], time());
        self::assertStringContainsString('event=order_created&amp;event_id=MANAGED', (string) $this->pixel($managed, 101, 'MANAGED', '40.00'), 'the destination excludes the conversion campaign');
    }

    /** @return array<string, ?string> the images for a managed sale from sources 70 and 71, and with and without an oppref */
    private function sharedPixelImages(bool $managedFirst): array
    {
        self::fixture('DELETE FROM 202_ppc_accounts WHERE ppc_account_id = 71');
        self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id=71, user_id=1, ppc_network_id=1, ppc_account_name='Search', ppc_account_deleted=0");
        $store = $this->store();
        $create = function (array $scope, ?array $optimize) use ($store): void {
            $id = (int) $store->create(1, OpenAiAdsDestination::TYPE, 'ChatGPT Ads', ['pixel_id' => 'px_4821', 'event_type' => 'order_created'] + $scope, ['conversions_api_key' => 'oai-capi-Key_0123456789abcdef'], time())['destination_id'];
            if ($optimize !== null) {
                $store->setStrategy(1, $id, $optimize, time() - 60);
            }
        };
        $managed = [['scope' => 'source', 'ppc_account_id' => 70], ['enabled' => true, 'hold_days' => 3, 'others' => 'withhold']];
        $plain = [['scope' => 'source', 'ppc_account_id' => 71], null];
        foreach ($managedFirst ? [$managed, $plain] : [$plain, $managed] as [$scope, $optimize]) {
            $create($scope, $optimize);
        }
        $convId = $this->sale(100, 'SHARED', '40.00', null);
        $conn = new Connection(self::$db);
        $tokens = TrafficSourcePixels::withConversionEventId($conn, ['payout' => '40.00'], 1, 100, $convId, 'SHARED');

        return [
            'from70' => TrafficSourcePixels::chatGptAdsEvent($conn, 70, 'px_4821', $tokens, 'USD'),
            'from71' => TrafficSourcePixels::chatGptAdsEvent($conn, 71, 'px_4821', $tokens, 'USD'),
        ];
    }

    /** @return array<string, array{bool}> */
    public static function creationOrders(): array
    {
        return ['managed first' => [true], 'plain first' => [false]];
    }

    /** @dataProvider creationOrders */
    public function testASharedPixelHoldsTheSaleOfTheSourceWhoseDestinationHasTheStrategy(bool $managedFirst): void
    {
        $images = $this->sharedPixelImages($managedFirst);
        self::assertNull($images['from70'], 'the source with the strategy gets no browser goal');
        self::assertStringContainsString('event=order_created&amp;event_id=SHARED', (string) $images['from71'], 'the source without one keeps its image');
    }

    public function testAnOpprefScopedStrategyHoldsOnlyClicksThatCarryAnOppref(): void
    {
        $store = $this->store();
        $id = (int) $store->create(1, OpenAiAdsDestination::TYPE, 'ChatGPT Ads', ['pixel_id' => 'px_4821', 'scope' => 'oppref', 'event_type' => 'order_created'], ['conversions_api_key' => 'oai-capi-Key_0123456789abcdef'], time())['destination_id'];
        $store->setStrategy(1, $id, ['enabled' => true, 'others' => 'withhold'], time() - 60);
        $convId = $this->sale(100, 'OPP', '40.00', null);
        $conn = new Connection(self::$db);
        $tokens = TrafficSourcePixels::withConversionEventId($conn, ['payout' => '40.00'], 1, 100, $convId, 'OPP');
        self::assertStringContainsString('event=order_created&amp;event_id=OPP', (string) TrafficSourcePixels::chatGptAdsEvent($conn, 70, 'px_4821', $tokens, 'USD'), 'the destination does not send a click without an oppref');
        self::assertNull(TrafficSourcePixels::chatGptAdsEvent($conn, 70, 'px_4821', ['oppref' => 'opp-1'] + $tokens, 'USD'));
    }

    /** @dataProvider creationOrders */
    public function testOnlyTheStrategyCanSendAnOverlappingSaleOnTheSharedPixel(bool $managedFirst): void
    {
        $store = $this->store();
        $strategy = ['enabled' => true, 'hold_days' => 3];
        if ($managedFirst) {
            $managed = $this->destination($store, $strategy, ['campaign_ids' => [31]]);
            $plain = $this->destination($store, null);
        } else {
            $plain = $this->destination($store, null);
            $managed = $this->destination($store, $strategy, ['campaign_ids' => [31]]);
        }

        $this->campaign(32, null);
        $this->sale(100, 'MANAGED', '40.00', null);
        $this->sale(101, 'REFUNDED', '40.00', null);
        $this->sale(102, 'OTHER-CAMPAIGN', '40.00', null, 32);
        $queue = $this->queue($store);

        self::assertSame(1, $queue->sendDue(20, 5, time() + 60)['sent']);
        self::assertSame(['OTHER-CAMPAIGN'], array_map(static fn (array $body): string => $body['events'][0]['id'], $this->bodies));
        self::assertSame(['pending', 'pending', 'sent'], array_column(self::deliveries($plain), 'status'));
        self::assertSame(['pending', 'pending'], array_column(self::deliveries($managed), 'status'));

        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 101, 'payout' => '-40.00', 'transaction_id' => 'REFUNDED', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $after = time() + 3 * 86400 + 120;
        self::assertSame(1, $queue->sendDue(20, 5, $after)['sent']);
        self::assertSame(0, $queue->sendDue(20, 5, $after + 60)['sent']);
        self::assertSame(['OTHER-CAMPAIGN', 'MANAGED'], array_map(static fn (array $body): string => $body['events'][0]['id'], $this->bodies));
        self::assertSame('sent', self::deliveries($managed)[0]['status']);
        self::assertSame('withheld', self::deliveries($managed)[1]['status']);
    }

    /** @return array<string, array{int, int, bool}> */
    public static function competingStrategies(): array
    {
        return [
            'longer first' => [3, 1, true],
            'longer second' => [1, 3, false],
            'equal holds prefer oldest' => [3, 3, true],
        ];
    }

    /** @dataProvider competingStrategies */
    public function testOneOfTwoOverlappingStrategiesDecidesEvenWhenItWithholds(int $firstDays, int $secondDays, bool $firstOwns): void
    {
        $store = $this->store();
        $first = $this->destination($store, ['enabled' => true, 'hold_days' => $firstDays] + ($firstOwns ? [
            'min_value' => '50.00', 'others' => 'withhold',
        ] : []));
        $second = $this->destination($store, ['enabled' => true, 'hold_days' => $secondDays] + (!$firstOwns ? [
            'min_value' => '50.00', 'others' => 'withhold',
        ] : []));
        $winner = $firstOwns ? $first : $second;
        $loser = $firstOwns ? $second : $first;
        $this->sale(100, 'TWO-STRATEGIES', '40.00', null);
        $queue = $this->queue($store);

        $firstRun = $queue->sendDue(20, 5, time() + 2 * 86400);
        self::assertSame([0, 2, 0], [$firstRun['sent'], $firstRun['retrying'], $firstRun['cancelled']]);
        self::assertStringContainsString('destination ' . $winner, self::deliveries($loser)[0]['last_error']);

        $after = time() + 3 * 86400 + 120;
        self::assertSame(1, $queue->sendDue(20, 5, $after)['withheld']);
        self::assertSame(0, $queue->sendDue(20, 5, $after + 60)['sent']);
        self::assertSame(['withheld', 'cancelled'], [self::deliveries($winner)[0]['status'], self::deliveries($loser)[0]['status']]);
        self::assertSame([], $this->bodies);
    }

    public function testAnOrdinarySiblingCannotTakeOverAfterAStrategyTransportRetry(): void
    {
        $store = $this->store();
        $winner = $this->destination($store, ['enabled' => true, 'hold_days' => 0], ['event_type' => 'lead_created']);
        $loser = $this->destination($store, null);
        $this->sale(100, 'RETRY', '40.00', null);
        $this->responseStatuses = [503, 200];
        $queue = $this->queue($store);
        $now = time() + 60;

        self::assertSame(0, $queue->sendDue(20, 5, $now)['sent']);
        self::assertSame(['pending', 'pending'], [self::deliveries($winner)[0]['status'], self::deliveries($loser)[0]['status']]);
        // The sibling's turn can come first: it waits for the governing one, and is settled by the next run.
        self::assertSame(1, $queue->sendDue(20, 5, $now + 600)['sent']);
        self::assertSame(0, $queue->sendDue(20, 5, $now + 700)['sent']);
        self::assertSame('cancelled', self::deliveries($loser)[0]['status']);
        self::assertSame(['lead_created', 'lead_created'], array_map(static fn (array $body): string => $body['events'][0]['type'], $this->bodies));
    }

    public static function previouslySentPixelCases(): array
    {
        return ['same current pixel' => [false], 'old destination moved to another pixel' => [true]];
    }

    /** @dataProvider previouslySentPixelCases */
    public function testAStrategyDoesNotSendAnExistingConversionAlreadyDeliveredToItsPixel(bool $pixelChanged): void
    {
        $store = $this->store();
        $plain = $this->destination($store, null);
        $managed = $this->destination($store, null);
        $this->sale(100, 'ALREADY-SENT', '40.00', null);
        $queue = $this->queue($store);
        self::assertSame(1, $queue->sendDue(1, 5, time() + 60)['sent']);
        self::assertSame('sent', self::deliveries($plain)[0]['status']);
        if ($pixelChanged) {
            $settings = $store->get(1, $plain)['settings'];
            $settings['pixel_id'] = 'px_other';
            $store->update(1, $plain, ['settings' => $settings], time());
        }
        $store->setStrategy(1, $managed, ['enabled' => true, 'hold_days' => 3], time() - 60);

        self::assertSame(1, $queue->sendDue(20, 5, time() + 3 * 86400 + 120)['cancelled']);
        self::assertStringContainsString('already sent', self::deliveries($managed)[0]['last_error']);
        self::assertCount(1, $this->bodies);
    }

    public static function scopeChangeQueueCases(): array
    {
        return ['strategy already queued' => [true], 'strategy had no delivery' => [false]];
    }

    /** @dataProvider scopeChangeQueueCases */
    public function testTheWorkerRechecksTheSharedPixelStrategyBeforeTheRequestLeaves(bool $alreadyQueued): void
    {
        $this->campaign(32, null);
        $store = $this->store();
        $plain = $this->destination($store, null);
        $managed = $this->destination($store, ['enabled' => true, 'hold_days' => 3], ['campaign_ids' => [31]]);
        $settings = $store->get(1, $managed)['settings'];
        $outside = ['settings' => ['campaign_ids' => [32]] + $settings];
        if (!$alreadyQueued) {
            $store->update(1, $managed, $outside, time());
        }
        $this->sale(100, 'CHANGING-SCOPE', '40.00', null);
        if ($alreadyQueued) {
            $store->update(1, $managed, $outside, time());
        }
        self::assertCount($alreadyQueued ? 1 : 0, self::deliveries($managed));
        $this->duringLookup = static function () use ($store, $managed, $settings): void {
            $store->update(1, $managed, ['settings' => $settings], time());
        };

        $queue = $this->queue($store);
        $now = time() + 60;
        self::assertSame(0, $queue->sendDue(20, 5, $now)['sent']);
        self::assertSame([], $this->bodies);
        self::assertSame('pending', self::deliveries($plain)[0]['status']);
        self::assertStringContainsString('delivery rules changed', self::deliveries($plain)[0]['last_error']);

        self::assertSame(0, $queue->sendDue(20, 5, $now + 2)['sent']);
        self::assertSame('pending', self::deliveries($plain)[0]['status']);
        self::assertSame('pending', self::deliveries($managed)[0]['status']);
        self::assertSame(1, $queue->sendDue(20, 5, $now + 3 * 86400 + 120)['sent']);
        self::assertSame('sent', self::deliveries($managed)[0]['status']);
        self::assertSame(['CHANGING-SCOPE'], array_map(static fn (array $body): string => $body['events'][0]['id'], $this->bodies));
    }

    public static function waitChangeCases(): array
    {
        return [
            'while the first strategy waits' => [false, false],
            'during lookup for the first strategy' => [true, false],
            'after a previous arbitration cancellation' => [false, true],
        ];
    }

    /** @dataProvider waitChangeCases */
    public function testAnElectedSiblingCanTakeOverWhenItsWaitIncreases(bool $duringLookup, bool $legacyCancellation): void
    {
        $store = $this->store();
        $first = $this->destination($store, ['enabled' => true, 'hold_days' => 3]);
        $second = $this->destination($store, ['enabled' => true, 'hold_days' => 1], ['event_type' => 'lead_created']);
        $this->sale(100, 'CHANGE-HOLD', '40.00', null);
        $queue = $this->queue($store);
        $now = time() + 60;
        self::assertSame(0, $queue->sendDue(20, 5, $now)['sent']);

        if ($legacyCancellation) {
            self::fixture("UPDATE 202_destination_deliveries SET status = 'cancelled',
                last_error = 'not sent: ChatGPT Ads destination $first decides this sale for the shared pixel'
                WHERE destination_id = $second");
        }
        $increase = static fn () => $store->setStrategy(1, $second, ['enabled' => true, 'hold_days' => 4], $now + 3600);
        if ($duringLookup) {
            $this->duringLookup = $increase;
        } else {
            $increase();
        }
        self::assertSame(0, $queue->sendDue(20, 5, $now + 3 * 86400)['sent']);
        self::assertSame([], $this->bodies);

        $after = $now + 4 * 86400;
        self::assertSame(1, $queue->sendDue(20, 5, $after)['sent']);
        self::assertSame(0, $queue->sendDue(20, 5, $after + 60)['sent']);
        self::assertSame(['cancelled', 'sent'], [self::deliveries($first)[0]['status'], self::deliveries($second)[0]['status']]);
        self::assertSame(['lead_created'], array_map(static fn (array $body): string => $body['events'][0]['type'], $this->bodies));
    }

    public function testANewlyApplicableStrategyCanResumeAnEarlierScopeRefusal(): void
    {
        self::fixture('DELETE FROM 202_ppc_accounts WHERE ppc_account_id = 71');
        self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id=71,user_id=1,ppc_network_id=1,
            ppc_account_name='Search',ppc_account_deleted=0");
        $store = $this->store();
        $first = $this->destination($store, ['enabled' => true, 'hold_days' => 3]);
        $second = $this->destination($store, ['enabled' => true, 'hold_days' => 4],
            ['scope' => 'source', 'ppc_account_id' => 71, 'event_type' => 'lead_created']);
        $this->sale(100, 'CHANGE-CLICK-SCOPE', '40.00', null);
        $queue = $this->queue($store);
        $now = time() + 60;
        self::assertSame(1, $queue->sendDue(20, 5, $now)['withheld']);
        self::assertSame('withheld', self::deliveries($second)[0]['status']);

        $settings = $store->get(1, $second)['settings'];
        unset($settings['ppc_account_id']);
        $store->update(1, $second, ['settings' => ['scope' => 'all'] + $settings], $now + 3600);
        self::assertSame(0, $queue->sendDue(20, 5, $now + 3 * 86400)['sent']);
        self::assertSame('pending', self::deliveries($second)[0]['status']);
        self::assertSame(1, $queue->sendDue(20, 5, $now + 4 * 86400)['sent']);
        self::assertSame(0, $queue->sendDue(20, 5, $now + 4 * 86400 + 60)['sent']);
        self::assertSame(['cancelled', 'sent'], [self::deliveries($first)[0]['status'], self::deliveries($second)[0]['status']]);
        self::assertSame(['lead_created'], array_map(static fn (array $body): string => $body['events'][0]['type'], $this->bodies));
    }

    public static function priorStrategyDecisions(): array
    {
        return ['sent custom event' => ['custom', 'sent'], 'withheld event' => ['withhold', 'withheld']];
    }

    /** @dataProvider priorStrategyDecisions */
    public function testAPriorStrategyDecisionStillCoversTheOriginalPixelWhenTheDestinationMoves(string $others, string $status): void
    {
        $store = $this->store();
        $managed = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'min_value' => '50.00', 'others' => $others]);
        $plain = $this->destination($store, null);
        $this->sale(100, 'DECIDED', '40.00', null);
        $queue = $this->queue($store);
        $now = time() + 60;
        self::assertSame(1, $queue->sendDue(1, 5, $now)[$status]);
        self::assertSame('pending', self::deliveries($plain)[0]['status']);

        $settings = $store->get(1, $managed)['settings'];
        $store->update(1, $managed, ['settings' => ['pixel_id' => 'px_other'] + $settings], $now);
        self::assertSame(0, $queue->sendDue(20, 5, $now + 1)['sent']);
        self::assertSame('cancelled', self::deliveries($plain)[0]['status']);
        self::assertSame($status === 'sent' ? ['custom'] : [],
            array_map(static fn (array $body): string => $body['events'][0]['type'], $this->bodies));
    }

    public function testAnEarlierReceiptOnAnotherPixelDoesNotTakeOverItsPendingDelivery(): void
    {
        $store = $this->store();
        $first = $this->destination($store, ['enabled' => true, 'hold_days' => 0]);
        $second = $this->destination($store, ['enabled' => true, 'hold_days' => 0],
            ['pixel_id' => 'px_other', 'event_type' => 'lead_created']);
        $this->sale(100, 'TWO-PIXELS', '40.00', null);
        $queue = $this->queue($store);
        $now = time() + 60;
        self::assertSame(1, $queue->sendDue(1, 5, $now)['sent']);

        $settings = $store->get(1, $first)['settings'];
        $store->update(1, $first, ['settings' => ['pixel_id' => 'px_other'] + $settings], $now);
        self::assertSame(1, $queue->sendDue(20, 5, $now + 1)['sent']);
        self::assertSame('sent', self::deliveries($second)[0]['status']);
        self::assertSame(['order_created', 'lead_created'],
            array_map(static fn (array $body): string => $body['events'][0]['type'], $this->bodies));
    }

    public static function retryWithNewOwner(): array
    {
        return [
            'withheld, sibling cancelled' => ['withheld', 20],
            'failed, sibling cancelled' => ['failed', 20],
            'withheld, sibling pending' => ['withheld', 1],
            'failed, sibling pending' => ['failed', 1],
        ];
    }

    /** @dataProvider retryWithNewOwner */
    public function testSamePixelResendCanChangeStrategyOwner(string $status, int $limit): void
    {
        $store = $this->store();
        $rules = ['enabled' => true, 'hold_days' => 0, 'others' => 'withhold'];
        $first = $this->destination($store, $rules + ['min_value' => $status === 'withheld' ? '50.00' : '10.00']);
        $second = $this->destination($store, $rules, ['event_type' => 'lead_created']);
        $this->sale(100, 'CHANGE-WINNER', '40.00', null);
        $queue = $this->queue($store);
        $now = time() + 60;
        $this->responseStatuses = $status === 'failed' ? [400] : [];
        self::assertSame(1, $queue->sendDue($limit, 5, $now)[$status]);
        self::assertSame($limit === 1 ? 'pending' : 'cancelled', self::deliveries($second)[0]['status']);
        $this->bodies = [];
        $store->setStrategy(1, $first, $rules, $now + 1);
        $store->setStrategy(1, $second, ['hold_days' => 1] + $rules, $now + 1);
        self::assertSame(1, $queue->resend(1, $first, null, $status, $now + 2)['queued']);
        $queue->sendDue(20, 5, $now + 3);
        self::assertSame([], $this->bodies);
        self::assertSame(1, $queue->sendDue(20, 5, $now + 86400)['sent']);
        $queue->sendDue(20, 5, $now + 90000);
        self::assertSame(['cancelled', 'sent'], [self::deliveries($first)[0]['status'], self::deliveries($second)[0]['status']]);
        self::assertCount(1, $this->bodies);
        self::assertSame('lead_created', $this->bodies[0]['events'][0]['type']);
    }

    public static function ownershipTransfers(): iterable
    {
        yield 'first owner now out of scope' => ['excluded', false];
        yield 'first owner out of scope with legacy summary only' => ['excluded', true];
        yield 'new owner withholds then retries' => ['withheld', false];
        yield 'new owner fails then retries in bulk' => ['failed', false];
    }

    /** @dataProvider ownershipTransfers */
    public function testHandedOffRetryCannotBeCancelledByAnOlderDecision(string $outcome, bool $legacy): void
    {
        $store = $this->store();
        $rules = ['enabled' => true, 'hold_days' => 0, 'others' => 'withhold'];
        $first = $this->destination($store, $rules + ['min_value' => '50.00']);
        $second = $this->destination($store, $rules, ['event_type' => 'lead_created']);
        $conv = $this->sale(100, 'HANDOVER', '40.00', null);
        $queue = $this->queue($store);
        $now = time() + 60;
        self::assertSame(1, $queue->sendDue(20, 5, $now)['withheld']);
        self::assertSame('cancelled', self::deliveries($second)[0]['status']);
        if ($legacy) {
            self::fixture("UPDATE 202_destination_deliveries SET openai_strategy_receipts=NULL WHERE destination_id=$first");
        }
        if ($outcome === 'excluded') {
            $this->campaign(32, null);
            $settings = $store->get(1, $first)['settings'];
            $store->update(1, $first, ['settings' => ['campaign_ids' => [32]] + $settings], $now + 1);
        }
        $later = ['hold_days' => 1] + $rules;
        $store->setStrategy(1, $second, $later + ['min_value' => $outcome === 'withheld' ? '50.00' : '10.00'], $now + 1);
        $delivery = static fn (int $dest): int => (int) self::$db->query(
            "SELECT delivery_id FROM 202_destination_deliveries WHERE conv_id=$conv AND destination_id=$dest"
        )->fetch_row()[0];
        self::assertSame(1, $queue->resend(1, $first, $delivery($first), 'withheld', $now + 2)['queued']);
        $queue->sendDue(20, 5, $now + 3);
        self::assertSame([], $this->bodies);
        self::assertNull($this->pixel($conv, 100, 'HANDOVER', '40.00'));
        $this->responseStatuses = $outcome === 'failed' ? [400] : [];
        $queue->sendDue(20, 5, $now + 86400);
        $queue->sendDue(20, 5, $now + 90000);
        self::assertSame('cancelled', self::deliveries($first)[0]['status']);
        if ($outcome !== 'excluded') {
            self::assertSame($outcome, self::deliveries($second)[0]['status']);
            $this->bodies = [];
            $store->setStrategy(1, $second, $later + ['min_value' => '10.00'], $now + 90001);
            $id = $outcome === 'failed' ? null : $delivery($second);
            self::assertSame(1, $queue->resend(1, $second, $id, $outcome, $now + 90002)['queued']);
            $queue->sendDue(20, 5, $now + 90003);
        }
        $queue->sendDue(20, 5, $now + 94000);
        self::assertSame('sent', self::deliveries($second)[0]['status']);
        self::assertCount(1, $this->bodies);
        self::assertSame('lead_created', $this->bodies[0]['events'][0]['type']);
    }

    public static function retryScopeChanges(): iterable
    {
        yield 'move after individual retry' => ['move', false];
        yield 'disable after bulk retry' => ['disable', true];
        yield 'delete after individual retry' => ['delete', false];
        yield 'campaign exclusion after bulk retry' => ['campaign', true];
        yield 'strategy removed after individual retry' => ['off', false];
    }

    /** @dataProvider retryScopeChanges */
    public function testReopenedRetryKeepsSuppressionWithoutAnEligibleOwner(string $change, bool $bulk): void
    {
        $store = $this->store();
        $managed = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'min_value' => '50', 'others' => 'withhold']);
        $plain = $this->destination($store, null);
        $this->sale(100, 'SCOPE', '40.00', null);
        $now = time() + 60;
        $queue = $this->queue($store);
        self::assertSame(1, $queue->sendDue(1, 5, $now)['withheld']);
        $id = (int) self::$db->query("SELECT delivery_id FROM 202_destination_deliveries WHERE destination_id=$managed")->fetch_row()[0];
        self::assertSame(1, $queue->resend(1, $managed, $bulk ? null : $id, 'withheld', $now + 1)['queued']);
        $settings = $store->get(1, $managed)['settings'];
        $this->campaign(32, null);
        match ($change) {
            'move' => $store->update(1, $managed, ['settings' => ['pixel_id' => 'px_other'] + $settings], $now + 2),
            'disable' => $store->update(1, $managed, ['enabled' => false], $now + 2),
            'delete' => $store->delete(1, $managed, $now + 2),
            'campaign' => $store->update(1, $managed, ['settings' => ['campaign_ids' => [32]] + $settings], $now + 2),
            'off' => $store->setStrategy(1, $managed, ['enabled' => false], $now + 2),
        };
        $this->queue($store)->sendDue(20, 5, $now + 120);
        $this->queue($store)->sendDue(20, 5, $now + 600);
        self::assertSame([], $this->bodies);
        self::assertSame('cancelled', self::deliveries($plain)[0]['status']);
    }

    public static function interruptedHandoffs(): iterable
    {
        yield 'original pixel and decision' => ['same'];
        yield 'moved destination' => ['move'];
        yield 'decision changed to goal' => ['goal'];
        yield 'owner disabled' => ['disable'];
    }

    /** @dataProvider interruptedHandoffs */
    public function testInterruptedHandoffCanOnlyRepeatTheOriginalCustomEvent(string $change): void
    {
        $store = $this->store();
        $rules = ['enabled' => true, 'hold_days' => 0, 'others' => 'custom'];
        $managed = $this->destination($store, $rules + ['min_value' => '50']);
        $plain = $this->destination($store, null);
        $this->sale(100, 'INTERRUPT', '40.00', null);
        $now = time() + 60;
        self::fixture("CREATE TRIGGER interrupt_send BEFORE UPDATE ON 202_destination_deliveries FOR EACH ROW
            BEGIN IF NEW.status='sent' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='interrupted finish'; END IF; END");
        try {
            $this->queue($store)->sendDue(1, 5, $now);
            self::fail('the fixture must interrupt the finish after a successful request');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Exception $e) {
            self::assertStringContainsString('interrupted finish', $e->getMessage());
        } finally {
            self::fixture('DROP TRIGGER interrupt_send');
        }
        self::assertSame('pending', self::deliveries($managed)[0]['status']);
        self::assertSame('custom', $this->bodies[0]['events'][0]['type']);
        $settings = $store->get(1, $managed)['settings'];
        match ($change) {
            'move' => $store->update(1, $managed, ['settings' => ['pixel_id' => 'px_other'] + $settings], $now + 1),
            'goal' => $store->setStrategy(1, $managed, $rules + ['min_value' => '10'], $now + 1),
            'disable' => $store->update(1, $managed, ['enabled' => false], $now + 1),
            'same' => null,
        };
        $this->queue($store)->sendDue(20, 5, $now + 600);
        self::assertCount($change === 'same' ? 2 : 1, $this->bodies);
        if ($change === 'same') {
            self::assertSame($this->bodies[0], $this->bodies[1]);
        }
        self::assertNotSame('sent', self::deliveries($plain)[0]['status']);
        self::assertSame($change === 'same', self::deliveries($managed)[0]['status'] === 'sent');
    }

    public function testRefusedRetryCannotEraseAnUnconfirmedCustomHandoff(): void
    {
        $store = $this->store();
        $rules = ['enabled' => true, 'hold_days' => 0, 'others' => 'custom'];
        $managed = $this->destination($store, $rules + ['min_value' => '50']);
        $this->sale(100, 'NO-ANSWER', '40.00', null);
        $this->responseStatuses = [0, 400];
        $now = time() + 60;
        $queue = $this->queue($store);
        self::assertSame(1, $queue->sendDue(1, 5, $now)['retrying']);
        self::assertSame(1, $queue->sendDue(1, 5, $now + 600)['failed']);
        $store->setStrategy(1, $managed, $rules + ['min_value' => '10'], $now + 601);
        self::assertSame(1, $queue->resend(1, $managed, null, 'failed', $now + 602)['queued']);
        self::assertSame(1, $queue->sendDue(1, 5, $now + 603)['failed']);
        self::assertCount(2, $this->bodies);
        self::assertSame('custom', $this->bodies[0]['events'][0]['type']);
        self::assertSame($this->bodies[0], $this->bodies[1]);
    }

    public static function deliveryChanges(): array
    {
        return [
            'privacy' => ["UPDATE 202_users_pref SET user_pref_privacy='all' WHERE user_id=1"],
            'inactive' => ['UPDATE 202_users SET user_active=0 WHERE user_id=1'],
            'deleted' => ['UPDATE 202_users SET user_deleted=1 WHERE user_id=1'],
            'source' => ['UPDATE 202_clicks SET ppc_account_id=71 WHERE click_id=100'],
        ];
    }

    /** @dataProvider deliveryChanges */
    public function testDeliveryRechecksOwnerAndSourceAfterLookup(string $change): void
    {
        self::fixture('DELETE FROM 202_ppc_accounts WHERE ppc_account_id=71');
        self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id=71,user_id=1,ppc_network_id=1,
            ppc_account_name='Second',ppc_account_deleted=0");
        $store = $this->store();
        foreach ([70 => 0, 71 => 3] as $source => $days) {
            $this->destination($store, ['enabled' => true, 'hold_days' => $days],
                ['scope' => 'source', 'ppc_account_id' => $source, 'send_user_data' => true]);
        }
        $this->sale(100, 'OWNER-CHECK', '60', 9);
        $this->duringLookup = static function () use ($change): void {
            $db = new \mysqli(
                (string) getenv('P202_TEST_DB_HOST'),
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
            try {
                $db->query($change);
                self::assertSame(1, $db->affected_rows);
            } finally {
                $db->close();
            }
        };
        $queue = $this->queue($store);
        $now = time() + 60;
        $queue->sendDue(20, 5, $now);
        self::assertNull($this->duringLookup);
        $queue->sendDue(20, 5, $now + 600);
        self::assertSame([], $this->bodies);
        if (str_contains($change, 'ppc_account_id')) {
            self::assertSame(1, $queue->sendDue(20, 5, $now + 3 * 86400)['sent']);
            self::assertCount(1, $this->bodies);
        }
    }

    public static function firstResponses(): array
    {
        return ['accepted' => [200, false], 'unknown' => [0, false], 'refused' => [400, true]];
    }

    /** @dataProvider firstResponses */
    public function testReplacementCannotSwitchAnExistingPixelEvent(int $status, bool $allow): void
    {
        $store = $this->store();
        $this->campaign(32, null, 'replace');
        $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'min_value' => '50']);
        $this->responseStatuses = [$status];
        $this->sale(100, 'ORIGINAL', '40', null, 32);
        $queue = $this->queue($store);
        $now = time() + 60;
        $queue->sendDue(20, 5, $now);
        self::assertSame('custom', $this->bodies[0]['events'][0]['type']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'payout' => '80', 'transaction_id' => 'CHANGED', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $queue->sendDue(20, 5, $now + 600);
        self::assertCount($allow ? 2 : 1, $this->bodies);
        if ($allow) {
            self::assertSame('order_created', $this->bodies[1]['events'][0]['type']);
        }
        $this->sale(101, 'UNRELATED', '80', null, 32);
        self::assertSame(1, $queue->sendDue(20, 5, $now + 601)['sent']);
    }

    /**
     * A replacement's browser pixel follows the queue's chain check: once the
     * original went (or may have gone) to the pixel under the chain's event id,
     * switching the strategy off must not let the browser send a goal under it.
     *
     * @dataProvider firstResponses
     */
    public function testABrowserPixelCannotSwitchAReplacedSalesEvent(int $status, bool $allow): void
    {
        $store = $this->store();
        $this->campaign(32, null, 'replace');
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'min_value' => '60']);
        $this->responseStatuses = [$status];
        $this->sale(100, 'FIRST', '30', null, 32);
        $queue = $this->queue($store);
        $now = time() + 60;
        $queue->sendDue(20, 5, $now);
        self::assertSame('custom', $this->bodies[0]['events'][0]['type']);
        $store->setStrategy(1, $dest, ['enabled' => false], time() + 1);
        $revised = (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'payout' => '89', 'transaction_id' => 'REVISED', 'source' => 'api',
        ], MatchMethod::CLICK_ID)['convId'];
        self::fixture('UPDATE 202_conversion_logs SET conv_time = conv_time + 120 WHERE conv_id = ' . $revised);
        $image = $this->pixel($revised, 100, 'REVISED', '89');
        if ($allow) {
            self::assertStringContainsString('event=order_created', (string) $image, 'a definite refusal of the original handed nothing off');
        } else {
            self::assertNull($image, 'the original was handed to this pixel under the same event id');
            self::assertStringContainsString('pid=px_other&amp;event=order_created', (string) $this->pixel($revised, 100, 'REVISED', '89', 'px_other'));
            $queue->sendDue(20, 5, $now + 600);
            self::assertCount(1, $this->bodies, 'the queue cancels the replacement too');
            self::assertNull($this->pixel($revised, 100, 'REVISED', '89'));
            if ($status === 200) {
                self::fixture('UPDATE 202_destination_deliveries SET openai_strategy_receipts = NULL');
                self::assertNull($this->pixel($revised, 100, 'REVISED', '89'), 'before the upgrade, from the sent row');
            }
        }
        $independent = $this->sale(101, 'UNRELATED', '89', null, 32);
        self::fixture('UPDATE 202_conversion_logs SET conv_time = conv_time + 120 WHERE conv_id = ' . $independent);
        self::assertStringContainsString('event=order_created', (string) $this->pixel($independent, 101, 'UNRELATED', '89'));
    }

    public static function retryResponses(): array
    {
        return ['rejected' => [429, true], 'timeout' => [408, false], 'no response' => [0, false]];
    }

    /** @dataProvider retryResponses */
    public function testRefundAfterRateLimitRequalifiesOnlyRejectedEvents(int $status, bool $allow): void
    {
        $store = $this->store();
        $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'min_value' => '50']);
        $this->sale(100, 'RETRY', '60', null);
        $this->responseStatuses = [$status];
        $queue = $this->queue($store);
        $now = time() + 60;
        self::assertSame(1, $queue->sendDue(20, 5, $now)['retrying']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'payout' => '-20', 'transaction_id' => 'RETRY', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $queue->sendDue(20, 5, $now + 600);
        self::assertCount($allow ? 2 : 1, $this->bodies);
        if ($allow) {
            $event = $this->bodies[1]['events'][0];
            self::assertSame('custom', $event['type']);
            self::assertSame(4000, $event['data']['amount']);
        }
    }

    public function testOnlyFirstFreeAndFirstPaidOrdersAreNew(): void
    {
        foreach (['custom', 'withhold'] as $others) {
            $store = $this->store();
            $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'others' => $others,
                'new_customers_only' => true], ['pixel_id' => 'px_' . $others]);
            $ids[$others] = $dest;
        }
        foreach ([0, 0, 100, 90] as $index => $amount) {
            $this->sale(100 + $index, 'ORDER-' . $index, (string) $amount, 9);
        }
        $queue = $this->queue($store);
        $now = time() + 60;
        foreach ($ids as $id) {
            $read = (new StrategyRead(new Connection(self::$db), $store, $queue))->read(1, $id, ['preview'], null, null, 30, $now);
            self::assertSame(2, $read['preview']['goal']['n']);
        }
        self::assertSame(6, $queue->sendDue(20, 5, $now)['sent']);
        self::assertSame(['sent', 'withheld', 'sent', 'withheld'], array_column(self::deliveries($ids['withhold']), 'status'));
    }

    public function testFreeOrderDoesNotPassMinimumsOrConsumeTheFirstPaidOrder(): void
    {
        $store = $this->store();
        $rules = ['enabled' => true, 'hold_days' => 0, 'min_value' => '10', 'min_profit' => '5',
            'margin_pct' => 50, 'others' => 'withhold', 'new_customers_only' => true];
        $dest = $this->destination($store, $rules);
        $this->sale(100, 'FREE', '0.00', 9);
        $this->sale(101, 'FIRST', '50.00', 9);
        $this->sale(102, 'REPEAT', '60.00', 9);
        $queue = $this->queue($store);
        $now = time() + 60;
        $read = (new StrategyRead(new Connection(self::$db), $store, $queue))->read(1, $dest, ['preview'], null, null, 30, $now);
        self::assertSame(1, $read['preview']['goal']['n']);
        self::assertSame('50.00000', $read['preview']['goal']['amount']['USD']);
        $queue->sendDue(20, 5, $now);
        self::assertSame(['withheld', 'sent', 'withheld'], array_column(self::deliveries($dest), 'status'));
        self::assertSame('FIRST', $this->bodies[0]['events'][0]['id']);
    }

    public function testAmountlessLeadsRemainStepsWithMoneyRules(): void
    {
        $store = $this->store();
        $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'min_value' => '10', 'others' => 'withhold',
            'new_customers_only' => true], ['event_type' => 'lead_created']);
        $this->sale(100, 'FIRST-LEAD', '0.00', 9);
        $this->sale(101, 'SECOND-LEAD', '0.00', 9);
        self::assertSame(1, $this->queue($store)->sendDue(20, 5, time() + 60)['sent']);
        self::assertSame('lead_created', $this->bodies[0]['events'][0]['type']);
    }

    /** Only the first qualifying purchase matters, even with years of earlier orders. */
    public function testPreviewKeepsLongPurchaseHistoriesWithinTheRequestBudget(): void
    {
        $store = $this->store();
        $rules = ['enabled' => true, 'hold_days' => 0, 'new_customers_only' => true];
        $dest = $this->destination($store, $rules);
        $this->sale(100, 'first', '12.50', 9);
        for ($id = 101; $id <= 132; $id++) {
            self::fixture("INSERT INTO 202_customers SET customer_id=$id, user_id=1, primary_ref='c-$id',
                first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
            $this->sale($id, "today-$id", '12.50', $id);
        }
        // Give the other 32 customers 512 daily purchases each outside the preview window.
        $days = implode(' UNION ALL ', array_map(static fn (int $day): string => "SELECT $day AS age", range(32, 543)));
        self::fixture("INSERT INTO 202_conversion_logs
            (click_id, campaign_id, user_id, click_payout, customer_id, conv_time, transaction_id, dedupe_key, currency)
            SELECT click_id, campaign_id, user_id, click_payout, customer_id, conv_time - age * 86400,
                CONCAT('prior-', click_id, '-', age), CONCAT('prior-', age), currency
            FROM 202_conversion_logs CROSS JOIN ($days) AS history WHERE customer_id BETWEEN 101 AND 132");
        $reader = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $now = time() + 60;
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $preview = $reader->read(1, $dest, ['preview'], null, null, 30, $now)['preview'];
        $used = memory_get_peak_usage() - $before;
        self::assertSame(33, $preview['checked']);
        self::assertSame(['n' => 1, 'amount' => ['USD' => '12.50000']], $preview['goal']);
        self::assertSame('returning_customer', $preview['excluded']['reasons'][0]['code']);
        self::assertSame(32, $preview['excluded']['reasons'][0]['n']);
        self::assertLessThan(4 * 1024 * 1024, $used, 'Only 33 current sales and one history group per customer');

        $rules['new_customers_only'] = false;
        $store->setStrategy(1, $dest, $rules, time());
        $all = $reader->read(1, $dest, ['preview'], null, null, 30, $now)['preview'];
        self::assertSame(['n' => 33, 'amount' => ['USD' => '412.50000']], $all['goal']);
        self::assertSame(0, $all['excluded']['n']);

        // These same clicks have years of sent orders. The most recent one for
        // click 101 shares today's event id, so only that sale should be withheld.
        self::fixture("UPDATE 202_conversion_logs SET transaction_id='today-101' WHERE transaction_id='prior-101-32'");
        self::fixture("INSERT INTO 202_destination_deliveries
            (user_id, destination_id, conv_id, kind, status, next_attempt_at, summary, created_at, sent_at)
            SELECT user_id, $dest, conv_id, 'conversion', 'sent', conv_time,
                JSON_OBJECT('event', 'order_created', 'id', transaction_id), conv_time, conv_time
            FROM 202_conversion_logs WHERE dedupe_key LIKE 'prior-%'");
        // A sale's own send comes first by conv_id. It cannot hide the other
        // send under the same id, and by itself does not rule out click 102.
        self::fixture("UPDATE 202_destination_deliveries SET status='sent', sent_at=$now
            WHERE destination_id=$dest AND status='pending'");
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $sent = $reader->read(1, $dest, ['preview'], null, null, 30, $now)['preview'];
        $used = memory_get_peak_usage() - $before;
        self::assertSame(['n' => 32, 'amount' => ['USD' => '400.00000']], $sent['goal']);
        self::assertSame(1, $sent['not_sent']['n']);
        self::assertStringContainsString('under event id today-101', $sent['not_sent']['reasons'][0]['reason']);
        self::assertLessThan(4 * 1024 * 1024, $used, 'Only the earlier orders sharing an event id should be kept');
    }

    public function testPreviewSeparatesFirstRefundTimingFromActualGoalExclusions(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, [
            'enabled' => true, 'hold_days' => 3, 'value' => 'revenue', 'max_refund_pct' => 50,
        ]);
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        foreach ([100 => '-10.00', 101 => '-50.00'] as $click => $refund) {
            $tx = 'TIMING-' . $click;
            $this->sale($click, $tx, '100.00', null);
            $repo->record(1, [
                'click_id' => $click, 'payout' => $refund, 'transaction_id' => $tx, 'source' => 'api',
            ], MatchMethod::CLICK_ID);
        }
        $now = time() + 4 * 86400;
        $queue = $this->queue($store);
        $preview = (new StrategyRead(new Connection(self::$db), $store, $queue))
            ->read(1, $dest, ['preview'], null, null, 30, $now)['preview'];
        self::assertSame(['refunded_sales' => 2, 'within_wait' => 2], $preview['refund_timing']);
        self::assertSame(1, $preview['goal']['n']);
        self::assertSame('90.00000', $preview['goal']['amount']['USD']);
        self::assertSame(1, $preview['excluded']['n']);
        self::assertSame(2, $queue->sendDue(20, 5, $now)['sent']);
        $events = array_column(array_merge(...array_column($this->bodies, 'events')), null, 'id');
        self::assertSame('order_created', $events['TIMING-100']['type']);
        self::assertSame(9000, $events['TIMING-100']['data']['amount']);
        self::assertSame('custom', $events['TIMING-101']['type']);
        $notes = implode(' ', $preview['notes']);
        self::assertStringContainsString('first refund or chargeback', $notes);
        self::assertStringNotContainsString('keeps from counting', $notes);
    }

    public static function partialRefundValues(): array
    {
        return ['managed' => [true, 4000], 'ordinary' => [false, 3600]];
    }

    /** @dataProvider partialRefundValues */
    public function testPartialRefundUsesThePreviewForManagedSalesAndTheConfiguredRateOtherwise(bool $managed, int $amount): void
    {
        $store = $this->store();
        $strategy = ['enabled' => true, 'hold_days' => 0, 'value' => 'revenue', 'max_refund_pct' => 50];
        $dest = $this->destination($store, $managed ? $strategy : null, ['refund_rate' => 0.1]);
        $sale = $this->sale(100, 'PARTIAL', '60.00', null);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'payout' => '-20.00', 'transaction_id' => 'PARTIAL', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        // Without a wait the preview counts the refunds of the sale's own second only.
        self::fixture("UPDATE 202_conversion_logs r JOIN 202_conversion_logs s ON s.conv_id = r.reverses_conv_id
            SET r.conv_time = s.conv_time WHERE s.conv_id = $sale");
        $now = time() + 60;
        $queue = $this->queue($store);
        if ($managed) {
            $read = (new StrategyRead(new Connection(self::$db), $store, $queue))->read(1, $dest, ['preview'], null, null, 30, $now);
            self::assertSame('40.00000', $read['preview']['goal']['amount']['USD']);
        }
        self::assertSame(1, $queue->sendDue(20, 5, $now)['sent']);
        self::assertCount(1, $this->bodies);
        self::assertSame($amount, $this->bodies[0]['events'][0]['data']['amount']);
    }

    public function testLateSuccessPreservesTheNextWorkersClaimAndReceipts(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0]);
        $this->sale(100, 'LATE', '60.00', null);
        $this->duringTransport = static function () use ($dest): void {
            self::fixture("UPDATE 202_destination_deliveries SET attempts=attempts+1,
                summary='{\"pixel_id\":\"px_9000\"}', openai_strategy_receipts='{\"px_9000\":true}'
                WHERE destination_id=$dest AND status='pending'");
        };
        self::assertSame(0, $this->queue($store)->sendDue(20, 5, time() + 60)['sent']);
        self::assertCount(1, $this->bodies);
        $row = self::$db->query("SELECT status, summary, openai_strategy_receipts FROM 202_destination_deliveries
            WHERE destination_id=$dest")->fetch_assoc();
        self::assertSame('pending', $row['status']);
        self::assertSame(['pixel_id' => 'px_9000'], json_decode($row['summary'], true));
        self::assertSame(['px_9000' => true], json_decode($row['openai_strategy_receipts'], true));
    }

    public function testProfitPreviewAndTargetRoundAtTheirOwnFinalBoundary(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'value' => 'profit', 'margin_pct' => 50.01]);
        for ($i = 0; $i < 30; $i++) {
            $this->sale(300 + $i, 'PRECISE-' . $i, '99.99', null);
        }
        $queue = $this->queue($store);
        $now = time() + 60;
        $read = (new StrategyRead(new Connection(self::$db), $store, $queue))->read(1, $dest, ['preview', 'target'], null, null, 30, $now);
        self::assertSame(30, $queue->sendDue(40, 15, $now)['sent']);
        self::assertSame(150000, array_sum(array_map(static fn (array $body): int => $body['events'][0]['data']['amount'], $this->bodies)));
        self::assertSame('1500.00000', $read['preview']['goal']['amount']['USD']);
        self::assertSame(['mean' => '50.00', 'low' => '50.00', 'high' => '50.00'], $read['target'][0]['value']);
        self::assertSame('50.00', $read['target'][0]['breakeven']);
    }

    public function testProfitRoundsOnceToTheCurrencyMinorUnit(): void
    {
        $store = $this->store();
        $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'value' => 'profit', 'margin_pct' => 50.01]);
        foreach ([['99.99', 'USD'], ['99.98', 'USD'], ['50.00', 'USD'], ['0.9999', 'KWD'], ['99.00', 'JPY']] as $i => [$gross, $currency]) {
            $conv = $this->sale(100 + $i, 'ROUND-' . $i, $gross, null);
            self::fixture("UPDATE 202_conversion_logs SET currency='$currency' WHERE conv_id=$conv");
        }
        self::assertSame(5, $this->queue($store)->sendDue(20, 5, time() + 60)['sent']);
        self::assertSame([5000, 5000, 2501, 500, 50], array_map(
            static fn (array $body): int => $body['events'][0]['data']['amount'], $this->bodies
        ));
    }

    public function testNonpayableSignupDoesNotMakeTheFirstOrderARepeat(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'new_customers_only' => true]);
        $this->click(100, 31);
        $signup = (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'payout' => '0', 'payable' => false, 'transaction_id' => 'SIGNUP', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        self::fixture('UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=' . (int) $signup['convId']);
        self::assertSame([], self::deliveries($dest));
        $this->sale(101, 'FIRST', '100.00', 9);
        $this->sale(102, 'REPEAT', '100.00', 9);
        self::assertSame(2, $this->queue($store)->sendDue(20, 5, time() + 60)['sent']);
        self::assertSame(['order_created', 'custom'], array_map(
            static fn (array $body): string => $body['events'][0]['type'], $this->bodies
        ));
    }

    public static function qualificationChanges(): array
    {
        return [
            'lower margin' => ['margin', 10, 'withheld'],
            'different profit' => ['margin', 40, 'sent'],
            'customer merged' => ['merge', 50, 'withheld'],
            'identity only' => ['identity', 50, 'sent'],
        ];
    }

    /** @dataProvider qualificationChanges */
    public function testWorkerRequalifiesAtHandoff(string $change, int $margin, string $expected): void
    {
        $store = $this->store();
        (new PaybackMargin(new Connection(self::$db)))->save(1, 50);
        $this->destination($store, [
            'enabled' => true, 'hold_days' => 0, 'others' => 'withhold', 'new_customers_only' => true,
            'value' => 'profit', 'min_profit' => '30.00',
        ], ['send_user_data' => true]);
        $queue = $this->queue($store);
        $now = time() + 60;
        $this->sale(100, 'EARLIER', '100.00', $change === 'identity' ? null : 9);
        self::assertSame(1, $queue->sendDue(20, 5, $now)['sent']);
        self::assertSame(5000, $this->bodies[0]['events'][0]['data']['amount']);
        $this->sale(101, 'REQUALIFY', '100.00', 10);
        $this->duringLookup = static function () use ($change, $margin): void {
            $db = new \mysqli(
                (string) getenv('P202_TEST_DB_HOST'),
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
            try {
                $conn = new Connection($db);
                if ($change === 'merge' || $change === 'identity') {
                    (new MysqlCustomerCrmRepository($conn, new MysqlCustomerRepository($conn), new MysqlCustomerFieldRepository($conn)))
                        ->merge(1, 10, 9);
                } else {
                    (new PaybackMargin($conn))->save(1, $margin);
                }
            } finally {
                $db->close();
            }
        };
        $out = $queue->sendDue(20, 5, $now + 1);
        self::assertCount(1, $this->bodies, 'no stale goal or stale profit was handed to transport');
        self::assertSame(1, $out['retrying']);
        self::assertSame(1, $queue->sendDue(20, 5, $now + 3)[$expected]);
        self::assertCount($expected === 'sent' ? 2 : 1, $this->bodies);
        if ($change === 'identity') {
            self::assertSame([hash('sha256', 'p202c.9')], $this->bodies[1]['events'][0]['user']['external_ids_sha256']);
        } elseif ($expected === 'sent') {
            self::assertSame(4000, $this->bodies[1]['events'][0]['data']['amount']);
        }
    }

    public function testSamePixelResendRechecksTheWithheldSale(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, [
            'enabled' => true, 'hold_days' => 0, 'min_value' => '50.00', 'others' => 'withhold',
        ]);
        $this->sale(100, 'RECHECK-HELD', '40.00', null);
        $queue = $this->queue($store);
        $now = time() + 60;
        self::assertSame(1, $queue->sendDue(20, 5, $now)['withheld']);
        $id = (int) self::$db->query("SELECT delivery_id FROM 202_destination_deliveries WHERE destination_id=$dest")->fetch_row()[0];
        self::assertSame(1, $queue->resend(1, $dest, $id, 'withheld', $now + 1)['queued']);
        self::assertSame(1, $queue->sendDue(20, 5, $now + 2)['withheld']);
        self::assertStringStartsWith(DestinationQueue::STRATEGY_HELD, self::deliveries($dest)[0]['last_error']);
        self::assertSame([], $this->bodies);
    }

    /** @return iterable<string, array{bool}> */
    public static function resendWays(): iterable
    {
        yield 'one delivery' => [false];
        yield 'all of a status' => [true];
    }

    /** @dataProvider resendWays */
    public function testAnOldSummaryThatIsNotJsonDoesNotStopAResend(bool $bulk): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0]);
        $queue = $this->queue($store);
        $now = time() + 60;
        $this->sale(100, 'OLD-SUMMARY', '40.00', null);
        $this->responseStatuses = [400, 200];
        self::assertSame(1, $queue->sendDue(20, 5, $now)['failed']);
        self::fixture("UPDATE 202_destination_deliveries SET summary='{\"pixel_id\": \"cut sho',
            openai_strategy_receipts=NULL WHERE destination_id=$dest");
        $id = (int) self::$db->query(
            "SELECT delivery_id FROM 202_destination_deliveries WHERE destination_id=$dest"
        )->fetch_row()[0];

        self::assertSame(1, $queue->resend(1, $dest, $bulk ? null : $id, 'failed', $now + 1)['queued']);
        self::assertSame(1, $queue->sendDue(20, 5, $now + 2)['sent']);
        self::assertCount(2, $this->bodies);
    }

    public function testBulkResendRequalifiesAFailedGoalAfterAPartialRefund(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, [
            'enabled' => true, 'hold_days' => 0, 'min_value' => '50.00', 'others' => 'custom',
        ]);
        $this->sale(100, 'RECHECK-FAILED', '60.00', null);
        $this->responseStatuses = [400, 200];
        $queue = $this->queue($store);
        $now = time() + 60;
        self::assertSame(1, $queue->sendDue(20, 5, $now)['failed']);
        self::assertSame('order_created', $this->bodies[0]['events'][0]['type']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'payout' => '-20.00', 'transaction_id' => 'RECHECK-FAILED', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        self::assertSame(1, $queue->resend(1, $dest, null, 'failed', $now + 1)['queued']);
        self::assertSame(1, $queue->sendDue(20, 5, $now + 2)['sent']);
        self::assertCount(2, $this->bodies);
        $event = $this->bodies[1]['events'][0];
        self::assertSame('custom', $event['type']);
        self::assertSame('p202_sale', $event['custom_event_name']);
        self::assertSame(4000, $event['data']['amount']);
    }

    public function testSharedPixelCannotUseASiblingsConsentForEuropeanVisitors(): void
    {
        $store = $this->store();
        $first = $this->destination($store, null);
        $second = $this->destination($store, ['enabled' => true, 'hold_days' => 0]);
        $settings = $store->get(1, $second)['settings'];
        $settings['consent'] = ['ad_user_data' => 'granted', 'ad_personalization' => 'granted'];
        try {
            $store->update(1, $second, ['settings' => $settings], time());
            self::fail('ChatGPT Ads does not support per-destination consent signals.');
        } catch (DestinationInputException $e) {
            self::assertStringContainsString('consent', $e->getMessage());
        }
        $this->sale(100, 'SHARED-EEA', '40.00', null);
        $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => true);
        self::assertSame(2, $queue->sendDue(20, 5, time() + 60)['withheld']);
        foreach ([$first, $second] as $dest) {
            self::assertStringContainsString('no field', self::deliveries($dest)[0]['last_error']);
        }
        self::assertSame([], $this->bodies);
    }

    public static function siblingResendOrders(): array
    {
        return ['resend first' => [false], 'original sibling first' => [true]];
    }

    /** @dataProvider siblingResendOrders */
    public function testResendToAnotherPixelKeepsTheOldStrategyDecision(bool $plainFirst): void
    {
        $store = $this->store();
        $settings = ['enabled' => true, 'hold_days' => 0, 'min_value' => '50.00', 'others' => 'withhold'];
        if ($plainFirst) {
            $plain = $this->destination($store, null);
            $managed = $this->destination($store, $settings);
        } else {
            $managed = $this->destination($store, $settings);
            $plain = $this->destination($store, null);
        }
        $this->sale(100, 'RESEND-ANOTHER-PIXEL', '40.00', null);
        $queue = $this->queue($store);
        $now = time() + 60;
        if ($plainFirst) {
            self::assertSame(1, $queue->sendDue(1, 5, $now)['retrying']);
        }
        self::assertSame(1, $queue->sendDue(1, 5, $now)['withheld']);
        // Model a receipt saved before the private history field existed.
        self::fixture("UPDATE 202_destination_deliveries SET openai_strategy_receipts = NULL WHERE destination_id = $managed");
        $config = $store->get(1, $managed)['settings'];
        $after = $now + 120;
        $store->update(1, $managed, ['settings' => ['pixel_id' => 'px_other'] + $config], $after);
        $delivery = (int) self::$db->query("SELECT delivery_id FROM 202_destination_deliveries WHERE destination_id=$managed")->fetch_row()[0];
        self::assertSame(1, $queue->resend(1, $managed, $delivery, 'withheld', $after)['queued']);

        // One delivery a run, the longest due first.
        self::fixture('UPDATE 202_destination_deliveries SET next_attempt_at = ' . ($after + 1) . ' WHERE destination_id = ' . ($plainFirst ? $managed : $plain));
        $first = self::deliveries($plainFirst ? $plain : $managed)[0];
        self::assertSame('pending', $first['status']);
        $out = $queue->sendDue(1, 5, $after);
        self::assertSame(1, $out[$plainFirst ? 'cancelled' : 'withheld']);
        $out = $queue->sendDue(20, 5, $after + 1);
        self::assertSame(1, $out[$plainFirst ? 'withheld' : 'cancelled']);
        self::assertSame('cancelled', self::deliveries($plain)[0]['status']);
        self::assertSame([], $this->bodies);
    }

    public static function outgoingScopeCases(): array
    {
        return ['campaign leaves scope' => [false], 'click source leaves scope' => [true]];
    }

    /** @dataProvider outgoingScopeCases */
    public function testTheLastQueuedDeliveryHandsOffWhenItsScopeChanges(bool $changeSource): void
    {
        $this->campaign(32, null);
        self::fixture('DELETE FROM 202_ppc_accounts WHERE ppc_account_id=71');
        self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id=71,user_id=1,ppc_network_id=1,
            ppc_account_name='Search',ppc_account_deleted=0");
        $store = $this->store();
        $first = $this->destination($store, ['enabled' => true, 'hold_days' => 3], ['campaign_ids' => [31]]);
        $second = $this->destination($store, ['enabled' => true, 'hold_days' => 3],
            ['campaign_ids' => [32], 'event_type' => 'lead_created']);
        $this->sale(100, 'LAST-PENDING', '40.00', null);
        $queue = $this->queue($store);
        $now = time() + 60;
        self::assertSame(0, $queue->sendDue(20, 5, $now)['sent']);
        self::assertSame([], self::deliveries($second));

        $firstSettings = $store->get(1, $first)['settings'];
        $outside = $changeSource ? ['scope' => 'source', 'ppc_account_id' => 71] : ['campaign_ids' => [32]];
        $store->update(1, $first, ['settings' => $outside + $firstSettings], $now + 1);
        $secondSettings = $store->get(1, $second)['settings'];
        $store->update(1, $second, ['settings' => ['campaign_ids' => [31]] + $secondSettings], $now + 2);

        self::assertSame(0, $queue->sendDue(20, 5, $now + 3)['sent']);
        self::assertSame($changeSource ? 'withheld' : 'cancelled', self::deliveries($first)[0]['status']);
        self::assertSame('pending', self::deliveries($second)[0]['status']);
        self::assertSame(1, $queue->sendDue(20, 5, $now + 3 * 86400)['sent']);
        self::assertSame(['lead_created'], array_map(static fn (array $body): string => $body['events'][0]['type'], $this->bodies));
    }

    public function testWorkerLeavesADifferentSourceOnTheSharedPixelOutsideTheStrategy(): void
    {
        self::fixture('DELETE FROM 202_ppc_accounts WHERE ppc_account_id = 71');
        self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id=71,user_id=1,ppc_network_id=1,
            ppc_account_name='Search',ppc_account_deleted=0");
        $store = $this->store();
        $this->destination($store, ['enabled' => true, 'hold_days' => 3], ['scope' => 'source', 'ppc_account_id' => 70]);
        $this->destination($store, null, ['scope' => 'source', 'ppc_account_id' => 71]);
        $this->sale(100, 'SOURCE-MANAGED', '40.00', null);
        $this->sale(101, 'SOURCE-PLAIN', '40.00', null);
        self::fixture('UPDATE 202_clicks SET ppc_account_id=71 WHERE click_id=101');

        self::assertSame(1, $this->queue($store)->sendDue(20, 5, time() + 60)['sent']);
        self::assertSame(['SOURCE-PLAIN'], array_map(static fn (array $body): string => $body['events'][0]['id'], $this->bodies));
    }

    public function testARelevantUnreadableStrategyScopeCannotReleaseTheOrdinaryDestinationEarly(): void
    {
        $store = $this->store();
        $plain = $this->destination($store, null);
        $managed = $this->destination($store, ['enabled' => true, 'hold_days' => 3]);
        $independent = $this->destination($store, null, ['pixel_id' => 'px_other']);
        $settings = $store->get(1, $managed)['settings'];
        $settings['scope'] = 'unknown';
        $json = self::$db->real_escape_string(json_encode($settings, JSON_THROW_ON_ERROR));
        self::fixture("UPDATE 202_destinations SET settings = '$json' WHERE destination_id = $managed");
        $this->sale(100, 'UNKNOWN-SCOPE', '40.00', null);

        self::assertSame(1, $this->queue($store)->sendDue(20, 5, time() + 60)['sent']);
        self::assertSame('sent', self::deliveries($independent)[0]['status']);
        self::assertSame('failed', self::deliveries($plain)[0]['status']);
        self::assertStringContainsString('click scope cannot be read', self::deliveries($plain)[0]['last_error']);
        self::assertCount(1, $this->bodies);
    }

    public function testASaleInAnotherCurrencyIsNotComparedWithTheMinimums(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'min_value' => '10.00']);
        $plain = $this->destination($store, ['enabled' => true, 'hold_days' => 0], ['pixel_id' => 'px_other']);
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

    public function testABrowserPixelFollowsTheQueuesDecisionAfterTheStrategyIsOffOrTheDestinationDisabledOrDeleted(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'others' => 'withhold']);
        $this->sale(100, 'ORD-1', '40.00', 9);
        $held = $this->sale(101, 'ORD-2', '40.00', 9);
        $this->queue($store)->sendDue(20, 5, time() + 5);
        self::assertSame(['withheld'], array_column(array_filter(self::deliveries($dest), static fn (array $d): bool => (int) $d['conv_id'] === $held), 'status'));

        $store->setStrategy(1, $dest, ['enabled' => false], time());
        $plain = $this->sale(102, 'ORD-3', '40.00', 10);
        self::assertStringContainsString('event=order_created&amp;event_id=ORD-3', (string) $this->pixel($plain, 102, 'ORD-3', '40.00'),
            'a sale the queue has not decided goes to the browser once the strategy is off');
        self::assertNull($this->pixel($held, 101, 'ORD-2', '40.00'), 'strategy off: the withheld sale stays withheld');

        self::fixture("UPDATE 202_destinations SET enabled = 0 WHERE destination_id = $dest");
        self::assertNull($this->pixel($held, 101, 'ORD-2', '40.00'), 'destination disabled');

        self::fixture('UPDATE 202_destinations SET enabled = 1, deleted_at = ' . time() . " WHERE destination_id = $dest");
        self::assertNull($this->pixel($held, 101, 'ORD-2', '40.00'), 'destination deleted');

        self::fixture('UPDATE 202_destination_deliveries SET openai_strategy_receipts = NULL WHERE conv_id = ' . $held);
        self::assertNull($this->pixel($held, 101, 'ORD-2', '40.00'), 'a decision recorded only in the summary, as before the upgrade');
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

    public function testAdGroupVerdictUsesMeasuredProfitBeforeDisplayRounding(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'margin_pct' => 14.9]);
        for ($i = 0; $i < 30; ++$i) {
            $this->sale(300 + $i, 'PROFIT-' . $i, '0.10', null);
        }
        $now = time() + 60;
        $hour = intdiv($now - 2 * 86400, 3600) * 3600;
        $day = gmdate('Y-m-d', $hour);
        self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
            campaign_ref='cmpn_a', ad_group_ref='adgrp_a', ad_ref='ad_a', hour_start=$hour,
            spend=11, impressions=3000, platform_clicks=1500, currency='USD', created_at=1, updated_at=1");
        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
            ad_ref='ad_a', day='$day', timezone='UTC', conversions=1000, updated_at=$now");
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $measured = $read->read(1, $dest, ['target', 'ad_groups'], null, null, 7, $now);
        $exact = $read->read(1, $dest, ['ad_groups'], '0.0149', null, 7, $now);
        $rounded = $read->read(1, $dest, ['ad_groups'], '0.01', null, 7, $now);
        self::assertSame('losing', $rounded['ad_groups']['ad_groups'][0]['verdict']);
        self::assertSame('making_money', $exact['ad_groups']['ad_groups'][0]['verdict']);
        self::assertSame($exact['ad_groups']['ad_groups'], $measured['ad_groups']['ad_groups']);
        self::assertSame('0.0149', $measured['target'][0]['breakeven']);
        self::assertSame('0.0149', $measured['target'][0]['value']['low']);
        self::assertSame('0.011', $measured['ad_groups']['ad_groups'][0]['cost_per_goal']);
    }

    public function testCustomEventCannotProjectBiddingGoalsOrTargets(): void
    {
        $store = $this->store();
        $custom = $this->destination($store, null, ['event_type' => 'custom', 'custom_event_name' => 'signup']);
        $this->sale(981, 'custom-goal', '15.00', null);
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $report = static fn (int $id): array => $read->read(1, $id, ['preview', 'target', 'ad_groups', 'goal_counts'], null, null, 7, time());
        $blocked = $report($custom);
        self::assertNull($blocked['preview']);
        self::assertSame([], $blocked['target']);
        self::assertSame('unavailable', $blocked['read_as']);
        self::assertStringContainsString('standard event', $blocked['strategy_unavailable']);
        self::assertSame(0, $blocked['goal_counts']['sent']);
        self::assertNull($blocked['ad_groups']['breakeven']);
        $normal = $report($this->destination($store, null, ['pixel_id' => 'px_1234']));
        self::assertSame('switched_on', $normal['read_as']);
        self::assertSame(1, $normal['preview']['goal']['n']);
        self::assertArrayNotHasKey('strategy_unavailable', $normal);
    }

    public function testAdGroupIdentitySurvivesReusedAdReferences(): void
    {
        $store = $this->store();
        $destination = $this->destination($store, null);
        $now = time();
        $hour = intdiv($now - 2 * 86400, 3600) * 3600;
        $day = gmdate('Y-m-d', $hour);
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $report = static fn (?string $campaign): array => $read->read(1, $destination, ['ad_groups'], '20', $campaign, 7, $now)['ad_groups'];
        foreach (['A' => ['Z', 10, 1], 'B' => ['B', 20, 3]] as $owner => [$campaign, $spend, $goals]) {
            self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_$owner',
                campaign_ref='cmpn_$campaign', ad_group_ref='adgrp_$owner', ad_ref='ad_X', hour_start=$hour,
                spend=$spend, impressions=3000, platform_clicks=15, currency='USD', created_at=1, updated_at=1");
            self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_$owner',
                ad_ref='ad_X', day='$day', timezone='UTC', conversions=$goals, updated_at=$now");
        }
        // The click carries the ad variable alone. It belongs to neither
        // group unambiguously, even after narrowing the campaign.
        self::fixture("INSERT INTO 202_ppc_networks SET ppc_network_id=64401, user_id=1, ppc_network_name='Group fixture',
            ppc_network_platform='chatgpt_ads', ppc_network_time=0");
        self::fixture("INSERT INTO 202_ppc_network_variables SET ppc_variable_id=64401, ppc_network_id=64401,
            name='ad_id', parameter='ad_id', placeholder='{ad_id}'");
        self::fixture("INSERT INTO 202_custom_variables SET custom_variable_id=644001, ppc_variable_id=64401, variable='ad_X'");
        self::fixture("INSERT INTO 202_variable_sets2 SET variable_set_id=644001, variables='644001'");
        self::fixture("INSERT INTO 202_dataengine SET user_id=1, click_id=6440001, click_time=$hour+60, ppc_network_id=64401,
            ppc_account_id=70, aff_campaign_id=31, variable_set_id='644001', clicks=1, leads=1, income=10");
        try {
            self::assertSame(0, $report('cmpn_Z')['totals']['clicks']);
            self::fixture("UPDATE 202_spend_ledger SET ad_ref='ad_x' WHERE account_ref='acct_B'");
            self::assertSame(0, $report('cmpn_Z')['totals']['clicks']);
            self::fixture("UPDATE 202_spend_ledger SET ad_ref='ad_Y' WHERE account_ref='acct_B'");
            self::assertSame(1, $report('cmpn_Z')['totals']['clicks']);
            self::assertSame('10.00', $report('cmpn_Z')['ad_groups'][0]['income']);
            // A sale in another currency is beside the account's income, not in it.
            self::fixture("INSERT INTO 202_conversion_logs SET click_id=6440001, user_id=1, campaign_id=31, click_payout=10, currency='EUR',
                transaction_id='theme', dedupe_key='theme', click_time=$hour+60, conv_time=$hour+90, ip='', user_agent='', time_difference='', pixel_type=0");
            $row = $report('cmpn_Z')['ad_groups'][0];
            self::assertSame('0.00', $row['income']);
            self::assertSame([['currency' => 'EUR', 'conversions' => 1, 'amount' => '10.00000']], $row['other_currencies']);
            self::fixture("UPDATE 202_spend_ledger SET ad_ref='ad_X' WHERE account_ref='acct_B'");
        } finally {
            self::fixture('DELETE FROM 202_conversion_logs WHERE click_id=6440001');
            self::fixture('DELETE FROM 202_dataengine WHERE user_id=1 AND click_id=6440001');
            self::fixture('DELETE FROM 202_variable_sets2 WHERE variable_set_id=644001');
            self::fixture('DELETE FROM 202_custom_variables WHERE custom_variable_id=644001');
            self::fixture('DELETE FROM 202_ppc_network_variables WHERE ppc_variable_id=64401');
            self::fixture('DELETE FROM 202_ppc_networks WHERE ppc_network_id=64401 AND user_id=1');
        }
        $all = $report(null);
        self::assertCount(2, $all['ad_groups']);
        self::assertSame(4, $all['totals']['goal_events']);
        self::assertSame('30.00', $all['totals']['spend']);
        self::assertStringContainsString('ambiguous', implode(' ', $all['notes']));
        foreach (['B' => ['B', '20.00', 3], 'A' => ['Z', '10.00', 1]] as $owner => [$campaign, $spend, $goals]) {
            $row = array_column($all['ad_groups'], null, 'account_ref')['acct_' . $owner];
            self::assertSame(['cmpn_' . $campaign, 'adgrp_' . $owner, $spend, $goals],
                [$row['campaign_ref'], $row['ad_group_ref'], $row['spend'], $row['goal_events']]);
            $filtered = $report('cmpn_' . $campaign);
            self::assertSame($spend, $filtered['totals']['spend']);
            self::assertSame($goals, $filtered['totals']['goal_events']);
            self::assertStringContainsString('ambiguous', implode(' ', $filtered['notes']));
        }
        self::fixture("UPDATE 202_spend_ledger SET campaign_ref='cmpn_B', ad_group_ref='adgrp_B' WHERE account_ref='acct_A'");
        self::assertCount(2, $report('cmpn_B')['ad_groups']);
        self::fixture("DELETE FROM 202_ad_platform_conversions WHERE account_ref='acct_B'");
        $partial = $report(null);
        self::assertNull($partial['totals']['goal_events']);
        self::assertSame([null, 1], array_column($partial['ad_groups'], 'goal_events'));
        // Daily counts do not identify which group an ad was in.
        self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_A',
            campaign_ref='cmpn_new', ad_group_ref='adgrp_new', ad_ref='ad_X', hour_start=$hour+3600,
            spend=5, currency='USD', created_at=1, updated_at=1");
        self::assertCount(3, $report(null)['ad_groups']);
        $moved = $report('cmpn_new');
        self::assertNull($moved['totals']['goal_events']);
        self::assertStringContainsString('cannot be split', implode(' ', $moved['notes']));
    }

    public function testConversionCoverageBeforeAdGroupJudgments(): void
    {
        $store = $this->store();
        $destination = $this->destination($store, null);
        $now = time();
        $hour = intdiv($now - 2 * 86400, 3600) * 3600;
        $day = gmdate('Y-m-d', $hour);
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $report = static fn (?string $campaign): array => $read->read(1, $destination, ['ad_groups', 'goal_counts'], '20', $campaign, 7, $now);
        foreach (['a' => 'USD', 'b' => 'EUR'] as $ad => $currency) {
            self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
                campaign_ref='cmpn_$ad', ad_group_ref='adgrp_$ad', ad_ref='ad_$ad', hour_start=$hour,
                spend=1000, impressions=3000, platform_clicks=1500, currency='$currency', created_at=1, updated_at=1");
        }
        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_2',
            ad_ref='ad_a', day='$day', timezone='UTC', conversions=1, updated_at=$now");
        $partial = $report(null);
        self::assertNull($partial['ad_groups']['ad_groups'][0]['verdict']);
        self::assertNull($partial['ad_groups']['ad_groups'][0]['pooled_cost_per_goal']);
        self::assertNull($partial['goal_counts']['openai_goal_conversions']);
        self::assertStringContainsString('incomplete', implode(' ', $partial['goal_counts']['notes']));
        self::assertSame(0, $report('cmpn_a')['ad_groups']['other_currency_rows']);
        self::assertStringContainsString('currency', implode(' ', $report('cmpn_b')['ad_groups']['notes']));
        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
            ad_ref='ad_a', day='$day', timezone='UTC', conversions=0, updated_at=$now");
        self::assertSame('losing', $report('cmpn_a')['ad_groups']['ad_groups'][0]['verdict']);
        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
            ad_ref='ad_b', day='$day', timezone='UTC', conversions=4, updated_at=$now");
        self::assertSame(0, $report('cmpn_a')['goal_counts']['openai_goal_conversions']);
        foreach (['cmpn_b', null] as $campaign) {
            $subset = $report($campaign);
            self::assertNull($subset['goal_counts']['openai_goal_conversions']);
            self::assertStringContainsString('currency', implode(' ', $subset['goal_counts']['notes']));
            self::assertStringNotContainsString('reports fewer', implode(' ', $subset['goal_counts']['notes']));
        }
        self::fixture("INSERT INTO 202_ad_connections SET connection_id=4451,user_id=1,platform='openai_ads',
            account_ref='acct_1',name='Spend',currency='USD',timezone='UTC',credentials='{}',setup='{}',status='active',created_at=1,updated_at=1");
        try {
            self::fixture("INSERT INTO 202_ad_spend_sync SET user_id=1,connection_id=4451,enabled=1,conversions_from=$hour,updated_at=1");
            self::assertNull($report('cmpn_a')['ad_groups']['ad_groups'][0]['verdict']);
            self::fixture("UPDATE 202_ad_platform_conversions SET conversions=200 WHERE user_id=1 AND account_ref='acct_1'");
            self::fixture('UPDATE 202_ad_spend_sync SET conversions_from=NULL WHERE user_id=1 AND connection_id=4451');
            self::assertSame('making_money', $report('cmpn_a')['ad_groups']['ad_groups'][0]['verdict']);
        } finally {
            self::fixture('DELETE FROM 202_ad_spend_sync WHERE user_id=1 AND connection_id=4451');
            self::fixture('DELETE FROM 202_ad_connections WHERE user_id=1 AND connection_id=4451');
        }
    }

    public function testOverlappingLeadsShareOnePurchaseAcrossMergedCustomers(): void
    {
        $store = $this->store();
        $this->campaign(32, null, 'replace');
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'margin_pct' => 100,
            'new_customers_only' => false], ['event_types' => [31 => 'lead_created']]);
        $now = time();
        for ($i = 0; $i < 15; $i++) {
            $customer = 200 + $i;
            $alias = 400 + $i;
            foreach ([$customer, $alias] as $id) {
                self::fixture("INSERT INTO 202_customers SET customer_id=$id, user_id=1, primary_ref='c-$id',
                    first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
            }
            $early = $this->sale(300 + $i, 'EARLY-' . $i, '0', $customer);
            $late = $this->sale(400 + $i, 'LATE-' . $i, '0', $i % 2 === 0 ? $alias : $customer);
            $order = $this->sale(500 + $i, 'ORDER-' . $i, '100', $customer, 32);
            self::fixture("UPDATE 202_customers SET merged_into_customer_id=$customer WHERE customer_id=$alias");
            self::fixture('UPDATE 202_conversion_logs SET conv_time=' . ($now - 97 * 86400) . " WHERE conv_id=$early");
            self::fixture('UPDATE 202_conversion_logs SET conv_time=' . ($now - 95 * 86400) . " WHERE conv_id=$late");
            self::fixture('UPDATE 202_conversion_logs SET conv_time=' . ($now - 85 * 86400) . " WHERE conv_id=$order");
        }
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $targets = array_column($read->read(1, $dest, ['target'], null, null, 30, $now)['target'], null, 'event_type');
        $lead = $targets['lead_created'];
        self::assertSame('50.00', $lead['breakeven']);
        self::assertSame([30, 15, 50.0], [$lead['events'], $lead['customers'], $lead['close_rate_pct']]);
        self::assertLessThanOrEqual(35, (float) $lead['suggested']);
    }

    public function testMatureGoalCountsOnlyLaterPurchasesAsRepeats(): void
    {
        $store = $this->store();
        $destination = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'margin_pct' => 50,
            'new_customers_only' => true]);
        $now = time();
        $at = $now - 95 * 86400;
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        foreach ([300 => '12.00', 400 => '24.00'] as $first => $mean) {
            for ($i = 0; $i < 30; ++$i) {
                $id = $this->sale($first + $i, 'REPEAT-' . ($first + $i), '24.00', 200 + $i);
                self::fixture("UPDATE 202_conversion_logs SET conv_time=$at WHERE conv_id=$id");
            }
            $target = $read->read(1, $destination, ['target'], null, null, 30, $now)['target'][0];
            self::assertSame($mean, $target['with_repeats']['mean']);
        }
    }

    public static function reportingZones(): iterable
    {
        yield 'UTC' => ['UTC', '2026-06-18', 24];
        yield 'short day' => ['America/Los_Angeles', '2026-03-08', 23];
        yield 'long day' => ['America/Los_Angeles', '2026-11-01', 25];
    }

    /** @dataProvider reportingZones */
    public function testReportDaysMatchSpendGoalsAndSends(string $zone, string $day, int $hours): void
    {
        $store = $this->store();
        $destination = $this->destination($store, null);
        $start = (new \DateTimeImmutable($day, new \DateTimeZone($zone)))->getTimestamp();
        $end = $start + $hours * 3600;
        $now = $end + 6 * 3600;
        foreach ([$start - 3600, $start, $end - 3600, $end] as $i => $hour) {
            self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
                campaign_ref='cmpn_a', ad_group_ref='adgrp_a', ad_ref='ad_a', hour_start=$hour,
                spend=100, impressions=900, platform_clicks=30, currency='USD', created_at=1, updated_at=1");
            $convId = 2000 + $i;
            self::fixture("INSERT INTO 202_destination_deliveries SET user_id=1, destination_id=$destination, conv_id=$convId,
                kind='conversion', status='sent', summary=JSON_OBJECT('event', 'order_created'), next_attempt_at=$hour, sent_at=$hour, created_at=$hour");
        }
        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
            ad_ref='ad_a', day='$day', timezone='$zone', conversions=20, updated_at=$now");
        $strategy = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $read = $strategy->read(1, $destination, ['ad_groups', 'goal_counts'], '40.00', null, 1, $now);
        $groups = $read['ad_groups'];
        self::assertSame([$start, $end - 1], [$groups['from'], $groups['to']]);
        self::assertSame('200.00', $groups['totals']['spend']);
        self::assertSame('making_money', $groups['ad_groups'][0]['verdict']);
        self::assertSame([2, 20], [$read['goal_counts']['goal_sent'], $read['goal_counts']['openai_goal_conversions']]);

        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_2',
            ad_ref='ad_b', day='$day', timezone='Asia/Tokyo', conversions=5, updated_at=$now");
        $mixed = $strategy->read(1, $destination, ['ad_groups', 'goal_counts'], '40.00', null, 1, $now);
        self::assertNull($mixed['ad_groups']['ad_groups'][0]['verdict']);
        self::assertNull($mixed['ad_groups']['ad_groups'][0]['cost_per_goal']);
        self::assertStringContainsString('reporting time zone', implode(' ', $mixed['goal_counts']['notes']));
        self::assertStringNotContainsString('fewer goal conversions', implode(' ', $mixed['goal_counts']['notes']));
    }

    public function testDecimalAdRefsReadAsTheirOwnAds(): void
    {
        $store = $this->store();
        $destination = $this->destination($store, null);
        $start = (new \DateTimeImmutable('2026-11-10', new \DateTimeZone('UTC')))->getTimestamp();
        $now = $start + 30 * 3600;
        foreach (['5571' => ['plain', '22.25', 3], '005571' => ['padded', '10', 1]] as $ad => [$group, $spend, $goals]) {
            self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
                campaign_ref='cmpn_a', ad_group_ref='adgrp_$group', ad_ref='$ad', hour_start=$start,
                spend=$spend, impressions=900, platform_clicks=30, currency='USD', created_at=1, updated_at=1");
            self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
                ad_ref='$ad', day='2026-11-10', timezone='UTC', conversions=$goals, updated_at=$now");
        }
        $strategy = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $read = $strategy->read(1, $destination, ['ad_groups', 'goal_counts'], '40.00', null, 1, $now);
        $rows = array_map(static fn (array $r): array => [$r['ad_group_ref'], $r['spend'], $r['goal_events']],
            $read['ad_groups']['ad_groups']);
        self::assertSame([['adgrp_plain', '22.25', 3], ['adgrp_padded', '10.00', 1]], $rows);
        self::assertSame(4, $read['goal_counts']['openai_goal_conversions']);
    }

    public function testOldOrdersCannotBecomeStepsValuedAtExcludedRepeatPurchases(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'margin_pct' => 50,
            'new_customers_only' => true]);
        for ($i = 0; $i < 30; $i++) {
            $customer = 200 + $i;
            self::fixture("INSERT INTO 202_customers SET customer_id=$customer, user_id=1, primary_ref='c-$customer',
                first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
            $this->sale(300 + $i, 'FIRST-' . $i, '100', $customer);
            $this->sale(400 + $i, 'NEXT-' . $i, '400', $customer);
        }
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $recent = $read->read(1, $dest, ['target'], null, null, 30, time() + 86400)['target'][0];
        self::assertSame(['sale', '50.00', '35.00'], [$recent['kind'], $recent['breakeven'], $recent['suggested']]);
        $old = $read->read(1, $dest, ['target'], null, null, 30, time() + 100 * 86400)['target'][0];
        self::assertSame(['sale', 0, 30, null, null],
            [$old['kind'], $old['events'], $old['needed'], $old['breakeven'], $old['suggested']]);
    }

    public function testTargetUsesRetainedProfitWithoutRewritingThePreview(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 3, 'margin_pct' => 50]);
        $now = time();
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        for ($i = 0; $i < 30; ++$i) {
            $id = $this->sale(300 + $i, 'LATE-' . $i, '100.00', null);
            self::fixture('UPDATE 202_conversion_logs SET conv_time=' . ($now - 6 * 86400) . " WHERE conv_id=$id");
            $repo->record(1, [
                'click_id' => 300 + $i, 'payout' => '-20.00', 'transaction_id' => 'LATE-' . $i, 'source' => 'api',
            ], MatchMethod::CLICK_ID);
        }
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        foreach ([['40.00', '28.00'], ['0.00', null]] as [$profit, $target]) {
            $data = $read->read(1, $dest, ['preview', 'target'], null, null, 30, $now + 60);
            self::assertSame(30, $data['preview']['goal']['n']);
            self::assertSame(30, $data['target'][0]['events']);
            self::assertSame([$profit, $target], [$data['target'][0]['breakeven'], $data['target'][0]['suggested']]);
            self::fixture('UPDATE 202_conversion_logs SET click_payout=-100 WHERE user_id=1 AND reverses_conv_id IS NOT NULL');
        }
    }

    public function testLaterSalesAfterManyOtherCurrencyPurchasesStillCount(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'margin_pct' => 50],
            ['event_types' => [31 => 'lead_created']]);
        $now = time();
        for ($i = 0; $i < 30; ++$i) {
            $customer = 200 + $i;
            self::fixture("INSERT INTO 202_customers SET customer_id=$customer, user_id=1, primary_ref='c-$customer',
                first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
            $lead = $this->sale(300 + $i, 'LEAD-' . $i, '0', $customer);
            self::fixture('UPDATE 202_conversion_logs SET conv_time=' . ($now - 95 * 86400) . " WHERE conv_id=$lead");
        }
        $time = $now - 85 * 86400;
        $orders = [];
        for ($i = 0; $i < 1001; ++$i) {
            $orders[] = "(1,200,31,$time,10,1,0,'EUR','euro-$i')";
        }
        $orders[] = "(1,200,31,$time,120,1,0,'USD','dollar')";
        self::fixture('INSERT INTO 202_conversion_logs
            (user_id,customer_id,campaign_id,conv_time,click_payout,payable,deleted,currency,dedupe_key) VALUES '
            . implode(',', $orders));
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $target = $read->read(1, $dest, ['target'], null, null, 30, $now)['target'][0];
        self::assertSame(['step', 3.3, '2.00'], [$target['kind'], $target['close_rate_pct'], $target['breakeven']]);
        // The account-currency orders alone can span more than one page.
        self::fixture("UPDATE 202_conversion_logs SET currency='USD' WHERE user_id=1 AND customer_id=200 AND currency='EUR'");
        $target = $read->read(1, $dest, ['target'], null, null, 30, $now)['target'][0];
        self::assertSame('168.83', $target['breakeven']);
    }

    /** @dataProvider followOnScopes */
    public function testDestinationMarginPricesItsOwnFollowOnSales(array $scope, ?string $breakeven): void
    {
        $store = $this->store();
        $this->campaign(32, null, 'replace');
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'margin_pct' => 25],
            $scope + ['event_types' => [31 => 'lead_created']]);
        $now = time();
        for ($i = 0; $i < 30; $i++) {
            $customer = 200 + $i;
            self::fixture("INSERT INTO 202_customers SET customer_id=$customer, user_id=1, primary_ref='c-$customer',
                first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
            $lead = $this->sale(300 + $i, 'LEAD-' . $i, '0', $customer);
            $order = $this->sale(400 + $i, 'ORDER-' . $i, '100', $customer, 32);
            self::fixture('UPDATE 202_conversion_logs SET conv_time=' . ($now - 95 * 86400) . " WHERE conv_id=$lead");
            self::fixture('UPDATE 202_conversion_logs SET conv_time=' . ($now - 85 * 86400) . " WHERE conv_id=$order");
        }
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $targets = array_column($read->read(1, $dest, ['target'], null, null, 30, $now)['target'], null, 'event_type');
        self::assertSame(['step', $breakeven], [$targets['lead_created']['kind'], $targets['lead_created']['breakeven']]);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: ?string}> */
    public static function followOnScopes(): iterable
    {
        yield 'a later sale the destination sends' => [[], '25.00'];
        yield 'a later sale of a campaign it does not send' => [['campaign_ids' => [31]], null];
    }

    public function testMissingPageIsNotAReportedGoalOrTargetSample(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'margin_pct' => 50]);
        $this->sale(100, 'MISSING', '80', null);
        $this->sale(101, 'READY', '40', null);
        self::fixture('DELETE FROM 202_clicks_site WHERE click_id=100');
        $queue = $this->queue($store);
        $now = time() + 60;
        $read = (new StrategyRead(new Connection(self::$db), $store, $queue))->read(1, $dest, ['preview', 'target'], null, null, 30, $now);
        self::assertSame([1, 1, 1], [$read['preview']['goal']['n'], $read['preview']['not_sent']['n'], $read['target'][0]['events']]);
        self::assertSame([], $this->bodies);
        self::assertSame(1, $queue->sendDue(10, 5, $now)['sent']);
        self::assertSame('READY', $this->bodies[0]['events'][0]['id']);
    }

    public function testGoalHistoryDistinguishesLegacyCustomAndIndeterminateSends(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, null);
        $hour = intdiv(time() - 2 * 86400, 3600) * 3600;
        foreach ([['event' => 'custom'], ['event' => 'order_created'], ['event' => 'custom', 'goal' => true],
            ['event' => 'order_created', 'goal' => false], [], ['goal' => 'maybe']] as $i => $summary) {
            $id = 2000 + $i;
            $json = json_encode($summary, JSON_THROW_ON_ERROR);
            self::fixture("INSERT INTO 202_destination_deliveries SET user_id=1, destination_id=$dest, conv_id=$id,
                kind='conversion', status='sent', summary='$json', next_attempt_at=$hour, sent_at=$hour, created_at=$hour");
        }
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $counts = $read->read(1, $dest, ['goal_counts'], null, null, 30, time())['goal_counts'];
        self::assertSame([6, 2], [$counts['sent'], $counts['goal_sent']]);
        self::assertStringContainsString('2 sends', implode(' ', $counts['notes']));
    }

    public function testEarlierClickAndPartialLedgerHoursDoNotProduceFalseAlarms(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0]);
        $this->sale(100, 'EARLIER-CLICK', '40', null);
        $queue = $this->queue($store);
        $sent = time() + 60;
        self::assertSame(1, $queue->sendDue(10, 5, $sent)['sent']);
        $day = gmdate('Y-m-d', $sent);
        $hour = (int) strtotime($day . ' 12:00 UTC');
        self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
            campaign_ref='cmpn_a', ad_group_ref='adgrp_a', ad_ref='ad_a', hour_start=$hour,
            spend=10, impressions=90, platform_clicks=3, currency='USD', created_at=1, updated_at=1");
        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
            ad_ref='ad_a', day='$day', timezone='UTC', conversions=0, updated_at=$sent");
        $strategy = new StrategyRead(new Connection(self::$db), $store, $queue);
        $counts = $strategy->read(1, $dest, ['goal_counts'], null, null, 1, $hour + 86400)['goal_counts'];
        self::assertSame(1, $counts['goal_sent']);
        self::assertStringNotContainsString('fewer goal conversions', implode(' ', $counts['notes']));
        self::fixture("UPDATE 202_ad_platform_conversions SET timezone='Asia/Kolkata', conversions=2 WHERE user_id=1");
        $edge = $hour + 6 * 3600;
        self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
            campaign_ref='cmpn_a', ad_group_ref='adgrp_a', ad_ref='ad_a', hour_start=$edge,
            spend=990, impressions=900, platform_clicks=30, currency='USD', created_at=1, updated_at=1");
        $read = $strategy->read(1, $dest, ['ad_groups'], '40', null, 1, $hour + 86400)['ad_groups'];
        self::assertSame(2, $read['totals']['goal_events']);
        $row = $read['ad_groups'][0];
        self::assertNull($row['cost_per_goal']);
        self::assertNull($row['verdict']);
        self::assertStringContainsString('hour', implode(' ', $read['notes']));
    }

    public static function reportingDayBoundaries(): array
    {
        return [
            ['America/Santiago', '2026-09-05', '2026-09-06'],
            ['America/Santiago', '2026-09-06', '2026-09-07'],
            ['Africa/Cairo', '2026-04-23', '2026-04-24'],
            ['Africa/Cairo', '2026-04-24', '2026-04-25'],
            ['America/Havana', '2025-11-01', '2025-11-02'],
            ['America/Havana', '2025-11-02', '2025-11-03'],
            ['America/New_York', '2026-11-01', '2026-11-02'],
            ['UTC', '2026-09-06', '2026-09-07'],
        ];
    }

    /** @dataProvider reportingDayBoundaries */
    public function testCompleteReportingDayAcrossClockChanges(string $zone, string $day, string $today): void
    {
        $store = $this->store();
        $destination = $this->destination($store, null);
        $now = (int) strtotime("$today 12:00 $zone");
        $start = (int) strtotime("$day 00:00 $zone");
        $end = (int) strtotime("$today 00:00 $zone");
        foreach ([$start, $end - 3600, $end] as $hour) {
            self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
                campaign_ref='cmpn_a', ad_group_ref='adgrp_a', ad_ref='ad_a', hour_start=$hour,
                spend=15, impressions=90, platform_clicks=3, currency='USD', created_at=1, updated_at=1");
        }
        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
            ad_ref='ad_a', day='$day', timezone='$zone', conversions=7, updated_at=$now");
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $data = $read->read(1, $destination, ['ad_groups', 'goal_counts'], '20', null, 1, $now);
        self::assertSame(7, $data['goal_counts']['openai_goal_conversions']);
        self::assertSame(7, $data['ad_groups']['totals']['goal_events']);
        self::assertSame(30.0, (float) $data['ad_groups']['totals']['spend']);
    }

    public function testHalfHourZoneDistinguishesMissingDaysFromReportedZero(): void
    {
        $store = $this->store();
        $destination = $this->destination($store, null);
        $now = (int) strtotime('2026-12-19 12:00 UTC');
        $hour = (int) strtotime('2026-12-18 10:00 UTC');
        foreach (['a', 'b'] as $ad) {
            self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
                campaign_ref='cmpn_a', ad_group_ref='adgrp_$ad', ad_ref='ad_$ad', hour_start=$hour,
                spend=15, impressions=90, platform_clicks=3, currency='USD', created_at=1, updated_at=1");
        }
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        foreach (['a' => 3, 'b' => 0] as $ad => $n) {
            self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
                ad_ref='ad_$ad', day='2026-12-18', timezone='Asia/Kolkata', conversions=$n, updated_at=$now");
            $data = $read->read(1, $destination, ['ad_groups', 'goal_counts'], '20', null, 1, $now);
            $groups = self::byAdGroup($data['ad_groups']);
            self::assertSame(3, $groups['a']['goal_events']);
            self::assertSame($ad === 'a' ? null : 0, $groups['b']['goal_events']);
            self::assertNull($groups['b']['verdict']);
            self::assertSame($ad === 'a' ? null : 3, $data['ad_groups']['totals']['goal_events']);
            self::assertSame($ad === 'a' ? null : 3, $data['goal_counts']['openai_goal_conversions']);
            self::assertStringContainsString('hour', implode(' ', $data['goal_counts']['notes']));
        }
    }

    public function testGoalGapNeedsObservedAdsInTheWindow(): void
    {
        $store = $this->store();
        $id = $this->destination($store, null);
        $now = (int) strtotime('2026-12-19 12:00 UTC');
        $hour = $now - 86400;
        self::fixture("INSERT INTO 202_destination_deliveries SET user_id=1, destination_id=$id, conv_id=8000,
            kind='conversion', status='sent', summary=JSON_OBJECT('event', 'order_created'),
            next_attempt_at=$hour, sent_at=$hour, created_at=$hour");
        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
            ad_ref='ad_a', day='2026-12-19', timezone='UTC', conversions=1, updated_at=$now");
        $strategy = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $read = static fn (): array => $strategy->read(1, $id, ['goal_counts'], null, null, 1, $now)['goal_counts'];
        $absent = $read();
        self::assertNull($absent['openai_goal_conversions']);
        self::assertSame(1, $absent['goal_sent']);
        self::assertStringContainsString('incomplete', implode(' ', $absent['notes']));
        self::assertStringNotContainsString('reports fewer', implode(' ', $absent['notes']));
        self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
            campaign_ref='cmpn_a', ad_group_ref='adgrp_a', ad_ref='ad_a', hour_start=$hour,
            spend=0, impressions=3, platform_clicks=1, currency='USD', created_at=1, updated_at=1");
        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
            ad_ref='ad_a', day='2026-12-18', timezone='UTC', conversions=0, updated_at=$now");
        $observed = $read();
        self::assertSame(0, $observed['openai_goal_conversions']);
        self::assertStringContainsString('reports fewer', implode(' ', $observed['notes']));
    }

    public function testSpendOrderAndTotalsRetainLedgerPrecision(): void
    {
        $store = $this->store();
        $id = $this->destination($store, null);
        $now = (int) strtotime('2026-12-19 12:00 UTC');
        $hour = $now - 86400;
        foreach (['a' => '0.004', 'z' => '0.004001', 'c' => '1.006', 'd' => '0.00'] as $ad => $amount) {
            self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
                campaign_ref='cmpn_a', ad_group_ref='adgrp_$ad', ad_ref='ad_$ad', hour_start=$hour,
                spend=$amount, impressions=90, platform_clicks=3, currency='USD', created_at=1, updated_at=1");
            self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
                ad_ref='ad_$ad', day='2026-12-18', timezone='UTC', conversions=1, updated_at=$now");
        }
        $strategy = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $groups = $strategy->read(1, $id, ['ad_groups'], '5', null, 1, $now)['ad_groups'];
        self::assertSame(['1.006', '0.004001', '0.004', '0.00'], array_column($groups['ad_groups'], 'spend'));
        self::assertSame('1.014001', $groups['totals']['spend']);
    }

    public function testDelayedGoalIsCountedAtSendWithoutAFalseDeliveryGap(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 3]);
        $this->sale(100, 'HELD', '40.00', null);
        $queue = $this->queue($store);
        $sent = time() + 3 * 86400 + 60;
        self::assertSame(1, $queue->sendDue(10, 5, $sent)['sent']);
        $day = gmdate('Y-m-d', $sent);
        self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
            ad_ref='ad_a', day='$day', timezone='UTC', conversions=0, updated_at=$sent");
        $hour = intdiv($sent, 3600) * 3600;
        self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
            campaign_ref='cmpn_a', ad_group_ref='adgrp_a', ad_ref='ad_a', hour_start=$hour,
            spend=1, impressions=3, platform_clicks=1, currency='USD', created_at=1, updated_at=1");
        $strategy = new StrategyRead(new Connection(self::$db), $store, $queue);
        $read = $strategy->read(1, $dest, ['goal_counts'], null, null, 1, $sent + 86400)['goal_counts'];
        self::assertSame([1, 0], [$read['goal_sent'], $read['openai_goal_conversions']]);
        self::assertStringContainsString('earlier sales', implode(' ', $read['notes']));
        self::assertStringNotContainsString('fewer goal conversions', implode(' ', $read['notes']));
    }

    public function testCampaignGoalCountsDoNotReportADestinationDeliveryDeficit(): void
    {
        $store = $this->store();
        $destination = $this->destination($store, null);
        $now = time();
        $hour = intdiv($now - 2 * 86400, 3600) * 3600;
        $day = gmdate('Y-m-d', $hour);
        foreach (['a' => 1, 'b' => 9] as $campaign => $conversions) {
            self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
                campaign_ref='cmpn_$campaign', ad_group_ref='adgrp_$campaign', ad_ref='ad_$campaign', hour_start=$hour,
                spend=120, impressions=900, platform_clicks=30, currency='USD', created_at=1, updated_at=1");
            self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
                ad_ref='ad_$campaign', day='$day', timezone='UTC', conversions=$conversions, updated_at=$now");
        }
        for ($convId = 1000; $convId < 1010; $convId++) {
            self::fixture("INSERT INTO 202_destination_deliveries SET user_id=1, destination_id=$destination, conv_id=$convId,
                kind='conversion', status='sent', summary=JSON_OBJECT('event', 'order_created'), next_attempt_at=$hour, sent_at=$hour, created_at=$hour");
        }

        $strategy = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $deficit = 'OpenAI reports fewer goal conversions than Prosper202 sent';
        $all = $strategy->read(1, $destination, ['goal_counts'], null, null, 30, $now)['goal_counts'];
        self::assertSame([10, 10], [$all['goal_sent'], $all['openai_goal_conversions']]);
        self::assertStringNotContainsString($deficit, implode(' ', $all['notes']));

        $campaign = $strategy->read(1, $destination, ['goal_counts'], null, 'cmpn_a', 30, $now)['goal_counts'];
        self::assertSame([10, 1], [$campaign['goal_sent'], $campaign['openai_goal_conversions']]);
        $notes = implode(' ', $campaign['notes']);
        self::assertStringNotContainsString($deficit, $notes);
        self::assertStringContainsString('the whole destination', $notes);
        self::assertStringContainsString('selected campaign', $notes);

        self::fixture("UPDATE 202_ad_platform_conversions SET conversions=1 WHERE user_id=1 AND platform='openai_ads' AND ad_ref='ad_b'");
        $all = $strategy->read(1, $destination, ['goal_counts'], null, null, 30, $now)['goal_counts'];
        self::assertSame([10, 2], [$all['goal_sent'], $all['openai_goal_conversions']]);
        self::assertStringContainsString($deficit, implode(' ', $all['notes']));
        self::assertSame([], $this->bodies);
    }

    public function testAnAdGroupWhoseCreditsOutweighItsSpendDoesNotStopTheRead(): void
    {
        $now = time();
        $hour = intdiv($now - 2 * 86400, 3600) * 3600;
        $day = gmdate('Y-m-d', $hour);
        foreach (['plain' => [400, 10], 'credited' => [-20, 2]] as $name => [$spend, $goal]) {
            self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
                campaign_ref='cmpn_1', ad_group_ref='adgrp_$name', ad_ref='ad_$name', hour_start=$hour,
                spend=$spend, impressions=900, platform_clicks=30, currency='USD', created_at=1, updated_at=1");
            self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads',
                account_ref='acct_1', ad_ref='ad_$name', day='$day', timezone='UTC',
                conversions=$goal, updated_at=$now");
        }
        $read = fn (): array => self::byAdGroup(
            (new AdGroupThemes(new Connection(self::$db)))->read(1, $now - 30 * 86400, $now, null, '40.00')
        );
        $rows = $read();
        self::assertSame(['-20.00', null], [$rows['credited']['spend'], $rows['credited']['pooled_cost_per_goal']]);
        // (400 + one prior goal event at the account's 380 / 12) / 11.
        self::assertSame('39.24', $rows['plain']['pooled_cost_per_goal']);

        // Credits above the whole account's spend: no parent has a cost to lend.
        self::fixture("UPDATE 202_spend_ledger SET spend=-500 WHERE ad_ref='ad_credited'");
        $rows = $read();
        self::assertNull($rows['credited']['pooled_cost_per_goal']);
        self::assertSame('40.00', $rows['plain']['pooled_cost_per_goal']);
    }

    public function testAdGroupVerdictsReadEachAdGroupByThePriorOfTheOthers(): void
    {
        $now = time();
        $hour = intdiv($now - 2 * 86400, 3600) * 3600;
        $day = gmdate('Y-m-d', $hour);
        // Twelve ad groups near breakeven, and four that stand out from them.
        $groups = [];
        for ($i = 0; $i < 12; $i++) {
            $groups['typical_' . $i] = [400, 8 + $i];
        }
        $groups += ['loser' => [2000, 5], 'winner' => [2000, 200], 'small' => [20, 0], 'nothing_yet' => [130, 0]];
        foreach ($groups as $name => [$spend, $goal]) {
            self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='acct_1',
                campaign_ref='cmpn_1', ad_group_ref='adgrp_$name', ad_ref='ad_$name', hour_start=$hour,
                spend=$spend, impressions=900, platform_clicks=30, currency='USD', created_at=1, updated_at=1");
            self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='acct_1',
                ad_ref='ad_$name', day='$day', timezone='UTC', conversions=$goal, updated_at=$now");
        }

        $read = fn (): array => self::byAdGroup((new AdGroupThemes(new Connection(self::$db)))->read(1, $now - 30 * 86400, $now, null, '40.00'));
        $rows = $read();
        self::assertCount(16, $rows);
        self::assertSame(['losing', 'making_money', 'warning'], [$rows['loser']['verdict'], $rows['winner']['verdict'], $rows['nothing_yet']['verdict']], json_encode($rows));
        foreach ($rows as $name => $row) {
            self::assertContains($row['verdict'], ['losing', 'making_money', 'warning', 'not_sure_yet'], $name);
            self::assertSame($row['verdict'] === 'not_sure_yet', $row['spend_to_know'] !== null, $name);
            self::assertSame(in_array($row['verdict'], ['losing', 'making_money'], true), $row['sure_pct'] !== null, $name);
            if ($row['sure_pct'] !== null) {
                self::assertGreaterThanOrEqual(90, $row['sure_pct'], $name);
                self::assertLessThanOrEqual(99, $row['sure_pct'], $name);
            }
        }
        self::assertSame('not_sure_yet', $rows['small']['verdict']);
        $toKnow = (float) $rows['small']['spend_to_know'];
        self::assertGreaterThan(0.0, $toKnow);

        // The prior that judges an ad group leaves its own figures out, so
        // more spend with no goal event makes it losing exactly where
        // spend_to_know said: a dollar short it has only passed three times
        // breakeven (a warning), a dollar over it is losing.
        foreach ([[$toKnow - 1.0, 'warning'], [$toKnow + 1.0, 'losing']] as [$more, $verdict]) {
            self::fixture('UPDATE 202_spend_ledger SET spend=' . (20.0 + $more) . " WHERE user_id=1 AND ad_ref='ad_small'");
            self::assertSame($verdict, $read()['small']['verdict'], "spend_to_know $toKnow, $more more");
        }
    }

    /** Two accounts may reuse a campaign's and an ad group's refs: each is still judged by the other. */
    public function testAdGroupsOfTwoAccountsWithOneNameAreEachOthersPrior(): void
    {
        $now = time();
        $hour = intdiv($now - 2 * 86400, 3600) * 3600;
        $day = gmdate('Y-m-d', $hour);
        $verdicts = [];
        foreach (['adgrp_same', 'adgrp_other'] as $second) {
            self::fixture("DELETE FROM 202_spend_ledger WHERE user_id=1 AND platform='openai_ads'");
            self::fixture("DELETE FROM 202_ad_platform_conversions WHERE user_id=1 AND platform='openai_ads'");
            foreach (['acct_1' => ['adgrp_same', 20, 0], 'acct_2' => [$second, 4000, 110]] as $account => [$group, $spend, $goal]) {
                self::fixture("INSERT INTO 202_spend_ledger SET user_id=1, platform='openai_ads', account_ref='$account',
                    campaign_ref='cmpn_1', ad_group_ref='$group', ad_ref='ad_$account', hour_start=$hour,
                    spend=$spend, impressions=900, platform_clicks=30, currency='USD', created_at=1, updated_at=1");
                self::fixture("INSERT INTO 202_ad_platform_conversions SET user_id=1, platform='openai_ads', account_ref='$account',
                    ad_ref='ad_$account', day='$day', timezone='UTC', conversions=$goal, updated_at=$now");
            }
            $read = (new AdGroupThemes(new Connection(self::$db)))->read(1, $now - 30 * 86400, $now, null, '40.00');
            $rows = array_column($read['ad_groups'], null, 'account_ref');
            self::assertSame(['acct_2', 'acct_1'], array_keys($rows));
            $verdicts[] = array_map(static fn (array $r): array => [$r['verdict'], $r['sure_pct'], $r['spend_to_know']], $rows);
        }
        self::assertSame($verdicts[1], $verdicts[0]);
    }

    /**
     * @param array<string, mixed> $read
     * @return array<string, array<string, mixed>>
     */
    private static function byAdGroup(array $read): array
    {
        $out = [];
        foreach ($read['ad_groups'] as $row) {
            $out[substr($row['ad_group_ref'], 6)] = $row;
        }

        return $out;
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

        // Mature observations are explanatory. Their note must describe which sales can be goals.
        foreach ([false, true] as $firstOnly) {
            $store->setStrategy(1, $dest, ['enabled' => false, 'margin_pct' => 40, 'new_customers_only' => $firstOnly], time());
            $mature = (new StrategyRead(new Connection(self::$db), $store, $this->queue($store)))
                ->read(1, $dest, ['target'], null, null, 30, time() + 95 * 86400)['target'][0];
            self::assertSame(30, $mature['with_repeats']['events']);
            $notes = implode(' ', $mature['notes']);
            self::assertSame($firstOnly, str_contains($notes, 'first qualifying sale'));
            self::assertSame(!$firstOnly, str_contains($notes, 'including qualifying repeat orders'));
        }
    }

    public function testMarginPrecisionCannotChangeOutboundProfit(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'value' => 'profit', 'margin_pct' => 0.01]);
        $controller = new DestinationsController(self::$db, 1);
        foreach ([true, false] as $dryRun) {
            try {
                $controller->setStrategy($dest, ['optimize' => ['enabled' => true, 'value' => 'profit', 'margin_pct' => 0.015]], $dryRun);
                self::fail('A half basis point must not round up to a whole one');
            } catch (ValidationException) {
                self::assertSame(0.01, $store->get(1, $dest)['settings']['optimize']['margin_pct']);
            }
        }
        $this->sale(300, 'MARGIN-1', '10000.00', null);
        self::assertSame(1, $this->queue($store)->sendDue(20, 5, time() + 60)['sent']);
        self::assertSame(100, $this->bodies[0]['events'][0]['data']['amount']);
    }

    public function testStrategyWindowTargetsAndMarginValidationMatchTheApi(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, null);
        $controller = new DestinationsController(self::$db, 1);
        $read = $controller->strategy($dest, ['days' => '7', 'parts' => 'preview,target'])['data'];
        self::assertSame(30, $read['preview']['days']);
        self::assertTrue(array_is_list($read['target']));
        foreach ([true, false] as $dryRun) {
            try {
                $controller->setStrategy($dest, ['optimize' => ['enabled' => true, 'margin_pct' => 0.001]], $dryRun);
                self::fail('a margin too small to store must be refused');
            } catch (ValidationException) {
                self::assertArrayNotHasKey('optimize', $store->get(1, $dest)['settings']);
            }
        }
        $controller->setStrategy($dest, ['optimize' => ['enabled' => true, 'margin_pct' => 0.01]], false);
        self::assertSame(0.01, $store->get(1, $dest)['settings']['optimize']['margin_pct']);
    }

    public function testStaleStrategyEditsAreRefusedAtPreviewAndApply(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, null);
        $controller = new DestinationsController(self::$db, 1);
        $staged = ['optimize' => ['enabled' => false, 'hold_days' => 5], 'expected_optimize' => null];
        $dry = $controller->setStrategy($dest, $staged, true)['data'];
        self::assertSame(5, $dry['change']['optimize']['to']['hold_days']);
        $controller->setStrategy($dest, [
            'optimize' => ['enabled' => true, 'others' => 'withhold', 'min_value' => '42', 'margin_pct' => 35],
            'expected_optimize' => null,
        ], false);
        $current = $store->get(1, $dest)['settings']['optimize'];
        $edit = [
            'expected_optimize' => array_reverse($current, true),
            'optimize' => ['hold_days' => 5] + $current,
        ];
        $dry = $controller->setStrategy($dest, $edit, true)['data'];
        self::assertSame(5, $dry['change']['optimize']['to']['hold_days']);
        $controller->setStrategy($dest, $edit, false);
        $saved = $store->get(1, $dest)['settings']['optimize'];
        self::assertSame(['hold_days' => 5] + $current, ['hold_days' => $saved['hold_days']] + $saved);
        $removeAbsent = ['expected_optimize' => null, 'optimize' => null];
        $removeBeforeEdit = ['expected_optimize' => $current, 'optimize' => null];
        foreach ([$staged, $edit, $removeAbsent, $removeBeforeEdit, ['expected_optimize' => false, 'optimize' => null]] as $old) {
            foreach ([true, false] as $preview) {
                try {
                    $controller->setStrategy($dest, $old, $preview);
                    self::fail('The saved strategy changed after the original read');
                } catch (ValidationException $e) {
                    self::assertArrayHasKey('expected_optimize', $e->getFieldErrors());
                    self::assertSame($saved, $store->get(1, $dest)['settings']['optimize']);
                }
            }
        }
        $remove = ['expected_optimize' => $saved, 'optimize' => null];
        $dry = $controller->setStrategy($dest, $remove, true)['data'];
        self::assertSame(['from' => $saved, 'to' => null], $dry['change']['optimize']);
        $controller->setStrategy($dest, $remove, false);
        self::assertArrayNotHasKey('optimize', $store->get(1, $dest)['settings']);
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

    public function testTheStrategyComesOffWhenASettingNamesADeletedCampaignAndAPreviewRefusesWhatTheSaveRefuses(): void
    {
        $this->campaign(32, null);
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true], ['campaign_ids' => [31, 32], 'event_types' => [32 => 'lead_created']]);
        self::fixture('UPDATE 202_aff_campaigns SET aff_campaign_deleted = 1 WHERE aff_campaign_id = 32');

        // Rotating the key keeps the stored campaign list and the strategy's original start time.
        $before = $store->get(1, $dest)['settings'];
        $replacement = ['conversions_api_key' => 'oai-capi-Key_fedcba9876543210'];
        $store->update(1, $dest, ['credentials' => $replacement], time());
        $saved = $store->forSending(1, $dest);
        self::assertSame($replacement, $saved['credentials']);
        self::assertSame($before, $saved['settings']);

        $controller = new DestinationsController(self::$db, 1);
        foreach ([true, false] as $dryRun) {
            try {
                $controller->setStrategy($dest, ['optimize' => ['enabled' => true, 'hold_days' => 2]], $dryRun);
                self::fail('a strategy that stays on is checked with the other settings, in a preview as in the save');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('settings.campaign_ids', $e->getFieldErrors());
            }
        }
        $dry = $controller->setStrategy($dest, ['optimize' => ['enabled' => false]], true)['data'];
        self::assertFalse($dry['change']['optimize']['to']['enabled']);
        self::assertTrue($store->get(1, $dest)['settings']['optimize']['enabled']);

        $controller->setStrategy($dest, ['optimize' => ['enabled' => false]], false);
        $settings = $store->get(1, $dest)['settings'];
        self::assertSame([false, [31, 32], [32 => 'lead_created']], [$settings['optimize']['enabled'], $settings['campaign_ids'], $settings['event_types']]);
        $controller->setStrategy($dest, ['optimize' => null], false);
        self::assertArrayNotHasKey('optimize', $store->get(1, $dest)['settings']);
        self::assertSame([31, 32], $store->get(1, $dest)['settings']['campaign_ids']);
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
    /**
     * The batch the strategy reads judge sales with answers exactly as one
     * look at a time did (prepare() with no batch, its body and scope checks):
     * customers merged one step, two sales in one second, free and paid
     * orders, event types that differ by campaign, refunds inside and after
     * the wait, another currency, a click whose first visit is another
     * account's, another account's source, an oppref on one row of two, and
     * deleted and replaced sales.
     */
    public function testBatchLooksAnswerAsOneLookAtATimeDid(): void
    {
        self::fixture('DELETE FROM 202_google WHERE click_id BETWEEN 900 AND 999');
        self::fixture('DELETE FROM 202_ppc_accounts WHERE ppc_account_id = 71');
        self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id=71, user_id=2, ppc_network_id=1, ppc_account_name='Other', ppc_account_deleted=0");
        foreach ([32, 33] as $c) {
            $this->campaign($c, null);
        }
        foreach ([12 => 9, 13 => 10] as $id => $into) {
            self::fixture("INSERT INTO 202_customers SET customer_id=$id, user_id=1, primary_ref='c-$id', merged_into_customer_id=$into, first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        }
        foreach ([14, 15, 16] as $id) {
            self::fixture("INSERT INTO 202_customers SET customer_id=$id, user_id=1, primary_ref='c-$id', first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        }
        $t = time() - 20 * 86400;
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $at = static function (int $conv, int $time): void {
            self::fixture("UPDATE 202_conversion_logs SET conv_time=$time WHERE conv_id=$conv");
        };
        $ids = [];
        $add = function (int $click, string $payout, ?int $customer, int $time, int $campaign = 31) use (&$ids, $at): int {
            $id = $this->sale($click, 'B-' . $click, $payout, $customer, $campaign);
            $at($id, $time);
            $ids[] = $id;
            return $id;
        };
        $add(900, '40.00', 12, $t);            // a merged record's sale
        $add(901, '40.00', 9, $t + 10);        // its terminal customer returns through the merge
        $add(902, '40.00', 13, $t + 20);       // merged into 10, whose sales come later
        $add(903, '40.00', 10, $t + 30);
        $add(904, '40.00', 10, $t + 30);       // the same second: the later id is the returning one
        $add(905, '0.00', 14, $t + 40);        // a free order
        $add(906, '40.00', 14, $t + 50);       // the first paid order disregards it
        $add(907, '0.00', 14, $t + 60);        // another free order is a repeat
        $add(908, '40.00', 15, $t + 70, 32);   // a lead
        $add(909, '40.00', 15, $t + 80, 31);   // an order after a lead is new
        $add(910, '40.00', 15, $t + 90, 33);   // an order on another order campaign is not
        $inWait = $add(911, '40.00', null, $t + 100);
        $late = $add(912, '40.00', null, $t + 110);
        foreach ([[911, '-30.00', $inWait, $t + 100 + 86400], [912, '-30.00', $late, $t + 110 + 5 * 86400]] as [$click, $amount, , $time]) {
            $rev = (int) $repo->record(1, ['click_id' => $click, 'payout' => $amount, 'transaction_id' => 'B-' . $click, 'source' => 'api'], MatchMethod::CLICK_ID)['convId'];
            $at($rev, $time);
        }
        $eur = $add(913, '40.00', 16, $t + 120);
        self::fixture("UPDATE 202_conversion_logs SET currency='EUR' WHERE conv_id=$eur");
        $add(914, '5.00', null, $t + 130);     // below the minimum
        $foreign = $add(915, '40.00', null, $t + 140);
        self::fixture('UPDATE 202_clicks SET user_id=2 WHERE click_id=915');
        $add(916, '40.00', null, $t + 150);
        self::fixture('UPDATE 202_clicks SET ppc_account_id=71 WHERE click_id=916');
        $add(917, '40.00', null, $t + 160);
        foreach (['A-LOW' => '', 'Z-HIGH' => 'opp-917'] as $gclid => $oppref) {
            self::fixture("INSERT INTO 202_google SET click_id=917, gclid='$gclid', gbraid='', wbraid='', ttclid='', msclkid='', fbclid='', oppref='$oppref', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_term_id=0, utm_content_id=0");
        }
        $deleted = $add(918, '40.00', null, $t + 170);
        self::fixture("UPDATE 202_conversion_logs SET deleted=1 WHERE conv_id=$deleted");
        $sent = $add(919, '40.00', null, $t + 180);
        // A second sale of the click under the transaction id the first was sent as.
        $again = (int) $repo->record(1, ['click_id' => 919, 'payout' => '40.00', 'transaction_id' => 'B-919-2', 'source' => 'api'], MatchMethod::CLICK_ID)['convId'];
        self::fixture("UPDATE 202_conversion_logs SET transaction_id='B-919' WHERE conv_id=$again");
        $at($again, $t + 190);
        $ids[] = $again;
        $second = function (int $click, string $tx, int $time) use (&$ids, $at, $repo): int {
            $id = (int) $repo->record(1, ['click_id' => $click, 'payout' => '40.00', 'transaction_id' => $tx . '-x', 'source' => 'api'], MatchMethod::CLICK_ID)['convId'];
            self::fixture("UPDATE 202_conversion_logs SET transaction_id='$tx' WHERE conv_id=$id");
            $at($id, $time);
            $ids[] = $id;
            return $id;
        };
        // A replacement of a sale that was sent.
        $replacedSent = $add(920, '40.00', null, $t + 200);
        $replacing = $second(920, 'B-920-2', $t + 210);
        self::fixture("UPDATE 202_conversion_logs SET superseded_by=$replacing, superseded_reason='replace' WHERE conv_id=$replacedSent");
        // A replacement goes by the first sale it replaced, which another sent sale of the click shares.
        $replacedUnsent = $add(921, '40.00', null, $t + 220);
        $sharing = $second(921, 'B-921', $t + 230);
        $laterReplaced = $second(921, 'B-921-later', $t + 235);
        $inherits = $second(921, 'B-921-new', $t + 240);
        self::fixture("UPDATE 202_conversion_logs SET superseded_by=$inherits, superseded_reason='replace' WHERE conv_id IN ($replacedUnsent, $laterReplaced)");
        // A click whose first visit is another account's names nothing, as the send reads it;
        // another account's later visit does not hide ours.
        $add(922, '40.00', null, $t + 250);
        $this->click(922, 31, 2, self::CLICK_TIME - 1);
        $add(923, '40.00', null, $t + 260);
        $this->click(923, 31, 2, self::CLICK_TIME + 1);
        $ids[] = 999999;                        // no such conversion
        self::assertNotSame(0, $foreign);
        $strategy = ['enabled' => true, 'hold_days' => 3, 'max_refund_pct' => 50, 'new_customers_only' => true, 'min_value' => '10.00', 'min_profit' => null,
            'others' => 'custom', 'value' => 'revenue', 'margin_pct' => 40];
        $store = $this->store();
        $queue = $this->queue($store);
        $prepare = new \ReflectionMethod(DestinationQueue::class, 'prepare');
        $kinds = [];
        foreach (['all' => [], 'source' => ['ppc_account_id' => 70], 'oppref' => []] as $scope => $extra) {
            $dest = $this->destination($store, null, ['scope' => $scope, 'campaign_ids' => [31, 32, 33], 'event_types' => [32 => 'lead_created']] + $extra);
            $destination = $queue->forStrategy(1, $dest);
            self::assertIsArray($destination);
            $hour = time();
            foreach ([$sent, $replacedSent, $sharing] as $sentId) {
                self::fixture("INSERT INTO 202_destination_deliveries SET user_id=1, destination_id=$dest, conv_id=$sentId,
                    kind='conversion', status='sent', summary=JSON_OBJECT('event', 'order_created'), next_attempt_at=$hour, sent_at=$hour, created_at=$hour");
            }
            $batch = $queue->strategyLooks($destination, $ids, $strategy);
            foreach ($ids as $id) {
                // The look as it was: one sale through the send's preparation.
                $one = ['others' => 'custom'] + $strategy;
                $one['others'] = 'custom';
                try {
                    $facts = $prepare->invoke($queue, $destination, $id, null, $one);
                    if ($facts instanceof \Prosper202\Destinations\ConversionFacts) {
                        try {
                            OpenAiAdsDestination::body($destination['settings'], $facts);
                            $held = OpenAiAdsDestination::outOfScope($destination['settings'], $facts);
                            $old = $held !== null ? ['kind' => 'not_sent', 'reason' => $held] : ['kind' => 'decided', 'decision' => $facts->strategy];
                        } catch (DestinationInputException $e) {
                            $old = ['kind' => 'not_sent', 'reason' => $e->getMessage()];
                        }
                    } else {
                        [$status, $result] = $facts;
                        $old = match (true) {
                            $status === 'cancelled' => ['kind' => 'skip'],
                            str_starts_with($result->reason, DestinationQueue::STRATEGY_HELD) => ['kind' => 'refunded'],
                            default => ['kind' => 'not_sent', 'reason' => $result->reason],
                        };
                    }
                } catch (\JsonException | DestinationInputException $e) {
                    $old = ['kind' => 'not_sent', 'reason' => 'not sent: ' . $e->getMessage()];
                }
                self::assertEquals($old, $batch[$id], "scope $scope, conversion $id");
                self::assertEquals($old, $queue->strategyLook($destination, $id, $strategy), "scope $scope, conversion $id alone");
                $kinds[$scope][] = $batch[$id]['kind'] . ($batch[$id]['kind'] === 'decided' ? ':' . implode(',', $batch[$id]['decision']->reasons) : '');
            }
        }
        // The fixtures reach the rules they are for.
        self::assertSame(['decided:', 'decided:returning_customer', 'decided:', 'decided:returning_customer', 'decided:returning_customer',
            'decided:below_min_value', 'decided:', 'decided:returning_customer,below_min_value', 'decided:', 'decided:', 'decided:returning_customer',
            'decided:refunded', 'decided:', 'decided:other_currency', 'decided:below_min_value', 'not_sent', 'decided:', 'decided:', 'skip', 'decided:', 'not_sent',
            'skip', 'not_sent', 'skip', 'decided:', 'skip', 'not_sent', 'not_sent', 'decided:', 'skip'], $kinds['all']);
        self::assertStringContainsString('under event id B-919', $queue->strategyLook($destination, $again, $strategy)['reason'] ?? '', 'a sale the destination already has under its event id is not sent again');
        self::assertStringContainsString('replaces conversion ' . $replacedSent, $queue->strategyLook($destination, $replacing, $strategy)['reason'] ?? '');
        self::assertStringContainsString('conversion ' . $sharing . ' of the same click', $queue->strategyLook($destination, $inherits, $strategy)['reason'] ?? '');
        self::assertSame('not_sent', explode(':', $kinds['source'][16])[0], 'another account\'s source is outside a source scope');
        self::assertSame(['not_sent', 'decided'], [explode(':', $kinds['oppref'][0])[0], explode(':', $kinds['oppref'][17])[0]], 'only the click with an oppref is in an oppref scope');
    }

    public static function priorSaleScope(): iterable
    {
        yield 'other source' => [['scope' => 'source', 'ppc_account_id' => 70], false, false];
        yield 'same source' => [['scope' => 'source', 'ppc_account_id' => 70], true, true];
        yield 'missing click token' => [['scope' => 'oppref'], false, false];
        yield 'both carry a click token' => [['scope' => 'oppref'], true, true];
        yield 'scope all' => [['scope' => 'all'], false, true];
    }

    /** @dataProvider priorSaleScope */
    public function testFirstOrderUsesTheDestinationsTrafficScope(array $settings, bool $matching, bool $repeat): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'new_customers_only' => true,
            'others' => 'withhold'], $settings);
        self::fixture('DELETE FROM 202_google WHERE click_id IN (810,811)');
        self::fixture('UPDATE 202_customers SET merged_into_customer_id=9 WHERE customer_id=10');
        $this->sale(810, 'prior', '10.00', 10);
        $current = $this->sale(811, 'first', '50.00', 9);
        if (!$matching) {
            self::fixture('UPDATE 202_clicks SET ppc_account_id=71 WHERE click_id=810');
        }
        foreach ($matching ? [810, 811] : [811] as $click) {
            self::fixture("INSERT INTO 202_google SET click_id=$click, gclid='', oppref='opp_$click'");
        }
        $queue = $this->queue($store);
        $destination = $queue->forStrategy(1, $dest);
        $decision = $queue->strategyLook($destination, $current, $destination['settings']['optimize'])['decision'];
        self::assertSame($repeat, in_array('returning_customer', $decision->reasons, true));
        $queue->sendDue(10, 5, time() + 60);
        $sent = array_map(static fn (array $body): string => $body['events'][0]['id'], $this->bodies);
        self::assertSame($repeat ? ['prior'] : ['first'], $sent);
    }

    public static function earlierSaleInScope(): iterable
    {
        yield 'source' => [['scope' => 'source', 'ppc_account_id' => 70]];
        yield 'oppref' => [['scope' => 'oppref']];
    }

    /** @dataProvider earlierSaleInScope */
    public function testASaleInScopeCountsAfterAnEarlierOneOutsideIt(array $settings): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'new_customers_only' => true,
            'others' => 'withhold'], $settings);
        $this->sale(812, 'outside', '10.00', 9);
        $this->sale(813, 'inside', '10.00', 9);
        $current = $this->sale(814, 'current', '50.00', 9);
        self::fixture('DELETE FROM 202_google WHERE click_id IN (812,813,814)');
        self::fixture('UPDATE 202_clicks SET ppc_account_id=71 WHERE click_id=812');
        foreach ([813, 814] as $click) {
            self::fixture("INSERT INTO 202_google SET click_id=$click, gclid='', oppref='opp_$click'");
        }
        $queue = $this->queue($store);
        $destination = $queue->forStrategy(1, $dest);
        $optimize = $destination['settings']['optimize'];
        $looks = $queue->strategyLooks($destination, [$current], $optimize);
        self::assertContains('returning_customer', $looks[$current]['decision']->reasons, 'the first sale is outside the scope, the second is not');
        $queue->sendDue(10, 5, time() + 60);
        $sent = array_map(static fn (array $body): string => $body['events'][0]['id'], $this->bodies);
        self::assertSame(['inside'], $sent, 'a send reads the same: the sale in scope goes, the later one is a repeat');
    }

    public function testReturningCustomerUsesTheSameFirstVisitAsDelivery(): void
    {
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'new_customers_only' => true,
            'others' => 'withhold'], ['scope' => 'source', 'ppc_account_id' => 70]);
        $this->sale(810, 'prior', '10.00', 9);
        $current = $this->sale(811, 'first', '50.00', 9);
        $queue = $this->queue($store);
        $destination = $queue->forStrategy(1, $dest);
        $repeat = static function () use ($queue, $destination, $current): bool {
            $decision = $queue->strategyLook($destination, $current, $destination['settings']['optimize'])['decision'];
            return in_array('returning_customer', $decision->reasons, true);
        };
        self::assertTrue($repeat());
        // A legacy repeat visit can name a different source.
        $this->click(810, 31, 1, self::CLICK_TIME - 60);
        self::fixture('UPDATE 202_clicks SET ppc_account_id=71 WHERE click_id=810 AND click_time=' . (self::CLICK_TIME - 60));
        self::assertFalse($repeat());
        self::fixture('UPDATE 202_clicks SET ppc_account_id=70 WHERE click_id=810');
        self::assertTrue($repeat());
        // As in clickTokens, a later row cannot replace a missing first visit for this owner.
        self::fixture('UPDATE 202_clicks SET user_id=2 WHERE click_id=810 AND click_time=' . (self::CLICK_TIME - 60));
        self::assertNull(TrafficSourcePixels::clickTokens(new Connection(self::$db), 1, 810));
        self::assertFalse($repeat());
    }

    public function testReturningCustomerAfterManyUnrelatedCampaigns(): void
    {
        $store = $this->store();
        $queue = $this->queue($store);
        $strategy = [
            'enabled' => true, 'hold_days' => 0, 'max_refund_pct' => 50, 'new_customers_only' => true,
            'min_value' => null, 'min_profit' => null, 'others' => 'custom', 'value' => 'revenue', 'margin_pct' => 40,
        ];
        $dest = $queue->forStrategy(1, $this->destination($store, null, ['campaign_ids' => [31]]));
        $history = [];
        for ($i = 100; $i <= 1100; ++$i) {
            $history[] = "(1,9,$i,100,5,1,0,'unrelated-$i')";
        }
        $history[] = "(1,9,31,101,5,1,0,'prior-in-scope')";
        self::fixture('INSERT INTO 202_conversion_logs
            (user_id,customer_id,campaign_id,conv_time,click_payout,payable,deleted,dedupe_key) VALUES '
            . implode(',', $history));
        $id = $this->sale(1101, 'current', '40.00', 9);
        foreach ([true, false] as $returning) {
            if (!$returning) {
                self::fixture("UPDATE 202_conversion_logs SET deleted=1 WHERE dedupe_key='prior-in-scope'");
            }
            $decision = $queue->strategyLook($dest, $id, $strategy)['decision'];
            self::assertSame($returning, in_array('returning_customer', $decision->reasons, true));
        }
    }

    public function testReturningCustomerAfterManyMergedRecords(): void
    {
        $store = $this->store();
        $queue = $this->queue($store);
        $strategy = [
            'enabled' => true, 'hold_days' => 0, 'max_refund_pct' => 50, 'new_customers_only' => true,
            'min_value' => null, 'min_profit' => null, 'others' => 'custom', 'value' => 'revenue', 'margin_pct' => 40,
        ];
        $dest = $queue->forStrategy(1, $this->destination($store, null));
        $members = [];
        for ($i = 100; $i <= 600; ++$i) {
            $members[] = "($i,1,'merged-$i',1,1,1,1,9)";
        }
        self::fixture('INSERT INTO 202_customers
            (customer_id,user_id,primary_ref,first_seen_time,last_activity_time,created_at,updated_at,merged_into_customer_id)
            VALUES ' . implode(',', $members));
        $this->sale(100, 'before-merge', '1.00', 600);
        $id = $this->sale(101, 'current', '40.00', 9);
        self::assertContains('returning_customer', $queue->strategyLook($dest, $id, $strategy)['decision']->reasons);
    }

    public static function targetIncrements(): iterable
    {
        yield 'below one cent' => ['USD', 4, null];
        yield 'one cent profit' => ['USD', 5, null];
        yield 'large exact cents' => ['USD', 100, '700.07', '1000.10'];
        yield 'just below the next cent' => ['USD', 100, '700.06', '1000.09999'];
        yield 'exact cents' => ['USD', 50, '0.07'];
        yield 'fractional cents' => ['USD', 49, '0.06'];
        yield 'whole units' => ['JPY', 50, null];
    }

    /** @dataProvider targetIncrements */
    public function testTargetNeverRoundsUpPastRetainedProfit(string $currency, int $margin, ?string $expected, string $sale = '0.20'): void
    {
        self::fixture("UPDATE 202_users_pref SET user_account_currency='$currency' WHERE user_id=1");
        $store = $this->store();
        $dest = $this->destination($store, ['enabled' => true, 'hold_days' => 0, 'value' => 'profit', 'margin_pct' => $margin]);
        for ($i = 0; $i < 30; ++$i) {
            $conv = $this->sale(300 + $i, 'CAP-' . $i, $sale, null);
            self::fixture("UPDATE 202_conversion_logs SET currency='$currency' WHERE conv_id=$conv");
        }
        $read = new StrategyRead(new Connection(self::$db), $store, $this->queue($store));
        $target = $read->read(1, $dest, ['target'], null, null, 30, time() + 60)['target'][0];
        self::assertSame(30, $target['events']);
        self::assertSame($expected, $target['suggested']);
        if ($expected === null) {
            self::assertStringContainsString('smallest', (string) $target['reason']);
        }
    }
}
