<?php

declare(strict_types=1);

namespace Prosper202\Ltv;

use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookRefused;
use Prosper202\Database\Connection;
use Prosper202\Delivery\Outbox;
use Prosper202\Delivery\ReceiverTurns;
use Prosper202\Delivery\RetryPolicy;
use Prosper202\Webhooks\StandardWebhook;
use RuntimeException;

/**
 * Outbound LTV webhooks: endpoint CRUD, SSRF validation, and their side of
 * the delivery queue (Delivery\Outbox, channel `webhook`), which
 * WebhookDispatcher sends.
 *
 * Enqueueing is a plain DB insert, made in the transaction of the write the
 * event is about; actual HTTP delivery happens ONLY in WebhookDispatcher,
 * which the cron runs — never inline in ingest or API writes.
 */
final class MysqlWebhookRepository
{
    /**
     * The events this install sends: every name an emitter passes
     * (LtvController, EventBridge::emit()/emitIfEnabled(),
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
        'alert.link_down',
        'alert.link_changed',
        'alert.test',
    ];

    /** The event sendTest() sends; none is queued, so no webhook subscribes to it. */
    public const TEST_EVENT = 'webhook.test';

    /** Max delivery attempts before a delivery is failed and the hook may die. */
    public const MAX_ATTEMPTS = RetryPolicy::MAX_ATTEMPTS;

    /** The ports a webhook URL may name, held at saving and at sending. */
    public const PORTS = [443, 8443];

    /** The last response of a delivery held for a dead webhook (holdDelivery()). */
    public const HELD_REASON = 'held: its webhook is dead, so it was not sent; reviving the webhook within 7 days'
        . ' of when this was queued sends it';

    /** The last response of a delivery held for a webhook its receiver said is gone (410). */
    public const OFF_REASON = 'held: its webhook is switched off, so it was not sent; reviving the webhook within 7 days'
        . ' of when this was queued sends it';

    /** The last response of a delivery held for an extension that is quarantined. */
    public const QUARANTINED_REASON = 'held: its extension is stopped, so it was not sent';

    /** The last response of a delivery a revival without requeue set aside (revive()). */
    public const REVIVED_HELD_REASON = 'held: its webhook was revived for new events only, so it was not sent';

    /** Why a webhook that is not active is off, and what to do, by its status. */
    private const OFF_BECAUSE = [
        'dead' => 'Stopped: its receiver kept failing for about three days or more. Fix the receiver, then revive the webhook.',
        'disabled' => 'Stopped: its receiver answered that the address is gone (410). If that was a mistake, revive the'
            . ' webhook once the address works.',
    ];

    /** The same of an extension's: `disabled` is its quarantine, `dead` its service failing or gone. */
    private const EXTENSION_OFF_BECAUSE = [
        'dead' => 'Stopped: the extension\'s service kept failing, or answered that the address is gone (410). Once it works,'
            . ' revive the webhook. Its events are held for 7 days, and reviving it sends them.',
        'disabled' => 'Stopped with its extension, which does not work with this Prosper202. Update it or turn it off in'
            . ' My Account › Extensions.',
    ];

    /** What list() and get() answer of a row; extension_id is null until 1.9.83's upgrade adds it. */
    private const SHOWN = ['webhook_id', 'webhook_url', 'subscribed_events', 'status', 'extension_id', 'created_at', 'updated_at'];

    /** How long rotateSecret() signs with the replaced secret too, unless told otherwise. */
    public const ROTATION_OVERLAP_DEFAULT_SECONDS = 86400;

    /** The longest overlap rotateSecret() takes: a week. */
    public const ROTATION_OVERLAP_MAX_SECONDS = 7 * 86400;

    /** How long revive() waits for a dispatcher run in flight to end. */
    public const REVIVE_LOCK_WAIT_SECONDS = 20;

    private readonly Outbox $outbox;

    public function __construct(private Connection $conn)
    {
        $this->outbox = new Outbox($conn);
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
     * Each with `status_reason`: why it is off, null while it is active;
     * and `extension_id`: the extension it was made for, null for one the
     * account made.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $userId): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT * FROM 202_ltv_webhooks WHERE user_id = ? ORDER BY webhook_id ASC'
        );
        $this->conn->bind($stmt, 'i', [$userId]);

        return array_map(self::shown(...), $this->conn->fetchAll($stmt));
    }

    /**
     * @param array<string, mixed> $row a 202_ltv_webhooks row read whole
     * @return array<string, mixed>
     */
    private static function shown(array $row): array
    {
        $shown = [];
        foreach (self::SHOWN as $column) {
            $shown[$column] = $row[$column] ?? null;
        }

        return $shown + ['status_reason' => self::offBecause((string) $row['status'], self::isExtensions($row))];
    }

    /**
     * Whether a webhook is an extension's own.
     *
     * @param array<string, mixed> $row a 202_ltv_webhooks row read whole; extension_id arrives with 1.9.83's upgrade
     */
    public static function isExtensions(array $row): bool
    {
        return ($row['extension_id'] ?? null) !== null;
    }

    /** Why a webhook of this status is sent nothing, and what to do; null for an active one. */
    public static function offBecause(string $status, bool $extensions = false): ?string
    {
        if ($extensions) {
            return self::EXTENSION_OFF_BECAUSE[$status] ?? null;
        }
        $because = self::OFF_BECAUSE[$status] ?? null;

        return $because === null ? null : $because . ' Its events are held for 7 days, and reviving it sends them.';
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
            'SELECT * FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ? LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$webhookId, $userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : self::shown($row);
    }

    /**
     * The endpoint's queued and past deliveries by status — the rows
     * delete() removes with it, counted with the same predicate.
     *
     * @return array<string, int> status => count (only statuses present)
     */
    public function deliveryCounts(int $userId, int $webhookId): array
    {
        $counts = [];
        foreach ([
            "SELECT status, COUNT(*) AS c FROM 202_outbox
             WHERE channel = 'webhook' AND endpoint_id = ? AND user_id = ? GROUP BY status ORDER BY status",
            'SELECT status, COUNT(*) AS c FROM 202_ltv_webhook_deliveries
             WHERE webhook_id = ? AND user_id = ? GROUP BY status ORDER BY status',
        ] as $sql) {
            $stmt = $this->conn->prepareRead($sql);
            $this->conn->bind($stmt, 'ii', [$webhookId, $userId]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $counts[(string) $row['status']] = ($counts[(string) $row['status']] ?? 0) + (int) $row['c'];
            }
        }

        ksort($counts);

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
     * @param array<string, mixed>|null $row a 202_ltv_webhooks row read whole
     */
    private static function refuseExtensionWebhook(?array $row): void
    {
        if ($row !== null && self::isExtensions($row)) {
            throw new LtvInputException('webhook_id', 'This webhook belongs to an extension. Turn the extension off, replace its'
                . ' credentials or uninstall it in My Account › Extensions or with p202 extension');
        }
    }

    /**
     * The webhook first, so no event is queued for it from here on, then its
     * deliveries, a few at a time by key: one statement over all of them would
     * hold the gaps other accounts' sales queue their events in until it
     * ended. What a failure in between leaves is never sent (duePending()
     * joins the webhook), so the delete is answered as done.
     */
    public function delete(int $userId, int $webhookId): void
    {
        $owner = $this->conn->prepareWrite('SELECT * FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ? LIMIT 1');
        $this->conn->bind($owner, 'ii', [$webhookId, $userId]);
        self::refuseExtensionWebhook($this->conn->fetchOne($owner));

        $stmt = $this->conn->prepareWrite(
            'DELETE FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ?'
        );
        $this->conn->bind($stmt, 'ii', [$webhookId, $userId]);
        if ($this->conn->executeUpdate($stmt) === 0) {
            // Typed so callers map exactly this to 404; DB failures throw
            // plain RuntimeException and must not read as "gone".
            throw new RecordNotFoundException('Webhook not found');
        }
        try {
            ReceiverTurns::forget($this->conn, Outbox::WEBHOOK, $userId, $webhookId);
            $this->outbox->deleteOf($userId, Outbox::WEBHOOK, $webhookId);
            (new OldWebhookQueue($this->conn))->deleteOf($userId, $webhookId);
        } catch (\Throwable $e) {
            error_log('webhook ' . $webhookId . ' was deleted, but not all of its deliveries: ' . $e->getMessage());
        }
    }

    /**
     * Queue one event for every webhook subscribed to it. Plain DB inserts —
     * the cron does the HTTP. The delivery of one that is dead or disabled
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
     * webhooks the alerts themselves would. Answers how many active webhooks
     * have it and how many dead or disabled ones: the delivery of one of
     * those is held, not sent (enqueue()), so an event only they have has
     * reached no one.
     *
     * With $incident, the event is one try at telling an incident, whose
     * payload names it in `incident`: a webhook that has a delivery naming it
     * is counted and not queued another, so a revival sends it once. One set
     * aside by a revival for new events only is queued again.
     *
     * @param non-empty-list<string> $subscribedToAny
     * @param array<string, mixed> $payload
     * @return array{active: int, held: int}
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
        $have = ['active' => 0, 'held' => 0];
        if ($webhooks === []) {
            return $have;
        }
        if ($incident !== null) {
            $payload['incident'] = $incident;
        }

        $now = time();
        $queueFor = [];
        foreach ($webhooks as $webhook) {
            $held = $webhook['status'] !== 'active';
            $have[$held ? 'held' : 'active']++;
            if ($incident === null || !$this->hasIncident((int) $webhook['webhook_id'], $held, $eventName, $incident, $now)) {
                $queueFor[] = $webhook;
            }
        }
        $this->queue($userId, $eventName, $queueFor, [$payload], $now);

        return $have;
    }

    /**
     * Whether a webhook has a delivery of the event about $incident: any, for
     * one that is not active; for an active one, one sent or still to be sent.
     * The old queue holds those the dispatcher has not taken from it yet.
     */
    private function hasIncident(int $webhookId, bool $held, string $eventName, string $incident, int $now): bool
    {
        $about = 'event_name = ? AND created_at >= ?' . ($held ? '' : " AND status <> 'failed'") . ' AND LOCATE(?, payload) > 0 LIMIT 1';
        foreach ([
            // First: a row leaves the old queue for the new one (OldWebhookQueue), never back.
            "SELECT 1 AS found FROM 202_ltv_webhook_deliveries WHERE webhook_id = ? AND $about",
            "SELECT 1 AS found FROM 202_outbox WHERE channel = 'webhook' AND endpoint_id = ? AND $about",
        ] as $sql) {
            try {
                $stmt = $this->conn->prepareRead($sql);
            } catch (\Throwable $e) {
                if (Outbox::isMissing($e)) {
                    continue;
                }
                throw $e;
            }
            $this->conn->bind($stmt, 'isis', [
                $webhookId,
                $eventName,
                $now - WebhookDispatcher::MAX_AGE_SECONDS,
                '"incident":' . json_encode($incident, JSON_THROW_ON_ERROR),
            ]);
            if ($this->conn->fetchOne($stmt) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Queue to the exact paired destination while its owning transaction holds the hook lock.
     *
     * @param array<string, mixed> $payload
     */
    public function enqueueTo(int $userId, int $webhookId, string $eventName, array $payload, ?int $now = null): void
    {
        self::assertEventName($eventName);
        $this->queue($userId, $eventName, [['webhook_id' => $webhookId]], [$payload], $now ?? time());
    }

    /**
     * enqueue() for a write the event is about, in its transaction: the event
     * is queued if and only if the write commits. One that cannot be queued
     * is logged and undone alone, since a broken webhook must not fail the
     * write; an error that took the transaction with it, a deadlock's above
     * all, is passed on (CLAUDE.md #34).
     *
     * @param array<string, mixed> $payload
     */
    public function enqueueBeside(int $userId, string $eventName, array $payload, ?int $excludeWebhookId = null): void
    {
        $this->beside($eventName, fn (): int => $this->enqueue($userId, $eventName, $payload, $excludeWebhookId));
    }

    /**
     * enqueueBeside()'s rule for an event whose payload is read as it is queued.
     * Outside a transaction there is no write to queue it with.
     *
     * @param callable(): mixed $queue
     */
    public function beside(string $eventName, callable $queue): void
    {
        $joined = $this->conn->inTransaction();
        try {
            $joined ? $this->conn->withSavepoint($queue) : $queue();
        } catch (\Throwable $e) {
            // A lock wait timeout undoes its own statement, and the savepoint rolled back to proves the rest
            // stands: the sale is kept. A server that ends the transaction with it leaves none to roll back to.
            if ($joined && (Connection::isMysqlError($e, 1213, 'Deadlock found') || $this->conn->isRollbackOnly())) {
                throw $e;
            }
            error_log('webhook event ' . $eventName . ' was not queued: ' . $e->getMessage());
        }
    }

    /**
     * One delivery per payload and webhook, each payload under one message
     * id for all of them.
     *
     * @param array<int, array<string, mixed>> $webhooks 202_ltv_webhooks rows, an extension's with its extension_id
     * @param list<array<string, mixed>> $payloads
     */
    private function queue(int $userId, string $eventName, array $webhooks, array $payloads, int $now): void
    {
        $rows = [];
        foreach ($payloads as $payload) {
            $messageId = StandardWebhook::newMessageId();
            $envelope = self::envelope($eventName, $payload, $now, $messageId);
            $body = json_encode($envelope, JSON_THROW_ON_ERROR);
            // The install hash is this install's name to the hosted services, which an extension is not one of.
            unset($envelope['data']['install']['install_hash']);
            $extensionBody = json_encode($envelope, JSON_THROW_ON_ERROR);
            foreach ($webhooks as $webhook) {
                $rows[] = ['endpoint_id' => (int) $webhook['webhook_id'], 'user_id' => $userId, 'event_name' => $eventName,
                    'message_id' => $messageId, 'payload' => self::isExtensions($webhook) ? $extensionBody : $body];
            }
        }
        try {
            $this->outbox->add(Outbox::WEBHOOK, $rows, $now);
        } catch (\Throwable $e) {
            if (!Outbox::isMissing($e)) {
                throw $e;
            }
            // Before the upgrade made the table: the dispatcher takes them from the old one after it.
            (new OldWebhookQueue($this->conn))->add($rows, $now);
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
     * One webhook.test event sent to a webhook now, whatever its status,
     * signed as its deliveries are. It is not queued, so no log, retry or
     * status changes. Null when the account has no such webhook; else
     * whether it was answered 2xx, the status, and the answer redacted.
     *
     * @return array{0: bool, 1: ?int, 2: string}|null
     */
    public function sendTest(int $userId, int $webhookId, DeliverySender $sender, int $now): ?array
    {
        $stmt = $this->conn->prepareWrite('SELECT webhook_url, webhook_secret, previous_secret, previous_secret_expires_at
             FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ?');
        $this->conn->bind($stmt, 'ii', [$webhookId, $userId]);
        $webhook = $this->conn->fetchOne($stmt);
        if ($webhook === null) {
            return null;
        }
        $messageId = StandardWebhook::newMessageId();
        [$ok, $status, $answer] = $sender->post($webhook + [
            'delivery_id' => 0,
            'event_name' => self::TEST_EVENT,
            'message_id' => $messageId,
            'payload' => json_encode(self::envelope(self::TEST_EVENT, ['test' => true], $now, $messageId), JSON_THROW_ON_ERROR),
        ]);

        return [$ok, $status, DeliveryReason::redactSafely($answer, (string) $webhook['webhook_secret'])];
    }

    /**
     * The webhook-id of a delivery: its message_id, the `id` its body was
     * queued with, the same on every attempt and for every webhook the event
     * went to. In the old queue (OldWebhookQueue) it is read from the body: a
     * delivery queued before 1.9.81 has none, and is named by its delivery
     * id (msg_ltv_<id>), which is as stable; so is one whose body cannot be
     * read, which is sent as it was queued.
     *
     * @param array<string, mixed> $delivery a duePending() row
     */
    public static function messageId(array $delivery): string
    {
        if (isset($delivery['message_id'])) {
            return (string) $delivery['message_id'];
        }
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
     * Outbox::INSERT_ROWS to a statement, where enqueue() per record made one lookup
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

        $this->queue($userId, $eventName, $webhooks, $payloads, time());

        return count($webhooks) * count($payloads);
    }

    /**
     * The account's webhooks subscribed to any of the names, or to every
     * event: a dead or disabled one's are held for its revival, except that
     * an extension's that is disabled is quarantined and is queued nothing.
     * Read on the write connection, where the caller's transaction and the
     * deliveries' inserts are: a replica lags both.
     *
     * @param non-empty-list<string> $subscribedToAny
     * @return list<array<string, mixed>>
     */
    private function subscribers(int $userId, array $subscribedToAny, bool $extensionsOnly = false): array
    {
        $stmt = $this->conn->prepareWrite(
            // Read whole: extension_id arrives with 1.9.83's upgrade.
            "SELECT * FROM 202_ltv_webhooks
             WHERE user_id = ?" . ($extensionsOnly ? ' AND extension_id IS NOT NULL' : '') . " AND (subscribed_events = ''"
            . str_repeat(' OR FIND_IN_SET(?, subscribed_events) > 0', count($subscribedToAny)) . ')'
        );
        $this->conn->bind($stmt, 'i' . str_repeat('s', count($subscribedToAny)), [$userId, ...$subscribedToAny]);

        return array_values(array_filter(
            $this->conn->fetchAll($stmt),
            static fn (array $hook): bool => !self::isExtensions($hook) || $hook['status'] !== 'disabled'
        ));
    }

    /**
     * One of the account's webhooks, if it subscribes to the event: whether
     * the paired Maxx webhook is queued what only it is sent. As in
     * subscribers(), its status is not asked, so a dead or disabled one's is
     * held for its revival. $lock keeps the row as read until the caller's
     * transaction ends.
     *
     * @return array<string, mixed>|null its webhook_id and webhook_url
     */
    public function subscriber(int $userId, int $webhookId, string $eventName, bool $lock = false): ?array
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT webhook_id, webhook_url FROM 202_ltv_webhooks
             WHERE user_id = ? AND webhook_id = ?
               AND (subscribed_events = '' OR FIND_IN_SET(?, subscribed_events) > 0)" . ($lock ? ' LOCK IN SHARE MODE' : '')
        );
        $this->conn->bind($stmt, 'iis', [$userId, $webhookId, $eventName]);

        return $this->conn->fetchOne($stmt);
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
             FROM 202_outbox
             WHERE channel = \'webhook\' AND endpoint_id = ? AND user_id = ?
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

    /** The states a delivery is in. */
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
                FROM 202_outbox
                WHERE channel = \'webhook\' AND endpoint_id = ? AND user_id = ?' . ($status !== null ? ' AND status = ?' : '') . '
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
     * Dispatch-side: each webhook with a delivery that is due at $now and not
     * too old to be sent, and since when its oldest was. One index lookup per
     * webhook, however many wait: none is due before it was queued, and the
     * order names the whole index, or MySQL reads every one of them.
     *
     * @return array<int, array{user_id: int, due: int}> by webhook id
     */
    public function waitingSince(int $now): array
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT w.webhook_id, w.user_id, (SELECT d.next_attempt_at FROM 202_outbox d FORCE INDEX (endpoint_due)
                 WHERE d.channel = 'webhook' AND d.endpoint_id = w.webhook_id AND d.user_id = w.user_id AND d.status = 'pending'
                   AND d.next_attempt_at >= ? ORDER BY d.channel, d.endpoint_id, d.status, d.next_attempt_at LIMIT 1) AS due
             FROM 202_ltv_webhooks w"
        );
        $this->conn->bind($stmt, 'i', [$now - WebhookDispatcher::MAX_AGE_SECONDS]);

        return ReceiverTurns::due($this->conn->fetchAll($stmt), 'webhook_id', $now);
    }

    /**
     * Dispatch-side: one webhook's waiting deliveries due at $now that no
     * worker holds (joined to it), oldest due first, after the pair
     * (next_attempt_at, delivery_id) of the last one read. One too old to be
     * sent is left to Outbox::expire(). A plain read: Outbox::claim() decides
     * who sends each one.
     *
     * @param array{int, int} $after
     * @return list<array<string, mixed>>
     */
    public function duePending(int $webhookId, int $now, array $after, int $limit): array
    {
        $oldest = $now - WebhookDispatcher::MAX_AGE_SECONDS;
        $stmt = $this->conn->prepareWrite(
            "SELECT d.delivery_id, d.delivery_id AS turn_id, d.endpoint_id AS webhook_id, d.user_id, d.event_name, d.message_id,
                    d.payload, d.attempts, d.next_attempt_at,
                    w.webhook_url, w.webhook_secret, w.previous_secret, w.previous_secret_expires_at,
                    w.status AS webhook_status
             FROM 202_outbox d FORCE INDEX (endpoint_due)
             JOIN 202_ltv_webhooks w ON w.webhook_id = d.endpoint_id AND w.user_id = d.user_id
             WHERE d.channel = 'webhook' AND d.endpoint_id = ? AND d.status = 'pending'
               AND d.next_attempt_at >= ? AND d.next_attempt_at <= ? AND (d.next_attempt_at > ? OR d.delivery_id > ?)
               AND d.lease_until <= ? AND (d.created_at >= ? OR d.replayed_at >= ?)
             ORDER BY d.next_attempt_at ASC, d.delivery_id ASC LIMIT ?"
        );
        $this->conn->bind($stmt, 'iiiiiiiii', [$webhookId, max($after[0], $oldest), $now, $after[0], $after[1], $now, $oldest, $oldest, $limit]);

        return $this->conn->fetchAll($stmt);
    }

    /**
     * Dispatch-side: how many of these webhooks' deliveries are due at $now,
     * counted in the index alone.
     *
     * @param non-empty-list<int> $webhookIds
     */
    public function dueOf(array $webhookIds, int $now): int
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT COUNT(*) AS c FROM 202_outbox
             WHERE channel = 'webhook' AND status = 'pending' AND next_attempt_at <= ?
               AND endpoint_id IN (" . implode(',', array_fill(0, count($webhookIds), '?')) . ')'
        );
        $this->conn->bind($stmt, 'i' . str_repeat('i', count($webhookIds)), [$now, ...$webhookIds]);

        return (int) ($this->conn->fetchOne($stmt)['c'] ?? 0);
    }

    /**
     * Dispatch-side: record one attempt's outcome under its claim. A failure
     * waits by RetryPolicy; the last one marks the webhook dead, as does
     * $gaveUp (it has failed without a break for long enough), and a 410 (the
     * receiver is gone) ends the delivery and switches the webhook off, so
     * the operator sees either. Reviving it (revive()) undoes both. An
     * extension's is dead on a 410 too: disabled is its quarantine, which
     * only its extension ends.
     *
     * @param array<string, mixed> $delivery a duePending() row
     */
    public function recordAttempt(
        array $delivery,
        int $lease,
        bool $success,
        ?int $statusCode,
        string $responseBody,
        ?int $retryAfter,
        bool $gaveUp,
        int $now
    ): void {
        $userId = (int) $delivery['user_id'];
        $deliveryId = (int) $delivery['delivery_id'];
        if ($success) {
            $this->outbox->delivered($userId, $deliveryId, $statusCode, $responseBody, $now);

            return;
        }
        $status = $this->outbox->tried($userId, $deliveryId, $lease, (int) $delivery['attempts'] + 1, $statusCode,
            $responseBody, $retryAfter, $now);
        if ($status === Outbox::FAILED || ($status !== null && $gaveUp)) {
            $webhookId = (int) $delivery['webhook_id'];
            $gone = $statusCode === RetryPolicy::GONE && $this->extensionOf($userId, $webhookId) === null;
            $this->outbox->write(
                "UPDATE 202_ltv_webhooks SET status = ?, updated_at = ?
                 WHERE webhook_id = ? AND user_id = ? AND status = 'active'",
                'siii',
                [$gone ? 'disabled' : 'dead', $now, $webhookId, $userId]
            );
        }
    }

    /** What a delivery held for a webhook that is disabled says. */
    public function offReason(int $userId, int $webhookId): string
    {
        return $this->extensionOf($userId, $webhookId) === null ? self::OFF_REASON : self::QUARANTINED_REASON;
    }

    /** The extension a webhook was made for, or null. */
    private function extensionOf(int $userId, int $webhookId): ?int
    {
        $stmt = $this->conn->prepareWrite('SELECT * FROM 202_ltv_webhooks WHERE webhook_id = ? AND user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'ii', [$webhookId, $userId]);
        $extension = $this->conn->fetchOne($stmt)['extension_id'] ?? null;

        return $extension === null ? null : (int) $extension;
    }

    /**
     * Dispatch-side: hold a claimed delivery whose webhook is not active:
     * failed, its attempts as they were, HELD_REASON or $off (offReason())
     * as its last response, never tried. The webhook is asked again in the same
     * statement, so one revived since the dispatcher read the delivery is
     * left waiting (false), and the dispatcher sends it.
     */
    public function holdDelivery(int $userId, int $deliveryId, int $lease, int $now, string $off = self::OFF_REASON): bool
    {
        return $this->outbox->write(
            "UPDATE 202_outbox d
             JOIN 202_ltv_webhooks w ON w.webhook_id = d.endpoint_id AND w.user_id = d.user_id
             SET d.last_response_body = IF(w.status = 'dead', ?, ?), d.status = 'failed', d.lease_until = 0,
                 d.last_status_code = NULL, d.updated_at = ?
             WHERE d.delivery_id = ? AND d.user_id = ? AND d.channel = 'webhook' AND d.status = 'pending'
               AND d.lease_until = ? AND w.status <> 'active'",
            'ssiiii',
            [self::HELD_REASON, $off, $now, $deliveryId, $userId, $lease]
        ) === 1;
    }

    /**
     * Make one of the account's webhooks that is not active (dead: a
     * delivery failed MAX_ATTEMPTS times; disabled: its receiver answered
     * 410) active again, keeping its id, URL and secret, so whatever was set
     * up with them (the Landing Page Optimizer's pairing) goes on as it was.
     *
     * With $requeue, every delivery of it that was not delivered and was
     * queued within WebhookDispatcher::MAX_AGE_SECONDS is sent: the failed
     * ones (the one that exhausted its attempts, the ones held while it was
     * dead) are pending again, attempts 0, due at their queueing, so the
     * dispatcher sends them oldest first with the pending ones, each under
     * its own delivery id (X-P202-Delivery). A pending one waiting out a
     * retry's backoff is due too, its attempts from 0, so the next failure
     * does not mark it dead again at once. A delivered one is never sent again; older ones stay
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
            function () use ($userId, $webhookId, $requeue, $now): array {
                (new OldWebhookQueue($this->conn))->takeAllOf($userId, $webhookId, $now);

                return $this->conn->transaction(
                    fn (): array => $this->reviveLocked($userId, $webhookId, $requeue, $now)
                );
            }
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
        ReceiverTurns::forget($this->conn, Outbox::WEBHOOK, $userId, $webhookId);

        if (!$requeue) {
            $held = 0;
            foreach ($this->unsentOf($userId, $webhookId, 'pending', 0) as $ids) {
                $stmt = $this->conn->prepareWrite(
                    "UPDATE 202_outbox
                     SET status = 'failed', lease_until = 0, last_status_code = NULL, last_response_body = ?, updated_at = ?
                     WHERE user_id = ? AND status = 'pending' AND delivery_id IN (" . self::marks($ids) . ')'
                );
                $this->conn->bind($stmt, 'sii' . str_repeat('i', count($ids)), [self::REVIVED_HELD_REASON, $now, $userId, ...$ids]);
                $held += $this->conn->executeUpdate($stmt);
            }

            return ['revived' => true, 'requeued' => 0, 'attempts_reset' => 0, 'held' => $held];
        }

        $reset = 0;
        foreach ($this->unsentOf($userId, $webhookId, 'pending', 0) as $ids) {
            $stmt = $this->conn->prepareWrite(
                "UPDATE 202_outbox SET attempts = 0, next_attempt_at = GREATEST(created_at, replayed_at), updated_at = ?
                 WHERE user_id = ? AND status = 'pending' AND attempts > 0 AND delivery_id IN (" . self::marks($ids) . ')'
            );
            $this->conn->bind($stmt, 'ii' . str_repeat('i', count($ids)), [$now, $userId, ...$ids]);
            $reset += $this->conn->executeUpdate($stmt);
        }

        $requeued = 0;
        foreach ($this->unsentOf($userId, $webhookId, 'failed', $now - WebhookDispatcher::MAX_AGE_SECONDS) as $ids) {
            $stmt = $this->conn->prepareWrite(
                "UPDATE 202_outbox
                 SET status = 'pending', attempts = 0, next_attempt_at = GREATEST(created_at, replayed_at), lease_until = 0, updated_at = ?
                 WHERE user_id = ? AND status = 'failed' AND delivery_id IN (" . self::marks($ids) . ')'
            );
            $this->conn->bind($stmt, 'ii' . str_repeat('i', count($ids)), [$now, $userId, ...$ids]);
            $requeued += $this->conn->executeUpdate($stmt);
        }

        return ['revived' => true, 'requeued' => $requeued, 'attempts_reset' => $reset, 'held' => 0];
    }

    /**
     * One webhook's deliveries in a status, queued or sent again since $since, read without
     * a lock and written by key, 500 at a time: a range written here would
     * hold the gap a conversion's own insert waits for.
     *
     * @return list<non-empty-list<int>>
     */
    private function unsentOf(int $userId, int $webhookId, string $status, int $since): array
    {
        $stmt = $this->conn->prepareWrite(
            "SELECT delivery_id FROM 202_outbox
             WHERE channel = 'webhook' AND endpoint_id = ? AND user_id = ? AND status = ? AND GREATEST(created_at, replayed_at) >= ?
             ORDER BY delivery_id"
        );
        $this->conn->bind($stmt, 'iisi', [$webhookId, $userId, $status, $since]);

        return array_chunk(array_map('intval', array_column($this->conn->fetchAll($stmt), 'delivery_id')), 500);
    }

    /** @param non-empty-list<mixed> $values */
    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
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
     * retry), each queued or sent again within WebhookDispatcher::MAX_AGE_SECONDS.
     *
     * @return array<int, int> webhook id => count, only webhooks that have some
     */
    public function missedCounts(int $userId, int $now): array
    {
        $counts = [];
        foreach ([
            "SELECT endpoint_id AS webhook_id, COUNT(*) AS c FROM 202_outbox
             WHERE channel = 'webhook' AND user_id = ? AND status IN ('failed', 'pending') AND GREATEST(created_at, replayed_at) >= ?
             GROUP BY endpoint_id",
            "SELECT webhook_id, COUNT(*) AS c FROM 202_ltv_webhook_deliveries
             WHERE user_id = ? AND status IN ('failed', 'pending') AND created_at >= ?
             GROUP BY webhook_id",
        ] as $sql) {
            $stmt = $this->conn->prepareRead($sql);
            $this->conn->bind($stmt, 'ii', [$userId, $now - WebhookDispatcher::MAX_AGE_SECONDS]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $id = (int) $row['webhook_id'];
                $counts[$id] = ($counts[$id] ?? 0) + (int) $row['c'];
            }
        }

        return $counts;
    }
}
