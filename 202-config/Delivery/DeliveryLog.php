<?php

declare(strict_types=1);

namespace Prosper202\Delivery;

use Prosper202\Attribution\ExportFiles;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\Ga4Destination;
use Prosper202\Ltv\DeliveryReason;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Notifications\NotificationAttemptEvidence;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Notifications\PostbackSender;
use Prosper202\Notifications\TelegramBot;

/**
 * What the account sent to other systems, newest first, across the three
 * queues that hold it: LTV webhooks, Slack and Telegram notices and attribution
 * exports' files (202_outbox), traffic source postbacks (202_notification_pending) and
 * destinations (202_destination_deliveries). One shape and one set of status
 * names; never a payload (a notice shows by its name, not its text), a
 * secret, or more of a URL than its host.
 */
final class DeliveryLog
{
    public const WEBHOOK = Outbox::WEBHOOK;
    public const POSTBACK = 'postback';
    public const DESTINATION = 'destination';
    public const SLACK = Outbox::SLACK;
    public const TELEGRAM = Outbox::TELEGRAM;
    public const EXPORT = Outbox::EXPORT;
    public const CHANNELS = [
        self::WEBHOOK,
        self::POSTBACK,
        self::DESTINATION,
        self::SLACK,
        self::TELEGRAM,
        self::EXPORT,
    ];
    /** The channels of notices, whose log forgets them (NoticeQueue::KEEP_SECONDS). */
    public const NOTICES = [self::SLACK, self::TELEGRAM];
    public const STATUSES = ['pending', 'delivered', 'failed', 'withheld', 'cancelled'];
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 500;

    /** Each status as a queue stores it. */
    private const STORED = [
        self::WEBHOOK => ['pending' => ['pending'], 'delivered' => ['delivered'], 'failed' => ['failed']],
        self::POSTBACK => ['pending' => ['pending'], 'delivered' => ['sent'], 'failed' => ['failed'],
            'withheld' => ['withheld', 'suppressed'], 'cancelled' => ['cancelled']],
        self::DESTINATION => ['pending' => ['pending'], 'delivered' => ['sent'], 'failed' => ['failed'],
            'withheld' => ['withheld'], 'cancelled' => ['cancelled']],
        self::SLACK => ['pending' => ['pending'], 'delivered' => ['delivered'], 'failed' => ['failed']],
        self::TELEGRAM => ['pending' => ['pending'], 'delivered' => ['delivered'], 'failed' => ['failed']],
        self::EXPORT => ['pending' => ['pending'], 'delivered' => ['delivered'], 'failed' => ['failed']],
    ];

    /** The channels read by one endpoint, each with its column and the index that has it. */
    public const ENDPOINT = [
        self::WEBHOOK => ['endpoint_id', 'endpoint_log'],
        self::DESTINATION => ['destination_id', 'user_destination'],
        self::EXPORT => ['endpoint_id', 'endpoint_log'],
    ];

    private const NO_SLACK = 'the account has no Slack webhook now, so save one on Account › API integrations first';
    private const NO_TELEGRAM = 'the account has no Telegram bot now, so save one on Account › API integrations first';
    private const NO_FILE = 'its file is gone from this server, so make the export again';

    /** The newest rows recent() looks through for tries. */
    private const RECENT_READ = 5000;

    private Connection $conn;

    public function __construct(\mysqli $db)
    {
        $this->conn = new Connection($db);
    }

    /**
     * One page across $channels, each read by id and the pages merged by when
     * each delivery was queued. $before is the previous page's next_before.
     *
     * @param list<string> $channels
     * @param array<string, int> $before the id each channel is read below (cursor())
     * @param int|null $endpointId one webhook, destination or export, of the one channel asked for
     * @return array{rows: list<array<string, mixed>>, next: array<string, int>|null}
     */
    public function page(int $userId, array $channels, ?string $status, int $limit, array $before = [], ?int $endpointId = null): array
    {
        $found = [];
        foreach ($channels as $channel) {
            if ($status === null || isset(self::STORED[$channel][$status])) {
                $found[$channel] = $this->read($userId, $channel, $status, $limit + 1, $before[$channel] ?? null, null, $endpointId);
            }
        }
        $rows = [];
        $next = $before;
        while (count($rows) < $limit) {
            $newest = null;
            foreach ($found as $channel => $list) {
                if ($list !== [] && ($newest === null || $list[0]['created_at'] > $found[$newest][0]['created_at'])) {
                    $newest = $channel;
                }
            }
            if ($newest === null) {
                break;
            }
            $row = array_shift($found[$newest]);
            $next[$newest] = $row['delivery_id'];
            $rows[] = $row;
        }
        $more = false;
        foreach ($found as $channel => $list) {
            if ($list !== []) {
                $more = true;
                // A channel this page showed nothing of starts where it stood, not at what is queued since.
                $next[$channel] ??= $list[0]['delivery_id'] + 1;
            }
        }

        return ['rows' => $rows, 'next' => $more ? $next : null];
    }

    /**
     * How the newest $limit tries went, newest first: a delivery that went
     * through, or one that failed or waits to be tried again; and when one
     * of them last went through. A test, and one withheld, cancelled or not
     * tried yet, is no try, and is read past: the newest RECENT_READ rows are
     * looked through.
     *
     * @param int|null $endpointId one webhook, destination or export; null for the whole channel
     * @return array{tries: list<array{delivery_id: int, ok: bool, at: int}>, last_delivered_at: int|null, queued: bool} queued: whether one waits, asked only when there is no try
     */
    public function recent(int $userId, string $channel, ?int $endpointId, int $limit): array
    {
        [$table, $id, $event, $settled, $index] = match ($channel) {
            self::WEBHOOK, self::SLACK, self::TELEGRAM, self::EXPORT => [
                '202_outbox',
                'delivery_id',
                'event_name',
                'updated_at',
                'user_log',
            ],
            self::POSTBACK => ['202_notification_pending', 'notification_id', 'kind', 'sent_at', 'user_id'],
            self::DESTINATION => ['202_destination_deliveries', 'delivery_id', 'kind', 'sent_at', 'user_log'],
            default => throw new \LogicException('no delivery channel ' . $channel),
        };
        [$column, $index] = $endpointId === null ? ['', $index]
            : (self::ENDPOINT[$channel] ?? throw new \LogicException('the ' . $channel . ' log is not read by its endpoint'));
        $of = " FROM $table FORCE INDEX ($index) WHERE user_id = ?" . (in_array($channel, Outbox::CHANNELS, true) ? " AND channel = '$channel'" : '')
            . ($column === '' ? '' : " AND $column = ?");
        $types = $endpointId === null ? 'i' : 'ii';
        $values = $endpointId === null ? [$userId] : [$userId, $endpointId];
        $delivered = "status IN ('" . implode("', '", self::STORED[$channel]['delivered']) . "')";
        try {
            $oldest = $this->conn->prepareWrite("SELECT $id AS delivery_id" . $of . " ORDER BY $id DESC LIMIT 1 OFFSET " . (self::RECENT_READ - 1));
        } catch (\Throwable $e) {
            // Code deployed before the upgrade made the queue: it holds nothing yet.
            if (in_array($channel, Outbox::CHANNELS, true) && Outbox::isMissing($e)) {
                return ['tries' => [], 'last_delivered_at' => null, 'queued' => false];
            }
            throw $e;
        }
        $this->conn->bind($oldest, $types, $values);
        $from = (int) ($this->conn->fetchOne($oldest)['delivery_id'] ?? 0);
        $stmt = $this->conn->prepareWrite("SELECT $id AS delivery_id, $delivered AS ok, created_at, $settled AS settled_at" . $of
            . " AND $id >= ? AND $event <> 'test' AND ($delivered OR status = 'failed' OR (status = 'pending' AND attempts > 0))
            ORDER BY $id DESC LIMIT ?");
        $this->conn->bind($stmt, $types . 'ii', [...$values, $from, $limit]);
        $tries = [];
        $last = null;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $ok = (int) $row['ok'] === 1;
            if ($ok) {
                $last = max((int) $last, (int) ($row['settled_at'] ?? $row['created_at']));
            }
            $tries[] = ['delivery_id' => (int) $row['delivery_id'], 'ok' => $ok, 'at' => (int) $row['created_at']];
        }

        return ['tries' => $tries, 'last_delivered_at' => $last,
            'queued' => $tries === [] && $this->read($userId, $channel, 'pending', 1, null, null, $endpointId) !== []];
    }

    /** One delivery of the account, or null. @return array<string, mixed>|null */
    public function find(int $userId, string $channel, int $deliveryId): ?array
    {
        return $this->read($userId, $channel, null, 1, $deliveryId + 1, $deliveryId)[0] ?? null;
    }

    /**
     * What became of the files of these exports of the account, by export id;
     * none for one whose file was not queued for a webhook.
     *
     * @param list<int> $exportIds
     * @return array<int, array<string, mixed>>
     */
    public function ofExports(int $userId, array $exportIds): array
    {
        return $exportIds === [] ? []
            : array_column($this->read($userId, self::EXPORT, null, count($exportIds), endpointId: $exportIds), null, 'endpoint_id');
    }

    /**
     * Put a failed delivery back in its queue, under the same idempotency key
     * and with all its tries. Null when it is queued, else why it is not.
     *
     * @param array<string, mixed> $row find()'s
     */
    public function replay(int $userId, array $row, int $now): ?string
    {
        if ($row['status'] !== 'failed') {
            return 'only a failed delivery is sent again, and this one is ' . $row['status'];
        }
        $id = (int) $row['delivery_id'];
        $endpoint = (int) $row['endpoint_id'];
        if ($row['channel'] === self::POSTBACK) {
            return (new NotificationOutbox($this->conn, static fn (): int => $now))->replay($userId, $id);
        }
        if ($row['channel'] === self::DESTINATION) {
            $queued = (new DestinationQueue($this->conn, new DestinationStore($this->conn)))->resend($userId, $endpoint, $id, 'failed', $now);

            return match (true) {
                $queued === null => 'its destination was deleted',
                $queued['queued'] !== 1 => 'it is not sent again: ' . ($row['reason'] ?? 'its status changed'),
                default => null,
            };
        }
        if (in_array($row['channel'], [...self::NOTICES, self::EXPORT], true)) {
            $why = $row['replay_note'] ?? null;

            return $why ?? ($row['endpoint'] === null ? 'its export was deleted' : null) ?? ((new Outbox($this->conn))->replay($userId, $row['channel'], $id, $now) ? null : 'its status changed; read the log again');
        }
        $webhook = (new MysqlWebhookRepository($this->conn))->get($userId, $endpoint);
        if ($webhook === null) {
            return 'its webhook was deleted';
        }
        if ($webhook['status'] !== 'active') {
            return self::reviveFirst((string) $webhook['status'], $endpoint, $webhook['extension_id'] !== null);
        }

        return (new Outbox($this->conn))->replay($userId, self::WEBHOOK, $id, $now) ? null : 'its status changed; read the log again';
    }

    /** @param array<string, int> $next */
    public static function cursor(array $next): string
    {
        return implode('.', array_map(static fn (string $channel, int $id): string => $channel . '-' . $id, array_keys($next), $next));
    }

    /** A cursor() read back, or null when it is not one. @return array<string, int>|null */
    public static function readCursor(string $cursor): ?array
    {
        $next = [];
        foreach (explode('.', $cursor) as $part) {
            if (preg_match('/^(' . implode('|', self::CHANNELS) . ')-([1-9][0-9]{0,17})$/D', $part, $m) !== 1 || isset($next[$m[1]])) {
                return null;
            }
            $next[$m[1]] = (int) $m[2];
        }

        return $next;
    }

    /**
     * @param int|non-empty-list<int>|null $endpointId
     * @return list<array<string, mixed>>
     */
    private function read(int $userId, string $channel, ?string $status, int $limit, ?int $below = null, ?int $from = null, int|array|null $endpointId = null): array
    {
        // Named, since MySQL may sort the account's every row through another index of the same account.
        $index = 'FORCE INDEX (' . match (true) {
            $endpointId !== null => self::ENDPOINT[$channel][1] ?? throw new \LogicException('the ' . $channel . ' log is not read by its endpoint'),
            $status !== null => 'user_status',
            default => $channel === self::POSTBACK ? 'user_id' : 'user_log',
        } . ')';
        [$sql, $id] = match ($channel) {
            self::WEBHOOK => ["SELECT d.delivery_id, d.endpoint_id, d.event_name AS event, NULL AS conversion_id, d.status, d.attempts,
                    d.next_attempt_at, d.last_status_code, d.last_response_body AS reason, d.created_at,
                    IF(d.status = 'pending', NULL, d.updated_at) AS settled_at, d.first_failed_at, w.webhook_url AS endpoint, w.status AS endpoint_status, NULL AS last_try, 1 AS live
                FROM 202_outbox d $index LEFT JOIN 202_ltv_webhooks w ON w.webhook_id = d.endpoint_id AND w.user_id = d.user_id
                WHERE d.channel = 'webhook' AND d.user_id = ?", 'd.delivery_id'],
            self::SLACK => ["SELECT d.delivery_id, d.endpoint_id, d.event_name AS event, NULL AS conversion_id, d.status, d.attempts,
                    d.next_attempt_at, d.last_status_code, d.last_response_body AS reason, d.created_at,
                    IF(d.status = 'pending', NULL, d.updated_at) AS settled_at, d.first_failed_at,
                    NULLIF(TRIM(p.user_slack_incoming_webhook), '') AS endpoint, NULL AS last_try, 1 AS live
                FROM 202_outbox d $index LEFT JOIN 202_users_pref p ON p.user_id = d.user_id
                WHERE d.channel = 'slack' AND d.user_id = ?", 'd.delivery_id'],
            self::TELEGRAM => ["SELECT d.delivery_id, d.endpoint_id, d.event_name AS event, NULL AS conversion_id, d.status, d.attempts,
                    d.next_attempt_at, d.last_status_code, d.last_response_body AS reason, d.created_at,
                    IF(d.status = 'pending', NULL, d.updated_at) AS settled_at, d.first_failed_at,
                    IF(s.user_id IS NULL, NULL, '" . TelegramBot::HOST . "') AS endpoint, NULL AS last_try, 1 AS live
                FROM 202_outbox d $index
                LEFT JOIN 202_integration_secrets s ON s.user_id = d.user_id AND s.secret_name = '" . TelegramBot::NAME . "'
                WHERE d.channel = 'telegram' AND d.user_id = ?", 'd.delivery_id'],
            self::EXPORT => ["SELECT d.delivery_id, d.endpoint_id, d.event_name AS event, NULL AS conversion_id, d.status, d.attempts,
                    d.next_attempt_at, d.last_status_code, d.last_response_body AS reason, d.created_at,
                    IF(d.status = 'pending', NULL, d.updated_at) AS settled_at, d.first_failed_at, e.webhook_url AS endpoint, e.file_path, NULL AS last_try, 1 AS live
                FROM 202_outbox d $index LEFT JOIN 202_attribution_exports e ON e.export_id = d.endpoint_id AND e.user_id = d.user_id
                WHERE d.channel = 'export' AND d.user_id = ?", 'd.delivery_id'],
            self::POSTBACK => ["SELECT d.notification_id AS delivery_id, d.pixel_id AS endpoint_id, d.kind AS event, d.conv_id AS conversion_id,
                    d.status, d.attempts, d.next_attempt_at, NULL AS last_status_code, d.last_error AS reason, d.created_at,
                    d.sent_at AS settled_at, d.url AS endpoint, d.attempt_evidence AS last_try,
                    IF(d.kind = 'retraction', 1, cl.deleted = 0) AS live
                FROM 202_notification_pending d $index
                LEFT JOIN 202_conversion_logs cl ON cl.conv_id = d.conv_id AND cl.user_id = d.user_id
                WHERE d.user_id = ?", 'd.notification_id'],
            self::DESTINATION => ["SELECT d.delivery_id, d.destination_id AS endpoint_id, d.kind AS event, d.conv_id AS conversion_id,
                    d.status, d.attempts, d.next_attempt_at, d.last_status_code, d.last_error AS reason, d.created_at,
                    d.sent_at AS settled_at, t.name AS endpoint, NULL AS last_try, t.deleted_at IS NULL AS live
                FROM 202_destination_deliveries d $index
                LEFT JOIN 202_destinations t ON t.destination_id = d.destination_id AND t.user_id = d.user_id
                WHERE d.user_id = ?", 'd.delivery_id'],
            default => throw new \LogicException('no delivery channel ' . $channel),
        };
        $types = 'i';
        $values = [$userId];
        if ($status !== null) {
            $stored = self::STORED[$channel][$status];
            $sql .= " AND d.status IN (" . implode(',', array_fill(0, count($stored), '?')) . ')';
            $types .= str_repeat('s', count($stored));
            array_push($values, ...$stored);
        }
        if ($endpointId !== null) {
            $endpoints = (array) $endpointId;
            $sql .= ' AND d.' . self::ENDPOINT[$channel][0] . ' IN (' . implode(',', array_fill(0, count($endpoints), '?')) . ')';
            $types .= str_repeat('i', count($endpoints));
            array_push($values, ...$endpoints);
        }
        if ($below !== null) {
            $sql .= " AND $id < ?";
            $types .= 'i';
            $values[] = $below;
        }
        if ($from !== null) {
            $sql .= " AND $id >= ?";
            $types .= 'i';
            $values[] = $from;
        }
        try {
            $stmt = $this->conn->prepareWrite($sql . " ORDER BY $id DESC LIMIT ?");
        } catch (\Throwable $e) {
            // Code deployed before the upgrade made the queue: it holds nothing yet.
            if (in_array($channel, Outbox::CHANNELS, true) && Outbox::isMissing($e)) {
                return [];
            }
            throw $e;
        }
        $this->conn->bind($stmt, $types . 'i', [...$values, $limit]);

        $rows = $this->conn->fetchAll($stmt);
        $quarantined = $this->quarantined($userId, $rows);

        return array_map(static fn (array $row): array
            => self::shape($channel, $row + ['quarantined' => $quarantined[(int) $row['endpoint_id']] ?? false]), $rows);
    }

    /**
     * Which of the switched-off webhooks these rows went to are an extension's.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<int, bool> by webhook id
     */
    private function quarantined(int $userId, array $rows): array
    {
        $webhooks = new MysqlWebhookRepository($this->conn);
        $found = [];
        foreach ($rows as $row) {
            $id = (int) $row['endpoint_id'];
            if (($row['endpoint_status'] ?? null) === 'disabled' && !isset($found[$id])) {
                $found[$id] = ($webhooks->get($userId, $id)['extension_id'] ?? null) !== null;
            }
        }

        return $found;
    }

    private static function reviveFirst(string $status, int $webhookId, bool $extensions): string
    {
        if ($extensions && $status === 'disabled') {
            return 'its extension is stopped, so nothing is sent to it: update the extension in My Account › Extensions first';
        }

        return 'its webhook is ' . $status . ', so nothing is sent to it: revive webhook ' . $webhookId
            . ' (Customer LTV › Settings, or p202 ltv webhooks revive ' . $webhookId . '), which sends what it missed in the last 7 days';
    }

    /** A receiver's answer as it may be shown: without credentials, and with any URL cut to its host: a path or query can carry a key. */
    public static function shown(string $stored): string
    {
        return preg_replace('#(https?://)(?:[^\s/?\#@"\'<>]*@)?([^\s/?\#@"\'<>]+)[^\s"\'<>]*#i', '$1$2', DeliveryReason::redactSafely($stored))
            ?? DeliveryReason::WITHHELD;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function shape(string $channel, array $row): array
    {
        $number = static fn (string $key): ?int => ($row[$key] ?? null) === null ? null : (int) $row[$key];
        $stored = (string) $row['status'];
        $status = $stored;
        foreach (self::STORED[$channel] as $name => $names) {
            if (in_array($stored, $names, true)) {
                $status = $name;
            }
        }
        $reason = ($row['reason'] ?? null) === null || $row['reason'] === '' ? null : self::shown((string) $row['reason']);
        $endpoint = $row['endpoint'] ?? null;
        $replayable = $status === 'failed' && (int) $row['live'] === 1 && $endpoint !== null && $row['event'] !== 'test'
            && !($channel === self::DESTINATION && str_starts_with((string) $row['reason'], Ga4Destination::REFUND_UNCONFIRMED));
        $off = in_array($row['endpoint_status'] ?? 'active', ['active', null], true) ? null : (string) $row['endpoint_status'];
        $note = match (true) {
            $replayable && $off !== null => self::reviveFirst($off, (int) $row['endpoint_id'], $row['quarantined']),
            $channel === self::SLACK && $status === 'failed' && $endpoint === null => self::NO_SLACK,
            $channel === self::TELEGRAM && $status === 'failed' && $endpoint === null => self::NO_TELEGRAM,
            // Asked of the disk: a file can go, or come back, after the delivery failed.
            $replayable && $channel === self::EXPORT && !(new ExportFiles())->isThere((string) $row['file_path']) => self::NO_FILE,
            default => null,
        };

        return [
            'channel' => $channel,
            'delivery_id' => (int) $row['delivery_id'],
            'endpoint_id' => (int) $row['endpoint_id'],
            'endpoint' => $endpoint === null || $channel === self::DESTINATION ? $endpoint : PostbackSender::origin((string) $endpoint),
            'event' => (string) $row['event'],
            'conversion_id' => $number('conversion_id'),
            'status' => $status,
            'attempts' => (int) $row['attempts'],
            'max_attempts' => $channel === self::POSTBACK
                ? NotificationAttemptEvidence::lastTry($row['last_try']) : RetryPolicy::MAX_ATTEMPTS,
            'next_attempt_at' => $status === 'pending' ? $number('next_attempt_at') : null,
            'last_status_code' => $number('last_status_code'),
            'reason' => $reason,
            'created_at' => (int) $row['created_at'],
            'first_failed_at' => $number('first_failed_at') ?: null,
            'settled_at' => $number('settled_at'),
            'can_replay' => $replayable && $note === null,
            'replay_note' => $note,
        ];
    }
}
