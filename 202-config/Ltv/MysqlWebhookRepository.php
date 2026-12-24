<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookRefused;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Webhooks\StandardWebhook;
use RuntimeException;

/**
 * Outbound LTV webhooks: endpoint CRUD, SSRF validation, the delivery queue,
 * and the dispatch-side helpers WebhookDispatcher uses.
 *
 * Enqueueing is a plain DB insert (safe inside request handling); actual HTTP
 * delivery happens ONLY in WebhookDispatcher, which the cron runs — never
 * inline in ingest or API writes.
 */
final class MysqlWebhookRepository
{
    /**
     * The events this install sends: every name an emitter passes
     * (LtvController::enqueueEvent(), EventBridge::emit()/emitIfEnabled(),
     * and the money-loss alerts, one per Alerts\AlertKind),
     * which WebhookEventsAreKnownTest holds it to, and the names a webhook may
     * subscribe to (create() refuses any other). It was a listing only, with
     * well-formedness the only check, so `revenue.recoded` made a hook that
     * subscribed to nothing and answered 201 (CLAUDE.md #4). A subscriber
     * that wants the events later versions add registers '*', which is
     * stored as subscribe-all and needs no edit here; a new emitter adds its
     * name here.
     */
    public const KNOWN_EVENTS = [
        'customer.updated',
        'revenue.recorded',
        'subscription.changed',
        'conversion.recorded',
        'engagement.recorded',
        'alert.conversions_stopped',
        'alert.spend_without_conversions',
        'alert.postback_refusals_spiked',
        'alert.click_ids_missing',
        'alert.test',
    ];

    /** Deliveries enqueueEach() inserts per statement. */
    public const ENQUEUE_ROWS = 500;

    /** Max delivery attempts before a delivery is failed and the hook may die. */
    public const MAX_ATTEMPTS = 6;

    /** The ports a webhook URL may name, held at saving and at sending. */
    public const PORTS = [443, 8443];

    /** The last response of a delivery held for a dead webhook (holdDelivery()). */
    public const HELD_REASON = 'held: its webhook is dead, so it was not sent; reviving the webhook within 7 days'
        . ' of when this was queued sends it';

    /** The last response of a delivery a revival without requeue set aside (revive()). */
    public const REVIVED_HELD_REASON = 'held: its webhook was revived for new events only, so it was not sent';

    /** How long rotateSecret() signs with the replaced secret too, unless told otherwise. */
    public const ROTATION_OVERLAP_DEFAULT_SECONDS = 86400;

    /** The longest overlap rotateSecret() takes: a week. */
    public const ROTATION_OVERLAP_MAX_SECONDS = 7 * 86400;

    /** How long revive() waits for a dispatcher run in flight to end. */
    public const REVIVE_LOCK_WAIT_SECONDS = 20;

    /** Tries of a dispatch-side statement that deadlocks (dispatchWrite()). */
    public const DEADLOCK_TRIES = 3;

    public function __construct(private Connection $conn)
    {
    }

    /**
     * Why a webhook URL is refused where one is saved (create(), the
     * Landing Page Optimizer's bridge config), or null: the export
     * webhooks' rules (WebhookGuard) on one of PORTS, all but the lookup,
     * so a resolver that stalls cannot hold a request. DeliverySender runs
     * the whole check, lookup included, when each delivery is sent. An
     * allowlist that does not parse admits nothing here.
     *
     * @param string|null $allowNetworks the operator's allowlist; null reads P202_WEBHOOK_ALLOW_NETWORKS
     */
    public static function urlRefusal(string $url, ?string $allowNetworks = null): ?string
    {
        try {
            $guard = new WebhookGuard(null, $allowNetworks);
        } catch (\UnexpectedValueException) {
            $guard = new WebhookGuard(null, '');
        }

        return $guard->webhookRefusal(self::sendableUrl($url), self::PORTS);
    }

    /**
     * The URL a webhook is checked and sent as. A query straight after the
     * host (https://host?token=x) gets the root path it means: the guard's
     * form wants a path before any "?", since a parser that does not end the
     * host there reads https://host?@other/ as other. The stored URL is kept
     * as it was saved; a webhook saved that way before 1.9.79 still sends.
     */
    public static function sendableUrl(string $url): string
    {
        return preg_replace('~^(https://[^/?#]*)\?~i', '$1/?', $url, 1) ?? $url;
    }

    /**
     * The X-P202-Signature value for a payload body: HMAC-SHA256 of the
     * body alone, under the secret's text. Sent beside the Standard Webhooks
     * headers (DeliverySender) through StandardWebhook::LEGACY_SIGNATURE_LAST_RELEASE.
     */
    public static function signature(string $body, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(int $userId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT webhook_id, webhook_url, subscribed_events, status, created_at, updated_at
             FROM 202_ltv_webhooks WHERE user_id = ? ORDER BY webhook_id ASC'
        );
        $this->conn->bind($stmt, 'i', [$userId]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * One endpoint with the columns list() returns — never the secret, which
     * leaves the server once, at creation. Null when the account has none.
     *
     * @return array<string, mixed>|null
     */
    public function get(int $userId, int $webhookId): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT webhook_id, webhook_url, subscribed_events, status, created_at, updated_at
             FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$webhookId, $userId]);

        return $this->conn->fetchOne($stmt);
    }

    /**
     * The endpoint's queued and past deliveries by status — the rows
     * delete() removes with it, counted with the same predicate.
     *
     * @return array<string, int> status => count (only statuses present)
     */
    public function deliveryCounts(int $userId, int $webhookId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT status, COUNT(*) AS c FROM 202_ltv_webhook_deliveries
             WHERE webhook_id = ? AND user_id = ? GROUP BY status ORDER BY status'
        );
        $this->conn->bind($stmt, 'ii', [$webhookId, $userId]);
        $counts = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $counts[(string) $row['status']] = (int) $row['c'];
        }

        return $counts;
    }

    /**
     * Well-formedness rule for event names: a namespaced lowercase slug such
     * as "conversion.recorded". What enqueue() checks of an emitter's name
     * (which emitters may send is KNOWN_EVENTS, held by a test); create()
     * also requires the name to be one of KNOWN_EVENTS.
     *
     * @throws RuntimeException when the name is not a namespaced slug
     */
    private static function assertEventName(string $event): void
    {
        if (preg_match('/^[a-z0-9_]+(\.[a-z0-9_-]+)+$/', $event) !== 1) {
            throw new LtvInputException(
                'events',
                'Event name must be namespaced lowercase slug, e.g. conversion.recorded'
            );
        }
    }

    /**
     * Why a subscription name is refused, or null when it is one this install
     * sends: a name it never sends would make a hook that receives nothing.
     */
    public static function unknownEventReason(string $event): ?string
    {
        if (in_array($event, self::KNOWN_EVENTS, true)) {
            return null;
        }

        return '"' . $event . '" is not an event this install sends (' . implode(', ', self::KNOWN_EVENTS)
            . '); "*" subscribes to every event, including ones later versions add';
    }

    /**
     * Register a webhook endpoint. Returns [webhook_id, secret] — the secret
     * is generated server-side and shown once: a whsec_ secret
     * (StandardWebhook::newSecret()), which a Standard Webhooks library takes
     * as it is. $standardSecret false mints the hex form every webhook had
     * before 1.9.81, for the Landing Page Optimizer's pairing, whose secret
     * the Tracking202 service is handed and takes as it took it before.
     *
     * @param list<string> $events names from KNOWN_EVENTS, or ['*'] to
     *        subscribe to every current AND future event — stored as '',
     *        which enqueue() already treats as subscribe-all. [] defaults to
     *        KNOWN_EVENTS. Any other name is refused, nothing written.
     * @return array{webhookId: int, secret: string}
     * @throws WebhookRefused naming why the URL is refused (urlRefusal())
     */
    public function create(int $userId, string $url, array $events, bool $standardSecret = true): array
    {
        $refused = self::urlRefusal($url);
        if ($refused !== null) {
            throw new WebhookRefused($refused);
        }

        $events = array_values(array_unique(array_map(strval(...), $events)));
        if ($events === []) {
            $events = self::KNOWN_EVENTS;
        }
        if (in_array('*', $events, true)) {
            if ($events !== ['*']) {
                throw new LtvInputException(
                    'events',
                    "The '*' wildcard cannot be combined with individual event names"
                );
            }
            $subscribedEvents = '';
        } else {
            foreach ($events as $event) {
                self::assertEventName($event);
                $unknown = self::unknownEventReason($event);
                if ($unknown !== null) {
                    throw new LtvInputException('events', $unknown);
                }
            }
            $subscribedEvents = implode(',', $events);
        }

        $secret = $standardSecret ? StandardWebhook::newSecret() : bin2hex(random_bytes(24));
        $now = time();

        $stmt = $this->conn->prepareWrite(
            "INSERT INTO 202_ltv_webhooks
                (user_id, webhook_url, webhook_secret, webhook_headers, subscribed_events, status, created_at, updated_at)
             VALUES (?, ?, ?, NULL, ?, 'active', ?, ?)"
        );
        $this->conn->bind($stmt, 'isssii', [$userId, $url, $secret, $subscribedEvents, $now, $now]);
        $webhookId = $this->conn->executeInsert($stmt);

        return ['webhookId' => $webhookId, 'secret' => $secret];
    }

    /**
     * An extension's webhook is changed through the extension: revived here,
     * a quarantined extension would be sent events again, and deleted here
     * it would lose the secret its hooks and pages are signed with.
     *
     * @param array<string, mixed>|null $row a 202_ltv_webhooks row read whole; extension_id arrives with 1.9.83's upgrade
     */
    private static function refuseExtensionWebhook(?array $row): void
    {
        if (($row['extension_id'] ?? null) !== null) {
            throw new LtvInputException('webhook_id', 'This webhook belongs to an extension. Turn the extension off, replace its'
                . ' credentials or uninstall it in My Account › Extensions or with p202 extension');
        }
    }

    public function delete(int $userId, int $webhookId): void
    {
        $owner = $this->conn->prepareWrite('SELECT * FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ? LIMIT 1');
        $this->conn->bind($owner, 'ii', [$webhookId, $userId]);
        self::refuseExtensionWebhook($this->conn->fetchOne($owner));

        $stmt = $this->conn->prepareWrite(
            'DELETE FROM 202_ltv_webhook_deliveries WHERE webhook_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ii', [$webhookId, $userId]);
        $this->conn->executeUpdate($stmt);

        $stmt = $this->conn->prepareWrite(
            'DELETE FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ii', [$webhookId, $userId]);
        if ($this->conn->executeUpdate($stmt) === 0) {
            // Typed so callers map exactly this to 404; DB failures above
            // throw plain RuntimeException and must not read as "gone".
            throw new RecordNotFoundException('Webhook not found');
        }
    }

    /**
     * Queue one event for every active or dead webhook subscribed to it.
     * Plain DB inserts — the cron does the HTTP. A dead webhook's delivery
     * is held by the dispatcher rather than sent (holdDelivery()), so
     * reviving the webhook sends what it missed (revive()); queued as
     * pending like any other, it is sent after all when the webhook is
     * revived before the dispatcher reaches it. A json_encode failure throws
     * (never silently queue a broken payload). Answers how many deliveries
     * it queued, 0 when no webhook subscribes.
     *
     * @param array<string, mixed> $payload
     */
    public function enqueue(int $userId, string $eventName, array $payload, ?int $excludeWebhookId = null): int
    {
        return array_sum($this->enqueueFor($userId, $eventName, [$eventName], $payload, $excludeWebhookId));
    }

    /**
     * Queues $eventName for the account's webhooks subscribed to any of
     * $subscribedToAny (or to every event): a test of the alerts reaches the
     * webhooks the alerts themselves would. Answers how many active and how
     * many dead webhooks have it: a dead one's delivery is held, not sent
     * (enqueue()), so an event only dead webhooks have has reached no one.
     *
     * With $incident, the event is one try at telling an incident, whose
     * payload names it in `incident`: a webhook that has a delivery naming it
     * is counted and not queued another, so a revival sends it once. One set
     * aside by a revival for new events only is queued again.
     *
     * @param non-empty-list<string> $subscribedToAny
     * @param array<string, mixed> $payload
     * @return array{active: int, dead: int}
     */
    public function enqueueFor(
        int $userId,
        string $eventName,
        array $subscribedToAny,
        array $payload,
        ?int $excludeWebhookId = null,
        ?string $incident = null,
        bool $extensionsOnly = false
    ): array {
        self::assertEventName($eventName);
        foreach ($subscribedToAny as $name) {
            self::assertEventName($name);
        }

        $webhooks = $this->subscribers($userId, $subscribedToAny, $extensionsOnly);
        if ($excludeWebhookId !== null) {
            $webhooks = array_filter($webhooks, static fn (array $hook): bool => (int) $hook['webhook_id'] !== $excludeWebhookId);
        }
        $have = ['active' => 0, 'dead' => 0];
        if ($webhooks === []) {
            return $have;
        }
        if ($incident !== null) {
            $payload['incident'] = $incident;
        }

        $now = time();
        $envelope = self::envelope($eventName, $payload, $now, StandardWebhook::newMessageId());
        $body = json_encode($envelope);
        // The install hash is this install's name to the hosted services, which an extension is not one of.
        unset($envelope['data']['install']['install_hash']);
        $extensionBody = json_encode($envelope);
        if ($body === false || $extensionBody === false) {
            throw new RuntimeException('Failed to encode webhook payload for ' . $eventName);
        }

        foreach ($webhooks as $webhook) {
            $dead = $webhook['status'] === 'dead';
            $have[$dead ? 'dead' : 'active']++;
            if ($incident !== null && $this->hasIncident((int) $webhook['webhook_id'], $dead, $eventName, $incident, $now)) {
                continue;
            }
            $ins = $this->conn->prepareWrite(
                "INSERT INTO 202_ltv_webhook_deliveries
                    (webhook_id, user_id, event_name, payload, status, attempts, next_attempt_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, 'pending', 0, ?, ?, ?)"
            );
            $this->conn->bind($ins, 'iissiii', [
                (int) $webhook['webhook_id'],
                $userId,
                $eventName,
                ($webhook['extension_id'] ?? null) === null ? $body : $extensionBody,
                $now,
                $now,
                $now,
            ]);
            $this->conn->execute($ins);
            $ins->close();
        }

        return $have;
    }

    /**
     * Whether a webhook has a delivery of the event about $incident: any,
     * for a dead one; for an active one, one sent or still to be sent.
     */
    private function hasIncident(int $webhookId, bool $dead, string $eventName, string $incident, int $now): bool
    {
        $named = json_encode($incident, JSON_THROW_ON_ERROR);
        $stmt = $this->conn->prepareRead(
            'SELECT 1 AS found FROM 202_ltv_webhook_deliveries WHERE webhook_id = ? AND event_name = ? AND created_at >= ?'
            . ($dead ? '' : " AND status <> 'failed'") . ' AND LOCATE(?, payload) > 0 LIMIT 1'
        );
        $this->conn->bind($stmt, 'isis', [
            $webhookId,
            $eventName,
            $now - WebhookDispatcher::MAX_AGE_SECONDS,
            '"incident":' . $named,
        ]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * Queue to the exact paired destination while its owning transaction holds the hook lock.
     *
     * @param array<string, mixed> $payload
     */
    public function enqueueTo(int $userId, int $webhookId, string $eventName, array $payload): void
    {
        self::assertEventName($eventName);
        $now = time();
        $body = json_encode(self::envelope($eventName, $payload, $now, StandardWebhook::newMessageId()), JSON_THROW_ON_ERROR);
        $stmt = $this->conn->prepareWrite("INSERT INTO 202_ltv_webhook_deliveries
            (webhook_id, user_id, event_name, payload, status, attempts, next_attempt_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, 'pending', 0, ?, ?, ?)");
        $this->conn->bind($stmt, 'iissiii', [$webhookId, $userId, $eventName, $body, $now, $now, $now]);
        if ($this->conn->executeUpdate($stmt) !== 1) {
            throw new QueryException("Could not queue $eventName to its paired endpoint.");
        }
    }

    /**
     * The body of one event, the same for every webhook it is queued for:
     * the Standard Webhooks envelope, `type` (the versioned event type,
     * StandardWebhook::versionedType()), `timestamp` (when it was queued,
     * ISO 8601 UTC) and `data`; then `id`, the message id every attempt
     * sends as webhook-id (messageId()); and `event` and `occurred_at`, the
     * names the body had before 1.9.81, kept while X-P202-Signature is.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function envelope(string $eventName, array $data, int $occurredAt, string $messageId): array
    {
        return [
            'type' => StandardWebhook::versionedType($eventName),
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $occurredAt),
            'data' => $data,
            'id' => $messageId,
            'event' => $eventName,
            'occurred_at' => $occurredAt,
        ];
    }

    /**
     * The webhook-id of a delivery: the `id` its body was queued with, the
     * same on every attempt and for every webhook the event went to. A
     * delivery queued before 1.9.81 has none, and is named by its delivery
     * id (msg_ltv_<id>), which is as stable; so is one whose body cannot be
     * read, which is sent as it was queued.
     *
     * @param array<string, mixed> $delivery a duePending() row
     */
    public static function messageId(array $delivery): string
    {
        $decoded = json_decode((string) ($delivery['payload'] ?? ''), true);
        if (is_array($decoded) && isset($decoded['id']) && is_string($decoded['id'])
            && preg_match('/^msg_[0-9a-f]{32}$/D', $decoded['id']) === 1) {
            return $decoded['id'];
        }

        return 'msg_ltv_' . (int) $delivery['delivery_id'];
    }

    /**
     * The secrets a delivery is signed with at $now: the webhook's, then the
     * one a rotation replaced while it has not expired.
     *
     * @param array<string, mixed> $delivery a duePending() row
     * @return non-empty-list<string>
     */
    public static function signingSecrets(array $delivery, int $now): array
    {
        $secrets = [(string) $delivery['webhook_secret']];
        $previous = $delivery['previous_secret'] ?? null;
        $until = $delivery['previous_secret_expires_at'] ?? null;
        if (is_string($previous) && $previous !== '' && $until !== null && (int) $until > $now) {
            $secrets[] = $previous;
        }

        return $secrets;
    }

    /**
     * enqueue() of one event per payload, for a write that changes many
     * records at once (a company rename rewrites every customer attached):
     * the subscribers are read once and the deliveries inserted
     * ENQUEUE_ROWS to a statement, where enqueue() per record made one lookup
     * and one insert per webhook for each. Answers how many deliveries it
     * queued, 0 when no webhook subscribes or there is no payload.
     *
     * @param list<array<string, mixed>> $payloads
     */
    public function enqueueEach(int $userId, string $eventName, array $payloads): int
    {
        self::assertEventName($eventName);
        if ($payloads === []) {
            return 0;
        }
        $webhooks = $this->subscribers($userId, [$eventName]);
        if ($webhooks === []) {
            return 0;
        }

        $now = time();
        $rows = [];
        foreach ($payloads as $payload) {
            $body = json_encode(self::envelope($eventName, $payload, $now, StandardWebhook::newMessageId()));
            if ($body === false) {
                throw new RuntimeException('Failed to encode webhook payload for ' . $eventName);
            }
            foreach ($webhooks as $webhook) {
                $rows[] = [(int) $webhook['webhook_id'], $userId, $eventName, $body, $now, $now, $now];
            }
        }
        foreach (array_chunk($rows, self::ENQUEUE_ROWS) as $chunk) {
            $ins = $this->conn->prepareWrite(
                'INSERT INTO 202_ltv_webhook_deliveries
                    (webhook_id, user_id, event_name, payload, status, attempts, next_attempt_at,
                     created_at, updated_at)
                 VALUES ' . implode(', ', array_fill(0, count($chunk), "(?, ?, ?, ?, 'pending', 0, ?, ?, ?)"))
            );
            $this->conn->bind($ins, str_repeat('iissiii', count($chunk)), array_merge(...$chunk));
            $written = $this->conn->executeUpdate($ins);
            if ($written !== count($chunk)) {
                throw new QueryException('Queued ' . $written . ' of ' . count($chunk) . ' ' . $eventName
                    . ' deliveries');
            }
        }

        return count($rows);
    }

    /**
     * The account's active or dead webhooks subscribed to any of the names,
     * or to every event. Read on the write connection, where the caller's
     * transaction and the deliveries' inserts are: a replica lags both.
     *
     * @param non-empty-list<string> $subscribedToAny
     * @return list<array<string, mixed>>
     */
    private function subscribers(int $userId, array $subscribedToAny, bool $extensionsOnly = false): array
    {
        $stmt = $this->conn->prepareWrite(
            // Read whole: extension_id arrives with 1.9.83's upgrade.
            "SELECT * FROM 202_ltv_webhooks
             WHERE user_id = ? AND status IN ('active', 'dead')"
            . ($extensionsOnly ? ' AND extension_id IS NOT NULL' : '') . "
               AND (subscribed_events = ''"
            . str_repeat(' OR FIND_IN_SET(?, subscribed_events) > 0', count($subscribedToAny)) . ')'
        );
        $this->conn->bind($stmt, 'i' . str_repeat('s', count($subscribedToAny)), [$userId, ...$subscribedToAny]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * Delivery history for one endpoint, newest first — the operator-facing
     * log behind the settings UI (attempt counts, last status codes, backoff
     * schedule, the last response or error). Response bodies are stored
     * truncated, and served with credentials removed.
     *
     * @return list<array<string, mixed>>
     */
    public function recentDeliveries(int $userId, int $webhookId, int $limit = 25): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT delivery_id, event_name, status, attempts, last_status_code, last_response_body,
                    next_attempt_at, created_at, updated_at
             FROM 202_ltv_webhook_deliveries
             WHERE webhook_id = ? AND user_id = ?
             ORDER BY delivery_id DESC
             LIMIT ?'
        );
        $this->conn->bind($stmt, 'iii', [$webhookId, $userId, max(1, $limit)]);

        return self::redactedLog($this->conn->fetchAll($stmt));
    }

    /**
     * A log's rows with each last response put through DeliveryReason::redact():
     * a row stored before the dispatcher redacted it can hold a credential.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function redactedLog(array $rows): array
    {
        foreach ($rows as $i => $row) {
            if (isset($row['last_response_body'])) {
                $rows[$i]['last_response_body'] = DeliveryReason::redactSafely((string) $row['last_response_body']);
            }
        }

        return $rows;
    }

    /** The states a delivery is in (the column's enum). */
    public const DELIVERY_STATUSES = ['pending', 'delivered', 'failed'];

    /**
     * The delivery log the API serves: recentDeliveries()'s columns plus
     * the last attempt's response body or error ("curl: …", "blocked: …",
     * stored truncated to 1,000 bytes, credentials removed), optionally one
     * status only, newest first. Never the payload, never the endpoint's
     * secret.
     *
     * @return list<array<string, mixed>>
     */
    public function deliveries(int $userId, int $webhookId, int $limit, ?string $status = null): array
    {
        if ($status !== null && !in_array($status, self::DELIVERY_STATUSES, true)) {
            throw new LtvInputException(
                'status',
                'Delivery status must be one of: ' . implode(', ', self::DELIVERY_STATUSES)
            );
        }
        $sql = 'SELECT delivery_id, event_name, status, attempts, last_status_code, last_response_body,
                       next_attempt_at, created_at, updated_at
                FROM 202_ltv_webhook_deliveries
                WHERE webhook_id = ? AND user_id = ?' . ($status !== null ? ' AND status = ?' : '') . '
                ORDER BY delivery_id DESC
                LIMIT ?';
        $stmt = $this->conn->prepareRead($sql);
        if ($status !== null) {
            $this->conn->bind($stmt, 'iisi', [$webhookId, $userId, $status, max(1, $limit)]);
        } else {
            $this->conn->bind($stmt, 'iii', [$webhookId, $userId, max(1, $limit)]);
        }

        return self::redactedLog($this->conn->fetchAll($stmt));
    }

    /**
     * Dispatch-side: atomically claim ONE due delivery before posting it.
     * The single-row conditional UPDATE (bump next_attempt_at past now) is
     * the arbiter under overlapping cron runs: exactly one worker's UPDATE
     * matches, so a delivery can never be POSTed twice. A worker that
     * crashes mid-delivery leaves the row pending and it retries after the
     * claim window lapses.
     */
    public function claimDelivery(int $deliveryId, int $now, int $claimSeconds = 300): bool
    {
        return $this->dispatchWrite(
            "UPDATE 202_ltv_webhook_deliveries
             SET next_attempt_at = ?
             WHERE delivery_id = ? AND status = 'pending' AND next_attempt_at <= ?",
            'iii',
            [$now + $claimSeconds, $deliveryId, $now]
        ) === 1;
    }

    /**
     * Dispatch-side: the pending deliveries due at $now (joined to their
     * endpoint), oldest due first, after the cursor (next_attempt_at,
     * delivery_id) of the last row a run read. A plain read: claimDelivery()
     * decides who sends each one. The cursor lets a run step past rows it
     * leaves due (WebhookDispatcher defers a slow webhook's) without reading
     * them again.
     *
     * @return list<array<string, mixed>>
     */
    public function duePending(int $now, int $limit, int $afterDueAt = 0, int $afterId = 0): array
    {
        $stmt = $this->conn->prepareRead(
            "SELECT d.delivery_id, d.webhook_id, d.user_id, d.event_name, d.payload, d.attempts, d.next_attempt_at,
                    w.webhook_url, w.webhook_secret, w.previous_secret, w.previous_secret_expires_at,
                    w.status AS webhook_status
             FROM 202_ltv_webhook_deliveries d
             JOIN 202_ltv_webhooks w ON w.webhook_id = d.webhook_id AND w.user_id = d.user_id
             WHERE d.status = 'pending' AND d.next_attempt_at <= ?
               AND (d.next_attempt_at > ? OR (d.next_attempt_at = ? AND d.delivery_id > ?))
             ORDER BY d.next_attempt_at ASC, d.delivery_id ASC
             LIMIT ?"
        );
        $this->conn->bind($stmt, 'iiiii', [$now, $afterDueAt, $afterDueAt, $afterId, $limit]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * Dispatch-side: mark up to $limit deliveries queued before $queuedBefore
     * and still waiting as failed, with $reason as their last response, and
     * never send them. A delivery claimed by a run in flight (next_attempt_at
     * past $now) is left to that run. The endpoint is not marked dead: it
     * did nothing wrong. Answers how many were marked.
     */
    public function expireUnsent(int $now, int $queuedBefore, string $reason, int $limit): int
    {
        return $this->dispatchWrite(
            "UPDATE 202_ltv_webhook_deliveries
             SET status = 'failed', last_status_code = NULL, last_response_body = ?, updated_at = ?
             WHERE status = 'pending' AND next_attempt_at <= ? AND created_at < ?
             LIMIT ?",
            'siiii',
            [substr($reason, 0, 1000), $now, $now, $queuedBefore, $limit]
        );
    }

    /**
     * Dispatch-side: record one attempt's outcome. On success the delivery is
     * delivered; on failure it backs off exponentially (2^attempts minutes)
     * until MAX_ATTEMPTS, then is marked failed and the endpoint is marked
     * dead (visible state, no silent infinite retry).
     */
    public function recordAttempt(int $deliveryId, int $webhookId, bool $success, ?int $statusCode, string $responseBody): void
    {
        $now = time();
        // A receiver's body is any bytes. Cut mid-character, or not UTF-8 at
        // all, it is refused under a strict sql_mode: the outcome would go
        // unrecorded and the delivery be sent again once its claim lapsed.
        $truncated = mb_strcut(mb_scrub($responseBody, 'UTF-8'), 0, 1000, 'UTF-8');

        if ($success) {
            $this->dispatchWrite(
                "UPDATE 202_ltv_webhook_deliveries
                 SET status = 'delivered', attempts = attempts + 1,
                     last_status_code = ?, last_response_body = ?, updated_at = ?
                 WHERE delivery_id = ?",
                'isii',
                [$statusCode, $truncated, $now, $deliveryId]
            );
            return;
        }

        $this->dispatchWrite(
            // `attempts = attempts + 1` MUST come last: MySQL evaluates
            // single-table UPDATE assignments left to right and later
            // expressions see already-updated columns. With the increment
            // first, `attempts + 1` below read old+1, so the status test was
            // really old+2 — abandoning delivery one attempt early (5 of the
            // 6 MAX_ATTEMPTS) and marking the endpoint dead prematurely.
            "UPDATE 202_ltv_webhook_deliveries
             SET status = IF(attempts + 1 >= ?, 'failed', 'pending'),
                 next_attempt_at = ? + (POW(2, LEAST(attempts + 1, 10)) * 60),
                 last_status_code = ?, last_response_body = ?, updated_at = ?,
                 attempts = attempts + 1
             WHERE delivery_id = ?",
            'iiisii',
            [self::MAX_ATTEMPTS, $now, $statusCode, $truncated, $now, $deliveryId]
        );

        // If this delivery just exhausted its attempts, kill the endpoint so
        // the operator sees it (they can re-activate after fixing).
        $check = $this->conn->prepareRead(
            "SELECT status FROM 202_ltv_webhook_deliveries WHERE delivery_id = ? LIMIT 1"
        );
        $this->conn->bind($check, 'i', [$deliveryId]);
        $row = $this->conn->fetchOne($check);
        if ($row !== null && (string) $row['status'] === 'failed') {
            $this->dispatchWrite(
                "UPDATE 202_ltv_webhooks SET status = 'dead', updated_at = ?
                 WHERE webhook_id = ? AND status = 'active'",
                'ii',
                [$now, $webhookId]
            );
        }
    }

    public function suppressDelivery(int $deliveryId, int $userId, int $now, string $reason): void
    {
        $this->dispatchWrite(
            "UPDATE 202_ltv_webhook_deliveries
             SET status = 'failed', last_status_code = NULL, last_response_body = ?, updated_at = ?
             WHERE delivery_id = ? AND user_id = ? AND status = 'pending'",
            'siii',
            [$reason, $now, $deliveryId, $userId]
        );
    }

    /**
     * Dispatch-side: hold a pending delivery whose webhook is dead: failed,
     * its attempts as they were, HELD_REASON as its last response, never
     * tried. The webhook is asked again in the same statement, so one
     * revived since the dispatcher read the delivery is left pending
     * (false), and the dispatcher sends it.
     */
    public function holdDelivery(int $deliveryId, int $now): bool
    {
        return $this->dispatchWrite(
            "UPDATE 202_ltv_webhook_deliveries d
             JOIN 202_ltv_webhooks w ON w.webhook_id = d.webhook_id AND w.user_id = d.user_id
             SET d.status = 'failed', d.last_status_code = NULL, d.last_response_body = ?, d.updated_at = ?
             WHERE d.delivery_id = ? AND d.status = 'pending' AND w.status = 'dead'",
            'sii',
            [self::HELD_REASON, $now, $deliveryId]
        ) === 1;
    }

    /**
     * One dispatch-side UPDATE (autocommit), run again up to DEADLOCK_TRIES
     * when it is a deadlock's victim (CLAUDE.md #34); answers the rows changed.
     *
     * @param array<int, mixed> $values
     */
    private function dispatchWrite(string $sql, string $types, array $values): int
    {
        $try = 0;
        while (true) {
            $try++;
            $stmt = $this->conn->prepareWrite($sql);
            $this->conn->bind($stmt, $types, $values);
            try {
                return $this->conn->executeUpdate($stmt);
            } catch (QueryException | \mysqli_sql_exception $e) {
                // STRICT|ERROR reporting throws mysqli's own exception (isMysqlError() reads both).
                if (
                    $try >= self::DEADLOCK_TRIES || $this->conn->inTransaction()
                    || !Connection::isMysqlError($e, 1213, 'Deadlock found')
                ) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Make one of the account's webhooks that is not active (dead: a
     * delivery failed MAX_ATTEMPTS times) active again, keeping its id, URL
     * and secret, so whatever was set up with them (the Landing Page
     * Optimizer's pairing) goes on as it was.
     *
     * With $requeue, every delivery of it that was not delivered and was
     * queued within WebhookDispatcher::MAX_AGE_SECONDS is sent: the failed
     * ones (the one that exhausted its attempts, the ones held while it was
     * dead) are pending again, attempts 0, due at their queueing, so the
     * dispatcher sends them oldest first with the pending ones no run held
     * yet, each under its own delivery id (X-P202-Delivery). The pending
     * ones' attempts start again from 0, so the next failure does not mark
     * it dead again at once, and each keeps its due time: a retry's backoff
     * (at most 32 minutes) reads the same as a claim, and a claim is not
     * shortened. A delivered one is never sent again; older ones stay
     * failed, as the dispatcher's expiry leaves them.
     *
     * Without $requeue it is sent new events only: every delivery of it
     * still pending, queued before the revival, is set aside as a dead
     * webhook's are (holdDelivery()): failed, its attempts as they were,
     * REVIVED_HELD_REASON as its last response, never sent.
     *
     * Deliveries are changed only between dispatcher runs: the revival takes
     * the dispatcher's lock (WebhookDispatcher::betweenRuns()), waiting up to
     * $lockWaitSeconds for a run in flight, so no delivery a run has claimed
     * and not yet recorded is held, reset or made due under it. A run that
     * does not end in time is an LtvConflictException, and nothing changed.
     * The webhook's row is locked too: two revivals do not both count one
     * delivery. An active webhook is left as it is (revived false). Another
     * account's webhook, or none, is a RecordNotFoundException.
     *
     * @return array{revived: bool, requeued: int, attempts_reset: int, held: int}
     */
    public function revive(
        int $userId,
        int $webhookId,
        bool $requeue,
        int $now,
        int $lockWaitSeconds = self::REVIVE_LOCK_WAIT_SECONDS
    ): array {
        return WebhookDispatcher::betweenRuns(
            $this->conn,
            $lockWaitSeconds,
            fn (): array => $this->conn->transaction(
                fn (): array => $this->reviveLocked($userId, $webhookId, $requeue, $now)
            )
        );
    }

    /** @return array{revived: bool, requeued: int, attempts_reset: int, held: int} */
    private function reviveLocked(int $userId, int $webhookId, bool $requeue, int $now): array
    {
        $lock = $this->conn->prepareWrite(
            'SELECT * FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ? FOR UPDATE'
        );
        $this->conn->bind($lock, 'ii', [$webhookId, $userId]);
        $row = $this->conn->fetchOne($lock);
        if ($row === null) {
            throw new RecordNotFoundException('Webhook not found');
        }
        if ((string) $row['status'] === 'disabled') {
            // A dead one is the extension's service failing, which a revival is for.
            self::refuseExtensionWebhook($row);
        }
        if ((string) $row['status'] === 'active') {
            return ['revived' => false, 'requeued' => 0, 'attempts_reset' => 0, 'held' => 0];
        }

        $stmt = $this->conn->prepareWrite(
            "UPDATE 202_ltv_webhooks SET status = 'active', updated_at = ? WHERE webhook_id = ? AND user_id = ?"
        );
        $this->conn->bind($stmt, 'iii', [$now, $webhookId, $userId]);
        $this->conn->executeUpdate($stmt);

        if (!$requeue) {
            $stmt = $this->conn->prepareWrite(
                "UPDATE 202_ltv_webhook_deliveries
                 SET status = 'failed', last_status_code = NULL, last_response_body = ?, updated_at = ?
                 WHERE webhook_id = ? AND user_id = ? AND status = 'pending'"
            );
            $this->conn->bind($stmt, 'siii', [self::REVIVED_HELD_REASON, $now, $webhookId, $userId]);
            $held = $this->conn->executeUpdate($stmt);

            return ['revived' => true, 'requeued' => 0, 'attempts_reset' => 0, 'held' => $held];
        }

        $stmt = $this->conn->prepareWrite(
            "UPDATE 202_ltv_webhook_deliveries SET attempts = 0, updated_at = ?
             WHERE webhook_id = ? AND user_id = ? AND status = 'pending' AND attempts > 0"
        );
        $this->conn->bind($stmt, 'iii', [$now, $webhookId, $userId]);
        $reset = $this->conn->executeUpdate($stmt);

        $stmt = $this->conn->prepareWrite(
            "UPDATE 202_ltv_webhook_deliveries
             SET status = 'pending', attempts = 0, next_attempt_at = created_at, updated_at = ?
             WHERE webhook_id = ? AND user_id = ? AND status = 'failed' AND created_at >= ?"
        );
        $this->conn->bind($stmt, 'iiii', [
            $now,
            $webhookId,
            $userId,
            $now - WebhookDispatcher::MAX_AGE_SECONDS,
        ]);
        $requeued = $this->conn->executeUpdate($stmt);

        return ['revived' => true, 'requeued' => $requeued, 'attempts_reset' => $reset, 'held' => 0];
    }

    /**
     * Give a webhook a new secret (StandardWebhook::newSecret()), returned
     * once as create()'s is. For $overlapSeconds after $now every delivery
     * is also signed by the secret it replaces, a second v1 signature in
     * webhook-signature, so a receiver can switch to the new secret without
     * one delivery failing; 0 drops the old one at once. X-P202-Signature,
     * one signature only, is the new secret's from the start. A secret
     * rotated away within an earlier rotation's overlap stops at once.
     *
     * The Landing Page Optimizer's webhook (the one lpo_bridge_config names)
     * is refused: the Tracking202 service holds its secret and verifies with
     * it, and a pairing gives it a new one. A pairing record that cannot be
     * read refuses too, since whether it names this webhook cannot be told.
     * Another account's webhook, or none, is a RecordNotFoundException.
     *
     * @return array{secret: string, previous_secret_expires_at: ?int}
     * @throws LtvInputException naming overlap_hours, or webhook_id for the optimizer's webhook
     */
    public function rotateSecret(int $userId, int $webhookId, int $overlapSeconds, int $now): array
    {
        if ($overlapSeconds < 0 || $overlapSeconds > self::ROTATION_OVERLAP_MAX_SECONDS) {
            throw new LtvInputException(
                'overlap_hours',
                'The overlap is 0 to ' . intdiv(self::ROTATION_OVERLAP_MAX_SECONDS, 3600) . ' hours'
            );
        }

        return $this->conn->transaction(function () use ($userId, $webhookId, $overlapSeconds, $now): array {
            $lock = $this->conn->prepareWrite(
                'SELECT * FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ? FOR UPDATE'
            );
            $this->conn->bind($lock, 'ii', [$webhookId, $userId]);
            $row = $this->conn->fetchOne($lock);
            if ($row === null) {
                throw new RecordNotFoundException('Webhook not found');
            }
            self::refuseExtensionWebhook($row);

            $pairing = $this->pairingWebhookOf($userId, true);
            if ($pairing === false || $pairing === $webhookId) {
                throw new LtvInputException('webhook_id', $pairing === false
                    ? 'The Landing Page Optimizer pairing record cannot be read, so whether this webhook is the'
                        . ' optimizer\'s cannot be told; its secret was not rotated'
                    : 'This is the Landing Page Optimizer\'s webhook: the optimizer verifies its deliveries with'
                        . ' the secret the pairing gave it, so it is not rotated here. Disconnect the optimizer'
                        . ' and connect it again for a new one');
            }

            $secret = StandardWebhook::newSecret();
            $previous = $overlapSeconds > 0 ? (string) $row['webhook_secret'] : null;
            $until = $overlapSeconds > 0 ? $now + $overlapSeconds : null;
            $stmt = $this->conn->prepareWrite(
                'UPDATE 202_ltv_webhooks
                 SET webhook_secret = ?, previous_secret = ?, previous_secret_expires_at = ?, updated_at = ?
                 WHERE webhook_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'ssiiii', [$secret, $previous, $until, $now, $webhookId, $userId]);
            $this->conn->executeUpdate($stmt);

            return ['secret' => $secret, 'previous_secret_expires_at' => $until];
        });
    }

    /**
     * The webhook the account's Landing Page Optimizer pairing uses, which
     * rotateSecret() refuses: null when there is none, false when the
     * pairing record cannot be read. $write reads on the write connection,
     * for rotateSecret()'s transaction.
     */
    public function pairingWebhookOf(int $userId, bool $write = false): int|false|null
    {
        $sql = 'SELECT lpo_bridge_config FROM 202_users_pref WHERE user_id = ? LIMIT 1';
        $stmt = $write ? $this->conn->prepareWrite($sql) : $this->conn->prepareRead($sql);
        $this->conn->bind($stmt, 'i', [$userId]);
        $row = $this->conn->fetchOne($stmt);

        return self::pairingWebhookId((string) ($row['lpo_bridge_config'] ?? ''));
    }

    /**
     * The webhook id a stored lpo_bridge_config names: null when there is no
     * pairing record or it names none, false when it cannot be read.
     */
    private static function pairingWebhookId(string $bridgeConfig): int|false|null
    {
        if (trim($bridgeConfig) === '') {
            return null;
        }
        $state = json_decode($bridgeConfig, true);
        if (!is_array($state)) {
            return false;
        }
        if (!array_key_exists('webhook_id', $state) || $state['webhook_id'] === null) {
            return null;
        }
        $id = $state['webhook_id'];
        if (is_int($id)) {
            return $id;
        }
        if (is_string($id) && preg_match('/^[1-9][0-9]{0,9}$/D', $id) === 1) {
            return (int) $id;
        }

        return false;
    }

    /**
     * For each of the account's webhooks, how many deliveries revive() with
     * requeue would send: the failed ones it requeues and the pending ones it
     * leaves to be sent (queued since the webhook died, or waiting out a
     * retry), each queued within WebhookDispatcher::MAX_AGE_SECONDS.
     *
     * @return array<int, int> webhook id => count, only webhooks that have some
     */
    public function missedCounts(int $userId, int $now): array
    {
        $stmt = $this->conn->prepareRead(
            "SELECT webhook_id, COUNT(*) AS c FROM 202_ltv_webhook_deliveries
             WHERE user_id = ? AND status IN ('failed', 'pending') AND created_at >= ?
             GROUP BY webhook_id"
        );
        $this->conn->bind($stmt, 'ii', [$userId, $now - WebhookDispatcher::MAX_AGE_SECONDS]);
        $counts = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $counts[(int) $row['webhook_id']] = (int) $row['c'];
        }

        return $counts;
    }
}
