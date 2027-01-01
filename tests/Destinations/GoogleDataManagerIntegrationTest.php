<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Database\Tables\ConversionTables;
use Prosper202\Delivery\RetryPolicy;
use Prosper202\Destinations\DestinationInputException;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\DestinationVerdicts;
use Prosper202\Destinations\GoogleAdsDestination;
use Prosper202\Destinations\GoogleAdsOAuth;
use Prosper202\Destinations\GoogleAdsOAuthCallback;
use Prosper202\Destinations\GoogleDataManager;
use Tests\Apps\Android\AndroidDatabase;

/**
 * A Google Ads destination that sends through the Data Manager API, against
 * a real server: a sale is sent, Google's verdict is asked for later and
 * decides what the log says, and a refund waits for it. The transport is
 * stubbed (no network).
 *
 * @group integration
 */
final class GoogleDataManagerIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    private const CREDENTIALS = ['oauth_client_id' => '1234-abcd.apps.googleusercontent.com', 'oauth_client_secret' => 'GOCSPX-clientSecret99'];
    private const REFRESH = '1//0refreshTokenValue-xyz';
    private const SCOPES = GoogleAdsOAuth::SCOPE . ' ' . GoogleDataManager::SCOPE;
    private const SERVER = ['HTTP_HOST' => 'track.example.com', 'HTTPS' => 'on', 'DOCUMENT_ROOT' => '/nonexistent'];

    /** @var list<array<string, mixed>> the events sent, in order */
    private array $events = [];
    /** @var list<string> the request ids asked about, in order */
    private array $asked = [];
    /** @var list<string> every other address requested, OAuth's left out */
    private array $others = [];
    /** @var array<string, array{0: string, 1?: list<string>}|int> what Google says of a request id (an int: that status); SUCCESS when not listed */
    private array $verdicts = [];
    private ?\Closure $beforeOAuth = null;
    private ?\Closure $beforeIngest = null;
    /** @var array{0: int, 1: string|null}|null what Google answers every event with in place of taking it: a status and a Retry-After */
    private ?array $ingestRefusal = null;
    private int $refused = 0;
    /** OAuth's answer when it gives no token */
    private ?int $oauthRefusal = null;
    private int $tokensAsked = 0;

    protected function setUp(): void
    {
        $this->databaseSetUp();
        foreach (['202_destinations', '202_destination_deliveries', '202_destination_verdicts', '202_customers', '202_google', '202_consent_records'] as $t) {
            self::fixture('TRUNCATE TABLE ' . $t);
        }
        self::fixture('DELETE FROM 202_users WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users SET user_id=1, user_name='store-owner', user_email='owner@example.com', user_active=1, user_deleted=0, user_timezone='America/New_York'");
        self::fixture("INSERT INTO 202_users SET user_id=2, user_name='saas-owner', user_email='saas@example.com', user_active=1, user_deleted=0");
        self::fixture('DELETE FROM 202_users_pref WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, user_pref_privacy='disabled', user_account_currency='USD'");
        self::fixture("INSERT INTO 202_users_pref SET user_id=2, user_pref_privacy='disabled', user_account_currency='USD'");
        $this->campaign(31, null);
        $this->events = $this->asked = $this->others = $this->verdicts = [];
        $this->beforeOAuth = $this->beforeIngest = $this->ingestRefusal = $this->oauthRefusal = null;
        $this->refused = $this->tokensAsked = 0;
    }

    private function store(): DestinationStore
    {
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
        $transport = function (array $options): array {
            $url = (string) $options[CURLOPT_URL];
            $answer = ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null];
            if (str_contains($url, 'oauth2')) {
                $before = $this->beforeOAuth;
                $this->beforeOAuth = null;
                $before === null ?: $before();
                $this->tokensAsked++;
                if ($this->oauthRefusal !== null) {
                    return ['status' => $this->oauthRefusal, 'body' => '{"error":"invalid_grant","error_description":"Token has been expired or revoked."}'] + $answer;
                }

                return $answer + ['body' => '{"access_token":"ya29.a","expires_in":3599}'];
            }
            if ($url === GoogleDataManager::INGEST_URL && $this->ingestRefusal !== null) {
                $this->refused++;

                return ['status' => $this->ingestRefusal[0], 'body' => '{"error":{"message":"slow down"}}', 'retry_after' => $this->ingestRefusal[1]] + $answer;
            }
            if ($url === GoogleDataManager::INGEST_URL) {
                $before = $this->beforeIngest;
                $this->beforeIngest = null;
                $before === null ?: $before();
                $this->events[] = json_decode((string) $options[CURLOPT_POSTFIELDS], true)['events'][0];

                return $answer + ['body' => '{"requestId":"req-' . count($this->events) . '"}'];
            }
            if (str_starts_with($url, GoogleDataManager::STATUS_URL)) {
                $id = rawurldecode(substr($url, strlen(GoogleDataManager::STATUS_URL)));
                $this->asked[] = $id;
                $said = $this->verdicts[$id] ?? ['SUCCESS'];
                if (is_int($said)) {
                    return ['status' => $said, 'body' => '{"error":{"message":"not now"}}'] + $answer;
                }
                $errors = array_map(static fn (string $r): array => ['recordCount' => '1', 'reason' => 'PROCESSING_ERROR_REASON_' . $r], $said[1] ?? []);

                return $answer + ['body' => (string) json_encode(['requestStatusPerDestination' => [['requestStatus' => $said[0], 'errorInfo' => ['errorCounts' => $errors]]]])];
            }
            $this->others[] = $url;

            return $answer + ['body' => '{"results":[{}]}'];
        };

        return new DestinationStore(new Connection(self::$db), [GoogleAdsDestination::TYPE => new GoogleAdsDestination(new WebhookSender($guard, $transport))]);
    }

    private function send(int $now, bool $mayBeEuropean = false): array
    {
        return (new DestinationQueue(new Connection(self::$db), $this->store(), static fn (string $ip): bool => $mayBeEuropean))->sendDue(10, 15, $now);
    }

    private function check(int $now): array
    {
        return (new DestinationVerdicts(new Connection(self::$db), $this->store()))->checkDue(10, 15, $now);
    }

    /** @param array<string, mixed> $settings */
    private function destination(array $settings = [], int $user = 1): int
    {
        $id = (int) $this->store()->create($user, GoogleAdsDestination::TYPE, 'Search', $settings + ['customer_id' => '123-456-7890', 'conversion_action' => '987654'], self::CREDENTIALS, time())['destination_id'];
        self::assertTrue($this->store()->authorise($user, $id, self::REFRESH, time(), [GoogleAdsDestination::GRANTED_SCOPE => self::SCOPES]));

        return $id;
    }

    private function adsClick(int $id, int $campaign = 31, string $gclid = 'Cj0KCQ-test'): void
    {
        $this->click($id, $campaign, time: time() - 7 * 3600);
        self::fixture("INSERT INTO 202_google SET click_id=$id, gclid='$gclid', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_term_id=0, utm_content_id=0");
    }

    /** @param array<string, mixed> $more */
    private function record(int $click, string $tx, string $payout = '19.90', array $more = []): int
    {
        return (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, $more + [
            'click_id' => $click, 'payout' => $payout, 'transaction_id' => $tx, 'source' => 'shopify',
        ], MatchMethod::CLICK_ID)['convId'];
    }

    private function refund(int $click, string $tx, string $payout, string $ref = '1'): int
    {
        return $this->record($click, $tx, $payout, ['reversal' => true, 'reversal_ref' => $ref]);
    }

    /** @return array{0: int, 1: int, 2: int} the destination, its delivery's id and when it went, for one sale sent and not decided on */
    private function sale(int $click = 100, string $tx = 'ORD-1'): array
    {
        $id = $this->destination();
        $this->adsClick($click);
        $this->record($click, $tx);
        $now = time() + 1;
        self::assertSame(1, $this->send($now)['sent']);

        return [$id, (int) self::rows('SELECT delivery_id FROM 202_destination_deliveries')[0]['delivery_id'], $now];
    }

    /** @return list<array<string, mixed>> */
    private static function rows(string $sql): array
    {
        return self::$db->query($sql)->fetch_all(MYSQLI_ASSOC);
    }

    /** @return array<string, mixed> */
    private static function delivery(string $kind = 'conversion'): array
    {
        $rows = self::rows("SELECT * FROM 202_destination_deliveries WHERE kind = '$kind' ORDER BY delivery_id DESC LIMIT 1");
        self::assertNotSame([], $rows, 'there is a ' . $kind);

        return $rows[0];
    }

    public function testANewDestinationWithoutADeveloperTokenSendsThroughTheDataManagerApi(): void
    {
        [$id, $delivery, $now] = $this->sale();
        self::assertSame('data_manager', ((array) $this->store()->get(1, $id)['settings'])['google_api']);
        self::assertSame(['ORD-1', ['gclid' => 'Cj0KCQ-test'], 19.9], [$this->events[0]['transactionId'], $this->events[0]['adIdentifiers'], $this->events[0]['conversionValue']]);
        self::assertSame([], $this->others);
        self::assertSame(['sent', GoogleDataManager::ACCEPTED], [self::delivery()['status'], self::delivery()['last_error']]);
        self::assertSame(
            [['delivery_id' => (string) $delivery, 'user_id' => '1', 'destination_id' => (string) $id, 'request_id' => 'req-1', 'accepted_at' => (string) $now, 'check_at' => (string) ($now + 1800), 'checks' => '0']],
            self::rows('SELECT * FROM 202_destination_verdicts')
        );
    }

    public function testADestinationThatStatesNoApiKeepsTheGoogleAdsApi(): void
    {
        $id = $this->destination();
        self::fixture("UPDATE 202_destinations SET settings = JSON_REMOVE(settings, '$.google_api') WHERE destination_id = $id");
        $this->adsClick(100);
        $this->record(100, 'ORD-1');
        $this->send(time() + 1);
        self::assertSame([], $this->events);
        self::assertStringContainsString(':uploadClickConversions', $this->others[0]);
        self::assertSame([], self::rows('SELECT * FROM 202_destination_verdicts'), 'the Google Ads API answers at once');
    }

    public function testADeveloperTokenOrTheSettingChoosesTheApiAndAnEditThatNamesNoneKeepsIt(): void
    {
        $settings = ['customer_id' => '1234567890', 'conversion_action' => '987654'];
        $make = fn (array $over, array $credentials): array => $this->store()->create(1, GoogleAdsDestination::TYPE, 'S', $over + $settings, $credentials + self::CREDENTIALS, time());
        $api = static fn (array $destination): mixed => ((array) $destination['settings'])['google_api'] ?? null;
        self::assertSame('google_ads', $api($make([], ['developer_token' => 'devTOKEN_abc123XYZ'])), 'a script written for the Google Ads API gets it');
        self::assertSame('data_manager', $api($make(['google_api' => 'data_manager'], ['developer_token' => 'devTOKEN_abc123XYZ'])));
        self::assertSame('google_ads', $api($make(['google_api' => 'google_ads'], [])));
        $made = $make([], []);
        $id = (int) $made['destination_id'];
        self::assertSame('data_manager', $api($made));
        self::assertSame('data_manager', $api($this->store()->update(1, $id, ['settings' => $settings], time())));
        self::assertSame('google_ads', $api($this->store()->update(1, $id, ['settings' => ['google_api' => 'google_ads'] + $settings], time())));
        try {
            $make(['google_api' => 'ads'], []);
            self::fail('made with an API that does not exist');
        } catch (DestinationInputException $e) {
            self::assertSame('settings.google_api', $e->field);
        }
    }

    public function testSwitchingAnOlderDestinationAsksForTheNewPermissionAndLosesNothing(): void
    {
        $id = (int) $this->store()->create(1, GoogleAdsDestination::TYPE, 'Search', ['google_api' => 'google_ads', 'customer_id' => '1234567890', 'conversion_action' => '987654'], self::CREDENTIALS, time())['destination_id'];
        $this->store()->authorise(1, $id, self::REFRESH, time());
        self::assertSame('ready', $this->store()->get(1, $id)['status']);
        $this->store()->update(1, $id, ['settings' => ['google_api' => 'data_manager', 'customer_id' => '1234567890', 'conversion_action' => '987654']], time());
        self::assertSame('needs_authorisation', $this->store()->get(1, $id)['status']);

        $this->adsClick(100);
        $this->record(100, 'ORD-1');
        $now = time() + 1;
        self::assertSame(1, $this->send($now)['retrying']);
        self::assertSame(['pending', '0'], [self::delivery()['status'], self::delivery()['attempts']]);

        $callback = function (string $scope) use ($id, $now): array {
            $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
            $oauth = new GoogleAdsOAuth(new WebhookSender($guard, static fn (array $o): array => ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null,
                'body' => (string) json_encode(['access_token' => 'ya29.x', 'refresh_token' => '1//0newGrant-abc', 'scope' => $scope])]));

            return (new GoogleAdsOAuthCallback($this->store(), $oauth))
                ->handle(1, ['state' => GoogleAdsOAuth::state(1, $id, $now, $this->store()->stateKey()), 'code' => '4/0c'], self::SERVER, $now);
        };
        $unticked = $callback(GoogleAdsOAuth::SCOPE);
        self::assertFalse($unticked['ok']);
        self::assertStringContainsString('tick every permission', $unticked['text']);
        self::assertSame(self::REFRESH, $this->store()->forSending(1, $id)['credentials']['refresh_token'], 'the connection it had is kept');

        self::assertTrue($callback(self::SCOPES)['ok']);
        self::assertSame('ready', $this->store()->get(1, $id)['status']);
        self::assertSame(1, $this->send($now + 1)['sent']);
        self::assertCount(1, $this->events);
        self::assertStringNotContainsString('auth/datamanager', (string) json_encode($this->store()->get(1, $id)), 'what was granted is kept with the credentials');
    }

    public function testGooglesVerdictIsAskedForHalfAnHourLaterAndClosesTheQuestion(): void
    {
        [, , $now] = $this->sale();
        self::assertSame(0, array_sum($this->check($now + 1799)));
        self::assertSame([], $this->asked);
        self::assertSame(1, $this->check($now + 1800)['counted']);
        self::assertSame(['req-1'], $this->asked);
        self::assertSame(['sent', null], [self::delivery()['status'], self::delivery()['last_error']]);
        self::assertSame([], self::rows('SELECT * FROM 202_destination_verdicts'));
        self::assertSame(0, array_sum($this->check($now + 9000)));
        self::assertCount(1, $this->asked, 'asked once');
    }

    /** @return iterable<string, array{0: array{0: string, 1?: list<string>}, 1: string, 2: string, 3: string}> */
    public static function verdictsOfASale(): iterable
    {
        yield 'refused' => [['FAILED', ['EXPIRED_CLICK']], 'failed', 'failed', 'Google did not count it: EXPIRED_CLICK'];
        yield 'too soon' => [['FAILED', ['TOO_RECENT_CLICK']], 'retrying', 'pending', 'Google did not count it yet: TOO_RECENT_CLICK'];
        yield 'held already' => [['FAILED', ['DUPLICATE_TRANSACTION_ID']], 'counted', 'sent', GoogleAdsDestination::ALREADY_IN_GOOGLE_ADS];
    }

    /**
     * @dataProvider verdictsOfASale
     * @param array{0: string, 1?: list<string>} $said
     */
    public function testWhatGoogleSaysLaterIsWhatTheLogSays(array $said, string $counted, string $status, string $reason): void
    {
        [, , $now] = $this->sale();
        $this->verdicts['req-1'] = $said;
        self::assertSame(1, $this->check($now + 1800)[$counted]);
        $row = self::delivery();
        self::assertSame($status, $row['status']);
        self::assertStringStartsWith($reason, (string) $row['last_error']);
        self::assertSame($status === 'sent', $row['sent_at'] !== null);
        self::assertSame([], self::rows('SELECT * FROM 202_destination_verdicts'));
        self::assertSame($counted === 'counted', (bool) (json_decode((string) $row['summary'], true)['already_in_google_ads'] ?? false));
        if ($status === 'pending') {
            self::assertSame(1, $this->send((int) $row['next_attempt_at'])['sent']);
            self::assertCount(2, $this->events);
            self::assertSame('req-2', self::rows('SELECT request_id FROM 202_destination_verdicts')[0]['request_id'], 'the newer send is asked about');
        }
    }

    public function testASaleThatIsTooSoonEveryTimeEndsFailed(): void
    {
        [, $delivery, $now] = $this->sale();
        self::fixture("UPDATE 202_destination_deliveries SET attempts = " . RetryPolicy::MAX_ATTEMPTS . " WHERE delivery_id = $delivery");
        $this->verdicts['req-1'] = ['FAILED', ['TOO_RECENT_CLICK']];
        self::assertSame(1, $this->check($now + 1800)['failed']);
        self::assertSame('failed', self::delivery()['status']);
    }

    public function testAnUndecidedSaleIsAskedAboutLessOftenAndThenLeftSentSayingSo(): void
    {
        [, , $now] = $this->sale();
        $this->verdicts['req-1'] = ['PROCESSING'];
        $waits = [];
        for ($at = $now + 1800; $at < $now + 86400; $at = $next) {
            self::assertSame(0, array_sum($this->check($at)));
            $next = (int) self::rows('SELECT check_at FROM 202_destination_verdicts')[0]['check_at'];
            $waits[] = $next - $at;
            self::assertLessThan(60, count($waits));
        }
        self::assertSame([2340, 3042, 3600, 3600], array_slice($waits, 0, 4));
        self::assertSame(1, $this->check($at)['undecided']);
        self::assertSame('sent', self::delivery()['status']);
        self::assertStringContainsString('never said whether it counted it', (string) self::delivery()['last_error']);
        self::assertSame([], self::rows('SELECT * FROM 202_destination_verdicts'));
    }

    public function testADestinationGoogleDoesNotAnswerForHoldsUpNoOther(): void
    {
        [$id, , $now] = $this->sale();
        $this->adsClick(101);
        $this->record(101, 'ORD-2');
        self::assertSame(1, $this->send(time() + 1)['sent']);
        $this->store()->update(1, $id, ['enabled' => false], $now);
        $this->destination();
        $this->adsClick(102);
        $this->record(102, 'ORD-3');
        self::assertSame(1, $this->send(time() + 1)['sent']);
        $this->verdicts = ['req-1' => 403, 'req-2' => 403];
        $at = $now + 1900;
        self::assertSame(1, $this->check($at)['counted']);
        self::assertSame(['req-1', 'req-3'], $this->asked, 'the refused destination is asked about once a run');
        self::assertSame(['1', '1'], array_column(self::rows('SELECT checks FROM 202_destination_verdicts'), 'checks'));
        self::fixture('UPDATE 202_destination_verdicts SET check_at = 1');
        self::assertSame(2, $this->check($now + DestinationVerdicts::ASK_FOR + 5)['undecided'], 'a question that cannot be asked is given up after a week');
        self::assertStringContainsString('403', (string) self::rows('SELECT last_error FROM 202_destination_deliveries ORDER BY delivery_id')[0]['last_error']);
    }

    public function testARefundWaitsForTheSalesVerdictThenSendsTheSaleAgainWithItsValueNow(): void
    {
        [, , $now] = $this->sale();
        $sale = $this->events[0];
        $this->refund(100, 'ORD-1', '-4.90');
        self::assertSame(1, $this->send($now + 5)['retrying']);
        self::assertStringContainsString('has not said yet', (string) self::delivery('correction')['last_error']);
        self::assertSame('0', self::delivery('correction')['attempts'], 'waiting is not a try');
        self::assertCount(1, $this->events);

        $this->check($now + 1800);
        $at = (int) self::delivery('correction')['next_attempt_at'];
        self::assertLessThan($now + 7200, $at);
        self::assertSame(1, $this->send($at)['sent']);
        self::assertEquals(['conversionValue' => 15] + $sale, $this->events[1], 'the sale again but for its value');
        self::assertSame([], $this->others);

        // Its rest refunded: 0, which Google keeps as a conversion; the log says so before and after the verdict.
        $this->check($at + 1800);
        $this->refund(100, 'ORD-1', '-15.00', '2');
        self::assertSame(1, $this->send($at + 1900)['sent']);
        self::assertEquals(['conversionValue' => 0] + $sale, $this->events[2]);
        self::assertStringStartsWith(GoogleAdsDestination::VALUE_ZEROED . '; ', (string) self::delivery('correction')['last_error']);
        $this->check($at + 1900 + 1800);
        self::assertSame(GoogleAdsDestination::VALUE_ZEROED, self::delivery('correction')['last_error']);
    }

    /** The refund's own row is queued again for the newer value while Google decides on the one it sent. */
    public function testANewerValueWaitsForTheVerdictOnTheCorrectionBeforeIt(): void
    {
        [, , $now] = $this->sale();
        $this->check($now + 1800);
        $refund = $this->refund(100, 'ORD-1', '-4.90');
        self::assertSame(1, $this->send($now + 1900)['sent']);
        self::assertSame(15, $this->events[1]['conversionValue']);

        (new MysqlConversionRepository(new Connection(self::$db)))->softDelete($refund, 1);
        self::fixture('UPDATE 202_destination_deliveries SET created_at = ' . ($now + 1950) . " WHERE status = 'pending'"); // the test's clock, not the server's
        self::assertSame(0, $this->send($now + 1960)['sent'], 'req-2 is undecided');
        self::assertStringContainsString('has not said yet', (string) self::delivery('correction')['last_error']);
        self::assertCount(2, $this->events);
        self::assertSame('req-2', self::rows('SELECT request_id FROM 202_destination_verdicts')[0]['request_id'], 'its question stays open');

        $this->check($now + 1900 + 1800);
        self::assertSame(['req-1', 'req-2'], $this->asked);
        self::assertSame(1, $this->send($now + 1900 + 7200)['sent']);
        self::assertSame([19.9, 15, 19.9], array_column($this->events, 'conversionValue'));
    }

    public function testARefundRecordedWhileACorrectionIsOnItsWayWaitsForItsVerdict(): void
    {
        [, , $now] = $this->sale();
        $this->check($now + 1800);
        $this->refund(100, 'ORD-1', '-4.90');
        $this->beforeIngest = fn (): int => $this->refund(100, 'ORD-1', '-15.00', '2');
        $this->send($now + 1900);
        $this->send($now + 1960);
        self::assertSame([19.9, 15], array_column($this->events, 'conversionValue'), 'nothing more goes while Google decides on the 15');

        $this->check($now + 1900 + 1800);
        $this->send($now + 1900 + 7200);
        self::assertSame([19.9, 15, 0], array_column($this->events, 'conversionValue'));
    }

    /** Google changes the conversion it holds under a transaction id, so two orders under one id would leave one sale. */
    public function testAnotherClicksSaleUnderTheSameIdIsWithheldNamingTheFirst(): void
    {
        [$id, , $now] = $this->sale(100, '1001');
        $first = (int) self::delivery()['conv_id'];
        $this->check($now + 1800);
        $this->adsClick(101);
        $this->record(101, '1001', '50.00');
        self::assertSame(1, $this->send($now + 1900)['withheld']);
        self::assertStringStartsWith('withheld: conversion ' . $first . ', of another click, went to this conversion action under the same transaction id', (string) self::delivery()['last_error']);
        self::assertStringEndsWith('a conversion action each', (string) self::delivery()['last_error'], 'the row holds the whole reason');
        self::assertCount(1, $this->events);

        // Another source's order, and one the first of which Google refused, are found and freed the same way.
        self::fixture("UPDATE 202_destination_deliveries SET status = 'failed' WHERE conv_id = $first");
        self::assertSame(1, (new DestinationQueue(new Connection(self::$db), $this->store()))->resend(1, $id, (int) self::delivery()['delivery_id'], 'withheld', $now)['queued']);
        self::assertSame(1, $this->send($now + 2000)['sent']);
        $this->adsClick(102);
        $this->record(102, '1001', '7.00', ['source' => 'stripe']);
        self::assertSame(1, $this->send($now + 2100)['withheld']);
    }

    public function testTheSameIdGoesToAnotherConversionActionOrFromAnotherAccount(): void
    {
        $this->campaign(32, null);
        $id = $this->destination(['campaign_conversion_actions' => ['32' => '555']]);
        $this->adsClick(100);
        $this->adsClick(101, 32);
        $this->record(100, '1001');
        $this->record(101, '1001', '50.00');
        self::assertSame(2, $this->send(time() + 1)['sent'], 'each action counts its own');
        self::assertSame(['1001', '1001'], array_column($this->events, 'transactionId'));
        self::assertGreaterThan(0, $id);
    }

    public function testGooglesRetryAfterIsKept(): void
    {
        $this->destination();
        foreach ([100, 101, 102] as $click) {
            $this->adsClick($click);
            $this->record($click, 'ORD-' . $click);
        }
        $this->ingestRefusal = [429, '7200'];
        $now = time() + 1;
        $this->send($now);
        self::assertSame(1, $this->refused, 'the others of the destination are not sent to a Google that asked to wait');
        self::assertGreaterThanOrEqual($now + 7200, (int) self::rows('SELECT MIN(next_attempt_at) AS n FROM 202_destination_deliveries')[0]['n']);
        $this->ingestRefusal = null;
        self::assertSame(3, $this->send($now + 9000)['sent']);
    }

    public function testARevokedConnectionIsAskedForATokenOnceARun(): void
    {
        [, , $now] = $this->sale();
        foreach ([101, 102] as $click) {
            $this->adsClick($click);
            $this->record($click, 'ORD-' . $click);
        }
        self::assertSame(2, $this->send($now + 1)['sent']);
        $this->oauthRefusal = 400;
        $this->tokensAsked = 0;
        self::assertSame(0, array_sum($this->check($now + 1900)));
        self::assertSame(1, $this->tokensAsked);
        self::assertSame([], $this->asked);
        self::assertCount(3, self::rows('SELECT delivery_id FROM 202_destination_verdicts'), 'the questions stay open');
    }

    /** The Data Manager API carries the signals on a refund too, so a refund follows the sale's rule. */
    public function testAPossiblyEuropeanVisitorsSaleAndRefundStateTheirRecordedYesAndStopWithIt(): void
    {
        $this->destination(['consent' => ['ad_user_data' => 'granted', 'ad_personalization' => 'granted']]);
        $this->adsClick(100);
        $this->record(100, 'ORD-1');
        $now = time() + 1;
        self::assertSame(1, $this->send($now, true)['withheld']);
        self::assertSame(DestinationQueue::NO_RECORDED_YES, self::delivery()['last_error']);
        self::assertSame([], $this->events);

        self::fixture("INSERT INTO 202_consent_records SET user_id=1, click_id=100, landing_page_id=1, choice='granted', source='page', created_at=1");
        $queue = new DestinationQueue(new Connection(self::$db), $this->store(), static fn (string $ip): bool => true);
        self::assertSame(1, $queue->releaseHeldForYes(1, 100, $now));
        self::assertSame(1, $this->send($now, true)['sent']);
        self::assertSame(['adUserData' => 'CONSENT_GRANTED'], $this->events[0]['consent'], 'theirs, not what the operator states');

        $this->check($now + 1800);
        $this->refund(100, 'ORD-1', '-4.90');
        self::assertSame(1, $this->send($now + 1900, true)['sent']);
        self::assertSame(['adUserData' => 'CONSENT_GRANTED'], $this->events[1]['consent']);

        $this->check($now + 1900 + 1800);
        self::fixture("INSERT INTO 202_consent_records SET user_id=1, click_id=100, landing_page_id=1, choice='withdrawn', source='page', created_at=2");
        $this->refund(100, 'ORD-1', '-5.00', '2');
        self::assertSame(1, $this->send($now + 3800, true)['withheld']);
        self::assertCount(2, $this->events);
    }

    public function testARefundOfASaleGoogleRefusedIsNotSentAsANewConversion(): void
    {
        [, , $now] = $this->sale();
        $this->refund(100, 'ORD-1', '-4.90');
        $this->send($now + 5);
        $this->verdicts['req-1'] = ['FAILED', ['CLICK_NOT_FOUND']];
        self::assertSame(1, $this->check($now + 1800)['failed']);
        $this->send($now + 7200);
        self::assertCount(1, $this->events, 'Google holds nothing to change');
        self::assertNotSame('sent', self::delivery('correction')['status']);
    }

    public function testACorrectionGoogleDoesNotTakeIsSaidToHaveFailed(): void
    {
        [, , $now] = $this->sale();
        $this->check($now + 1800);
        $this->refund(100, 'ORD-1', '-4.90');
        self::assertSame(1, $this->send($now + 1900)['sent']);
        $this->verdicts['req-2'] = ['FAILED', ['DUPLICATE_TRANSACTION_ID']];
        self::assertSame(1, $this->check($now + 3800)['failed']);
        self::assertSame('failed', self::delivery('correction')['status']);
        self::assertStringStartsWith('Google did not take the new value: DUPLICATE_TRANSACTION_ID', (string) self::delivery('correction')['last_error']);
        self::assertSame('sent', self::delivery()['status'], 'the sale stands');
    }

    public function testARefundGoesByTheApiItsSaleWentByAfterTheDestinationIsSwitched(): void
    {
        [$id, , $now] = $this->sale();
        $this->check($now + 1800);
        $this->store()->update(1, $id, ['settings' => ['google_api' => 'google_ads', 'customer_id' => '1234567890', 'conversion_action' => '987654']], $now);
        $this->refund(100, 'ORD-1', '-4.90');
        self::assertSame(1, $this->send($now + 1900)['sent']);
        self::assertCount(2, $this->events);
        self::assertSame([], $this->others);
        self::assertSame('req-2', self::rows('SELECT request_id FROM 202_destination_verdicts')[0]['request_id'], 'and its verdict is asked for though the destination now uses the other API');
        self::assertSame(1, $this->check($now + 3800)['counted']);
    }

    public function testASaleThatReplacesAnotherWaitsAndIsSentAsNewWhenGoogleRefusedTheFirst(): void
    {
        $this->campaign(32, null, 'replace');
        $this->destination();
        $this->adsClick(155, 32);
        $this->record(155, 'ORD-155');
        $now = time() + 1;
        self::assertSame(1, $this->send($now)['sent']);
        $this->record(155, 'ORD-155B', '25.00');
        $this->send($now + 5);
        self::assertCount(1, $this->events, 'Google has not decided on the first');
        $this->verdicts['req-1'] = ['FAILED', ['EXPIRED_CLICK']];
        $this->check($now + 1800);
        $this->send($now + 7200);
        self::assertCount(2, $this->events, json_encode(self::rows('SELECT conv_id, kind, status, last_error FROM 202_destination_deliveries')) ?: '');
        self::assertSame(25, $this->events[1]['conversionValue']);
        self::assertArrayNotHasKey('adjustment_type', json_decode((string) self::delivery()['summary'], true), 'a sale of its own, not a change to one Google does not hold');
    }

    public function testARefundNamesTheBuyerByTheHashesStatedWithItsSale(): void
    {
        $this->destination(['send_user_data' => true]);
        $this->adsClick(100);
        $this->record(100, 'ORD-1', more: ['contact_hashes' => ['email' => [hash('sha256', 'buyer@example.com')], 'phone' => []]]);
        $now = time() + 1;
        self::assertSame(1, $this->send($now)['sent']);
        self::assertSame([['emailAddress' => hash('sha256', 'buyer@example.com')]], $this->events[0]['userData']['userIdentifiers']);
        $this->check($now + 1800);
        $this->refund(100, 'ORD-1', '-4.90');
        self::assertSame(1, $this->send($now + 1900)['sent']);
        self::assertSame($this->events[0]['userData'], $this->events[1]['userData']);
    }

    public function testAnErasedCustomersHashesAreNotSentWithACorrection(): void
    {
        $id = $this->destination(['send_user_data' => true]);
        $this->adsClick(100);
        $conv = $this->record(100, 'ORD-1');
        self::fixture("INSERT INTO 202_customers SET customer_id=9, user_id=1, primary_ref='contact', email='buyer@example.com', phone='+15551234567', first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        self::fixture("UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=$conv");
        $now = time() + 1;
        self::assertSame(1, $this->send($now)['sent']);
        self::assertCount(2, $this->events[0]['userData']['userIdentifiers']);
        $this->check($now + 1800);
        $this->refund(100, 'ORD-1', '-4.90');
        // Erased between the correction being built and it going out.
        $this->beforeOAuth = static function (): void {
            self::fixture('UPDATE 202_customers SET email=NULL, phone=NULL WHERE customer_id=9 AND user_id=1');
        };
        self::assertSame(1, $this->send($now + 1900)['retrying']);
        self::assertNull($this->beforeOAuth, 'the customer was erased mid-send');
        self::assertCount(1, $this->events, 'the correction built with the hashes did not go');
        self::assertSame(1, $this->send($now + 1960)['sent']);
        self::assertArrayNotHasKey('userData', $this->events[1]);
        self::assertSame('ready', $this->store()->get(1, $id)['status']);
    }

    public function testBeforeTheUpgradeMakesItsTableNothingIsSentOrLost(): void
    {
        $id = $this->destination();
        $this->adsClick(100);
        $this->record(100, 'ORD-1');
        self::fixture('DROP TABLE 202_destination_verdicts');
        try {
            $now = time() + 1;
            self::assertSame(1, $this->send($now)['retrying']);
            self::assertSame(0, array_sum($this->check($now)));
            self::assertSame([], $this->events);
            self::assertStringContainsString('finish the upgrade', (string) self::delivery()['last_error']);
            self::assertTrue($this->store()->delete(1, $this->destination(), $now), 'a destination can be deleted meanwhile');
        } finally {
            self::fixture(ConversionTables::destinationVerdicts()->createStatement);
        }
        self::assertSame(1, $this->send($now + 700)['sent']);
        self::assertSame('ready', $this->store()->get(1, $id)['status']);
    }

    public function testDeletingADestinationEndsItsQuestions(): void
    {
        [$id, , $now] = $this->sale();
        self::fixture('INSERT INTO 202_destination_verdicts SELECT delivery_id + 100, 2, destination_id, request_id, accepted_at, check_at, checks FROM 202_destination_verdicts');
        self::assertTrue($this->store()->delete(1, $id, $now));
        self::assertSame(['2'], array_column(self::rows('SELECT user_id FROM 202_destination_verdicts'), 'user_id'), 'and no other account\'s');
    }
}
