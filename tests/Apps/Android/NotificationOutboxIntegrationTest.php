<?php

declare(strict_types=1);

namespace Tests\Apps\Android;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\WebhookGuard;
use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickRetention;
use Prosper202\Conversion\AdPlatformConsent;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Database\Connection;
use Prosper202\Notifications\CorrectionUrls;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Notifications\PostbackResult;
use Prosper202\Notifications\PostbackSender;

/**
 * The outbox's delivery unit and its once-per-outcome table, against a real
 * server (plan §5.10, "Notifications" and "Once per outcome").
 *
 * The rows are written through queueReached() and moved through the states
 * a worker leaves them in by UPDATE, so each case reads what onReplaced()
 * and sendDue() do with a given state rather than how the state came about;
 * InstallIntakeIntegrationTest drives the same through the goal engine.
 *
 * @group integration
 */
final class NotificationOutboxIntegrationTest extends TestCase
{
    use AndroidDatabase;

    private const OLD = 1000;
    private const NEW = 2000;
    private const FIX = 'https://ts.example/fix?v=[[p202_goal_value]]&was=[[p202_previous_value]]&k=[[p202_notification]]';
    private const LOOPBACK = 'not sent: 127.0.0.1, which is a loopback address.'
        . ' Postbacks are only sent to public addresses.';

    private function outboxWith(callable $fetch, ?string $correctionUrl = null): NotificationOutbox
    {
        return new NotificationOutbox(new Connection(self::$db), fn (): int => $this->clock, $fetch,
            $correctionUrl === null ? null : static fn (int $pixel, int $destination): ?string => $correctionUrl);
    }

    /** Replace account 70's server pixels with these (pixel id => code). */
    private static function pixels(array $codes): void
    {
        self::fixture('DELETE FROM 202_ppc_account_pixels WHERE ppc_account_id = 70 AND pixel_type_id = 4');
        foreach ($codes as $id => $code) {
            self::fixture("INSERT INTO 202_ppc_account_pixels SET pixel_id=$id, ppc_account_id=70, pixel_type_id=4, pixel_code='" . self::$db->real_escape_string($code) . "'");
        }
    }

    private function queue(int $convId): int
    {
        // The conversion the rows are for: without it nothing says its visitor consented (AdPlatformConsent).
        self::fixture("INSERT IGNORE INTO 202_conversion_logs SET conv_id = $convId, click_id = 100, campaign_id = 30, user_id = 1,
            click_payout = 4, click_time = 1, conv_time = 1, source = 'goal', dedupe_key = 'goal:1:1:1:e$convId', payable = 1");

        return $this->outboxWith(static fn (string $u): bool => true)
            ->queueReached(1, $convId, 100, 'Level 3', '4.00000', 'goal:1:1', 'tx-' . $convId);
    }

    /** @return array<int, array{status: string, attempts: int}> reached rows of one conversion, by pixel */
    private static function reachedByPixel(int $convId): array
    {
        $out = [];
        foreach (self::$db->query("SELECT pixel_id, status, attempts FROM 202_notification_pending WHERE conv_id = $convId AND kind = 'reached'")->fetch_all(MYSQLI_ASSOC) as $r) {
            $out[(int) $r['pixel_id']] = ['status' => (string) $r['status'], 'attempts' => (int) $r['attempts']];
        }
        ksort($out);

        return $out;
    }

    /** @return list<int> pixels that have a suppressed row of this kind on this conversion */
    private static function suppressed(int $convId, string $kind): array
    {
        $ids = array_map('intval', array_column(self::$db->query(
            "SELECT pixel_id FROM 202_notification_pending WHERE conv_id = $convId AND kind = '$kind' AND status = 'suppressed' ORDER BY pixel_id"
        )->fetch_all(MYSQLI_ASSOC), 'pixel_id'));

        return $ids;
    }

    public function testEachUrlOfAPixelIsItsOwnRowAndARetryResendsOnlyTheOneThatFailed(): void
    {
        $this->click(100);
        self::pixels([90 => 'https://a.example/pb?s=[[subid]]  https://b.example/pb?s=[[subid]]&v=[[payout]] ']);
        self::assertSame(2, $this->queue(self::OLD), 'one row per URL; the doubled space is not a destination');

        $calls = [];
        $bFails = true;
        $outbox = $this->outboxWith(function (string $url) use (&$calls, &$bFails): bool {
            $calls[] = $url;

            return !(str_starts_with($url, 'https://b.example/') && $bFails);
        });
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 1, 'withheld' => 0], $outbox->sendDue(10));
        $rows = self::$db->query("SELECT destination, url, status, attempts FROM 202_notification_pending WHERE conv_id = " . self::OLD . ' ORDER BY destination')->fetch_all(MYSQLI_ASSOC);
        self::assertSame([
            ['0', 'https://a.example/pb?s=100', 'sent', '1'],
            ['1', 'https://b.example/pb?s=100&v=4.00', 'pending', '1'],
        ], array_map(static fn (array $r): array => [(string) $r['destination'], $r['url'], $r['status'], (string) $r['attempts']], $rows));

        // Past the backoff, B recovers: only B is fetched again.
        $bFails = false;
        $this->clock += NotificationOutbox::backoff(1);
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0, 'withheld' => 0], $outbox->sendDue(10));
        self::assertSame(['https://a.example/pb?s=100', 'https://b.example/pb?s=100&v=4.00', 'https://b.example/pb?s=100&v=4.00'], $calls,
            'A accepted the conversion once and is never sent it again');
    }

    /**
     * A host that answers, even with a rejection, is not slow: its other rows
     * are still sent in the same run. Only a host that gave no answer (a
     * timeout, no connection) waits for the next run.
     */
    public function testAHostThatAnswersWithAnErrorStillGetsItsOtherRowsInTheSameRun(): void
    {
        $this->click(100);
        self::pixels([90 => 'https://a.example/1 https://a.example/2 https://b.example/3']);
        $this->queue(self::OLD);

        $calls = [];
        $outbox = $this->outboxWith(function (string $url) use (&$calls): bool|PostbackResult {
            $calls[] = $url;

            return $url === 'https://a.example/1' ? PostbackResult::failed('https://a.example answered 400', 400) : true;
        });
        self::assertSame(['sent' => 2, 'failed' => 0, 'retrying' => 1, 'withheld' => 0], $outbox->sendDue(10));
        self::assertSame(['https://a.example/1', 'https://a.example/2', 'https://b.example/3'], $calls);

        // The same host giving no answer at all: its next row waits.
        $this->clock += NotificationOutbox::backoff(1);
        self::fixture('DELETE FROM 202_delivery_receivers');
        self::fixture("UPDATE 202_notification_pending SET status = 'pending', attempts = 0, next_attempt_at = 0 WHERE conv_id = " . self::OLD);
        $calls = [];
        $outbox = $this->outboxWith(function (string $url) use (&$calls): bool|PostbackResult {
            $calls[] = $url;

            return $url === 'https://a.example/1' ? PostbackResult::failed('not delivered to https://a.example: timed out') : true;
        });
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 1, 'withheld' => 0], $outbox->sendDue(10));
        self::assertSame(['https://a.example/1', 'https://b.example/3'], $calls);
    }

    public function testAnEndpointThatNeverRecoversFailsAloneAfterItsAttempts(): void
    {
        $this->click(100);
        self::pixels([90 => 'https://a.example/1 https://b.example/2']);
        $this->queue(self::OLD);
        $calls = [];
        $outbox = $this->outboxWith(function (string $url) use (&$calls): bool {
            $calls[] = $url;

            return $url === 'https://a.example/1';
        });
        for ($i = 1; $i <= NotificationOutbox::MAX_ATTEMPTS; $i++) {
            $outbox->sendDue(10);
            $this->clock += NotificationOutbox::backoff($i);
        }
        self::assertSame(1, count(array_keys($calls, 'https://a.example/1', true)));
        self::assertSame(NotificationOutbox::MAX_ATTEMPTS, count(array_keys($calls, 'https://b.example/2', true)));
        self::assertSame(['sent', 'failed'], array_column(self::$db->query('SELECT status FROM 202_notification_pending ORDER BY destination')->fetch_all(MYSQLI_ASSOC), 'status'));
    }

    /**
     * A URL the sender refuses (an address it never calls) fails at once,
     * with the reason, and is never tried again; the pixel's other URL, and
     * the rest of the batch, are sent as ever (CLAUDE.md #24). The log line
     * names the pixel and the host, not the query, which can carry a key.
     */
    public function testARefusedUrlFailsAtOnceWithItsReasonAndAloneAndIsNeverTriedAgain(): void
    {
        $this->click(100);
        self::pixels([90 => 'http://127.0.0.1:9/pb?key=SECRET&s=[[subid]] https://b.example/pb?s=[[subid]]']);
        $this->queue(self::OLD);
        $calls = [];
        $sender = new PostbackSender(
            new WebhookGuard(static fn (string $host): array => $host === 'b.example' ? ['93.184.216.34'] : [], ''),
            static function (array $options) use (&$calls): array {
                $calls[] = $options[CURLOPT_URL];

                return ['status' => 200, 'error' => null, 'primary_ip' => '93.184.216.34', 'redirect_url' => null];
            }
        );
        $outbox = $this->outboxWith($sender->send(...));
        $log = (string) tempnam(sys_get_temp_dir(), 'p202-outbox-log');
        $previous = ini_set('error_log', $log);
        try {
            self::assertSame(['sent' => 1, 'failed' => 1, 'retrying' => 0, 'withheld' => 0], $outbox->sendDue(10));
        } finally {
            ini_set('error_log', (string) $previous);
        }
        self::assertSame(['https://b.example/pb?s=100'], $calls, 'the refused URL never reached curl');
        $rows = self::rows(self::OLD);
        self::assertSame(['failed', '1'], [$rows[0]['status'], (string) $rows[0]['attempts']], 'failed at once');
        self::assertSame(self::LOOPBACK, $rows[0]['last_error']);
        self::assertSame(['sent', null], [$rows[1]['status'], $rows[1]['last_error']]);

        $logged = (string) file_get_contents($log);
        unlink($log);
        self::assertStringContainsString('traffic source postback refused for pixel 90 (notification ', $logged);
        self::assertStringContainsString('http://127.0.0.1:9): ' . self::LOOPBACK, $logged);
        self::assertStringNotContainsString('SECRET', $logged);

        $this->clock += NotificationOutbox::backoff(NotificationOutbox::MAX_ATTEMPTS);
        $again = $outbox->sendDue(10);
        self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0, 'withheld' => 0], $again, 'a refusal is final');
        self::assertCount(1, $calls);
    }

    public function testAReceiverThatAsksForQuietIsLeftAloneAndOneThatIsGoneIsNotTriedAgain(): void
    {
        $this->click(100);
        self::pixels([90 => 'https://a.example/1 https://a.example/2 https://b.example/3']);
        $this->queue(self::OLD);
        $calls = [];
        $outbox = $this->outboxWith(function (string $url) use (&$calls): bool|PostbackResult {
            $calls[] = $url;

            return str_starts_with($url, 'https://a.example/') ? PostbackResult::failed('https://a.example answered 429', 429, null, 900)
                : PostbackResult::failed('https://b.example answered 410', 410);
        });
        self::assertSame(['sent' => 0, 'failed' => 1, 'retrying' => 1, 'withheld' => 0], $outbox->sendDue(10));
        self::assertSame(['https://a.example/1', 'https://b.example/3'], $calls, 'its other row waits for the next run');
        $rows = self::$db->query('SELECT status, attempts, next_attempt_at FROM 202_notification_pending WHERE conv_id = ' . self::OLD
            . ' ORDER BY destination')->fetch_all(MYSQLI_ASSOC);
        self::assertSame(['pending', '1', (string) ($this->clock + 900)], array_values($rows[0]));
        self::assertSame(['failed', '1'], [$rows[2]['status'], $rows[2]['attempts']]);
    }

    public function testAFailedPostbackIsSentAgainWithAllItsTriesWhileItsConversionStands(): void
    {
        $this->click(100);
        self::pixels([90 => 'https://a.example/pb?s=[[subid]]']);
        $this->queue(self::OLD);
        $id = (int) self::$db->query('SELECT notification_id FROM 202_notification_pending WHERE conv_id = ' . self::OLD)->fetch_row()[0];
        $works = false;
        $calls = 0;
        $outbox = $this->outboxWith(function (string $url) use (&$works, &$calls): bool {
            $calls++;

            return $works;
        });
        self::assertSame('its status changed; read the log again', $outbox->replay(1, $id), 'a waiting one is left as it is');
        $exhaust = function () use ($outbox): void {
            for ($i = 1; $i <= NotificationOutbox::MAX_ATTEMPTS; $i++) {
                $outbox->sendDue(10);
                $this->clock += NotificationOutbox::backoff($i);
            }
        };
        $exhaust();
        self::assertSame(['failed', NotificationOutbox::MAX_ATTEMPTS], [self::rows(self::OLD)[0]['status'], (int) self::rows(self::OLD)[0]['attempts']]);
        self::assertSame('its conversion is no longer on file', $outbox->replay(2, $id), 'another account\'s');

        self::assertNull($outbox->replay(1, $id));
        $exhaust();
        self::assertSame(2 * NotificationOutbox::MAX_ATTEMPTS, $calls, 'all its tries again');
        self::assertSame('failed', self::rows(self::OLD)[0]['status']);

        self::fixture('UPDATE 202_conversion_logs SET deleted = 1 WHERE conv_id = ' . self::OLD);
        self::assertSame('its conversion was deleted or replaced', $outbox->replay(1, $id));
        self::fixture('UPDATE 202_conversion_logs SET deleted = 0 WHERE conv_id = ' . self::OLD);
        self::assertNull($outbox->replay(1, $id));
        $works = true;
        self::assertSame(1, $outbox->sendDue(10)['sent']);
        self::assertCount(1, self::rows(self::OLD), 'the same row, so the same id');
    }

    /**
     * The outbox every caller builds (no sender handed in) sends through
     * PostbackSender: an internal address and the metadata address are
     * refused there, unconnected, and recorded.
     */
    public function testTheOutboxAsBuiltRefusesInternalAddresses(): void
    {
        $this->click(100);
        self::pixels([90 => 'http://127.0.0.1:9/pb?s=[[subid]] http://169.254.169.254/latest/meta-data/?s=[[subid]]']);
        $this->queue(self::OLD);
        $log = (string) tempnam(sys_get_temp_dir(), 'p202-outbox-log');
        $previous = ini_set('error_log', $log);
        try {
            $sent = (new NotificationOutbox(new Connection(self::$db), fn (): int => $this->clock))->sendDue(10);
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
        self::assertSame(['sent' => 0, 'failed' => 2, 'retrying' => 0, 'withheld' => 0], $sent);
        $metadata = 'not sent: 169.254.169.254, which is a link-local address, where cloud metadata services answer.'
            . ' Postbacks are only sent to public addresses.';
        self::assertSame(
            [['failed', self::LOOPBACK], ['failed', $metadata]],
            array_map(static fn (array $r): array => [$r['status'], $r['last_error']], self::rows(self::OLD))
        );
    }

    /** @return list<array<string, mixed>> a conversion's rows, by destination */
    private static function rows(int $convId): array
    {
        return self::$db->query(
            "SELECT destination, status, attempts, last_error FROM 202_notification_pending
             WHERE conv_id = $convId ORDER BY destination"
        )->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Plan §5.10's table, one pixel per cell. The replaced row's reached at
     * a destination is in one of the states below; the replacement's reached
     * there is present (the pixel still exists) or absent (removed between).
     * An "announced" destination may have heard the outcome.
     *
     *   pixel  replaced row's reached      replacement  announced
     *   101    pending, unattempted        present      no
     *   102    pending, unattempted        absent       no
     *   103    pending, attempted          present      yes
     *   104    pending, attempted          absent       yes
     *   105    sent                        present      yes
     *   106    sent                        absent       yes
     *   107    failed                      present      yes
     *   108    failed                      absent       yes
     *   109    cancelled, has correction   present      yes (its predecessor's went out)
     *   110    cancelled, has correction   absent       yes
     *   111    none (pixel added since)    present      no
     *
     * Not announced: the replaced row's reached is cancelled and the
     * replacement's goes out. Announced: the replaced row is left as it is,
     * the replacement's reached is cancelled there and only there, and a
     * correction is recorded suppressed.
     */
    public function testAReplacementIsCancelledOnlyWhereTheReplacedRowWasAnnounced(): void
    {
        $this->setUpReplacedRow();
        self::pixels(array_fill_keys([101, 103, 105, 107, 109, 111], 'https://ts.example/pb?s=[[subid]]&c=[[transactionid]]'));
        self::assertSame(6, $this->queue(self::NEW));

        $this->outboxWith(static fn (string $u): bool => true)->onReplaced(1, self::OLD, self::NEW);

        self::assertSame([
            101 => ['status' => 'cancelled', 'attempts' => 0],
            102 => ['status' => 'cancelled', 'attempts' => 0],
            103 => ['status' => 'pending', 'attempts' => 2],
            104 => ['status' => 'pending', 'attempts' => 2],
            105 => ['status' => 'sent', 'attempts' => 1],
            106 => ['status' => 'sent', 'attempts' => 1],
            107 => ['status' => 'failed', 'attempts' => 8],
            108 => ['status' => 'failed', 'attempts' => 8],
            109 => ['status' => 'cancelled', 'attempts' => 0],
            110 => ['status' => 'cancelled', 'attempts' => 0],
        ], self::reachedByPixel(self::OLD), 'the replaced row: only unattempted reached rows are cancelled; what went out stays as it is');
        self::assertSame([
            101 => ['status' => 'pending', 'attempts' => 0],
            103 => ['status' => 'cancelled', 'attempts' => 0],
            105 => ['status' => 'cancelled', 'attempts' => 0],
            107 => ['status' => 'cancelled', 'attempts' => 0],
            109 => ['status' => 'cancelled', 'attempts' => 0],
            111 => ['status' => 'pending', 'attempts' => 0],
        ], self::reachedByPixel(self::NEW), 'the replacement goes out exactly where the replaced row never did');
        self::assertSame([103, 104, 105, 106, 107, 108, 109, 110], self::suppressed(self::NEW, 'correction'));
        self::assertSame([], self::suppressed(self::OLD, 'retraction'));

        // Every destination hears the outcome once: the worker sends 101 and
        // 111 — and nothing that already went out.
        $sent = [];
        $this->outboxWith(function (string $u) use (&$sent): bool {
            $sent[] = $u;

            return true;
        })->sendDue(50, [self::NEW]);
        self::assertSame(['https://ts.example/pb?s=100&c=tx-2000', 'https://ts.example/pb?s=100&c=tx-2000'], $sent);
    }

    public function testARetiredOutcomeIsRetractedWhereItWasAnnouncedAndCancelledWhereItWasNot(): void
    {
        $this->setUpReplacedRow();
        $this->outboxWith(static fn (string $u): bool => true)->onReplaced(1, self::OLD, null);

        self::assertSame(['cancelled', 'cancelled'], [self::reachedByPixel(self::OLD)[101]['status'], self::reachedByPixel(self::OLD)[102]['status']]);
        self::assertSame([103, 104, 105, 106, 107, 108, 109, 110], self::suppressed(self::OLD, 'retraction'));
    }

    public function testAMultiUrlPixelIsDecidedPerUrl(): void
    {
        $this->click(100);
        self::pixels([90 => 'https://a.example/1 https://b.example/2']);
        $this->queue(self::OLD);
        // A went out; B has not been tried.
        self::$db->query("UPDATE 202_notification_pending SET status = 'sent', attempts = 1 WHERE conv_id = " . self::OLD . ' AND destination = 0');
        $this->queue(self::NEW);

        $this->outboxWith(static fn (string $u): bool => true)->onReplaced(1, self::OLD, self::NEW);
        $rows = self::$db->query('SELECT conv_id, destination, kind, status FROM 202_notification_pending ORDER BY conv_id, kind, destination')->fetch_all(MYSQLI_ASSOC);
        self::assertSame([
            [self::OLD, 0, 'reached', 'sent'],
            [self::OLD, 1, 'reached', 'cancelled'],
            [self::NEW, 0, 'correction', 'suppressed'],
            [self::NEW, 0, 'reached', 'cancelled'],
            [self::NEW, 1, 'reached', 'pending'],
        ], array_map(static fn (array $r): array => [(int) $r['conv_id'], (int) $r['destination'], $r['kind'], $r['status']], $rows));
    }

    public function testAChainOfReplacementsAnnouncesTheOutcomeOnce(): void
    {
        $this->click(100);
        self::pixels([90 => 'https://ts.example/pb?c=[[transactionid]]']);
        $this->queue(1001);
        self::$db->query("UPDATE 202_notification_pending SET status = 'sent', attempts = 1, sent_at = 1 WHERE conv_id = 1001");
        $outbox = $this->outboxWith(static fn (string $u): bool => true);
        $this->queue(1002);
        $outbox->onReplaced(1, 1001, 1002);
        $this->queue(1003);
        $outbox->onReplaced(1, 1002, 1003);
        $outbox->onReplaced(1, 1003, null);

        $rows = self::$db->query('SELECT conv_id, kind, status FROM 202_notification_pending ORDER BY notification_id')->fetch_all(MYSQLI_ASSOC);
        self::assertSame([
            '1001 reached sent',
            '1002 reached cancelled', '1002 correction suppressed',
            '1003 reached cancelled', '1003 correction suppressed',
            '1003 retraction suppressed',
        ], array_map(static fn (array $r): string => $r['conv_id'] . ' ' . $r['kind'] . ' ' . $r['status'], $rows),
            'the second replacement never re-announces what the first one\'s predecessor sent');
    }

    /**
     * Plan §5.7 (1), one destination per state of the revived row's latest
     * retraction there. A retraction that never went out is cancelled and
     * nothing replaces it; one that may have landed is stopped (if it was
     * still retrying) and answered by a correction from 0; a destination
     * whose reached the retirement cancelled unsent hears the reached now.
     * Nothing already sent is sent again.
     *
     *   pixel  reached     retraction                 after the revival
     *   121    sent        pending, unattempted       retraction cancelled
     *   122    sent        suppressed                 retraction cancelled
     *   123    sent        sent                       + correction, pending
     *   124    sent        pending, attempted         retraction cancelled + correction
     *   125    sent        failed                     + correction
     *   126    cancelled   none                       reached pending again
     *   127    sent        sent, then a correction    nothing (settled earlier)
     */
    public function testARevivedRowIsNeverAnnouncedTwiceAndItsRetractionIsSettledPerDestination(): void
    {
        $this->click(100);
        self::conversionRow(self::OLD, '4.00000');
        self::pixels(array_fill_keys(range(121, 127), 'https://ts.example/pb?s=[[subid]]'));
        self::assertSame(7, $this->queue(self::OLD));
        self::$db->query("UPDATE 202_notification_pending SET status = 'sent', attempts = 1, sent_at = 1 WHERE conv_id = " . self::OLD . ' AND pixel_id <> 126');
        $withUrl = $this->outboxWith(static fn (string $u): bool => true, self::FIX);
        $withUrl->onReplaced(1, self::OLD, null);
        self::assertSame(['cancelled'], [self::reachedByPixel(self::OLD)[126]['status']], 'unsent, so cancelled rather than retracted');
        foreach ([
            122 => "status = 'suppressed', url = ''",
            123 => "status = 'sent', attempts = 1",
            124 => "attempts = 2",
            125 => "status = 'failed', attempts = 8",
            127 => "status = 'sent', attempts = 1",
        ] as $pixel => $set) {
            self::$db->query('UPDATE 202_notification_pending SET ' . $set . ' WHERE conv_id = ' . self::OLD . " AND pixel_id = $pixel AND kind = 'retraction'");
        }
        self::fixture('INSERT INTO 202_notification_pending SET user_id = 1, conv_id = ' . self::OLD . ", pixel_id = 127, kind = 'correction',
            status = 'sent', url = 'x', attempts = 1, next_attempt_at = 1, created_at = 1");

        $withUrl->onRevived(1, self::OLD);

        self::assertSame([
            121 => ['reached:sent', 'retraction:cancelled'],
            122 => ['reached:sent', 'retraction:cancelled'],
            123 => ['reached:sent', 'retraction:sent', 'correction:pending'],
            124 => ['reached:sent', 'retraction:cancelled', 'correction:pending'],
            125 => ['reached:sent', 'retraction:failed', 'correction:pending'],
            126 => ['reached:pending'],
            127 => ['reached:sent', 'retraction:sent', 'correction:sent'],
        ], self::byPixel(self::OLD));

        $sent = [];
        $this->outboxWith(function (string $u) use (&$sent): bool {
            $sent[] = $u;

            return true;
        })->sendDue(50);
        rsort($sent);
        self::assertSame([
            'https://ts.example/pb?s=100',
            'https://ts.example/fix?v=4.00&was=0.00&k=correction',
            'https://ts.example/fix?v=4.00&was=0.00&k=correction',
            'https://ts.example/fix?v=4.00&was=0.00&k=correction',
        ], $sent, 'the reached that never went out, and a correction from 0 wherever the retraction may have landed');
    }

    /** A conversion whose visitor refused consent is told to no traffic source: its postbacks are stored withheld and never sent. */
    public function testARefusedConversionsPostbacksAreHeldBackAndNeverSent(): void
    {
        $this->click(100);
        self::pixels([90 => 'https://ts.example/pb?s=[[subid]]']);
        self::fixture("INSERT INTO 202_conversion_logs SET conv_id = " . self::OLD . ", click_id = 100, campaign_id = 30, user_id = 1,
            click_payout = 4, click_time = 1, conv_time = 1, source = 'goal', dedupe_key = 'goal:1:1:1:refused', payable = 1, consent_withheld = 1");
        self::assertSame(1, $this->queue(self::OLD), 'recorded, so the operator can see it');
        self::assertSame([90 => ['status' => 'withheld', 'attempts' => 0]], self::reachedByPixel(self::OLD));
        self::assertSame(
            AdPlatformConsent::REFUSED . ' on the conversion\'s request',
            (string) self::$db->query('SELECT last_error FROM 202_notification_pending WHERE conv_id = ' . self::OLD)->fetch_assoc()['last_error']
        );

        // The writer's request refused: held back whatever the row says.
        $outbox = $this->outboxWith(static fn (string $u): bool => true);
        self::fixture("INSERT INTO 202_conversion_logs SET conv_id = " . self::NEW . ", click_id = 100, campaign_id = 30, user_id = 1,
            click_payout = 4, click_time = 1, conv_time = 1, source = 'goal', dedupe_key = 'goal:1:1:1:asked', payable = 1");
        self::assertSame(1, $outbox->queueReached(1, self::NEW, 100, 'Level 3', '4.00000', 'goal:1:2', 'tx-new', null, true));
        self::assertSame([90 => ['status' => 'withheld', 'attempts' => 0]], self::reachedByPixel(self::NEW));

        $calls = [];
        self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0, 'withheld' => 0], $this->outboxWith(function (string $u) use (&$calls): bool {
            $calls[] = $u;

            return true;
        })->sendDue(10));
        self::assertSame([], $calls);
        self::assertSame(['total' => 1, 'live' => 0, 'pending' => 0, 'withheld' => 1], $outbox->reachedState(self::OLD));
    }

    /**
     * A refusal on a later visit of the click holds back whatever has not
     * gone out yet; a retraction of what went out before it still goes.
     */
    public function testALaterRefusalHoldsBackWhatHadNotGoneOutAndARetractionStillGoes(): void
    {
        $this->click(100);
        self::pixels([140 => 'https://ts.example/pb?s=[[subid]]', 141 => 'https://ts2.example/pb?s=[[subid]]']);
        self::assertSame(2, $this->queue(self::OLD));
        self::$db->query("UPDATE 202_notification_pending SET status = 'sent', attempts = 1, sent_at = 1 WHERE conv_id = " . self::OLD . ' AND pixel_id = 140');
        self::fixture('INSERT INTO ' . \Prosper202\Database\Schema\TableRegistry::CLICK_CONSENT_REFUSALS . ' SET click_id = 100, refused_at = 1');

        $calls = [];
        $outbox = $this->outboxWith(function (string $u) use (&$calls): bool {
            $calls[] = $u;

            return true;
        }, self::FIX);
        self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0, 'withheld' => 1], $outbox->sendDue(10));
        self::assertSame([], $calls);
        self::assertSame([140 => ['status' => 'sent', 'attempts' => 1], 141 => ['status' => 'withheld', 'attempts' => 0]], self::reachedByPixel(self::OLD));
        self::assertStringStartsWith(
            AdPlatformConsent::REFUSED . ' on a visit',
            (string) self::$db->query('SELECT last_error FROM 202_notification_pending WHERE pixel_id = 141')->fetch_assoc()['last_error']
        );
        self::assertSame(['total' => 2, 'live' => 1, 'pending' => 0, 'withheld' => 1], $outbox->reachedState(self::OLD));

        // Deleted: the network told before the refusal is told to take it back; the one never told hears nothing.
        $outbox->onReplaced(1, self::OLD, null);
        self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0, 'withheld' => 0], $outbox->sendDue(10));
        self::assertSame(['https://ts.example/fix?v=0.00&was=4.00&k=retraction'], $calls);
        self::assertSame([], self::suppressed(self::OLD, 'retraction'));
    }

    /**
     * Before the 1.9.80 upgrade no refusal is stored to read (the ledger's
     * column, the click refusals' table): the postbacks are queued and sent
     * as before it, and the answer is not "unread".
     */
    public function testBeforeTheUpgradeAddsTheRefusalsTheyAreQueuedAndSent(): void
    {
        $this->click(100);
        self::pixels([90 => 'https://ts.example/pb?s=[[subid]]']);
        $calls = [];
        $outbox = $this->outboxWith(function (string $u) use (&$calls): bool {
            $calls[] = $u;

            return true;
        });
        $refusals = \Prosper202\Database\Schema\TableRegistry::CLICK_CONSENT_REFUSALS;
        foreach ([
            'the ledger without its column' => [
                // The real table, not a TEMPORARY shadow: MySQL 8.0 cannot open a temporary table twice in one
                // statement (1137), and the refusal's read names the ledger twice.
                'ALTER TABLE 202_conversion_logs RENAME COLUMN consent_withheld TO consent_withheld_away',
                'ALTER TABLE 202_conversion_logs RENAME COLUMN consent_withheld_away TO consent_withheld',
                self::OLD,
            ],
            'no click refusals table' => ["RENAME TABLE `$refusals` TO `{$refusals}_away`", "RENAME TABLE `{$refusals}_away` TO `$refusals`", self::NEW],
        ] as $case => [$before, $after, $convId]) {
            self::fixture("INSERT INTO 202_conversion_logs SET conv_id = $convId, click_id = 100, campaign_id = 30, user_id = 1,
                click_payout = 4, click_time = 1, conv_time = 1, source = 'goal', dedupe_key = 'goal:1:1:1:e$convId', payable = 1");
            self::fixture($before);
            try {
                $calls = [];
                self::assertSame(1, $outbox->queueReached(1, $convId, 100, 'Level 3', '4.00000', 'goal:1:' . $convId, 'tx-' . $convId), $case);
                self::assertSame([90 => ['status' => 'pending', 'attempts' => 0]], self::reachedByPixel($convId), $case);
                self::assertSame(['sent' => 1, 'failed' => 0, 'retrying' => 0, 'withheld' => 0], $outbox->sendDue(10), $case);
                self::assertSame(['https://ts.example/pb?s=100'], $calls, $case);
            } finally {
                self::fixture($after);
            }
        }
    }

    public function testWithoutACorrectionUrlARevivalAfterADeliveredRetractionRecordsTheCorrectionSuppressed(): void
    {
        $this->click(100);
        self::pixels([90 => 'https://ts.example/pb?s=[[subid]]']);
        $this->queue(self::OLD);
        self::$db->query("UPDATE 202_notification_pending SET status = 'sent', attempts = 1 WHERE conv_id = " . self::OLD);
        $outbox = $this->outboxWith(static fn (string $u): bool => true);
        $outbox->onReplaced(1, self::OLD, null);
        // Delivered by whatever carried it (a URL since removed): the
        // network holds 0 now.
        self::$db->query("UPDATE 202_notification_pending SET status = 'sent', attempts = 1 WHERE conv_id = " . self::OLD . " AND kind = 'retraction'");
        $outbox->onRevived(1, self::OLD);
        self::assertSame([90 => ['reached:sent', 'retraction:sent', 'correction:suppressed']], self::byPixel(self::OLD));
        self::assertStringStartsWith('no correction URL', (string) self::$db->query("SELECT last_error FROM 202_notification_pending WHERE kind = 'correction'")->fetch_assoc()['last_error']);
        self::assertSame(['sent' => 0, 'failed' => 0, 'retrying' => 0, 'withheld' => 0], $outbox->sendDue(10));
    }

    /**
     * Plan §5.7 (2): a new row for an (subject, goal, n) an earlier row was
     * announced for — here retired long ago, not the row it replaces — is a
     * correction wherever that one was heard, and a fresh reached only where
     * it was not. A correction onReplaced() already recorded on the new row
     * is not recorded twice.
     */
    public function testANewRowIsACorrectionWhereAnEarlierRowForItsNWasAnnounced(): void
    {
        $this->click(100);
        self::conversionRow(self::OLD, '4.00000');
        self::conversionRow(self::NEW, '6.00000');
        self::pixels([131 => 'https://ts.example/pb?s=[[subid]]', 132 => 'https://ts.example/pb?s=[[subid]]', 133 => 'https://ts.example/pb?s=[[subid]]']);
        $this->queue(self::OLD);
        // 131 heard OLD, 132 never did (cancelled unsent), 133 heard OLD and
        // then its delivered retraction.
        self::$db->query("UPDATE 202_notification_pending SET status = 'sent', attempts = 1, sent_at = created_at WHERE conv_id = " . self::OLD . ' AND pixel_id IN (131, 133)');
        self::$db->query("UPDATE 202_notification_pending SET status = 'cancelled' WHERE conv_id = " . self::OLD . ' AND pixel_id = 132');
        $withUrl = $this->outboxWith(static fn (string $u): bool => true, self::FIX);
        $withUrl->onReplaced(1, self::OLD, null);
        $this->clock++;
        self::$db->query("UPDATE 202_notification_pending SET status = 'sent', attempts = 1, sent_at = $this->clock
            WHERE kind = 'retraction' AND pixel_id = 133");
        self::$db->query("UPDATE 202_notification_pending SET status = 'suppressed', url = '' WHERE kind = 'retraction' AND pixel_id = 131");

        $this->queue(self::NEW);
        self::assertTrue($withUrl->onAnnouncedBefore(1, self::NEW, [self::OLD]));
        self::assertFalse($withUrl->onAnnouncedBefore(1, self::NEW, []), 'no earlier row, nothing withheld');
        self::assertTrue($withUrl->onAnnouncedBefore(1, self::NEW, [self::OLD]), 'asked again: withheld, and nothing recorded twice');

        self::assertSame([
            131 => ['reached:cancelled', 'correction:pending'],
            132 => ['reached:pending'],
            133 => ['reached:cancelled', 'correction:pending'],
        ], self::byPixel(self::NEW));
        self::assertSame([
            'https://ts.example/fix?v=6.00&was=4.00&k=correction',
            'https://ts.example/fix?v=6.00&was=0.00&k=correction',
        ], array_column(self::$db->query("SELECT url FROM 202_notification_pending WHERE conv_id = " . self::NEW . " AND kind = 'correction' ORDER BY pixel_id")->fetch_all(MYSQLI_ASSOC), 'url'),
            '131 still holds 4.00 (its retraction never went out); 133 was told 0');

        // The next two deliveries are NEW's own reached to 132 and its
        // correction to 131. Its correction to 133 still has no attempts.
        self::assertSame(2, $withUrl->sendDue(2, [self::NEW])['sent']);
        $conn = new Connection(self::$db);
        (new CorrectionUrls($conn))->saveForAccount(1, 70, [131 => self::FIX, 132 => self::FIX, 133 => self::FIX], $this->clock);
        $deletion = new ClickDeletion($conn, new MysqlConversionRepository($conn), new ClickRetention($conn));
        $preview = $deletion->preview(1, [100]);
        self::assertSame(1, $preview['totals']['postbacks_unsent_cancelled']);
        self::assertSame(2, $preview['totals']['postbacks_may_have_been_sent']);
        self::assertSame(1, $deletion->delete(1, [100])['clicks_deleted']);
        self::assertSame([
            131 => ['reached:cancelled', 'correction:sent', 'retraction:pending'],
            132 => ['reached:sent', 'retraction:pending'],
            133 => ['reached:cancelled', 'correction:cancelled'],
        ], self::byPixel(self::NEW));
        self::assertSame(['reached:sent', 'retraction:sent'], self::byPixel(self::OLD)[133]);
    }

    /** @return array<int, list<string>> "kind:status" of one conversion's rows, by pixel, in id order */
    private static function byPixel(int $convId): array
    {
        $out = [];
        foreach (self::$db->query("SELECT pixel_id, kind, status FROM 202_notification_pending WHERE conv_id = $convId ORDER BY notification_id")->fetch_all(MYSQLI_ASSOC) as $r) {
            $out[(int) $r['pixel_id']][] = $r['kind'] . ':' . $r['status'];
        }
        ksort($out);

        return $out;
    }

    /** A ledger row for an amendment to read its value from. */
    private static function conversionRow(int $convId, string $payout): void
    {
        self::fixture("INSERT INTO 202_conversion_logs SET conv_id = $convId, click_id = 100, campaign_id = 30, user_id = 1, click_payout = $payout,
            click_time = 1, conv_time = 1, source = 'goal', dedupe_key = 'goal:1:1:1:e$convId', payable = 1");
    }

    /**
     * The replaced row (conversion OLD) in every state of the table above,
     * one pixel each, with the cancelled-after-a-predecessor cells carrying
     * the correction their own replacement recorded.
     */
    private function setUpReplacedRow(): void
    {
        $this->click(100);
        self::pixels(array_fill_keys(range(101, 110), 'https://ts.example/pb?s=[[subid]]&c=[[transactionid]]'));
        self::assertSame(10, $this->queue(self::OLD));
        foreach ([
            '103, 104' => "status = 'pending', attempts = 2",
            '105, 106' => "status = 'sent', attempts = 1, sent_at = 1",
            '107, 108' => "status = 'failed', attempts = 8",
            '109, 110' => "status = 'cancelled'",
        ] as $pixels => $set) {
            self::$db->query('UPDATE 202_notification_pending SET ' . $set . ' WHERE conv_id = ' . self::OLD . " AND pixel_id IN ($pixels)");
        }
        foreach ([109, 110] as $pixel) {
            self::fixture("INSERT INTO 202_notification_pending SET user_id = 1, conv_id = " . self::OLD . ", pixel_id = $pixel, kind = 'correction',
                status = 'suppressed', url = '', attempts = 0, next_attempt_at = 1, created_at = 1");
        }
    }
}
