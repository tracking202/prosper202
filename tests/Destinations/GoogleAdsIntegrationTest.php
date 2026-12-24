<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Conversion\BotHold;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\SupersededReason;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\RevenueUploadImporter;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\DestinationKeyMissing;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\GoogleAdsDestination;
use Prosper202\Destinations\GoogleAdsOAuth;
use Prosper202\Destinations\GoogleAdsOAuthCallback;
use Tests\Apps\Android\AndroidDatabase;

/**
 * A Google Ads destination against a real server: created unconnected, its
 * conversions wait (uncounted) until the OAuth grant is stored, then go out
 * with the click's gclid in the account's zone; a click under 6 hours old
 * waits for Google; a conversion Google cannot match is withheld. The
 * transport is stubbed (no network).
 *
 * @group integration
 */
final class GoogleAdsIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    private const CREDENTIALS = ['developer_token' => 'devTOKEN_abc123XYZ', 'oauth_client_id' => '1234-abcd.apps.googleusercontent.com', 'oauth_client_secret' => 'GOCSPX-clientSecret99'];
    private const REFRESH = '1//0refreshTokenValue-xyz';

    /** @var list<array{url: string, body: string}> */
    private array $requests = [];
    /** @var list<array{status: int, body: string}> the upload endpoint's answers, in order (then 200) */
    private array $answers = [];
    private ?\Closure $beforeOAuth = null;
    private ?\Closure $duringUpload = null;

    protected function setUp(): void
    {
        $this->databaseSetUp();
        foreach (['202_destinations', '202_destination_deliveries', '202_customers', '202_clicks_advance', '202_ips', '202_google', '202_consent_records', '202_click_consent_refusals'] as $t) {
            self::$db->query('TRUNCATE TABLE ' . $t);
        }
        self::fixture('DELETE FROM 202_users WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users SET user_id=1, user_name='store-owner', user_email='owner@example.com', user_active=1, user_deleted=0, user_timezone='America/New_York'");
        self::fixture("INSERT INTO 202_users SET user_id=2, user_name='saas-owner', user_email='saas@example.com', user_active=1, user_deleted=0");
        self::fixture('DELETE FROM 202_users_pref WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, user_pref_privacy='disabled', user_account_currency='USD'");
        self::fixture("INSERT INTO 202_users_pref SET user_id=2, user_pref_privacy='disabled', user_account_currency='USD'");
        $this->campaign(31, null);
        $this->campaign(40, null, user: 2);
        $this->requests = [];
        $this->answers = [];
        $this->beforeOAuth = null;
    }

    private function store(): DestinationStore
    {
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
        $transport = function (array $options): array {
            $url = (string) $options[CURLOPT_URL];
            $this->requests[] = ['url' => $url, 'body' => (string) $options[CURLOPT_POSTFIELDS]];

            $oauth = str_contains($url, 'oauth2');
            if ($oauth && $this->beforeOAuth !== null) {
                $before = $this->beforeOAuth;
                $this->beforeOAuth = null;
                $before();
            }
            if (!$oauth && $this->duringUpload !== null) {
                $during = $this->duringUpload;
                $this->duringUpload = null;
                $during();
            }
            $answer = $oauth ? null : array_shift($this->answers);
            if (!$oauth && $answer === null && str_contains($url, ':uploadClickConversions')) {
                $sent = json_decode((string) $options[CURLOPT_POSTFIELDS], true)['conversions'][0];
                $receipt = array_intersect_key($sent, array_flip(['conversionAction', 'conversionDateTime', 'gclid', 'gbraid', 'wbraid', 'userIdentifiers']));
                $answer = ['body' => json_encode(['results' => [$receipt]], JSON_THROW_ON_ERROR)];
            }
            if (!$oauth && $answer === null && str_contains($url, ':uploadConversionAdjustments')) {
                $sent = json_decode((string) $options[CURLOPT_POSTFIELDS], true)['conversionAdjustments'][0];
                $receipt = array_intersect_key($sent, array_flip(['orderId', 'conversionAction', 'adjustmentType', 'adjustmentDateTime']));
                $answer = ['body' => json_encode(['results' => [$receipt]], JSON_THROW_ON_ERROR)];
            }

            return ['status' => $answer['status'] ?? 200, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null,
                'body' => $answer['body'] ?? ($oauth ? '{"access_token":"ya29.a","expires_in":3599}' : '{"results":[{}]}')];
        };

        return new DestinationStore(new Connection(self::$db), [GoogleAdsDestination::TYPE => new GoogleAdsDestination(new WebhookSender($guard, $transport))]);
    }

    private function worker(bool $mayBeEuropean = false): DestinationQueue
    {
        return new DestinationQueue(new Connection(self::$db), $this->store(), static fn (string $ip): bool => $mayBeEuropean);
    }

    /** @param array<string, mixed> $settings */
    private function destination(array $settings = [], int $user = 1): int
    {
        return (int) $this->store()->create($user, GoogleAdsDestination::TYPE, 'Search', $settings + ['customer_id' => '123-456-7890', 'conversion_action' => '987654'], self::CREDENTIALS, time())['destination_id'];
    }

    private function adsClick(int $id, int $time, string $gclid = 'Cj0KCQ-test'): void
    {
        $this->click($id, time: $time);
        if ($gclid !== '') {
            self::fixture("INSERT INTO 202_google SET click_id=$id, gclid='$gclid', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_term_id=0, utm_content_id=0");
        }
    }

    private function record(int $click, string $tx, string $source = 'api'): int
    {
        return (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => $click, 'payout' => '19.90', 'transaction_id' => $tx, 'source' => $source,
        ], MatchMethod::CLICK_ID)['convId'];
    }

    /** @return list<array<string, mixed>> */
    private static function deliveries(int $destinationId): array
    {
        return self::$db->query("SELECT conv_id, status, attempts, next_attempt_at, last_error FROM 202_destination_deliveries
            WHERE destination_id = $destinationId AND kind = 'conversion' ORDER BY delivery_id")->fetch_all(MYSQLI_ASSOC);
    }

    /** @return list<array<string, mixed>> the uploads' conversions */
    private function uploads(): array
    {
        $out = [];
        foreach ($this->requests as $r) {
            if (str_contains($r['url'], 'uploadClickConversions')) {
                $out[] = json_decode($r['body'], true)['conversions'][0];
            }
        }

        return $out;
    }

    public function testCustomerErasureDuringGoogleAuthorizationRebuildsTheUpload(): void
    {
        $id = $this->destination(['send_user_data' => true]);
        $this->store()->authorise(1, $id, self::REFRESH, time());
        $this->adsClick(71302, time() - 7 * 3600);
        $conv = $this->record(71302, 'CONTACT-PREFLIGHT');
        self::fixture("INSERT INTO 202_customers SET customer_id=9, user_id=1, primary_ref='contact',
            email='buyer@example.com', phone='+15551234567', first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        self::fixture("UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=$conv");
        $this->beforeOAuth = static function (): void {
            self::fixture('UPDATE 202_customers SET email=NULL, phone=NULL WHERE customer_id=9 AND user_id=1');
        };
        $now = time() + 5;
        $this->worker()->sendDue(10, 5, $now);
        self::assertNull($this->beforeOAuth);
        self::assertSame([], $this->uploads());
        self::assertSame('pending', self::deliveries($id)[0]['status']);
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 60)['sent']);
        $sent = $this->uploads();
        self::assertCount(1, $sent);
        self::assertArrayNotHasKey('userIdentifiers', $sent[0]);
        self::assertSame('Cj0KCQ-test', $sent[0]['gclid']);
    }

    public static function googleRefundAmounts(): iterable
    {
        yield 'smallest positive balance' => ['19.900', '-19.899', 0.001];
        yield 'three decimal refund' => ['19.900', '-1.005', 18.895];
        yield 'three decimal purchase' => ['19.901', '-1.005', 18.896];
        yield 'rounds to terminal zero' => ['19.900', '-19.8999', null];
    }

    /** @dataProvider googleRefundAmounts */
    public function testGoogleUsesCurrencyPrecisionBeforeCheckingZero(string $sale, string $refund, ?float $expected): void
    {
        self::fixture("UPDATE 202_users_pref SET user_account_currency='KWD' WHERE user_id=1");
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        $this->adsClick(71303, time() - 7 * 3600);
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $order = ['click_id' => 71303, 'transaction_id' => 'PRECISION', 'source' => 'shopify', 'currency' => 'KWD'];
        $repo->record(1, $order + ['payout' => $sale], MatchMethod::CLICK_ID);
        $now = time() + 5;
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['sent']);
        self::assertSame((float) $sale, $this->uploads()[0]['conversionValue']);
        $repo->record(1, $order + [
            'reversal' => true, 'reverses_partially' => true, 'reversal_ref' => 'part', 'payout' => $refund,
        ], MatchMethod::CLICK_ID);
        $outcome = $this->worker()->sendDue(10, 5, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        $sent = $this->adjustments();
        if ($expected === null) {
            self::assertSame([], $sent);
            self::assertSame(1, $outcome['withheld']);
            return;
        }
        self::assertSame(1, $outcome['sent']);
        self::assertCount(1, $sent);
        self::assertSame(['adjustedValue' => $expected, 'currencyCode' => 'KWD'], $sent[0]['restatementValue']);
    }

    public function testPrivacyChangeDuringGoogleAuthorizationPreventsClickUpload(): void
    {
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        self::fixture("UPDATE 202_users_pref SET user_pref_privacy='eu' WHERE user_id=1");
        self::fixture("INSERT INTO 202_ips SET ip_id=71301, ip_address='198.51.100.7'");
        self::fixture('INSERT INTO 202_clicks_advance SET click_id=71301, ip_id=71301');
        $this->adsClick(71301, time() - 7 * 3600);
        $this->record(71301, 'REGION-PREFLIGHT');
        $this->beforeOAuth = static function (): void {
            self::fixture("UPDATE 202_ips SET ip_address='198.51.100.8' WHERE ip_id=71301");
        };
        $queue = new DestinationQueue(new Connection(self::$db), $this->store(),
            static fn (string $ip): bool => $ip === '198.51.100.8');
        self::assertSame(1, $queue->sendDue(10, 5, time() + 2)['withheld']);
        self::assertNull($this->beforeOAuth);
        self::assertSame([], $this->uploads());
        self::assertStringContainsString('privacy setting', self::deliveries($id)[0]['last_error']);
    }

    public function testAnUnconnectedDestinationsConversionsWaitThenGoOutOnceItIsConnected(): void
    {
        $id = $this->destination();
        self::assertSame('needs_authorisation', $this->store()->get(1, $id)['status']);
        $this->adsClick(100, time() - 7 * 3600);
        $this->adsClick(101, time() - 7 * 3600);
        $conv = $this->record(100, 'ORD-1');
        $this->record(101, 'ORD-2');
        $now = time() + 1;

        $out = $this->worker()->sendDue(10, 5, $now);
        self::assertSame(1, $out['retrying'], 'the first row learns the destination waits; the second is not read');
        self::assertSame([], $this->requests, 'nothing is sent without the grant');
        foreach (self::deliveries($id) as $row) {
            self::assertSame(['pending', '0', (string) ($now + GoogleAdsDestination::AUTH_WAIT)], [$row['status'], $row['attempts'], $row['next_attempt_at']], 'waiting is not a try, and every row waits');
        }
        self::assertStringContainsString('not connected', (string) self::deliveries($id)[0]['last_error']);
        self::assertStringContainsString('not connected', (string) ($this->store()->get(1, $id)['waiting']['reason'] ?? ''));
        self::assertSame(0, array_sum($this->worker()->sendDue(10, 5, $now + 60)), 'not read again before it is connected');

        self::assertTrue($this->store()->authorise(1, $id, self::REFRESH, $now + 120));
        self::assertSame('ready', $this->store()->get(1, $id)['status']);
        self::assertStringNotContainsString(self::REFRESH, (string) json_encode($this->store()->list(1)));
        self::assertFalse($this->store()->authorise(2, $id, self::REFRESH, $now), 'another account cannot connect it');

        $out = $this->worker()->sendDue(10, 5, $now + 120);
        self::assertSame(2, $out['sent'], 'connecting made them due at once');
        $first = $this->uploads()[0];
        self::assertSame('Cj0KCQ-test', $first['gclid']);
        self::assertSame('ORD-1', $first['orderId']);
        self::assertSame('customers/1234567890/conversionActions/987654', $first['conversionAction']);
        $convTime = (int) self::$db->query("SELECT conv_time FROM 202_conversion_logs WHERE conv_id = $conv")->fetch_row()[0];
        self::assertSame((new \DateTimeImmutable('@' . $convTime))->setTimezone(new \DateTimeZone('America/New_York'))->format('Y-m-d H:i:sP'), $first['conversionDateTime']);
        self::assertSame(['sent', '1'], [self::deliveries($id)[0]['status'], self::deliveries($id)[0]['attempts']]);
        $tokenRequests = array_filter($this->requests, static fn (array $r): bool => str_contains($r['url'], 'oauth2'));
        self::assertCount(1, $tokenRequests, 'one access token for the run');
    }

    public function testADestinationMadeWithoutItsAccountWaitsUntilOneIsPickedAndLosesNothing(): void
    {
        require_once dirname(__DIR__, 2) . '/tracking202/setup/_includes/google_ads_picker.php';
        // Made as Setup › Destinations makes it: a name and the three credentials.
        $id = (int) $this->store()->create(1, GoogleAdsDestination::TYPE, 'Search', [], self::CREDENTIALS, time())['destination_id'];
        self::assertSame('needs_authorisation', $this->store()->get(1, $id)['status']);
        $now = time() + 1;
        self::assertTrue($this->store()->authorise(1, $id, self::REFRESH, $now));
        self::assertSame('needs_account', $this->store()->get(1, $id)['status'], 'connected, with nothing picked yet');

        $this->adsClick(100, time() - 7 * 3600);
        $this->record(100, 'ORD-1');
        // The queue row is created after authorization and can become due later.
        $now = max($now, (int) self::deliveries($id)[0]['next_attempt_at']);
        $out = $this->worker()->sendDue(10, 5, $now);
        self::assertSame(1, $out['retrying']);
        self::assertSame([], $this->requests, 'nothing is asked of Google without an account');
        $row = self::deliveries($id)[0];
        self::assertSame(['pending', '0'], [$row['status'], $row['attempts']], 'waiting is not a try');
        self::assertStringContainsString('pick the Google Ads account and conversion action', (string) $this->store()->get(1, $id)['waiting']['reason']);

        // Another account cannot pick for it, and a value that is no account is refused.
        self::assertNull(p202_gads_pick($this->store(), 2, $id, ['gads_account' => '1234567890'], $now));
        foreach (['', '12abc', '1234567890:', '1234567890:12', ['1234567890']] as $bad) {
            try {
                p202_gads_pick($this->store(), 1, $id, ['gads_account' => $bad, 'gads_conversion_action' => '987654'], $now);
                self::fail('picked ' . json_encode($bad));
            } catch (DestinationInputException $e) {
                self::assertSame('settings.customer_id', $e->field);
            }
        }
        try {
            p202_gads_pick($this->store(), 1, $id, ['gads_account' => '1234567890', 'gads_conversion_action' => 'Purchase'], $now);
            self::fail('picked a conversion action that is no ID');
        } catch (DestinationInputException $e) {
            self::assertSame('settings.conversion_action', $e->field);
        }
        self::assertSame('needs_account', $this->store()->get(1, $id)['status']);

        // The account alone, reached through a manager: still nothing to send to.
        self::assertFalse(p202_gads_pick($this->store(), 1, $id, ['gads_account' => '1234567890:1112223333'], $now));
        self::assertSame('needs_account', $this->store()->get(1, $id)['status']);
        // Then its action: ready, and what waited is due at once.
        self::assertTrue(p202_gads_pick($this->store(), 1, $id, ['gads_account' => '1234567890:1112223333', 'gads_conversion_action' => '987654'], $now + 60));
        $saved = $this->store()->get(1, $id);
        self::assertSame('ready', $saved['status']);
        self::assertSame(
            ['google_api' => 'google_ads', 'customer_id' => '1234567890', 'login_customer_id' => '1112223333', 'conversion_action' => '987654', 'campaign_ids' => [], 'send_user_data' => false, 'consent' => []],
            (array) $saved['settings']
        );
        $out = $this->worker()->sendDue(10, 5, $now + 60);
        self::assertSame(1, $out['sent']);
        self::assertSame('customers/1234567890/conversionActions/987654', $this->uploads()[0]['conversionAction']);

        // Another account picked: its conversion actions are not the old account's, so they go;
        // one reached directly drops the manager.
        $this->store()->update(1, $id, ['settings' => ['campaign_conversion_actions' => [31 => '555']] + (array) $saved['settings']], $now + 61);
        self::assertFalse(p202_gads_pick($this->store(), 1, $id, ['gads_account' => '5556667777'], $now + 62));
        $moved = $this->store()->get(1, $id);
        self::assertSame(['google_api' => 'google_ads', 'customer_id' => '5556667777', 'campaign_ids' => [], 'send_user_data' => false, 'consent' => []], (array) $moved['settings']);
        self::assertSame('needs_account', $moved['status']);
        // The same account picked again keeps what it has.
        p202_gads_pick($this->store(), 1, $id, ['gads_account' => '5556667777', 'gads_conversion_action' => 'customers/1112223333/conversionActions/55'], $now + 63);
        self::assertTrue(p202_gads_pick($this->store(), 1, $id, ['gads_account' => '5556667777'], $now + 64));
        self::assertSame('customers/1112223333/conversionActions/55', ((array) $this->store()->get(1, $id)['settings'])['conversion_action']);
    }

    public function testAClickUnderSixHoursOldWaitsForGoogleUncounted(): void
    {
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        $clickTime = time() - 3600;
        $this->adsClick(100, $clickTime);
        $this->record(100, 'ORD-3');

        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['retrying']);
        $row = self::deliveries($id)[0];
        self::assertSame(['pending', '0', (string) ($clickTime + GoogleAdsDestination::CLICK_HOLD)], [$row['status'], $row['attempts'], $row['next_attempt_at']]);
        self::assertSame([], $this->requests);
        self::assertNull($this->store()->get(1, $id)['waiting'], 'a click too recent waits for Google, not for the operator');

        // The positive control: once Google takes it, it is sent.
        self::assertSame(1, $this->worker()->sendDue(10, 5, $clickTime + GoogleAdsDestination::CLICK_HOLD)['sent']);
        self::assertCount(1, $this->uploads());
    }

    public function testAPossiblyEuropeanVisitorsUploadStatesTheirRecordedYesAndNotTheOperators(): void
    {
        $id = $this->destination(['consent' => ['ad_user_data' => 'granted', 'ad_personalization' => 'granted']]);
        $this->store()->authorise(1, $id, self::REFRESH, time());
        foreach ([100, 101] as $click) {
            $this->adsClick($click, time() - 7 * 3600);
            $this->record($click, 'ORD-' . $click);
        }
        self::fixture("INSERT INTO 202_consent_records SET user_id=1, click_id=101, landing_page_id=1, choice='granted', source='tcf', created_at=1");
        $out = $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 1);
        self::assertSame([1, 1], [$out['withheld'], $out['sent']]);
        self::assertSame(DestinationQueue::NO_RECORDED_YES, self::deliveries($id)[0]['last_error']);
        self::assertSame(['ORD-101'], array_column($this->uploads(), 'orderId'));
        self::assertSame(['adUserData' => 'GRANTED'], $this->uploads()[0]['consent']);

        $this->adsClick(102, time() - 7 * 3600);
        $this->record(102, 'ORD-102');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['sent'], 'outside Europe no record is asked for');
        self::assertSame(['adUserData' => 'GRANTED', 'adPersonalization' => 'GRANTED'], $this->uploads()[1]['consent']);
    }

    /** Queued on a yes and waiting for Google's 6 hours, a conversion whose visitor withdraws is not sent. */
    public function testAYesWithdrawnWhileTheConversionWaitsIsNotSent(): void
    {
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        $clickTime = time() - 3600;
        foreach ([100, 101] as $click) {
            $this->adsClick($click, $clickTime);
            $this->record($click, 'ORD-' . $click);
            self::fixture("INSERT INTO 202_consent_records SET user_id=1, click_id=$click, landing_page_id=1, choice='granted', source='page', created_at=1");
        }
        self::assertSame(2, $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 1)['retrying']);
        self::fixture("INSERT INTO 202_consent_records SET user_id=1, click_id=100, landing_page_id=1, choice='withdrawn', source='page', created_at=2");

        $out = $this->worker(mayBeEuropean: true)->sendDue(10, 5, $clickTime + GoogleAdsDestination::CLICK_HOLD);
        self::assertSame([1, 1], [$out['withheld'], $out['sent']]);
        self::assertSame(['ORD-101'], array_column($this->uploads(), 'orderId'), 'the positive control: the yes that stands');
    }

    public function testAConversionGoogleCannotMatchIsWithheld(): void
    {
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        $this->adsClick(100, time() - 7 * 3600, '');
        $this->adsClick(101, time() - 7 * 3600);
        $this->record(100, 'ORD-4');
        $this->record(101, 'ORD-5');
        $out = $this->worker()->sendDue(10, 5, time() + 1);
        self::assertSame([1, 1], [$out['withheld'], $out['sent']], 'no click id and no hashed data: withheld; the gclid click, the positive control, is sent');
        self::assertStringContainsString('nothing Google can match', (string) self::deliveries($id)[0]['last_error']);
    }

    public function testNewCredentialsKeepTheGrantOnlyForTheSameClient(): void
    {
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        $settings = ['customer_id' => '1234567890', 'conversion_action' => '987654'];
        $this->store()->update(1, $id, ['settings' => $settings, 'credentials' => ['developer_token' => 'newDevToken12345'] + self::CREDENTIALS], time());
        self::assertSame('ready', $this->store()->get(1, $id)['status']);
        self::assertSame(self::REFRESH, $this->store()->forSending(1, $id)['credentials']['refresh_token']);

        $this->store()->update(1, $id, ['settings' => $settings, 'credentials' => ['oauth_client_id' => '999-other.apps.googleusercontent.com'] + self::CREDENTIALS], time());
        self::assertSame('needs_authorisation', $this->store()->get(1, $id)['status'], 'another client needs connecting again');

        // Unreadable stored credentials are listed as such, and typing them again mends them.
        self::fixture("UPDATE 202_destinations SET credentials='v1.bm90LWEtcmVhbC1jaXBoZXJ0ZXh0LWF0LWFsbC0xMjM0NTY=' WHERE destination_id = $id");
        self::assertSame('credentials_unreadable', $this->store()->list(1)[0]['status']);
        $this->store()->update(1, $id, ['settings' => $settings, 'credentials' => self::CREDENTIALS], time());
        self::assertSame('needs_authorisation', $this->store()->get(1, $id)['status']);
    }

    public function testPerCampaignActionsNameOnlyTheAccountsCampaigns(): void
    {
        $id = $this->destination(['campaign_conversion_actions' => [31 => '111']]);
        self::assertSame([31 => '111'], (array) $this->store()->get(1, $id)['settings']['campaign_conversion_actions'], 'the positive control');
        try {
            $this->destination(['campaign_conversion_actions' => [40 => '111']]);
            self::fail('another account\'s campaign is refused');
        } catch (DestinationInputException $e) {
            self::assertSame('settings.campaign_conversion_actions', $e->field);
        }
    }

    public function testATestFireWithoutTheGrantIsLoggedAsFailed(): void
    {
        $id = $this->destination();
        $result = $this->worker()->testFire(1, $id, time());
        self::assertFalse($result['valid']);
        self::assertStringContainsString('not connected', (string) $result['reason']);
        self::assertSame([], $this->requests);
        self::assertSame('failed', self::$db->query("SELECT status FROM 202_destination_deliveries WHERE destination_id = $id AND kind = 'test'")->fetch_row()[0]);
    }

    public function testATokenGoogleHasNotApprovedYetLosesNoConversion(): void
    {
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        $this->adsClick(100, time() - 7 * 3600);
        $this->adsClick(101, time() - 7 * 3600);
        $this->record(100, 'ORD-6');
        $this->record(101, 'ORD-7');
        $this->answers = [['status' => 403, 'body' => '{"error":{"code":403,"details":[{"errors":[{"errorCode":{"authorizationError":"DEVELOPER_TOKEN_NOT_APPROVED"},"message":"The developer token is not approved."}]}]}}']];
        $now = time() + 1;

        $out = $this->worker()->sendDue(10, 5, $now);
        self::assertSame([0, 1, 0], [$out['sent'], $out['retrying'], $out['failed']], 'the first row learns the destination waits; the second is not tried');
        self::assertCount(1, $this->uploads());
        foreach (self::deliveries($id) as $row) {
            self::assertSame(['pending', '0', (string) ($now + GoogleAdsDestination::AUTH_WAIT)], [$row['status'], $row['attempts'], $row['next_attempt_at']], 'waiting is not a try, and every row waits');
        }
        self::assertStringContainsString('DEVELOPER_TOKEN_NOT_APPROVED', (string) self::deliveries($id)[0]['last_error'], 'the log says why');
        $waiting = $this->store()->get(1, $id)['waiting'];
        self::assertIsArray($waiting, 'the destination itself says its conversions wait for the operator');
        self::assertSame([403, $now + GoogleAdsDestination::AUTH_WAIT], [$waiting['status_code'], $waiting['until']]);
        self::assertStringStartsWith('fix the connected Google user\'s access', $waiting['reason']);
        self::assertStringContainsString('DEVELOPER_TOKEN_NOT_APPROVED', $waiting['reason']);
        self::assertSame($waiting, $this->store()->list(1)[0]['waiting']);
        self::assertSame(0, array_sum($this->worker()->sendDue(10, 5, $now + 60)), 'not tried again within the hour');

        // A new token (or customer ID) makes them due at once; Google now takes them.
        $this->store()->update(1, $id, ['settings' => ['customer_id' => '1234567890', 'conversion_action' => '987654'], 'credentials' => ['developer_token' => 'approvedToken12345'] + self::CREDENTIALS], $now + 120);
        self::assertSame(2, $this->worker()->sendDue(10, 5, $now + 120)['sent']);
        self::assertSame(['sent', 'sent'], array_column(self::deliveries($id), 'status'));
        self::assertNull($this->store()->get(1, $id)['waiting'], 'sent: nothing waits for the operator any more');
    }

    public function testAMissingConversionActionHoldsOnlyItsRow(): void
    {
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        $this->adsClick(100, time() - 7 * 3600);
        $this->adsClick(101, time() - 7 * 3600);
        $this->record(100, 'ORD-8');
        $this->record(101, 'ORD-9');
        $this->answers = [['status' => 200, 'body' => '{"partialFailureError":{"code":3,"message":"m","details":[{"errors":[{"errorCode":{"conversionUploadError":"NO_CONVERSION_ACTION_FOUND"},"message":"The conversion action cannot be found."}]}]},"results":[{}]}']];
        $now = time() + 1;

        $out = $this->worker()->sendDue(10, 5, $now);
        self::assertSame([1, 1, 0], [$out['sent'], $out['retrying'], $out['failed']], 'another campaign\'s action still sends');
        $first = self::deliveries($id)[0];
        self::assertSame(['pending', '0', (string) ($now + GoogleAdsDestination::AUTH_WAIT)], [$first['status'], $first['attempts'], $first['next_attempt_at']]);
        self::assertStringContainsString('NO_CONVERSION_ACTION_FOUND', (string) ($this->store()->get(1, $id)['waiting']['reason'] ?? ''), 'the destination says which action to fix');
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + GoogleAdsDestination::AUTH_WAIT)['sent'], 'once the action is there, it is sent');
        self::assertNull($this->store()->get(1, $id)['waiting']);
    }

    public function testAKeyMintedInATransactionThatRolledBackIsNotKept(): void
    {
        self::$db->query("DELETE FROM 202_deployment_secrets WHERE secret_name = '" . DestinationStore::SECRET_NAME . "'");
        $store = $this->store();
        $key = new \ReflectionMethod($store, 'key');
        self::$db->begin_transaction();
        $key->invoke($store, true);
        self::$db->rollback();
        $refused = null;
        try {
            $key->invoke($store, false);
        } catch (DestinationKeyMissing $e) {
            $refused = $e->getMessage();
        }
        self::assertNotNull($refused, 'the minted key was rolled back, so there is none');
        self::assertStringContainsString('missing', $refused);
        // The positive control: a key that was read is kept for the store's life.
        $minted = $key->invoke($store, true);
        self::assertSame($minted, $key->invoke($store, false));
        self::$db->query("DELETE FROM 202_deployment_secrets WHERE secret_name = '" . DestinationStore::SECRET_NAME . "'");
        self::assertSame($minted, $key->invoke($store, false));
    }

    public function testASecondMintInTheSameRolledBackTransactionIsNotKeptEither(): void
    {
        // update() mints once to read the stored credentials, then writeCredentials() asks again: the second
        // call's INSERT changes no row and reads the first call's uncommitted key back.
        self::$db->query("DELETE FROM 202_deployment_secrets WHERE secret_name = '" . DestinationStore::SECRET_NAME . "'");
        $store = $this->store();
        $key = new \ReflectionMethod($store, 'key');
        self::$db->begin_transaction();
        $first = $key->invoke($store, true);
        self::assertSame($first, $key->invoke($store, true), 'the same transaction reads its own key back');
        self::$db->rollback();
        $this->expectException(DestinationKeyMissing::class);
        $key->invoke($store, false);
    }

    public function testAMissingKeyReadsAsUnreadableButADatabaseErrorIsNot(): void
    {
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        self::assertSame('ready', $this->store()->get(1, $id)['status']);
        $this->adsClick(130, time() - 7 * 3600);
        $this->record(130, 'ORD-130');
        $pending = self::deliveries($id);
        self::assertSame(['pending', '0'], [$pending[0]['status'], $pending[0]['attempts']]);

        self::$db->query('RENAME TABLE 202_deployment_secrets TO 202_deployment_secrets_away');
        try {
            $listed = null;
            try {
                $listed = $this->store()->get(1, $id)['status'];
            } catch (\Throwable $e) {
                self::assertNotInstanceOf(DestinationKeyMissing::class, $e);
            }
            self::assertNull($listed, 'a failed read of the key is an error, not credentials_unreadable (got ' . var_export($listed, true) . ')');
            $sent = null;
            try {
                $sent = $this->worker()->sendDue(10, 15, time());
            } catch (\Throwable $e) {
                self::assertNotInstanceOf(DestinationKeyMissing::class, $e);
            }
            self::assertNull($sent, 'the run stops on a database error');
            self::assertSame(['pending', '0'], [self::deliveries($id)[0]['status'], self::deliveries($id)[0]['attempts']], 'and the row keeps its tries');
        } finally {
            self::$db->query('RENAME TABLE 202_deployment_secrets_away TO 202_deployment_secrets');
        }

        // The positive control: a key that is really not there reads as unreadable credentials.
        self::$db->query("DELETE FROM 202_deployment_secrets WHERE secret_name = '" . DestinationStore::SECRET_NAME . "'");
        self::assertSame('credentials_unreadable', $this->store()->get(1, $id)['status']);
    }

    public function testAConversionGoogleAlreadyHeldIsFlaggedInTheLog(): void
    {
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        $this->adsClick(140, time() - 7 * 3600);
        $this->record(140, 'ORD-140');
        $this->answers = [['status' => 200, 'body' => '{"partialFailureError":{"code":3,"message":"m","details":[{"errors":[{"errorCode":{"conversionUploadError":"ORDER_ID_ALREADY_IN_USE"},"message":"The order id is already in use."}]}]},"results":[{}]}']];
        $this->worker()->sendDue(10, 15, time());
        $row = self::$db->query("SELECT status, last_error, summary FROM 202_destination_deliveries WHERE destination_id = $id AND kind = 'conversion'")->fetch_assoc();
        self::assertSame('sent', $row['status']);
        self::assertStringStartsWith(GoogleAdsDestination::ALREADY_IN_GOOGLE_ADS, (string) $row['last_error']);
        self::assertTrue(json_decode((string) $row['summary'], true)['already_in_google_ads'] ?? false);
    }

    /** A refund of $payout against the sale under $tx on $click; a store's (Shopify) sale takes more than one. */
    private function refund(int $click, string $tx, string $payout, string $ref = '1'): int
    {
        return (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => $click, 'payout' => $payout, 'transaction_id' => $tx, 'reversal' => true, 'reversal_ref' => $ref, 'source' => 'shopify',
        ], MatchMethod::CLICK_ID)['convId'];
    }

    /** @return list<array<string, mixed>> the conversion adjustments sent since the last call */
    private function adjustments(): array
    {
        $out = [];
        foreach ($this->requests as $r) {
            if (str_contains($r['url'], 'uploadConversionAdjustments')) {
                $out[] = json_decode($r['body'], true)['conversionAdjustments'][0];
            }
        }
        $this->requests = [];

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function corrections(int $destinationId): array
    {
        return self::$db->query("SELECT conv_id, status, last_error FROM 202_destination_deliveries
            WHERE destination_id = $destinationId AND kind = 'correction' ORDER BY delivery_id")->fetch_all(MYSQLI_ASSOC);
    }

    /** A sale sent to a connected Google Ads destination at $now: the destination's id. */
    private function sentSale(int $click, string $tx, int $now): int
    {
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, $now);
        $this->adsClick($click, $now - 7 * 3600);
        $this->record($click, $tx, 'shopify');
        self::assertSame(1, $this->worker()->sendDue(10, 15, max($now, time()))['sent']);
        self::assertCount(1, $this->uploads());
        $this->requests = [];

        return $id;
    }

    public function testARefundIsRestatedADayAfterTheSaleWentAndAFullRefundRetractsIt(): void
    {
        $now = time();
        $id = $this->sentSale(150, 'ORD-150', $now);

        $refund = $this->refund(150, 'ORD-150', '-4.90');
        self::assertSame([[(string) $refund, 'pending']], array_map(static fn (array $r): array => [$r['conv_id'], $r['status']], self::corrections($id)));
        $this->worker()->sendDue(10, 15, $now + 60);
        self::assertSame([], $this->adjustments(), 'Google takes no adjustment in the first 24 hours');
        self::assertStringContainsString('24 hours after the conversion was sent', (string) self::corrections($id)[0]['last_error']);

        self::assertSame(1, $this->worker()->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60)['sent']);
        $sent = $this->adjustments();
        self::assertCount(1, $sent);
        self::assertSame(['RESTATEMENT', 'ORD-150', 15.0, 'USD'], [$sent[0]['adjustmentType'], $sent[0]['orderId'], (float) $sent[0]['restatementValue']['adjustedValue'], $sent[0]['restatementValue']['currencyCode']]);
        self::assertArrayNotHasKey('gclid', $sent[0], 'by order id alone');

        $full = $this->refund(150, 'ORD-150', '-15.00', 'R2');
        // Recorded the next day, after the restatement went (the test's clock runs ahead of the recording's).
        self::fixture('UPDATE 202_destination_deliveries SET created_at = ' . ($now + GoogleAdsDestination::ADJUSTMENT_HOLD + 3600) . " WHERE conv_id = $full AND kind = 'correction'");
        self::assertSame(1, $this->worker()->sendDue(10, 15, $now + 2 * GoogleAdsDestination::ADJUSTMENT_HOLD)['sent']);
        $sent = $this->adjustments();
        self::assertSame(['RETRACTION', 'ORD-150'], [$sent[0]['adjustmentType'], $sent[0]['orderId']]);
        self::assertArrayNotHasKey('restatementValue', $sent[0]);
    }

    /** @dataProvider correctionPrivacyChanges */
    public function testRestatementsRespectCurrentClickAndAccountPrivacy(bool $accountPrivacy): void
    {
        $now = time();
        $id = $this->sentSale(160, 'ORD-160', $now);
        $this->refund(160, 'ORD-160', '-4.90');
        if ($accountPrivacy) {
            self::fixture("UPDATE 202_users_pref SET user_pref_privacy='all' WHERE user_id=1");
        } else {
            \Prosper202\Identity\ConsentRefusal::record(new Connection(self::$db), 160, $now);
        }
        $run = $this->worker()->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        self::assertSame(0, $run['sent']);
        self::assertSame('withheld', self::corrections($id)[0]['status']);
        self::assertSame([], $this->adjustments());
    }

    public static function correctionPrivacyChanges(): iterable
    {
        yield 'click consent withdrawn' => [false];
        yield 'account privacy changed' => [true];
    }

    public function testRestatementWithoutConsentFieldsIsWithheldForAPossiblyEuropeanVisitor(): void
    {
        $now = time();
        $id = $this->sentSale(160, 'ORD-160', $now);
        $this->refund(160, 'ORD-160', '-4.90');

        $run = $this->worker(mayBeEuropean: true)->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        self::assertSame(0, $run['sent']);
        self::assertSame('withheld', self::corrections($id)[0]['status']);
        self::assertSame([], $this->adjustments());
    }

    public function testAnAdjustmentIsWithheldAfterTheGoogleConversionActionChanges(): void
    {
        $now = time();
        $id = $this->sentSale(160, 'ORD-160', $now);
        $this->refund(160, 'ORD-160', '-4.90');
        $settings = (array) $this->store()->get(1, $id)['settings'];
        $settings['conversion_action'] = '7890123';
        $this->store()->update(1, $id, ['settings' => $settings], $now + 1);

        $run = $this->worker()->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        self::assertSame(0, $run['sent']);
        self::assertSame('withheld', self::corrections($id)[0]['status']);
        self::assertStringContainsString('original sale', (string) self::corrections($id)[0]['last_error']);
        self::assertSame([], $this->adjustments());
    }

    public function testOnlyTheLatestOfTwoWaitingRestatementsIsSent(): void
    {
        $now = time();
        $id = $this->sentSale(151, 'ORD-151', $now);
        $this->refund(151, 'ORD-151', '-4.90');
        $this->refund(151, 'ORD-151', '-3.00', 'R2');
        $run = $this->worker()->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        $sent = $this->adjustments();
        self::assertSame([['RESTATEMENT', 12.0]], array_map(static fn (array $a): array => [$a['adjustmentType'], (float) $a['restatementValue']['adjustedValue']], $sent), json_encode($run));
        $rows = self::corrections($id);
        self::assertSame(['cancelled', 'sent'], array_column($rows, 'status'));
        self::assertStringContainsString('goes in a later send to Google Ads', (string) $rows[0]['last_error']);
    }

    public function testUnconfirmedRestatementThenRestoredValue(): void
    {
        $now = time();
        $id = $this->sentSale(156, 'ORD-156', $now);
        $this->refund(156, 'ORD-156', '-4.90');
        $at = $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60;
        self::assertSame(1, $this->worker()->sendDue(10, 15, $at)['sent']);
        self::assertGoogleRestatement('ORD-156', 15, $this->adjustments());

        // A second refund arrives in the same second as the first receipt.
        $refund = $this->refund(156, 'ORD-156', '-3.00', 'R2');
        self::fixture("UPDATE 202_destination_deliveries SET created_at = $at WHERE destination_id = $id AND conv_id = $refund AND kind = 'correction'");
        // The sale has a correction of its own, so the worker coalesces
        // the refund into it. Deleting the refund reuses this pending row.
        $sale = (int) self::$db->query("SELECT conv_id FROM 202_conversion_logs WHERE click_id = 156 AND transaction_id = 'ORD-156' AND reverses_conv_id IS NULL")->fetch_row()[0];
        $queue = new DestinationQueue(new Connection(self::$db), $this->store());
        self::assertSame(1, $queue->queueRestatements([$sale], $at));
        $this->answers = [['body' => '{}']];
        self::assertSame(1, $this->worker()->sendDue(10, 15, $at + 60)['retrying']);
        self::assertGoogleRestatement('ORD-156', 12, $this->adjustments());

        // The unconfirmed request may have taken effect. An earlier receipt
        // for 15 cannot prove that Google still holds that value.
        (new MysqlConversionRepository(new Connection(self::$db)))->softDelete($refund, 1);
        // Align the deletion writer's wall clock with the worker's simulated
        // clock. Keep the pending sale dated at the first receipt.
        $deletedAt = $at + 120;
        self::fixture("UPDATE 202_destination_deliveries SET created_at = $deletedAt WHERE destination_id = $id AND kind = 'correction' AND status = 'pending' AND conv_id = $refund");
        $run = $this->worker()->sendDue(10, 15, $at + 3600);
        self::assertSame(1, $run['sent'], json_encode($run));
        self::assertGoogleRestatement('ORD-156', 15, $this->adjustments());
        self::assertSame(0, array_sum($this->worker()->sendDue(10, 15, $at + 7200)));
    }

    public function testARestatementQueuedAgainIsSentAgain(): void
    {
        $now = time();
        $id = $this->sentSale(156, 'ORD-156', $now);
        $first = $this->refund(156, 'ORD-156', '-4.90');
        self::assertSame(1, $this->worker()->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60)['sent']);
        $second = $this->refund(156, 'ORD-156', '-3.00', 'R2');
        self::fixture('UPDATE 202_destination_deliveries SET created_at = ' . ($now + GoogleAdsDestination::ADJUSTMENT_HOLD + 3600) . " WHERE conv_id = $second AND kind = 'correction'");
        self::assertSame(1, $this->worker()->sendDue(10, 15, $now + 2 * GoogleAdsDestination::ADJUSTMENT_HOLD)['sent']);
        self::assertCount(2, $this->adjustments());
        // All of it in the past, so the row queued again below is the newest thing that happened.
        $back = 3 * GoogleAdsDestination::ADJUSTMENT_HOLD;
        self::fixture("UPDATE 202_destination_deliveries SET created_at = created_at - $back, sent_at = sent_at - $back WHERE destination_id = $id");

        self::assertSame(1, (new DestinationQueue(new Connection(self::$db), $this->store()))->queueRestatements([$first], $now));
        self::assertSame(1, $this->worker()->sendDue(10, 15, $now + 60)['sent']);
        $sent = $this->adjustments();
        self::assertSame([['RESTATEMENT', 12.0]], array_map(static fn (array $a): array => [$a['adjustmentType'], (float) $a['restatementValue']['adjustedValue']], $sent), 'not taken as carried by the send before it was queued again');
    }

    public static function operatorReleaseCases(): iterable
    {
        yield 'reconnect with refund only' => [false, true];
        yield 'save settings with both kinds' => [true, false];
    }

    /** @dataProvider operatorReleaseCases */
    public function testOperatorFixReleasesWaitingCorrections(bool $mixed, bool $reconnect): void
    {
        $now = time();
        $id = $this->sentSale(152, 'ORD-152', $now);
        $this->refund(152, 'ORD-152', '-4.90');
        if ($mixed) {
            $this->adsClick(153, $now - 7 * 3600);
            $this->record(153, 'ORD-153');
        }
        $at = $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60;
        $this->answers = [['status' => 403, 'body' => '{"error":{"code":403,"details":[{"errors":[{"errorCode":{"authorizationError":"DEVELOPER_TOKEN_NOT_APPROVED"}}]}]}}']];
        self::assertSame(1, $this->worker()->sendDue(10, 15, $at)['retrying']);
        $saved = $this->store()->get(1, $id);
        self::assertSame(403, $saved['waiting']['status_code'] ?? null);
        self::assertSame(0, array_sum($this->worker()->sendDue(10, 15, $at + 30)));
        if ($reconnect) {
            self::assertTrue($this->store()->authorise(1, $id, self::REFRESH, $at + 60));
        } else {
            $this->store()->update(1, $id, ['settings' => $saved['settings']], $at + 60);
        }
        self::assertSame($mixed ? 2 : 1, $this->worker()->sendDue(10, 15, $at + 60)['sent']);
        self::assertSame(['sent'], array_column(self::corrections($id), 'status'));
        self::assertNull($this->store()->get(1, $id)['waiting']);
    }

    public function testUnconfirmedCorrectionWaitsForTheMatchingGoogleReceipt(): void
    {
        $now = time();
        $id = $this->sentSale(152, 'ORD-152', $now);
        $this->refund(152, 'ORD-152', '-4.90');
        $at = $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60;
        $this->answers = [
            ['body' => '{"results":[]}'],
            ['body' => '{"results":[{"orderId":"ORD-152","adjustmentType":"RESTATEMENT","conversionAction":"customers/1234567890/conversionActions/999"}]}'],
        ];
        foreach ([$at, $at + 3600] as $attempt) {
            $run = $this->worker()->sendDue(10, 15, $attempt);
            self::assertSame(1, $run['retrying']);
            self::assertSame(['pending'], array_column(self::corrections($id), 'status'));
        }
        self::assertSame(1, $this->worker()->sendDue(10, 15, $at + 7200)['sent']);
        self::assertSame(['sent'], array_column(self::corrections($id), 'status'));
    }

    public function testDeletingASaleGoogleHoldsRetractsIt(): void
    {
        $now = time();
        $id = $this->sentSale(152, 'ORD-152', $now);
        $sale = (int) self::$db->query("SELECT conv_id FROM 202_conversion_logs WHERE click_id = 152")->fetch_row()[0];
        (new MysqlConversionRepository(new Connection(self::$db)))->softDelete($sale, 1);
        self::assertSame([[(string) $sale, 'pending']], array_map(static fn (array $r): array => [$r['conv_id'], $r['status']], self::corrections($id)));
        self::assertSame(1, $this->worker()->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60)['sent']);
        $sent = $this->adjustments();
        self::assertSame(['RETRACTION', 'ORD-152'], [$sent[0]['adjustmentType'], $sent[0]['orderId']]);
    }

    public function testDeletingASecondSaleNotYetSentRestatesNothing(): void
    {
        $now = time();
        $id = $this->sentSale(153, 'ORD-153', $now);
        $second = $this->record(153, 'ORD-153B', 'shopify');
        (new MysqlConversionRepository(new Connection(self::$db)))->softDelete($second, 1);
        self::assertSame([], self::corrections($id), 'Google holds ORD-153 only, and its value did not change');
        $this->worker()->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        self::assertSame([], $this->adjustments());
    }

    public function testGoogleAdsDoesNotRestateAnOrderForADifferentProviderWithTheSameReceipt(): void
    {
        $now = time();
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, $now);
        $this->adsClick(156, $now - 7 * 3600);
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $common = ['click_id' => 156, 'transaction_id' => 'PROVIDER-COLLISION'];
        $repo->record(1, $common + ['source' => 'zaxaa', 'payout' => '47'], MatchMethod::CLICK_ID);
        $uploadedAt = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 15, $uploadedAt)['sent']);
        $repo->record(1, $common + ['source' => 'jvzoo', 'payout' => '30'], MatchMethod::CLICK_ID);
        $later = time() + GoogleAdsDestination::ADJUSTMENT_HOLD + 60;
        self::assertSame(1, $this->worker()->sendDue(10, 15, $later)['withheld']);
        $repo->record(1, $common + ['source' => 'jvzoo', 'payout' => '-30', 'reversal' => true], MatchMethod::CLICK_ID);
        $this->worker()->sendDue(10, 15, $later);
        self::assertSame([], $this->adjustments());
        self::assertSame('cancelled', self::corrections($id)[0]['status']);

        $refund = $repo->record(1, $common + ['source' => 'zaxaa', 'payout' => '-7', 'reversal' => true], MatchMethod::CLICK_ID);
        $refundId = (int) $refund['convId'];
        self::fixture('UPDATE 202_destination_deliveries SET created_at = ' . ($uploadedAt + 1) . " WHERE conv_id=$refundId AND kind='correction'");
        self::assertSame(1, $this->worker()->sendDue(10, 15, $later)['sent'], json_encode(self::corrections($id), JSON_THROW_ON_ERROR));
        $adjustment = $this->adjustments()[0];
        self::assertSame('PROVIDER-COLLISION', $adjustment['orderId']);
        self::assertSame(40, $adjustment['restatementValue']['adjustedValue']);
    }

    public function testGoogleAdsRestatesTheUploadedOrderAfterAnOlderSaleIsDeleted(): void
    {
        $now = time();
        $this->campaign(32, null, 'replace');
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, $now);
        $this->click(157, 32, time: $now - 7 * 3600);
        self::fixture("INSERT INTO 202_google SET click_id=157, gclid='Cj0KCQ-test', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_content_id=0");
        $original = $this->record(157, 'FIRST-UPLOAD-ORDER', 'shopify');
        $this->record(157, 'REPLACEMENT-ORDER', 'shopify');
        $uploadedAt = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 15, $uploadedAt)['sent']);
        self::assertSame('FIRST-UPLOAD-ORDER', $this->uploads()[0]['orderId']);
        (new MysqlConversionRepository(new Connection(self::$db)))->softDelete($original, 1);
        $this->refund(157, 'REPLACEMENT-ORDER', '-4.90');
        self::fixture('UPDATE 202_destination_deliveries SET created_at = ' . ($uploadedAt + 1) . " WHERE destination_id=$id AND kind='correction'");
        $this->worker()->sendDue(10, 15, time() + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        $adjustments = $this->adjustments();
        self::assertCount(1, $adjustments, json_encode(self::corrections($id), JSON_THROW_ON_ERROR));
        self::assertSame('FIRST-UPLOAD-ORDER', $adjustments[0]['orderId']);
        self::assertSame(15, $adjustments[0]['restatementValue']['adjustedValue']);
    }

    public function testASaleThatReplacesOneGoogleHoldsRestatesItsOrder(): void
    {
        $now = time();
        $this->campaign(32, null, 'replace');
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, $now);
        $this->click(155, 32, time: $now - 7 * 3600);
        self::fixture("INSERT INTO 202_google SET click_id=155, gclid='Cj0KCQ-test', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_term_id=0, utm_content_id=0");
        $this->record(155, 'ORD-155', 'shopify');
        $now = time(); // Sample after enqueue so a second boundary cannot leave the delivery in the future.
        self::assertSame(1, $this->worker()->sendDue(10, 15, $now)['sent']);
        $this->requests = [];
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, ['click_id' => 155, 'payout' => '25.00', 'transaction_id' => 'ORD-155B', 'source' => 'shopify'], MatchMethod::CLICK_ID);
        $this->worker()->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        $sent = $this->adjustments();
        self::assertSame([['RESTATEMENT', 'ORD-155', 25.0]], array_map(static fn (array $a): array => [$a['adjustmentType'], $a['orderId'], (float) $a['restatementValue']['adjustedValue']], $sent), 'the order Google holds takes the replacement\'s value, once');
        self::assertSame([], $this->uploads(), 'the replacement is not uploaded as a second conversion');
    }

    public static function replacementMatchMethods(): iterable
    {
        yield 'same-IP guess' => [MatchMethod::SAME_IP, false];
        yield 'named click' => [MatchMethod::CLICK_ID, true];
    }

    /** @dataProvider replacementMatchMethods */
    public function testGoogleDoesNotAdjustAnUploadedOrderFromAGuessedReplacement(MatchMethod $method, bool $eligible): void
    {
        $now = time();
        $this->campaign(32, null, 'replace');
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, $now);
        $this->click(158, 32, time: $now - 7 * 3600);
        self::fixture("INSERT INTO 202_google SET click_id=158, gclid='Cj0KCQ-test', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_content_id=0");
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $original = $repo->record(1, ['click_id' => 158, 'payout' => '10', 'transaction_id' => 'ORIGINAL'], MatchMethod::CLICK_ID);
        $uploadedAt = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 15, $uploadedAt)['sent']);
        self::assertSame('ORIGINAL', $this->uploads()[0]['orderId']);
        $this->requests = [];

        $replacement = $repo->record(1, [
            'click_id' => 158, 'payout' => '40', 'transaction_id' => 'REPLACEMENT', 'source' => 'pixel',
        ], $method);
        self::fixture('UPDATE 202_destination_deliveries SET created_at=' . ($uploadedAt + 1) . " WHERE destination_id=$id AND kind='correction'");
        $this->worker()->sendDue(10, 15, $uploadedAt + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        self::assertSame([], $this->uploads(), 'the replacement must not be uploaded as a new order');
        $adjustments = $this->adjustments();
        if ($eligible) {
            self::assertCount(1, $adjustments);
            self::assertSame(['ORIGINAL', 'RESTATEMENT', 40], [
                $adjustments[0]['orderId'], $adjustments[0]['adjustmentType'], $adjustments[0]['restatementValue']['adjustedValue'],
            ]);
            return;
        }
        self::assertSame([], $adjustments, 'the guessed sale cannot change or retract the earlier named upload');
        $conversions = array_column(self::deliveries($id), null, 'conv_id');
        $corrections = array_column(self::corrections($id), null, 'conv_id');
        self::assertSame('withheld', $conversions[$replacement['convId']]['status']);
        self::assertSame('withheld', $corrections[$original['convId']]['status']);
        self::assertStringContainsString($method->label(), $corrections[$original['convId']]['last_error']);
    }

    public function testABotClicksUnconfirmedReplacementDoesNotRestateTheOrderUntilTheOperatorSaysItIsReal(): void
    {
        $now = time();
        $this->campaign(32, null, 'replace');
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, $now);
        $this->click(159, 32, time: $now - 7 * 3600);
        self::fixture('UPDATE 202_clicks SET click_bot = 1, click_filtered = 1 WHERE click_id = 159');
        self::fixture("INSERT INTO 202_google SET click_id=159, gclid='Cj0KCQ-test', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_content_id=0");
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $original = $repo->record(1, ['click_id' => 159, 'payout' => '10', 'transaction_id' => 'ORIGINAL', 'confirmed_by' => ConfirmedBy::ACCOUNT], MatchMethod::CLICK_ID);
        $uploadedAt = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 15, $uploadedAt)['sent']);
        $this->requests = [];

        $replacement = $repo->record(1, [
            'click_id' => 159, 'payout' => '5000', 'transaction_id' => 'FORGED', 'source' => 'pixel', 'confirmed_by' => ConfirmedBy::NOTHING,
        ], MatchMethod::CLICK_ID);
        self::fixture('UPDATE 202_destination_deliveries SET created_at=' . ($uploadedAt + 1) . " WHERE destination_id=$id AND kind='correction'");
        $later = $uploadedAt + GoogleAdsDestination::ADJUSTMENT_HOLD + 60;
        $this->worker()->sendDue(10, 15, $later);
        self::assertSame([], $this->requests, 'neither the sale nor its value under the earlier order goes');
        $corrections = array_column(self::corrections($id), null, 'conv_id');
        self::assertSame('withheld', $corrections[$original['convId']]['status']);
        self::assertStringStartsWith(BotHold::HELD, $corrections[$original['convId']]['last_error']);
        $held = array_column(self::$db->query("SELECT delivery_id, conv_id, status, last_error FROM 202_destination_deliveries
            WHERE destination_id = $id AND kind = 'conversion'")->fetch_all(MYSQLI_ASSOC), null, 'conv_id')[$replacement['convId']];
        self::assertSame('withheld', $held['status']);
        self::assertStringStartsWith(BotHold::HELD, $held['last_error']);

        self::assertSame(1, $this->worker()->resend(1, $id, (int) $held['delivery_id'], '', $later, true)['queued'] ?? null);
        $this->worker()->sendDue(10, 15, $later + 60);
        self::assertSame([['ORIGINAL', 'RESTATEMENT', 5000]], array_map(
            static fn (array $a): array => [$a['orderId'], $a['adjustmentType'], $a['restatementValue']['adjustedValue']],
            $this->adjustments()
        ));
    }

    public function testARefundOfASaleSentBeforeTheBotCheckStillRestatesIt(): void
    {
        $now = time();
        $id = $this->sentSale(160, 'ORD-160', $now);
        self::fixture('UPDATE 202_clicks SET click_bot = 1, click_filtered = 1 WHERE click_id = 160');
        self::fixture("UPDATE 202_conversion_logs SET confirmed_by = '' WHERE click_id = 160");
        $this->refund(160, 'ORD-160', '-4.90');
        self::assertSame(1, $this->worker()->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60)['sent'], (string) self::corrections($id)[0]['last_error']);
        self::assertSame(15.0, (float) $this->adjustments()[0]['restatementValue']['adjustedValue']);
    }

    public static function replacementCurrencies(): iterable
    {
        yield 'original currency matches' => ['USD', true];
        yield 'new currency cannot update original orders' => ['EUR', false];
    }

    /** @dataProvider replacementCurrencies */
    public function testARevenueImportReassignsValueAcrossTwoAlreadyUploadedOrdersOnce(string $currency, bool $adjustable): void
    {
        $now = time();
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, $now);
        $this->adsClick(159, $now - 7 * 3600);
        $conn = new Connection(self::$db);
        $repo = new MysqlConversionRepository($conn);
        $a = $repo->record(1, ['click_id' => 159, 'payout' => '10', 'transaction_id' => 'ORDER-A'], MatchMethod::CLICK_ID);
        $b = $repo->record(1, ['click_id' => 159, 'payout' => '20', 'transaction_id' => 'ORDER-B'], MatchMethod::CLICK_ID);
        $uploadedAt = time() + 2;
        self::assertSame(2, $this->worker()->sendDue(10, 15, $uploadedAt)['sent']);
        $balances = array_column($this->uploads(), 'conversionValue', 'orderId');
        self::assertSame(['ORDER-A' => 10, 'ORDER-B' => 20], $balances);
        $this->requests = [];

        $csv = fopen('php://memory', 'r+');
        self::assertIsResource($csv);
        try {
            fwrite($csv, "subid,amount\n159,40\n");
            rewind($csv);
            $report = (new RevenueUploadImporter($conn, $repo))->import(1, 'revenue.csv', $csv, 0, 1);
        } finally {
            fclose($csv);
        }
        self::assertSame(1, $report['recorded']);
        $previous = self::$db->query('SELECT superseded_by FROM 202_conversion_logs WHERE conv_id IN (' . (int) $a['convId']
            . ', ' . (int) $b['convId'] . ') ORDER BY conv_id')->fetch_all();
        self::assertNotNull($previous[0][0]);
        self::assertSame($previous[0][0], $previous[1][0]);
        $winner = (int) $previous[0][0];
        self::fixture("UPDATE 202_conversion_logs SET currency='$currency' WHERE conv_id=$winner");
        self::fixture('UPDATE 202_destination_deliveries SET created_at=' . ($uploadedAt + 1) . " WHERE destination_id=$id AND kind='correction'");
        $sendAt = $uploadedAt + GoogleAdsDestination::ADJUSTMENT_HOLD + 60;
        $this->worker()->sendDue(20, 30, $sendAt);
        self::assertSame([], $this->uploads(), 'the import must not create a third uploaded order');
        $adjustments = $this->adjustments();
        foreach ($adjustments as $adjustment) {
            $balances[$adjustment['orderId']] = $adjustment['restatementValue']['adjustedValue'] ?? 0;
        }
        self::assertSame($adjustable ? ['ORDER-A' => 40, 'ORDER-B' => 0] : ['ORDER-A' => 10, 'ORDER-B' => 20], $balances);
        self::assertCount($adjustable ? 2 : 0, $adjustments);
        $this->worker()->sendDue(20, 30, $sendAt + 3600);
        self::assertSame([], $this->adjustments());
    }

    /** @return array{int, int, int, MysqlConversionRepository} */
    private function uploadedReplacementFixture(): array
    {
        $now = time();
        $this->campaign(32, null, 'replace');
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, $now);
        $this->click(161, 32, time: $now - 7 * 3600);
        self::fixture("INSERT INTO 202_google SET click_id=161, gclid='Cj0KCQ-test', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_content_id=0");
        $original = $this->record(161, 'ORIGINAL', 'shopify');
        $at = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 15, $at)['sent']);
        self::assertSame('ORIGINAL', $this->uploads()[0]['orderId']);
        $this->requests = [];
        return [$id, $original, $at + GoogleAdsDestination::ADJUSTMENT_HOLD + 60, new MysqlConversionRepository(new Connection(self::$db))];
    }

    private function assertUpdatedOrder(int $id, int $at, int $expected): void
    {
        self::fixture("UPDATE 202_destination_deliveries SET created_at=$at-1 WHERE destination_id=$id AND status='pending'");
        $this->worker()->sendDue(10, 15, $at);
        self::assertSame([], $this->uploads());
        $changes = $this->adjustments();
        self::assertCount(1, $changes, json_encode(self::corrections($id), JSON_THROW_ON_ERROR));
        self::assertSame('ORIGINAL', $changes[0]['orderId']);
        self::assertSame('RESTATEMENT', $changes[0]['adjustmentType']);
        self::assertSame($expected, $changes[0]['restatementValue']['adjustedValue']);
    }

    public function testGoogleLateReplacementAfterRevenueImportUsesOriginalOrder(): void
    {
        [$id, , $at, $repo] = $this->uploadedReplacementFixture();
        $csv = fopen('php://memory', 'r+');
        self::assertIsResource($csv);
        try {
            fwrite($csv, "subid,amount\n161,40\n");
            rewind($csv);
            $report = (new RevenueUploadImporter(new Connection(self::$db), $repo))->import(1, 'revenue.csv', $csv, 0, 1);
        } finally {
            fclose($csv);
        }
        self::assertSame(1, $report['recorded']);
        $this->assertUpdatedOrder($id, $at, 40);
        $repo->record(1, ['click_id' => 161, 'transaction_id' => 'LATEST', 'source' => 'shopify', 'payout' => '65'], MatchMethod::CLICK_ID);
        $this->assertUpdatedOrder($id, $at + 120, 65);
    }

    public function testGoogleAdjustedSaleKeepsOrderAfterTheOriginalIsDeleted(): void
    {
        [$id, $original, $at, $repo] = $this->uploadedReplacementFixture();
        $repo->record(1, ['click_id' => 161, 'transaction_id' => 'NEW', 'source' => 'shopify', 'payout' => '40'], MatchMethod::CLICK_ID);
        $this->assertUpdatedOrder($id, $at, 40);
        $repo->softDelete($original, 1);
        self::fixture("UPDATE 202_destination_deliveries SET created_at=" . ($at + 1) . " WHERE destination_id=$id AND status='pending'");
        $this->worker()->sendDue(10, 15, $at + 60);
        foreach ($this->adjustments() as $adjustment) {
            self::assertSame(40, $adjustment['restatementValue']['adjustedValue'] ?? null);
        }
        $this->refund(161, 'NEW', '-5');
        $this->assertUpdatedOrder($id, $at + 120, 35);
    }

    public function testGoogleNewProviderReplacesUnderItsOwnReceipt(): void
    {
        [$id, , $at, $repo] = $this->uploadedReplacementFixture();
        $repo->record(1, ['click_id' => 161, 'transaction_id' => 'SECOND-PROVIDER', 'source' => 'zaxaa', 'payout' => '40'], MatchMethod::CLICK_ID);
        self::fixture("UPDATE 202_destination_deliveries SET created_at=$at-1 WHERE destination_id=$id AND status='pending'");
        $this->worker()->sendDue(10, 15, $at);
        self::assertSame(['SECOND-PROVIDER' => 40], array_column($this->uploads(), 'conversionValue', 'orderId'));
        self::assertSame(['ORIGINAL' => 'RETRACTION'], array_column($this->adjustments(), 'adjustmentType', 'orderId'));
    }

    public function testGoogleReplacementBeforeTheFirstWorkerUsesItsOwnProviderReceipt(): void
    {
        $this->campaign(32, null, 'replace');
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, time());
        $this->click(163, 32, time: time() - 7 * 3600);
        self::fixture("INSERT INTO 202_google SET click_id=163, gclid='Cj0KCQ-test', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_term_id=0, utm_content_id=0");
        $this->record(163, 'OLDER', 'shopify');
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $repo->record(1, ['click_id' => 163, 'transaction_id' => 'CURRENT', 'source' => 'zaxaa', 'payout' => '40'], MatchMethod::CLICK_ID);
        $uploaded = time();
        self::assertSame(1, $this->worker()->sendDue(10, 15, $uploaded)['sent']);
        self::assertSame(['cancelled', 'sent'], array_column(self::deliveries($id), 'status'));
        self::assertSame(['CURRENT' => 40], array_column($this->uploads(), 'conversionValue', 'orderId'));

        $repo->record(1, ['click_id' => 163, 'transaction_id' => 'CURRENT', 'source' => 'zaxaa', 'payout' => '-7', 'reversal' => true], MatchMethod::CLICK_ID);
        $this->worker()->sendDue(10, 15, $uploaded + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        self::assertGoogleRestatement('CURRENT', 33, $this->adjustments());
    }

    public function testGoogleRefundUsesTheOrderAnEarlierWorkerActuallyUploaded(): void
    {
        [$id, , $at, $repo] = $this->uploadedReplacementFixture();
        $winner = $repo->record(1, ['click_id' => 161, 'transaction_id' => 'CURRENT', 'source' => 'zaxaa', 'payout' => '40'], MatchMethod::CLICK_ID)['convId'];
        $this->worker()->sendDue(10, 15, $at);
        self::assertSame(['CURRENT' => 40], array_column($this->uploads(), 'conversionValue', 'orderId'));

        // A stored pre-fix delivery may identify this sale by the ID it inherited.
        self::fixture("UPDATE 202_destination_deliveries SET summary=JSON_SET(summary, '$.order_id', 'INHERITED')
            WHERE destination_id=$id AND conv_id=$winner AND kind='conversion'");
        $this->requests = [];
        $repo->record(1, ['click_id' => 161, 'transaction_id' => 'CURRENT', 'source' => 'zaxaa', 'payout' => '-7', 'reversal' => true], MatchMethod::CLICK_ID);
        $this->worker()->sendDue(10, 15, $at + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        self::assertGoogleRestatement('INHERITED', 33, $this->adjustments());
    }

    public function testGoogleCoalescesSameSecondReplacementButKeepsLaterRefunds(): void
    {
        [$id, , $at, $repo] = $this->uploadedReplacementFixture();
        $repo->record(1, ['click_id' => 161, 'transaction_id' => 'REPLACEMENT', 'source' => 'shopify', 'payout' => '40'], MatchMethod::CLICK_ID);
        self::fixture("UPDATE 202_destination_deliveries SET created_at=$at WHERE destination_id=$id AND status='pending'");
        $this->worker()->sendDue(10, 15, $at);
        self::assertGoogleRestatement('ORIGINAL', 40, $this->adjustments());
        self::assertSame(['cancelled'], array_column(self::corrections($id), 'status'));

        // Each refund is genuinely new, although all three rows were queued in the send's second.
        $this->refund(161, 'REPLACEMENT', '-4', 'R1');
        $this->refund(161, 'REPLACEMENT', '-3', 'R2');
        self::fixture("UPDATE 202_destination_deliveries SET created_at=$at WHERE destination_id=$id AND status='pending'");
        $this->answers = [['status' => 200, 'body' => '{"partialFailureError":{"code":3,"message":"Same second","details":[{"errors":[{"errorCode":{"conversionAdjustmentUploadError":"RESTATEMENT_ALREADY_EXISTS"}}]}]},"results":[{}]}']];
        self::assertSame(1, $this->worker()->sendDue(10, 15, $at)['retrying']);
        self::assertGoogleRestatement('ORIGINAL', 33, $this->adjustments());
        self::assertSame(1, $this->worker()->sendDue(10, 15, $at + 60)['sent']);
        self::assertGoogleRestatement('ORIGINAL', 33, $this->adjustments());
        self::assertSame(['cancelled', 'cancelled', 'sent'], array_column(self::corrections($id), 'status'));
    }

    public function testCountedGoogleZeroIsUploadedFreshButWithheldAsATerminalRestatement(): void
    {
        [$id, , $at, $repo] = $this->uploadedReplacementFixture();
        $repo->record(1, ['click_id' => 161, 'transaction_id' => 'COUNTS-AT-ZERO', 'source' => 'shopify', 'payout' => '0'], MatchMethod::CLICK_ID);
        self::fixture("UPDATE 202_destination_deliveries SET created_at=$at WHERE destination_id=$id AND status='pending'");
        $this->worker()->sendDue(10, 15, $at);
        self::assertSame([], $this->uploads());
        self::assertSame([], $this->adjustments());
        self::assertSame(['sent', 'withheld'], array_column(self::deliveries($id), 'status'));
        self::assertSame(['withheld'], array_column(self::corrections($id), 'status'));
        self::assertStringContainsString('the conversion still counts at zero', (string) self::corrections($id)[0]['last_error']);

        $repo->record(1, ['click_id' => 161, 'transaction_id' => 'VALUE-RESTORED', 'source' => 'shopify', 'payout' => '25'], MatchMethod::CLICK_ID);
        $this->worker()->sendDue(10, 15, $at + 60);
        self::assertGoogleRestatement('ORIGINAL', 25, $this->adjustments());

        $this->adsClick(164, time() - 7 * 3600);
        $repo->record(1, ['click_id' => 164, 'transaction_id' => 'FRESH-ZERO', 'source' => 'shopify', 'payout' => '0'], MatchMethod::CLICK_ID);
        $this->worker()->sendDue(10, 15, $at + 120);
        self::assertSame(['FRESH-ZERO' => 0], array_column($this->uploads(), 'conversionValue', 'orderId'));
    }

    /** @param list<array<string, mixed>> $adjustments */
    private static function assertGoogleRestatement(string $order, int $value, array $adjustments): void
    {
        self::assertCount(1, $adjustments);
        self::assertSame(['RESTATEMENT', $order, ['adjustedValue' => $value, 'currencyCode' => 'USD']],
            [$adjustments[0]['adjustmentType'], $adjustments[0]['orderId'], $adjustments[0]['restatementValue']]);
    }

    /** Use the real retirement and revival writers with a click locked by the caller. */
    private function changeGoalState(int $sale, bool $revive): void
    {
        $conn = new Connection(self::$db);
        $repo = new MysqlConversionRepository($conn);
        $key = (string) self::$db->query("SELECT dedupe_key FROM 202_conversion_logs WHERE conv_id=$sale")->fetch_row()[0];
        (new MysqlConversionLedger($conn))->clickTransaction(152, 1, static function () use ($repo, $sale, $revive, $key): void {
            if ($revive) {
                $repo->reviveGoalRowInTransaction($sale, 1, 152, $key);
            } else {
                $repo->retireGoalRowInTransaction($sale, 1, SupersededReason::REPLAY);
            }
        });
    }

    public function testGoalRevivedDuringGoogleRetractionNeedsManualReconciliation(): void
    {
        $now = time();
        $id = $this->sentSale(152, 'ORD-152', $now);
        $sale = (int) self::$db->query("SELECT conv_id FROM 202_conversion_logs WHERE click_id=152")->fetch_row()[0];
        self::fixture("UPDATE 202_conversion_logs SET source='goal' WHERE conv_id=$sale");
        $this->changeGoalState($sale, false);
        $this->duringUpload = fn() => $this->changeGoalState($sale, true);
        $at = $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60;
        $run = $this->worker()->sendDue(10, 15, $at);
        self::assertNull($this->duringUpload);
        self::assertSame(['RETRACTION'], array_column($this->adjustments(), 'adjustmentType'));
        $row = self::corrections($id)[0];
        self::assertSame('withheld', $row['status']);
        self::assertStringContainsString('reconcile', $row['last_error']);
        self::assertSame(1, $run['withheld']);
        $this->worker()->sendDue(10, 15, $at + 3600);
        self::assertSame([], $this->adjustments());
    }

    public function testGoalRetiredDuringGoogleCorrectionQueuesRetraction(): void
    {
        $now = time();
        $id = $this->sentSale(152, 'ORD-152', $now);
        $sale = (int) self::$db->query("SELECT conv_id FROM 202_conversion_logs WHERE click_id=152")->fetch_row()[0];
        self::fixture("UPDATE 202_conversion_logs SET source='goal' WHERE conv_id=$sale");
        $this->changeGoalState($sale, false);
        $this->changeGoalState($sale, true);
        $this->duringUpload = fn() => $this->changeGoalState($sale, false);
        $at = $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60;
        $this->worker()->sendDue(10, 15, $at);
        self::assertNull($this->duringUpload);
        self::assertSame(['RESTATEMENT'], array_column($this->adjustments(), 'adjustmentType'));
        self::assertSame(['pending'], array_column(self::corrections($id), 'status'));
        $this->worker()->sendDue(10, 15, $at + 3600);
        self::assertSame(['RETRACTION'], array_column($this->adjustments(), 'adjustmentType'));
        self::assertSame(['sent'], array_column(self::corrections($id), 'status'));
    }

    public function testGoogleDeletionDuringUploadSchedulesOneRetraction(): void
    {
        $this->duringUpload = static function (): void {
            $other = new \mysqli((string) getenv('P202_TEST_DB_HOST'), (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''), (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306));
            try {
                $sale = (int) $other->query('SELECT conv_id FROM 202_conversion_logs WHERE click_id=161 AND user_id=1')->fetch_row()[0];
                (new MysqlConversionRepository(new Connection($other)))->softDelete($sale, 1);
            } finally {
                $other->close();
            }
        };
        [, , $at] = $this->uploadedReplacementFixture();
        self::assertNull($this->duringUpload);
        $this->worker()->sendDue(10, 15, $at);
        $changes = $this->adjustments();
        self::assertCount(1, $changes);
        self::assertSame('RETRACTION', $changes[0]['adjustmentType']);
        self::assertSame('ORIGINAL', $changes[0]['orderId']);
        $this->worker()->sendDue(10, 15, $at + 3600);
        self::assertSame([], $this->adjustments());
    }

    public function testGoogleRechecksTheWinningMatchAtAdjustmentHandoff(): void
    {
        $now = time();
        $this->campaign(32, null, 'replace');
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, $now);
        $this->click(160, 32, time: $now - 7 * 3600);
        self::fixture("INSERT INTO 202_google SET click_id=160, gclid='Cj0KCQ-test', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_content_id=0");
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $repo->record(1, ['click_id' => 160, 'payout' => '10', 'transaction_id' => 'ORIGINAL'], MatchMethod::CLICK_ID);
        $uploadedAt = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 15, $uploadedAt)['sent']);
        $this->requests = [];
        $repo->record(1, ['click_id' => 160, 'payout' => '20', 'transaction_id' => 'NAMED'], MatchMethod::CLICK_ID);
        self::fixture('UPDATE 202_destination_deliveries SET created_at=' . ($uploadedAt + 1) . " WHERE destination_id=$id AND kind='correction'");

        // The named correction has been built when OAuth runs. Another writer
        // replaces it before transport starts, so the final lock must recheck.
        $this->beforeOAuth = static function () use ($repo): void {
            $repo->record(1, [
                'click_id' => 160, 'payout' => '40', 'transaction_id' => 'GUESSED', 'source' => 'pixel',
            ], MatchMethod::SAME_IP);
        };
        $result = $this->worker()->sendDue(10, 15, $uploadedAt + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        self::assertNull($this->beforeOAuth, 'the named correction reached the OAuth preflight');
        self::assertGreaterThan(0, $result['withheld']);
        self::assertSame([], $this->uploads());
        self::assertSame([], $this->adjustments());
    }

    public function testARefundOfASaleNeverSentIsNotSent(): void
    {
        $now = time();
        $id = $this->destination();
        $this->store()->authorise(1, $id, self::REFRESH, $now);
        $this->adsClick(154, $now - 7 * 3600, '');
        $this->record(154, 'ORD-154', 'shopify');
        $this->refund(154, 'ORD-154', '-4.90');
        $now = time(); // Sample after enqueue so a second boundary cannot leave the delivery in the future.
        $this->worker()->sendDue(10, 15, $now);
        self::assertSame('withheld', self::deliveries($id)[0]['status'], 'no Google click id');
        $this->worker()->sendDue(10, 15, $now + GoogleAdsDestination::ADJUSTMENT_HOLD + 60);
        self::assertSame([], $this->adjustments());
        $rows = self::corrections($id);
        self::assertSame('cancelled', $rows[0]['status']);
        self::assertStringContainsString('was not sent to Google Ads', (string) $rows[0]['last_error']);
    }

    private const SERVER = ['HTTP_HOST' => 'track.example', 'HTTPS' => 'on', 'SERVER_PORT' => '443', 'REQUEST_URI' => '/tracking202/setup/destination-oauth.php'];

    /** @var list<array{url: string, body: string}> the token endpoint's requests */
    private array $tokenRequests = [];

    /** The callback, with Google's token endpoint answering $answer. */
    private function connectCallback(array $answer = ['status' => 200, 'body' => '{"access_token":"ya29.x","refresh_token":"1//0newGrant-abc","expires_in":3599}']): GoogleAdsOAuthCallback
    {
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
        $transport = function (array $options) use ($answer): array {
            $this->tokenRequests[] = ['url' => (string) $options[CURLOPT_URL], 'body' => (string) $options[CURLOPT_POSTFIELDS]];

            return $answer + ['error' => null, 'primary_ip' => '203.0.113.10', 'location' => null];
        };

        return new GoogleAdsOAuthCallback($this->store(), new GoogleAdsOAuth(new WebhookSender($guard, $transport)));
    }

    public function testTheCallbackStoresTheGrantForTheDestinationItsStateNames(): void
    {
        $id = $this->destination();
        $now = time();
        $this->adsClick(150, $now - 7 * 3600);
        $this->record(150, 'ORD-150');
        $this->worker()->sendDue(10, 15, $now);
        self::assertSame('pending', self::deliveries($id)[0]['status'], 'not connected: the conversion waits');
        self::assertGreaterThan($now, (int) self::deliveries($id)[0]['next_attempt_at']);

        $state = GoogleAdsOAuth::state(1, $id, $now, $this->store()->stateKey());
        $outcome = $this->connectCallback()->handle(1, ['state' => $state, 'code' => '4/0consentCode'], self::SERVER, $now);

        self::assertSame(['ok' => true, 'text' => 'Google Ads is connected.', 'destination_id' => $id], $outcome);
        self::assertSame('ready', $this->store()->get(1, $id)['status']);
        self::assertSame('1//0newGrant-abc', $this->store()->forSending(1, $id)['credentials']['refresh_token']);
        self::assertSame((string) $now, self::deliveries($id)[0]['next_attempt_at'], 'connecting makes the waiting conversion due now');
        self::assertCount(1, $this->tokenRequests);
        self::assertSame(GoogleAdsOAuth::TOKEN_URL, $this->tokenRequests[0]['url']);
        parse_str($this->tokenRequests[0]['body'], $form);
        self::assertSame([
            'grant_type' => 'authorization_code', 'code' => '4/0consentCode', 'client_id' => self::CREDENTIALS['oauth_client_id'],
            'client_secret' => self::CREDENTIALS['oauth_client_secret'], 'redirect_uri' => GoogleAdsOAuth::redirectUri(self::SERVER),
        ], $form, 'the code is traded with the destination\'s own client, for the redirect URI Google was given');
    }

    public function testTheCallbackRefusesAStateItDidNotSignForThisUserInTime(): void
    {
        $id = $this->destination();
        $theirs = $this->destination(user: 2);
        $now = time();
        $key = $this->store()->stateKey();
        $signed = GoogleAdsOAuth::state(1, $id, $now, $key);
        $cases = [
            // [user, query, now, the sentence's words, the destination it names]
            'forged' => [1, ['state' => substr($signed, 0, -4) . 'abcd', 'code' => 'c'], $now, 'did not sign', 0],
            'not ours' => [1, ['state' => 'v1.1.' . $id . '.' . ($now + 600) . '.00.x', 'code' => 'c'], $now, 'did not sign', 0],
            'garbage' => [1, ['state' => 'nonsense', 'code' => 'c'], $now, 'did not make', 0],
            'another user' => [2, ['state' => $signed, 'code' => 'c'], $now, 'another user', 0],
            'expired' => [1, ['state' => $signed, 'code' => 'c'], $now + GoogleAdsOAuth::STATE_SECONDS + 1, 'expired', 0],
            'consent refused' => [1, ['state' => $signed, 'error' => 'access_denied'], $now, 'not allowed', $id],
            'no code' => [1, ['state' => $signed], $now, 'without a code', $id],
            'another user\'s destination' => [1, ['state' => GoogleAdsOAuth::state(1, $theirs, $now, $key), 'code' => 'c'], $now, 'not one of yours', 0],
        ];
        foreach ($cases as $name => [$user, $query, $at, $words, $named]) {
            $outcome = $this->connectCallback()->handle($user, $query, self::SERVER, $at);
            self::assertFalse($outcome['ok'], $name);
            self::assertStringContainsString($words, $outcome['text'], $name);
            self::assertSame($named, $outcome['destination_id'], $name);
        }
        self::assertSame([], $this->tokenRequests, 'no code is traded for a refused state');
        self::assertSame('needs_authorisation', $this->store()->get(1, $id)['status']);
        self::assertSame('needs_authorisation', $this->store()->get(2, $theirs)['status']);
    }

    public function testTheCallbackSaysWhyGoogleGaveNoGrant(): void
    {
        $id = $this->destination();
        $state = GoogleAdsOAuth::state(1, $id, time(), $this->store()->stateKey());
        $none = $this->connectCallback(['status' => 200, 'body' => '{"access_token":"ya29.x","expires_in":3599}'])->handle(1, ['state' => $state, 'code' => 'c'], self::SERVER, time());
        self::assertSame([false, $id], [$none['ok'], $none['destination_id']]);
        self::assertStringContainsString('no refresh token', $none['text']);

        $bad = $this->connectCallback(['status' => 400, 'body' => '{"error":"invalid_grant","error_description":"Bad Request ' . self::CREDENTIALS['oauth_client_secret'] . '"}'])
            ->handle(1, ['state' => $state, 'code' => 'c'], self::SERVER, time());
        self::assertFalse($bad['ok']);
        self::assertStringContainsString('invalid_grant', $bad['text']);
        self::assertStringNotContainsString(self::CREDENTIALS['oauth_client_secret'], $bad['text'], 'the client secret is never shown back');
        self::assertSame('needs_authorisation', $this->store()->get(1, $id)['status']);
    }

    public function testOauthStartGivesAConsentLinkWhoseStateTheCallbackAccepts(): void
    {
        $id = $this->destination();
        $theirs = $this->destination(user: 2);
        $controller = new \Api\V3\Controllers\DestinationsController(self::$db, 1);
        $started = $controller->oauthStart($id, self::SERVER)['data'];

        self::assertStringStartsWith(GoogleAdsOAuth::AUTH_URL . '?', $started['authorisation_url']);
        parse_str((string) parse_url($started['authorisation_url'], PHP_URL_QUERY), $query);
        self::assertSame(self::CREDENTIALS['oauth_client_id'], $query['client_id']);
        self::assertSame(GoogleAdsOAuth::redirectUri(self::SERVER), $query['redirect_uri']);
        self::assertSame($query['redirect_uri'], $started['redirect_uri']);
        self::assertSame(['offline', 'consent', GoogleAdsOAuth::SCOPE], [$query['access_type'], $query['prompt'], $query['scope']]);
        self::assertSame($id, GoogleAdsOAuth::verifyState((string) $query['state'], 1, time(), $this->store()->stateKey()), 'the state names this user and destination');
        self::assertTrue($this->connectCallback()->handle(1, ['state' => $query['state'], 'code' => 'c'], self::SERVER, time())['ok']);

        try {
            $controller->oauthStart($theirs, self::SERVER);
            self::fail('another account\'s destination was started');
        } catch (\Api\V3\Exception\NotFoundException) {
        }
    }
    /** A Google answering with two accounts under a manager and three conversion actions, in its REST shapes. */
    private function google(): \Prosper202\Destinations\GoogleAdsAccounts
    {
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
        $search = static fn (string $key, array $rows): string => (string) json_encode(['results' => array_map(static fn (array $r): array => [$key => $r], $rows)]);
        $transport = function (array $options) use ($search): array {
            $url = (string) $options[CURLOPT_URL];
            $this->requests[] = ['url' => $url, 'body' => (string) ($options[CURLOPT_POSTFIELDS] ?? '')];
            $query = (string) ($options[CURLOPT_POSTFIELDS] ?? '');
            $body = match (true) {
                str_contains($url, 'oauth2') => '{"access_token":"ya29.a","expires_in":3599}',
                str_contains($url, 'listAccessibleCustomers') => '{"resourceNames":["customers/1112223333"]}',
                str_contains($query, 'customer_client') => $search('customerClient', [
                    ['id' => '1112223333', 'descriptiveName' => 'Northwind Agency', 'manager' => true, 'level' => '0'],
                    ['id' => '4445556666', 'descriptiveName' => 'Online Store', 'currencyCode' => 'USD', 'manager' => false, 'level' => '1'],
                    ['id' => '5556667777', 'descriptiveName' => 'Demo Store', 'currencyCode' => 'GBP', 'manager' => false, 'level' => '1'],
                ]),
                str_contains($url, 'customers/5556667777/') => $search('conversionAction', [
                    ['id' => '700', 'name' => 'Demo request', 'type' => 'UPLOAD_CLICKS', 'ownerCustomer' => 'customers/5556667777'],
                ]),
                default => $search('conversionAction', [
                    ['id' => '987654', 'name' => 'Purchase', 'type' => 'UPLOAD_CLICKS', 'ownerCustomer' => 'customers/4445556666'],
                    ['id' => '55', 'name' => 'Sign-up', 'type' => 'UPLOAD_CLICKS', 'ownerCustomer' => 'customers/1112223333'],
                    ['id' => '111', 'name' => 'Website purchase', 'type' => 'WEBPAGE'],
                ]),
            };

            return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => $body];
        };

        return new \Prosper202\Destinations\GoogleAdsAccounts(new WebhookSender($guard, $transport));
    }

    public function testTheApiListsAccountsAndActionsAndPicksThemByName(): void
    {
        $id = (int) $this->store()->create(1, GoogleAdsDestination::TYPE, 'Search', [], self::CREDENTIALS, time())['destination_id'];
        $theirs = $this->destination(user: 2);
        $api = new \Api\V3\Controllers\DestinationsController(self::$db, 1, $this->google());
        $refused = static function (callable $call): array {
            try {
                $call();
            } catch (\Api\V3\Exception\ValidationException $e) {
                return $e->getFieldErrors();
            }
            self::fail('not refused');
        };

        // Not connected: nothing is asked of Google, and the answer says what to do.
        self::assertStringContainsString('not connected yet', $refused(fn () => $api->googleAdsAccounts($id))['status']);
        self::assertStringContainsString('not connected yet', $refused(fn () => $api->googleAdsPick($id, []))['status']);
        self::assertSame([], $this->requests);
        self::assertTrue($this->store()->authorise(1, $id, self::REFRESH, time()));
        $this->store()->authorise(2, $theirs, self::REFRESH, time());

        $accounts = $api->googleAdsAccounts($id)['data'];
        self::assertSame([], $accounts['notes']);
        self::assertSame([
            ['customer_id' => '5556667777', 'login_customer_id' => '1112223333', 'name' => 'Demo Store', 'currency' => 'GBP', 'via' => 'Northwind Agency'],
            ['customer_id' => '4445556666', 'login_customer_id' => '1112223333', 'name' => 'Online Store', 'currency' => 'USD', 'via' => 'Northwind Agency'],
        ], $accounts['accounts']);

        // No account yet: the actions of one are asked for by its ID.
        self::assertArrayHasKey('customer_id', $refused(fn () => $api->googleAdsConversionActions($id, [])));
        self::assertArrayHasKey('customer_id', $refused(fn () => $api->googleAdsConversionActions($id, ['login_customer_id' => '1112223333'])));
        self::assertArrayHasKey('customer_id', $refused(fn () => $api->googleAdsConversionActions($id, ['customer_id' => '12abc'])));
        self::assertArrayHasKey('account', $refused(fn () => $api->googleAdsConversionActions($id, ['account' => 'Online Store'])));
        $actions = $api->googleAdsConversionActions($id, ['customer_id' => '444-555-6666', 'login_customer_id' => '1112223333'])['data'];
        self::assertSame(['4445556666', '1112223333', 1], [$actions['customer_id'], $actions['login_customer_id'], $actions['others']]);
        self::assertSame(
            [['value' => '987654', 'id' => '987654', 'name' => 'Purchase', 'owner' => null], ['value' => 'customers/1112223333/conversionActions/55', 'id' => '55', 'name' => 'Sign-up', 'owner' => '1112223333']],
            $actions['actions']
        );

        // Two accounts: one has to be named, and the refusal lists them. A body key nobody reads is refused.
        $which = $refused(fn () => $api->googleAdsPick($id, []))['account'];
        self::assertStringContainsString('Demo Store (555-666-7777), Online Store (444-555-6666)', $which);
        self::assertStringContainsString('No Google Ads account is named', $refused(fn () => $api->googleAdsPick($id, ['account' => 'Online']))['account']);
        self::assertArrayHasKey('customer_id', $refused(fn () => $api->googleAdsPick($id, ['customer_id' => '4445556666'])));
        self::assertArrayHasKey('account', $refused(fn () => $api->googleAdsPick($id, ['account' => 4445556666])));
        // The account by name, case ignored; it has two actions, so one has to be named too.
        self::assertStringContainsString('Purchase (987654), Sign-up (55)', $refused(fn () => $api->googleAdsPick($id, ['account' => 'online store']))['conversion_action']);
        self::assertSame('needs_account', $this->store()->get(1, $id)['status'], 'a refused pick saves nothing');

        $picked = $api->googleAdsPick($id, ['account' => 'online store', 'conversion_action' => 'Purchase'])['data'];
        self::assertSame('ready', $picked['status']);
        self::assertSame([
            'google_api' => 'google_ads', 'customer_id' => '4445556666', 'login_customer_id' => '1112223333', 'conversion_action' => '987654',
            'labels' => ['customer' => ['id' => '4445556666', 'name' => 'Online Store'], 'conversion_action' => ['id' => '987654', 'name' => 'Purchase']],
            'campaign_ids' => [], 'send_user_data' => false, 'consent' => [],
        ], (array) $picked['settings']);

        // The action alone, by ID: the account is kept, without asking Google for accounts again.
        $this->requests = [];
        $changed = (array) $api->googleAdsPick($id, ['conversion_action' => '55'])['data']['settings'];
        self::assertSame(['customers/1112223333/conversionActions/55', 'Sign-up', 'Online Store'], [$changed['conversion_action'], $changed['labels']['conversion_action']['name'], $changed['labels']['customer']['name']]);
        self::assertSame([], array_filter($this->requests, static fn (array $r): bool => str_contains($r['url'], 'listAccessibleCustomers')));
        // The actions of the destination's own account need no parameter now.
        self::assertSame('4445556666', $api->googleAdsConversionActions($id, [])['data']['customer_id']);

        // Another account by its dashed ID: its only action is taken, and the old account's names go.
        $moved = (array) $api->googleAdsPick($id, ['account' => '555-666-7777'])['data']['settings'];
        self::assertSame(
            ['5556667777', '700', ['customer' => ['id' => '5556667777', 'name' => 'Demo Store'], 'conversion_action' => ['id' => '700', 'name' => 'Demo request']]],
            [$moved['customer_id'], $moved['conversion_action'], $moved['labels']]
        );
        // An ID typed over it (the CLI's flags, the API) drops the name that no longer names it.
        $typed = (array) $this->store()->update(1, $id, ['settings' => ['conversion_action' => '701'] + $moved], time())['settings'];
        self::assertSame(['customer' => ['id' => '5556667777', 'name' => 'Demo Store']], $typed['labels']);

        // Another account's destination is not there.
        foreach ([fn () => $api->googleAdsAccounts($theirs), fn () => $api->googleAdsConversionActions($theirs, []), fn () => $api->googleAdsPick($theirs, ['account' => 'Online Store'])] as $call) {
            try {
                $call();
                self::fail('another account\'s destination was read');
            } catch (\Api\V3\Exception\NotFoundException) {
            }
        }
        self::assertSame('1234567890', ((array) $this->store()->get(2, $theirs)['settings'])['customer_id']);
    }
}
