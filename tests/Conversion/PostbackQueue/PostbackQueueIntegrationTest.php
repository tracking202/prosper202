<?php

declare(strict_types=1);

namespace Tests\Conversion\PostbackQueue;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\ReversalException;
use Prosper202\Conversion\PostbackAuth\PostbackAuthStore;
use Prosper202\Conversion\PostbackAuth\PostbackSignature;
use Prosper202\Conversion\PostbackQueue\PostbackQueue;
use Prosper202\Conversion\PostbackQueue\PostbackWorker;
use Prosper202\Conversion\PostbackQueue\Receipt;
use Prosper202\Database\Connection;

/**
 * Postbacks answered before they are recorded, through pb.php and gpb.php as
 * the server runs them and workers in processes of their own.
 *
 * @group integration
 */
final class PostbackQueueIntegrationTest extends TestCase
{
    use \Tests\Report\ScratchReportDatabase;

    private const USER = 8101;
    private const CAMPAIGN = 8101;
    private const PUBLIC_CAMPAIGN = 98101;
    private const S2S = 8101;
    private const IMAGE = 8102;
    private const FIRST_CLICK = 81010001;

    private static int $clicks = 0;

    public static function setUpBeforeClass(): void
    {
        if (!self::connectScratch()) {
            return;
        }
        if (!class_exists('DataEngine', false)) {
            eval('class DataEngine { public function setDirtyHour($id) {} }');
        }
        self::user(self::USER);
        self::q('INSERT INTO 202_users_pref SET user_id = ' . self::USER . ", user_pref_privacy = 'disabled', user_pref_fast_postbacks = 1");
        self::postbackAuthOff(self::USER);
        self::row('202_aff_campaigns', [
            'aff_campaign_id' => self::CAMPAIGN, 'aff_campaign_id_public' => self::PUBLIC_CAMPAIGN, 'user_id' => self::USER,
            'aff_network_id' => 0, 'aff_campaign_name' => 'store', 'aff_campaign_url' => 'https://shop.example/',
            'aff_campaign_payout' => 3, 'aff_campaign_foreign_payout' => 3, 'aff_campaign_time' => time(), 'payout_mode' => 'accumulate',
        ]);
        foreach ([self::S2S => 4, self::IMAGE => 1] as $account => $type) {
            self::row('202_ppc_accounts', ['ppc_account_id' => $account, 'user_id' => self::USER, 'ppc_network_id' => 0,
                'ppc_account_name' => 'ads', 'ppc_account_time' => time()]);
            self::row('202_ppc_account_pixels', ['ppc_account_id' => $account, 'pixel_type_id' => $type,
                'pixel_code' => 'http://127.0.0.1:9/pb?s=[[subid]]&tx=[[transactionid]]']);
        }
    }

    protected function setUp(): void
    {
        self::requireScratch();
        self::q('DELETE FROM 202_postback_queue');
        self::q('UPDATE 202_users_pref SET user_pref_fast_postbacks = 1 WHERE user_id = ' . self::USER);
    }

    private static function click(int $account = 0): int
    {
        $click = self::FIRST_CLICK + self::$clicks++;
        $columns = "click_id = $click, user_id = " . self::USER . ', aff_campaign_id = ' . self::CAMPAIGN
            . ", ppc_account_id = $account, click_cpc = 0.25, click_payout = 3, click_lead = 0, click_time = " . (time() - 60);
        self::q("INSERT INTO 202_clicks SET $columns");
        self::q("INSERT INTO 202_clicks_spy SET $columns");
        self::q("INSERT INTO 202_clicks_tracking SET click_id = $click, c1_id = 0, c2_id = 0, c3_id = 0, c4_id = 0");
        LatestVisit::refresh(new Connection(self::$db), $click);

        return $click;
    }

    /** @return resource */
    private static function start(array $command, array $env)
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_log=', ...$command],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env + getenv()
        );
        self::assertIsResource($proc);
        self::$pipes[(int) $proc] = $pipes;

        return $proc;
    }

    /** @var array<int, array<int, resource>> */
    private static array $pipes = [];

    /** @return array{string, string} */
    private static function end($proc): array
    {
        $pipes = self::$pipes[(int) $proc];
        $said = [(string) stream_get_contents($pipes[1]), (string) stream_get_contents($pipes[2])];
        proc_close($proc);

        return $said;
    }

    /** @return resource */
    private static function send(string $endpoint, string $query, bool $releases = false)
    {
        return self::start(
            [dirname(__DIR__, 2) . '/StaticEndpoint/fixtures/postback-endpoint-runner.php', $endpoint],
            ['P202_TEST_QUERY' => $query, 'P202_TEST_RELEASES' => $releases ? '1' : '0']
        );
    }

    private static function ask(string $endpoint, string $query, bool $releases = false): string
    {
        [$out] = self::end(self::send($endpoint, $query, $releases));

        return $out;
    }

    /** @return resource */
    private static function worker(int $later = 0)
    {
        return self::start([__DIR__ . '/fixtures/worker.php'], ['P202_TEST_LATER' => (string) $later]);
    }

    private static function work(int $later = 0): array
    {
        [$out, $err] = self::end(self::worker($later));
        $said = json_decode($out, true);
        self::assertIsArray($said, $out . $err);

        return $said;
    }

    /** @return list<array<string, string|null>> */
    private static function rows(string $sql): array
    {
        $result = self::$db->query($sql);
        self::assertInstanceOf(\mysqli_result::class, $result, (string) self::$db->error);

        return $result->fetch_all(MYSQLI_ASSOC);
    }

    private static function conversions(int $click): array
    {
        return self::rows("SELECT conv_id, transaction_id, click_payout, conv_time FROM 202_conversion_logs WHERE click_id = $click AND deleted = 0 ORDER BY conv_id");
    }

    private static function receipts(int $click): array
    {
        return self::rows("SELECT * FROM 202_postback_queue WHERE click_id = $click ORDER BY receipt_id");
    }

    private static function another(): \mysqli
    {
        return new \mysqli(
            (string) getenv('P202_TEST_DB_HOST'),
            (string) getenv('P202_TEST_DB_USER'),
            (string) getenv('P202_TEST_DB_PASS'),
            (string) getenv('P202_TEST_DB_NAME'),
            (int) getenv('P202_TEST_DB_PORT')
        );
    }

    private static function until(callable $happens, string $what): void
    {
        for ($i = 0; $i < 200; $i++) {
            if ($happens()) {
                return;
            }
            usleep(50000);
        }
        self::fail("never happened: $what");
    }

    public function testAnAcceptedPostbackIsKeptAnsweredAndRecordedByTheWorker(): void
    {
        $click = self::click(self::S2S);
        self::assertSame("STATUS 202\n" . '{"error":false,"code":202,"msg":"Postback successful"}', self::ask('gpb', "subid=$click&amount=7.50&txid=K1"));
        self::assertSame([], self::conversions($click), 'not recorded yet');
        [$receipt] = self::receipts($click);
        self::assertSame('queued', $receipt['status']);
        $log = self::rows("SELECT outcome, accepted, http_status FROM 202_inbound_log WHERE click_id = $click");
        self::assertSame([['outcome' => 'queued', 'accepted' => '1', 'http_status' => '202']], $log);

        self::assertSame(1, self::work()['done']);
        $rows = self::conversions($click);
        self::assertSame(
            [['K1', '7.50000', $receipt['received_at']]],
            array_map(static fn (array $r): array => [$r['transaction_id'], $r['click_payout'], $r['conv_time']], $rows),
            'dated when it came'
        );
        [$receipt] = self::receipts($click);
        self::assertSame(['done', 'recorded', $rows[0]['conv_id'], null], [$receipt['status'], $receipt['outcome'], $receipt['conversion_id'], $receipt['payload']]);
        self::assertSame(
            [['outcome' => 'recorded', 'conversion_id' => $rows[0]['conv_id']]],
            self::rows("SELECT outcome, conversion_id FROM 202_inbound_log WHERE click_id = $click")
        );
        self::assertCount(1, self::rows('SELECT 1 FROM 202_notification_pending WHERE conv_id = ' . $rows[0]['conv_id']), 'its traffic source is told');
        self::assertSame(0, self::work()['done'], 'once');
    }

    /** The clock moved on between the request and its receipt. */
    public function testTheReceiptAndItsSaleAreDatedWhenTheRequestCame(): void
    {
        $click = self::click(self::S2S);
        $came = time() - 3;
        $receipt = Receipt::of(
            ['click_id' => $click, 'user_id' => self::USER, 'conv_time' => $came, 'ip' => '203.0.113.7', 'pixel_type' => 2,
                'user_agent' => '', 'click_payout' => '7.50', 'source' => 'postback', 'once_per_click' => false],
            MatchMethod::CLICK_ID,
            '',
            true,
            '7.50',
            'CAME',
            [],
            [],
            []
        );
        self::assertNotNull($receipt);
        self::assertNotNull((new PostbackQueue(new Connection(self::$db)))->accept('gpb', $receipt));

        self::assertSame((string) $came, self::receipts($click)[0]['received_at']);
        self::assertSame(1, self::work()['done']);
        self::assertSame([(string) $came], array_column(self::conversions($click), 'conv_time'));
    }

    public function testWhereTheSenderCanBeLetGoTheRequestRecordsItAfterItsAnswer(): void
    {
        $click = self::click();
        self::assertSame("STATUS 200\n", self::ask('pb', 'acip=' . self::PUBLIC_CAMPAIGN . "&subid=$click&txid=R1", true));
        self::assertCount(1, self::conversions($click));
        self::assertSame([['outcome' => 'recorded']], self::rows("SELECT outcome FROM 202_inbound_log WHERE click_id = $click"));
    }

    /** Each case is answered and stored the same with the setting on as off. */
    public function testWhatNeedsTheWritersVerdictIsNotQueued(): void
    {
        $cases = [
            'no such click' => ['gpb', 'subid=99&txid=A', 404],
            'another campaign' => ['pb', 'acip=' . self::PUBLIC_CAMPAIGN . '&subid=99&txid=A', 404],
            'no such campaign' => ['pb', 'acip=5&subid={click}', 200],
            'a refund of nothing' => ['gpb', 'subid={click}&txid=NONE&status=reversed', 404],
            'too much' => ['gpb', 'subid={click}&amount=99999999999&txid=B', 422],
            'a negative amount' => ['gpb', 'subid={click}&amount=-1&txid=C', 200],
            'refuses consent' => ['gpb', 'subid={click}&txid=D&p202_consent=0', 200],
            'an image pixel' => ['gpb', 'subid={image}&txid=E', 202],
        ];
        $answers = [];
        foreach ([1, 0] as $on) {
            self::q("UPDATE 202_users_pref SET user_pref_fast_postbacks = $on WHERE user_id = " . self::USER);
            foreach ($cases as $what => [$endpoint, $query, $status]) {
                [$click, $image] = [self::click(), self::click(self::IMAGE)];
                $answer = self::ask($endpoint, strtr($query, ['{click}' => (string) $click, '{image}' => (string) $image]));
                self::assertStringStartsWith("STATUS $status\n", $answer, "$what, setting $on");
                $answers[$on][$what] = str_replace([(string) $click, (string) $image], '#', $answer)
                    . count(self::conversions($click)) . count(self::conversions($image));
                self::assertSame([], self::receipts($click), "$what is not queued");
            }
        }
        self::assertSame($answers[0], $answers[1]);
    }

    /** What the request proved is kept with it, so BotHold reads the queued sale as it does one recorded at once. */
    public function testWhatProvedThePostbackIsRecordedWithIt(): void
    {
        $auth = (new PostbackAuthStore(new Connection(self::$db)))->ensureCredentials(self::USER, time());
        [$byToken, $idless, $signed, $by, $none] = [self::click(), self::click(), self::click(), self::click(), self::click()];
        self::ask('gpb', "subid=$byToken&amount=2&txid=P1&p202_token=" . $auth->token);
        self::ask('pb', 'acip=' . self::PUBLIC_CAMPAIGN . "&subid=$idless&p202_token=" . $auth->token);
        self::ask('gpb', PostbackSignature::signedQuery('gpb', ['subid' => (string) $signed, 'txid' => 'P2'], (string) $auth->secret, time()));
        self::ask('gpb', "subid=$by&amount=2&txid=P3&p202_token=" . str_repeat('0', strlen((string) $auth->token)));
        self::ask('gpb', "subid=$none&amount=2&txid=P4");
        foreach ([$byToken, $idless, $signed, $by, $none] as $click) {
            self::assertCount(1, self::receipts($click), 'kept to record later');
            self::assertSame([], self::conversions($click));
        }

        self::work();
        foreach ([$byToken => 'token', $idless => 'token', $signed => 'signature', $by => 'none', $none => 'none'] as $click => $proved) {
            self::assertSame([['confirmed_by' => $proved]], self::rows("SELECT confirmed_by FROM 202_conversion_logs WHERE click_id = $click"));
        }

        // A second report with the token confirms the sale the first one could not, id or none.
        $later = self::click();
        self::ask('pb', 'acip=' . self::PUBLIC_CAMPAIGN . "&subid=$later");
        self::work();
        self::assertSame("STATUS 200\n", self::ask('pb', 'acip=' . self::PUBLIC_CAMPAIGN . "&subid=$later&p202_token=" . $auth->token));
        self::work();
        self::assertSame([['confirmed_by' => 'token']], self::rows("SELECT confirmed_by FROM 202_conversion_logs WHERE click_id = $later"));
    }

    public function testARepeatOfASaleOnFileIsAnsweredByTheWriter(): void
    {
        $click = self::click(self::S2S);
        self::ask('gpb', "subid=$click&amount=2&txid=T1");
        self::work();
        self::assertSame("STATUS 200\n", self::ask('gpb', "subid=$click&amount=2&txid=T1"));
        self::assertCount(1, self::receipts($click), 'the repeat was not kept');
        self::assertCount(1, self::conversions($click));
    }

    /** Ten senders at once, five sales each sent twice, on each of four clicks, and four workers beside them. */
    public function testNothingIsLostOrCountedTwiceUnderConcurrentSendersAndWorkers(): void
    {
        $clicks = [self::click(), self::click(), self::click(), self::click()];
        $procs = [];
        $sent = [];
        foreach ($clicks as $click) {
            foreach (['S1', 'S2', 'S3', 'S4', 'S5', 'S1', 'S2', 'S3', 'S4', 'S5'] as $id) {
                $sent[] = "subid=$click&amount=1.25&txid=$id";
            }
        }
        shuffle($sent);
        foreach (array_chunk($sent, 10) as $round => $queries) {
            $procs = array_map(static fn (string $query) => self::send('gpb', $query, $round % 2 === 0), $queries);
            $workers = [self::worker(), self::worker(), self::worker(), self::worker()];
            foreach ($procs as $proc) {
                [$out, $err] = self::end($proc);
                self::assertStringStartsWith("STATUS 200\n", $out, $err);
            }
            foreach ($workers as $proc) {
                self::end($proc);
            }
        }
        self::work(120);
        foreach ($clicks as $click) {
            $ids = array_column(self::conversions($click), 'transaction_id');
            sort($ids);
            self::assertSame(['S1', 'S2', 'S3', 'S4', 'S5'], $ids, "click $click");
            self::assertSame(
                [['click_payout' => '6.25000', 'click_lead' => '1']],
                self::rows("SELECT click_payout, click_lead FROM 202_clicks WHERE click_id = $click")
            );
        }
        self::assertSame([], self::rows("SELECT receipt_id, last_error FROM 202_postback_queue WHERE status <> 'done'"));
    }

    public function testAnIdlessPostbackSentTwiceConvertsItsClickOnce(): void
    {
        $click = self::click();
        $procs = [self::send('gpb', "subid=$click"), self::send('gpb', "subid=$click"), self::send('gpb', "subid=$click")];
        array_map(self::end(...), $procs);
        self::assertCount(3, self::receipts($click));
        $workers = [self::worker(), self::worker(), self::worker()];
        array_map(self::end(...), $workers);
        self::work(120);
        self::assertCount(1, self::conversions($click));
    }

    public function testAWorkerKilledInsideTheWriteLosesNothing(): void
    {
        $click = self::click();
        self::ask('gpb', "subid=$click&amount=4&txid=X1");
        $holder = self::another();
        $holder->begin_transaction();
        $holder->query("SELECT 1 FROM 202_clicks WHERE click_id = $click FOR UPDATE");
        $worker = self::worker();
        self::until(static fn (): bool => self::receipts($click)[0]['attempts'] === '1', 'the claim');
        usleep(300000);
        proc_terminate($worker, 9);
        self::end($worker);
        $holder->rollback();

        self::assertSame([], self::conversions($click));
        self::assertSame('queued', self::receipts($click)[0]['status']);
        self::assertSame(0, self::work()['done'], 'held for its lease');
        self::assertSame(1, self::work(PostbackQueue::LEASE_SECONDS + 1)['done'], 'then another worker takes it');
        self::assertCount(1, self::conversions($click));
    }

    public function testAWorkerKilledAfterTheWriteDoesNotCountItAgain(): void
    {
        $click = self::click();
        self::ask('gpb', "subid=$click&amount=4&txid=X2");
        $clickHolder = self::another();
        $clickHolder->begin_transaction();
        $clickHolder->query("SELECT 1 FROM 202_clicks WHERE click_id = $click FOR UPDATE");
        $worker = self::worker();
        self::until(static fn (): bool => self::receipts($click)[0]['attempts'] === '1', 'the claim');
        $receiptHolder = self::another();
        $receiptHolder->begin_transaction();
        $receiptHolder->query("SELECT 1 FROM 202_postback_queue WHERE click_id = $click FOR UPDATE");
        $clickHolder->rollback();
        self::until(static fn (): bool => self::conversions($click) !== [], 'the commit');
        usleep(300000);
        proc_terminate($worker, 9);
        self::end($worker);
        // The server finishes a statement whose client is gone; a machine that went down would not have sent it.
        foreach (self::rows("SELECT id FROM information_schema.processlist WHERE info LIKE 'UPDATE 202_postback_queue SET status%'") as $session) {
            self::q('KILL ' . $session['id']);
        }
        self::until(static fn (): bool => self::rows("SELECT id FROM information_schema.processlist WHERE info LIKE 'UPDATE 202_postback_queue SET status%'") === [], 'the end of its session');
        $receiptHolder->rollback();

        self::assertSame('queued', self::receipts($click)[0]['status'], 'recorded, and the receipt does not know');
        self::q("DELETE FROM 202_dataengine WHERE click_id = $click");
        self::work(PostbackQueue::LEASE_SECONDS + 1);
        $rows = self::conversions($click);
        self::assertCount(1, $rows);
        [$receipt] = self::receipts($click);
        self::assertSame(['done', 'recorded', $rows[0]['conv_id']], [$receipt['status'], $receipt['outcome'], $receipt['conversion_id']]);
        self::assertSame(
            [['income' => '4.00000']],
            self::rows("SELECT income FROM 202_dataengine WHERE click_id = $click"),
            'the report row the killed worker did not write'
        );
    }

    public function testAPoisonReceiptFailsVisiblyAndHoldsBackOnlyItsOwnClick(): void
    {
        [$bad, $good] = [self::click(), self::click()];
        self::ask('gpb', "subid=$bad&amount=1&txid=P1");
        self::ask('gpb', "subid=$bad&amount=1&txid=P2");
        self::ask('gpb', "subid=$good&amount=1&txid=P3");
        $payload = json_decode((string) self::receipts($bad)[0]['payload'], true);
        $payload['log']['source'] = 'no such source';
        self::q('UPDATE 202_postback_queue SET payload = ' . self::str((string) json_encode($payload)) . ' WHERE receipt_id = ' . self::receipts($bad)[0]['receipt_id']);

        self::assertSame(['done' => 1, 'waiting' => 1], array_intersect_key(self::work(), ['done' => 1, 'waiting' => 1]));
        self::assertCount(1, self::conversions($good), 'another click is not held back');
        self::assertSame([], self::conversions($bad));
        $later = 0;
        for ($try = 2; $try <= PostbackQueue::MAX_TRIES; $try++) {
            $later += PostbackQueue::WAITS[$try - 2] + 1;
            self::assertSame((string) ($try - 1), self::receipts($bad)[0]['attempts']);
            self::work($later);
        }
        [$first, $second] = self::receipts($bad);
        self::assertSame(['failed', '8'], [$first['status'], $first['attempts']]);
        self::assertStringContainsString('is not a ledger source', $first['last_error']);
        self::assertNotNull($first['payload'], 'kept, to try again');
        self::assertSame('done', $second['status'], 'the click\'s next one went on');
        self::assertSame(['P2'], array_column(self::conversions($bad), 'transaction_id'));

        $status = (new PostbackQueue(new Connection(self::$db)))->status(self::USER);
        self::assertSame([0, 1, 'P1'], [$status['waiting'], $status['failed'], $status['failed_receipts'][0]['transaction_id']]);
        self::assertSame(0, (new PostbackQueue(new Connection(self::$db)))->retry(self::USER + 1, null, time()), 'not another account\'s');
        self::assertSame(
            [['outcome' => 'failed', 'accepted' => '0']],
            self::rows('SELECT outcome, accepted FROM 202_inbound_log WHERE inbound_id = ' . $first['inbound_id'])
        );

        $payload['log']['source'] = 'postback';
        self::q('UPDATE 202_postback_queue SET payload = ' . self::str((string) json_encode($payload)) . ' WHERE receipt_id = ' . $first['receipt_id']);
        self::assertSame(1, (new PostbackQueue(new Connection(self::$db)))->retry(self::USER, null, time()));
        self::work();
        self::assertSame(['P1', 'P2'], array_column(self::rows("SELECT transaction_id FROM 202_conversion_logs WHERE click_id = $bad ORDER BY transaction_id"), 'transaction_id'));
        self::assertSame(
            [['outcome' => 'recorded', 'accepted' => '1']],
            self::rows('SELECT outcome, accepted FROM 202_inbound_log WHERE inbound_id = ' . $first['inbound_id'])
        );
    }

    public function testTheApiShowsAndRetriesTheAccountsOwnOnly(): void
    {
        [$click, $other] = [self::click(), self::click()];
        self::ask('gpb', "subid=$click&amount=1&txid=A1");
        self::ask('gpb', "subid=$other&amount=1&txid=A2");
        self::q("UPDATE 202_postback_queue SET status = 'failed', attempts = 8, finished_at = 5, last_error = 'why' WHERE click_id = $click");
        $receipt = (int) self::receipts($click)[0]['receipt_id'];
        $mine = new \Api\V3\Controllers\PostbackQueueController(self::$db, self::USER);
        $theirs = new \Api\V3\Controllers\PostbackQueueController(self::$db, self::USER + 1);

        $shown = $mine->show([])['data'];
        self::assertSame([true, 1, 1], [$shown['enabled'], $shown['waiting'], $shown['failed']]);
        self::assertSame([$receipt, $click, 'A1', 'why'], array_map(
            static fn (string $key): mixed => $shown['failed_receipts'][0][$key],
            ['receipt_id', 'click_id', 'transaction_id', 'error']
        ));
        self::assertArrayNotHasKey('payload', $shown['failed_receipts'][0]);
        $nothing = $theirs->show([])['data'];
        self::assertSame([false, 0, null, 0, []], [$nothing['enabled'], $nothing['waiting'], $nothing['oldest_waiting_at'], $nothing['failed'], $nothing['failed_receipts']]);

        self::assertSame(0, $theirs->retry([])['data']['queued']);
        $waiting = (int) self::receipts($other)[0]['receipt_id'];
        foreach ([[$theirs, $receipt], [$mine, $waiting]] as [$api, $id]) {
            try {
                $api->retry(['receipt_id' => $id]);
                self::fail('retried ' . $id);
            } catch (\Api\V3\Exception\NotFoundException $e) {
                self::assertSame('No failed postback has receipt_id ' . $id . '.', $e->getMessage());
            }
        }
        foreach ([['receipt_id' => '7'], ['receipt_id' => 0], ['receipt_id' => null], ['receipt' => 7]] as $body) {
            try {
                $mine->retry($body);
                self::fail('took ' . json_encode($body));
            } catch (\Api\V3\Exception\ValidationException $e) {
                self::assertSame([key($body)], array_keys($e->toArray()['field_errors'] ?? []));
            }
        }
        self::assertSame('failed', self::receipts($click)[0]['status'], 'none of those touched it');
        self::assertSame(1, $mine->retry(['receipt_id' => $receipt])['data']['queued']);
        self::work();
        self::assertCount(1, self::conversions($click));
    }

    public function testAReceiptThatEndsItsProcessEveryTimeRunsOutOfTries(): void
    {
        $click = self::click();
        self::ask('gpb', "subid=$click&amount=1&txid=F1");
        self::q('UPDATE 202_postback_queue SET attempts = ' . PostbackQueue::MAX_TRIES . " WHERE click_id = $click");
        self::assertSame(1, self::work()['failed']);
        self::assertStringContainsString('ended before it could say why', self::receipts($click)[0]['last_error']);
        self::assertSame([], self::conversions($click));
    }

    public function testARefundThatOvertakesItsQueuedSaleRecordsTheSaleFirst(): void
    {
        $click = self::click();
        self::ask('gpb', "subid=$click&amount=9&txid=Z1");
        self::assertSame([], self::conversions($click));
        self::assertSame("STATUS 200\n", self::ask('gpb', "subid=$click&txid=Z1&status=reversed"));
        self::assertSame(['9.00000', '-9.00000'], array_column(self::conversions($click), 'click_payout'));
        self::assertSame('done', self::receipts($click)[0]['status']);
    }

    public function testARefundWhoseSaleCannotBeRecordedYetIsAFailureTheSenderRetries(): void
    {
        $click = self::click();
        self::ask('gpb', "subid=$click&amount=9&txid=Z2");
        $whole = (string) self::receipts($click)[0]['payload'];
        $payload = json_decode($whole, true);
        $payload['log']['source'] = 'no such source';
        self::q('UPDATE 202_postback_queue SET payload = ' . self::str((string) json_encode($payload)) . " WHERE click_id = $click");
        foreach (['txid=Z2&status=reversed', 'txid=Z2&amount=-9'] as $refund) {
            self::assertStringStartsWith("STATUS 500\n", self::ask('gpb', "subid=$click&$refund"), $refund);
        }
        self::assertSame([], self::conversions($click), 'the refund did not take the sale\'s id');
        self::assertSame('1', self::receipts($click)[0]['attempts'], 'the try that was due counts, the one another request made early does not');
        self::q('UPDATE 202_postback_queue SET payload = ' . self::str($whole) . " WHERE click_id = $click");
        self::assertSame("STATUS 200\n", self::ask('gpb', "subid=$click&txid=Z2&amount=-9"));
        self::assertSame(['9.00000', '-9.00000'], array_column(self::conversions($click), 'click_payout'));
    }

    public function testAnyOtherWriterOnTheClickComesAfterItsQueuedPostbacks(): void
    {
        $click = self::click();
        self::ask('gpb', "subid=$click&amount=2&txid=W1");
        $repo = new MysqlConversionRepository(new Connection(self::$db));
        $repo->record(self::USER, ['click_id' => $click, 'transaction_id' => 'W2', 'payout' => '3', 'source' => 'api'], MatchMethod::CLICK_ID);
        self::assertSame(['W1', 'W2'], array_column(self::conversions($click), 'transaction_id'));

        $this->expectException(ReversalException::class);
        $repo->record(self::USER, ['click_id' => $click, 'transaction_id' => 'none', 'reversal' => true, 'source' => 'api'], MatchMethod::CLICK_ID);
    }

    public function testALockThatLastsIsNotTheReceiptsFailure(): void
    {
        $click = self::click();
        self::ask('gpb', "subid=$click&amount=2&txid=L1");
        self::q('UPDATE 202_postback_queue SET attempts = ' . (PostbackQueue::MAX_TRIES - 1) . " WHERE click_id = $click");
        $holder = self::another();
        $holder->begin_transaction();
        $holder->query("SELECT 1 FROM 202_clicks WHERE click_id = $click FOR UPDATE");
        self::q('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $worked = (new PostbackWorker(new Connection(self::$db)))->drain(1);
        } finally {
            self::q('SET SESSION innodb_lock_wait_timeout = 50');
            $holder->rollback();
        }
        self::assertSame([1, 0], [$worked['waiting'], $worked['failed']]);
        self::assertSame(1, self::work(3600)['done']);
        self::assertCount(1, self::conversions($click));
    }

    public function testAClickKeepsNoMoreThanItsShareAndTheRestAreRecordedAtOnce(): void
    {
        $click = self::click();
        self::ask('gpb', "subid=$click&amount=1&txid=M1");
        for ($i = 2; $i <= PostbackQueue::MAX_PER_CLICK; $i++) {
            self::q("INSERT INTO 202_postback_queue (user_id, click_id, endpoint, status, next_attempt_at, received_at, payload)"
                . " SELECT user_id, click_id, endpoint, status, next_attempt_at, received_at, REPLACE(payload, 'M1', 'M$i')"
                . " FROM 202_postback_queue WHERE click_id = $click ORDER BY receipt_id LIMIT 1");
        }
        self::ask('gpb', "subid=$click&amount=1&txid=LAST");
        $ids = array_column(self::conversions($click), 'transaction_id');
        self::assertCount(PostbackQueue::MAX_PER_CLICK + 1, $ids);
        self::assertSame('LAST', end($ids), 'after every one that waited');
    }

    public function testWithoutItsTableAPostbackIsRecordedBeforeItIsAnswered(): void
    {
        $click = self::click();
        self::q('RENAME TABLE 202_postback_queue TO 202_postback_queue_away');
        try {
            self::assertSame("STATUS 200\n", self::ask('gpb', "subid=$click&amount=2&txid=N1"));
            self::assertCount(1, self::conversions($click));
        } finally {
            self::q('RENAME TABLE 202_postback_queue_away TO 202_postback_queue');
        }
    }

    public function testRecordedReceiptsAreForgottenAfterADayAndFailedOnesAfterThirty(): void
    {
        $now = time();
        foreach ([['done', 90000], ['done', 100], ['failed', 90000], ['failed', 2600000]] as [$status, $ago]) {
            self::row('202_postback_queue', ['user_id' => self::USER, 'click_id' => 1, 'endpoint' => 'pb', 'status' => $status,
                'next_attempt_at' => 0, 'received_at' => 0, 'finished_at' => $now - $ago]);
        }
        $queue = new PostbackQueue(new Connection(self::$db));
        self::assertSame(2, $queue->prune($now, 1));
        self::assertSame([['status' => 'done'], ['status' => 'failed']], self::rows('SELECT status FROM 202_postback_queue ORDER BY status'));
    }
}
