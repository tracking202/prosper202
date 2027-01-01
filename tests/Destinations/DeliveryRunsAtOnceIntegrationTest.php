<?php

declare(strict_types=1);

namespace Tests\Destinations;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\Ga4Destination;
use Prosper202\Destinations\OpenAiAdsDestination;
use Tests\Apps\Android\AndroidDatabase;

/**
 * Two delivery runs at the same moment: each sale is handed over once and
 * neither run stops. A settings save during a run goes through, and a run
 * whose last check loses a deadlock leaves that sale for the next run and
 * goes on with the others.
 *
 * @group integration
 */
final class DeliveryRunsAtOnceIntegrationTest extends TestCase
{
    use AndroidDatabase {
        setUp as private databaseSetUp;
    }

    private const SALES = 20;

    /** @var list<string> hosts the stand-in transport was asked to reach */
    private array $hosts = [];

    protected function setUp(): void
    {
        $this->databaseSetUp();
        foreach (['202_destinations', '202_destination_deliveries', '202_customers', '202_clicks_advance', '202_clicks_site', '202_site_urls'] as $t) {
            self::$db->query('TRUNCATE TABLE ' . $t);
        }
        self::fixture('DELETE FROM 202_currency_changes WHERE user_id = 1');
        self::fixture('DELETE FROM 202_users WHERE user_id = 1');
        self::fixture("INSERT INTO 202_users SET user_id=1, user_name='store-owner', user_email='owner@example.com', user_active=1, user_deleted=0");
        self::fixture('DELETE FROM 202_users_pref WHERE user_id = 1');
        self::fixture("INSERT INTO 202_users_pref SET user_id=1, user_pref_privacy='disabled', user_account_currency='USD'");
        $this->campaign(31, null);
        self::fixture("INSERT INTO 202_site_urls SET site_url_id=11, site_domain_id=1, site_url_address='https://shop.example.com/spring'");
        $this->hosts = [];
    }

    private function store(): DestinationStore
    {
        $sender = new WebhookSender(
            new WebhookGuard(static fn (string $host): array => ['203.0.113.10'], '203.0.113.0/24'),
            function (array $options): array {
                $this->hosts[] = (string) parse_url((string) $options[CURLOPT_URL], PHP_URL_HOST);

                return ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => '{}'];
            }
        );

        return new DestinationStore(new Connection(self::$db), [
            OpenAiAdsDestination::TYPE => new OpenAiAdsDestination($sender),
            Ga4Destination::TYPE => new Ga4Destination($sender),
        ]);
    }

    private function chatGptAds(string $pixel, bool $strategy): int
    {
        $store = $this->store();
        $settings = ['pixel_id' => $pixel, 'scope' => 'all', 'event_type' => 'order_created'];
        $keys = ['conversions_api_key' => 'oai-capi-Key_0123456789abcdef'];
        $id = (int) $store->create(1, OpenAiAdsDestination::TYPE, 'ChatGPT Ads', $settings, $keys, time())['destination_id'];
        if ($strategy) {
            $store->setStrategy(1, $id, ['enabled' => true, 'hold_days' => 0], time() - 60);
        }

        return $id;
    }

    private function sale(int $click, string $order): int
    {
        $this->click($click, 31);
        self::fixture("INSERT INTO 202_clicks_site SET click_id=$click, click_landing_site_url_id=11");

        return (int) (new MysqlConversionRepository(new Connection(self::$db)))->record(1, [
            'click_id' => $click, 'payout' => '49.00', 'transaction_id' => $order, 'source' => 'api',
        ], MatchMethod::CLICK_ID)['convId'];
    }

    /** @return array<string, array{list<string>, bool}> */
    public static function setups(): array
    {
        return [
            'one destination' => [['px_4821'], false],
            'one destination with a strategy' => [['px_4821'], true],
            'two destinations' => [['px_4821', 'px_7302'], false],
            'two destinations with a strategy' => [['px_4821', 'px_7302'], true],
        ];
    }

    /**
     * @dataProvider setups
     * @param list<string> $pixels
     */
    public function testTwoRunsAtOnceHandOverEachSaleOnceAndNeitherStops(array $pixels, bool $strategy): void
    {
        foreach ($pixels as $pixel) {
            $this->chatGptAds($pixel, $strategy);
        }
        $expected = [];
        for ($i = 1; $i <= self::SALES; $i++) {
            $this->sale(1000 + $i, "ORDER-$i");
            foreach ($pixels as $pixel) {
                $expected[] = "$pixel ORDER-$i";
            }
        }

        // Ten milliseconds inside each check: two runs that start together are in one at the same time.
        $children = [$this->start(10), $this->start(10)];
        foreach ($children as [, $pipes]) {
            fwrite($pipes[0], "go\n");
        }
        $runs = array_map(fn (array $child): array => $this->finish($child), $children);

        self::assertSame([null, null], array_column($runs, 'error'), 'no run ends early');
        $handed = [...$runs[0]['events'], ...$runs[1]['events']];
        sort($handed);
        sort($expected);
        self::assertSame($expected, $handed, 'each sale once for each pixel');
        foreach ($runs as $run) {
            self::assertNotSame([], $run['events'], 'the control: the runs overlapped');
        }
        self::assertSame(count($expected), $runs[0]['result']['sent'] + $runs[1]['result']['sent']);
        self::assertSame(
            [['status' => 'sent', 'attempts' => '1', 'n' => (string) count($expected)]],
            self::$db->query('SELECT status, attempts, COUNT(*) AS n FROM 202_destination_deliveries GROUP BY status, attempts')->fetch_all(MYSQLI_ASSOC)
        );
    }

    /** A save locks the destination, then its entry in the account's index: a run waiting for the row holds no such entry. */
    public function testSwitchingOffAnotherDestinationWhileARunWaitsForItFailsNeither(): void
    {
        $first = $this->chatGptAds('px_4821', true);
        $second = $this->chatGptAds('px_7302', true);
        $this->sale(1001, 'ORDER-1');
        // Among other accounts' destinations the server finds this account's by its index.
        self::fixture("INSERT INTO 202_destinations (user_id, type, name, enabled, settings, credentials, created_at, updated_at) VALUES "
            . implode(', ', array_map(static fn (int $n): string => "($n, 'openai_ads', 'Other store', 1, '{\"pixel_id\":\"px_1\"}', '', 1, 1)", range(101, 140))));
        self::$db->query('ANALYZE TABLE 202_destinations')->free();

        $save = $this->secondConnection();
        $save->begin_transaction();
        $save->query("SELECT settings FROM 202_destinations WHERE destination_id = $second FOR UPDATE")->free();
        $run = $this->start(0);
        fwrite($run[1][0], "go\n");
        // The server answers from a copy it refreshes only after 100 ms without a read.
        for ($i = 0; $i < 60 && self::rows('information_schema.INNODB_TRX', "trx_state = 'LOCK WAIT'") === 0; $i++) {
            usleep(150000);
        }
        self::assertLessThan(60, $i, 'the control: the run reached the locked destination');
        self::assertTrue($save->query("UPDATE 202_destinations SET enabled = 0 WHERE destination_id = $second"), 'the save goes through');
        self::assertTrue($save->commit());
        $save->close();
        $done = $this->finish($run);

        self::assertNull($done['error']);
        self::assertSame(['px_4821 ORDER-1'], $done['events'], 'the one still on has its sale, the one switched off has none');
        self::assertSame(
            [[(string) $first, 'sent'], [(string) $second, 'pending']],
            self::$db->query('SELECT destination_id, status FROM 202_destination_deliveries ORDER BY destination_id')->fetch_all()
        );
    }

    public function testARunWhoseLastCheckLosesADeadlockKeepsThatSaleAndGoesOn(): void
    {
        $chatGpt = $this->chatGptAds('px_4821', true);
        $ga4 = (int) $this->store()->create(1, Ga4Destination::TYPE, 'Store GA4', ['measurement_id' => 'G-ABC123'], ['api_secret' => 'store-ga4-secret_0123456789'], time())['destination_id'];
        $this->sale(1001, 'ORDER-1');
        $now = time() + 1;

        $other = $this->secondConnection();
        $collide = function () use (&$collide, $other, $chatGpt): void {
            $collide = null;
            // The check holds the destination and wants the account next; this holds the account and wants the
            // destination. Its hundred new rows make it the one the server keeps.
            $other->begin_transaction();
            $other->query('INSERT INTO 202_site_urls (site_domain_id, site_url_address) VALUES '
                . implode(', ', array_map(static fn (int $n): string => "(1, 'https://shop.example.com/page-$n')", range(1, 100))));
            $other->query('SELECT user_id FROM 202_users WHERE user_id = 1 FOR UPDATE')->free();
            $other->query("UPDATE 202_destinations SET updated_at = updated_at + 1 WHERE destination_id = $chatGpt", MYSQLI_ASYNC);
            usleep(200000);
        };
        $conn = new Connection(self::$db);
        $queue = new DestinationQueue($conn, $this->store(), static function (string $ip) use ($conn, &$collide): bool {
            if ($conn->inTransaction() && $collide !== null) {
                $collide();
            }

            return false;
        });
        try {
            $counts = $queue->sendDue(10, 15, $now);
            self::assertTrue($other->reap_async_query(), 'the other transaction was the one kept');
        } finally {
            $other->rollback();
            $other->close();
        }

        self::assertNull($collide, 'the control: the check was reached');
        self::assertSame(['sent' => 1, 'retrying' => 1, 'failed' => 0, 'withheld' => 0, 'cancelled' => 0], $counts);
        self::assertSame([Ga4Destination::HOST], $this->hosts, 'nothing went to ChatGPT Ads, and the next destination had its sale');
        self::assertSame(
            ['status' => 'pending', 'attempts' => '0', 'next_attempt_at' => (string) ($now + 1), 'last_error' => DestinationQueue::CHECK_COLLIDED, 'openai_strategy_receipts' => null],
            self::$db->query("SELECT status, attempts, next_attempt_at, last_error, openai_strategy_receipts FROM 202_destination_deliveries WHERE destination_id = $chatGpt")->fetch_assoc()
        );

        self::assertSame(1, $queue->sendDue(10, 15, $now + 1)['sent']);
        self::assertSame([Ga4Destination::HOST, OpenAiAdsDestination::HOST], $this->hosts, 'sent once, by the next run');
        self::assertSame(0, array_sum($queue->sendDue(10, 15, $now + 3600)));
        self::assertSame(0, self::rows('202_destination_deliveries', "destination_id IN ($chatGpt, $ga4) AND status <> 'sent'"));
    }

    private function secondConnection(): \mysqli
    {
        return mysqli_connect(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
        );
    }

    /** @return array{0: resource, 1: array<int, resource>} a run that waits for a line on its stdin */
    private function start(int $pause): array
    {
        $proc = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/delivery-run.php', (string) $pause],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            getenv()
        );
        self::assertIsResource($proc);
        self::assertSame("ready\n", fgets($pipes[1]), 'the run did not start');

        return [$proc, $pipes];
    }

    /**
     * @param array{0: resource, 1: array<int, resource>} $child
     * @return array{result: array<string, int>|null, error: ?string, events: list<string>}
     */
    private function finish(array $child): array
    {
        [$proc, $pipes] = $child;
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[0]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($proc), "the run failed:\n$out");

        return json_decode($out, true, 8, JSON_THROW_ON_ERROR);
    }
}
