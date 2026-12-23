<?php

declare(strict_types=1);

namespace Tests\Attribution;

use Api\V3\Controllers\AttributionController;
use Api\V3\Exception\ConflictException;
use Api\V3\Exception\ValidationException;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionReports;
use Prosper202\Attribution\ExportFiles;
use Prosper202\Attribution\ExportRunner;
use Prosper202\Attribution\ExportStore;
use Prosper202\Attribution\ModelType;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Delivery\DeliveryLog;
use Prosper202\Delivery\RetryPolicy;
use Tests\Attribution\Support\AttributionDatabase;

/**
 * The export pipeline over real credits in a scratch database: an export
 * created through the API controller, run by the real runner, written to
 * disk, read back through the download, and delivered to a webhook (a
 * recording transport behind the real guard and sender) through the delivery
 * queue; retries, a replay and a file that is gone; a malformed job failing alone; schedules; the stale-run reclaim;
 * claims that cannot be shared; and the files going with their rows.
 *
 * @group integration
 */
final class AttributionExportsIntegrationTest extends TestCase
{
    use AttributionDatabase {
        setUpBeforeClass as private databaseSetUpBeforeClass;
    }

    private static string $dir;
    private int $now;
    /** @var list<array{options: array<int, mixed>}> */
    private array $deliveries = [];
    /** Runs while a webhook is being delivered (another run's move, in a test). */
    private ?\Closure $onDeliver = null;
    /** @var list<array{status?: int, error?: string|null}> */
    private array $answers = [];
    /** @var list<list<string>> what flaky.example.com resolves to, one answer per lookup */
    private array $flaky = [];

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/p202-export-itest-' . bin2hex(random_bytes(4));
        if (!defined('P202_EXPORT_DIR')) {
            define('P202_EXPORT_DIR', self::$dir);
        }
        self::$dir = (string) constant('P202_EXPORT_DIR');
        self::databaseSetUpBeforeClass();
    }

    private function api(): AttributionController
    {
        return new AttributionController(self::$db, 1);
    }

    /** @param (callable(): int)|null $clock */
    private function runner(?callable $clock = null): ExportRunner
    {
        $guard = new WebhookGuard(fn (string $host): array => $host === 'flaky.example.com'
            ? (array_shift($this->flaky) ?? [])
            : (['hooks.example.com' => ['93.184.216.34'], 'rebind.example.com' => ['10.0.0.9']][$host] ?? []), '');
        $sender = new WebhookSender($guard, function (array $options): array {
            $this->deliveries[] = ['options' => $options];
            if ($this->onDeliver !== null) {
                ($this->onDeliver)();
            }
            $answer = array_shift($this->answers) ?? ['status' => 200];

            return $answer + ['status' => 200, 'error' => null, 'primary_ip' => '93.184.216.34', 'location' => null, 'body' => ''];
        });

        return new ExportRunner($this->conn, new ExportFiles(self::$dir), $sender, $clock ?? fn (): int => $this->now);
    }

    /** One person over two campaigns converting for $12; a stranger converting for $3. */
    private function scenario(): void
    {
        $now = time();
        $this->campaign(1);
        $this->campaign(2);
        $this->click(1, 1, $now - 3 * 86400, '0.50');
        $this->click(2, 2, $now - 2 * 86400, '0.25');
        $this->click(3, 1, $now - 3600, '0.50');
        foreach ([1, 2, 3] as $c) {
            $this->visit($c, (int) self::scalar("SELECT click_time FROM 202_clicks WHERE click_id=$c"), self::cookie('p'));
        }
        $this->click(4, 2, $now - 1800, '0.25');
        $this->visit(4, $now - 1800, self::cookie('stranger'));
        $this->convert(3, '12.00', 'A');
        $this->convert(4, '3.00', 'B');
        $this->work();
        // The runner's clock runs a little ahead of the wall clock, so a job
        // the API queues "now" is due to it whatever second the test is in.
        $this->now = time() + 5;
    }

    private static function row(int $id): array
    {
        return self::all("SELECT * FROM 202_attribution_exports WHERE export_id=$id")[0];
    }

    /** @return array<string, mixed>|null the export's row of the delivery queue */
    private static function queued(int $id): ?array
    {
        return self::all("SELECT * FROM 202_outbox WHERE channel = 'export' AND endpoint_id = $id")[0] ?? null;
    }

    /** @return list<string> the header of each delivery that begins with $name */
    private function headers(string $name): array
    {
        return array_map(static fn (array $d): string => array_values(array_filter(
            $d['options'][CURLOPT_HTTPHEADER],
            static fn (string $h): bool => str_starts_with(strtolower($h), strtolower($name) . ':')
        ))[0] ?? '', $this->deliveries);
    }

    /** A job as 1.9.81 left it: its file written, its webhook not having taken it. */
    private function oldJob(string $status, int $attempts, bool $withFile = true): int
    {
        $id = (new ExportStore($this->conn))->insert(1, $this->defaultModelId(), null, 'campaign', $this->now - 86400, $this->now,
            'https://hooks.example.com/h', 'secretsecretsecret', $this->now - 50);
        $name = (new ExportFiles(self::$dir))->write(1, $id, "as,written,then\n");
        $withFile || unlink(self::$dir . '/' . $name);
        self::$db->query("UPDATE 202_attribution_exports SET status = '$status', attempts = $attempts, file_path = '$name', rows_exported = 1,
            webhook_status_code = 503, last_error = 'The webhook answered 503', created_at = " . ($this->now - 100) . ', updated_at = '
            . ($this->now - 60) . ", completed_at = " . ($status === 'failed' ? $this->now - 60 : 'NULL') . " WHERE export_id = $id");

        return $id;
    }

    public function testAnExportWritesTheWholeBreakdownAndTheDownloadReturnsIt(): void
    {
        $this->scenario();
        $linear = $this->addModel('Linear', ModelType::LINEAR);
        $this->work();
        $created = $this->api()->createExport(['group_by' => 'campaign', 'model_id' => $linear, 'compare_model_id' => $this->defaultModelId()])['data'];
        self::assertSame('pending', $created['status']);
        self::assertFalse($created['file_ready']);
        self::assertArrayNotHasKey('webhook_secret', $created, 'no webhook, no secret');

        $report = $this->runner()->run(10);
        self::assertSame(1, $report['completed']);

        $row = self::row($created['export_id']);
        self::assertSame('completed', $row['status']);
        self::assertTrue(ExportFiles::isName((string) $row['file_path']));
        self::assertSame('2', (string) $row['rows_exported']);
        self::assertSame([], $this->deliveries);

        $file = $this->api()->downloadExport($created['export_id'])['_file'];
        $lines = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), explode("\n", rtrim($file['body'], "\n")));
        self::assertSame(['key', 'name', 'clicks', 'cost', 'attributed_conversions', 'attributed_revenue', 'roi', 'assisted_conversions',
            'compare_attributed_conversions', 'compare_attributed_revenue', 'compare_roi'], $lines[0]);
        $byKey = [];
        foreach (array_slice($lines, 1) as $l) {
            $byKey[$l[0]] = array_combine($lines[0], $l);
        }
        // Linear gives campaign 1 two thirds of $12 and campaign 2 a third
        // plus the stranger's $3; last touch gives campaign 1 all $12.
        self::assertSame('8.00000', $byKey['1']['attributed_revenue']);
        self::assertSame('7.00000', $byKey['2']['attributed_revenue']);
        self::assertSame('12.00000', $byKey['1']['compare_attributed_revenue']);
        self::assertSame('3.00000', $byKey['2']['compare_attributed_revenue']);
        self::assertSame('1.00000', $byKey['1']['cost'], "campaign 1's own two clicks");
        self::assertSame('Campaign 1', $byKey['1']['name']);

        // The file is the report: the same rows breakdownAll() computes.
        $all = (new AttributionReports($this->conn))->breakdownAll(1, $linear, $this->defaultModelId(), $this->defaultModelId(), 'campaign', (int) $row['range_start'], (int) $row['range_end']);
        self::assertCount(count($all['rows']), array_slice($lines, 1));
        self::assertSame('attribution-campaign-export-' . $created['export_id'] . '.csv', $file['filename']);
    }

    public function testAWebhookReceivesTheSignedFile(): void
    {
        $this->scenario();
        $created = $this->api()->createExport(['group_by' => 'traffic_source', 'webhook_url' => 'https://93.184.216.34/p202', 'webhook_secret' => 'a-shared-secret-of-some-length'])['data'];
        self::assertSame('a-shared-secret-of-some-length', $created['webhook_secret'], 'returned once, on create');
        self::assertArrayNotHasKey('webhook_secret', $this->api()->getExport($created['export_id'])['data'], 'and never again');
        self::assertTrue($this->api()->getExport($created['export_id'])['data']['webhook_signed']);
        // A host name, as a row saved earlier would carry: the runner
        // resolves it again and pins the connection to the answer.
        self::$db->query("UPDATE 202_attribution_exports SET webhook_url='https://hooks.example.com/p202' WHERE export_id=" . (int) $created['export_id']);

        $this->answers = [['status' => 202]];
        $this->runner()->run(10);

        $row = self::row($created['export_id']);
        self::assertSame('completed', $row['status']);
        self::assertCount(1, $this->deliveries);
        $shown = $this->api()->getExport((int) $created['export_id'])['data'];
        self::assertSame([202, 'delivered', 1], [$shown['webhook_status_code'], $shown['webhook_delivery']['status'], $shown['webhook_delivery']['attempts']]);
        self::assertStringNotContainsString('a-shared-secret-of-some-length',
            json_encode([$shown, (new DeliveryLog(self::$db))->page(1, DeliveryLog::CHANNELS, null, 10)], JSON_THROW_ON_ERROR));
        $options = $this->deliveries[0]['options'];
        self::assertSame(['hooks.example.com:443:93.184.216.34'], $options[CURLOPT_RESOLVE]);
        $body = $options[CURLOPT_POSTFIELDS];
        self::assertSame((new ExportFiles(self::$dir))->read((string) $row['file_path']), $body, 'the webhook carries the file');
        $headers = implode("\n", $options[CURLOPT_HTTPHEADER]);
        self::assertSame(1, preg_match('/X-P202-Timestamp: (\d+)/', $headers, $t));
        self::assertStringContainsString('X-P202-Signature: sha256=' . hash_hmac('sha256', $t[1] . '.' . $body, 'a-shared-secret-of-some-length'), $headers);
    }

    public function testAGeneratedSecretIsLongAndRandom(): void
    {
        $this->scenario();
        $a = $this->api()->createExport(['webhook_url' => 'https://8.8.8.8/hook'])['data']['webhook_secret'];
        $b = $this->api()->createExport(['webhook_url' => 'https://8.8.8.8/hook'])['data']['webhook_secret'];
        // A Standard Webhooks secret: whsec_ and the base64 of 32 random bytes.
        self::assertMatchesRegularExpression('/^whsec_[A-Za-z0-9+\/]{43}=$/D', $a);
        self::assertSame(32, strlen(\Prosper202\Webhooks\StandardWebhook::keyFor($a)));
        self::assertNotSame($a, $b);
    }

    /** The export runs once: every try, and the replay, sends the file as it was written, under one id. */
    public function testAFailedDeliveryIsTriedByTheSharedRulesAndSentAgainAsTheSameFile(): void
    {
        $this->scenario();
        $start = $this->now;
        $id = $this->api()->createExport(['webhook_url' => 'https://93.184.216.34/p202'])['data']['export_id'];
        $this->answers = array_fill(0, RetryPolicy::MAX_ATTEMPTS, ['status' => 503]);

        $report = $this->runner()->run(10);
        self::assertSame([1, 1], [$report['completed'], $report['retrying']], 'the export is done; its delivery is not');
        $file = (string) self::row($id)['file_path'];
        // The report changes meanwhile; what is sent does not.
        self::$db->query("UPDATE 202_aff_campaigns SET aff_campaign_name = 'Renamed since' WHERE aff_campaign_id = 1");
        self::assertSame(0, array_sum($this->runner()->run(10)), 'not due yet');

        for ($try = 2; $try <= RetryPolicy::MAX_ATTEMPTS; $try++) {
            $this->now = (int) self::queued($id)['next_attempt_at'];
            $report = $this->runner()->run(10);
            self::assertSame($try === RetryPolicy::MAX_ATTEMPTS ? [0, 1] : [1, 0], [$report['retrying'], $report['undelivered']], "try $try");
        }
        self::assertGreaterThan(2 * 86400, $this->now - $start);
        $row = self::row($id);
        self::assertSame(['completed', '1', $file], [$row['status'], (string) $row['attempts'], $row['file_path']], 'run once');
        $shown = $this->api()->getExport($id)['data']['webhook_delivery'];
        self::assertSame(['failed', RetryPolicy::MAX_ATTEMPTS, 503, $start, true],
            [$shown['status'], $shown['attempts'], $shown['last_status_code'], $shown['first_failed_at'], $shown['can_replay']]);

        // Sent again by a person.
        $again = $this->api()->retryExport($id)['data'];
        self::assertSame(['completed', 'pending'], [$again['status'], $again['webhook_delivery']['status']]);
        $this->now = max($this->now, time() + 5);
        self::assertSame(1, $this->runner()->run(10)['delivered']);
        self::assertSame($start, $this->api()->getExport($id)['data']['webhook_delivery']['first_failed_at']);

        self::assertCount(RetryPolicy::MAX_ATTEMPTS + 1, $this->deliveries);
        self::assertCount(1, array_unique(array_map(static fn (array $d): string => $d['options'][CURLOPT_POSTFIELDS], $this->deliveries)), 'one file');
        self::assertStringNotContainsString('Renamed since', $this->deliveries[0]['options'][CURLOPT_POSTFIELDS]);
        self::assertCount(1, array_unique($this->headers('webhook-id')), 'one id');
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('its delivery delivered');
        $this->api()->retryExport($id);
    }

    public function testAReceiversRetryAfterAndGoneAreHonoured(): void
    {
        $this->scenario();
        $id = $this->api()->createExport(['webhook_url' => 'https://93.184.216.34/p202'])['data']['export_id'];
        $this->answers = [['status' => 429, 'retry_after' => '1800'], ['status' => 410]];
        $this->runner()->run(10);
        self::assertGreaterThanOrEqual(1800, (int) self::queued($id)['next_attempt_at'] - $this->now);
        $this->now = (int) self::queued($id)['next_attempt_at'];
        self::assertSame(1, $this->runner()->run(10)['undelivered']);
        self::assertSame(['failed', '2'], [self::queued($id)['status'], (string) self::queued($id)['attempts']]);
    }

    public function testAFileThatIsGoneIsNotSentEmptyAndIsNotSentAgain(): void
    {
        $this->scenario();
        $id = $this->api()->createExport(['webhook_url' => 'https://93.184.216.34/p202'])['data']['export_id'];
        $this->answers = [['status' => 503]];
        $this->runner()->run(10);
        unlink(self::$dir . '/' . self::row($id)['file_path']);
        $this->now = (int) self::queued($id)['next_attempt_at'];

        self::assertSame(1, $this->runner()->run(10)['undelivered']);
        self::assertCount(1, $this->deliveries, 'nothing was sent without its file');
        $shown = $this->api()->getExport($id)['data']['webhook_delivery'];
        self::assertSame(['failed', false], [$shown['status'], $shown['can_replay']]);
        self::assertStringContainsString("the export's file is gone from this server", $shown['reason']);
        self::assertStringContainsString('make the export again', $shown['replay_note']);
        try {
            $this->api()->retryExport($id);
            $refused = '';
        } catch (ConflictException $e) {
            $refused = $e->getMessage();
        }
        self::assertStringContainsString('its file is gone', $refused);
        self::assertSame('failed', self::queued($id)['status']);
    }

    /** A delivery that failed for another reason is asked about its file when it is sent again. */
    public function testAReplayAsksForTheFileFirst(): void
    {
        $this->scenario();
        $id = $this->api()->createExport(['webhook_url' => 'https://93.184.216.34/p202'])['data']['export_id'];
        $this->answers = [['status' => 400]];
        self::assertSame(1, $this->runner()->run(10)['undelivered']);
        unlink(self::$dir . '/' . self::row($id)['file_path']);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('its file is gone');
        $this->api()->retryExport($id);
    }

    /**
     * A resolver that answers nothing once (a DNS hiccup at send time) is not
     * a verdict on the URL: the file is sent once the name resolves.
     */
    public function testAHostThatDoesNotResolveOnceIsTriedAgainAndDelivered(): void
    {
        $this->scenario();
        $store = new ExportStore($this->conn);
        $id = $store->insert(1, $this->defaultModelId(), null, 'campaign', $this->now - 86400, $this->now, 'https://flaky.example.com/h', 'secretsecretsecret', $this->now);

        $this->flaky = [[], ['93.184.216.34']];
        self::assertSame(1, $this->runner()->run(10)['retrying']);
        $row = self::queued($id);
        self::assertSame(['pending', '1'], [$row['status'], (string) $row['attempts']], 'an unresolved host is not a refusal');
        self::assertStringContainsString('does not resolve', (string) $row['last_response_body']);
        self::assertSame([], $this->deliveries, 'nothing was sent while the name did not resolve');

        $this->now = (int) $row['next_attempt_at'];
        self::assertSame(1, $this->runner()->run(10)['delivered']);
        self::assertCount(1, $this->deliveries);
        self::assertSame(['flaky.example.com:443:93.184.216.34'], $this->deliveries[0]['options'][CURLOPT_RESOLVE]);
    }

    /** A receiver that hangs costs one try a run, and the others' files go first the next time. */
    public function testAReceiverThatHangsDelaysNoOther(): void
    {
        $this->scenario();
        $hung = [];
        foreach ([0, 1, 2] as $i) {
            $hung[] = $this->api()->createExport(['webhook_url' => 'https://93.184.216.34/hang' . $i])['data']['export_id'];
        }
        $good = $this->api()->createExport(['webhook_url' => 'https://93.184.216.35/good'])['data']['export_id'];
        $this->answers = [['status' => 0, 'error' => 'Operation timed out'], ['primary_ip' => '93.184.216.35']];

        $report = $this->runner()->run(10);
        self::assertSame([4, 1, 1], [$report['completed'], $report['delivered'], $report['retrying']]);
        self::assertSame('delivered', self::queued($good)['status']);
        self::assertCount(2, $this->deliveries, 'the host that gave no answer is asked once a run');
        self::assertSame([1, 0, 0], array_map(static fn (int $id): int => (int) self::queued($id)['attempts'], $hung));
    }

    public function testTwoRunsAtOnceSendAFileOnce(): void
    {
        $this->scenario();
        $id = $this->api()->createExport(['webhook_url' => 'https://93.184.216.34/p202'])['data']['export_id'];
        $this->onDeliver = function () use ($id): void {
            $this->onDeliver = null;
            self::assertSame(0, array_sum($this->runner()->run(10)), 'the row is leased');
            self::assertSame('pending', self::queued($id)['status']);
        };
        self::assertSame(1, $this->runner()->run(10)['delivered']);
        self::assertCount(1, $this->deliveries);
    }

    /** The job and its delivery are one write: a run that lost the job queues nothing. */
    public function testTheDeliveryIsQueuedWithTheJobsEndOrNotAtAll(): void
    {
        $this->scenario();
        $id = (int) $this->api()->createExport(['webhook_url' => 'https://93.184.216.34/p202'])['data']['export_id'];
        self::assertTrue((new ExportStore($this->conn))->claim($id, $this->now));
        self::$db->query("CREATE TRIGGER p202_export_refused BEFORE INSERT ON 202_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no room'");
        try {
            $this->runner()->runClaimed($id);
            $thrown = '';
        } catch (\Throwable $e) {
            $thrown = $e->getMessage();
        } finally {
            self::$db->query('DROP TRIGGER p202_export_refused');
        }
        self::assertStringContainsString('no room', $thrown);
        self::assertSame('running', self::row($id)['status'], 'not completed without its delivery');

        $file = (string) self::row($id)['file_path'];
        $this->now += ExportRunner::STALE_AFTER + 1;
        self::assertSame(1, $this->runner()->run(10)['delivered']);
        self::assertSame($file, self::row($id)['file_path'], 'the run that took it up again kept the file');
    }

    /** Between a deploy and its upgrade there is no queue: a job with a webhook waits, one without runs. */
    public function testAJobWithAWebhookWaitsForTheUpgrade(): void
    {
        $this->scenario();
        $with = (int) $this->api()->createExport(['webhook_url' => 'https://93.184.216.34/p202'])['data']['export_id'];
        $without = (int) $this->api()->createExport([])['data']['export_id'];
        self::$db->query('RENAME TABLE 202_outbox TO 202_outbox_away');
        try {
            self::assertSame(1, $this->runner()->run(10)['completed']);
            self::assertSame(['pending', 'completed'], [self::row($with)['status'], self::row($without)['status']]);
            self::assertNull($this->api()->getExport($with)['data']['webhook_delivery']);
            self::assertCount(2, $this->api()->listExports([])['data']);
        } finally {
            self::$db->query('RENAME TABLE 202_outbox_away TO 202_outbox');
        }
        self::assertSame(1, $this->runner()->run(10)['delivered']);
        self::assertCount(1, $this->deliveries);
    }

    /** What 1.9.81 left: a job it would try again sends its file, and one it gave up on is a failed delivery. */
    public function testWhatTheOldRunnerLeftIsNeitherLostNorRunAgain(): void
    {
        $this->scenario();
        $waiting = $this->oldJob('pending', 2);
        $waitingGone = $this->oldJob('pending', 1, false);
        $failed = $this->oldJob('failed', 3);

        $report = $this->runner()->run(10);
        self::assertSame([2, 1, 1], [$report['completed'], $report['delivered'], $report['undelivered']]);
        self::assertSame(["as,written,then\n"], array_map(static fn (array $d): string => $d['options'][CURLOPT_POSTFIELDS], $this->deliveries),
            'the file it had written, not a new one, and nothing for the one that is gone');
        self::assertSame(['webhook-id: ' . WebhookSender::exportMessageId('secretsecretsecret', $waiting)], $this->headers('webhook-id'),
            'under the id the old code sent it with');
        self::assertStringContainsString('is gone', (string) self::queued($waitingGone)['last_response_body']);

        $shown = $this->api()->getExport($failed)['data'];
        self::assertSame(['completed', null, 'failed', 3, 503, $this->now - 60, true], [$shown['status'], $shown['last_error'], $shown['webhook_delivery']['status'],
            $shown['webhook_delivery']['attempts'], $shown['webhook_status_code'], $shown['webhook_delivery']['first_failed_at'], $shown['webhook_delivery']['can_replay']]);
        self::assertSame('The webhook answered 503', $shown['webhook_delivery']['reason']);
        $this->api()->retryExport($failed);
        self::assertSame(1, $this->runner()->run(10)['delivered']);
        self::assertSame(0, array_sum($this->runner()->run(10)));
    }

    public function testARefusedDestinationFailsAtOnce(): void
    {
        $this->scenario();
        // Public when saved; it resolves to 10.0.0.9 by the time it runs.
        $store = new ExportStore($this->conn);
        $id = $store->insert(1, $this->defaultModelId(), null, 'campaign', $this->now - 86400, $this->now, 'https://rebind.example.com/h', 'secretsecretsecret', $this->now);
        $this->runner()->run(10);
        $row = self::queued($id);
        self::assertSame('completed', self::row($id)['status']);
        self::assertSame('failed', $row['status']);
        self::assertSame('1', (string) $row['attempts']);
        self::assertStringContainsString('resolves to 10.0.0.9, which is a private address', (string) $row['last_response_body']);
        self::assertSame([], $this->deliveries, 'nothing was sent');
    }

    public function testAMalformedJobFailsAloneAndTheRunCarriesOn(): void
    {
        $this->scenario();
        $store = new ExportStore($this->conn);
        $bad = $store->insert(1, $this->defaultModelId(), null, 'planet', $this->now - 86400, $this->now, null, null, $this->now - 10);
        $gone = $store->insert(1, 999999, null, 'campaign', $this->now - 86400, $this->now, null, null, $this->now - 5);
        $backwards = $store->insert(1, $this->defaultModelId(), null, 'campaign', $this->now, $this->now - 86400, null, null, $this->now - 3);
        $good = $this->api()->createExport([])['data']['export_id'];

        $report = $this->runner()->run(10);
        self::assertSame(['completed' => 1, 'failed' => 3, 'lost' => 0, 'reclaimed' => 0, 'delivered' => 0, 'undelivered' => 0, 'retrying' => 0], $report);
        self::assertStringContainsString('"planet", which is not a report dimension', (string) self::row($bad)['last_error']);
        self::assertStringContainsString('Model 999999 no longer exists', (string) self::row($gone)['last_error']);
        self::assertStringContainsString('starts after it ends', (string) self::row($backwards)['last_error']);
        self::assertSame('completed', self::row($good)['status']);
    }

    public function testAnInactiveModelFailsItsJobWithTheReason(): void
    {
        $this->scenario();
        $linear = $this->addModel('Linear', ModelType::LINEAR);
        $id = $this->api()->createExport(['model_id' => $linear])['data']['export_id'];
        $this->api()->updateModel($linear, ['status' => 'inactive']);
        $this->runner()->run(10);
        self::assertStringContainsString('is inactive, so it has no credits', (string) self::row($id)['last_error']);
    }

    public function testAScheduledExportWaitsForItsTime(): void
    {
        $this->scenario();
        $at = $this->now + 3600;
        $created = $this->api()->createExport(['run_at' => $at])['data'];
        self::assertSame($at, $created['run_at']);
        self::assertSame(0, $this->runner()->run(10)['completed']);
        $this->now = $at;
        self::assertSame(1, $this->runner()->run(10)['completed']);
    }

    public function testAClaimIsTakenOnceAndAStoppedRunIsReclaimed(): void
    {
        $this->scenario();
        $id = $this->api()->createExport([])['data']['export_id'];
        $store = new ExportStore($this->conn);
        self::assertTrue($store->claim($id, $this->now));
        self::assertFalse($store->claim($id, $this->now), 'a second runner cannot take it');
        self::assertSame(0, $this->runner()->run(10)['completed'], 'nor does the runner, while it is running');

        // The runner that took it died: after STALE_AFTER it is pending again.
        $this->now += ExportRunner::STALE_AFTER + 1;
        $report = $this->runner()->run(10);
        self::assertSame(1, $report['reclaimed']);
        self::assertSame(1, $report['completed']);
        self::assertSame('2', (string) self::row($id)['attempts']);
    }

    public function testAJobTakenFromUnderTheRunIsReportedLostAndItsFileIsNotQueued(): void
    {
        // As this run ends the job stops being its own: another run
        // reclaimed it as stale and put it back to pending.
        $this->scenario();
        $id = (int) $this->api()->createExport(['webhook_url' => 'https://93.184.216.34/p202'])['data']['export_id'];
        self::assertTrue((new ExportStore($this->conn))->claim($id, $this->now));
        $clock = function () use ($id): int {
            if (self::row($id)['file_path'] !== null) {
                self::$db->query("UPDATE 202_attribution_exports SET status = 'pending', queued_at = " . ($this->now + 3600) . " WHERE export_id = $id");
            }

            return $this->now;
        };

        self::assertSame('lost', $this->runner($clock)->runClaimed($id), 'a job this run no longer owns is not reported completed');
        self::assertNull(self::queued($id), 'the run that owns it queues the delivery');
        self::assertSame('pending', self::row($id)['status'], 'and the other run\'s state stands');
        self::assertNull(self::row($id)['completed_at']);
    }

    public function testAJobDeletedWhileRunningLeavesNoFileBehind(): void
    {
        // The account (or the model) is deleted while the job runs: the rows
        // go (user-management deletes them whatever their status), and the
        // file this run writes afterwards is named by nothing.
        $this->scenario();
        $id = (int) $this->api()->createExport([])['data']['export_id'];
        $store = new ExportStore($this->conn);
        self::assertTrue($store->claim($id, $this->now));
        $filesBefore = self::files();
        $deleted = false;
        $clock = function () use ($id, &$deleted): int {
            if (!$deleted) {
                $deleted = true;
                self::$db->query("DELETE FROM 202_attribution_exports WHERE export_id = $id");
            }
            return $this->now;
        };

        self::assertSame('lost', $this->runner($clock)->runClaimed($id));
        self::assertTrue($deleted, 'the row was deleted under the run');
        self::assertSame($filesBefore, self::files(), 'no file of the deleted job is left on disk');
    }

    /**
     * A model delete and the export runner agree on who owns a running job:
     * the delete refuses while a runner holds one of the model's exports
     * (as DELETE of a running export does), so the runner's file is never
     * left named by nothing; once the run ends, the delete takes the row and
     * its file, and a claim after the delete finds no row.
     */
    public function testAModelDeleteWaitsForItsRunningExportAndThenTakesItsFile(): void
    {
        $this->scenario();
        $linear = $this->addModel('Linear', ModelType::LINEAR);
        $this->work();
        $id = (int) $this->api()->createExport(['model_id' => $linear])['data']['export_id'];
        $asCompare = (int) $this->api()->createExport(['compare_model_id' => $linear])['data']['export_id'];
        $store = new ExportStore($this->conn);
        self::assertTrue($store->claim($id, $this->now));
        $filesBefore = self::files();

        try {
            $this->api()->deleteModel($linear);
            self::fail('a model whose export is running was deleted');
        } catch (\Api\V3\Exception\ConflictException $e) {
            self::assertStringContainsString('export running (' . $id . ')', $e->getMessage());
        }
        self::assertSame('1', (string) self::scalar("SELECT COUNT(*) FROM 202_attribution_models WHERE model_id = $linear"), 'the model is kept');
        self::assertSame('2', (string) self::scalar("SELECT COUNT(*) FROM 202_attribution_exports WHERE export_id IN ($id, $asCompare)"), 'and its exports');

        self::assertSame('completed', $this->runner()->runClaimed($id), 'the run that held it finishes as its own');
        $file = self::$dir . '/' . self::row($id)['file_path'];
        self::assertFileExists($file);

        $this->api()->deleteModel($linear);
        self::assertFileDoesNotExist($file, 'the delete took the finished job\'s file');
        self::assertSame($filesBefore, self::files(), 'and no file of the model is left');
        self::assertFalse($store->claim($asCompare, $this->now), 'a claim after the delete finds no row');
        self::assertSame(0, $this->runner()->run(10)['completed']);
    }

    /** @return list<string> the export directory's file names */
    private static function files(): array
    {
        $names = array_map('basename', glob(self::$dir . '/*.csv') ?: []);
        sort($names);

        return $names;
    }

    public function testDeletingAnExportOrItsModelRemovesTheFile(): void
    {
        $this->scenario();
        $linear = $this->addModel('Linear', ModelType::LINEAR);
        $hook = ['webhook_url' => 'https://93.184.216.34/p202'];
        $first = $this->api()->createExport($hook)['data']['export_id'];
        $asCompare = $this->api()->createExport(['compare_model_id' => $linear] + $hook)['data']['export_id'];
        $asModel = $this->api()->createExport(['model_id' => $linear])['data']['export_id'];
        $this->work();
        $this->runner()->run(10);
        $files = [];
        foreach ([$first, $asCompare, $asModel] as $id) {
            $files[$id] = self::$dir . '/' . self::row($id)['file_path'];
            self::assertFileExists($files[$id]);
        }
        self::assertNotNull(self::queued($first));
        self::assertNotNull(self::queued($asCompare));

        $this->api()->deleteExport($first);
        self::assertFileDoesNotExist($files[$first]);
        self::assertSame('0', (string) self::scalar("SELECT COUNT(*) FROM 202_attribution_exports WHERE export_id=$first"));
        self::assertNull(self::queued($first), 'nor is its delivery kept');
        self::assertNotNull(self::queued($asCompare));

        $preview = $this->api()->deleteModelPreview($linear)['data'];
        self::assertSame(2, $preview['cascade'][1]['count'], 'the preview counts exports that compare with the model too');
        $this->api()->deleteModel($linear);
        self::assertFileDoesNotExist($files[$asCompare]);
        self::assertFileDoesNotExist($files[$asModel]);
        self::assertSame('0', (string) self::scalar('SELECT COUNT(*) FROM 202_attribution_exports'));
        self::assertNull(self::queued($asCompare));
        self::assertSame('0', (string) self::scalar("SELECT COUNT(*) FROM 202_delivery_receivers WHERE channel = 'export'"));
    }

    public function testARunningExportCannotBeDeleted(): void
    {
        $this->scenario();
        $id = $this->api()->createExport([])['data']['export_id'];
        (new ExportStore($this->conn))->claim($id, $this->now);
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('is running');
        $this->api()->deleteExport($id);
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function refusedCreates(): iterable
    {
        yield 'model id as a string' => [['model_id' => '1'], 'model_id'];
        yield 'unknown field' => [['format' => 'xls'], 'format'];
        yield 'unknown dimension' => [['group_by' => 'planet'], 'group_by'];
        yield 'loopback webhook' => [['webhook_url' => 'https://127.0.0.1/h'], 'webhook_url'];
        yield 'metadata webhook' => [['webhook_url' => 'https://169.254.169.254/latest'], 'webhook_url'];
        yield 'private webhook' => [['webhook_url' => 'https://10.1.2.3/h'], 'webhook_url'];
        yield 'plain http webhook' => [['webhook_url' => 'http://8.8.8.8/h'], 'webhook_url'];
        yield 'decimal-spelled webhook' => [['webhook_url' => 'https://2130706433/h'], 'webhook_url'];
        yield 'secret without webhook' => [['webhook_secret' => 'abcdefghijklmnopqrstuvwxyz'], 'webhook_secret'];
        yield 'short secret' => [['webhook_url' => 'https://8.8.8.8/h', 'webhook_secret' => 'short'], 'webhook_secret'];
        yield 'whsec_ secret that is not base64' => [['webhook_url' => 'https://8.8.8.8/h', 'webhook_secret' => 'whsec_not-base64-at-all!!'], 'webhook_secret'];
        yield 'run_at as a string' => [['run_at' => '1790000000'], 'run_at'];
        yield 'run_at years ahead' => [['run_at' => PHP_INT_MAX], 'run_at'];
        yield 'time as a string' => [['time_from' => '0'], 'time_from'];
        yield 'bad period' => [['period' => 'forever'], 'period'];
    }

    /**
     * @dataProvider refusedCreates
     * @param array<string, mixed> $payload
     */
    public function testACreateTheApiWouldRefuseIsRefusedByField(array $payload, string $field): void
    {
        $this->scenario();
        try {
            $this->api()->createExport($payload);
            self::fail('accepted');
        } catch (ValidationException $e) {
            self::assertArrayHasKey($field, $e->getFieldErrors(), $e->getMessage());
        }
        self::assertSame('0', (string) self::scalar('SELECT COUNT(*) FROM 202_attribution_exports'), 'and nothing was written');
    }

    public function testAnInactiveOrMissingModelIsRefusedAtCreate(): void
    {
        $this->scenario();
        $linear = $this->addModel('Linear', ModelType::LINEAR);
        $this->api()->updateModel($linear, ['status' => 'inactive']);
        try {
            $this->api()->createExport(['model_id' => $linear]);
            self::fail('accepted an inactive model');
        } catch (ConflictException $e) {
            self::assertStringContainsString('inactive', $e->getMessage());
        }
        $this->expectException(ValidationException::class);
        $this->api()->createExport(['model_id' => $this->defaultModelId(), 'compare_model_id' => $this->defaultModelId()]);
    }

    public function testASpreadsheetFormulaInADimensionIsWrittenAsText(): void
    {
        $this->scenario();
        self::$db->query("UPDATE 202_aff_campaigns SET aff_campaign_name='=HYPERLINK(\"http://evil.example\",\"x\")' WHERE aff_campaign_id=1");
        $id = $this->api()->createExport([])['data']['export_id'];
        $this->runner()->run(10);
        $body = $this->api()->downloadExport($id)['_file']['body'];
        self::assertStringContainsString("\"'=HYPERLINK(\"\"http://evil.example\"\",\"\"x\"\")\"", $body);
    }
}
