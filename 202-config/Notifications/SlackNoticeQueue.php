<?php

declare(strict_types=1);

namespace Prosper202\Notifications;

use Prosper202\Database\Connection;
use Prosper202\Delivery\Outbox;
use Prosper202\Delivery\ReceiverTurns;
use Prosper202\Delivery\RetryPolicy;

/**
 * Slack notices, sent through the delivery queue (Delivery\Outbox) by its
 * rules: RetryPolicy's tries, ReceiverTurns' order, a lease per send. A page
 * queues a notice and answers; the minute's cron job sends it, and on PHP-FPM
 * or LiteSpeed the same request does once the client has its answer
 * (afterAnswer()), so no person or network waits on Slack.
 *
 * The webhook is the account's own (SlackWebhook::ofAccount()), read when the
 * notice is sent. One that Slack refuses (a removed or revoked webhook, an
 * address not called), that has no webhook to go to, that used up its tries or
 * is a week old fails, is logged with why, and stays in the delivery log to be
 * sent again. A webhook is never marked dead: it is one setting of the
 * account's, and saving another is the revival.
 *
 * A notice's text can name campaigns, people and addresses. It is dropped
 * when Slack takes it, never shown in the log, and gone with its row
 * KEEP_SECONDS after the notice settled.
 */
final class SlackNoticeQueue
{
    /** Seconds one send may take, the lookup included: nobody waits on it here. */
    public const SEND_TIMEOUT = 10;

    /** How long the log keeps a notice after it was sent or given up on. */
    public const KEEP_SECONDS = 30 * 86400;

    public const NO_WEBHOOK = 'the account has no Slack webhook now';
    public const EXPIRED = 'expired: still unsent 7 days after it was queued, so it was not sent';

    /** The width of `event_name`, in characters. */
    private const NOTICE_CHARS = 100;

    /** Rows expired, and pruned, in a run. */
    private const TIDY_ROWS = 200;

    /** @var array<int, true> ids this request queued, for afterAnswer() */
    private static array $queuedHere = [];

    private static bool $hooked = false;

    /** @var \Closure(): (int|float) */
    private readonly \Closure $clock;
    private readonly Outbox $outbox;
    private readonly OldSlackNotices $old;
    private SlackWebhook $webhook;

    /** @param (callable(): (int|float))|null $clock */
    public function __construct(private Connection $conn, ?callable $clock = null, ?SlackWebhook $webhook = null)
    {
        $this->clock = $clock === null ? static fn (): float => microtime(true) : $clock(...);
        $this->outbox = new Outbox($conn);
        $this->old = new OldSlackNotices($conn);
        $this->webhook = $webhook ?? new SlackWebhook();
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }

    /** A notice's idempotency key. */
    public static function messageId(): string
    {
        return 'msg_slack_' . bin2hex(random_bytes(16));
    }

    /**
     * Queue a notice for the account's webhook, due now: its delivery's
     * number, or 0 when it waits in the old queue for the upgrade. Inside the
     * caller's transaction it is queued, and rolled back, with it.
     *
     * @param string $notice the notice's name (Slack::push()'s placeholder), for the log
     * @param string $body what is posted (Slack::payload())
     * @throws \InvalidArgumentException for an account id below 1
     * @throws \Prosper202\Database\Exceptions\QueryException when it cannot be written
     */
    public function queue(int $accountId, string $notice, string $body): int
    {
        if ($accountId < 1) {
            throw new \InvalidArgumentException(
                'a Slack notice is queued for an account, and ' . $accountId . ' names none'
            );
        }
        try {
            return $this->outbox->addOne(Outbox::SLACK, [
                'endpoint_id' => $accountId, 'user_id' => $accountId, 'event_name' => mb_substr($notice, 0, self::NOTICE_CHARS, 'UTF-8'),
                'message_id' => self::messageId(), 'payload' => $body,
            ], $this->now());
        } catch (\Throwable $e) {
            if (!Outbox::isMissing($e)) {
                throw $e;
            }
            $this->old->add($accountId, $notice, $body, $this->now());

            return 0;
        }
    }

    /**
     * Send the notices that are due, at most $limit of them and for about
     * $seconds; with $ids, only those. A host that gave no answer is not
     * asked again in the same run.
     *
     * @param list<int>|null $ids
     * @return array{sent: int, failed: int, retrying: int} failed counts the notices given up on
     * @throws \Prosper202\Database\Exceptions\QueryException when the queue cannot be read or written
     */
    public function sendDue(int $limit, ?array $ids = null, int $seconds = 20): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'retrying' => 0];
        if ($ids === [] || !$this->outbox->isReady()) {
            return $out;
        }
        $now = $this->now();
        $limit = max(1, $limit);
        $seconds = max(1, $seconds);
        $stopAt = ($this->clock)() + $seconds;
        if ($ids === null) {
            do {
                $took = $this->old->takeDue($now);
            } while ($took === OldSlackNotices::ROWS && ($this->clock)() < $stopAt - $seconds / 2);
        }
        $turns = new ReceiverTurns($this->conn, Outbox::SLACK, $this->clock, $stopAt, $limit, $seconds / $limit, 0);
        /** @var array<string, true> $unanswered */
        $unanswered = [];
        /** @var array<int, string|null> $webhooks */
        $webhooks = [];
        $page = fn (int $accountId, array $after, int $rows): array => $this->due($accountId, $now, $after, $rows, $ids);

        foreach ($turns->rows($this->waiting($now, $ids), $page) as $row) {
            $id = (int) $row['delivery_id'];
            $accountId = (int) $row['user_id'];
            if (!array_key_exists($accountId, $webhooks)) {
                $webhooks[$accountId] = SlackWebhook::ofAccount($this->conn, $accountId);
            }
            $url = $webhooks[$accountId];
            $origin = $url === null ? '' : PostbackSender::origin($url);
            if (isset($unanswered[$origin])) {
                $turns->rest(true);
                continue;
            }
            $lease = $this->outbox->claim($accountId, $id, $this->now());
            if ($lease === null) {
                continue;
            }
            if ($url === null) {
                $this->outbox->stopped($accountId, $id, $lease, self::NO_WEBHOOK, $this->now());
                $this->log((string) $row['event_name'], $accountId, self::NO_WEBHOOK);
                $out['failed']++;
                continue;
            }
            $result = $this->webhook->deliver($url, (string) $row['payload'], self::SEND_TIMEOUT);
            $turns->tried($result->isDelivered());
            if ($result->isDelivered()) {
                $this->outbox->delivered($accountId, $id, $result->status, '', $this->now());
                $out['sent']++;
                continue;
            }
            if (!$result->isRefused() && $result->status === null) {
                $unanswered[$origin] = true;
                $turns->rest();
            } elseif (($result->retryAfter ?? 0) > 0) {
                // Slack limits one webhook, not the host.
                $turns->rest();
            }
            $attempt = (int) $row['attempts'] + 1;
            $status = $this->outbox->tried($accountId, $id, $lease, $attempt, $result->status, $result->reason,
                $result->retryAfter, $this->now(), $result->isRefused());
            if ($status === Outbox::FAILED) {
                $this->log((string) $row['event_name'], $accountId, $result->reason
                    . ($attempt >= RetryPolicy::MAX_ATTEMPTS ? ' (after ' . $attempt . ' tries)' : ''));
            }
            $out[$status === Outbox::PENDING ? 'retrying' : 'failed'] += $status === null ? 0 : 1;
        }

        if ($ids === null) {
            $expired = $this->outbox->expire(Outbox::SLACK, $now - RetryPolicy::MAX_AGE_SECONDS, self::EXPIRED, self::TIDY_ROWS, $this->now());
            if ($expired > 0) {
                error_log('Slack: ' . $expired . ' notice(s) not sent: ' . self::EXPIRED);
                $out['failed'] += $expired;
            }
            $this->outbox->prune(Outbox::SLACK, $now - self::KEEP_SECONDS, self::TIDY_ROWS);
        }

        return $out;
    }

    /**
     * The accounts with a notice due, and since when: one index lookup per
     * account, or the named notices'.
     *
     * @param non-empty-list<int>|null $ids
     * @return array<int, int>
     */
    private function waiting(int $now, ?array $ids): array
    {
        if ($ids !== null) {
            $stmt = $this->conn->prepareWrite("SELECT endpoint_id, MIN(next_attempt_at) AS due FROM 202_outbox
                WHERE channel = 'slack' AND status = 'pending' AND delivery_id IN (" . self::marks($ids) . ') GROUP BY endpoint_id');
            $this->conn->bind($stmt, str_repeat('i', count($ids)), $ids);
        } else {
            // The order names the whole index, or MySQL reads every notice that waits.
            $stmt = $this->conn->prepareWrite("SELECT u.user_id AS endpoint_id, (SELECT d.next_attempt_at FROM 202_outbox d FORCE INDEX (endpoint_due)
                    WHERE d.channel = 'slack' AND d.endpoint_id = u.user_id AND d.user_id = u.user_id AND d.status = 'pending'
                      AND d.next_attempt_at >= ? ORDER BY d.channel, d.endpoint_id, d.status, d.next_attempt_at LIMIT 1) AS due
                FROM 202_users u");
            $this->conn->bind($stmt, 'i', [$now - RetryPolicy::MAX_AGE_SECONDS]);
        }

        return ReceiverTurns::due(array_column($this->conn->fetchAll($stmt), 'due', 'endpoint_id'), $now);
    }

    /**
     * One account's notices due at $now that no worker holds, oldest due
     * first, after the last one read. One too old to be sent is left to
     * Outbox::expire(). A plain read: Outbox::claim() decides who sends it.
     *
     * @param array{int, int} $after
     * @param non-empty-list<int>|null $ids
     * @return list<array<string, mixed>>
     */
    private function due(int $accountId, int $now, array $after, int $rows, ?array $ids): array
    {
        $oldest = $now - RetryPolicy::MAX_AGE_SECONDS;
        $stmt = $this->conn->prepareWrite(
            "SELECT delivery_id, delivery_id AS turn_id, user_id, event_name, payload, attempts, next_attempt_at
             FROM 202_outbox FORCE INDEX (endpoint_due)
             WHERE channel = 'slack' AND endpoint_id = ? AND user_id = ? AND status = 'pending'
               AND next_attempt_at >= ? AND next_attempt_at <= ? AND (next_attempt_at > ? OR delivery_id > ?)
               AND lease_until <= ? AND (created_at >= ? OR replayed_at >= ?)"
            . ($ids === null ? '' : ' AND delivery_id IN (' . self::marks($ids) . ')') . '
             ORDER BY next_attempt_at, delivery_id LIMIT ?'
        );
        $this->conn->bind($stmt, 'iiiiiiiii' . str_repeat('i', count($ids ?? [])) . 'i', [$accountId, $accountId, max($after[0], $oldest),
            $now, $after[0], $after[1], $now, $oldest, $oldest, ...($ids ?? []), $rows]);

        return $this->conn->fetchAll($stmt);
    }

    /** @param non-empty-list<int> $ids */
    private static function marks(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    /**
     * Send this notice from the request that queued it, once the client has
     * its answer: at the end of the request, after every other shutdown
     * function, and only where the answer can be finished first (PHP-FPM,
     * LiteSpeed). Elsewhere, mod_php or the CLI, the cron job sends it.
     */
    public static function afterAnswer(Connection $conn, int $noticeId): void
    {
        if ($noticeId < 1 || !self::canFinishTheAnswer()) {
            return;
        }
        self::$queuedHere[$noticeId] = true;
        if (self::$hooked) {
            return;
        }
        self::$hooked = true;
        // Registered from a shutdown function, so it runs after every one the
        // request registers, the ones that may still write the session included.
        register_shutdown_function(static function () use ($conn): void {
            register_shutdown_function(static function () use ($conn): void {
                self::sendQueuedHere($conn);
            });
        });
    }

    /** Whether this SAPI can end the answer before the script does. */
    private static function canFinishTheAnswer(): bool
    {
        return (PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request'))
            || function_exists('litespeed_finish_request');
    }

    private static function sendQueuedHere(Connection $conn): void
    {
        $ids = array_keys(self::$queuedHere);
        self::$queuedHere = [];
        if ($ids === []) {
            return;
        }
        // The session is saved now, so the visitor's next request is not held
        // on its lock while Slack is asked.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request')) {
            // False under FPM is a request already finished (cb202.php
            // finishes it first): the client has its answer either way.
            fastcgi_finish_request();
        } elseif (!function_exists('litespeed_finish_request') || litespeed_finish_request() !== true) {
            return;
        }
        ignore_user_abort(true);
        try {
            (new self($conn))->sendDue(count($ids), $ids, self::SEND_TIMEOUT);
        } catch (\Throwable $e) {
            error_log('Slack: ' . count($ids) . ' notice(s) were left to the cron job: ' . $e->getMessage());
        }
    }

    private function log(string $notice, int $accountId, string $why): void
    {
        error_log('Slack: the "' . $notice . '" notice for account ' . $accountId . ' was not sent: ' . $why);
    }
}
