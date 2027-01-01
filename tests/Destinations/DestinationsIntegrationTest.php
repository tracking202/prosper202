<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\TrafficSourcePixels;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\Ga4Destination;
use Prosper202\Destinations\Ga4RefundJournal;
use Prosper202\Destinations\OpenAiAdsDestination;
use Tests\Apps\Android\AndroidDatabase;
use Tests\Support\ScratchDir;

/**
 * Destinations against a real server: a conversion recorded through the
 * ledger's one writer is queued for each enabled destination in its own
 * transaction, and the worker sends it through the guarded sender (a
 * stubbed resolver and transport), retries, fails, withholds and cancels as
 * the outbox does. Credentials are sealed and bound to their destination.
 *
 * @group integration
 */
final class DestinationsIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    private const SECRET = 'Sx9-secretAPIvalue';
    /** The reason a delivery of a refused click gives. */
    private const BY_CLICK = DestinationQueue::REFUSED
        . ' on a visit, a conversion or a goal event of its click';

    /** @var list<array<string, mixed>> decoded bodies the transport was handed */
    private array $bodies = [];
    /** @var list<string> measurement IDs passed to the fake GA4 transport */
    private array $streams = [];
    /** @var list<array<string, mixed>> answers the transport gives, in order (then 204) */
    private array $answers = [];

    protected function setUp(): void
    {
        $this->databaseSetUp();
        mkdir(getenv('P202_SERVER_STATE_DIR') . '/ga4-refunds', 0700, true);
        \Prosper202\Database\InstallId::ensure(self::$db);
        (new Ga4RefundJournal(new Connection(self::$db)))->initialize();
        foreach (['202_destinations', '202_destination_deliveries', '202_customers', '202_clicks_advance', '202_clicks_site', '202_site_urls', '202_ips', '202_ips_v6', '202_consent_records', '202_click_consent_refusals'] as $t) {
            self::$db->query('TRUNCATE TABLE ' . $t);
        }
        // A currency change another suite left would put these rows in another currency (RowCurrency::inForceAt()).
        self::fixture('DELETE FROM 202_currency_changes WHERE user_id IN (1, 2)');
        self::fixture('DELETE FROM 202_users WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users SET user_id=1, user_name='store-owner', user_email='owner@example.com', user_active=1, user_deleted=0");
        self::fixture("INSERT INTO 202_users SET user_id=2, user_name='saas-owner', user_email='saas@example.com', user_active=1, user_deleted=0");
        self::fixture('DELETE FROM 202_users_pref WHERE user_id IN (1, 2)');
        // A currency change another test recorded would relabel this one's conversions (RowCurrency).
        self::fixture('DELETE FROM 202_currency_changes WHERE user_id IN (1, 2)');
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, user_pref_privacy='disabled', user_account_currency='USD'");
        self::fixture("INSERT INTO 202_users_pref SET user_id=2, user_pref_privacy='disabled', user_account_currency='USD'");
        $this->campaign(31, null);
        $this->campaign(40, null, user: 2);
        $this->bodies = [];
        $this->streams = [];
        $this->answers = [];
    }

    /** @param (callable(string): list<string>)|null $resolver */
    private function store(?callable $resolver = null): DestinationStore
    {
        $guard = new WebhookGuard($resolver ?? static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
        $transport = function (array $options): array {
            parse_str((string) parse_url($options[CURLOPT_URL], PHP_URL_QUERY), $query);
            $this->streams[] = (string) ($query['measurement_id'] ?? '');
            $this->bodies[] = json_decode((string) $options[CURLOPT_POSTFIELDS], true);

            return (array_shift($this->answers) ?? []) + ['status' => 204, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => ''];
        };

        return new DestinationStore(new Connection(self::$db), [Ga4Destination::TYPE => new Ga4Destination(new WebhookSender($guard, $transport))]);
    }

    /** @var list<string> addresses the privacy check was asked about */
    private array $asked = [];

    /** @param (callable(string): list<string>)|null $resolver */
    private function worker(bool $mayBeEuropean = false, ?callable $resolver = null): DestinationQueue
    {
        return new DestinationQueue(new Connection(self::$db), $this->store($resolver), function (string $ip) use ($mayBeEuropean): bool {
            $this->asked[] = $ip;

            return $mayBeEuropean;
        });
    }

    /** @param array<string, mixed> $settings */
    private function destination(array $settings = [], int $user = 1): int
    {
        return (int) $this->store()->create($user, Ga4Destination::TYPE, 'Store GA4', $settings + ['measurement_id' => 'G-ABC123'], ['api_secret' => self::SECRET], time())['destination_id'];
    }

    private function record(int $click, string $tx, int $user = 1): int
    {
        $result = (new MysqlConversionRepository(new Connection(self::$db)))->record($user, [
            'click_id' => $click, 'payout' => '19.90', 'transaction_id' => $tx, 'source' => 'api',
        ], MatchMethod::CLICK_ID);

        return (int) $result['convId'];
    }

    /** @return list<array<string, mixed>> */
    private static function deliveries(int $destinationId): array
    {
        return self::$db->query("SELECT conv_id, kind, status, attempts, next_attempt_at, last_status_code, last_error FROM 202_destination_deliveries
            WHERE destination_id = $destinationId ORDER BY delivery_id")->fetch_all(MYSQLI_ASSOC);
    }

    public function testANewConversionIsQueuedOnceForEachEnabledDestinationThatTakesItsCampaign(): void
    {
        $all = $this->destination();
        $other = $this->destination(['campaign_ids' => [31]]);
        $off = $this->destination();
        $this->store()->update(1, $off, ['enabled' => false], time());
        $foreign = $this->destination(['measurement_id' => 'G-OTHER1'], 2);

        $this->click(100);
        $convId = $this->record(100, 'ORD-1');
        self::assertGreaterThan(0, $convId);
        $rows = self::deliveries($all);
        self::assertCount(1, $rows, 'the positive control: an enabled destination for every campaign queues it');
        self::assertSame([(string) $convId, 'conversion', 'pending', '0'], [$rows[0]['conv_id'], $rows[0]['kind'], $rows[0]['status'], $rows[0]['attempts']]);
        self::assertSame([], self::deliveries($other), 'a destination for another campaign');
        self::assertSame([], self::deliveries($off), 'a disabled destination');
        self::assertSame([], self::deliveries($foreign), 'another account\'s destination');

        // A replay is a duplicate and queues nothing; a reversal is not a sale, but GA4 takes it as a correction
        // where the sale is queued, and only there.
        $this->record(100, 'ORD-1');
        self::assertCount(1, self::deliveries($all));
        $refund = (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'ORD-1', 'reversal' => true, 'source' => 'api',
        ], MatchMethod::CLICK_ID)['convId'];
        $rows = self::deliveries($all);
        self::assertCount(2, $rows);
        self::assertSame([(string) $refund, 'correction', 'pending'], [$rows[1]['conv_id'], $rows[1]['kind'], $rows[1]['status']]);
        self::assertSame([], self::deliveries($other), 'a destination that does not hold the sale');
        self::assertSame([], self::deliveries($off));
        self::assertSame([], self::deliveries($foreign));
    }

    public function testTheWorkerRetriesWithBackoffThenSends(): void
    {
        $id = $this->destination(['params' => ['campaign' => 'utm_campaign']]);
        $this->click(100);
        $convId = $this->record(100, 'ORD-2');
        $now = time() + 1;

        $this->answers = [['status' => 503, 'body' => 'busy']];
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['retrying']);
        $row = self::deliveries($id)[0];
        self::assertSame(['pending', '1', '503'], [$row['status'], $row['attempts'], $row['last_status_code']]);
        self::assertGreaterThanOrEqual($now + 48, (int) $row['next_attempt_at']);
        self::assertLessThanOrEqual($now + 60, (int) $row['next_attempt_at']);
        self::assertSame(0, array_sum($this->worker()->sendDue(10, 5, $now + 30)), 'not due again before its backoff');

        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 61)['sent']);
        $row = self::deliveries($id)[0];
        self::assertSame(['sent', '2'], [$row['status'], $row['attempts']]);
        self::assertCount(2, $this->bodies);
        $event = $this->bodies[1]['events'][0];
        self::assertSame(['purchase', 'USD', 19.9, 'ORD-2'], [$event['name'], $event['params']['currency'], $event['params']['value'], $event['params']['transaction_id']]);
        self::assertSame('p202.100', $this->bodies[1]['client_id']);
        self::assertSame(0, array_sum($this->worker()->sendDue(10, 5, $now + 9999)), 'a sent row is never sent again');
        self::assertSame((string) $convId, self::deliveries($id)[0]['conv_id']);
    }

    public function testAPlatformThatAsksForQuietIsAskedNothingUntilItIsOver(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->click(101);
        $this->record(100, 'ORD-1');
        $this->record(101, 'ORD-2');
        $now = time() + 1;

        $this->answers = [['status' => 429, 'body' => 'slow down', 'retry_after' => '900']];
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['retrying']);
        self::assertCount(1, $this->bodies, 'the rest of the run leaves the platform alone');
        $rows = self::deliveries($id);
        self::assertSame(['1', '0'], array_column($rows, 'attempts'), 'waiting uses none of the other\'s tries');
        self::assertSame([(string) ($now + 900)], array_values(array_unique(array_column($rows, 'next_attempt_at'))));
        self::assertSame(0, array_sum($this->worker()->sendDue(10, 5, $now + 899)));
        self::assertSame(2, $this->worker()->sendDue(10, 5, $now + 900)['sent']);
    }

    /**
     * A click stored as the tracking link stores it, with personal data in
     * its c variables, keyword and a UTM value: the conversion is sent
     * without them, and its log row names each parameter, never its value.
     */
    public function testAPersonalValueInALinkIsLeftOutOfWhatGa4IsSentAndNamedInTheLog(): void
    {
        $id = $this->destination(['params' => ['lead' => 'c1', 'caller' => 'c2', 'ad' => 'c3', 'words' => 'keyword', 'term' => 'utm_term']]);
        $stored = new \Prosper202\Repository\Mysql\MysqlTrackingRepository(new Connection(self::$db));
        $visit = function (int $click, string $c1, string $c2, string $c3, string $keyword, string $term) use ($stored): void {
            $this->click($click);
            $c = [$stored->findOrCreateC1($c1), $stored->findOrCreateC2($c2), $stored->findOrCreateC3($c3)];
            self::fixture("REPLACE INTO 202_clicks_tracking SET click_id=$click, c1_id={$c[0]}, c2_id={$c[1]}, c3_id={$c[2]}, c4_id=0");
            self::fixture("REPLACE INTO 202_clicks_advance SET click_id=$click, keyword_id=" . $stored->findOrCreateKeyword($keyword));
            self::fixture("REPLACE INTO 202_google SET click_id=$click, gclid='', utm_source_id=0, utm_medium_id=0, utm_campaign_id=0, utm_content_id=0, utm_term_id="
                . $stored->findOrCreateUtm($term, 'utm_term'));
        };
        // " 12125550143" is what a link's unencoded "+12125550143" arrives as; the keyword's address is cut by its column.
        $visit(100, 'Jane.Doe%40Example.com', ' 12125550143', '12125550143', str_repeat('k', 140) . ' jane.doe@example.com', 'trail shoes');
        $visit(101, 'lead-77', 'zone 4', '120330000000001', 'running shoes', 'trail shoes');
        $this->record(100, 'ORD-60');
        $this->record(101, 'ORD-61');

        self::assertSame(2, $this->worker()->sendDue(10, 5, time() + 1)['sent']);

        $common = ['currency' => 'USD', 'value' => 19.9];
        self::assertSame($common + ['transaction_id' => 'ORD-60', 'ad' => '12125550143', 'term' => 'trail shoes'], $this->bodies[0]['events'][0]['params']);
        self::assertSame(
            $common + ['transaction_id' => 'ORD-61', 'lead' => 'lead-77', 'caller' => 'zone 4', 'ad' => '120330000000001', 'words' => 'running shoes', 'term' => 'trail shoes'],
            $this->bodies[1]['events'][0]['params']
        );
        $log = self::$db->query(
            "SELECT status, last_error, summary FROM 202_destination_deliveries WHERE destination_id = $id ORDER BY delivery_id"
        )->fetch_all(MYSQLI_ASSOC);
        self::assertSame(
            ['sent', 'sent without lead (it looks like an email address), caller (it looks like a phone number), words (it looks like an email address)'],
            [$log[0]['status'], $log[0]['last_error']]
        );
        self::assertSame(['lead' => 'email', 'caller' => 'phone', 'words' => 'email'], json_decode((string) $log[0]['summary'], true)['left_out']);
        self::assertDoesNotMatchRegularExpression('/jane|0143/i', $log[0]['last_error'] . $log[0]['summary']);
        self::assertSame(['sent', null], [$log[1]['status'], $log[1]['last_error']]);
        self::assertArrayNotHasKey('left_out', json_decode((string) $log[1]['summary'], true));
    }

    /**
     * A platform is told the currency the conversion recorded. One with none
     * recorded is held back, never sent under the account's, and goes out
     * once the owner has recorded its currency (Personal settings), in that
     * currency; another account's held rows are left alone.
     */
    public function testAConversionWithNoCurrencyRecordedIsHeldBackAndSentOnceTheOwnerRecordsOne(): void
    {
        $id = $this->destination();
        $other = $this->destination(['measurement_id' => 'G-OTHER1'], 2);
        $this->click(100);
        $this->click(101);
        $this->click(200, 40, 2);
        $recorded = $this->record(100, 'ORD-A');
        $unrecorded = $this->record(101, 'ORD-B');
        $foreign = $this->record(200, 'ORD-C', 2);
        self::fixture("UPDATE 202_conversion_logs SET currency='' WHERE conv_id IN ($unrecorded, $foreign)");
        // The account counts in euros now; the row that recorded USD still goes out as USD.
        self::fixture("UPDATE 202_users_pref SET user_account_currency='EUR' WHERE user_id=1");
        $now = time() + 1;

        $out = $this->worker()->sendDue(10, 5, $now);

        self::assertSame([1, 2], [$out['sent'], $out['withheld']]);
        self::assertSame(['USD', 'ORD-A'], [$this->bodies[0]['events'][0]['params']['currency'], $this->bodies[0]['events'][0]['params']['transaction_id']]);
        $held = self::deliveries($id)[1];
        self::assertSame(['withheld', DestinationQueue::NO_CURRENCY], [$held['status'], $held['last_error']]);
        self::assertSame(0, array_sum($this->worker()->sendDue(10, 5, $now + 9999)), 'held back for good until its currency is recorded');

        // The owner records the currency those conversions were in, and what was held goes out in it.
        $conn = new Connection(self::$db);
        self::assertSame(['stamped' => 1, 'left' => 0], \Prosper202\Conversion\Ledger\RowCurrency::recordBefore($conn, 1, 'GBP', 4102444800));
        self::assertSame(1, (new DestinationQueue($conn))->releaseHeldForCurrency(1, $now + 10), 'this account\'s one held row');
        self::assertSame('withheld', self::deliveries($other)[0]['status'], 'another account\'s is left as it is');

        $out = $this->worker()->sendDue(10, 5, $now + 10);

        self::assertSame([1, 0], [$out['sent'], $out['withheld']]);
        self::assertSame(['GBP', 'ORD-B'], [$this->bodies[1]['events'][0]['params']['currency'], $this->bodies[1]['events'][0]['params']['transaction_id']]);
        self::assertSame(['sent', null], [self::deliveries($id)[1]['status'], self::deliveries($id)[1]['last_error']]);

        // A row released while its conversion still has no currency is held back again, not sent.
        self::fixture("UPDATE 202_destination_deliveries SET status='pending', attempts=0, next_attempt_at=0 WHERE destination_id=$other");
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 20)['withheld']);
        self::assertCount(2, $this->bodies);
    }

    public function testARefusalFailsAtOnceAndAHostThatDoesNotAnswerIsSkippedForTheRun(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->click(101);
        $this->record(100, 'ORD-3');
        $this->record(101, 'ORD-4');

        $this->answers = [['status' => 0, 'error' => 'Operation timed out']];
        $out = $this->worker()->sendDue(10, 5, time() + 1);
        self::assertSame(['retrying' => 1, 'sent' => 0], ['retrying' => $out['retrying'], 'sent' => $out['sent']]);
        self::assertCount(1, $this->bodies, 'the second row waits: its host gave no answer this run');
        self::assertSame(['1', '0'], array_column(self::deliveries($id), 'attempts'));

        $this->answers = [['status' => 400, 'body' => 'bad'], ['status' => 400, 'body' => 'bad']];
        $out = $this->worker()->sendDue(10, 5, time() + 3600);
        self::assertSame(2, $out['failed']);
        self::assertSame(['failed', 'failed'], array_column(self::deliveries($id), 'status'));
    }

    public function testTheVisitorsPrivacyWithholdsTheSend(): void
    {
        $id = $this->destination();
        self::fixture("INSERT INTO 202_ips SET ip_id=5, ip_address='198.51.100.7'");
        self::fixture('INSERT INTO 202_clicks_advance SET click_id=100, ip_id=5');
        $this->click(100);
        $this->record(100, 'ORD-5');

        self::fixture("UPDATE 202_users_pref SET user_pref_privacy='eu' WHERE user_id=1");
        self::assertSame(1, $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 1)['withheld']);
        self::assertSame([], $this->bodies, 'nothing is sent for a visitor who may be in Europe');
        self::assertStringContainsString('privacy setting', (string) self::deliveries($id)[0]['last_error']);

        // Positive control: the same setting sends a visitor placed outside Europe.
        $this->click(101);
        $this->record(101, 'ORD-6');
        self::assertSame(1, $this->worker(mayBeEuropean: false)->sendDue(10, 5, time() + 1)['sent']);

        self::assertSame(['198.51.100.7', '', ''], $this->asked, 'the permitted click is checked again at handoff');

        self::fixture("UPDATE 202_users_pref SET user_pref_privacy='all' WHERE user_id=1");
        $this->click(102);
        $this->record(102, 'ORD-7');
        self::assertSame(1, $this->worker(mayBeEuropean: false)->sendDue(10, 5, time() + 1)['withheld']);
        self::assertCount(1, $this->bodies);
    }

    public function testHashedUserDataGoesOnlyWhenTurnedOnAndConsentIsNotDenied(): void
    {
        self::fixture("INSERT INTO 202_customers SET customer_id=9, user_id=1, primary_ref='jane.doe@example.com', email='Jane.Doe@Example.com', phone='+1 555 123 4567',
            first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        $on = $this->destination(['send_user_data' => true, 'user_id_source' => 'customer']);
        $this->click(100);
        $convId = $this->record(100, 'ORD-8');
        self::fixture("UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=$convId");
        $this->worker()->sendDue(10, 5, time() + 1);
        self::assertSame([hash('sha256', 'jane.doe@example.com')], $this->bodies[0]['user_data']['sha256_email_address']);
        self::assertSame([hash('sha256', '+15551234567')], $this->bodies[0]['user_data']['sha256_phone_number']);
        self::assertSame('p202c.9', $this->bodies[0]['user_id'], 'a pseudonymous id, never the customer\'s ref');
        self::assertStringNotContainsString('example.com', strtolower((string) json_encode($this->bodies[0])), 'no email, from the ref or the customer');
        $summary = (string) self::$db->query("SELECT summary FROM 202_destination_deliveries WHERE destination_id = $on")->fetch_row()[0];
        self::assertStringContainsString('sha256_email_address', $summary, 'the log names the identifiers sent');
        self::assertStringNotContainsString(hash('sha256', 'jane.doe@example.com'), $summary, 'and never their values');

        $this->store()->update(1, $on, ['settings' => ['measurement_id' => 'G-ABC123', 'send_user_data' => true, 'user_id_source' => 'customer', 'consent' => ['ad_user_data' => 'denied']]], time());
        $this->click(101);
        $second = $this->record(101, 'ORD-9');
        self::fixture("UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=$second");
        $this->worker()->sendDue(10, 5, time() + 1);
        self::assertArrayNotHasKey('user_data', $this->bodies[1], 'ad_user_data denied sends no hashed data');
        self::assertArrayNotHasKey('user_id', $this->bodies[1], 'nor the customer\'s id');
    }

    public function testTheHashesStatedWithASaleGoBesideItsCustomersAndUnderTheSameRule(): void
    {
        $sale = fn (int $click): int => (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => $click, 'payout' => '19.90', 'transaction_id' => 'ORD-' . $click, 'source' => 'api',
            'contact_hashes' => [
                'email' => [hash('sha256', 'jane.doe@example.com'), str_repeat('b', 64)],
                'phone' => [str_repeat('c', 64)],
            ],
        ], MatchMethod::CLICK_ID)['convId'];
        $id = $this->destination(['send_user_data' => true]);
        foreach ([100, 101, 102] as $click) {
            $this->click($click);
        }
        $sale(100);
        $this->worker()->sendDue(10, 5, time() + 1);
        self::assertSame(
            [
                'sha256_email_address' => [hash('sha256', 'jane.doe@example.com'), str_repeat('b', 64)],
                'sha256_phone_number' => [str_repeat('c', 64)],
            ],
            $this->bodies[0]['user_data'],
            'with no customer at all'
        );

        self::fixture("INSERT INTO 202_customers SET customer_id=9, user_id=1, primary_ref='x',"
            . " email='Jane.Doe@Example.com', phone='+1 555 123 4567',
            first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        $second = $sale(101);
        self::fixture("UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=$second");
        $this->worker()->sendDue(10, 5, time() + 1);
        self::assertSame(
            ['sha256_email_address' => [hash('sha256', 'jane.doe@example.com'), str_repeat('b', 64)],
                'sha256_phone_number' => [hash('sha256', '+15551234567'), str_repeat('c', 64)]],
            $this->bodies[1]['user_data'],
            'the customer\'s first, each once'
        );

        $this->store()->update(1, $id, ['settings' => ['measurement_id' => 'G-ABC123']], time());
        $sale(102);
        $this->worker()->sendDue(10, 5, time() + 1);
        self::assertArrayNotHasKey('user_data', $this->bodies[2], 'nothing where user data is off');
    }

    public function testDeletesCancelWhatWasNotSent(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->click(101);
        $gone = $this->record(100, 'ORD-10');
        $this->record(101, 'ORD-11');
        self::fixture("UPDATE 202_conversion_logs SET deleted=1 WHERE conv_id=$gone");
        $out = $this->worker()->sendDue(10, 5, time() + 1);
        self::assertSame([1, 1], [$out['cancelled'], $out['sent']]);

        $this->click(102);
        $this->record(102, 'ORD-12');
        self::assertTrue($this->store()->delete(1, $id, time()));
        self::assertSame('cancelled', self::deliveries($id)[2]['status']);
        self::assertNull($this->store()->get(1, $id));
        self::assertFalse($this->store()->delete(1, $id, time()), 'a second delete finds nothing');
    }

    public function testCredentialsAreSealedAndBoundToTheirDestination(): void
    {
        $a = $this->destination();
        $b = $this->destination(['measurement_id' => 'G-SECOND1']);
        $stored = (string) self::$db->query("SELECT credentials FROM 202_destinations WHERE destination_id = $a")->fetch_row()[0];
        self::assertStringStartsWith('v1.', $stored);
        self::assertStringNotContainsString(self::SECRET, $stored);
        self::assertSame(self::SECRET, $this->store()->forSending(1, $a)['credentials']['api_secret']);
        self::assertTrue($this->store()->get(1, $a)['credentials_set']);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($this->store()->list(1)));
        self::assertNull($this->store()->forSending(2, $a), 'another account cannot read it');

        self::fixture("UPDATE 202_destinations SET credentials='" . self::$db->real_escape_string($stored) . "' WHERE destination_id = $b");
        $this->expectException(\RuntimeException::class);
        $this->store()->forSending(1, $b);
    }

    public function testATestFireIsLoggedAndNeverQueuesAConversion(): void
    {
        $id = $this->destination();
        $this->answers = [['status' => 200, 'body' => '{"validationMessages":[]}']];
        $result = $this->worker()->testFire(1, $id, time());
        self::assertTrue($result['valid']);
        self::assertSame([['conv_id' => null, 'kind' => 'test', 'status' => 'sent']], array_map(
            static fn (array $r): array => ['conv_id' => $r['conv_id'], 'kind' => $r['kind'], 'status' => $r['status']],
            self::deliveries($id)
        ));
        self::assertNull($this->worker()->testFire(2, $id, time()), 'another account\'s destination is not found');
        self::assertSame(0, array_sum($this->worker()->sendDue(10, 5, time() + 1)), 'the worker sends no test row');
    }

    public function testAnIpv6ClicksAddressIsTheOneAskedAboutAndAnUnplaceableOneIsWithheld(): void
    {
        $id = $this->destination();
        self::fixture("UPDATE 202_users_pref SET user_pref_privacy='eu' WHERE user_id=1");
        self::fixture("INSERT INTO 202_ips_v6 SET ip_id=3, ip_address=INET6_ATON('2001:db8::7')");
        self::fixture("INSERT INTO 202_ips SET ip_id=6, ip_address='3'");
        self::fixture('INSERT INTO 202_clicks_advance SET click_id=100, ip_id=6');
        $this->click(100);
        $this->record(100, 'ORD-20');
        self::assertSame(1, $this->worker(mayBeEuropean: false)->sendDue(10, 5, time() + 1)['sent']);
        self::assertSame(['2001:db8::7', '2001:db8::7'], $this->asked, 'the IPv6 address at preparation and handoff');

        // The real check: GeoIP cannot place a click with no address, so it is held back.
        $this->click(101);
        $this->record(101, 'ORD-21');
        $real = new DestinationQueue(new Connection(self::$db), $this->store());
        self::assertSame(1, $real->sendDue(10, 5, time() + 1)['withheld']);
        self::assertSame('withheld', self::deliveries($id)[1]['status']);
    }

    public function testAnUnpaidOrReplacedConversionIsNotSent(): void
    {
        $id = $this->destination();
        $this->click(100);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'payout' => '5', 'transaction_id' => 'LEAD-1', 'source' => 'api', 'payable' => false,
        ], MatchMethod::CLICK_ID);
        self::assertSame([], self::deliveries($id), 'a row that is not paid is not a sale');

        $this->click(101);
        $convId = $this->record(101, 'ORD-22');
        self::fixture("UPDATE 202_conversion_logs SET superseded_by=999 WHERE conv_id=$convId");
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['cancelled']);
        self::assertSame([], $this->bodies);
    }

    public function testAReplacingConversionReusesTheTransactionIdOfTheOneItReplaced(): void
    {
        $this->destination();
        $this->campaign(32, null, 'replace');
        $this->click(103, 32);
        $this->record(103, 'ORD-40');
        $this->worker()->sendDue(10, 5, time() + 1);
        $second = $this->record(103, 'ORD-41');
        // GA4 keeps the purchase it received first, so the replacing one is not sent again under its id.
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['withheld']);
        self::assertSame(['ORD-40'], array_map(static fn (array $b): string => $b['events'][0]['params']['transaction_id'], $this->bodies), 'GA4 counts the sale once');
        self::assertStringContainsString('replaces', (string) self::$db->query("SELECT last_error FROM 202_destination_deliveries WHERE conv_id = $second")->fetch_row()[0]);
        $pixel = TrafficSourcePixels::withConversionEventId(new Connection(self::$db), [], 1, 103, $second, 'ORD-41');
        self::assertSame('ORD-40', $pixel[TrafficSourcePixels::EVENT_ID], 'the browser pixel names the sale as the server event does');

        // Positive control: a campaign that adds every conversion sends each under its own id.
        $this->click(104);
        $this->record(104, 'ORD-42');
        $this->record(104, 'ORD-43');
        $this->worker()->sendDue(10, 5, time() + 3);
        self::assertSame(['ORD-42', 'ORD-43'], array_map(static fn (array $b): string => $b['events'][0]['params']['transaction_id'], array_slice($this->bodies, 1)));
    }

    public function testTheFactsCarryTheVisitorsAddressOnlyUnmaskedAndWithUserDataAndThePageTheClickCameFrom(): void
    {
        $perClick = [
            '202_clicks_visitor', '202_identity_observations', '202_click_consent_refusals', '202_clicks_tracking',
            '202_clicks_record', '202_clicks_rotator',
        ];
        foreach ($perClick as $t) {
            self::fixture("DELETE FROM $t WHERE click_id BETWEEN 100 AND 130");
        }
        self::fixture("INSERT INTO 202_site_urls SET site_url_id=11, site_domain_id=1, site_url_address='https://shop.example.com/spring?utm_source=chatgpt&email=jane%40example.com#top'");
        self::fixture("INSERT INTO 202_site_urls SET site_url_id=12, site_domain_id=1, site_url_address='https://track.example.com/tracking202/redirect/dl.php?t202id=7'");
        self::fixture("INSERT INTO 202_site_urls SET site_url_id=13, site_domain_id=1, site_url_address='ftp://files.example.com/receipt'");
        self::fixture("INSERT INTO 202_site_urls SET site_url_id=14, site_domain_id=1, site_url_address='https://jane:pw@shop.example.com:8443/spring;jsessionid=AB12/checkout?x=1'");
        self::fixture("INSERT INTO 202_site_urls SET site_url_id=15, site_domain_id=1, site_url_address='https://shop.example.com/" . str_repeat('a', 2030) . "'");
        self::fixture("INSERT INTO 202_ips SET ip_id=5, ip_address='198.51.100.7'");
        self::fixture("INSERT INTO 202_ips SET ip_id=6, ip_address='198.51.100.0'");
        self::fixture("INSERT INTO 202_ips SET ip_id=7, ip_address='10.0.0.9'");
        self::fixture("INSERT INTO 202_ips SET ip_id=8, ip_address='100.64.0.9'");
        $this->campaign(33, null);
        self::fixture('UPDATE 202_aff_campaigns SET identity_signals=0 WHERE aff_campaign_id=33');
        $conn = new Connection(self::$db);
        $clicks = [
            // click => [ip_id, landing url id, outbound url id, campaign, what the click's own request carried]
            100 => [5, 11, 12, 30, 'cookie'],
            101 => [6, 0, 12, 30, 'cookie'],
            102 => [5, 0, 0, 30, 'page'],
            103 => [7, 13, 0, 30, 'cookie'],
            104 => [5, 14, 0, 30, 'refused'],
            105 => [5, 11, 0, 33, 'cookie'],
            107 => [8, 15, 0, 30, 'cookie'],
            108 => [5, 11, 0, 30, 'cookie'],
            109 => [5, 11, 0, 30, 'cookie'],
            110 => [5, 11, 0, 30, 'cookie'],
            111 => [5, 11, 0, 30, 'cookie'],
            112 => [5, 11, 0, 30, 'cookie'],
            113 => [5, 11, 0, 30, 'cookie'],
            114 => [5, 11, 0, 30, 'refused link'],
            115 => [5, 11, 0, 30, 'cookie'],
            116 => [5, 11, 0, 30, 'page'],
            117 => [5, 11, 0, 30, 'cookie'],
            118 => [5, 11, 0, 30, 'cookie'],
            119 => [5, 11, 0, 30, 'refused link'],
            120 => [5, 11, 0, 30, 'refused link'],
            121 => [5, 11, 0, 30, 'cookie'],
            122 => [5, 11, 0, 30, 'cookie'],
            123 => [5, 11, 0, 30, 'cookie'],
        ];
        $repo = new \Prosper202\Click\MysqlClickRepository($conn);
        $refusals = static fn (int $click): array => self::$db->query(
            "SELECT refused_at FROM 202_click_consent_refusals WHERE click_id=$click"
        )->fetch_all(MYSQLI_NUM);
        foreach ($clicks as $click => [$ip, $landing, $outbound, $campaign, $carried]) {
            if ($carried === 'refused link') {
                // A tracking link that refuses, through the click's one writer: every row and the refusal with them.
                $repo->recordClick(new \Prosper202\Click\ClickRecord(
                    clickId: $click,
                    userId: 1,
                    clickTime: self::CLICK_TIME,
                    affCampaignId: $campaign,
                    ppcAccountId: 70,
                    clickPayout: '2.5',
                    ipId: $ip,
                    recordsCampaignRows: false,
                    clickLandingSiteUrlId: $landing,
                    clickOutboundSiteUrlId: $outbound,
                    identity: \Prosper202\Identity\ClickIdentity::fromRequest(['p202_consent' => '0'], [], true),
                ));
                self::assertSame([[(string) self::CLICK_TIME]], $refusals($click), "click $click's refusal is stored");
                continue;
            }
            self::fixture("INSERT INTO 202_clicks_advance SET click_id=$click, ip_id=$ip");
            self::fixture("INSERT INTO 202_clicks_site SET click_id=$click, click_landing_site_url_id=$landing, click_outbound_site_url_id=$outbound");
            $this->click($click, $campaign);
            // The click path's own identity code, as dl.php and the landing scripts run it.
            $get = match ($carried) {
                'cookie' => [],
                'page' => ['p202lpid' => str_pad((string) $click, 32, 'a7', STR_PAD_LEFT)],
                'refused' => ['p202_consent' => '0'],
            };
            $identity = \Prosper202\Identity\ClickIdentity::fromRequest($get, [], true, $carried === 'cookie');
            $identity->attach($conn, 1, $click, self::CLICK_TIME);
        }
        // A re-click of 110 refuses consent, one of 111 gives it: the address is the latest visit's, and so is the consent asked.
        // Each click is a visitor's own: a refusal withdraws every click of the visitor (VisitorWithdrawalIntegrationTest).
        $cookieOf = static fn (int $click): array => ['p202vid' => str_pad((string) $click, 32, 'b8', STR_PAD_LEFT)];
        foreach ([110 => ['p202_consent' => '0'], 111 => [], 112 => []] as $click => $get) {
            \Prosper202\Identity\ClickIdentity::fromRequest([], $cookieOf($click), true, false)->attach($conn, 1, $click, self::CLICK_TIME);
            self::fixture("INSERT INTO 202_clicks SET click_id=$click, user_id=1, aff_campaign_id=30, ppc_account_id=70, click_payout=2.5, click_cpc=0, click_lead=0, click_time=" . (self::CLICK_TIME + 100));
            \Prosper202\Identity\ClickIdentity::fromRequest($get, $cookieOf($click), true, false)->attach($conn, 1, $click, self::CLICK_TIME + 100);
        }
        // The same second, through the real re-click (a visit in a second the click has a row at rewrites it):
        // 113 consented and then refuses, 114 refused and then consents.
        $reClick = static function (int $click, array $get, int $time) use ($repo, $cookieOf): void {
            $repo->recordReClick(new \Prosper202\Click\ClickRecord(
                clickId: $click,
                userId: 1,
                clickTime: $time,
                affCampaignId: 30,
                ppcAccountId: 70,
                clickPayout: '2.5',
                ipId: 5,
                recordsCampaignRows: false,
                rotator: new \Prosper202\Click\RotatorRoute(1, 1, 1),
                identity: \Prosper202\Identity\ClickIdentity::fromRequest($get, $cookieOf($click), true, false),
            ), static fn (): int => 0);
        };
        foreach ([113 => ['p202_consent' => '0'], 114 => []] as $click => $get) {
            $reClick($click, $get, self::CLICK_TIME);
        }
        $rows = self::$db->query('SELECT MAX(n) FROM (SELECT COUNT(*) AS n FROM 202_clicks WHERE click_id IN (113, 114)'
            . ' GROUP BY click_id) AS per_click')->fetch_row()[0];
        self::assertSame(1, (int) $rows, 'each re-click was in its first visit\'s second: one row');
        // 115's landing page withholds consent after the tracking template's hit gave a cookie: the same visit,
        // no new row.
        \Prosper202\Identity\ClickIdentity::fromRequest(['p202_consent' => '0'], $cookieOf(115), true, false)
            ->withdrawIfWithheld($conn, 1, 115, self::CLICK_TIME);
        // 116 was marked by its landing page id alone, and the page then withholds.
        $withheld = \Prosper202\Identity\ClickIdentity::fromRequest(['p202_consent' => '0'], [], true, false);
        $withheld->withdrawIfWithheld($conn, 1, 116, self::CLICK_TIME);
        // A refusal holds for the whole visit: a later request of it that names no p202_consent (the landing
        // page's, absent meaning given) leaves its mark and gives nothing back. 119's tracking link refused.
        $page = static fn (string $lpid): \Prosper202\Identity\ClickIdentity
            => \Prosper202\Identity\ClickIdentity::fromRequest(['p202lpid' => str_repeat($lpid, 16)], [], true, false);
        $marked = static fn (int $click, int $at): int => (int) self::$db->query(
            "SELECT COUNT(*) FROM 202_identity_observations WHERE click_id=$click AND signal_type='lpid'"
            . " AND observed_at >= $at"
        )->fetch_row()[0];
        self::assertNotNull($page('c1')->attach($conn, 1, 119, self::CLICK_TIME), 'the page\'s request was linked');
        self::assertSame(1, $marked(119, self::CLICK_TIME), 'and left its mark at the visit\'s time');
        self::assertSame([[(string) self::CLICK_TIME]], $refusals(119), 'a later request does not take a refusal away');
        // 120 refused, and is clicked again later, consenting: the same click, so the refusal stands.
        $reClick(120, [], self::CLICK_TIME + 100);
        self::assertSame([[(string) self::CLICK_TIME]], $refusals(120), 'a consenting visit takes nothing away');
        // 121's landing page withholds, and a later request of the page names no consent.
        $withheld->withdrawIfWithheld($conn, 1, 121, self::CLICK_TIME);
        self::assertNotNull($page('c2')->attach($conn, 1, 121, self::CLICK_TIME));
        self::assertSame(1, $marked(121, self::CLICK_TIME));
        // 122 is clicked again later and refuses; the page that visit lands on names no consent.
        $reClick(122, ['p202_consent' => '0'], self::CLICK_TIME + 100);
        self::assertNotNull($page('c3')->attach($conn, 1, 122, self::CLICK_TIME + 100));
        self::assertSame(1, $marked(122, self::CLICK_TIME + 100));
        // 123's refusing re-click is stamped before the visit it follows (a web server's clock): the refusal
        // holds for the click whatever its time, and keeps that time for the record; a late request of the
        // latest visit then marks it.
        $reClick(123, [], self::CLICK_TIME + 100);
        $reClick(123, ['p202_consent' => '0'], self::CLICK_TIME + 50);
        $what = 'stored with the refusing request\'s time';
        self::assertSame([[(string) (self::CLICK_TIME + 50)]], $refusals(123), $what);
        self::assertNotNull($page('c4')->attach($conn, 1, 123, self::CLICK_TIME + 100));
        self::assertSame(1, $marked(123, self::CLICK_TIME + 100));
        self::assertSame([], $refusals(100), 'a click that never withheld consent stores no refusal');
        self::assertSame([], $refusals(111), 'nor does one clicked again with consent');
        // A withdrawal that meets a lock: one that clears is waited out (117); one that does not is the
        // caller's failure, never a log line with the mark left standing (118); its refusal is stored first.
        $open = static function (): \mysqli {
            return new \mysqli(
                (string) getenv('P202_TEST_DB_HOST'),
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        };
        $impatient = $open();
        $impatient->query('SET SESSION innodb_lock_wait_timeout = 1');
        $hold = static function (int $click, int $idleSeconds) use ($open): \mysqli {
            $holder = $open();
            $holder->query('SET SESSION wait_timeout = ' . $idleSeconds);
            $holder->query('START TRANSACTION');
            $held = $holder->query("SELECT 1 FROM 202_identity_observations WHERE click_id=$click FOR UPDATE");
            self::assertGreaterThan(0, $held->num_rows, 'the mark is held');

            return $holder;
        };
        // The server closes 117's holder after two idle seconds; the first try has timed out by then.
        $transient = $hold(117, 2);
        $started = microtime(true);
        $withheld->withdrawIfWithheld(new Connection($impatient), 1, 117, self::CLICK_TIME);
        self::assertGreaterThan(0.9, microtime(true) - $started, 'the first try met the lock');
        unset($transient);
        $holder = $hold(118, 600);
        $thrown = null;
        try {
            $withheld->withdrawIfWithheld(new Connection($impatient), 1, 118, self::CLICK_TIME);
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        $holder->query('ROLLBACK');
        $holder->close();
        $impatient->close();
        self::assertNotNull($thrown, 'a withdrawal that could not be made is thrown, not logged');
        self::assertTrue(Connection::isRetryableLockError($thrown), 'and it is the lock that is thrown');
        $standing = (int) self::$db->query('SELECT COUNT(*) FROM 202_identity_observations WHERE click_id=118'
            . " AND signal_type='vid' AND observed_at >= " . self::CLICK_TIME)->fetch_row()[0];
        self::assertSame(1, $standing, '118\'s mark could not be taken back');
        self::assertSame([[(string) self::CLICK_TIME]], $refusals(118), 'and its refusal is stored all the same');
        self::assertSame([[(string) self::CLICK_TIME]], $refusals(117), 'the one that cleared stored the refusal too');
        // The refused click is linked afterwards by a customer id its conversion names (the v3 customer_ref path).
        self::assertNotNull(\Prosper202\Identity\ClickIdentity::trustedCustomer('crm-104')->attachToStoredClick($conn, 104), 'the customer link was written');
        $facts = [];
        $type = $this->capturing($facts);
        $store = new DestinationStore(new Connection(self::$db), [Ga4Destination::TYPE => $type]);
        $create = static fn (array $settings): int => (int) $store->create(1, Ga4Destination::TYPE, 'Store GA4', $settings + ['measurement_id' => 'G-ABC123'], ['api_secret' => self::SECRET], time())['destination_id'];
        $queue = static fn (): DestinationQueue => new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);

        $on = $create(['send_user_data' => true]);
        $ids = ['ORD-60' => $this->record(100, 'ORD-60'), '' => $this->record(101, ''), 'ORD-62' => $this->record(102, 'ORD-62')];
        $converting = [
            103, 104, 105, 107, 108, 109, 110, 111, 112, 113, 114, 115, 116, 117, 118, 119, 120, 121, 122, 123,
        ];
        foreach ($converting as $click) {
            $conv = $this->record($click, 'ORD-' . $click);
            if ($click === 108) {
                // A campaign id that names another account's campaign reads as no campaign (CLAUDE.md #27).
                self::fixture("UPDATE 202_conversion_logs SET campaign_id=40 WHERE conv_id=$conv");
            } elseif ($click === 109) {
                self::fixture("UPDATE 202_conversion_logs SET campaign_id=999 WHERE conv_id=$conv");
            }
        }
        // A later row of another account under 112's id: its latest visit is not the account's, and reads as none (CLAUDE.md #27).
        self::fixture('INSERT INTO 202_clicks SET click_id=112, user_id=2, aff_campaign_id=40, ppc_account_id=70, click_payout=2.5, click_cpc=0, click_lead=0, click_time=' . (self::CLICK_TIME + 500));
        // A browser mark as new as that visit sits under the same click id (observations carry no account): only
        // the account tie on the latest-visit read keeps it from standing in for a visit of account 1.
        $foreign = self::CLICK_TIME + 500;
        self::fixture('UPDATE 202_identity_observations SET observed_at=' . $foreign
            . " WHERE click_id=112 AND signal_type='vid'");
        $marks = self::$db->query('SELECT COUNT(*) FROM 202_identity_observations WHERE click_id=112'
            . " AND signal_type='vid' AND observed_at >= $foreign")->fetch_row()[0];
        self::assertGreaterThan(0, (int) $marks, 'the mark is there to be read');
        $run = $queue()->sendDue(30, 5, time() + 1);
        $by = [];
        foreach ($facts as $f) {
            $by[$f->clickId] = $f;
        }
        // A visitor who refused, on the visit or on a request of it, is sent nothing: the delivery is
        // withheld and says why. Reports still count the conversion.
        $refusedVisits = [113, 114, 115, 116, 117, 118, 119, 120, 121, 122, 123];
        self::assertSame(['sent' => 12, 'withheld' => 11], ['sent' => $run['sent'], 'withheld' => $run['withheld']]);
        $why = self::$db->query('SELECT c.click_id, d.status, d.last_error FROM 202_destination_deliveries d'
            . ' JOIN 202_conversion_logs c ON c.conv_id = d.conv_id WHERE d.destination_id = ' . $on
            . ' AND c.click_id IN (' . implode(',', $refusedVisits) . ') ORDER BY c.click_id')->fetch_all(MYSQLI_ASSOC);
        self::assertSame($refusedVisits, array_map('intval', array_column($why, 'click_id')));
        foreach ($why as $row) {
            $what = 'nothing of click ' . $row['click_id'] . ' is sent';
            self::assertArrayNotHasKey((int) $row['click_id'], $by, $what);
            self::assertSame('withheld', $row['status']);
            $what = 'and it says the visitor refused';
            self::assertStringStartsWith(DestinationQueue::REFUSED, (string) $row['last_error'], $what);
        }
        self::assertSame('198.51.100.7', $by[100]->ipAddress, 'the positive control: an unmasked address, user data on');
        self::assertNull($by[101]->ipAddress, 'an address stored masked is not the visitor\'s');
        self::assertNull($by[103]->ipAddress, 'a private address names no one a platform could match');
        self::assertNull($by[104]->ipAddress, 'a click whose request left no browser mark sends no address, even once a customer id links it');
        self::assertNull($by[107]->ipAddress, 'a shared (carrier-grade NAT) address names no visitor');
        self::assertNull($by[108]->ipAddress, 'a campaign of another account is no campaign');
        self::assertNull($by[109]->ipAddress, 'nor is a campaign that is gone');
        self::assertSame('198.51.100.7', $by[100]->ipAddress, 'the positive control for the visitor cookie');
        self::assertNull($by[110]->ipAddress, 'a re-click that left no mark sends no address, whatever an earlier visit gave');
        self::assertSame('198.51.100.7', $by[111]->ipAddress, 'and a re-click that gave it sends the address');
        self::assertNull($by[112]->ipAddress, 'another account\'s latest visit is no visit of it, whatever its mark');
        $refusedClick = array_column($why, 'last_error', 'click_id')[120];
        $what = 'a later visit of a refused click that consents is withheld all the same';
        self::assertSame(self::BY_CLICK, $refusedClick, $what);
        self::assertNull($by[105]->ipAddress, 'nor one whose campaign has identity capture off');
        self::assertSame('198.51.100.7', $by[102]->ipAddress, 'and for the landing page id');
        self::assertSame('https://shop.example.com/spring', $by[100]->pageUrl, 'the landing page, without what its query and fragment carry');
        self::assertSame('https://track.example.com/tracking202/redirect/dl.php', $by[101]->pageUrl, 'else the tracking link, without its subids');
        self::assertNull($by[102]->pageUrl, 'no page stored, none guessed');
        self::assertNull($by[103]->pageUrl, 'a stored address that is not an http(s) URL is no page');
        self::assertSame('https://shop.example.com:8443/spring/checkout', $by[104]->pageUrl, 'no user:password@, no ;path parameters, the port kept');
        self::assertNull($by[107]->pageUrl, 'a page longer than PAGE_URL_CHARS is none, not cut into another page');
        self::assertNull($by[100]->userAgent, 'no click stores one');
        self::assertSame(['ORD-60', 'P202-' . $ids[''], 'ORD-62'], [$by[100]->transactionId, $by[101]->transactionId, $by[102]->transactionId]);
        self::assertSame('P202-' . $ids[''], TrafficSourcePixels::withConversionEventId(new Connection(self::$db), [], 1, 101, $ids[''], '')[TrafficSourcePixels::EVENT_ID]);

        $this->store()->update(1, $on, ['enabled' => false], time());
        $facts = [];
        $off = $create([]);
        $denied = $create(['send_user_data' => true, 'consent' => ['ad_user_data' => 'denied']]);
        $this->click(106);
        self::fixture('INSERT INTO 202_clicks_advance SET click_id=106, ip_id=5');
        \Prosper202\Identity\ClickIdentity::fromRequest([], [], true)->attach($conn, 1, 106, self::CLICK_TIME);
        $this->record(106, 'ORD-63');
        self::assertSame(2, $queue()->sendDue(10, 5, time() + 2)['sent']);
        self::assertCount(2, $facts);
        foreach ($facts as $f) {
            self::assertSame(106, $f->clickId);
            self::assertNull($f->ipAddress, 'user data off, or ad_user_data denied: no address');
        }
        self::assertNotSame($off, $denied);
    }

    /**
     * A conversion whose own request withheld consent (a thank-you page's
     * pixel with p202_consent=0, after a click that consented) is sent to no
     * destination: its delivery is withheld and says the visitor refused, a
     * send again checks again, and the install still records it. The
     * refusal refuses its click too (202_click_consent_refusals), so no other
     * conversion of that click is sent: not one recorded before it and not
     * yet sent, not one a later consenting visit credits, not a later one
     * whose request names no p202_consent. A repeat of the same conversion
     * that refuses tightens it; nothing loosens it.
     */
    public function testAConversionWhoseOwnRequestRefusedConsentIsSentToNoDestination(): void
    {
        foreach (['202_clicks_visitor', '202_identity_observations', '202_click_consent_refusals'] as $t) {
            self::fixture("DELETE FROM $t WHERE click_id BETWEEN 140 AND 149 OR click_id = 190");
        }
        self::fixture("INSERT INTO 202_ips SET ip_id=5, ip_address='198.51.100.7'");
        self::fixture("INSERT INTO 202_customers SET customer_id=9, user_id=1, primary_ref='crm-9',
            email='Jane.Doe@Example.com', phone='+1 555 123 4567',
            first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        $conn = new Connection(self::$db);
        $cookie = ['p202vid' => str_repeat('c9', 16)];
        foreach ([140, 141, 142, 143, 144, 145, 190] as $click) {
            self::fixture("INSERT INTO 202_clicks_advance SET click_id=$click, ip_id=5");
            $this->click($click);
            // The click's own request consented.
            \Prosper202\Identity\ClickIdentity::fromRequest([], $cookie, true, false)
                ->attach($conn, 1, $click, self::CLICK_TIME);
        }
        $facts = [];
        $store = new DestinationStore($conn, [Ga4Destination::TYPE => $this->capturing($facts)]);
        $settings = ['measurement_id' => 'G-ABC123', 'send_user_data' => true, 'user_id_source' => 'customer'];
        $secret = ['api_secret' => self::SECRET];
        $created = $store->create(1, Ga4Destination::TYPE, 'Store GA4', $settings, $secret, time());
        $on = (int) $created['destination_id'];
        $queue = static fn (): DestinationQueue
            => new DestinationQueue($conn, $store, static fn (string $ip): bool => false);
        $repo = new MysqlConversionRepository($conn);
        $record = static function (int $click, string $tx, array $more = []) use ($repo): int {
            $data = ['click_id' => $click, 'payout' => '19.90', 'transaction_id' => $tx, 'source' => 'pixel'] + $more;
            $convId = (int) $repo->record(1, $data, MatchMethod::CLICK_ID)['convId'];
            self::fixture("UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=$convId");

            return $convId;
        };
        $refused = $record(140, 'ORD-W1', ['consent_withheld' => true]);
        $given = $record(141, 'ORD-W2', ['consent_withheld' => false]);
        $absent = $record(142, 'ORD-W3');
        $stored = static fn (int $convId): string => (string) self::$db->query(
            "SELECT consent_withheld FROM 202_conversion_logs WHERE conv_id=$convId"
        )->fetch_row()[0];
        self::assertSame(
            ['1', '0', '0'],
            [$stored($refused), $stored($given), $stored($absent)],
            'the refusal is on the row, with it'
        );
        $refusedClicks = static fn (): array => array_map('intval', array_column(self::$db->query(
            'SELECT click_id FROM 202_click_consent_refusals'
                . ' WHERE click_id BETWEEN 140 AND 149 OR click_id = 190 ORDER BY click_id'
        )->fetch_all(MYSQLI_NUM), 0));
        self::assertSame([140], $refusedClicks(), 'the refusing conversion refused its click; the others did not');
        // 143's conversion refuses, and before it is sent the visitor clicks again, consenting. The refusal
        // refused the click, so the later visit's conversion is withheld too.
        $early = $record(143, 'ORD-W4', ['consent_withheld' => true]);
        self::fixture('INSERT INTO 202_clicks SET click_id=143, user_id=1, aff_campaign_id=30, ppc_account_id=70,'
            . ' click_payout=2.5, click_cpc=0, click_lead=0, click_time=' . (self::CLICK_TIME + 100));
        \Prosper202\Identity\ClickIdentity::fromRequest([], $cookie, true, false)
            ->attach($conn, 1, 143, self::CLICK_TIME + 100);
        $later = $record(143, 'ORD-W5');
        // A repeat tightens and never loosens: 144 consents, then the same sale is reported again refusing
        // (a reloaded thank-you page) and again consenting; 145 refuses first, then consents.
        $tightened = $record(144, 'ORD-D1');
        self::assertSame($tightened, $record(144, 'ORD-D1', ['consent_withheld' => true]), 'the same conversion');
        $record(144, 'ORD-D1', ['consent_withheld' => false]);
        $kept = $record(145, 'ORD-D2', ['consent_withheld' => true]);
        $record(145, 'ORD-D2');
        $flags = [$stored($tightened), $stored($kept)];
        self::assertSame(['1', '1'], $flags, 'a refusing repeat tightens; nothing loosens');
        // 190: a consenting sale still pending, then another sale whose request refuses, then a later one
        // that names no p202_consent. The refusal holds the whole click back, the pending one included.
        $before = $record(190, 'ORD-C1');
        $byRequest = $record(190, 'ORD-C2', ['consent_withheld' => true]);
        $after = $record(190, 'ORD-C3');
        $flags = [$stored($before), $stored($byRequest), $stored($after)];
        self::assertSame(['0', '1', '0'], $flags, 'only C2 refused on its own request');
        $what = 'a refusing request, or a refusing repeat, refuses its click';
        self::assertSame([140, 143, 144, 145, 190], $refusedClicks(), $what);

        $run = $queue()->sendDue(10, 5, time() + 1);
        self::assertSame(['sent' => 2, 'withheld' => 8], ['sent' => $run['sent'], 'withheld' => $run['withheld']]);
        $by = [];
        foreach ($facts as $f) {
            $by[$f->convId] = $f;
        }
        $consented = [
            $given => 'a conversion that consented',
            $absent => 'one that named no p202_consent',
        ];
        foreach ($consented as $convId => $what) {
            self::assertSame('198.51.100.7', $by[$convId]->ipAddress, "the positive control: $what sends the address");
            $email = [hash('sha256', 'jane.doe@example.com')];
            self::assertSame($email, $by[$convId]->emailHashes, "and the hashed email ($what)");
            self::assertNotSame([], $by[$convId]->phoneHashes, "and the hashed phone ($what)");
            self::assertSame(9, $by[$convId]->customerId, "and the customer id ($what)");
        }
        $withheld = [
            $refused => 'a conversion whose request refused',
            $early => 'one sent after a later visit consented',
            $tightened => 'one a refusing repeat tightened',
            $kept => 'one a consenting repeat did not loosen',
            $byRequest => 'C2, whose request refused',
        ];
        $status = static fn (int $convId): array => self::$db->query(
            "SELECT status, last_error FROM 202_destination_deliveries WHERE destination_id=$on AND conv_id=$convId"
        )->fetch_assoc();
        foreach ($withheld as $convId => $what) {
            self::assertArrayNotHasKey($convId, $by, "$what sends nothing, not the event nor its click ids");
            self::assertSame('withheld', $status($convId)['status'], "$what is withheld");
            self::assertSame(
                DestinationQueue::REFUSED . ' on the conversion\'s request',
                $status($convId)['last_error'],
                "$what says the visitor refused"
            );
        }
        $byClick = [
            $later => 'a later visit\'s conversion of a click a conversion refused',
            $before => 'C1, recorded before C2 refused and not yet sent',
            $after => 'C3, a later sale naming no p202_consent',
        ];
        foreach ($byClick as $convId => $what) {
            self::assertArrayNotHasKey($convId, $by, "$what sends nothing");
            self::assertSame('withheld', $status($convId)['status'], "$what is withheld");
            self::assertSame(
                self::BY_CLICK,
                $status($convId)['last_error'],
                "$what says why"
            );
        }
        // Sent again, each is checked again and stays withheld.
        self::assertSame(8, $queue()->resend(1, $on, null, 'withheld', time() + 2)['queued']);
        $again = $queue()->sendDue(10, 5, time() + 3);
        self::assertSame(['sent' => 0, 'withheld' => 8], ['sent' => $again['sent'], 'withheld' => $again['withheld']]);
        self::assertCount(2, $facts, 'nothing more was sent');
        $counted = (int) self::$db->query('SELECT COUNT(*) FROM 202_conversion_logs'
            . ' WHERE (click_id BETWEEN 140 AND 145 OR click_id = 190)'
            . ' AND deleted = 0')->fetch_row()[0];
        self::assertSame(10, $counted, 'the install records every conversion, the refused ones too');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('consent_withheld must be true or false');
        $record(146, 'ORD-W6', ['consent_withheld' => '0']);
    }

    /**
     * A refusal on a visit of the click keeps every conversion of that
     * click from every destination, whichever visit it credits: one of a
     * refused visit, one of a later visit that consents, and one of an
     * earlier consenting visit when a later visit refuses before the send.
     * Another click starts fresh, and a campaign whose identity capture is
     * off is no refusal: their conversions are sent.
     */
    public function testARefusalOnTheClicksVisitIsSentToNoDestination(): void
    {
        // Every row a click id names, so the test runs again on the same database.
        $perClick = self::$db->query("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
            . " AND COLUMN_NAME = 'click_id' AND TABLE_NAME IN (SELECT TABLE_NAME FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE')")->fetch_all(MYSQLI_NUM);
        foreach (array_column($perClick, 0) as $t) {
            self::fixture("DELETE FROM `$t` WHERE click_id BETWEEN 155 AND 159");
        }
        self::fixture("INSERT INTO 202_ips SET ip_id=5, ip_address='198.51.100.7'");
        $this->campaign(33, null);
        self::fixture('UPDATE 202_aff_campaigns SET identity_signals=0 WHERE aff_campaign_id=33');
        $conn = new Connection(self::$db);
        $repo = new \Prosper202\Click\MysqlClickRepository($conn);
        $visit = static function (
            int $click,
            array $get,
            int $time,
            bool $again,
            int $campaign = 30
        ) use ($repo): void {
            $record = new \Prosper202\Click\ClickRecord(
                clickId: $click,
                userId: 1,
                clickTime: $time,
                affCampaignId: $campaign,
                ppcAccountId: 70,
                clickPayout: '2.5',
                ipId: 5,
                recordsCampaignRows: false,
                rotator: $again ? new \Prosper202\Click\RotatorRoute(1, 1, 1) : null,
                identity: \Prosper202\Identity\ClickIdentity::fromRequest($get, [], $campaign !== 33, false),
            );
            $again ? $repo->recordReClick($record, static fn (): int => 0) : $repo->recordClick($record);
        };
        $facts = [];
        $store = new DestinationStore($conn, [Ga4Destination::TYPE => $this->capturing($facts)]);
        $ga4 = ['measurement_id' => 'G-ABC123'];
        $created = $store->create(1, Ga4Destination::TYPE, 'Store GA4', $ga4, ['api_secret' => self::SECRET], time());
        $on = (int) $created['destination_id'];
        // 155 refuses, converts, and clicks again consenting before the send.
        $visit(155, ['p202_consent' => '0'], self::CLICK_TIME, false);
        $refusedVisit = $this->record(155, 'ORD-V1');
        $visit(155, [], self::CLICK_TIME + 100, true);
        $laterVisit = $this->record(155, 'ORD-V2');
        // 158 is a new click from the same address that does not refuse.
        $visit(158, [], self::CLICK_TIME + 200, false);
        $newClick = $this->record(158, 'ORD-V5');
        // 156 consents, converts, and clicks again refusing before the send.
        $visit(156, [], self::CLICK_TIME, false);
        $consentedVisit = $this->record(156, 'ORD-V3');
        $visit(156, ['p202_consent' => '0'], self::CLICK_TIME + 100, true);
        // 157 is on a campaign with identity capture off, and names no p202_consent.
        $visit(157, [], self::CLICK_TIME, false, 33);
        $captureOff = $this->record(157, 'ORD-V4');
        $stored = self::$db->query('SELECT click_id FROM 202_click_consent_refusals WHERE click_id = 157')->fetch_all();
        self::assertSame([], $stored, 'capture off stores no refusal');

        (new DestinationQueue($conn, $store, static fn (string $ip): bool => false))->sendDue(10, 5, time() + 1);
        $sent = array_map(static fn ($f): int => (int) $f->convId, $facts);
        $why = static fn (int $convId): string => (string) self::$db->query(
            "SELECT last_error FROM 202_destination_deliveries WHERE destination_id=$on AND conv_id=$convId"
        )->fetch_row()[0];
        $what = 'a refused visit\'s conversion is not sent after a later visit consents';
        self::assertNotContains($refusedVisit, $sent, $what);
        self::assertSame(self::BY_CLICK, $why($refusedVisit));
        self::assertNotContains($consentedVisit, $sent, 'a conversion is not sent once a later visit has refused');
        self::assertSame(self::BY_CLICK, $why($consentedVisit));
        $what = 'a later visit of a refused click that consents is not sent';
        self::assertNotContains($laterVisit, $sent, $what);
        self::assertSame(self::BY_CLICK, $why($laterVisit), $what);
        $what = 'the positive control: a new click that does not refuse is sent';
        self::assertContains($newClick, $sent, $what);
        self::assertContains($captureOff, $sent, 'a campaign with capture off is no refusal');
    }

    /**
     * On a campaign that pays the latest conversion, one that replaces a
     * refused conversion would be sent under the refused one's event id
     * (DestinationEventId): it is withheld too. One that replaces a
     * consenting conversion is sent.
     */
    public function testAConversionThatReplacesARefusedOneIsSentToNoDestination(): void
    {
        $this->campaign(34, null, 'replace');
        $facts = [];
        $conn = new Connection(self::$db);
        $store = new DestinationStore($conn, [Ga4Destination::TYPE => $this->capturing($facts)]);
        $ga4 = ['measurement_id' => 'G-ABC123'];
        $created = $store->create(1, Ga4Destination::TYPE, 'Store GA4', $ga4, ['api_secret' => self::SECRET], time());
        $on = (int) $created['destination_id'];
        $queue = static fn (): DestinationQueue
            => new DestinationQueue($conn, $store, static fn (string $ip): bool => false);
        $repo = new MysqlConversionRepository($conn);
        $record = static fn (int $click, string $tx, bool $refuses): int => (int) $repo->record(1, [
            'click_id' => $click, 'payout' => '19.90', 'transaction_id' => $tx, 'source' => 'pixel',
            'consent_withheld' => $refuses,
        ], MatchMethod::CLICK_ID)['convId'];
        $this->click(150, 34);
        $this->click(151, 34);
        $record(150, 'ORD-R1', true);
        $replacing = $record(150, 'ORD-R2', false);
        $record(151, 'ORD-R3', false);
        $control = $record(151, 'ORD-R4', false);
        $queue()->sendDue(10, 5, time() + 1);
        $sent = array_map(static fn ($f): int => (int) $f->convId, $facts);
        self::assertNotContains($replacing, $sent, 'a replacement of a refused sale is not sent under its name');
        self::assertContains($control, $sent, 'the positive control: a replacement of a consenting sale is');
        $why = (string) self::$db->query('SELECT last_error FROM 202_destination_deliveries'
            . " WHERE destination_id=$on AND conv_id=$replacing")->fetch_row()[0];
        self::assertSame(DestinationQueue::REFUSED . ' on a conversion this one replaced', $why);
    }

    /**
     * An event (`event=` on a pixel or postback) that reaches a goal: the
     * request's p202_consent is stored with the event, and every ledger row
     * its outcomes write carries it, first or again: a subject's first
     * event, a later one, a replay (an event older than the last), a replay
     * that renumbers events of one second, and a re-evaluation under a new
     * goal version. None of those rows is sent, and the refusing request
     * refuses its click: a consenting event's row on that click, before the
     * refusal or after it, is not sent either. A click no request of which
     * refused is.
     */
    public function testAGoalReachedByARefusingRequestIsSentToNoDestinationHoweverItIsWrittenAgain(): void
    {
        self::fixture("INSERT INTO 202_ips SET ip_id=5, ip_address='198.51.100.7'");
        $conn = new Connection(self::$db);
        foreach ([147, 148, 149, 152] as $click) {
            self::fixture("INSERT INTO 202_clicks_advance SET click_id=$click, ip_id=5");
            $this->click($click);
            \Prosper202\Identity\ClickIdentity::fromRequest([], [], true)->attach($conn, 1, $click, self::CLICK_TIME);
        }
        $facts = [];
        $store = new DestinationStore($conn, [Ga4Destination::TYPE => $this->capturing($facts)]);
        $ga4 = ['measurement_id' => 'G-ABC123'];
        $store->create(1, Ga4Destination::TYPE, 'Store GA4', $ga4, ['api_secret' => self::SECRET], time());
        $goal = static fn (string $name, string $event, int $amount, array $more = []): array
            => ['name' => $name, 'trigger' => ['event' => $event], 'value' => ['type' => 'fixed', 'amount' => $amount]]
                + $more;
        $this->campaignGoal(30, $goal('Signup', 'signup', 3));
        $purchase = $this->campaignGoal(30, $goal('Purchase', 'purchase', 10));
        $this->campaignGoal(30, $goal('Buy', 'buy', 2, ['repeat' => ['mode' => 'each', 'max' => 10]]));
        $engine = new \Prosper202\Goals\GoalEngine($conn);
        $ingest = static function (int $click, string $event, array $get, int $at) use ($engine): void {
            $engine->ingest(1, $engine->clickSubject(1, $click), [
                \Prosper202\Goals\WebEvents::fromQuery(['event' => $event] + $get, '', $at, true),
            ], MatchMethod::CLICK_ID);
        };
        $now = self::CLICK_TIME + 1000;
        $ingest(147, 'purchase', ['p202_consent' => '0'], $now);
        $ingest(148, 'purchase', [], $now);
        // 149: a consenting signup, then a refusing purchase (a later event), then a refusing
        // trial older than both (a replay).
        $ingest(149, 'signup', [], $now + 20);
        $ingest(149, 'purchase', ['p202_consent' => '0'], $now + 30);
        $this->campaignGoal(30, $goal('Trial', 'trial', 1));
        $ingest(149, 'trial', ['p202_consent' => '0'], $now + 10);
        // 152: a refusing pixel and then a consenting one in the same second; the tie is broken by event id,
        // so the second sorts first and the refusing one is renumbered and written again.
        $ingest(152, 'buy', ['event_id' => 'b-refusing', 'p202_consent' => '0'], $now);
        $ingest(152, 'buy', ['event_id' => 'a-consenting'], $now);
        // A later sale on 152 whose request names no p202_consent.
        $ingest(152, 'buy', ['event_id' => 'c-later'], $now + 40);
        // A new version of Purchase, applied: 147's and 148's rows are retired and written again.
        $definition = \Prosper202\Goals\GoalDefinition::parse($goal('Purchase', 'purchase', 11));
        $this->goals->addVersion(1, $purchase, $definition, 2);
        self::assertTrue($engine->reevaluate(1, $purchase, null, true)['applied']);

        $live = static fn (int $click): array => array_column(self::$db->query(
            'SELECT o.event_id, c.consent_withheld FROM 202_goal_outcomes o'
                . ' JOIN 202_conversion_logs c ON c.conv_id = o.conversion_id'
                . " WHERE c.click_id = $click AND c.deleted = 0 AND o.superseded_by IS NULL ORDER BY o.event_id"
        )->fetch_all(MYSQLI_ASSOC), 'consent_withheld', 'event_id');
        $stored = static fn (int $click): array => array_column(self::$db->query(
            "SELECT event_id, consent_withheld FROM 202_goal_events WHERE subject_type = 'click'"
                . " AND subject_id = $click"
                . ' ORDER BY event_id'
        )->fetch_all(MYSQLI_ASSOC), 'consent_withheld', 'event_id');
        self::assertSame(['1'], array_values($stored(147)), 'the refusal is stored with its event');
        self::assertSame(['1'], array_values($live(147)), 'a re-evaluation writes the refused sale again refused');
        self::assertSame(['0'], array_values($live(148)), 'the positive control: a consenting one stays consenting');
        $byName = array_column(self::$db->query(
            'SELECT event_name, consent_withheld FROM 202_conversion_logs WHERE click_id = 149 AND deleted = 0'
                . ' AND superseded_by IS NULL'
        )->fetch_all(MYSQLI_ASSOC), 'consent_withheld', 'event_name');
        ksort($byName);
        self::assertSame(['purchase' => '1', 'signup' => '0', 'trial' => '1'], $byName, 'a later event and a replay');
        $what = 'a renumbering replay keeps each event\'s own';
        self::assertSame(['a-consenting' => '0', 'b-refusing' => '1', 'c-later' => '0'], $live(152), $what);
        $refusedClicks = array_map('intval', array_column(self::$db->query('SELECT click_id'
            . ' FROM 202_click_consent_refusals WHERE click_id IN (147, 148, 149, 152) ORDER BY click_id')
            ->fetch_all(MYSQLI_NUM), 0));
        $what = 'a refusing event refuses its click; 148 consented throughout';
        self::assertSame([147, 149, 152], $refusedClicks, $what);

        $queue = new DestinationQueue($conn, $store, static fn (string $ip): bool => false);
        $queue->sendDue(30, 5, time() + 1);
        $sent = array_map(static fn ($f): int => (int) $f->convId, $facts);
        $refusedRows = array_map('intval', array_column(self::$db->query(
            'SELECT conv_id FROM 202_conversion_logs WHERE click_id IN (147, 148, 149, 152) AND deleted = 0'
                . ' AND superseded_by IS NULL'
                . ' AND consent_withheld = 1'
        )->fetch_all(MYSQLI_NUM), 0));
        $unrefusedClickRows = array_map('intval', array_column(self::$db->query(
            'SELECT conv_id FROM 202_conversion_logs WHERE click_id = 148 AND deleted = 0'
                . ' AND superseded_by IS NULL'
        )->fetch_all(MYSQLI_NUM), 0));
        self::assertCount(4, $refusedRows, 'one live row per refused event');
        self::assertSame([], array_values(array_intersect($refusedRows, $sent)), 'no refused row is sent');
        sort($sent);
        sort($unrefusedClickRows);
        self::assertNotSame([], $unrefusedClickRows);
        self::assertSame($unrefusedClickRows, $sent, 'only the rows of the click that never refused are sent:'
            . ' not 149\'s consenting signup before the refusal, nor 152\'s consenting sales before and after it');
    }

    /**
     * A goal event reported again (the same event id, a reloaded pixel or a
     * retried postback) by a request that refuses tightens the stored event
     * and the conversion its outcome wrote, and refuses its click, so a
     * later event of that click is not sent either; a repeat that consents
     * loosens nothing. An event that refuses and reaches no goal refuses its
     * click too.
     */
    public function testARepeatedGoalEventThatRefusesTightens(): void
    {
        $conn = new Connection(self::$db);
        foreach ([160, 161, 191] as $click) {
            $this->click($click);
        }
        $facts = [];
        $store = new DestinationStore($conn, [Ga4Destination::TYPE => $this->capturing($facts)]);
        $ga4 = ['measurement_id' => 'G-ABC123'];
        $store->create(1, Ga4Destination::TYPE, 'Store GA4', $ga4, ['api_secret' => self::SECRET], time());
        $goal = static fn (int $amount): array
            => ['name' => 'Order', 'trigger' => ['event' => 'order'],
                'value' => ['type' => 'fixed', 'amount' => $amount]];
        $this->campaignGoal(30, $goal(4));
        $engine = new \Prosper202\Goals\GoalEngine($conn);
        $ingest = static function (int $click, string $id, array $get) use ($engine): void {
            $engine->ingest(1, $engine->clickSubject(1, $click), [
                \Prosper202\Goals\WebEvents::fromQuery(
                    ['event' => 'order', 'event_id' => $id] + $get,
                    '',
                    self::CLICK_TIME + 500,
                    true
                ),
            ], MatchMethod::CLICK_ID);
        };
        $flags = static fn (int $click): array => [
            (string) self::$db->query("SELECT consent_withheld FROM 202_goal_events WHERE subject_type = 'click'"
                . " AND subject_id = $click")->fetch_row()[0],
            (string) self::$db->query("SELECT consent_withheld FROM 202_conversion_logs WHERE click_id = $click"
                . ' AND deleted = 0 AND superseded_by IS NULL')->fetch_row()[0],
        ];
        $ingest(160, 'e-1', []);
        self::assertSame(['0', '0'], $flags(160));
        $ingest(160, 'e-1', ['p202_consent' => '0']);
        self::assertSame(['1', '1'], $flags(160), 'a refusing repeat tightens the event and its conversion');
        $ingest(160, 'e-1', []);
        self::assertSame(['1', '1'], $flags(160), 'a consenting repeat does not loosen');
        $ingest(161, 'e-2', ['p202_consent' => '0']);
        $ingest(161, 'e-2', []);
        self::assertSame(['1', '1'], $flags(161), 'refused first, it stays refused');
        // After the refusing repeat, a later event on 160 that reaches another goal, naming no p202_consent;
        // and on 191 an event that refuses and reaches no goal, then one that does.
        $this->campaignGoal(30, ['name' => 'Upsell', 'trigger' => ['event' => 'upsell'],
            'value' => ['type' => 'fixed', 'amount' => 2]]);
        $event = static fn (int $click, string $name, string $id, array $get) => $engine->ingest(
            1,
            $engine->clickSubject(1, $click),
            [\Prosper202\Goals\WebEvents::fromQuery(
                ['event' => $name, 'event_id' => $id] + $get,
                '',
                self::CLICK_TIME + 600,
                true
            )],
            MatchMethod::CLICK_ID
        );
        $event(160, 'upsell', 'e-3', []);
        $event(191, 'browse', 'e-4', ['p202_consent' => '0']);
        self::assertSame('0', (string) self::$db->query('SELECT COUNT(*) FROM 202_conversion_logs WHERE click_id = 191')
            ->fetch_row()[0], 'the refusing event reached no goal');
        $event(191, 'upsell', 'e-5', []);
        $later = array_map('intval', array_column(self::$db->query('SELECT conv_id FROM 202_conversion_logs'
            . " WHERE click_id IN (160, 191) AND event_name = 'upsell' AND deleted = 0 AND consent_withheld = 0")
            ->fetch_all(MYSQLI_NUM), 0));
        self::assertCount(2, $later, 'two later consenting conversions, one per click');
        $refusedClicks = array_map('intval', array_column(self::$db->query('SELECT click_id'
            . ' FROM 202_click_consent_refusals WHERE click_id IN (160, 161, 191) ORDER BY click_id')
            ->fetch_all(MYSQLI_NUM), 0));
        self::assertSame([160, 161, 191], $refusedClicks, 'each refusing request refused its click');

        (new DestinationQueue($conn, $store, static fn (string $ip): bool => false))->sendDue(30, 5, time() + 1);
        self::assertSame([], $facts, 'none of them is sent, the later consenting ones of a refused click included');
    }

    /**
     * A goal conversion written again (a re-evaluation) credits the visit the
     * row it replaces credited, not the click's latest, which reports and an
     * offline file read as its click time; and it is not sent, since a visit
     * of its click refused (a later consenting visit gives nothing back).
     */
    public function testAGoalRowWrittenAgainCreditsTheVisitTheFirstDid(): void
    {
        $conn = new Connection(self::$db);
        $perClick = self::$db->query("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
            . " AND COLUMN_NAME = 'click_id' AND TABLE_NAME IN (SELECT TABLE_NAME FROM information_schema.TABLES"
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE')")->fetch_all(MYSQLI_NUM);
        foreach (array_column($perClick, 0) as $t) {
            self::fixture("DELETE FROM `$t` WHERE click_id = 163");
        }
        $repo = new \Prosper202\Click\MysqlClickRepository($conn);
        $visit = static function (array $get, int $time, bool $again) use ($repo): void {
            $record = new \Prosper202\Click\ClickRecord(
                clickId: 163,
                userId: 1,
                clickTime: $time,
                affCampaignId: 30,
                ppcAccountId: 70,
                clickPayout: '2.5',
                ipId: 5,
                recordsCampaignRows: false,
                rotator: $again ? new \Prosper202\Click\RotatorRoute(1, 1, 1) : null,
                identity: \Prosper202\Identity\ClickIdentity::fromRequest($get, [], true, false),
            );
            $again ? $repo->recordReClick($record, static fn (): int => 0) : $repo->recordClick($record);
        };
        $facts = [];
        $store = new DestinationStore($conn, [Ga4Destination::TYPE => $this->capturing($facts)]);
        $ga4 = ['measurement_id' => 'G-ABC123'];
        $store->create(1, Ga4Destination::TYPE, 'Store GA4', $ga4, ['api_secret' => self::SECRET], time());
        $goal = static fn (int $amount): array
            => ['name' => 'Sale', 'trigger' => ['event' => 'sale'],
                'value' => ['type' => 'fixed', 'amount' => $amount]];
        $sale = $this->campaignGoal(30, $goal(4));
        $engine = new \Prosper202\Goals\GoalEngine($conn);
        $visit([], self::CLICK_TIME, false);
        $visit(['p202_consent' => '0'], self::CLICK_TIME + 100, true);
        $engine->ingest(1, $engine->clickSubject(1, 163), [
            \Prosper202\Goals\WebEvents::fromQuery(['event' => 'sale'], '', self::CLICK_TIME + 150, true),
        ], MatchMethod::CLICK_ID);
        $visit([], self::CLICK_TIME + 200, true);
        $this->goals->addVersion(1, $sale, \Prosper202\Goals\GoalDefinition::parse($goal(6)), 2);
        $engine->reevaluate(1, $sale, null, true);
        $live = self::$db->query('SELECT click_time FROM 202_conversion_logs WHERE click_id = 163'
            . ' AND deleted = 0 AND superseded_by IS NULL')->fetch_all(MYSQLI_NUM);
        self::assertSame([[(string) (self::CLICK_TIME + 100)]], $live, 'the new row credits the refusing visit');
        (new DestinationQueue($conn, $store, static fn (string $ip): bool => false))->sendDue(30, 5, time() + 1);
        self::assertSame([], $facts, 'and is not sent');
    }

    /**
     * Before the 1.9.80 upgrade adds 202_conversion_logs.consent_withheld a
     * refusal has nowhere to be kept with its row: the conversion is still
     * recorded, but queued for no destination (CLAUDE.md #11). A consenting
     * one is queued as before.
     */
    public function testARefusalThatCannotBeKeptWithItsRowQueuesNoDelivery(): void
    {
        $destination = $this->destination();
        $this->click(153);
        $this->click(154);
        // A connection of its own: the column's presence is remembered per connection.
        $db = new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
        self::fixture('ALTER TABLE 202_conversion_logs DROP COLUMN consent_withheld');
        try {
            $repo = new MysqlConversionRepository(new Connection($db));
            $refused = (int) $repo->record(1, ['click_id' => 153, 'payout' => '19.90', 'transaction_id' => 'ORD-U1',
                'source' => 'pixel', 'consent_withheld' => true], MatchMethod::CLICK_ID)['convId'];
            $given = (int) $repo->record(1, ['click_id' => 154, 'payout' => '19.90', 'transaction_id' => 'ORD-U2',
                'source' => 'pixel'], MatchMethod::CLICK_ID)['convId'];
        } finally {
            self::fixture('ALTER TABLE 202_conversion_logs ADD COLUMN consent_withheld'
                . " tinyint(1) unsigned NOT NULL DEFAULT '0' AFTER currency_basis");
            $db->close();
        }
        self::assertGreaterThan(0, $refused, 'the refused conversion is recorded');
        $queued = array_map('intval', array_column(self::deliveries($destination), 'conv_id'));
        self::assertNotContains($refused, $queued, 'and queued for no destination');
        self::assertContains($given, $queued, 'the positive control: a consenting one is queued');
    }

    /**
     * Without the table a click's refusal is kept in, a send cannot tell
     * whether the visitor refused: it sends nothing that time (CLAUDE.md
     * #11), and the run goes on to the next delivery (#24).
     */
    public function testASendThatCannotReadTheClicksRefusalsSendsNothingAndTheRunGoesOn(): void
    {
        self::fixture("INSERT INTO 202_ips SET ip_id=5, ip_address='198.51.100.7'");
        $conn = new Connection(self::$db);
        foreach ([145, 146] as $click) {
            self::fixture("INSERT INTO 202_clicks_advance SET click_id=$click, ip_id=5");
            $this->click($click);
            \Prosper202\Identity\ClickIdentity::fromRequest([], [], true)->attach($conn, 1, $click, self::CLICK_TIME);
        }
        $facts = [];
        $store = new DestinationStore($conn, [Ga4Destination::TYPE => $this->capturing($facts)]);
        $settings = ['measurement_id' => 'G-ABC123', 'send_user_data' => true];
        $store->create(1, Ga4Destination::TYPE, 'Store GA4', $settings, ['api_secret' => self::SECRET], time());
        $this->record(145, 'ORD-T1');
        $this->record(146, 'ORD-T2');
        self::fixture('RENAME TABLE 202_click_consent_refusals TO 202_click_consent_refusals_away');
        try {
            $queue = new DestinationQueue($conn, $store, static fn (string $ip): bool => false);
            $run = $queue->sendDue(10, 5, time() + 1);
        } finally {
            self::fixture('RENAME TABLE 202_click_consent_refusals_away TO 202_click_consent_refusals');
        }
        self::assertSame([], $facts, 'nothing is sent, the address least of all');
        self::assertSame(0, $run['sent']);
        self::assertSame(2, $run['retrying'], 'both deliveries were tried and wait for a later run');
    }

    /**
     * GA4's settings and credentials, with a send that keeps the facts it
     * was handed and calls nothing.
     *
     * @param list<\Prosper202\Destinations\ConversionFacts> $facts
     */
    private function capturing(array &$facts): \Prosper202\Destinations\DestinationType
    {
        return new class ($facts) implements \Prosper202\Destinations\DestinationType {
            private Ga4Destination $ga4;

            /** @param list<\Prosper202\Destinations\ConversionFacts> $facts */
            public function __construct(private array &$facts)
            {
                $this->ga4 = new Ga4Destination();
            }

            public function validate(array $settings, ?array $credentials): array
            {
                return $this->ga4->validate($settings, $credentials);
            }

            public function send(array $settings, array $credentials, \Prosper202\Destinations\ConversionFacts $facts, bool $test, int $now): \Prosper202\Destinations\SendResult
            {
                $this->facts[] = $facts;

                return new \Prosper202\Destinations\SendResult(true, false, 204, '');
            }

            public function settingKeys(): array
            {
                return $this->ga4->settingKeys();
            }

            public function credentialKeys(): array
            {
                return $this->ga4->credentialKeys();
            }

            public function host(array $settings): string
            {
                return $this->ga4->host($settings);
            }

            public function backfillDays(): int
            {
                return $this->ga4->backfillDays();
            }

            public function takesConsent(): bool
            {
                return true;
            }

            public function configured(array $settings): bool
            {
                return true;
            }

            public function hashEmail(?string $email): ?string
            {
                return $this->ga4->hashEmail($email);
            }

            public function hashPhone(?string $phone): ?string
            {
                return $this->ga4->hashPhone($phone);
            }

            public function formSettings(array $post, array $settings): array
            {
                return $this->ga4->formSettings($post, $settings);
            }

            public function label(array $settings): string
            {
                return $this->ga4->label($settings);
            }
        };
    }

    private function openAiStore(): DestinationStore
    {
        $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
        $transport = function (array $options): array {
            $this->bodies[] = json_decode((string) $options[CURLOPT_POSTFIELDS], true) + ['_url' => $options[CURLOPT_URL]];

            return (array_shift($this->answers) ?? []) + ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => '{}'];
        };

        return new DestinationStore(new Connection(self::$db), [OpenAiAdsDestination::TYPE => new OpenAiAdsDestination(new WebhookSender($guard, $transport))]);
    }

    public function testAChatGptAdsConversionIsQueuedWithTheSaleAndSentAsOneWebEvent(): void
    {
        self::fixture('DELETE FROM 202_ppc_accounts WHERE ppc_account_id IN (70, 71)');
        self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id=70, user_id=1, ppc_network_id=1, ppc_account_name='ChatGPT', ppc_account_deleted=0");
        self::fixture("INSERT INTO 202_ppc_accounts SET ppc_account_id=71, user_id=2, ppc_network_id=1, ppc_account_name='Theirs', ppc_account_deleted=0");
        self::fixture("INSERT INTO 202_site_urls SET site_url_id=11, site_domain_id=1, site_url_address='https://shop.example.com/spring'");
        self::fixture("INSERT INTO 202_customers SET customer_id=9, user_id=1, primary_ref='c-9', email=' Jane.Doe+promo@Gmail.com', phone='+1 555 123 4567',
            first_seen_time=1, last_activity_time=1, created_at=1, updated_at=1");
        $store = $this->openAiStore();
        $create = static fn (array $settings): int => (int) $store->create(1, OpenAiAdsDestination::TYPE, 'ChatGPT Ads', $settings + ['pixel_id' => 'px_4821'], ['conversions_api_key' => 'oai-capi-Key_0123456789abcdef'], time())['destination_id'];

        foreach ([
            'settings.consent' => ['consent' => ['ad_user_data' => 'granted']],
            'settings.ppc_account_id' => ['scope' => 'source', 'ppc_account_id' => 71],
        ] as $field => $settings) {
            try {
                $create($settings);
                self::fail('refused: ' . $field);
            } catch (\Prosper202\Destinations\DestinationInputException $e) {
                self::assertSame($field, $e->field);
            }
        }

        $all = $create(['scope' => 'all', 'send_user_data' => true]);
        $oppref = $create([]);
        $this->click(100);
        self::fixture('INSERT INTO 202_clicks_site SET click_id=100, click_landing_site_url_id=11');
        $convId = $this->record(100, 'ORD-70');
        self::fixture("UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=$convId");
        self::assertSame([[(string) $convId, 'pending']], array_map(static fn (array $r): array => [$r['conv_id'], $r['status']], self::deliveries($all)), 'queued in the conversion\'s transaction');

        $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
        $out = $queue->sendDue(10, 5, time() + 1);
        self::assertSame([1, 1], [$out['sent'], $out['withheld']]);
        self::assertStringContainsString('oppref', (string) self::deliveries($oppref)[0]['last_error'], 'scope oppref holds back a click without one');
        self::assertCount(1, $this->bodies);
        $body = $this->bodies[0];
        self::assertSame('https://bzr.openai.com/v1/events?pid=px_4821', $body['_url']);
        $event = $body['events'][0];
        self::assertSame(['ORD-70', 'order_created', 'web', 'https://shop.example.com/spring'], [$event['id'], $event['type'], $event['action_source'], $event['source_url']]);
        self::assertSame(['type' => 'contents', 'amount' => 1990, 'currency' => 'USD'], $event['data']);
        self::assertSame([hash('sha256', 'jane.doe+promo@gmail.com')], $event['user']['emails_sha256'], 'OpenAI\'s normalisation, not Google\'s');
        self::assertSame([hash('sha256', '15551234567')], $event['user']['phone_numbers_sha256']);

        // The positive control for scope oppref: a click that carries one is sent, its id unmodified.
        $this->click(102);
        self::fixture('DELETE FROM 202_google WHERE click_id=102');
        self::fixture("INSERT INTO 202_google SET click_id=102, gclid='', oppref='opp_7Hq2-Xk9_aZ'");
        self::fixture('INSERT INTO 202_clicks_site SET click_id=102, click_landing_site_url_id=11');
        $this->record(102, 'ORD-72');
        self::assertSame(2, $queue->sendDue(10, 5, time() + 1)['sent']);
        self::assertSame(['opp_7Hq2-Xk9_aZ', 'opp_7Hq2-Xk9_aZ'], array_map(static fn (array $b): ?string => $b['events'][0]['oppref'] ?? null, array_slice($this->bodies, 1)));
        self::assertSame('sent', self::deliveries($oppref)[1]['status']);
        $this->bodies = [];

        // A visitor who may be in Europe is withheld even with privacy Disabled: OpenAI has no field for their
        // consent to measurement.
        $this->click(101);
        $this->record(101, 'ORD-71');
        $eu = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => true);
        self::assertSame(2, $eu->sendDue(10, 5, time() + 2)['withheld']);
        $why = (string) self::deliveries($all)[2]['last_error'];
        self::assertStringContainsString('has no field that states their consent to measurement', $why);
        self::assertSame([], $this->bodies);

        try {
            $queue->backfill(1, $all, 8, time());
            self::fail('a backfill past 7 days is refused');
        } catch (\Prosper202\Destinations\DestinationInputException $e) {
            self::assertStringContainsString('1 to 7', $e->getMessage());
        }
        self::assertSame('ready', $store->get(1, $all)['status']);
    }

    public function testAHostThatDoesNotResolveIsRetriedNotFailed(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'ORD-50');
        $out = $this->worker(resolver: static fn (string $host): array => [])->sendDue(10, 5, time() + 1);
        self::assertSame([1, 0], [$out['retrying'], $out['failed']]);
        $row = self::deliveries($id)[0];
        self::assertSame(['pending', '1'], [$row['status'], $row['attempts']]);
        self::assertStringContainsString('does not resolve', (string) $row['last_error']);
        self::assertSame([], $this->bodies);

        // Positive control: once the name resolves, the same row is sent.
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 3600)['sent']);
        self::assertCount(1, $this->bodies);
    }

    /** @return array<string, array{string}> */
    public static function unreadableCampaignFilters(): array
    {
        return [
            'missing' => ["JSON_REMOVE(settings, '$.campaign_ids')"],
            'null' => ["JSON_SET(settings, '$.campaign_ids', NULL)"],
            'object' => ["JSON_SET(settings, '$.campaign_ids', JSON_OBJECT())"],
            'string id' => ["JSON_SET(settings, '$.campaign_ids', JSON_ARRAY('30'))"],
            'mixed ids' => ["JSON_SET(settings, '$.campaign_ids', JSON_ARRAY(30, 0))"],
        ];
    }

    /** @dataProvider unreadableCampaignFilters */
    public function testAnUnreadableCampaignFilterStopsOnlyItsOwnDeliveries(string $invalid): void
    {
        $id = $this->destination(['campaign_ids' => [30]]);
        $all = $this->destination(['campaign_ids' => []]);
        $other = $this->destination(['campaign_ids' => [31]]);
        $this->click(100);
        $this->record(100, 'ORD-BEFORE');
        self::fixture("UPDATE 202_destinations SET settings = $invalid WHERE destination_id = $id");
        $this->click(101);
        $this->record(101, 'ORD-AFTER');

        $this->worker()->sendDue(10, 5, time() + 1);
        self::assertSame(['sent', 'sent'], array_column(self::deliveries($all), 'status'));
        self::assertSame([], self::deliveries($other));
        self::assertCount(2, $this->bodies, 'only the destination explicitly set to every campaign sends');
        $rows = self::deliveries($id);
        self::assertSame(['failed', 'failed'], array_column($rows, 'status'));
        self::assertSame(['1', '0'], array_column($rows, 'attempts'), 'the new conversion needs no worker attempt');
        foreach ($rows as $row) {
            self::assertStringContainsString('campaign filter cannot be read', (string) $row['last_error']);
        }

        $settings = ['measurement_id' => 'G-ABC123', 'campaign_ids' => [31]];
        $this->store()->update(1, $id, ['settings' => $settings], time());
        self::assertSame(2, $this->worker()->resend(1, $id, null, 'failed', time())['queued']);
        self::assertSame(2, $this->worker()->sendDue(10, 5, time() + 1)['cancelled']);
        self::assertCount(2, $this->bodies, 'a retry honours the repaired filter');
    }

    /** @dataProvider unreadableCampaignFilters */
    public function testBackfillRequiresAReadableCampaignFilter(string $invalid): void
    {
        $this->click(100);
        $this->record(100, 'ORD-EARLIER');
        $id = $this->destination(['campaign_ids' => [31]]);
        self::fixture("UPDATE 202_destinations SET settings = $invalid WHERE destination_id = $id");
        try {
            $this->worker()->backfill(1, $id, 1, time());
            self::fail('An unreadable campaign filter must be repaired before backfill');
        } catch (\Prosper202\Destinations\DestinationInputException $e) {
            self::assertStringContainsString('campaign filter cannot be read', $e->getMessage());
        }
        self::assertSame([], self::deliveries($id));
    }

    public function testTheApiDistinguishesANullCampaignSelectionFromAnEmptyList(): void
    {
        $id = $this->destination(['campaign_ids' => [31]]);
        $api = new \Api\V3\Controllers\DestinationsController(self::$db, 1);
        $settings = ['measurement_id' => 'G-ABC123'];
        try {
            $api->update($id, ['settings' => $settings + ['campaign_ids' => null]]);
            self::fail('A null campaign selection is not an empty list');
        } catch (\Api\V3\Exception\ValidationException $e) {
            self::assertSame([31], $this->store()->get(1, $id)['settings']['campaign_ids']);
        }
        $this->click(100);
        $this->record(100, 'ORD-KEEP');
        self::assertSame([], self::deliveries($id));
        $api->update($id, ['settings' => $settings + ['campaign_ids' => []]]);
        $this->click(101);
        $this->record(101, 'ORD-ALL');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['sent']);
    }

    public function testANameChangeDoesNotRepairACampaignFilterOrWidenIt(): void
    {
        $id = $this->destination(['campaign_ids' => [31]]);
        self::fixture("UPDATE 202_destinations SET settings = JSON_SET(settings, '$.campaign_ids', JSON_OBJECT())
            WHERE destination_id = $id");
        $this->store()->update(1, $id, ['name' => 'Renamed'], time());
        $this->click(100);
        $this->record(100, 'ORD-EDIT');
        self::assertSame('failed', self::deliveries($id)[0]['status']);
        $this->expectException(\Prosper202\Destinations\DestinationInputException::class);
        $this->store()->update(1, $id, ['credentials' => ['api_secret' => self::SECRET]], time());
    }

    public function testTruncatedSettingsLeaveTheSaleAndOtherDestinationsIntact(): void
    {
        $id = $this->destination(['campaign_ids' => [31]]);
        $all = $this->destination();
        self::fixture("UPDATE 202_destinations SET settings = '{' WHERE destination_id = $id");
        $this->click(100);
        $conv = $this->record(100, 'ORD-TRUNCATED');
        self::assertGreaterThan(0, $conv);
        self::assertSame('failed', self::deliveries($id)[0]['status']);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['sent']);
        self::assertSame('sent', self::deliveries($all)[0]['status']);
        self::assertCount(1, $this->bodies);
    }

    public function testACampaignFilterChangedAfterQueueingIsHonouredAtSend(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'ORD-23');
        $this->store()->update(1, $id, ['settings' => ['measurement_id' => 'G-ABC123', 'campaign_ids' => [31]]], time());
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['cancelled']);
        self::assertSame([], $this->bodies);
    }

    public function testACampaignFilterThatIsNotAListFailsRatherThanSendingEveryCampaign(): void
    {
        $id = $this->destination(['campaign_ids' => [30]]);
        $this->click(100);
        $this->record(100, 'ORD-25');
        self::fixture("UPDATE 202_destinations SET settings = JSON_SET(settings, '$.campaign_ids', '30') WHERE destination_id = $id");
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['failed']);
        self::assertSame([], $this->bodies);
        self::assertStringContainsString('campaign filter cannot be read', (string) self::deliveries($id)[0]['last_error']);

        // Positive control: the same filter as a list sends.
        self::fixture("UPDATE 202_destinations SET settings = JSON_SET(settings, '$.campaign_ids', JSON_ARRAY(30)) WHERE destination_id = $id");
        $this->click(101);
        $this->record(101, 'ORD-26');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['sent']);
    }

    public function testASwitchedOffAccountsConversionsWait(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'ORD-24');
        self::fixture('UPDATE 202_users SET user_active=0 WHERE user_id=1');
        self::assertSame(0, array_sum($this->worker()->sendDue(10, 5, time() + 1)));
        self::assertSame('pending', self::deliveries($id)[0]['status']);
        self::fixture('UPDATE 202_users SET user_active=1 WHERE user_id=1');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['sent'], 'the positive control: active again, it is sent');
    }

    private static function choice(int $click, string $choice, int $user = 1): void
    {
        self::fixture("INSERT INTO 202_consent_records SET user_id=$user, click_id=$click, landing_page_id=1, choice='$choice', source='page', created_at=1");
    }

    /** @return array{status: string, last_error: ?string} */
    private static function deliveryOf(int $convId): array
    {
        $row = self::$db->query("SELECT status, last_error FROM 202_destination_deliveries WHERE conv_id = $convId AND kind = 'conversion'")->fetch_assoc();
        self::assertIsArray($row);

        return $row;
    }

    /** Privacy 'disabled' (the setUp default) throughout: the account tracks everyone in full. */
    public function testAVisitorWhoMayBeInEuropeIsSentToGa4OnlyOnTheirOwnRecordedYes(): void
    {
        $granted = ['ad_user_data' => 'granted', 'ad_personalization' => 'granted'];
        $id = $this->destination(['consent' => $granted]);
        $choices = [100 => [], 101 => ['granted'], 102 => ['granted', 'refused'], 103 => ['withdrawn', 'granted'], 104 => ['yes'], 105 => ['granted', '']];
        $convs = [];
        foreach ($choices as $click => $made) {
            $this->click($click);
            $convs[$click] = $this->record($click, 'ORD-' . $click);
            foreach ($made as $choice) {
                self::choice($click, $choice);
            }
        }
        $this->click(106);
        $convs[106] = $this->record(106, 'ORD-106');
        self::choice(106, 'granted', user: 2);

        $out = $this->worker(mayBeEuropean: true)->sendDue(20, 5, time() + 1);
        self::assertSame([1, 6], [$out['sent'], $out['withheld']]);
        foreach ($convs as $click => $conv) {
            $expected = $click === 101 ? ['status' => 'sent', 'last_error' => null] : ['status' => 'withheld', 'last_error' => DestinationQueue::NO_RECORDED_YES];
            self::assertSame($expected, self::deliveryOf($conv), "click $click");
        }
        self::assertSame(['ad_user_data' => 'GRANTED'], $this->bodies[0]['consent'], 'the visitor\'s yes, not the personalization the operator states');

        // Outside Europe the operator's statement stands, no record asked for.
        $this->click(110);
        $this->record(110, 'ORD-110');
        self::assertSame(1, $this->worker()->sendDue(20, 5, time() + 1)['sent']);
        self::assertSame(['ad_user_data' => 'GRANTED', 'ad_personalization' => 'GRANTED'], $this->bodies[1]['consent']);

        // With a yes, what the operator states only narrows.
        $sent = 2;
        foreach (
            [
                111 => [[], ['ad_user_data' => 'GRANTED']],
                112 => [['ad_personalization' => 'denied'], ['ad_user_data' => 'GRANTED', 'ad_personalization' => 'DENIED']],
                113 => [['ad_user_data' => 'denied'], null],
            ] as $click => [$stated, $expected]
        ) {
            $this->store()->update(1, $id, ['settings' => ['measurement_id' => 'G-ABC123', 'consent' => $stated]], time());
            $this->click($click);
            $conv = $this->record($click, 'ORD-' . $click);
            self::choice($click, 'granted');
            $this->worker(mayBeEuropean: true)->sendDue(20, 5, time() + 1);
            if ($expected === null) {
                self::assertStringContainsString('states ad_user_data denied', (string) self::deliveryOf($conv)['last_error']);
                continue;
            }
            self::assertSame($expected, $this->bodies[$sent++]['consent'], "click $click");
        }

        // The 'eu' setting holds them back, yes or not.
        self::fixture("UPDATE 202_users_pref SET user_pref_privacy='eu' WHERE user_id=1");
        $this->click(114);
        $conv = $this->record(114, 'ORD-114');
        self::choice(114, 'granted');
        self::assertSame(1, $this->worker(mayBeEuropean: true)->sendDue(20, 5, time() + 1)['withheld']);
        self::assertStringContainsString('your privacy setting', (string) self::deliveryOf($conv)['last_error']);
        self::assertCount($sent, $this->bodies);
    }

    /** Under the real region check: no address, a private one and one that is no address are nowhere, so not outside Europe. */
    public function testAVisitorWhoseRegionIsUnknownNeedsARecordedYesToo(): void
    {
        $this->destination(['consent' => ['ad_user_data' => 'granted', 'ad_personalization' => 'granted']]);
        self::fixture("INSERT INTO 202_ips (ip_id, ip_address) VALUES (5, '10.1.2.3'), (6, 'not-an-address')");
        self::fixture('INSERT INTO 202_clicks_advance (click_id, ip_id) VALUES (101, 5), (102, 6)');
        $convs = [];
        foreach ([100, 101, 102] as $click) {
            $this->click($click);
            $convs[] = $this->record($click, 'ORD-' . $click);
        }
        $worker = new DestinationQueue(new Connection(self::$db), $this->store());
        self::assertSame(3, $worker->sendDue(10, 5, time() + 1)['withheld']);
        foreach ($convs as $conv) {
            self::assertSame(DestinationQueue::NO_RECORDED_YES, self::deliveryOf($conv)['last_error']);
        }
        self::assertSame([], $this->bodies);
    }

    /** A consent record that cannot be read is no yes: the row is tried again, and nothing goes (CLAUDE.md #11). */
    public function testARecordThatCannotBeReadSendsNothing(): void
    {
        $this->destination();
        $this->click(100);
        $conv = $this->record(100, 'ORD-1');
        self::choice(100, 'granted');
        self::fixture('RENAME TABLE 202_consent_records TO 202_consent_records_away');
        try {
            self::assertSame(1, $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 1)['retrying']);
        } finally {
            self::fixture('RENAME TABLE 202_consent_records_away TO 202_consent_records');
        }
        self::assertSame([], $this->bodies);
        self::assertSame('pending', self::deliveryOf($conv)['status']);
        self::assertSame(1, $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 7200)['sent'], 'the positive control: read, it is a yes');
    }

    /** A yes that lands between the worker's read and its write finds no withheld row to release: the worker asks again after it. */
    public function testAYesThatArrivesWhileTheRowIsBeingWithheldPutsItBack(): void
    {
        $this->destination();
        $this->click(100);
        $conv = $this->record(100, 'ORD-1');
        self::fixture("CREATE TRIGGER p202_test_yes_arrives BEFORE UPDATE ON 202_destination_deliveries FOR EACH ROW
            INSERT INTO 202_consent_records (user_id, click_id, landing_page_id, choice, source, created_at)
            SELECT 1, 100, 1, 'granted', 'page', 1 FROM DUAL WHERE NEW.status = 'withheld'");
        try {
            self::assertSame(1, $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 1)['withheld']);
        } finally {
            self::fixture('DROP TRIGGER p202_test_yes_arrives');
        }
        self::assertSame(['status' => 'pending', 'last_error' => null], self::deliveryOf($conv));
        self::assertSame(1, $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 2)['sent']);
    }

    public function testAGuessedClickIsWithheld(): void
    {
        $id = $this->destination();
        $this->click(100);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'payout' => '19.90', 'transaction_id' => 'ORD-40', 'source' => 'pixel',
        ], MatchMethod::SAME_IP);
        $this->click(101);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 101, 'payout' => '19.90', 'transaction_id' => 'ORD-41', 'source' => 'pixel',
        ], MatchMethod::COOKIE);
        $out = $this->worker()->sendDue(10, 5, time() + 1);
        self::assertSame([1, 1], [$out['withheld'], $out['sent']], 'the same-IP guess is withheld; the cookie match, the positive control, is sent');
        self::assertStringContainsString('not named by the conversion', (string) self::deliveries($id)[0]['last_error']);
    }

    public function testADestinationThatCannotBeReadSaysSoOnItsRows(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'ORD-42');
        self::fixture("UPDATE 202_destinations SET credentials='v1.bm90LWEtcmVhbC1jaXBoZXJ0ZXh0LWF0LWFsbC0xMjM0NTY=' WHERE destination_id = $id");
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['retrying']);
        $row = self::deliveries($id)[0];
        self::assertSame(['pending', '1'], [$row['status'], $row['attempts']]);
        self::assertStringContainsString('cannot be read', (string) $row['last_error']);
        self::assertSame([], $this->bodies);
    }

    public function testAFailedConversionIsSentAgainWithAllItsTriesOneOrAllOfThem(): void
    {
        $id = $this->destination();
        $mine = $this->destination(['measurement_id' => 'G-OTHER1'], 2);
        foreach ([100, 101, 102] as $click) {
            $this->click($click);
            $this->record($click, 'ORD-R' . $click);
        }
        $this->answers = array_fill(0, 3, ['status' => 400, 'body' => 'bad']);
        self::assertSame(3, $this->worker()->sendDue(10, 5, time() + 1)['failed']);
        $first = (int) self::$db->query("SELECT delivery_id FROM 202_destination_deliveries WHERE destination_id = $id ORDER BY delivery_id LIMIT 1")->fetch_row()[0];

        self::assertNull($this->worker()->resend(2, $id, $first, '', time()), 'another account\'s destination');
        self::assertSame(0, $this->worker()->resend(2, $mine, $first, '', time())['queued'], 'another destination\'s delivery');
        self::assertSame(['failed', 'failed', 'failed'], array_column(self::deliveries($id), 'status'));

        self::assertSame(['queued' => 1, 'more' => false], $this->worker()->resend(1, $id, $first, '', time()));
        self::assertSame(0, $this->worker()->resend(1, $id, $first, '', time())['queued'], 'a row already waiting is not taken again');
        $row = self::deliveries($id)[0];
        self::assertSame(['pending', '0', null, null], [$row['status'], $row['attempts'], $row['last_status_code'], $row['last_error']]);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['sent'], 'the platform takes it now');

        self::assertSame(['queued' => 2, 'more' => false], $this->worker()->resend(1, $id, null, 'failed', time()));
        self::assertSame(2, $this->worker()->sendDue(10, 5, time() + 3)['sent']);
        self::assertSame(['sent', 'sent', 'sent'], array_column(self::deliveries($id), 'status'));
        self::assertSame(0, $this->worker()->resend(1, $id, null, 'failed', time())['queued']);

        $this->expectException(\Prosper202\Destinations\DestinationInputException::class);
        $this->worker()->resend(1, $id, null, 'sent', time());
    }

    public function testAWithheldConversionSentAgainIsCheckedAgain(): void
    {
        $id = $this->destination();
        self::fixture("UPDATE 202_users_pref SET user_pref_privacy='all' WHERE user_id=1");
        $this->click(100);
        $this->record(100, 'ORD-W1');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 1)['withheld']);

        self::assertSame(1, $this->worker()->resend(1, $id, null, 'withheld', time())['queued']);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['withheld'], 'still held back, so withheld again');
        self::assertSame([], $this->bodies);

        self::fixture("UPDATE 202_users_pref SET user_pref_privacy='disabled' WHERE user_id=1");
        self::assertSame(1, $this->worker()->resend(1, $id, null, 'withheld', time())['queued']);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 3)['sent']);
    }

    public function testGa4BackfillCommitsExistingCorrectionsBeforeThePurchaseHandoff(): void
    {
        $this->click(100);
        $sale = $this->record(100, 'BACKFILL-PURCHASE');
        $refund = (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'source' => 'api', 'transaction_id' => 'BACKFILL-PURCHASE', 'payout' => '-4.90', 'reversal' => true,
        ], MatchMethod::CLICK_ID)['convId'];
        $id = $this->destination();
        self::assertSame(1, $this->worker()->backfill(1, $id, 1, time())['queued']);
        self::assertSame([(string) $sale], array_column(self::deliveries($id), 'conv_id'));
        $separate = self::openTestConnection();
        try {
            $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
            $transport = static function (array $options) use ($separate, $id, $refund): array {
                $body = json_decode((string) $options[CURLOPT_POSTFIELDS], true);
                self::assertSame('purchase', $body['events'][0]['name']);
                $rows = $separate->query("SELECT status FROM 202_destination_deliveries WHERE destination_id=$id AND conv_id=$refund AND kind='correction'");
                self::assertSame(['pending'], $rows->fetch_row(), 'correction is durable before the purchase leaves');
                return ['status' => 204, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => ''];
            };
            $conn = new Connection(self::$db);
            $store = new DestinationStore($conn, [Ga4Destination::TYPE => new Ga4Destination(new WebhookSender($guard, $transport))]);
            $worker = new DestinationQueue($conn, $store, static fn (string $ip): bool => false);
            self::assertSame(1, $worker->sendDue(1, 10, time() + 2)['sent']);
        } finally {
            $separate->close();
        }
        self::assertSame(1, $this->worker()->sendDue(1, 10, time() + 2)['sent']);
        self::assertSame('refund', $this->bodies[0]['events'][0]['name']);
    }

    public function testEarlierConversionsAreQueuedOnceForADestinationMadeAfterThem(): void
    {
        $this->click(100, campaign: 31);
        $this->click(101);
        $this->click(102, campaign: 31);
        $kept = $this->record(100, 'ORD-B1');
        $otherCampaign = $this->record(101, 'ORD-B2');
        $old = $this->record(102, 'ORD-B3');
        self::fixture('UPDATE 202_conversion_logs SET conv_time = ' . (time() - 5 * 86400) . " WHERE conv_id = $old");
        $refund = (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, ['click_id' => 100, 'transaction_id' => 'ORD-B1', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api'], MatchMethod::CLICK_ID)['convId'];
        $this->click(200, user: 2, campaign: 40);
        $this->record(200, 'ORD-B4', 2);

        $id = $this->destination(['campaign_ids' => [31]]);
        self::assertSame([], self::deliveries($id), 'made after them, it has none');
        self::assertNull($this->worker()->backfill(2, $id, 1, time()));
        self::assertSame(['queued' => 1, 'more' => false], $this->worker()->backfill(1, $id, 3, time()));
        self::assertSame([(string) $kept], array_column(self::deliveries($id), 'conv_id'), 'not the other campaign\'s, the older one, the reversal or another account\'s');
        self::assertSame(0, $this->worker()->backfill(1, $id, 3, time())['queued'], 'a conversion with a row is not queued twice');
        // GA4 gets the sale at its full value, so the refund recorded before it went follows, in the same run, as a refund event.
        self::assertSame(2, $this->worker()->sendDue(10, 5, time() + 1)['sent']);
        self::assertNotSame($otherCampaign, $kept);
        self::assertSame('19.9', (string) $this->bodies[0]['events'][0]['params']['value']);
        self::assertSame([[(string) $kept, 'conversion'], [(string) $refund, 'correction']], array_map(static fn (array $r): array => [$r['conv_id'], $r['kind']], self::deliveries($id)));
        self::assertSame(0, $this->worker()->sendDue(10, 5, time() + 2)['sent'], 'each once');
        self::assertSame(['refund', 'ORD-B1', 4.9], [$this->bodies[1]['events'][0]['name'], $this->bodies[1]['events'][0]['params']['transaction_id'], $this->bodies[1]['events'][0]['params']['value']]);
        // A refund that counts again after its correction was cancelled goes then; one that went is not sent twice.
        self::assertSame(0, $this->worker()->queueRestatements([$refund], time()), 'a refund that went is left as it went');
        // A sale takes one reversal, so the refund that counts again is another sale's.
        $this->click(103, campaign: 31);
        $sale = $this->record(103, 'ORD-B5');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 3)['sent']);
        $late = (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, ['click_id' => 103, 'transaction_id' => 'ORD-B5', 'reversal' => true, 'payout' => '-1.00', 'source' => 'api'], MatchMethod::CLICK_ID)['convId'];
        self::assertNotSame($sale, $late);
        self::fixture("UPDATE 202_conversion_logs SET deleted = 1 WHERE conv_id = $late");
        self::assertSame(0, $this->worker()->sendDue(10, 5, time() + 4)['sent']);
        $row = static fn (int $convId): array => array_values(array_filter(self::deliveries($id), static fn (array $r): bool => $r['conv_id'] === (string) $convId))[0];
        self::assertSame(['correction', 'cancelled'], [$row($late)['kind'], $row($late)['status']]);
        self::assertSame(0, $this->worker()->queueRestatements([$late], time() + 4), 'not while it does not count');
        self::fixture("UPDATE 202_conversion_logs SET deleted = 0 WHERE conv_id = $late");
        self::assertSame(1, $this->worker()->queueRestatements([$late], time() + 5));
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 6)['sent']);
        self::assertSame(['refund', 'ORD-B5', 1.0], [$this->bodies[3]['events'][0]['name'], $this->bodies[3]['events'][0]['params']['transaction_id'], (float) $this->bodies[3]['events'][0]['params']['value']]);
        self::assertSame(0, $this->worker()->queueRestatements([$late], time() + 7), 'a refund that went is left as it went');

        $this->expectException(\Prosper202\Destinations\DestinationInputException::class);
        $this->worker()->backfill(1, $id, 4, time());
    }

    public function testADestinationsLastWeekIsCountedByStatusAndReason(): void
    {
        $id = $this->destination();
        $quiet = $this->destination(['measurement_id' => 'G-QUIET1']);
        self::fixture("UPDATE 202_destinations SET enabled = 0 WHERE destination_id = $quiet");
        foreach ([100, 101, 102] as $click) {
            $this->click($click);
            $this->record($click, 'ORD-H' . $click);
        }
        $this->answers = [['status' => 400, 'body' => 'bad'], ['status' => 400, 'body' => 'bad']];
        $this->worker()->sendDue(10, 5, time() + 1);
        $this->worker()->testFire(1, $id, time());
        $old = (int) self::$db->query("SELECT delivery_id FROM 202_destination_deliveries WHERE destination_id = $id AND status = 'failed' ORDER BY delivery_id LIMIT 1")->fetch_row()[0];
        self::fixture('UPDATE 202_destination_deliveries SET created_at = ' . (time() - 10 * 86400) . " WHERE delivery_id = $old");

        $health = $this->worker()->health(1, [$id, $quiet], time() - 7 * 86400, time());
        self::assertSame(['pending' => 0, 'sent' => 1, 'failed' => 1, 'withheld' => 0, 'cancelled' => 0], $health[$id]['counts'], 'the week\'s conversions, without the test or the older failure');
        self::assertSame(['failed' => 2, 'withheld' => 0], $health[$id]['resendable'], 'the older failure can still be sent again');
        self::assertCount(1, $health[$id]['reasons']);
        self::assertSame(['failed', 1], [$health[$id]['reasons'][0]['status'], $health[$id]['reasons'][0]['n']]);
        self::assertNotSame('', $health[$id]['reasons'][0]['reason']);
        self::assertSame([0, 0], [$health[$id]['waiting'], $health[$quiet]['waiting']]);
        self::assertSame(2, $this->worker()->resend(1, $id, null, 'failed', time())['queued']);
        self::assertSame(2, $this->worker()->health(1, [$id], time() - 7 * 86400, time())[$id]['waiting'], 'still to send, the one older than the week included');
        self::fixture("UPDATE 202_destination_deliveries SET status = 'failed' WHERE destination_id = $id AND status = 'pending'");
        self::assertSame(0, array_sum($health[$quiet]['counts']));
        self::assertSame(0, array_sum($this->worker()->health(2, [$id], 0, time())[$id]['counts']), 'another account reads none of them');

        self::assertSame(['failed', 'failed'], array_column($this->worker()->log(1, $id, 'failed', 1, 0), 'status'), 'one more than the page, so the page knows there is another');
        self::assertCount(2, $this->worker()->log(1, $id, 'failed', 5, 0));
        self::assertCount(4, $this->worker()->log(1, $id, null, 50, 0), 'three conversions and the test');
        self::assertSame([], $this->worker()->log(2, $id, null, 50, 0));
    }

    public function testAnEditThatLeavesTheSecretBlankKeepsIt(): void
    {
        $id = $this->destination();
        $kept = $this->store()->update(1, $id, ['name' => 'Renamed', 'settings' => ['measurement_id' => 'G-NEW123'], 'credentials' => []], time(), true);
        self::assertSame(['Renamed', 'G-NEW123'], [$kept['name'], $kept['settings']['measurement_id']]);
        self::assertSame(self::SECRET, $this->store()->forSending(1, $id)['credentials']['api_secret']);

        $this->store()->update(1, $id, ['credentials' => ['api_secret' => 'A-new-secret-9']], time(), true);
        self::assertSame('A-new-secret-9', $this->store()->forSending(1, $id)['credentials']['api_secret']);

        // Positive control: without the flag, credentials are replaced whole and an empty set is refused.
        $this->expectException(\Prosper202\Destinations\DestinationInputException::class);
        $this->store()->update(1, $id, ['credentials' => []], time());
    }

    public function testTheApiSendsAgainAndBackfillsWhatTheBodyNames(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'ORD-A1');
        $this->answers = [['status' => 400, 'body' => 'bad']];
        $this->worker()->sendDue(10, 5, time() + 1);
        $delivery = (int) self::$db->query("SELECT delivery_id FROM 202_destination_deliveries WHERE destination_id = $id")->fetch_row()[0];
        $api = new \Api\V3\Controllers\DestinationsController(self::$db, 1);

        $refused = static function (callable $call): string {
            try {
                $call();
            } catch (\Api\V3\Exception\ValidationException | \Api\V3\Exception\NotFoundException $e) {
                return $e::class;
            }

            return 'accepted';
        };
        $validation = \Api\V3\Exception\ValidationException::class;
        self::assertSame($validation, $refused(fn () => $api->resend($id, [])), 'neither named');
        self::assertSame($validation, $refused(fn () => $api->resend($id, ['delivery_id' => $delivery, 'status' => 'failed'])), 'both named');
        self::assertSame($validation, $refused(fn () => $api->resend($id, ['delivery_id' => (string) $delivery])), 'an id that is not a number is not read as one');
        self::assertSame($validation, $refused(fn () => $api->resend($id, ['status' => 'sent'])));
        self::assertSame($validation, $refused(fn () => $api->resend($id, ['delivery_id' => $delivery + 999])), 'no such delivery');
        self::assertSame($validation, $refused(fn () => $api->resend($id, ['status' => 'failed', 'force' => true])), 'an unknown key');
        self::assertSame(\Api\V3\Exception\NotFoundException::class, $refused(fn () => (new \Api\V3\Controllers\DestinationsController(self::$db, 2))->resend($id, ['status' => 'failed'])));
        self::assertSame('failed', self::deliveries($id)[0]['status'], 'nothing refused changed it');

        self::assertSame(['data' => ['queued' => 1, 'more' => false]], $api->resend($id, ['delivery_id' => $delivery]));
        self::assertSame(['pending', '0'], [self::deliveries($id)[0]['status'], self::deliveries($id)[0]['attempts']]);
        self::assertSame(['data' => ['queued' => 0, 'more' => false]], $api->resend($id, ['status' => 'failed']), 'none is failed now');

        $later = $this->destination(['measurement_id' => 'G-LATER12']);
        self::assertSame($validation, $refused(fn () => $api->backfill($later, [])));
        self::assertSame($validation, $refused(fn () => $api->backfill($later, ['days' => '3'])));
        self::assertSame($validation, $refused(fn () => $api->backfill($later, ['days' => 30])), 'GA4 takes 3 days at most');
        self::assertSame(\Api\V3\Exception\NotFoundException::class, $refused(fn () => (new \Api\V3\Controllers\DestinationsController(self::$db, 2))->backfill($later, ['days' => 1])));
        self::assertSame(['data' => ['queued' => 1, 'more' => false]], $api->backfill($later, ['days' => 3]));
        self::assertCount(1, self::deliveries($later));
    }

    /** @var list<array{url: string, body: array<string, mixed>, headers: list<string>}> requests the conversions-API transport was handed */
    private array $capi = [];

    /** @param (callable(string): list<string>)|null $resolver */
    private function capiStore(?callable $resolver = null): DestinationStore
    {
        $guard = new WebhookGuard($resolver ?? static fn (string $host): array => ['203.0.113.20'], '203.0.113.0/24');
        $transport = function (array $options): array {
            $this->capi[] = ['url' => (string) $options[CURLOPT_URL], 'body' => json_decode((string) $options[CURLOPT_POSTFIELDS], true), 'headers' => $options[CURLOPT_HTTPHEADER] ?? []];

            return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.20', 'location' => null, 'body' => '{"events_received":1,"code":0,"message":"OK"}'];
        };
        $sender = new WebhookSender($guard, $transport);

        return new DestinationStore(new Connection(self::$db), [
            \Prosper202\Destinations\MetaCapiDestination::TYPE => new \Prosper202\Destinations\MetaCapiDestination($sender),
            \Prosper202\Destinations\TikTokEventsDestination::TYPE => new \Prosper202\Destinations\TikTokEventsDestination($sender),
            \Prosper202\Destinations\LinkedInCapiDestination::TYPE => new \Prosper202\Destinations\LinkedInCapiDestination($sender),
        ]);
    }

    /**
     * Meta's Conversions API through the real queue: the visitor's browser
     * goes only with a conversion a pixel in that browser reported, the
     * address goes whole, cut to its network or not at all as the
     * destination's ip_address setting says, and a visitor who refused
     * consent, or who may be in the EEA, the UK or Switzerland, is sent
     * nothing, as for every type that takes no consent signal.
     */
    public function testAConversionsApiEventCarriesTheBrowserOnlyFromAPixelAndTheAddressAsSet(): void
    {
        foreach (['202_clicks_visitor', '202_identity_observations', '202_click_consent_refusals', '202_google', '202_clicks_tracking', '202_clicks_record', '202_clicks_rotator'] as $t) {
            self::fixture("DELETE FROM $t WHERE click_id BETWEEN 100 AND 110");
        }
        self::fixture("INSERT INTO 202_ips SET ip_id=5, ip_address='198.51.100.7'");
        self::fixture("INSERT INTO 202_site_urls SET site_url_id=11, site_domain_id=1, site_url_address='https://shop.example.com/spring'");
        $conn = new Connection(self::$db);
        $visit = function (int $click) use ($conn): void {
            self::fixture("INSERT INTO 202_clicks_advance SET click_id=$click, ip_id=5");
            self::fixture("INSERT INTO 202_clicks_site SET click_id=$click, click_landing_site_url_id=11");
            $this->click($click);
            \Prosper202\Identity\ClickIdentity::fromRequest([], [], true, true)->attach($conn, 1, $click, self::CLICK_TIME);
        };
        $browser = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';
        $fromPixel = static function (int $conv) use ($browser): void {
            self::fixture("UPDATE 202_conversion_logs SET source='pixel', pixel_type=1, user_agent='$browser' WHERE conv_id=$conv");
        };
        $store = $this->capiStore();
        $token = ['access_token' => 'EAAB-test-token-0123456789abcdef'];
        $create = static fn (string $pixel, array $settings): int => (int) $store->create(1, \Prosper202\Destinations\MetaCapiDestination::TYPE, 'Meta ' . $pixel, $settings + ['pixel_id' => $pixel], $token, time())['destination_id'];
        $full = $create('100000000001', ['send_user_data' => true, 'action_source' => 'website']);
        $cut = $create('100000000002', ['send_user_data' => true, 'ip_address' => 'truncated', 'action_source' => 'website']);
        $none = $create('100000000003', ['send_user_data' => true, 'ip_address' => 'none', 'action_source' => 'website']);
        $server = $create('100000000004', ['send_user_data' => true, 'action_source' => 'system_generated']);
        $noUserData = $create('100000000005', ['action_source' => 'system_generated']);
        self::assertSame('truncated', $store->get(1, $cut)['settings']['ip_address']);
        self::assertSame('none', $store->get(1, $none)['settings']['ip_address']);
        self::assertArrayNotHasKey('ip_address', $store->get(1, $full)['settings'], 'whole is the default and is not stored');
        // A null is refused, not read as the default (full) or as off.
        foreach ([['ip_address', 'half'], ['ip_address', 'Truncated'], ['ip_address', 1], ['ip_address', ['none']], ['ip_address', null], ['send_user_data', null], ['send_user_data', 'false']] as [$key, $bad]) {
            try {
                $create('100000000009', [$key => $bad]);
                self::fail("refused: $key " . json_encode($bad));
            } catch (\Prosper202\Destinations\DestinationInputException $e) {
                self::assertSame("settings.$key", $e->field);
            }
        }
        $queue = static fn (bool $eu = false): DestinationQueue => new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => $eu);
        $byPixel = function (): array {
            $out = [];
            foreach ($this->capi as $request) {
                self::assertSame(1, preg_match('#^https://graph\.facebook\.com/v[0-9.]+/([0-9]+)/events\?access_token=#', $request['url'], $m), $request['url']);
                $out[$m[1]] = $request['body']['data'][0];
            }
            $this->capi = [];

            return $out;
        };

        // A sale a pixel in the visitor's browser reported, with the ad's click id.
        $visit(100);
        self::fixture("INSERT INTO 202_google SET click_id=100, gclid='', fbclid='IwAR3xYz_fb-click'");
        $pixelConv = $this->record(100, 'ORD-80');
        $fromPixel($pixelConv);
        $run = $queue()->sendDue(20, 5, time() + 1);
        self::assertSame(5, $run['sent'], json_encode($run));
        $sent = $byPixel();
        self::assertSame('198.51.100.7', $sent['100000000001']['user_data']['client_ip_address'], 'the positive control: the whole address');
        self::assertSame('198.51.100.0', $sent['100000000002']['user_data']['client_ip_address'], 'truncated: its /24');
        self::assertArrayNotHasKey('client_ip_address', $sent['100000000003']['user_data'], 'none: no address');
        self::assertSame($browser, $sent['100000000001']['user_data']['client_user_agent'], 'a pixel\'s request names the visitor\'s browser');
        self::assertSame('fb.1.' . (self::CLICK_TIME * 1000) . '.IwAR3xYz_fb-click', $sent['100000000001']['user_data']['fbc']);
        self::assertSame(['ORD-80', 'Purchase', 'website', 'https://shop.example.com/spring'], [
            $sent['100000000001']['event_id'], $sent['100000000001']['event_name'], $sent['100000000001']['action_source'], $sent['100000000001']['event_source_url'],
        ], 'the pixel\'s event id and name, so Meta keeps one sale');
        self::assertSame(['value' => 19.9, 'currency' => 'USD'], $sent['100000000001']['custom_data']);
        self::assertSame([], array_intersect(['client_ip_address', 'client_user_agent'], array_keys((array) $sent['100000000005']['user_data'])), 'user data off: neither address nor browser');
        self::assertSame('IwAR3xYz_fb-click', explode('.', (string) $sent['100000000005']['user_data']['fbc'])[3], 'the ad\'s click id is the click\'s, not the visitor\'s');

        // A sale reported by postback carries a server's browser, never sent as the visitor's: a website event is
        // failed unsent and says why, a server event goes without one.
        $visit(101);
        $postback = $this->record(101, 'ORD-81');
        self::fixture("UPDATE 202_conversion_logs SET source='postback', pixel_type=0, user_agent='curl/8.5.0' WHERE conv_id=$postback");
        $run = $queue()->sendDue(20, 5, time() + 1);
        self::assertSame([1, 4], [$run['sent'], $run['failed']], json_encode($run));
        $sent = $byPixel();
        self::assertSame([100000000004], array_keys($sent));
        self::assertArrayNotHasKey('client_user_agent', $sent['100000000004']['user_data']);
        self::assertSame('198.51.100.7', $sent['100000000004']['user_data']['client_ip_address']);
        $why = (string) self::deliveries($full)[1]['last_error'];
        self::assertStringContainsString('Meta needs the visitor\'s browser', $why);
        self::assertStringContainsString('system_generated', $why, 'and names the setting that would send it');
        self::assertSame('failed', self::deliveries($full)[1]['status']);
        // With user data off and no click id, the event names no customer: the check fails it unsent, in its words.
        self::assertSame('not sent: data.0.user_data: user_data is empty. Meta needs at least one customer field.', self::deliveries($noUserData)[1]['last_error']);

        // A visitor who may be in the EEA, the UK or Switzerland is sent nothing, whatever the conversion carries.
        $visit(102);
        $fromPixel($this->record(102, 'ORD-82'));
        $run = $queue(true)->sendDue(20, 5, time() + 1);
        self::assertSame([0, 5], [$run['sent'], $run['withheld']], json_encode($run));
        self::assertSame([], $this->capi);
        self::assertStringContainsString('EEA or UK', (string) self::deliveries($server)[2]['last_error']);

        // Nor is one who refused consent on the tracking link.
        (new \Prosper202\Click\MysqlClickRepository($conn))->recordClick(new \Prosper202\Click\ClickRecord(
            clickId: 103,
            userId: 1,
            clickTime: self::CLICK_TIME,
            affCampaignId: 30,
            ppcAccountId: 70,
            clickPayout: '2.5',
            ipId: 5,
            recordsCampaignRows: false,
            clickLandingSiteUrlId: 11,
            clickOutboundSiteUrlId: 0,
            identity: \Prosper202\Identity\ClickIdentity::fromRequest(['p202_consent' => '0'], [], true),
        ));
        $fromPixel($this->record(103, 'ORD-83'));
        $run = $queue()->sendDue(20, 5, time() + 1);
        self::assertSame([0, 5], [$run['sent'], $run['withheld']], json_encode($run));
        self::assertSame([], $this->capi);
        self::assertStringStartsWith(DestinationQueue::REFUSED, (string) self::deliveries($none)[3]['last_error']);

        // TikTok takes the same facts: its ttclid, the browser from the pixel, the address cut as set.
        $tiktok = (int) $store->create(1, \Prosper202\Destinations\TikTokEventsDestination::TYPE, 'TikTok', ['event_source_id' => 'CABC123XYZ', 'send_user_data' => true, 'ip_address' => 'truncated'], $token, time())['destination_id'];
        foreach ([$full, $cut, $none, $server, $noUserData] as $off) {
            $store->update(1, $off, ['enabled' => false], time());
        }
        $visit(104);
        self::fixture("INSERT INTO 202_google SET click_id=104, gclid='', ttclid='E.C.P.tt-click-104'");
        $fromPixel($this->record(104, 'ORD-84'));
        self::assertSame(1, $queue()->sendDue(20, 5, time() + 1)['sent']);
        self::assertCount(1, $this->capi);
        self::assertSame('https://business-api.tiktok.com/open_api/v1.3/event/track/', $this->capi[0]['url']);
        self::assertContains('Access-Token: EAAB-test-token-0123456789abcdef', $this->capi[0]['headers']);
        $user = $this->capi[0]['body']['data'][0]['user'];
        self::assertSame(['E.C.P.tt-click-104', '198.51.100.0', $browser], [$user['ttclid'], $user['ip'], $user['user_agent']]);
        self::assertCount(1, self::deliveries($tiktok));

        // LinkedIn matches on an email or the visitor's address: a network names no visitor, so a sale with only
        // the network fails unsent and says why, while the whole address carries the same sale.
        $store->update(1, $tiktok, ['enabled' => false], time());
        $this->capi = [];
        $linkedIn = static fn (string $rule, array $settings): int => (int) $store->create(1, \Prosper202\Destinations\LinkedInCapiDestination::TYPE, 'LinkedIn ' . $rule,
            $settings + ['conversion_rule_id' => $rule, 'send_user_data' => true], ['access_token' => 'AQV-linkedin-token-0123456789'], time())['destination_id'];
        $whole = $linkedIn('7654321', []);
        $network = $linkedIn('7654322', ['ip_address' => 'truncated']);
        $visit(105);
        $fromPixel($this->record(105, 'ORD-85'));
        $run = $queue()->sendDue(20, 5, time() + 1);
        self::assertSame([1, 1], [$run['sent'], $run['failed']], json_encode($run));
        self::assertCount(1, $this->capi);
        self::assertSame([['idType' => 'PLAINTEXT_IP_ADDRESS', 'idValue' => '198.51.100.7']], $this->capi[0]['body']['user']['userIds'], 'the positive control: the whole address');
        self::assertSame('sent', self::deliveries($whole)[0]['status']);
        self::assertSame('failed', self::deliveries($network)[0]['status']);
        self::assertStringContainsString('only the visitor\'s network (the destination sends the IP address network only)', (string) self::deliveries($network)[0]['last_error']);
    }

    /** A Meta destination on the conversions-API store; $settings over a server event with no user data. */
    private function meta(DestinationStore $store, string $pixel, array $settings = []): int
    {
        return (int) $store->create(1, \Prosper202\Destinations\MetaCapiDestination::TYPE, 'Meta ' . $pixel, $settings + ['pixel_id' => $pixel, 'action_source' => 'system_generated'],
            ['access_token' => 'EAAB-test-token-0123456789abcdef'], time())['destination_id'];
    }

    /** A click of $campaign with a Meta click id, so a server event names a customer field (fbc). */
    private function fbClick(int $click, int $campaign = 31): void
    {
        $this->click($click, $campaign);
        self::fixture("DELETE FROM 202_google WHERE click_id = $click");
        self::fixture("INSERT INTO 202_google SET click_id=$click, gclid='', fbclid='IwAR-fb-$click'");
    }

    private function sale(int $click, string $tx, string $payout, string $source = 'api'): int
    {
        return (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => $click, 'payout' => $payout, 'transaction_id' => $tx, 'source' => $source,
        ], MatchMethod::CLICK_ID)['convId'];
    }

    /** @return list<array<string, mixed>> the Meta events sent since the last call */
    private function metaEvents(): array
    {
        $events = array_map(static fn (array $r): array => $r['body']['data'][0] + ['test_event_code' => $r['body']['test_event_code'] ?? null], $this->capi);
        $this->capi = [];

        return $events;
    }

    /**
     * A conversion that replaces one already sent (the campaign pays the
     * latest conversion) goes under the first one's event id. Meta drops a
     * repeat of an id only within 48 hours and never changes a sent value,
     * so a new amount under that id would be a second sale after that: the
     * replacement is withheld, saying why. One whose predecessor was never
     * sent goes, at its own amount under the first id.
     */
    public function testAReplacementOfASaleAlreadySentToAConversionsApiIsWithheldNotSentAgain(): void
    {
        $store = $this->capiStore();
        $meta = $this->meta($store, '100000000021');
        $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
        $this->campaign(33, null, 'replace');

        $this->fbClick(110, 33);
        $this->sale(110, 'ORD-90', '19.90');
        self::assertSame(1, $queue->sendDue(20, 5, time() + 1)['sent']);
        $first = $this->metaEvents();
        self::assertSame([['ORD-90', 19.9]], array_map(static fn (array $e): array => [$e['event_id'], $e['custom_data']['value']], $first));

        $second = $this->sale(110, 'ORD-91', '25.00');
        $run = $queue->sendDue(20, 5, time() + 2);
        self::assertSame([0, 1], [$run['sent'], $run['withheld']], json_encode($run));
        self::assertSame([], $this->metaEvents(), 'no second event under ORD-90 with 25.00');
        $row = self::deliveries($meta)[1];
        self::assertSame([(string) $second, 'withheld'], [(string) $row['conv_id'], $row['status']]);
        self::assertStringContainsString('replaces conversion', (string) $row['last_error']);
        self::assertStringContainsString('already sent to Meta', (string) $row['last_error']);

        // Sent again by hand, it is checked again and withheld again.
        $delivery = (int) self::$db->query("SELECT delivery_id FROM 202_destination_deliveries WHERE conv_id = $second")->fetch_row()[0];
        $queue->resend(1, $meta, $delivery, 'withheld', time() + 3);
        self::assertSame(1, $queue->sendDue(20, 5, time() + 4)['withheld']);
        self::assertSame([], $this->metaEvents());

        // The positive control: replaced before the first went, the replacement goes once, at its own amount.
        $this->fbClick(111, 33);
        $this->sale(111, 'ORD-92', '19.90');
        $this->sale(111, 'ORD-93', '25.00');
        $run = $queue->sendDue(20, 5, time() + 5);
        self::assertSame([1, 1], [$run['sent'], $run['cancelled']], json_encode($run));
        self::assertSame([['ORD-92', 25]], array_map(static fn (array $e): array => [$e['event_id'], $e['custom_data']['value']], $this->metaEvents()));
    }

    /**
     * Any second conversion of a click under an event id one of its sales
     * already went under is withheld, however it came to share the id (a
     * goal outcome decided again carries its event's transaction id).
     */
    public function testASecondConversionUnderAnEventIdAlreadySentIsWithheld(): void
    {
        $store = $this->capiStore();
        $meta = $this->meta($store, '100000000027');
        $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
        $this->fbClick(120);
        $this->sale(120, 'EV-1', '19.90');
        self::assertSame(1, $queue->sendDue(20, 5, time() + 1)['sent']);
        $this->metaEvents();

        $again = $this->sale(120, 'EV-2', '25.00');
        $other = $this->sale(120, 'EV-3', '7.00');
        self::fixture("UPDATE 202_conversion_logs SET transaction_id = 'EV-1' WHERE conv_id = $again");
        $run = $queue->sendDue(20, 5, time() + 2);
        self::assertSame([1, 1], [$run['sent'], $run['withheld']], json_encode($run));
        self::assertSame([['EV-3', 7]], array_map(static fn (array $e): array => [$e['event_id'], $e['custom_data']['value']], $this->metaEvents()), 'a sale under its own id still goes');
        $held = array_values(array_filter(self::deliveries($meta), static fn (array $d): bool => $d['status'] === 'withheld'));
        self::assertSame((string) $again, (string) $held[0]['conv_id']);
        self::assertStringContainsString('under event id EV-1', (string) $held[0]['last_error']);
    }

    /**
     * A refund recorded before the sale is sent is netted out of it: the
     * platform takes no refund afterwards, so the sale goes at what it is
     * worth when it goes, and one refunded in full does not go at all.
     */
    public function testARefundKnownWhenASaleIsSentToAConversionsApiIsNettedOut(): void
    {
        $store = $this->capiStore();
        $meta = $this->meta($store, '100000000022');
        $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);

        $this->fbClick(112);
        $this->sale(112, 'S-1', '19.90');
        $this->sale(112, 'S-1', '-4.90');
        $this->fbClick(113);
        $this->sale(113, 'S-2', '30.00');
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, ['click_id' => 113, 'transaction_id' => 'S-2', 'reversal' => true, 'source' => 'api'], MatchMethod::CLICK_ID);
        $this->fbClick(114);
        $this->sale(114, 'S-3', '12.00');

        $run = $queue->sendDue(20, 5, time() + 1);
        self::assertSame([2, 1], [$run['sent'], $run['withheld']], json_encode($run));
        $sent = [];
        foreach ($this->metaEvents() as $e) {
            $sent[$e['event_id']] = $e['custom_data']['value'];
        }
        self::assertSame(['S-1' => 15, 'S-3' => 12], $sent, 'net of the 4.90 refund; the positive control at its own amount');
        $held = array_values(array_filter(self::deliveries($meta), static fn (array $d): bool => $d['status'] === 'withheld'));
        self::assertStringContainsString('refunded in full', (string) $held[0]['last_error']);
    }

    /**
     * A platform that takes no refund back is sent the sale's expected
     * kept value: net of the refunds known, times one minus the refund
     * rate, the destination's own when set, else the account's learned one.
     */
    public function testAConversionsApiIsSentTheExpectedKeptValue(): void
    {
        $store = $this->capiStore();
        $fixed = $this->meta($store, '100000000031', ['refund_rate' => 0.1]);
        $learned = $this->meta($store, '100000000032');
        self::fixture("INSERT INTO 202_learned_settings SET user_id=1, setting_key='refund_rate', subject_kind='account', subject_id=0, learner_version=2,
            status='learned', value_json='{\"rate\":0.2}', default_json='{\"rate\":0}', fitted_at=" . time() . ', checked_at=' . time());
        self::fixture("INSERT INTO 202_learned_settings SET user_id=2, setting_key='refund_rate', subject_kind='account', subject_id=0, learner_version=2,
            status='learned', value_json='{\"rate\":0.5}', default_json='{\"rate\":0}', fitted_at=" . time() . ', checked_at=' . time());
        $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
        try {
            $this->fbClick(130);
            $this->sale(130, 'K-1', '20.00');
            $this->fbClick(131);
            $this->sale(131, 'K-2', '19.90');
            $this->sale(131, 'K-2', '-4.90');
            self::assertSame(4, $queue->sendDue(20, 5, time() + 1)['sent']);
            $sent = [];
            foreach ($this->capi as $r) {
                $pixel = (string) preg_replace('~.*/(1000000000[0-9]+)/events.*~', '$1', $r['url']);
                $sent[$pixel][$r['body']['data'][0]['event_id']] = $r['body']['data'][0]['custom_data']['value'];
            }
            self::assertEquals([
                '100000000031' => ['K-1' => 18, 'K-2' => 13.5],
                '100000000032' => ['K-1' => 16, 'K-2' => 12],
            ], $sent, 'the destination\'s 10%, else the account\'s own learned 20% (not another account\'s 50%), after the 4.90 refund');
        } finally {
            self::fixture('DELETE FROM 202_learned_settings WHERE user_id IN (1, 2)');
        }
        self::assertNotSame([], self::deliveries($fixed));
        self::assertNotSame([], self::deliveries($learned));
    }

    /** @return iterable<string, array{float, float}> */
    public static function preciseRefundRates(): iterable
    {
        yield 'less than a basis point' => [0.00004, 9999.60];
        yield 'between basis points' => [0.12345, 8765.50];
        yield 'whole basis points' => [0.1234, 8766.00];
    }

    /** @dataProvider preciseRefundRates */
    public function testMetaUsesTheConfiguredRateBeforeRoundingTheAmount(float $rate, float $expected): void
    {
        $store = $this->capiStore();
        $this->meta($store, '100000000031', ['refund_rate' => $rate]);
        $this->fbClick(130);
        $this->sale(130, 'K-1', '10000.00');
        $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
        self::assertSame(1, $queue->sendDue(20, 5, time() + 1)['sent']);
        self::assertCount(1, $this->capi);
        self::assertSame($expected, (float) $this->capi[0]['body']['data'][0]['custom_data']['value']);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function refusedRefundRates(): iterable
    {
        yield 'above 90%' => ['meta', 0.95];
        yield 'negative' => ['meta', -0.1];
        yield 'a string' => ['meta', '0.1'];
        yield 'null' => ['meta', null];
        yield 'on GA4, which takes refunds back' => ['ga4', 0.1];
    }

    /** @dataProvider refusedRefundRates */
    public function testARefundRateIsRefusedNotStored(string $type, mixed $rate): void
    {
        try {
            if ($type === 'ga4') {
                $this->destination(['refund_rate' => $rate]);
            } else {
                $this->meta($this->capiStore(), '100000000033', ['refund_rate' => $rate]);
            }
            self::fail('stored');
        } catch (\Prosper202\Destinations\DestinationInputException $e) {
            self::assertSame('settings.refund_rate', $e->field);
        }
        self::assertSame('0', (string) self::$db->query('SELECT COUNT(*) FROM 202_destinations')->fetch_row()[0]);
    }

    /** @dataProvider refundsDuringResolution */
    public function testARefundCommittedDuringResolutionPreventsSendingTheStaleSale(
        string $refund,
        ?int $outboundValue,
    ): void {
        $other = self::openTestConnection();
        try {
            $recorded = false;
            $store = $this->capiStore(static function (string $host) use ($other, $refund, &$recorded): array {
                if (!$recorded) {
                    (new MysqlConversionRepository(new Connection($other)))->record(1, [
                        'click_id' => 128, 'transaction_id' => 'REFUND-AT-HANDOFF', 'payout' => $refund, 'source' => 'api',
                    ], MatchMethod::CLICK_ID);
                    $recorded = true;
                }

                return ['203.0.113.20'];
            });
            $meta = $this->meta($this->capiStore(), '100000000089');
            $this->fbClick(128);
            $sale = $this->sale(128, 'REFUND-AT-HANDOFF', '19.90');

            $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
            $now = time() + 1;
            $first = $queue->sendDue(20, 5, $now);
            self::assertTrue($recorded, 'the second connection committed the refund during resolution');
            self::assertSame(1, (int) self::$db->query(
                "SELECT COUNT(*) FROM 202_conversion_logs WHERE reverses_conv_id = $sale AND click_payout = $refund"
            )->fetch_row()[0]);
            self::assertSame([0, 1], [$first['sent'], $first['retrying']], json_encode($first));
            self::assertSame([], $this->metaEvents());
            $delivery = self::deliveries($meta)[0];
            self::assertSame(['pending', 0], [$delivery['status'], (int) $delivery['attempts']]);

            $second = $queue->sendDue(20, 5, $now + 1);
            $events = $this->metaEvents();
            if ($outboundValue === null) {
                self::assertSame(1, $second['withheld'], json_encode($second));
                self::assertSame([], $events);
                self::assertStringContainsString('refunded in full', (string) self::deliveries($meta)[0]['last_error']);
            } else {
                self::assertSame(1, $second['sent'], json_encode($second));
                self::assertSame([['REFUND-AT-HANDOFF', $outboundValue]], array_map(
                    static fn (array $event): array => [$event['event_id'], $event['custom_data']['value']],
                    $events
                ));
            }
        } finally {
            $other->close();
        }
    }

    /** @return array<string, array{string, int|null}> */
    public static function refundsDuringResolution(): array
    {
        return [
            'full refund' => ['-19.90', null],
            'partial refund' => ['-4.90', 15],
        ];
    }

    /**
     * A test event code is the test fire's alone: a real sale sent under it
     * would be filed as a test event, counted in no report, and logged sent.
     */
    public function testATestEventCodeGoesOnlyWithTheTestFire(): void
    {
        $store = $this->capiStore();
        $meta = $this->meta($store, '100000000023', ['test_event_code' => 'TEST4821']);
        $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
        $this->fbClick(115);
        $this->sale(115, 'ORD-95', '10.00');
        self::assertSame(1, $queue->sendDue(20, 5, time() + 1)['sent']);
        self::assertSame([null], array_column($this->metaEvents(), 'test_event_code'), 'the real sale goes as a real event');

        $test = $queue->testFire(1, $meta, time());
        self::assertTrue($test['valid']);
        self::assertSame(['TEST4821'], array_column($this->metaEvents(), 'test_event_code'), 'the test fire goes under the code');
        self::assertTrue($test['sent']['test_event_code']);
    }

    /**
     * The test fire's made-up conversion carries a browser no postback's
     * sale has, so it passes where every real sale would fail: its forecast
     * puts the account's recent sales through the same checks, and says how
     * many would fail and why. A destination made with no action source
     * takes the one its sales can be sent under.
     */
    public function testATestFireForecastsHowManyRecentSalesTheSettingsWouldFail(): void
    {
        $store = $this->capiStore();
        $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
        foreach ([116, 117, 118] as $click) {
            $this->fbClick($click);
            $this->sale($click, 'PB-' . $click, '20.00', 'postback');
        }
        self::fixture("UPDATE 202_conversion_logs SET conv_time = conv_time - 40 * 86400 WHERE transaction_id = 'PB-118'");

        $website = $this->meta($store, '100000000024', ['action_source' => 'website']);
        $test = $queue->testFire(1, $website, time());
        self::assertTrue($test['valid'], 'the made-up conversion passes');
        $forecast = $test['forecast'];
        self::assertSame([30, 2, 2, 0, 2, 0], [$forecast['days'], $forecast['sales'], $forecast['checked'], $forecast['would_send'], $forecast['would_fail'], $forecast['withheld']], json_encode($forecast));
        self::assertSame('failed', $forecast['reasons'][0]['status']);
        self::assertSame(2, $forecast['reasons'][0]['n']);
        self::assertStringContainsString('Meta needs the visitor\'s browser', $forecast['reasons'][0]['reason']);
        self::assertSame([], $this->capi, 'a forecast sends nothing');
        self::assertSame(0, (int) self::$db->query("SELECT COUNT(*) FROM 202_destination_deliveries WHERE destination_id = $website AND kind = 'conversion'")->fetch_row()[0], 'and queues nothing');
        // And the forecast is what a real send does: the two sales, queued and sent, both fail for that reason.
        self::assertSame(['queued' => 2, 'more' => false], $queue->backfill(1, $website, 1, time()));
        $run = $queue->sendDue(20, 5, time() + 1);
        self::assertSame([0, 2], [$run['sent'], $run['failed']], json_encode($run));
        self::assertSame([], $this->capi);
        foreach (array_filter(self::deliveries($website), static fn (array $d): bool => $d['kind'] === 'conversion') as $d) {
            self::assertSame('failed', $d['status']);
            self::assertStringContainsString('Meta needs the visitor\'s browser', (string) $d['last_error']);
        }

        // With no action source given, the account's postback sales choose system_generated, which sends them.
        $chosen = (int) $store->create(1, \Prosper202\Destinations\MetaCapiDestination::TYPE, 'Meta chosen', ['pixel_id' => '100000000025', 'send_user_data' => true],
            ['access_token' => 'EAAB-test-token-0123456789abcdef'], time())['destination_id'];
        self::assertSame('system_generated', $store->get(1, $chosen)['settings']['action_source']);
        $forecast = $queue->testFire(1, $chosen, time())['forecast'];
        self::assertSame([2, 2, 0], [$forecast['checked'], $forecast['would_send'], $forecast['would_fail']], json_encode($forecast));

        // Sales a pixel in the visitor's browser reported, with user data on, choose website; with it off they cannot.
        self::fixture("UPDATE 202_conversion_logs SET source = 'pixel', pixel_type = 1, user_agent = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/133.0'");
        $conn = new Connection(self::$db);
        self::assertSame(['action_source' => 'website', 'browser' => 2, 'sales' => 2], \Prosper202\Destinations\MetaCapiDestination::actionSourceFor($conn, 1, true, time()));
        self::assertSame('system_generated', \Prosper202\Destinations\MetaCapiDestination::actionSourceFor($conn, 1, false, time())['action_source']);
        self::fixture("UPDATE 202_conversion_logs SET source = 'postback' WHERE transaction_id = 'PB-117'");
        self::assertSame('system_generated', \Prosper202\Destinations\MetaCapiDestination::actionSourceFor($conn, 1, true, time())['action_source'], 'one of two by postback is too many for website');
        // Only the destination's own campaigns' sales choose: campaign 31's are by pixel, 30 has none.
        self::fixture("UPDATE 202_conversion_logs SET source = 'pixel' WHERE transaction_id = 'PB-117'");
        self::assertSame('website', \Prosper202\Destinations\MetaCapiDestination::actionSourceFor($conn, 1, true, time(), [31])['action_source']);
        self::assertSame(['action_source' => 'system_generated', 'browser' => 0, 'sales' => 0], \Prosper202\Destinations\MetaCapiDestination::actionSourceFor($conn, 1, true, time(), [30]));
        foreach ([31 => 'website', 30 => 'system_generated'] as $campaign => $source) {
            $made = (int) $store->create(1, \Prosper202\Destinations\MetaCapiDestination::TYPE, 'Meta ' . $campaign, ['pixel_id' => '10000000003' . $campaign % 10, 'send_user_data' => true, 'campaign_ids' => [$campaign]],
                ['access_token' => 'EAAB-test-token-0123456789abcdef'], time())['destination_id'];
            self::assertSame($source, $store->get(1, $made)['settings']['action_source'], "a destination of campaign $campaign");
        }
    }

    /**
     * Meta and TikTok drop a repeat of an event a pixel sent only within 48
     * hours, so a backfill reaches back one day: an older sale their pixel
     * reported would be counted twice.
     */
    public function testAMetaOrTikTokBackfillReachesBackOneDay(): void
    {
        $store = $this->capiStore();
        $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
        $this->fbClick(119);
        $this->sale(119, 'OLD-1', '10.00');
        $meta = $this->meta($store, '100000000026');
        self::fixture("DELETE FROM 202_destination_deliveries WHERE destination_id = $meta");
        try {
            $queue->backfill(1, $meta, 2, time());
            self::fail('two days refused');
        } catch (\Prosper202\Destinations\DestinationInputException $e) {
            self::assertStringContainsString('days must be 1 to 1', $e->getMessage());
        }
        self::assertSame(['queued' => 1, 'more' => false], $queue->backfill(1, $meta, 1, time()));
        self::assertSame(1, (new \Prosper202\Destinations\TikTokEventsDestination())->backfillDays());
        self::assertSame(90, (new \Prosper202\Destinations\LinkedInCapiDestination())->backfillDays(), 'LinkedIn drops a repeat of an Insight Tag event under its id whenever it comes');
    }

    /**
     * Setup › Destinations' checkers through the API's controller: a payload
     * read the way its platform would, and which clean-up made a hash. Each
     * refuses a body it cannot read by field, and answers a payload no
     * platform would read with a verdict, not a failure.
     */
    public function testThePayloadCheckAndHashMatchAnswerThroughTheApi(): void
    {
        $api = new \Api\V3\Controllers\DestinationsController(self::$db, 1);
        $now = 1_780_000_000;
        $event = ['event_name' => 'Purchase', 'event_time' => $now - 60, 'action_source' => 'website', 'event_source_url' => 'https://shop.example.com/', 'event_id' => 'ORD-90',
            'user_data' => ['em' => [hash('sha256', 'jane@example.com')], 'country' => [hash('sha256', 'us')], 'client_user_agent' => 'Mozilla/5.0', 'client_ip_address' => '198.51.100.7'],
            'custom_data' => ['value' => 49.5, 'currency' => 'USD']];
        $ok = $api->payloadCheck(['payload' => ['data' => [$event]]], $now)['data'];
        self::assertSame(['ok', 'meta', 'Meta Conversions API', 0], [$ok['verdict'], $ok['kind'], $ok['platform'], $ok['bad']], json_encode($ok));
        $asText = $api->payloadCheck(['payload' => "curl -X POST https://graph.facebook.com/v26.0/1/events -d '" . json_encode(['data' => [$event]]) . "'"], $now)['data'];
        self::assertSame('ok', $asText['verdict'], 'a curl command around the body is skipped: ' . json_encode($asText));
        $event['custom_data']['currency'] = 'usd';
        $event['event_time'] = $now + 86400;
        $bad = $api->payloadCheck(['payload' => ['data' => [$event]]], $now)['data'];
        self::assertSame('rejected', $bad['verdict']);
        self::assertGreaterThan(0, $bad['bad']);
        self::assertSame('bad', $bad['findings'][0]['severity'], 'what would get it rejected comes first');
        $unread = $api->payloadCheck(['payload' => '{"data": [}'], $now)['data'];
        self::assertSame(['unreadable', null, []], [$unread['verdict'], $unread['kind'], $unread['findings']]);
        self::assertStringContainsString('isn’t valid JSON', $unread['message']);

        $refusedBy = static function (callable $call): array {
            try {
                $call();
            } catch (\Api\V3\Exception\ValidationException $e) {
                return array_keys($e->getFieldErrors());
            }
            self::fail('refused');
        };
        self::assertSame(['payload'], $refusedBy(fn () => $api->payloadCheck([], $now)));
        self::assertSame(['payload'], $refusedBy(fn () => $api->payloadCheck(['payload' => 7], $now)));
        self::assertSame(['payload'], $refusedBy(fn () => $api->payloadCheck(['payload' => str_repeat(' ', \Prosper202\Destinations\Capi\PayloadCheck::MAX_BYTES + 1)], $now)));
        self::assertSame(['payloads'], $refusedBy(fn () => $api->payloadCheck(['payload' => '{}', 'payloads' => []], $now)));

        $listed = $api->hashMatch(['value' => ' Jane.Doe+promo@Gmail.com '])['data'];
        self::assertSame('listed', $listed['verdict']);
        self::assertSame(['jane.doe+promo@gmail.com', 'janedoe@gmail.com'], array_column($listed['candidates'], 'value'));
        $google = $api->hashMatch(['value' => 'Jane.Doe+promo@Gmail.com', 'hash' => strtoupper(hash('sha256', 'janedoe@gmail.com'))])['data'];
        self::assertSame(['match', 'Google email (Gmail clean-up)'], [$google['verdict'], $google['matched']]);
        $phone = $api->hashMatch(['value' => '(555) 123-4567', 'calling_code' => '+1', 'hash' => hash('sha256', '15551234567')])['data'];
        self::assertSame(['match', 'Meta and LinkedIn phone (no +)'], [$phone['verdict'], $phone['matched']]);
        self::assertSame('no_cleanup', $api->hashMatch(['value' => 'Jane@Example.com', 'hash' => hash('sha256', 'Jane@Example.com')])['data']['verdict']);
        self::assertSame(['value'], $refusedBy(fn () => $api->hashMatch([])));
        self::assertSame(['value'], $refusedBy(fn () => $api->hashMatch(['value' => ['jane@example.com']])));
        self::assertSame(['hash'], $refusedBy(fn () => $api->hashMatch(['value' => 'jane@example.com', 'hash' => 12])));
        self::assertSame(['calling_code'], $refusedBy(fn () => $api->hashMatch(['value' => '5551234567', 'calling_code' => 'US'])));
        self::assertSame(['email'], $refusedBy(fn () => $api->hashMatch(['value' => 'x', 'email' => 'x'])));
        self::assertSame(['value'], $refusedBy(fn () => $api->hashMatch(['value' => str_repeat('a', 321)])), 'a value over 320 bytes is the value\'s');
        self::assertSame(['hash'], $refusedBy(fn () => $api->hashMatch(['value' => 'jane@example.com', 'hash' => str_repeat('a', 201)])), 'a hash over 200 is the hash\'s');
        self::assertSame(['value', 'hash'], $refusedBy(fn () => $api->hashMatch(['value' => str_repeat('a', 321), 'hash' => str_repeat('a', 201)])));
    }

    /** The refund rests on the yes its sale does, not on what the operator states; a yes that comes later sends it. */
    public function testAGa4RefundForAPossiblyEuropeanVisitorIsSentOnlyOnTheirRecordedYes(): void
    {
        $id = $this->destination(['consent' => ['ad_user_data' => 'granted', 'ad_personalization' => 'granted']]);
        $refund = static fn (int $click): array => (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => $click, 'transaction_id' => 'GA4-REFUND-' . $click, 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        foreach ([100, 101] as $click) {
            $this->click($click);
            $this->record($click, 'GA4-REFUND-' . $click);
        }
        self::assertSame(2, $this->worker()->sendDue(10, 5, time() + 2)['sent']);
        $this->bodies = [];
        self::choice(101, 'granted');
        $refund(100);
        $refund(101);

        $run = $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 2);
        self::assertSame([1, 1], [$run['sent'], $run['withheld']]);
        [, , $silent, $yes] = self::deliveries($id);
        self::assertSame(['withheld', DestinationQueue::NO_RECORDED_YES, 'sent'], [$silent['status'], $silent['last_error'], $yes['status']]);

        self::choice(100, 'granted');
        self::assertSame(1, $this->worker()->releaseHeldForYes(1, 100, time()));
        self::assertSame(1, $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 2)['sent']);
        self::assertSame(['GA4-REFUND-101', 'GA4-REFUND-100'], array_map(static fn (array $body): string => $body['events'][0]['params']['transaction_id'], $this->bodies));
        foreach ($this->bodies as $body) {
            self::assertSame(['refund', ['ad_user_data' => 'GRANTED']], [$body['events'][0]['name'], $body['consent']]);
        }
    }

    /** ad_user_data taken back while the refund's request is prepared is no refusal of the click, and is seen all the same. */
    public function testAGa4RefundIsHeldWhenTheYesStopsCoveringGoogleBeforeTheHandoff(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'GA4-REFUND-RACE');
        self::choice(100, 'granted');
        self::assertSame(1, $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 2)['sent']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'GA4-REFUND-RACE', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $queue = $this->worker(mayBeEuropean: true, resolver: static function (string $host): array {
            self::fixture("INSERT INTO 202_consent_records SET user_id=1, click_id=100, landing_page_id=1, choice='granted', source='consent_mode', created_at=2");

            return ['203.0.113.10'];
        });
        self::assertSame(1, $queue->sendDue(10, 5, time() + 2)['withheld']);
        self::assertSame(DestinationQueue::NO_RECORDED_YES, self::deliveries($id)[1]['last_error']);
        self::assertCount(1, $this->bodies);
    }

    /** A sale held back for want of a yes, refunded meanwhile: the yes sends the sale at its full value and then the refund. */
    public function testAYesSendsAHeldSaleAndTheRefundItGotMeanwhile(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'GA4-HELD-REFUND');
        self::assertSame(1, $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 2)['withheld']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'GA4-HELD-REFUND', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 2);
        self::assertSame([], $this->bodies);

        self::choice(100, 'granted');
        self::assertSame(1, $this->worker()->releaseHeldForYes(1, 100, time()));
        $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 2);
        $this->worker(mayBeEuropean: true)->sendDue(10, 5, time() + 4000);
        self::assertSame([['purchase', 19.9], ['refund', 4.9]], array_map(
            static fn (array $body): array => [$body['events'][0]['name'], $body['events'][0]['params']['value']],
            $this->bodies
        ));
        self::assertSame(['sent', 'sent'], array_column(self::deliveries($id), 'status'));
    }

    /** @dataProvider ga4TargetChanges */
    public function testAGa4RefundFollowsItsOriginalStreamAcrossCredentialChanges(bool $newStream): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'GA4-REFUND-TARGET');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['sent']);
        $this->bodies = [];
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'GA4-REFUND-TARGET', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $this->store()->update(1, $id, [
            'settings' => ['measurement_id' => $newStream ? 'G-XYZ456' : 'G-ABC123'],
            'credentials' => ['api_secret' => 'different-test-secret'],
        ], time());

        $run = $this->worker()->sendDue(10, 5, time() + 2);
        self::assertSame($newStream ? 0 : 1, $run['sent']);
        self::assertSame($newStream ? 'withheld' : 'sent', self::deliveries($id)[1]['status']);
        self::assertCount($newStream ? 0 : 1, $this->bodies);
    }

    public static function ga4TargetChanges(): iterable
    {
        yield 'changed stream' => [true];
        yield 'same stream and rotated credential' => [false];
    }

    public function testAGa4RefundIsSentWhenTheSaleSummaryWasTooLongToKeep(): void
    {
        $params = [];
        foreach (range(1, 20) as $i) {
            $params[str_pad('p' . $i, 40, 'x')] = 'click_id';
        }
        $id = $this->destination(['params' => $params]);
        $this->click(100);
        $this->record(100, 'GA4-LONG-SUMMARY');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['sent']);
        $kept = json_decode((string) self::$db->query("SELECT summary FROM 202_destination_deliveries WHERE destination_id = $id")->fetch_row()[0], true);
        self::assertIsArray($kept);
        self::assertSame(['correction_target', 'ga4_purchase'], array_keys($kept));
        self::assertSame('GA4-LONG-SUMMARY', $kept['ga4_purchase']['transaction_id']);
        self::assertSame(hash('sha256', 'p202.100'), $kept['ga4_purchase']['client_fingerprint']);
        $this->bodies = [];
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'GA4-LONG-SUMMARY', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);

        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['sent']);
        self::assertSame('sent', self::deliveries($id)[1]['status']);
        self::assertSame('refund', $this->bodies[0]['events'][0]['name']);
    }

    public function testGa4NeverRefundsASecondProvidersSaleThatWasNotSent(): void
    {
        $id = $this->destination();
        $this->click(100);
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $common = ['click_id' => 100, 'transaction_id' => 'SAME-RECEIPT'];
        $first = $repo->record(1, $common + ['source' => 'zaxaa', 'payout' => '47'], MatchMethod::CLICK_ID);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['sent']);
        $second = $repo->record(1, $common + ['source' => 'jvzoo', 'payout' => '30'], MatchMethod::CLICK_ID);
        self::assertNotSame($first['convId'], $second['convId']);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['withheld']);
        $repo->record(1, $common + ['source' => 'jvzoo', 'payout' => '-30', 'reversal' => true], MatchMethod::CLICK_ID);
        $this->worker()->sendDue(10, 5, time() + 2);
        self::assertCount(1, $this->bodies, 'a different provider never refunds the sent purchase');
        self::assertSame(['sent', 'withheld', 'cancelled'], array_column(self::deliveries($id), 'status'));

        $repo->record(1, $common + ['source' => 'zaxaa', 'payout' => '-47', 'reversal' => true], MatchMethod::CLICK_ID);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['sent']);
        self::assertSame(47, $this->bodies[1]['events'][0]['params']['value']);
    }

    public function testGa4RefundKeepsTheDispatchedOrderIdAfterAnOlderSaleIsDeleted(): void
    {
        $this->destination();
        $this->campaign(32, null, mode: 'replace');
        $this->click(100, campaign: 32);
        $original = $this->record(100, 'ORIGINAL-ORDER');
        $this->record(100, 'REPLACEMENT-ORDER');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['sent']);
        self::assertSame('ORIGINAL-ORDER', $this->bodies[0]['events'][0]['params']['transaction_id']);

        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $repo->softDelete($original, 1);
        $repo->record(1, ['click_id' => 100, 'source' => 'api', 'transaction_id' => 'REPLACEMENT-ORDER',
            'payout' => '-4.90', 'reversal' => true], MatchMethod::CLICK_ID);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['sent']);
        self::assertSame('ORIGINAL-ORDER', $this->bodies[1]['events'][0]['params']['transaction_id']);
    }

    /** @dataProvider ga4PreviousRefundOutcomes */
    public function testGa4WillNotDeductADeletedRefundAgain(int $httpStatus): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'REBOOK-ORDER');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['sent']);
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $refund = ['click_id' => 100, 'source' => 'api', 'transaction_id' => 'REBOOK-ORDER',
            'payout' => '-4.90', 'reversal' => true, 'reverses_partially' => true];
        $first = $repo->record(1, $refund + ['reversal_ref' => 'first'], MatchMethod::CLICK_ID);
        $this->answers[] = ['status' => $httpStatus];
        $this->worker()->sendDue(10, 5, time() + 2);
        $repo->softDelete((int) $first['convId'], 1);
        $repo->record(1, $refund + ['reversal_ref' => 'replacement'], MatchMethod::CLICK_ID);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['withheld']);
        self::assertCount(2, $this->bodies, 'no replacement refund left the queue');
        self::assertStringContainsString('reconcile', self::deliveries($id)[2]['last_error']);

        $repo->record(1, $refund + ['reversal_ref' => 'second-partial'], MatchMethod::CLICK_ID);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 2)['sent']);
        self::assertCount(3, $this->bodies, 'a distinct live partial has room under both totals');
    }

    public static function ga4PreviousRefundOutcomes(): iterable
    {
        yield 'delivered' => [204];
        yield 'unconfirmed' => [502];
    }

    public function testGa4WithholdsTheRefundWhenClientSourceChangesDuringResolution(): void
    {
        $id = $this->destination(['client_id_source' => 'c1']);
        $this->click(100);
        self::fixture("INSERT INTO 202_tracking_c1 SET c1='first-browser' ON DUPLICATE KEY UPDATE c1='first-browser'");
        $browser = (int) self::$db->query("SELECT c1_id FROM 202_tracking_c1 WHERE c1='first-browser' LIMIT 1")->fetch_row()[0];
        self::assertGreaterThan(0, $browser);
        self::fixture("INSERT INTO 202_clicks_tracking (click_id,c1_id) VALUES (100,$browser) ON DUPLICATE KEY UPDATE c1_id=$browser");
        $this->record(100, 'BROWSER-SALE');
        $now = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['sent']);
        self::assertSame('first-browser', $this->bodies[0]['client_id']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'source' => 'api', 'transaction_id' => 'BROWSER-SALE', 'payout' => '-4.90', 'reversal' => true,
        ], MatchMethod::CLICK_ID);
        $now = time() + 2;
        $queue = $this->worker(resolver: function (string $host) use ($id): array {
            $this->store()->update(1, $id, ['settings' => ['measurement_id' => 'G-ABC123', 'client_id_source' => 'click']], time());

            return ['203.0.113.10'];
        });
        self::assertSame(1, $queue->sendDue(10, 5, $now)['retrying']);
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 2)['withheld']);
        self::assertCount(1, $this->bodies);
    }

    public function testGa4RebuildsTheRefundAfterACustomerMergeDuringResolution(): void
    {
        $id = $this->destination(['send_user_data' => true, 'user_id_source' => 'customer']);
        $this->click(100);
        $sale = $this->record(100, 'MERGED-CUSTOMER-SALE');
        self::fixture("INSERT INTO 202_customers (customer_id,user_id,primary_ref,first_seen_time,last_activity_time,created_at,updated_at)
            VALUES (9,1,'customer-9',1,1,1,1), (10,1,'customer-10',1,1,1,1)");
        self::fixture("UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=$sale");
        $now = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['sent']);
        self::assertSame('p202c.9', $this->bodies[0]['user_id']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'source' => 'api', 'transaction_id' => 'MERGED-CUSTOMER-SALE', 'payout' => '-4.90', 'reversal' => true,
        ], MatchMethod::CLICK_ID);
        $now = time() + 2;
        $queue = $this->worker(resolver: static function (string $host): array {
            (new \Api\V3\Controllers\LtvController(self::$db, 1))->mergeCustomer(10, ['source_customer_id' => 9]);

            return ['203.0.113.10'];
        });
        self::assertSame(1, $queue->sendDue(10, 5, $now)['retrying']);
        self::assertCount(1, $this->bodies);
        self::assertSame(0, (int) self::deliveries($id)[1]['attempts']);
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 2)['sent']);
        self::assertSame('p202c.10', $this->bodies[1]['user_id']);
    }

    public function testGa4DoesNotRefundInACurrencyDifferentFromTheSentPurchase(): void
    {
        $id = $this->destination();
        $this->click(100);
        $sale = $this->record(100, 'RELABELLED-CURRENCY');
        $now = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['sent']);
        $refund = (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'source' => 'api', 'transaction_id' => 'RELABELLED-CURRENCY', 'payout' => '-4.90', 'reversal' => true,
        ], MatchMethod::CLICK_ID);
        $now = time() + 2;
        $refundId = (int) $refund['convId'];
        $queue = $this->worker(resolver: static function (string $host) use ($sale, $refundId): array {
            self::fixture("UPDATE 202_conversion_logs SET currency='EUR' WHERE conv_id IN ($sale,$refundId)");

            return ['203.0.113.10'];
        });
        self::assertSame(1, $queue->sendDue(10, 5, $now)['retrying']);
        self::assertCount(1, $this->bodies);
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 2)['withheld']);
        self::assertStringContainsString('reported currency', self::deliveries($id)[1]['last_error']);
        self::assertCount(1, $this->bodies);
    }

    /** @dataProvider restoredRefundOutcomes */
    public function testWorkerFirstAfterRestoringThePendingRefund(int $response, bool $confirmSent): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'RESTORED');
        $now = time() + 5;
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['sent']);
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $refund = ['click_id' => 100, 'source' => 'api', 'transaction_id' => 'RESTORED',
            'payout' => '-4.90', 'reversal' => true, 'reverses_partially' => true];
        $repo->record(1, $refund + ['reversal_ref' => 'first'], MatchMethod::CLICK_ID);
        $query = "SELECT delivery_id, summary FROM 202_destination_deliveries WHERE destination_id=$id AND kind='correction' ORDER BY delivery_id LIMIT 1";
        $delivery = (int) self::$db->query($query)->fetch_assoc()['delivery_id'];
        self::fixture('CREATE TEMPORARY TABLE before_send AS SELECT * FROM 202_destination_deliveries');
        $this->answers[] = ['status' => $response];
        $this->worker()->sendDue(10, 5, $now);
        self::assertCount(2, $this->bodies);
        self::fixture('DELETE FROM 202_destination_deliveries');
        self::fixture('INSERT INTO 202_destination_deliveries SELECT * FROM before_send');
        self::fixture('DROP TEMPORARY TABLE before_send');

        $worker = $this->worker();
        $worker->sendDue(10, 5, $now + 60);
        self::assertCount($response === 400 ? 3 : 2, $this->bodies, 'only the known rejection is safe to retry');
        self::assertSame($response === 0 ? 'failed' : 'sent', self::deliveries($id)[1]['status']);
        self::assertSame(0, $worker->resend(1, $id, $delivery, 'failed', $now)['queued']);
        self::assertSame(0, $worker->resend(1, $id, null, 'failed', $now)['queued']);
        $worker->backfill(1, $id, 1, $now);
        self::assertSame(0, $worker->sendDue(10, 5, $now + 120)['sent']);
        if ($response === 0) {
            $receipt = json_decode(self::$db->query($query)->fetch_assoc()['summary'], true)['ga4_refund']['receipt'];
            $journal = new Ga4RefundJournal(new Connection(self::$db));
            $refusal = null;
            try {
                $journal->reconcile(2, $delivery, $receipt, false);
            } catch (\RuntimeException $e) {
                $refusal = $e;
            }
            self::assertNotNull($refusal, 'another account cannot release the hold');
            self::assertStringContainsString('unconfirmed receipt', $refusal->getMessage());
            $journal->reconcile(1, $delivery, $receipt, $confirmSent);
            self::assertSame($confirmSent ? 0 : 1, $worker->sendDue(10, 5, $now + 180)['sent']);
            self::assertSame(0, $worker->sendDue(10, 5, $now + 181)['sent']);
        }
        $repo->record(1, $refund + ['reversal_ref' => 'second'], MatchMethod::CLICK_ID);
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 240)['sent']);
        self::assertCount($response === 400 || ($response === 0 && !$confirmSent) ? 4 : 3, $this->bodies);
    }

    public static function restoredRefundOutcomes(): iterable
    {
        yield 'receipt confirmed' => [204, true];
        yield 'uncertain then confirmed' => [0, true];
        yield 'uncertain then verified unsent' => [0, false];
        yield 'definite rejection' => [400, false];
    }

    public function testRestoredFailedDeliveryRequiresTheMostRecentAttemptForReconciliation(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'OLD-FAILURE');
        $worker = $this->worker();
        $now = time() + 5;
        self::assertSame(1, $worker->sendDue(10, 5, $now)['sent']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'OLD-FAILURE', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $this->answers = [['status' => 0], ['status' => 0]];
        self::assertSame(1, $worker->sendDue(10, 5, $now)['failed']);
        $delivery = (int) self::$db->query("SELECT delivery_id FROM 202_destination_deliveries WHERE destination_id=$id AND kind='correction'")->fetch_row()[0];
        $journal = new Ga4RefundJournal(new Connection(self::$db));
        $first = $journal->inspect(1, $delivery)['refund']['receipt'];
        self::fixture('CREATE TEMPORARY TABLE old_failure AS SELECT * FROM 202_destination_deliveries');
        $journal->reconcile(1, $delivery, $first, false);
        self::assertSame(1, $worker->sendDue(10, 5, $now + 60)['failed']);
        $second = $journal->inspect(1, $delivery)['refund']['receipt'];
        self::assertNotSame($first, $second);
        self::fixture('DELETE FROM 202_destination_deliveries');
        self::fixture('INSERT INTO 202_destination_deliveries SELECT * FROM old_failure');
        self::fixture('DROP TEMPORARY TABLE old_failure');
        $journal = new Ga4RefundJournal(new Connection(self::$db));
        self::assertSame($second, $journal->inspect(1, $delivery)['refund']['receipt']);
        $refusal = null;
        try {
            $journal->reconcile(1, $delivery, $first, false);
        } catch (\RuntimeException $e) {
            $refusal = $e;
        }
        self::assertNotNull($refusal, 'old attempt released a later handoff');
        self::assertStringContainsString('receipt changed', $refusal->getMessage());
        $journal->reconcile(1, $delivery, $second, true);
        self::assertSame('sent', self::deliveries($id)[1]['status']);
        self::assertSame(0, $worker->sendDue(10, 5, $now + 120)['sent']);
        self::assertCount(3, $this->bodies);
    }

    public static function ga4UnavailableHistories(): iterable
    {
        foreach (self::ga4PreviousRefundOutcomes() as $outcome => [$status]) {
            yield "$outcome, missing mount" => [$status, null];
            yield "$outcome, empty map" => [$status, '{}'];
            yield "$outcome, empty list" => [$status, '[]'];
        }
    }

    /** @dataProvider ga4UnavailableHistories */
    public function testUnavailableJournalDoesNotAuthorizeARestoredRefund(int $status, ?string $damage): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'MOUNT');
        $worker = $this->worker();
        $now = time() + 5;
        self::assertSame(1, $worker->sendDue(10, 5, $now)['sent']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'MOUNT', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        self::fixture('CREATE TEMPORARY TABLE pre_mount AS SELECT * FROM 202_destination_deliveries');
        $this->answers[] = ['status' => $status];
        $worker->sendDue(10, 5, $now);
        self::fixture('DELETE FROM 202_destination_deliveries');
        self::fixture('INSERT INTO 202_destination_deliveries SELECT * FROM pre_mount');
        self::fixture('DROP TEMPORARY TABLE pre_mount');
        $root = getenv('P202_SERVER_STATE_DIR');
        if ($damage === null) {
            rename($root . '/ga4-refunds', $root . '/offline');
            mkdir($root . '/ga4-refunds', 0700);
        } else {
            $locks = glob($root . '/ga4-refunds/*.lock');
            self::assertCount(1, $locks);
            $path = substr($locks[0], 0, -5);
            self::assertFileExists($path);
            self::assertSame(strlen($damage), file_put_contents($path, $damage));
        }
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 60)['withheld']);
        self::assertStringContainsString('journal', self::deliveries($id)[1]['last_error']);
        self::assertCount(2, $this->bodies);
    }

    public static function incompletePartialHistories(): iterable
    {
        foreach (self::ga4PreviousRefundOutcomes() as $outcome => [$status]) {
            foreach (['stale purchase', 'missing purchase and lock', 'stale directory', 'missing proof'] as $damage) {
                yield "$outcome, $damage" => [$status, $damage];
            }
        }
    }

    /** @dataProvider incompletePartialHistories */
    public function testRestoredSecondPartialRequiresLatestReceipt(int $status, string $damage): void
    {
        $id = $this->destination();
        $this->click(100);
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $order = ['click_id' => 100, 'transaction_id' => 'STALE', 'source' => 'shopify', 'currency' => 'USD'];
        $repo->record(1, $order + ['payout' => '19.90'], MatchMethod::CLICK_ID);
        $now = time() + 5;
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['sent']);
        $refund = ['reversal' => true, 'reverses_partially' => true] + $order;
        $repo->record(1, $refund + ['reversal_ref' => 'A', 'payout' => '-1.00'], MatchMethod::CLICK_ID);
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['sent']);
        $root = getenv('P202_SERVER_STATE_DIR');
        $locks = glob($root . '/ga4-refunds/*.lock');
        self::assertCount(1, $locks);
        $path = substr($locks[0], 0, -5);
        $first = file_get_contents($path);
        $firstLock = file_get_contents($locks[0]);
        $repo->record(1, $refund + ['reversal_ref' => 'B', 'payout' => '-2.00'], MatchMethod::CLICK_ID);
        self::fixture('CREATE TEMPORARY TABLE pre_second AS SELECT * FROM 202_destination_deliveries');
        $this->answers[] = ['status' => $status];
        $this->worker()->sendDue(10, 5, $now);
        self::assertCount(3, $this->bodies);
        self::fixture('DELETE FROM 202_destination_deliveries');
        self::fixture('INSERT INTO 202_destination_deliveries SELECT * FROM pre_second');
        self::fixture('DROP TEMPORARY TABLE pre_second');
        if ($damage === 'missing purchase and lock') {
            ScratchDir::clear($root . '/ga4-refunds', basename($path) . '{,.lock}');
            self::assertFileDoesNotExist($path);
            self::assertFileDoesNotExist($locks[0]);
        } elseif ($damage === 'missing proof') {
            self::assertFileExists($root . '/ga4-refund-proofs/' . basename($path));
            ScratchDir::clear($root . '/ga4-refund-proofs', basename($path));
            self::assertFileDoesNotExist($root . '/ga4-refund-proofs/' . basename($path));
        } else {
            file_put_contents($path, $first);
            if ($damage === 'stale directory') {
                file_put_contents($locks[0], $firstLock);
            }
        }
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 60)['withheld']);
        self::assertStringContainsString('journal', self::deliveries($id)[2]['last_error']);
        self::assertCount(3, $this->bodies);
    }

    public function testGa4DoesNotRefundACustomLeadEvent(): void
    {
        $id = $this->destination(['event_name' => 'generate_lead']);
        $this->click(100);
        $this->record(100, 'CUSTOM-LEAD');
        $worker = $this->worker();
        $now = time() + 5;
        self::assertSame(1, $worker->sendDue(10, 5, $now)['sent']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'CUSTOM-LEAD', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        self::assertSame(1, $worker->sendDue(10, 5, $now)['withheld']);
        self::assertStringContainsString('purchase', self::deliveries($id)[1]['last_error']);
        self::assertCount(1, $this->bodies);
        self::assertSame('generate_lead', $this->bodies[0]['events'][0]['name']);
    }

    public function testMissingSharedJournalWithholdsOnlyTheGa4Refund(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'NO-JOURNAL');
        $worker = $this->worker();
        $now = time() + 5;
        self::assertSame(1, $worker->sendDue(10, 5, $now)['sent']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'NO-JOURNAL', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        rename(getenv('P202_SERVER_STATE_DIR') . '/ga4-refunds', getenv('P202_SERVER_STATE_DIR') . '/offline');
        self::assertSame(1, $worker->sendDue(10, 5, $now)['withheld']);
        self::assertStringContainsString('journal', self::deliveries($id)[1]['last_error']);
        self::assertCount(1, $this->bodies);
    }

    /** @dataProvider ga4RefundFailures */
    public function testGa4RefundDistinguishesAnUnconfirmedDeliveryFromARejection(int $status, bool $unconfirmed): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'GA4-REFUND-OUTCOME');
        $now = time() + 2;
        $queue = $this->worker();
        self::assertSame(1, $queue->sendDue(10, 5, $now)['sent']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'GA4-REFUND-OUTCOME', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $now = time() + 2;
        $this->answers[] = ['status' => $status, 'error' => $status === 0 ? 'timed out' : null];

        self::assertSame(1, $queue->sendDue(10, 5, $now)['failed']);
        $correction = self::deliveries($id)[1];
        self::assertSame($unconfirmed, str_starts_with($correction['last_error'], Ga4Destination::REFUND_UNCONFIRMED));
        self::assertSame($status === 0 ? null : $status, $correction['last_status_code'] === null ? null : (int) $correction['last_status_code']);
        self::assertSame(0, $queue->sendDue(10, 5, $now + 86400)['sent']);
        self::assertSame(['purchase', 'refund'], array_map(static fn (array $body): string => $body['events'][0]['name'], $this->bodies));

        $deliveryId = (int) self::$db->query("SELECT delivery_id FROM 202_destination_deliveries WHERE destination_id = $id AND kind = 'correction'")->fetch_row()[0];
        self::assertSame($unconfirmed ? 0 : 1, $queue->resend(1, $id, $deliveryId, 'failed', $now + 86400)['queued']);
        self::assertSame($unconfirmed ? 0 : 1, $queue->sendDue(10, 5, $now + 86400)['sent']);
    }

    public static function ga4RefundFailures(): iterable
    {
        yield 'lost response' => [0, true];
        yield 'upstream error' => [502, true];
        yield 'explicit rate limit' => [429, false];
    }

    public function testGa4RetriesARefundThatFailedBeforeTransport(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'GA4-REFUND-BEFORE-HANDOFF');
        $now = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['sent']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'GA4-REFUND-BEFORE-HANDOFF', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $now = time() + 2;

        self::assertSame(1, $this->worker(resolver: static fn (string $host): array => [])->sendDue(10, 5, $now)['retrying']);
        self::assertCount(1, $this->bodies);
        self::assertSame(1, $this->worker()->sendDue(10, 5, (int) self::deliveries($id)[1]['next_attempt_at'])['sent']);
        self::assertSame('refund', $this->bodies[1]['events'][0]['name']);
    }

    public function testGa4RefundCanSurviveLosingItsWorkerBeforeTheResultIsStored(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'GA4-REFUND-INTERRUPTED');
        $now = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['sent']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'GA4-REFUND-INTERRUPTED', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $now = time() + 2;

        $workerDb = self::openTestConnection();
        $transportStarted = false;
        try {
            $guard = new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24');
            $transport = static function (array $options) use ($workerDb, $id, &$transportStarted): array {
                $body = json_decode((string) $options[CURLOPT_POSTFIELDS], true);
                self::assertSame('refund', $body['events'][0]['name']);
                self::assertSame(Ga4Destination::REFUND_HANDOFF, self::deliveries($id)[1]['last_error'], 'the reservation is visible to another connection');
                $transportStarted = true;
                $workerDb->close();

                return ['status' => 204, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => ''];
            };
            $conn = new Connection($workerDb);
            $store = new DestinationStore($conn, [Ga4Destination::TYPE => new Ga4Destination(new WebhookSender($guard, $transport))]);
            $queue = new DestinationQueue($conn, $store, static fn (string $ip): bool => false);
            try {
                $queue->sendDue(10, 5, $now);
                self::fail('the worker cannot record a result after losing its database connection');
            } catch (\Error $e) {
                self::assertStringContainsString('already closed', $e->getMessage());
            }
        } finally {
            if (!$transportStarted) {
                $workerDb->close();
            }
        }
        self::assertTrue($transportStarted);
        self::assertSame('failed', self::deliveries($id)[1]['status']);
        self::assertSame(0, $this->worker()->sendDue(10, 5, $now + 86400)['sent']);
        self::assertCount(1, $this->bodies, 'the recovered worker sent no additional event');
    }

    public function testGa4RebuildsTheRefundWhenOptionalCustomerIdIsTurnedOffBeforeHandoff(): void
    {
        $id = $this->destination(['send_user_data' => true, 'user_id_source' => 'customer']);
        $this->click(100);
        $sale = $this->record(100, 'GA4-REFUND-USER-ID');
        self::fixture("INSERT INTO 202_customers SET customer_id=9, user_id=1, primary_ref='customer-9', first_seen_time=1,
            last_activity_time=1, created_at=1, updated_at=1");
        self::fixture("UPDATE 202_conversion_logs SET customer_id=9 WHERE conv_id=$sale");
        $now = time() + 2;
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now)['sent']);
        self::assertSame('p202c.9', $this->bodies[0]['user_id']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'transaction_id' => 'GA4-REFUND-USER-ID', 'reversal' => true, 'payout' => '-4.90', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $now = time() + 2;
        $queue = $this->worker(resolver: function (string $host) use ($id): array {
            $this->store()->update(1, $id, ['settings' => [
                'measurement_id' => 'G-ABC123', 'user_id_source' => 'customer', 'send_user_data' => false,
            ]], time());

            return ['203.0.113.10'];
        });

        self::assertSame(1, $queue->sendDue(10, 5, $now)['retrying']);
        self::assertCount(1, $this->bodies, 'only the purchase was handed off');
        self::assertSame(0, (int) self::deliveries($id)[1]['attempts']);
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 2)['sent']);
        self::assertSame('refund', $this->bodies[1]['events'][0]['name']);
        self::assertArrayNotHasKey('user_id', $this->bodies[1]);
    }

    public function testSubCentRefundCannotIncreaseTheReportedDeduction(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'FRACTION');
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 5)['sent']);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => 100, 'source' => 'api', 'transaction_id' => 'FRACTION', 'reversal' => true,
            'payout' => '-1.005', 'reverses_partially' => true, 'reversal_ref' => 'fractional',
        ], MatchMethod::CLICK_ID);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 5)['withheld']);
        self::assertStringContainsString('precision', self::deliveries($id)[1]['last_error']);
        self::assertCount(1, $this->bodies);
    }

    public static function partialRefundAmounts(): iterable
    {
        yield 'KWD partial' => ['KWD', '19.900', '1.005', '2.005'];
        yield 'KWD exact total' => ['KWD', '19.900', '9.945', '9.955'];
        yield 'KWD reverse order' => ['KWD', '19.900', '9.955', '9.945'];
        yield 'KWD purchase' => ['KWD', '19.901', '9.945', '9.956'];
        yield 'JPY' => ['JPY', '19', '9', '10'];
        yield 'USD' => ['USD', '19.90', '9.94', '9.96'];
    }

    /** @dataProvider partialRefundAmounts */
    public function testRefundsPreserveCurrencyPrecisionAcrossRestore(
        string $currency,
        string $purchase,
        string $first,
        string $second
    ): void
    {
        self::fixture("UPDATE 202_users_pref SET user_account_currency='$currency' WHERE user_id=1");
        $id = $this->destination();
        $this->click(100);
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $order = ['click_id' => 100, 'source' => 'shopify', 'transaction_id' => 'DIGITS', 'currency' => $currency];
        $repo->record(1, $order + ['payout' => $purchase], MatchMethod::CLICK_ID);
        self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 5)['sent']);
        foreach ([$first, $second] as $key => $amount) {
            $repo->record(1, $order + [
                'reversal' => true, 'reverses_partially' => true, 'reversal_ref' => 'part-' . $key,
                'payout' => '-' . $amount,
            ], MatchMethod::CLICK_ID);
            if ($key === 0) {
                self::fixture('CREATE TEMPORARY TABLE pre_digits AS SELECT * FROM 202_destination_deliveries');
            }
            self::assertSame(1, $this->worker()->sendDue(10, 5, time() + 5)['sent']);
            if ($key === 0) {
                self::fixture('DELETE FROM 202_destination_deliveries');
                self::fixture('INSERT INTO 202_destination_deliveries SELECT * FROM pre_digits');
                self::fixture('DROP TEMPORARY TABLE pre_digits');
                $this->worker()->sendDue(10, 5, time() + 60);
                self::assertCount(2, $this->bodies);
            }
        }

        self::assertCount(3, $this->bodies);
        foreach ([$purchase, $first, $second] as $offset => $amount) {
            $params = $this->bodies[$offset]['events'][0]['params'];
            self::assertSame($currency, $params['currency']);
            self::assertSame((float) $amount, (float) $params['value']);
        }
        $rows = self::$db->query("SELECT summary FROM 202_destination_deliveries WHERE destination_id=$id
            AND kind='correction' ORDER BY delivery_id")->fetch_all(MYSQLI_ASSOC);
        foreach ([$first, $second] as $offset => $amount) {
            $receipt = json_decode($rows[$offset]['summary'], true, 8, JSON_THROW_ON_ERROR)['ga4_refund'];
            self::assertSame(\Prosper202\Conversion\Ledger\Amount::toUnits($amount), $receipt['units']);
        }
    }

    public function testChangedVisitorAddressRebuildsAnOtherwiseAllowedPurchase(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'LATE-ADDRESS');
        $queue = $this->worker(resolver: static function (string $host): array {
            self::fixture("INSERT INTO 202_ips SET ip_id=50, ip_address='198.51.100.7'");
            self::fixture('INSERT INTO 202_clicks_advance SET click_id=100, ip_id=50');
            return ['203.0.113.10'];
        });
        $now = time() + 5;
        self::assertSame(1, $queue->sendDue(10, 5, $now)['retrying']);
        self::assertSame([], $this->bodies);
        self::assertSame(0, (int) self::deliveries($id)[0]['attempts']);
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 5)['sent']);
        self::assertCount(1, $this->bodies);
    }

    public function testRegionalPrivacyUsesLatestAddressWhenHandingOffPurchase(): void
    {
        self::fixture("UPDATE 202_users_pref SET user_pref_privacy='eu' WHERE user_id=1");
        self::fixture("INSERT INTO 202_ips SET ip_id=50, ip_address='198.51.100.7'");
        self::fixture('INSERT INTO 202_clicks_advance SET click_id=100, ip_id=50');
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'LATE-REGION');
        $resolver = static function (string $host): array {
            self::fixture("UPDATE 202_ips SET ip_address='198.51.100.8' WHERE ip_id=50");
            return ['203.0.113.10'];
        };
        $worker = new DestinationQueue(new Connection(self::$db), $this->store($resolver),
            static fn (string $ip): bool => $ip === '198.51.100.8');
        self::assertSame(1, $worker->sendDue(10, 5, time() + 2)['withheld']);
        self::assertStringContainsString('privacy setting', self::deliveries($id)[0]['last_error']);
        self::assertSame([], $this->bodies);
    }

    public function testChangedMeasurementIdRebuildsThePurchaseBeforeDispatch(): void
    {
        $id = $this->destination();
        $this->click(100);
        $this->record(100, 'NEW-STREAM');
        $worker = $this->worker(resolver: function (string $host) use ($id): array {
            $this->store()->update(1, $id, ['settings' => ['measurement_id' => 'G-DEF456']], time());
            return ['203.0.113.10'];
        });
        $now = time() + 2;
        self::assertSame(1, $worker->sendDue(10, 5, $now)['retrying']);
        self::assertSame([], $this->bodies);
        self::assertSame(1, $this->worker()->sendDue(10, 5, $now + 5)['sent']);
        self::assertCount(1, $this->bodies);
        self::assertSame(['G-DEF456'], $this->streams);
    }

    public static function privacyOwners(): iterable
    {
        yield 'installation' => [1];
        yield 'owning account' => [2];
    }

    /** @dataProvider privacyOwners */
    public function testPrivacyChangeDuringResolutionWithholdsPurchaseAndRefund(int $privacyOwner): void
    {
        $id = $this->destination(user: 2);
        $this->click(100, user: 2, campaign: 40);
        $this->record(100, 'LATE-PRIVACY', 2);
        (new MysqlConversionRepository(new Connection(self::$db)))->record(2, [
            'click_id' => 100, 'transaction_id' => 'LATE-PRIVACY', 'reversal' => true, 'payout' => '-2.00', 'source' => 'api',
        ], MatchMethod::CLICK_ID);
        $other = self::openTestConnection();
        try {
            $worker = $this->worker(resolver: static function (string $host) use ($other, $privacyOwner): array {
                self::assertTrue($other->query("UPDATE 202_users_pref SET user_pref_privacy='all' WHERE user_id=$privacyOwner"));
                return ['203.0.113.10'];
            });
            $run = $worker->sendDue(10, 5, time() + 2);
            self::assertSame(0, $run['sent']);
            self::assertSame('withheld', self::deliveries($id)[0]['status']);
            self::assertStringContainsString('privacy setting', self::deliveries($id)[0]['last_error']);
            self::assertSame(0, $this->worker()->sendDue(10, 5, time() + 120)['sent']);
            self::assertSame([], $this->bodies);
        } finally {
            $other->close();
        }
    }

    public function testFinalPrivacyReadSeesAnUpdateAfterTheTransactionSnapshot(): void
    {
        self::fixture('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $conn = new Connection(self::$db);
        $other = self::openTestConnection();
        try {
            $conn->transaction(static function () use ($conn, $other): void {
                self::assertSame('disabled', \Prosper202\Http\PrivacySetting::forAccount($conn, 2));
                self::assertTrue($other->query("UPDATE 202_users_pref SET user_pref_privacy='all' WHERE user_id=1"));
                self::assertSame('disabled', \Prosper202\Http\PrivacySetting::forAccount($conn, 2));
                self::assertSame('all', \Prosper202\Http\PrivacySetting::forAccount($conn, 2, current: true));
            });
        } finally {
            $other->close();
        }
    }

    public function testGa4RechecksTheSaleBeforeHandingOffThePurchase(): void
    {
        $id = $this->destination();
        $this->fbClick(131);
        $sale = $this->sale(131, 'GA4-CHANGED-BEFORE-HANDOFF', '19.90');
        $changed = false;
        $queue = $this->worker(resolver: static function (string $host) use ($sale, &$changed): array {
            self::fixture("UPDATE 202_conversion_logs SET deleted=1 WHERE conv_id=$sale");
            $changed = true;
            return ['203.0.113.10'];
        });
        $run = $queue->sendDue(20, 5, time() + 1);

        self::assertTrue($changed);
        self::assertSame(0, $run['sent']);
        self::assertSame([], $this->bodies);
        self::assertSame('pending', self::deliveries($id)[0]['status']);
    }

    public function testWithdrawalDuringPreparationWithholdsDispatch(): void
    {
        $store = $this->capiStore();
        $meta = $this->meta($store, '100000000088');
        $this->fbClick(126);
        $this->sale(126, 'REVIEW-LATE-REFUSAL', '19.90');
        $refusal = self::openTestConnection();
        $wrote = false;
        $queue = new DestinationQueue(new Connection(self::$db), $store, static function (string $ip) use ($refusal, &$wrote): bool {
            \Prosper202\Identity\ConsentRefusal::record(new Connection($refusal), 126, time());
            $wrote = true;
            return false;
        });
        $run = $queue->sendDue(20, 5, time() + 1);
        $events = $this->metaEvents();
        $refused = (int) self::$db->query('SELECT COUNT(*) FROM 202_click_consent_refusals WHERE click_id=126')->fetch_row()[0];
        self::assertTrue($wrote);
        self::assertSame(1, $refused);
        self::assertSame(0, $run['sent']);
        self::assertSame('withheld', self::deliveries($meta)[0]['status']);
        self::assertSame([], $events);
    }

    public function testAWriterCanWithdrawDuringResolutionWithoutStallingUnrelatedDeliveries(): void
    {
        $other = self::openTestConnection();
        try {
            $wrote = false;
            $store = $this->capiStore(static function (string $host) use ($other, &$wrote): array {
                if (!$wrote) {
                    // The writer locks the click row and then records refusal.
                    (new MysqlConversionRepository(new Connection($other)))->record(1, [
                        'click_id' => 129, 'transaction_id' => 'REFUSE-AT-HANDOFF', 'payout' => '19.90',
                        'source' => 'api', 'consent_withheld' => true,
                    ], MatchMethod::CLICK_ID);
                    $wrote = true;
                }

                return ['203.0.113.20'];
            });
            $meta = $this->meta($this->capiStore(), '100000000090');
            $this->fbClick(129);
            $this->sale(129, 'REFUSE-AT-HANDOFF', '19.90');
            $this->fbClick(130);
            $this->sale(130, 'UNRELATED-SALE', '10.00');

            $queue = new DestinationQueue(new Connection(self::$db), $store, static fn (string $ip): bool => false);
            $run = $queue->sendDue(20, 8, time() + 1);
            self::assertTrue($wrote);
            self::assertSame(1, (int) self::$db->query(
                'SELECT COUNT(*) FROM 202_click_consent_refusals WHERE click_id = 129'
            )->fetch_row()[0]);
            self::assertSame([1, 1, 0], [$run['sent'], $run['withheld'], $run['retrying']], json_encode($run));
            self::assertSame(['UNRELATED-SALE'], array_column($this->metaEvents(), 'event_id'));
            $withheld = array_values(array_filter(self::deliveries($meta), static fn (array $row): bool => $row['status'] === 'withheld'));
            self::assertStringContainsString(DestinationQueue::REFUSED, (string) $withheld[0]['last_error']);
        } finally {
            $other->close();
        }
    }

    private static function openTestConnection(): \mysqli
    {
        return new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    public function testAWithdrawalIsStoredEvenWhenTheConsentLockTimesOut(): void
    {
        $this->fbClick(127);
        $other = self::openTestConnection();
        try {
            \Prosper202\Identity\ConsentRefusal::whileLocked(new Connection($other), 127, static function (): void {
                \Prosper202\Identity\ConsentRefusal::record(new Connection(self::$db), 127, time());
                $row = self::$db->query('SELECT COUNT(*) FROM 202_click_consent_refusals WHERE click_id = 127');
                self::assertSame(1, (int) $row->fetch_row()[0]);
            });
        } finally {
            $other->close();
        }
    }
}
