<?php

declare(strict_types=1);

namespace Prosper202\Destinations;

use Prosper202\Attribution\CountedAmount;
use Prosper202\Destinations\OpenAiStrategy\Qualifier;
use Prosper202\Destinations\OpenAiStrategy\StrategySettings;
use Prosper202\Click\AdClickIdColumns;
use Prosper202\Click\FirstVisit;
use Prosper202\Click\LatestVisit;
use Prosper202\Click\OpenAiBrowserRef;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\Ledger\MysqlConversionLedger;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Conversion\TrafficSourcePixels;
use Prosper202\DataEngine\IpAddressSql;
use Prosper202\Conversion\Ledger\ConsentWithheld;
use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;
use Prosper202\Database\Schema\TableRegistry;
use Prosper202\Identity\ConsentRefusal;
use Prosper202\Identity\RequestSignals;
use Prosper202\Identity\SignalType;
use Prosper202\Http\EuropeanVisitor;
use Prosper202\Http\PrivacySetting;
use Prosper202\Http\StoredVisitorIp;
use Prosper202\Notifications\NotificationOutbox;
use Prosper202\Report\AccountZone;

/**
 * The destinations' queue and delivery log (202_destination_deliveries).
 *
 * Queued as the traffic-source outbox is (NotificationOutbox): inside the
 * conversion's transaction, by its one writer, so a conversion and the
 * promise to send it commit together. Sent by the worker under the outbox's
 * rules: claimed by a compare-and-set on attempts, NotificationOutbox::
 * backoff() between tries and MAX_ATTEMPTS in all, a refusal failed at once,
 * no row claimed after the run's seconds, and a host that gave no answer
 * skipped for the rest of the run. The body is built at send time from the
 * ledger, so no secret and no identifier is ever stored in a row.
 *
 * Before a send (owner, 2026-11-04): a conversion whose click was guessed
 * (not named: MatchMethod::namesTheClick()) is withheld; so is every visitor under
 * privacy 'all', and a visitor who may be in the EEA or UK (EuropeanVisitor)
 * unless the setting is 'disabled' and the destination states both consent
 * signals granted. Withheld rows are never retried by the worker; the
 * operator can send one again (resend()), and it is checked again.
 *
 * A send that says to wait (SendResult::$waitUntil: a click too recent for
 * the platform, a destination not yet authorised) is not a try: the row
 * stays pending with its attempts unchanged until then.
 */
final class DestinationQueue
{
    public const KIND_CONVERSION = 'conversion';
    public const KIND_TEST = 'test';
    public const STATUSES = ['pending', 'sent', 'failed', 'withheld', 'cancelled'];
    /** The statuses a row can be sent again from. */
    public const RESENDABLE = ['failed', 'withheld'];
    /** Rows a bulk send-again takes are at most this old: no platform takes an older click. */
    public const RESEND_DAYS = 90;
    public const RESEND_BATCH = 5000;
    public const BACKFILL_BATCH = 5000;
    /** About how many rows the cron job sends a minute, for every account together (202-cronjobs/index.php). */
    public const SENT_A_MINUTE = 200;

    /** Why a conversion with no currency recorded is held back; releaseHeldForCurrency() finds its rows by it. */
    public const NO_CURRENCY = 'withheld: nothing recorded which currency this conversion\'s amount is in';
    /** What a conversion of a visitor who refused consent says, on every try, a send again included. */
    public const REFUSED = \Prosper202\Conversion\AdPlatformConsent::REFUSED;
    /** How a delivery the ChatGPT Ads optimization strategy held back starts its reason. */
    public const STRATEGY_HELD = 'withheld by the optimization strategy: ';
    /** The minutely cron's budget. */
    public const RUN_SECONDS = 15;
    /** How far back, and how many of the newest sales, a test fire's forecast checks (forecast()). */
    public const FORECAST_DAYS = 30;
    public const FORECAST_SAMPLE = 200;
    /** The longest page address a destination is given; a longer one is none, never cut into another page. */
    public const PAGE_URL_CHARS = 2048;
    /** Ranges filter_var() passes that hold no visitor a platform could match: shared, IETF-protocol, benchmarking. */
    private const NOT_A_VISITOR = [
        ['100.64.0.0', 10], ['192.0.0.0', 24], ['198.18.0.0', 15], ['224.0.0.0', 4],
        // IPv6 forms that carry an IPv4 address (NAT64, 6to4, Teredo), and multicast.
        ['64:ff9b::', 96], ['64:ff9b:1::', 48], ['2002::', 16], ['2001::', 32], ['ff00::', 8],
    ];

    private const OPENAI_SETTINGS_CHANGED = 'waiting to rebuild the event because the ChatGPT Ads delivery rules changed';

    private readonly DestinationStore $store;
    private ?bool $canRecordOpenAiReceipts = null;
    /** @var \Closure(string): bool */
    private \Closure $mayBeEuropean;
    /** @var array<int, string> */
    private array $zones = [];

    /** @param (callable(string): bool)|null $mayBeEuropean EuropeanVisitor::mayBe() by default */
    public function __construct(private readonly Connection $conn, ?DestinationStore $store = null, ?callable $mayBeEuropean = null)
    {
        $this->store = $store ?? new DestinationStore($conn);
        $this->mayBeEuropean = \Closure::fromCallable($mayBeEuropean ?? static fn (string $ip): bool => EuropeanVisitor::mayBe($ip));
    }

    /**
     * Queue a new conversion for each of the account's enabled destinations
     * that takes its campaign, in the caller's transaction. Before the
     * upgrade has made the table (code first, upgrade after) nothing is
     * queued; any other failure throws. record() runs this in a savepoint and
     * rethrows only a lock error or a rollback-only transaction: anything else
     * is logged and the conversion commits unqueued.
     */
    public function queueConversion(int $userId, int $convId, int $campaignId, int $now): int
    {
        try {
            $stmt = $this->conn->prepareWrite('SELECT destination_id, settings FROM `' . TableRegistry::DESTINATIONS . '` WHERE user_id = ? AND enabled = 1 AND deleted_at IS NULL');
        } catch (\Throwable $e) {
            if (Connection::isMysqlError($e, 1146, "doesn't exist")) {
                return 0;
            }
            throw $e;
        }
        $this->conn->bind($stmt, 'i', [$userId]);
        $queued = 0;
        foreach ($this->conn->fetchAll($stmt) as $row) {
            // Unreadable settings queue the row rather than fail the conversion; the worker says why it cannot send.
            $campaigns = json_decode((string) $row['settings'], true)['campaign_ids'] ?? [];
            if (is_array($campaigns) && $campaigns !== [] && !in_array($campaignId, $campaigns, true)) {
                continue;
            }
            $queued += $this->insert($userId, (int) $row['destination_id'], $convId, self::KIND_CONVERSION, 'pending', $now);
        }

        return $queued;
    }

    /**
     * Queue again the account's conversions held back for having no
     * currency recorded, once the owner has recorded one for them (Personal
     * settings): each is sent at the worker's next run under every rule a
     * new one is. One whose conversion still has none is held back again.
     * Returns how many were released.
     */
    public function releaseHeldForCurrency(int $userId, int $now): int
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . "` SET status = 'pending', attempts = 0, next_attempt_at = ?, last_error = NULL"
            . " WHERE user_id = ? AND kind = 'conversion' AND status = 'withheld' AND last_error = ?");
        $this->conn->bind($stmt, 'iis', [$now, $userId, self::NO_CURRENCY]);

        return $this->conn->executeUpdate($stmt);
    }

    /**
     * Send what is due, oldest first: at most $limit rows, none claimed after $seconds.
     *
     * @return array{sent: int, retrying: int, failed: int, withheld: int, cancelled: int}
     */
    public function sendDue(int $limit, int $seconds = self::RUN_SECONDS, ?int $now = null): array
    {
        $stopAt = microtime(true) + max(1, $seconds);
        $now ??= time();
        $out = ['sent' => 0, 'retrying' => 0, 'failed' => 0, 'withheld' => 0, 'cancelled' => 0];
        $unanswered = [];
        $waiting = [];
        $destinations = [];
        $after = 0;
        $tried = 0;
        while ($tried < $limit && microtime(true) < $stopAt) {
            // Paged by id, so rows passed over this run do not fill the next page (CLAUDE.md #37).
            try {
                // A switched-off destination's rows are not read at all: they wait, however many there are.
                $stmt = $this->conn->prepareWrite("SELECT q.delivery_id, q.user_id, q.destination_id, q.conv_id, q.attempts
                    FROM 202_destination_deliveries q
                    JOIN 202_destinations d ON d.destination_id = q.destination_id AND d.user_id = q.user_id AND d.enabled = 1 AND d.deleted_at IS NULL
                    JOIN 202_users u ON u.user_id = q.user_id AND u.user_active = 1 AND u.user_deleted = 0
                    WHERE q.status = 'pending' AND q.kind = 'conversion' AND q.next_attempt_at <= ? AND q.delivery_id > ? ORDER BY q.delivery_id LIMIT ?");
            } catch (\Throwable $e) {
                // Code deployed before the upgrade made the table: nothing is queued yet.
                if ($after === 0 && Connection::isMysqlError($e, 1146, "doesn't exist")) {
                    return $out;
                }
                throw $e;
            }
            $this->conn->bind($stmt, 'iii', [$now, $after, max(1, $limit)]);
            $rows = $this->conn->fetchAll($stmt);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $after = (int) $row['delivery_id'];
                if ($tried >= $limit || microtime(true) >= $stopAt) {
                    break 2;
                }
                $key = (int) $row['user_id'] . ':' . (int) $row['destination_id'];
                $destination = $destinations[$key] ?? null;
                if ($destination === null || (is_array($destination) && $destination['adapter'] instanceof OpenAiAdsDestination)) {
                    $destination = $destinations[$key] = $this->destination((int) $row['user_id'], (int) $row['destination_id']);
                }
                if ($destination === null) {
                    $this->finish($after, 'cancelled', null, 'the destination was deleted before this was sent', null, $now);
                    $out['cancelled']++;
                    continue;
                }
                if (is_array($destination) && (!$destination['enabled'] || isset($unanswered[$destination['host']]) || isset($waiting[$key]))) {
                    // Switched off, a host that did not answer, or a destination that waits for its operator: left for a later run.
                    continue;
                }
                $attempts = (int) $row['attempts'] + 1;
                $claim = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
                    . "` SET attempts = ?, next_attempt_at = ? WHERE delivery_id = ? AND status = 'pending' AND attempts = ?");
                $this->conn->bind($claim, 'iiii', [$attempts, $now + NotificationOutbox::backoff($attempts), $after, $attempts - 1]);
                if ($this->conn->executeUpdate($claim) !== 1) {
                    continue;
                }
                $tried++;
                $threw = is_string($destination);
                try {
                    // A destination that cannot be read says why on each of its rows, which end failed after their tries.
                    [$status, $result] = is_string($destination)
                        ? ['pending', new SendResult(false, true, null, 'not sent: ' . $destination)]
                        : $this->deliver($destination, (int) $row['conv_id'], $now);
                } catch (\JsonException | DestinationInputException $e) {
                    // This row's data, not the run's: it fails alone (CLAUDE.md #24).
                    [$status, $result] = ['failed', new SendResult(false, false, null, 'not sent: ' . $e->getMessage())];
                } catch (\Throwable $e) {
                    if (Connection::isRetryableLockError($e)) {
                        throw $e;
                    }
                    // Counted as a try, so a row that always throws ends failed rather than blocking the queue.
                    error_log('destinations: delivery ' . $after . ' could not be sent: ' . $e->getMessage());
                    $threw = true;
                    [$status, $result] = ['pending', new SendResult(false, true, null, 'not sent: ' . get_class($e) . ' while reading the conversion; tried again later')];
                }
                if (!$threw && $result->unanswered()) {
                    $unanswered[$destination['host']] = true;
                }
                if (!$threw && $status === 'pending' && $result->waitUntil !== null) {
                    $this->wait($after, $attempts - 1, $result, $result->waitUntil);
                    if ($result->destinationWaits) {
                        $waiting[$key] = true;
                        $this->waitDestination((int) $row['user_id'], (int) $row['destination_id'], $result->waitUntil);
                    }
                    $out['retrying']++;
                    continue;
                }
                if ($status === 'pending' && $attempts >= NotificationOutbox::MAX_ATTEMPTS) {
                    $status = 'failed';
                }
                $summary = $result?->summary;
                if (is_array($destination) && $destination['adapter'] instanceof OpenAiAdsDestination) {
                    $strategyDecided = str_starts_with($result?->reason ?? '', self::STRATEGY_HELD)
                        || (in_array($status, ['sent', 'failed'], true) && array_key_exists('goal', $summary ?? []));
                    $rateLimited = $result?->status === 429 && array_key_exists('goal', $summary ?? []);
                    if ($status === 'sent' || $strategyDecided || $rateLimited) {
                        // Remember the pixel and the terminal strategy decision
                        // even if the destination is later edited or disabled.
                        $receipt = ['pixel_id' => $destination['settings']['pixel_id']];
                        if ($strategyDecided) {
                            $receipt['strategy_decided'] = true;
                        }
                        $summary = $receipt + ($summary ?? []);
                        if (self::summaryJson($summary) === null) {
                            $summary = $receipt;
                        }
                    }
                }
                if (is_array($destination) && $destination['adapter'] instanceof OpenAiAdsDestination
                    && $summary !== null && $summary !== [] && $this->openAiReceiptsAvailable()) {
                    $record = function () use ($after, $status, $result, $summary, $now, $destination): void {
                        $this->retainOpenAiReceipts($after, (int) $destination['user_id'], $status, $summary, $result?->status);
                        $this->finish($after, $status, $result?->status, $result?->reason ?? '', $summary, $now);
                    };
                    if ($this->conn->inTransaction()) {
                        $this->conn->joinTransaction($record);
                    } else {
                        $this->conn->transaction($record);
                    }
                } else {
                    $this->finish($after, $status, $result?->status, $result?->reason ?? '', $summary, $now);
                }
                $out[$status === 'pending' ? 'retrying' : $status]++;
            }
        }
        foreach ($destinations as $destination) {
            if (is_string($destination)) {
                error_log('destinations: ' . $destination);
            }
        }

        return $out;
    }

    /**
     * Send a made-up conversion to the destination's validation endpoint now,
     * and log it. Null when the account has no such destination.
     */
    public function testFire(int $userId, int $destinationId, int $now): ?array
    {
        $destination = $this->destination($userId, $destinationId);
        if ($destination === null) {
            return null;
        }
        if (is_string($destination)) {
            throw new DestinationInputException('credentials', $destination . '; set the credentials again');
        }
        try {
            $result = $destination['adapter']->send(
                $destination['settings'],
                $destination['credentials'],
                ConversionFacts::sample($now, $this->currency($userId), $this->zone($userId)),
                true,
                $now
            );
        } catch (\JsonException $e) {
            $result = new SendResult(false, false, null, 'not sent: ' . $e->getMessage());
        }
        $id = $this->insertTest($userId, $destinationId, $result, $now);
        $answer = [
            'delivery_id' => $id,
            'valid' => $result->delivered,
            'status_code' => $result->status,
            'messages' => $result->messages,
            'reason' => $result->reason !== '' ? $result->reason : null,
            'sent' => $result->summary,
        ];
        if ($destination['adapter'] instanceof ConversionsApiDestination) {
            // A made-up conversion passing says nothing of the real ones: a Meta website event needs a browser
            // that a postback's sale never has, and the test fire supplies one.
            $answer['forecast'] = $this->forecast($destination, $now);
        }

        return $answer;
    }

    /**
     * What the destination's current settings would do with the account's
     * latest sales: the newest FORECAST_SAMPLE of the last FORECAST_DAYS
     * that it would be sent (paid, not replaced, a campaign it takes), each
     * put through every check a send makes, nothing sent. `sales` is how
     * many there are in all; `would_send`, `would_fail` and `withheld`
     * count the ones `checked`, and `reasons` names the commonest causes.
     * A sale is checked as if it were sent a minute after it was made, so
     * the platform's age limit does not fail an old one that went in time.
     * `would_send` means nothing here would refuse it; the platform's own
     * verdict comes only from a send.
     *
     * @param array<string, mixed> $destination
     * @return array{days: int, sales: int, checked: int, would_send: int, would_fail: int, withheld: int, reasons: list<array{status: string, reason: string, n: int}>}
     */
    public function forecast(array $destination, int $now): array
    {
        $adapter = $destination['adapter'];
        if (!$adapter instanceof ConversionsApiDestination) {
            throw new \LogicException('a forecast is made only for a conversions API destination');
        }
        $userId = (int) $destination['user_id'];
        $out = ['days' => self::FORECAST_DAYS, 'sales' => 0, 'checked' => 0, 'would_send' => 0, 'would_fail' => 0, 'withheld' => 0, 'reasons' => []];
        $campaigns = $destination['settings']['campaign_ids'] ?? [];
        if (!is_array($campaigns)) {
            return $out;
        }
        $campaigns = array_values(array_filter($campaigns, 'is_int'));
        $where = ' FROM 202_conversion_logs cl WHERE cl.user_id = ? AND cl.conv_time >= ? AND cl.deleted = 0 AND cl.superseded_by IS NULL
              AND cl.reverses_conv_id IS NULL AND cl.payable = 1 AND cl.click_payout >= 0'
            . ($campaigns === [] ? '' : ' AND cl.campaign_id IN (' . implode(',', array_fill(0, count($campaigns), '?')) . ')');
        $types = 'ii' . str_repeat('i', count($campaigns));
        $params = [$userId, $now - self::FORECAST_DAYS * 86400, ...$campaigns];
        $stmt = $this->conn->prepareRead('SELECT COUNT(*) AS n' . $where);
        $this->conn->bind($stmt, $types, $params);
        $out['sales'] = (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
        if ($out['sales'] === 0) {
            return $out;
        }
        $stmt = $this->conn->prepareRead('SELECT cl.conv_id' . $where . ' ORDER BY cl.conv_id DESC LIMIT ' . self::FORECAST_SAMPLE);
        $this->conn->bind($stmt, $types, $params);
        $reasons = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            try {
                $facts = $this->prepare($destination, (int) $row['conv_id']);
                [$status, $result] = $facts instanceof ConversionFacts
                    ? [null, $adapter->check($destination['settings'], $facts, $facts->convTime + 60)]
                    : $facts;
            } catch (\JsonException | DestinationInputException $e) {
                [$status, $result] = ['failed', new SendResult(false, false, null, 'not sent: ' . $e->getMessage())];
            }
            if ($status === 'cancelled') {
                continue;
            }
            $out['checked']++;
            if ($result->delivered) {
                $out['would_send']++;
                continue;
            }
            $status = ($status === 'withheld' || $result->withheld) ? 'withheld' : 'failed';
            $out[$status === 'withheld' ? 'withheld' : 'would_fail']++;
            $key = $status . "\0" . $result->reason;
            $reasons[$key] = ($reasons[$key] ?? 0) + 1;
        }
        arsort($reasons);
        foreach (array_slice($reasons, 0, 5, true) as $key => $n) {
            [$status, $reason] = explode("\0", (string) $key, 2);
            $out['reasons'][] = ['status' => $status, 'reason' => $reason, 'n' => $n];
        }

        return $out;
    }

    /**
     * What the ChatGPT Ads optimization strategy $strategy makes of
     * conversion $convId under $destination's other settings, nothing sent:
     * every check a send makes runs first (campaign, consent, privacy, the
     * click's id, the destination's scope), and the sale is judged as if its
     * wait were over, with the refunds recorded by then.
     *  - decided: it would go, as the goal or not (`decision`);
     *  - refunded: refunded in full by the end of its wait, so not sent;
     *  - not_sent: something other than the strategy holds it back (`reason`);
     *  - skip: not a sale this destination takes (deleted, replaced, another campaign).
     *
     * @param array<string, mixed> $destination a ChatGPT Ads destination
     * @param array<string, mixed> $strategy StrategySettings' shape
     * @return array{kind: string, decision?: OpenAiStrategy\Decision, reason?: string}
     */
    public function strategyLook(array $destination, int $convId, array $strategy): array
    {
        return $this->strategyLooks($destination, [$convId], $strategy)[$convId];
    }

    /**
     * strategyLook() for many sales, reading their rows and ledger facts in a
     * few statements and judging each by the same rules.
     *
     * @param array<string, mixed> $destination a ChatGPT Ads destination
     * @param list<int> $convIds
     * @param array<string, mixed> $strategy StrategySettings' shape
     * @return array<int, array{kind: string, decision?: OpenAiStrategy\Decision, reason?: string}> by conv_id
     */
    public function strategyLooks(array $destination, array $convIds, array $strategy): array
    {
        if (!$destination['adapter'] instanceof OpenAiAdsDestination) {
            throw new \LogicException('the optimization strategy is looked at only for a ChatGPT Ads destination');
        }
        // Every sale that fails a rule is looked at, whatever the destination does with it.
        $strategy['others'] = 'custom';
        $userId = (int) $destination['user_id'];
        // Read where a send reads: the primary, so a lagging replica's missing row is not a deleted one.
        $primary = new Connection($this->conn->writeConnection());
        $rows = [];
        foreach (array_chunk(array_values(array_unique($convIds)), 500) as $ids) {
            $stmt = $this->conn->prepareWrite(self::convFactsSql('cl.conv_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'));
            $this->conn->bind($stmt, str_repeat('i', count($ids)) . 'i', [...$ids, $userId]);
            foreach ($this->conn->fetchAll($stmt) as $row) {
                $rows[(int) $row['conv_id']] = $row;
            }
        }
        $qualifier = new Qualifier($primary);
        $hold = (int) $strategy['hold_days'];
        $asOf = [];
        foreach ($rows as $id => $row) {
            $asOf[$id] = (int) $row['conv_time'] + $hold * 86400;
        }
        $qualifier->prefetch($userId, array_values($rows), true, $asOf);
        $batch = new StrategyLookBatch($rows, $this->lookClicks($userId, $rows), PrivacySetting::forAccount($this->conn, $userId), $qualifier);
        $out = [];
        foreach ($convIds as $convId) {
            $out[$convId] ??= $this->lookOne($destination, $convId, $strategy, $batch);
        }

        return $out;
    }

    /**
     * What a look reads of each row's click, as TrafficSourcePixels::clickTokens()
     * reads it from the click's first visit: its traffic source account (0 when
     * not the account's) and its oppref; null when the account has no visit of
     * the click.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{ppc_account_id: int, tokens: array{oppref: string}}|null>
     */
    private function lookClicks(int $userId, array $rows): array
    {
        $clickIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['click_id'], $rows)));
        $first = [];
        foreach (array_chunk($clickIds, 500) as $ids) {
            $stmt = $this->conn->prepareWrite('SELECT c.click_id, pa.ppc_account_id FROM ' . FirstVisit::ofMany(count($ids)) . ' AS c'
                . ' LEFT JOIN 202_ppc_accounts AS pa ON (pa.ppc_account_id = c.ppc_account_id AND pa.user_id = c.user_id)');
            $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)) . 'i', [$userId, ...$ids, $userId]);
            foreach ($this->conn->fetchAll($stmt) as $visit) {
                $first[(int) $visit['click_id']] ??= (int) ($visit['ppc_account_id'] ?? 0);
            }
        }
        $ours = array_keys($first);
        $opprefs = AdClickIdColumns::opprefsOf($this->conn, $ours);
        $out = array_fill_keys($clickIds, null);
        foreach ($first as $id => $account) {
            $out[$id] = ['ppc_account_id' => $account, 'tokens' => ['oppref' => $opprefs[$id] ?? '']];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $destination
     * @param array<string, mixed> $strategy
     * @return array{kind: string, decision?: OpenAiStrategy\Decision, reason?: string}
     */
    private function lookOne(array $destination, int $convId, array $strategy, StrategyLookBatch $batch): array
    {
        try {
            $facts = $this->prepare($destination, $convId, null, $strategy, $batch);
        } catch (\JsonException | DestinationInputException $e) {
            return ['kind' => 'not_sent', 'reason' => 'not sent: ' . $e->getMessage()];
        }
        if ($facts instanceof ConversionFacts) {
            try {
                OpenAiAdsDestination::body($destination['settings'], $facts);
            } catch (DestinationInputException $e) {
                return ['kind' => 'not_sent', 'reason' => $e->getMessage()];
            }
            $held = OpenAiAdsDestination::outOfScope($destination['settings'], $facts);
            if ($held !== null) {
                return ['kind' => 'not_sent', 'reason' => $held];
            }
            if ($facts->strategy === null) {
                throw new \LogicException('a conversion put through the strategy came back without its decision');
            }

            return ['kind' => 'decided', 'decision' => $facts->strategy];
        }
        [$status, $result] = $facts;
        if ($status === 'cancelled') {
            return ['kind' => 'skip'];
        }
        if (str_starts_with($result->reason, self::STRATEGY_HELD)) {
            return ['kind' => 'refunded'];
        }

        return ['kind' => 'not_sent', 'reason' => $result->reason];
    }

    /**
     * A ChatGPT Ads destination of the account loaded as a send loads it, for
     * the strategy's reads; null when the account has no such destination.
     *
     * @return array<string, mixed>|null
     * @throws DestinationInputException when the destination is of another type or cannot be read
     */
    public function forStrategy(int $userId, int $destinationId): ?array
    {
        $d = $this->destination($userId, $destinationId);
        if ($d === null) {
            return null;
        }
        if (is_string($d)) {
            throw new DestinationInputException('destination', $d);
        }
        if (!$d['adapter'] instanceof OpenAiAdsDestination) {
            throw new DestinationInputException('destination', 'The optimization strategy is for a ChatGPT Ads destination; this one sends to ' . $d['type'] . '.');
        }

        return $d;
    }

    /**
     * Put rows that ended failed or withheld back in the queue with all their
     * tries: one ($deliveryId), or the destination's of $status made in the
     * last RESEND_DAYS, at most RESEND_BATCH a call. The send's checks run
     * again, so a row still held back is withheld again. Null when the
     * account has no such destination.
     *
     * @return array{queued: int, more: bool}|null
     */
    public function resend(int $userId, int $destinationId, ?int $deliveryId, string $status, int $now): ?array
    {
        if ($deliveryId === null && !in_array($status, self::RESENDABLE, true)) {
            throw new DestinationInputException('status', 'status must be one of: ' . implode(', ', self::RESENDABLE) . '.');
        }
        $destination = $this->store->get($userId, $destinationId);
        if ($destination === null) {
            return null;
        }
        if ($destination['type'] !== OpenAiAdsDestination::TYPE || !$this->openAiReceiptsAvailable()) {
            return $this->requeue($userId, $destinationId, $deliveryId, $status, $now);
        }

        // Pin the configured pixel on the primary while reopening only its
        // unsent decision. An edit to another pixel must retain the old one.
        $resend = function () use ($userId, $destinationId, $deliveryId, $status, $now): ?array {
            $read = $this->conn->prepareWrite(
                'SELECT settings FROM 202_destinations WHERE user_id = ? AND destination_id = ? AND deleted_at IS NULL FOR UPDATE'
            );
            $this->conn->bind($read, 'ii', [$userId, $destinationId]);
            $row = $this->conn->fetchOne($read);
            if ($row === null) {
                return null;
            }
            $pixel = json_decode((string) $row['settings'], true)['pixel_id'] ?? null;
            if (!is_string($pixel) || $pixel === '') {
                throw new DestinationInputException('settings.pixel_id', 'Save the ChatGPT Ads pixel ID before retrying this delivery.');
            }

            return $this->requeue($userId, $destinationId, $deliveryId, $status, $now, $pixel);
        };

        return $this->conn->inTransaction() ? $this->conn->joinTransaction($resend) : $this->conn->transaction($resend);
    }

    /** @return array{queued: int, more: bool} */
    private function requeue(int $userId, int $destinationId, ?int $deliveryId, string $status, int $now, ?string $pixel = null): array
    {
        $set = '';
        $guard = '';
        $types = 'i';
        $values = [$now];
        if ($pixel !== null) {
            // Reopen a decision for another eligible strategy only. Preserve
            // suppression even if its owner is edited or deleted before dispatch.
            $path = self::jsonPath(json_encode($pixel, JSON_THROW_ON_ERROR));
            $set = ", openai_strategy_receipts = IF(
                JSON_UNQUOTE(JSON_EXTRACT(openai_strategy_receipts, ?)) = 'false'
                OR (CAST(JSON_UNQUOTE(JSON_EXTRACT(summary, ?)) AS BINARY) = CAST(? AS BINARY)
                    AND JSON_UNQUOTE(JSON_EXTRACT(summary, ?)) = 'true'
                    AND JSON_EXTRACT(openai_strategy_receipts, ?) IS NULL),
                JSON_SET(COALESCE(openai_strategy_receipts, '{}'), ?, 'retry'), openai_strategy_receipts)";
            $guard = " AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(openai_strategy_receipts, ?)), 'false') <> 'true'";
            $types .= 'ssssss';
            array_push($values, $path, self::jsonPath('pixel_id'), $pixel, self::jsonPath('strategy_decided'), $path, $path);
        }
        $sql = 'UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . "` SET status = 'pending', attempts = 0, next_attempt_at = ?, last_status_code = NULL, last_error = NULL, sent_at = NULL$set
             WHERE user_id = ? AND destination_id = ? AND kind = 'conversion'$guard";
        $types .= 'ii';
        array_push($values, $userId, $destinationId);
        if ($pixel !== null) {
            $types .= 's';
            $values[] = $path;
        }
        if ($deliveryId !== null) {
            $stmt = $this->conn->prepareWrite($sql . " AND status IN ('failed', 'withheld') AND delivery_id = ?");
            $this->conn->bind($stmt, $types . 'i', [...$values, $deliveryId]);

            return ['queued' => $this->conn->executeUpdate($stmt), 'more' => false];
        }
        $stmt = $this->conn->prepareWrite($sql . ' AND status = ? AND created_at >= ? ORDER BY delivery_id LIMIT ' . self::RESEND_BATCH);
        $this->conn->bind($stmt, $types . 'si', [...$values, $status, $now - self::RESEND_DAYS * 86400]);
        $queued = $this->conn->executeUpdate($stmt);

        return ['queued' => $queued, 'more' => $queued === self::RESEND_BATCH];
    }

    /** Built in parts: a literal dollar-dot path reads as a script call to JqueryAndInlineStylesOnlyShrinkTest. */
    private static function jsonPath(string $key): string
    {
        return '$' . '.' . $key;
    }

    /**
     * Queue the paid conversions of the last $days that the destination has
     * no row for (recorded before it existed, or while it was off), oldest
     * first, at most BACKFILL_BATCH a call. Null when the account has no such
     * destination.
     *
     * @return array{queued: int, more: bool}|null
     */
    public function backfill(int $userId, int $destinationId, int $days, int $now): ?array
    {
        $destination = $this->store->get($userId, $destinationId);
        if ($destination === null) {
            return null;
        }
        $most = $this->store->type((string) $destination['type'])->backfillDays();
        if ($days < 1 || $days > $most) {
            throw new DestinationInputException('days', 'days must be 1 to ' . $most . ' for this destination: its platform takes nothing older.');
        }
        $campaigns = ((array) $destination['settings'])['campaign_ids'] ?? [];
        if (!is_array($campaigns)) {
            throw new DestinationInputException('settings.campaign_ids', 'This destination\'s campaign filter cannot be read; save its campaigns again.');
        }
        $campaigns = array_values(array_filter($campaigns, 'is_int'));
        $queued = 0;
        $after = 0;
        while ($queued < self::BACKFILL_BATCH) {
            // Read, then written by key: an INSERT ... SELECT would hold the ledger's rows while it ran (CLAUDE.md #36).
            $stmt = $this->conn->prepareWrite('SELECT cl.conv_id FROM 202_conversion_logs cl
                WHERE cl.user_id = ? AND cl.conv_time >= ? AND cl.conv_id > ? AND cl.deleted = 0 AND cl.superseded_by IS NULL
                  AND cl.reverses_conv_id IS NULL AND cl.payable = 1 AND cl.click_payout >= 0'
                . ($campaigns === [] ? '' : ' AND cl.campaign_id IN (' . implode(',', array_fill(0, count($campaigns), '?')) . ')') . '
                  AND NOT EXISTS (SELECT 1 FROM 202_destination_deliveries q
                      WHERE q.destination_id = ? AND q.conv_id = cl.conv_id AND q.kind = \'conversion\' AND q.user_id = cl.user_id)
                ORDER BY cl.conv_id LIMIT 500');
            $this->conn->bind($stmt, 'iii' . str_repeat('i', count($campaigns)) . 'i', [$userId, $now - $days * 86400, $after, ...$campaigns, $destinationId]);
            $rows = $this->conn->fetchAll($stmt);
            foreach ($rows as $row) {
                $after = (int) $row['conv_id'];
                $queued += $this->insert($userId, $destinationId, $after, self::KIND_CONVERSION, 'pending', $now);
            }
            if (count($rows) < 500) {
                return ['queued' => $queued, 'more' => false];
            }
        }

        return ['queued' => $queued, 'more' => true];
    }

    /**
     * What each destination's conversions came to since $since, and why the
     * failed and withheld ones were (the commonest reasons first), with how
     * many could be sent again (those of the last RESEND_DAYS).
     *
     * @param list<int> $destinationIds
     * `waiting` is every conversion still to be sent, whatever its age.
     *
     * @return array<int, array{counts: array<string, int>, reasons: list<array{status: string, reason: string, n: int}>, resendable: array<string, int>, waiting: int}>
     */
    public function health(int $userId, array $destinationIds, int $since, int $now): array
    {
        $out = [];
        foreach ($destinationIds as $id) {
            $out[$id] = ['counts' => array_fill_keys(self::STATUSES, 0), 'reasons' => [], 'resendable' => array_fill_keys(self::RESENDABLE, 0), 'waiting' => 0];
        }
        if ($out === []) {
            return [];
        }
        // Every key part named, so the index is read by range and the log's length does not matter.
        $in = implode(',', array_fill(0, count($out), '?'));
        $ids = array_keys($out);
        $where = ' FROM `' . TableRegistry::DESTINATION_DELIVERIES . "` WHERE user_id = ? AND destination_id IN ($in) AND kind = 'conversion' AND status IN (";
        $types = 'i' . str_repeat('i', count($ids)) . 'i';
        $all = "'" . implode("','", self::STATUSES) . "'";
        $stmt = $this->conn->prepareRead('SELECT destination_id, status, COUNT(*) AS n' . $where . $all . ') AND created_at >= ? GROUP BY destination_id, status');
        $this->conn->bind($stmt, $types, [$userId, ...$ids, $since]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(int) $row['destination_id']]['counts'][(string) $row['status']] = (int) $row['n'];
        }
        $stmt = $this->conn->prepareRead('SELECT destination_id, status, COUNT(*) AS n' . $where . "'failed','withheld') AND created_at >= ? GROUP BY destination_id, status");
        $this->conn->bind($stmt, $types, [$userId, ...$ids, $now - self::RESEND_DAYS * 86400]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(int) $row['destination_id']]['resendable'][(string) $row['status']] = (int) $row['n'];
        }
        $stmt = $this->conn->prepareRead('SELECT destination_id, COUNT(*) AS n' . $where . "'pending') GROUP BY destination_id");
        $this->conn->bind($stmt, substr($types, 0, -1), [$userId, ...$ids]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $out[(int) $row['destination_id']]['waiting'] = (int) $row['n'];
        }
        $stmt = $this->conn->prepareRead("SELECT destination_id, status, COALESCE(last_error, '') AS reason, COUNT(*) AS n" . $where
            . "'failed','withheld') AND created_at >= ? GROUP BY destination_id, status, reason ORDER BY n DESC, reason LIMIT 500");
        $this->conn->bind($stmt, $types, [$userId, ...$ids, $since]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $id = (int) $row['destination_id'];
            if (count($out[$id]['reasons']) < 5) {
                $out[$id]['reasons'][] = ['status' => (string) $row['status'], 'reason' => (string) $row['reason'], 'n' => (int) $row['n']];
            }
        }

        return $out;
    }

    /**
     * A page of a destination's log, newest first, each conversion with its
     * click; $limit + 1 rows when there are more. With a status, conversions
     * only (a test is listed in the unfiltered log).
     *
     * @return list<array<string, mixed>>
     */
    public function log(int $userId, int $destinationId, ?string $status, int $limit, int $offset): array
    {
        $select = 'SELECT q.delivery_id, q.conv_id, q.kind, q.status, q.attempts, q.last_status_code, q.last_error, q.created_at, cl.click_id
            FROM `' . TableRegistry::DESTINATION_DELIVERIES . '` q LEFT JOIN 202_conversion_logs cl ON cl.conv_id = q.conv_id AND cl.user_id = q.user_id
            WHERE q.user_id = ? AND q.destination_id = ?';
        if ($status === null) {
            $stmt = $this->conn->prepareRead($select . ' ORDER BY q.delivery_id DESC LIMIT ? OFFSET ?');
            $this->conn->bind($stmt, 'iiii', [$userId, $destinationId, $limit + 1, $offset]);
        } else {
            // In the order of user_destination_status, so a long log is not sorted to show a page.
            $stmt = $this->conn->prepareRead($select . " AND q.kind = 'conversion' AND q.status = ? ORDER BY q.created_at DESC, q.delivery_id DESC LIMIT ? OFFSET ?");
            $this->conn->bind($stmt, 'iisii', [$userId, $destinationId, $status, $limit + 1, $offset]);
        }

        return $this->conn->fetchAll($stmt);
    }

    /**
     * One conversion's send. Returns the row's next status and the send's
     * answer (null when nothing was sent).
     *
     * @param array<string, mixed> $destination
     * @return array{0: string, 1: SendResult|null}
     */
    private function deliver(array $destination, int $convId, int $now): array
    {
        $facts = $this->prepare($destination, $convId, $now);
        if (!$facts instanceof ConversionFacts) {
            return $facts;
        }
        return $this->dispatch($destination, $facts, $now);
    }

    /** @param array<string, mixed> $destination */
    private function dispatch(array $destination, ConversionFacts $facts, int $now): array
    {
        try {
            $result = $destination['adapter']->send($destination['settings'], $destination['credentials'], $facts, false, $now);
        } catch (DestinationConsentWithdrawn) {
            return ['withheld', new SendResult(false, false, null, self::REFUSED . ' on a visit or event of its click')];
        } catch (DestinationSaleChanged $changed) {
            return ['pending', new SendResult(
                false,
                false,
                null,
                $changed->getMessage() ?: 'waiting to rebuild the event because the sale changed before it was sent',
                waitUntil: $now + 1,
            )];
        }

        return [match (true) {
            $result->delivered => 'sent',
            $result->withheld => 'withheld',
            $result->retry || $result->waitUntil !== null => 'pending',
            default => 'failed',
        }, $result];
    }

    /**
     * What one conversion would be sent as, or the row's next status and why
     * it is not sent: every check a send makes before it reaches the
     * platform, reading only.
     *
     * $now is the send's time, which the ChatGPT Ads optimization strategy's
     * wait is measured against; null (a forecast, a preview) decides as if
     * the wait were over. $strategy puts the conversion through that
     * strategy whatever the destination's own says (a preview of settings
     * not yet saved).
     *
     * @param array<string, mixed> $destination
     * @param array<string, mixed>|null $strategy
     * @return ConversionFacts|array{0: string, 1: SendResult}
     */
    private function prepare(array $destination, int $convId, ?int $now = null, ?array $strategy = null, ?StrategyLookBatch $batch = null): ConversionFacts|array
    {
        $userId = $destination['user_id'];
        if ($batch !== null) {
            $conv = $batch->rows[$convId] ?? null;
        } else {
            // The primary, not a replica: a row a lagging replica lacks is not a deleted one.
            $stmt = $this->conn->prepareWrite(self::convFactsSql('cl.conv_id = ?') . ' LIMIT 1');
            $this->conn->bind($stmt, 'ii', [$convId, $userId]);
            $conv = $this->conn->fetchOne($stmt);
        }
        if ($conv === null || (int) $conv['deleted'] === 1) {
            return ['cancelled', new SendResult(false, false, null, 'the conversion was deleted before this was sent')];
        }
        if ($conv['superseded_by'] !== null) {
            return ['cancelled', new SendResult(false, false, null, 'the conversion was replaced by conversion ' . (int) $conv['superseded_by'] . ' before this was sent')];
        }
        $campaigns = $destination['settings']['campaign_ids'] ?? [];
        if (!is_array($campaigns)) {
            // A filter that is not a list is not read as "every campaign".
            return ['failed', new SendResult(false, false, null, 'not sent: destination ' . (int) $destination['destination_id'] . '\'s campaign filter cannot be read; save its campaigns again')];
        }
        $outsideCampaign = $campaigns !== [] && !in_array((int) $conv['campaign_id'], $campaigns, true);
        $openAiSend = $now !== null && $destination['adapter'] instanceof OpenAiAdsDestination;
        if ($outsideCampaign && !$openAiSend) {
            return ['cancelled', new SendResult(false, false, null, 'the conversion\'s campaign is not one this destination sends')];
        }
        // A visitor who refused consent is sent nothing: not the event, not
        // the click's ids, not the user data. Reports still count the sale.
        // The rule the traffic source pixels and postbacks ask too (AdPlatformConsent).
        $refused = ConsentWithheld::refusalOf($conv);
        if ($refused !== null) {
            return ['withheld', new SendResult(false, false, null, self::REFUSED . ' ' . $refused)];
        }
        $ip = (string) ($conv['ip_address'] ?? '');
        // Only a click the conversion named: a guess would teach the platform the wrong clicks.
        $method = MatchMethod::tryFrom((string) ($conv['match_method'] ?? '')) ?? MatchMethod::UNKNOWN;
        if (!$method->namesTheClick()) {
            return ['withheld', new SendResult(false, false, null, 'withheld: the click was found by ' . $method->label() . ', not named by the conversion')];
        }
        $setting = $batch !== null ? $batch->privacy : PrivacySetting::forAccount($this->conn, $userId);
        if ($setting === 'all') {
            return ['withheld', new SendResult(false, false, null, 'withheld: your privacy setting holds back every visitor')];
        }
        if (($this->mayBeEuropean)($ip)) {
            if ($setting !== 'disabled') {
                return ['withheld', new SendResult(false, false, null, 'withheld: your privacy setting holds back visitors who may be in Europe, and this click\'s address is not placed outside it')];
            }
            if (!$destination['adapter']->takesConsent()) {
                return ['withheld', new SendResult(false, false, null, 'withheld: the visitor may be in the EEA or UK, and this destination\'s platform has no field that states their consent to measurement')];
            }
            if (!self::consentGranted($destination['settings'])) {
                return ['withheld', new SendResult(false, false, null, 'withheld: the visitor may be in the EEA or UK, and this destination does not state consent granted (ad_user_data and ad_personalization)')];
            }
        }
        // The platform is told the currency the row recorded, never the
        // account's now; an amount whose currency nothing recorded is not sent.
        $currency = RowCurrency::read($conv['currency'] ?? null);
        if ($currency === RowCurrency::UNKNOWN) {
            return ['withheld', new SendResult(false, false, null, self::NO_CURRENCY)];
        }
        $clickId = (int) $conv['click_id'];
        $value = (string) $conv['click_payout'];
        $decision = null;
        $click = null;
        $recheckOpenAi = null;
        $requalify = null;
        if ($destination['adapter'] instanceof OpenAiAdsDestination) {
            if ($now === null) {
                $strategy ??= StrategySettings::inForce($destination['settings'], (int) $conv['conv_time']);
            } else {
                if (!$this->openAiReceiptsAvailable()) {
                    return ['pending', new SendResult(false, false, null,
                        'waiting for the database upgrade that keeps ChatGPT Ads pixel decisions', waitUntil: $now + 60)];
                }
                $click = TrafficSourcePixels::clickTokens($this->conn, $userId, $clickId, true);
                if ($click === null) {
                    return ['failed', new SendResult(false, false, null, 'not sent: the conversion\'s click ' . $clickId . ' is not found')];
                }
                $oppref = trim((string) ($click['tokens']['oppref'] ?? ''));
                $refusal = OpenAiAdsDestination::scopeRefusal($destination['settings'], $click['ppc_account_id'], $oppref);
                $select = fn (bool $lock = false): array => $this->openAiDeliverySelection(
                    $destination, $convId, (int) $conv['campaign_id'], (int) $conv['conv_time'], $click['ppc_account_id'], $oppref, $lock
                );
                $selection = $select();
                $prior = fn (bool $lock): bool => $this->priorOpenAiHandoff(
                    $userId, $clickId, $convId, $destination['settings']['pixel_id'], $lock
                );
                if (!$selection['current']) {
                    return ['pending', new SendResult(false, false, null, self::OPENAI_SETTINGS_CHANGED, waitUntil: $now + 1)];
                }
                if ($prior(false)) {
                    return ['cancelled', new SendResult(false, false, null,
                        'not sent: a previous version of this sale was already handed to the same ChatGPT Ads pixel')];
                }
                $owner = $selection['owner'];
                if ($selection['uncertain']) {
                    return ['failed', new SendResult(false, false, null,
                        'Unconfirmed ChatGPT Ads delivery. Restore the original pixel and strategy before retrying.')];
                }
                if ($owner !== null && ($owner['settled'] || $owner['id'] !== (int) $destination['destination_id'])) {
                    $ownerLabel = 'ChatGPT Ads destination ' . $owner['id'];
                    if ($owner['settled']) {
                        $why = $owner['sent'] ? ' already sent this sale to the shared pixel' : ' decided this sale for the shared pixel';
                        return ['cancelled', new SendResult(false, false, null, 'not sent: ' . $ownerLabel . $why)];
                    }
                    if ($owner['status'] === null) {
                        $this->insert($userId, $owner['id'], $convId, self::KIND_CONVERSION, 'pending', $now);
                    } elseif ($owner['resume_reason'] !== null) {
                        $this->resumeOpenAiDelivery($userId, $owner['id'], $convId, (string) $owner['status'], $owner['resume_reason'], $now);
                    }
                    if (!$outsideCampaign && $refusal === null) {
                        // Keep a runnable row if the governing strategy changes.
                        $recheckAt = max($now + 60, min($now + 3600, $owner['due']));
                        return ['pending', new SendResult(false, false, null,
                            'waiting for ' . $ownerLabel . ' to decide this sale for the shared pixel', waitUntil: $recheckAt)];
                    }
                }
                if ($outsideCampaign) {
                    return ['cancelled', new SendResult(false, false, null, 'the conversion\'s campaign is not one this destination sends')];
                }
                if ($refusal !== null) {
                    return ['withheld', new SendResult(false, false, null, $refusal)];
                }
                $strategy = $owner['strategy'] ?? null;
                $recheckOpenAi = function (?string $handoff) use (
                    $select, $selection, $destination, $convId, $prior, $userId, $clickId, $click, $setting, $ip
                ): void {
                    $this->checkOpenAiContext($userId, $clickId, $click, $setting, $ip);
                    if ($select(true) !== $selection || $prior(true)) {
                        throw new DestinationSaleChanged(self::OPENAI_SETTINGS_CHANGED);
                    }
                    if ($handoff !== null) {
                        $this->reserveOpenAiHandoff($destination, $convId, $handoff);
                    }
                };
            }
        } else {
            $strategy = null;
        }
        if ($strategy !== null) {
            $hold = (int) $strategy['hold_days'];
            $until = (int) $conv['conv_time'] + $hold * 86400;
            if ($now !== null && $now < $until) {
                return ['pending', new SendResult(false, false, null, 'waiting until ' . gmdate('Y-m-d H:i', $until) . ' UTC, the end of the optimization strategy\'s '
                    . $hold . '-day wait, before deciding whether this sale goes to ChatGPT Ads as the goal', waitUntil: $until)];
            }
            // A look back (no $now) judges the sale by what was known when its wait ended.
            // A worker must read margins and account currency from the same
            // primary as the ledger, including when a read replica is configured.
            $primary = new Connection($this->conn->writeConnection());
            $decision = ($batch !== null ? $batch->qualifier : new Qualifier($primary))->decide($userId, $destination['settings'], $strategy, $conv, true, $now === null ? $until : null);
            if (!$decision->send) {
                $sendsOthers = ($strategy['others'] ?? 'custom') === 'custom';
                $why = match (true) {
                    $decision->reasons === [] => 'it is no longer a paid sale',
                    $sendsOthers => 'refunded in full before it was sent, so there is no sale to report',
                    default => $decision->words() . ', and sales that do not qualify are not sent (optimize.others is withhold)',
                };

                return ['withheld', new SendResult(false, false, null, self::STRATEGY_HELD . $why)];
            }
            $value = $decision->net;
            if ($now !== null) {
                $settings = $destination['settings'];
                $campaignId = (int) $conv['campaign_id'];
                $customer = (int) ($conv['customer_id'] ?? 0);
                $requalify = static function (array $sale) use ($primary, $userId, $settings, $strategy, $decision, $campaignId, $customer): bool {
                    // A merge can leave the goal unchanged but invalidate the
                    // customer identifier and hashes in the prepared request.
                    if ((int) $sale['campaign_id'] !== $campaignId || (int) $sale['customer_id'] !== $customer) {
                        return false;
                    }
                    // A customer merge or a new margin can change the event
                    // without changing the ledger balance. Do not reuse caches.
                    $fresh = (new Qualifier($primary))->decide($userId, $settings, $strategy, $sale, true);
                    return $fresh->send && $fresh->goal === $decision->goal
                        && $fresh->amount === $decision->amount && $fresh->net === $decision->net;
                };
            }
        }
        if ($destination['adapter'] instanceof ConversionsApiDestination) {
            // These platforms take one event a sale and no adjustment: the
            // value goes once, net of what is known when it goes.
            $sent = $this->replacedAndSent((int) $destination['destination_id'], $userId, $clickId, $convId);
            if ($sent !== null) {
                return ['withheld', new SendResult(false, false, null, 'withheld: it replaces conversion ' . $sent
                    . ', which was already sent to ' . $destination['adapter']->platform() . ' under the same event id; '
                    . $destination['adapter']->platform() . ' cannot change a sent event\'s value, and a second event under that id would be counted again once its duplicate window has passed')];
            }
            if ((int) $conv['payable'] !== 1) {
                return ['withheld', new SendResult(false, false, null, 'withheld: the conversion is no longer a paid sale')];
            }
            $net = CountedAmount::of($this->conn, $conv, true);
            if ($net === null) {
                return ['withheld', new SendResult(false, false, null, 'withheld: refunded in full before it was sent, so there is no sale to report')];
            }
            $value = Amount::fromUnits($net);
        }
        $click ??= $batch !== null ? ($batch->clicks[$clickId] ?? null) : TrafficSourcePixels::clickTokens($this->conn, $userId, $clickId, true);
        if ($click === null) {
            return ['failed', new SendResult(false, false, null, 'not sent: the conversion\'s click ' . $clickId . ' is not found')];
        }
        $tokens = $click['tokens'];
        if ($batch !== null) {
            // A look judges the sale and the destination's scope; it builds none of the request's identifiers.
            return new ConversionFacts(
                $convId,
                $clickId,
                (int) $conv['campaign_id'],
                (int) $conv['conv_time'],
                $value,
                $currency,
                '',
                $tokens,
                pageUrl: self::pageUrl($conv['landing_url'] ?? null) ?? self::pageUrl($conv['outbound_url'] ?? null),
                ppcAccountId: $click['ppc_account_id'],
                strategy: $decision,
            );
        }
        // The first visit's, as the click's ids are: when the platform saw the click.
        $visit = $this->conn->prepareWrite('SELECT c.click_time FROM ' . FirstVisit::of('?') . ' AS c WHERE c.user_id = ?');
        $this->conn->bind($visit, 'ii', [$clickId, $userId]);
        $clickTime = $this->conn->fetchOne($visit)['click_time'] ?? null;
        $userData = self::sendsUserData($destination['settings']);
        [$customerId, $emails, $phones] = $userData
            ? $this->customer(
                $destination['adapter'],
                $destination['settings'],
                (int) ($conv['customer_id'] ?? 0),
                $userId
            )
            : [null, [], []];
        // The visitor's address and browser go under one rule: user data on, the campaign capturing identity, a browser signal with the latest visit.
        $identified = $userData && self::visitorMayBeIdentified($conv) && $this->latestVisitSignalled($clickId, $userId);
        $ownTransactionId = isset($conv['transaction_id']) ? (string) $conv['transaction_id'] : null;
        $eventId = DestinationEventId::of($this->conn, $userId, $clickId, $convId, $ownTransactionId);
        if ($destination['adapter'] instanceof ConversionsApiDestination) {
            $earlier = $this->sentUnderEventId((int) $destination['destination_id'], $userId, $clickId, $convId, $eventId);
            if ($earlier !== null) {
                return ['withheld', new SendResult(false, false, null, 'withheld: conversion ' . $earlier . ' of the same click was already sent to '
                    . $destination['adapter']->platform() . ' under event id ' . $eventId . '; a second event under that id would be counted again once its duplicate window has passed')];
            }
        }

        $ipSetting = VisitorIp::setting($destination['settings']);
        $address = $identified ? VisitorIp::apply(self::visitorAddress($ip), $ipSetting) : null;

        return new ConversionFacts(
            $convId,
            $clickId,
            (int) $conv['campaign_id'],
            (int) $conv['conv_time'],
            $value,
            $currency,
            $eventId,
            $tokens,
            $customerId,
            $emails,
            $phones,
            $this->zone($userId),
            $clickTime === null ? null : (int) $clickTime,
            $address,
            // Only the conversions APIs read it; a request that was not the visitor's browser has none.
            $identified && $destination['adapter'] instanceof ConversionsApiDestination
                ? VisitorUserAgent::of($conv['source'] ?? null, $conv['pixel_type'] ?? null, $conv['user_agent'] ?? null) : null,
            self::pageUrl($conv['landing_url'] ?? null) ?? self::pageUrl($conv['outbound_url'] ?? null),
            $click['ppc_account_id'],
            $eventId !== DestinationEventId::from($ownTransactionId, $convId),
            $userData && $destination['adapter'] instanceof OpenAiAdsDestination && self::visitorMayBeIdentified($conv)
                ? (OpenAiBrowserRef::of($this->conn, $clickId) ?: null) : null,
            $address !== null && $ipSetting === VisitorIp::TRUNCATED,
            beforeTransport: function (?string $handoff = null) use ($recheckOpenAi, $requalify, $userId, $clickId, $convId, $destination, $decision, $value, $currency): void {
                $this->assertReadyForDispatch(
                    $userId,
                    $clickId,
                    $convId,
                    $destination['adapter'] instanceof ConversionsApiDestination || $decision !== null ? $value : null,
                    $currency,
                    $requalify,
                    $recheckOpenAi === null ? null : static fn () => $recheckOpenAi($handoff),
                );
            },
            strategy: $decision,
        );
    }

    /**
     * The conversion row prepare() reads, for the conversions $where names
     * (its one placeholder list first, then the account). 202_clicks_advance
     * and 202_clicks_site are one row per click, written by its latest visit.
     */
    private static function convFactsSql(string $where): string
    {
        return 'SELECT cl.conv_id, cl.click_id, cl.campaign_id, cl.conv_time, cl.click_payout, cl.payable, cl.reverses_conv_id, cl.superseded_reason, cl.transaction_id, cl.deleted, cl.superseded_by, cl.customer_id, cl.match_method, cl.currency, cl.user_agent, cl.source, cl.pixel_type, '
            . ConsentWithheld::partsSql() . ', '
            . IpAddressSql::address('ip', 'ip6') . ' AS ip_address, landing.site_url_address AS landing_url, outbound.site_url_address AS outbound_url,
                   ac.aff_campaign_id AS campaign_found, ac.identity_signals
            FROM 202_conversion_logs cl LEFT JOIN 202_clicks_advance ca ON ca.click_id = cl.click_id LEFT JOIN 202_ips ip ON ip.ip_id = ca.ip_id'
            . IpAddressSql::join('ip', 'ip6') . '
            LEFT JOIN 202_aff_campaigns ac ON ac.aff_campaign_id = cl.campaign_id AND ac.user_id = cl.user_id
            LEFT JOIN 202_clicks_site cs ON cs.click_id = cl.click_id
            LEFT JOIN 202_site_urls landing ON landing.site_url_id = cs.click_landing_site_url_id AND cs.click_landing_site_url_id > 0
            LEFT JOIN 202_site_urls outbound ON outbound.site_url_id = cs.click_outbound_site_url_id AND cs.click_outbound_site_url_id > 0
            WHERE ' . $where . ' AND cl.user_id = ?';
    }

    /**
     * Resolve one in-force strategy per account, pixel and conversion, even
     * when some of its delivery rows have already been tried or withheld.
     * The longest hold wins. The oldest destination wins a tie. When the
     * pixel already got this conversion, nothing else is sent to it.
     *
     * @param array<string, mixed> $destination
     * @return array{current: bool, uncertain: bool, owner: array{id: int, strategy: ?array<string, mixed>, status: ?string,
     *     due: int, settled: bool, sent: bool, resume_reason: ?string}|null}
     */
    private function openAiDeliverySelection(
        array $destination,
        int $convId,
        int $campaignId,
        int $convTime,
        int $sourceId,
        string $oppref,
        bool $lock
    ): array {
        $stmt = $this->conn->prepareWrite(
            "SELECT d.destination_id, d.settings, d.enabled, d.deleted_at,
                    q.status, q.summary, q.next_attempt_at, q.last_error, q.openai_strategy_receipts
             FROM 202_destinations d
             LEFT JOIN 202_destination_deliveries q ON q.destination_id = d.destination_id AND q.user_id = d.user_id
                AND q.conv_id = ? AND q.kind = 'conversion'
             WHERE d.user_id = ? AND d.type = ?
               AND ((d.enabled = 1 AND d.deleted_at IS NULL) OR q.delivery_id IS NOT NULL)
             ORDER BY d.destination_id" . ($lock ? ' FOR UPDATE' : '')
        );
        $this->conn->bind($stmt, 'iis', [$convId, (int) $destination['user_id'], OpenAiAdsDestination::TYPE]);
        $pixelId = $destination['settings']['pixel_id'] ?? '';
        $current = false;
        $owner = null;
        $sent = null;
        $priorDecision = null;
        $retry = null;
        $handoff = null;
        $moved = false;
        $currentId = (int) $destination['destination_id'];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $settings = json_decode((string) $row['settings'], true);
            $id = (int) $row['destination_id'];
            $status = $row['status'];
            $summary = json_decode((string) $row['summary'], true);
            $receiptPixel = $summary['pixel_id'] ?? null;
            $receipts = self::openAiReceipts($row['openai_strategy_receipts']);
            $receipt = $receipts[$pixelId] ?? null;
            if ($receipt === true || ($status === 'sent' && ($receiptPixel ?? $settings['pixel_id'] ?? null) === $pixelId)) {
                $sent ??= $id;
            }
            if ($receipt === 'retry') {
                $retry ??= $id;
            } elseif (is_string($receipt)) {
                $handoff ??= $id;
            } elseif ($receipt !== null || ($receiptPixel === $pixelId && self::isOpenAiStrategyReceipt($summary, $status))) {
                $priorDecision ??= $id;
            }
            if ($id === $currentId) {
                foreach ($receipts as $pixel => $state) {
                    if ((string) $pixel !== $pixelId && is_string($state) && $state !== 'retry') {
                        $moved = true;
                    }
                }
            }
            if ((int) $row['enabled'] !== 1 || $row['deleted_at'] !== null) {
                continue;
            }
            if (!is_array($settings) || !is_string($settings['pixel_id'] ?? null) || $settings['pixel_id'] === '') {
                throw new DestinationInputException('settings.pixel_id', 'ChatGPT Ads destination ' . $id
                    . '\'s pixel settings cannot be read; save the destination again.');
            }
            if ($id === (int) $destination['destination_id']) {
                $current = $settings === $destination['settings'];
            }
            if ($settings['pixel_id'] !== $pixelId
                || ($receiptPixel !== null && $receiptPixel !== $pixelId && in_array($status, ['sent', 'withheld', 'failed'], true))) {
                // A terminal delivery for another pixel cannot own a new send.
                continue;
            }
            $optimize = $settings['optimize'] ?? null;
            if ($optimize === null || (is_array($optimize) && ($optimize['enabled'] ?? null) === false)) {
                continue;
            }
            if (!is_array($optimize) || ($optimize['enabled'] ?? null) !== true
                || !is_int($optimize['since'] ?? null) || $optimize['since'] <= 0) {
                throw new DestinationInputException('settings.optimize', 'ChatGPT Ads destination ' . $id
                    . '\'s optimization strategy cannot be read; save the strategy again.');
            }
            $strategy = StrategySettings::inForce($settings, $convTime);
            if ($strategy === null) {
                continue;
            }
            $campaigns = $settings['campaign_ids'] ?? [];
            if (!is_array($campaigns) || !array_is_list($campaigns)
                || array_filter($campaigns, 'is_int') !== $campaigns) {
                throw new DestinationInputException('settings.campaign_ids', 'ChatGPT Ads destination ' . $id
                    . '\'s campaign scope cannot be read; save the destination again.');
            }
            if ($campaigns !== [] && !in_array($campaignId, $campaigns, true)) {
                continue;
            }
            $scope = $settings['scope'] ?? 'oppref';
            if (!in_array($scope, OpenAiAdsDestination::SCOPES, true)
                || ($scope === 'source' && (!is_int($settings['ppc_account_id'] ?? null) || $settings['ppc_account_id'] <= 0))) {
                throw new DestinationInputException('settings.scope', 'ChatGPT Ads destination ' . $id
                    . '\'s click scope cannot be read; save the destination again.');
            }
            if (OpenAiAdsDestination::scopeRefusal($settings, $sourceId, $oppref) !== null) {
                continue;
            }
            $hold = $strategy['hold_days'];
            if (!is_int($hold) || $hold < 0 || $hold > StrategySettings::MAX_HOLD_DAYS) {
                throw new DestinationInputException('settings.optimize.hold_days', 'ChatGPT Ads destination ' . $id
                    . '\'s strategy wait cannot be read; save the strategy again.');
            }
            if ($owner === null || $hold > $owner['strategy']['hold_days']) {
                $reason = (string) ($row['last_error'] ?? '');
                $campaignExcluded = $reason === "the conversion's campaign is not one this destination sends";
                $yielded = str_starts_with($reason, 'not sent: ChatGPT Ads destination ')
                    && (str_ends_with($reason, ' decides this sale for the shared pixel')
                        || str_ends_with($reason, ' decided this sale for the shared pixel'));
                $scopeExcluded = in_array($reason, [OpenAiAdsDestination::SOURCE_SCOPE_REFUSAL, OpenAiAdsDestination::OPPREF_SCOPE_REFUSAL], true);
                $canResume = ($status === 'cancelled' && ($campaignExcluded || $yielded))
                    || ($status === 'withheld' && $scopeExcluded);
                $owner = [
                    'id' => $id, 'strategy' => $strategy, 'status' => $status, 'due' => (int) $row['next_attempt_at'],
                    'settled' => $status !== null && $status !== 'pending' && !$canResume,
                    'sent' => $status === 'sent', 'resume_reason' => $canResume ? $reason : null,
                ];
            }
        }

        // Reopening allows a strategy to take over, never an ordinary row.
        // Only the original owner may retry an unconfirmed transport.
        $uncertain = $moved || ($handoff === $currentId && ($owner['id'] ?? null) !== $currentId);
        if ($handoff !== null && $handoff !== $currentId && $handoff !== ($owner['id'] ?? null)) {
            $priorDecision = $handoff;
        } elseif ($owner === null) {
            $priorDecision ??= $retry;
        }
        if ($priorDecision !== null || ($owner !== null && $sent !== null)) {
            $owner = [
                'id' => $sent ?? $priorDecision, 'strategy' => null, 'status' => null, 'due' => 0,
                'settled' => true, 'sent' => $sent !== null, 'resume_reason' => null,
            ];
        }

        return ['current' => $current, 'uncertain' => $uncertain, 'owner' => $owner];
    }

    /**
     * Recheck the account and visit used to prepare the event while the
     * ledger holds the click. A changed visit also invalidates the regional
     * privacy decision and any visitor data derived from it.
     *
     * @param array<string, mixed> $click
     */
    private function checkOpenAiContext(int $userId, int $clickId, array $click, string $setting, string $ip): void
    {
        $stmt = $this->conn->prepareWrite('SELECT user_id FROM 202_users
            WHERE user_id = ? AND user_active = 1 AND user_deleted = 0 LOCK IN SHARE MODE');
        $this->conn->bind($stmt, 'i', [$userId]);
        if ($this->conn->fetchOne($stmt) === null
            || PrivacySetting::forAccountOrFail($this->conn, $userId, true) !== $setting) {
            throw new DestinationSaleChanged('waiting to check the current account and privacy settings');
        }
        $stmt = $this->conn->prepareWrite('SELECT ' . IpAddressSql::address('ip', 'ip6') . ' AS ip_address
            FROM 202_clicks_advance ca LEFT JOIN 202_ips ip ON ip.ip_id = ca.ip_id'
            . IpAddressSql::join('ip', 'ip6') . ' WHERE ca.click_id = ? LOCK IN SHARE MODE');
        $this->conn->bind($stmt, 'i', [$clickId]);
        $address = (string) ($this->conn->fetchOne($stmt)['ip_address'] ?? '');
        $current = TrafficSourcePixels::clickTokens($this->conn, $userId, $clickId, true);
        if ($address !== $ip || $current === null || $current['ppc_account_id'] !== $click['ppc_account_id']
            || $current['tokens']['oppref'] !== $click['tokens']['oppref']) {
            throw new DestinationSaleChanged(self::OPENAI_SETTINGS_CHANGED);
        }
    }

    /**
     * DestinationEventId names the entire replacement chain after its
     * earliest sale. The ledger points all predecessors at the winner.
     * Even a moved or disabled sibling can own that event on this pixel.
     */
    private function priorOpenAiHandoff(int $userId, int $clickId, int $convId, string $pixel, bool $lock): bool
    {
        $stmt = $this->conn->prepareWrite("SELECT q.status, q.summary, q.openai_strategy_receipts, d.settings
            FROM 202_conversion_logs cl
            JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id AND q.kind = 'conversion'
            JOIN 202_destinations d ON d.destination_id = q.destination_id AND d.user_id = q.user_id AND d.type = ?
            WHERE cl.user_id = ? AND cl.click_id = ? AND cl.superseded_by = ?
              AND cl.superseded_reason IN ('replace', 'batch')" . ($lock ? ' LOCK IN SHARE MODE' : ''));
        $this->conn->bind($stmt, 'siii', [OpenAiAdsDestination::TYPE, $userId, $clickId, $convId]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            if (self::isOpenAiHandoff($row, $row['openai_strategy_receipts'], $pixel)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A predecessor's delivery that sent, or may have sent, the chain's event
     * to $pixel. A definite refusal ('retry') and a withheld sale did not.
     *
     * @param array<string, mixed> $row status, summary and the destination's settings
     */
    private static function isOpenAiHandoff(array $row, ?string $receipts, string $pixel): bool
    {
        $state = self::openAiReceipts($receipts)[$pixel] ?? null;
        if ($state === true || (is_string($state) && $state !== 'retry')) {
            return true;
        }
        if ($row['status'] === 'sent') {
            $summary = json_decode((string) $row['summary'], true);
            $settings = json_decode((string) $row['settings'], true);
            if (($summary['pixel_id'] ?? $settings['pixel_id'] ?? null) === $pixel) {
                return true;
            }
        }

        return false;
    }

    private function openAiReceiptsAvailable(): bool
    {
        if ($this->canRecordOpenAiReceipts !== null) {
            return $this->canRecordOpenAiReceipts;
        }
        try {
            $probe = $this->conn->prepareWrite('SELECT openai_strategy_receipts FROM 202_destination_deliveries LIMIT 0');
            $probe->close();
        } catch (\Throwable $error) {
            if (!Connection::isMysqlError($error, 1054, 'Unknown column')) {
                throw $error;
            }
            return $this->canRecordOpenAiReceipts = false;
        }

        return $this->canRecordOpenAiReceipts = true;
    }

    /**
     * Whether a ChatGPT Ads delivery of conversion $convId, in the account
     * owning source $ppcAccountId, holds a strategy decision for $pixel: sent,
     * withheld, reopened or handed off. Read from the receipt, keyed on the
     * pixel it was made for, whatever the destination's state or pixel is
     * now. Before the upgrade adds the receipts column, from the summary.
     * A replacement also answers true when a predecessor in its chain (same
     * account and click, superseded by replace or batch) handed the chain's
     * event to $pixel, as priorOpenAiHandoff() does for the queue.
     */
    public static function openAiStrategyDecided(Connection $conn, int $ppcAccountId, int $convId, string $pixel): bool
    {
        $sql = static fn (string $receipts): string => "SELECT q.status, q.summary, $receipts AS receipts
            FROM 202_destination_deliveries q
            JOIN 202_destinations d ON d.destination_id = q.destination_id AND d.user_id = q.user_id AND d.type = ?
            JOIN 202_ppc_accounts a ON a.user_id = q.user_id AND a.ppc_account_id = ?
            WHERE q.conv_id = ? AND q.kind = 'conversion'";
        $priorSql = static fn (string $receipts): string => "SELECT q.status, q.summary, d.settings, $receipts AS receipts
            FROM 202_conversion_logs cur
            JOIN 202_ppc_accounts a ON a.user_id = cur.user_id AND a.ppc_account_id = ?
            JOIN 202_conversion_logs cl ON cl.user_id = cur.user_id AND cl.click_id = cur.click_id
              AND cl.superseded_by = cur.conv_id AND cl.superseded_reason IN ('replace', 'batch')
            JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id AND q.kind = 'conversion'
            JOIN 202_destinations d ON d.destination_id = q.destination_id AND d.user_id = q.user_id AND d.type = ?
            WHERE cur.conv_id = ?";
        $receipts = 'q.openai_strategy_receipts';
        try {
            $stmt = $conn->prepareWrite($sql($receipts));
        } catch (\Throwable $error) {
            if (!Connection::isMysqlError($error, 1054, 'Unknown column')) {
                throw $error;
            }
            $receipts = 'NULL';
            $stmt = $conn->prepareWrite($sql($receipts));
        }
        $conn->bind($stmt, 'sii', [OpenAiAdsDestination::TYPE, $ppcAccountId, $convId]);
        foreach ($conn->fetchAll($stmt) as $row) {
            if (array_key_exists($pixel, self::openAiReceipts($row['receipts']))) {
                return true;
            }
            $summary = json_decode((string) $row['summary'], true);
            if (is_array($summary) && ($summary['pixel_id'] ?? null) === $pixel && self::isOpenAiStrategyReceipt($summary, $row['status'])) {
                return true;
            }
        }
        $stmt = $conn->prepareWrite($priorSql($receipts));
        $conn->bind($stmt, 'isi', [$ppcAccountId, OpenAiAdsDestination::TYPE, $convId]);
        foreach ($conn->fetchAll($stmt) as $row) {
            if (self::isOpenAiHandoff($row, $row['receipts'], $pixel)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, bool|string> Sent, withheld, reopened, or a pending event fingerprint by pixel. */
    private static function openAiReceipts(?string $json): array
    {
        if ($json === null) {
            return [];
        }

        $receipts = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($receipts) || array_filter($receipts, static fn ($v): bool => is_bool($v)
            || $v === 'retry' || (is_string($v) && preg_match('/\A(?:repeat:)?(goal|custom):[a-f0-9]{64}\z/', $v) === 1)) !== $receipts) {
            throw new \UnexpectedValueException('The stored ChatGPT Ads pixel decisions cannot be read.');
        }

        return $receipts;
    }

    /** @param array<string, mixed>|null $summary */
    private static function isOpenAiStrategyReceipt(?array $summary, ?string $status): bool
    {
        return ($summary['strategy_decided'] ?? false) === true
            || ($status === 'sent' && $summary !== null && array_key_exists('goal', $summary));
    }

    /**
     * Persist the decision inside the final click transaction, before transport.
     * A confirmed refusal may be reconsidered, an interrupted send may only
     * repeat the same event under its original id.
     *
     * @param array<string, mixed> $destination
     */
    private function reserveOpenAiHandoff(array $destination, int $convId, string $handoff): void
    {
        $userId = (int) $destination['user_id'];
        $pixel = $destination['settings']['pixel_id'];
        $read = $this->conn->prepareWrite(
            "SELECT delivery_id, openai_strategy_receipts FROM 202_destination_deliveries
             WHERE user_id = ? AND destination_id = ? AND conv_id = ? AND kind = 'conversion' AND status = 'pending' FOR UPDATE"
        );
        $this->conn->bind($read, 'iii', [$userId, (int) $destination['destination_id'], $convId]);
        $row = $this->conn->fetchOne($read);
        if ($row === null) {
            throw new DestinationSaleChanged(self::OPENAI_SETTINGS_CHANGED);
        }
        $receipts = self::openAiReceipts($row['openai_strategy_receipts']);
        $state = $receipts[$pixel] ?? null;
        if ($state === 'repeat:' . $handoff) {
            return;
        }
        if ($state === $handoff) {
            // A later rejection does not establish that the original request
            // failed. Keep the earlier uncertainty until a send is confirmed.
            $handoff = 'repeat:' . $handoff;
        } elseif ($state !== null && $state !== 'retry') {
            throw new DestinationInputException('settings.optimize',
                'An earlier ChatGPT Ads event is unconfirmed. Restore its original decision before retrying.');
        }
        $receipts[$pixel] = $handoff;
        $write = $this->conn->prepareWrite(
            'UPDATE 202_destination_deliveries SET openai_strategy_receipts = ? WHERE user_id = ? AND delivery_id = ?'
        );
        $this->conn->bind($write, 'sii', [json_encode((object) $receipts, JSON_THROW_ON_ERROR), $userId, (int) $row['delivery_id']]);
        $this->conn->executeUpdate($write);
    }

    /**
     * Keep history with the same row lock as its new display summary.
     *
     * @param array<string, mixed> $summary
     */
    private function retainOpenAiReceipts(int $deliveryId, int $userId, string $status, array $summary, ?int $code): void
    {
        $read = $this->conn->prepareWrite(
            'SELECT status, summary, openai_strategy_receipts FROM 202_destination_deliveries
             WHERE delivery_id = ? AND user_id = ? FOR UPDATE'
        );
        $this->conn->bind($read, 'ii', [$deliveryId, $userId]);
        $row = $this->conn->fetchOne($read);
        if ($row === null) {
            return;
        }
        $receipts = self::openAiReceipts($row['openai_strategy_receipts']);
        $previous = $receipts;
        $legacy = json_decode((string) $row['summary'], true);
        $oldPixel = $legacy['pixel_id'] ?? null;
        if (is_string($oldPixel) && self::isOpenAiStrategyReceipt($legacy, $row['status'])) {
            $receipts[$oldPixel] ??= $row['status'] === 'sent';
        }
        $pixel = $summary['pixel_id'] ?? null;
        if (is_string($pixel) && (self::isOpenAiStrategyReceipt($summary, $status)
            || ($code === 429 && array_key_exists('goal', $summary)))) {
            $state = $receipts[$pixel] ?? null;
            $unconfirmed = is_string($state) && $state !== 'retry';
            if ($status === 'sent') {
                $receipts[$pixel] = true;
            } elseif ($state !== true && (!$unconfirmed
                || ($code >= 400 && $code < 500 && $code !== 408 && !str_starts_with($state, 'repeat:')))) {
                // A first 429 explicitly rejected the payload. Requalify
                // on automatic retry while still suppressing ordinary rows.
                $receipts[$pixel] = $code === 429 && $status === 'pending' ? 'retry' : false;
            }
        }
        if ($receipts === $previous) {
            return;
        }

        $write = $this->conn->prepareWrite(
            'UPDATE 202_destination_deliveries SET openai_strategy_receipts = ?
             WHERE delivery_id = ? AND user_id = ?'
        );
        $this->conn->bind($write, 'sii', [json_encode((object) $receipts, JSON_THROW_ON_ERROR), $deliveryId, $userId]);
        $this->conn->executeUpdate($write);
    }

    private function resumeOpenAiDelivery(int $userId, int $destinationId, int $convId, string $status, string $reason, int $now): void
    {
        $stmt = $this->conn->prepareWrite(
            "UPDATE 202_destination_deliveries
             SET status = 'pending', attempts = 0, next_attempt_at = ?, last_status_code = NULL, last_error = NULL
             WHERE user_id = ? AND destination_id = ? AND conv_id = ? AND kind = 'conversion'
               AND status = ? AND last_error = ?"
        );
        $this->conn->bind($stmt, 'iiiiss', [$now, $userId, $destinationId, $convId, $status, $reason]);
        $this->conn->executeUpdate($stmt);
    }

    /**
     * Match the writer's lock order: the ledger click row, then consent.
     * Hold both only for the final decision, before handing off to transport.
     */
    private function assertReadyForDispatch(
        int $userId,
        int $clickId,
        int $convId,
        ?string $saleValue,
        string $currency,
        ?\Closure $requalify,
        ?\Closure $beforeHandoff,
    ): void {
        $ledger = new MysqlConversionLedger($this->conn);
        $ledger->clickTransaction($clickId, $userId, function (?array $click) use ($userId, $clickId, $convId, $saleValue, $currency, $requalify, $beforeHandoff): void {
            $current = $click !== null
                && ($saleValue === null || $this->saleMatches($userId, $clickId, $convId, $saleValue, $currency, $requalify));
            if ($current) {
                $beforeHandoff?->__invoke();
            }
            ConsentRefusal::whileLocked($this->conn, $clickId, function () use ($clickId): void {
                if (ConsentRefusal::hasRefusalForDispatch($this->conn, $clickId)) {
                    throw new DestinationConsentWithdrawn();
                }
            });
            if (!$current) {
                throw new DestinationSaleChanged();
            }
        });
    }

    private function saleMatches(int $userId, int $clickId, int $convId, string $value, string $currency, ?\Closure $requalify): bool
    {
        $stmt = $this->conn->prepareWrite(
            'SELECT conv_id, click_payout, payable, deleted, superseded_by, superseded_reason, reverses_conv_id, currency,
                    campaign_id, conv_time, customer_id
             FROM 202_conversion_logs WHERE conv_id = ? AND user_id = ? AND click_id = ?'
        );
        $this->conn->bind($stmt, 'iii', [$convId, $userId, $clickId]);
        $sale = $this->conn->fetchOne($stmt);

        return $sale !== null
            && $sale['superseded_by'] === null
            && RowCurrency::read($sale['currency'] ?? null) === $currency
            && ($requalify !== null ? $requalify($sale) : CountedAmount::of($this->conn, $sale, true) === Amount::toUnits($value));
    }

    /**
     * Another conversion of click $clickId already sent to the destination
     * under $eventId, or null: a goal outcome decided again writes a new
     * conversion with its event's transaction id, which can be the id a sale
     * already went under.
     */
    private function sentUnderEventId(int $destinationId, int $userId, int $clickId, int $convId, string $eventId): ?int
    {
        $stmt = $this->conn->prepareWrite("SELECT cl.conv_id, cl.transaction_id FROM 202_conversion_logs cl
            JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id
                AND q.destination_id = ? AND q.kind = 'conversion' AND q.status = 'sent'
            WHERE cl.click_id = ? AND cl.user_id = ? AND cl.conv_id <> ?
            ORDER BY cl.conv_id");
        $this->conn->bind($stmt, 'iiii', [$destinationId, $clickId, $userId, $convId]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $id = (int) $row['conv_id'];
            if (DestinationEventId::of($this->conn, $userId, $clickId, $id, isset($row['transaction_id']) ? (string) $row['transaction_id'] : null) === $eventId) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The first conversion $convId replaced (the campaign pays the latest
     * one, or a newer revenue upload) that was already sent to the
     * destination, or null. The replacement goes under that one's event id
     * (DestinationEventId), and a platform that dedupes on it for a while
     * (Meta and TikTok: 48 hours) counts it as a second sale after that.
     */
    private function replacedAndSent(int $destinationId, int $userId, int $clickId, int $convId): ?int
    {
        $stmt = $this->conn->prepareWrite("SELECT cl.conv_id FROM 202_conversion_logs cl
            JOIN 202_destination_deliveries q ON q.conv_id = cl.conv_id AND q.user_id = cl.user_id
                AND q.destination_id = ? AND q.kind = 'conversion' AND q.status = 'sent'
            WHERE cl.click_id = ? AND cl.user_id = ? AND cl.superseded_by = ? AND cl.superseded_reason IN ('replace', 'batch')
            ORDER BY cl.conv_id LIMIT 1");
        $this->conn->bind($stmt, 'iiii', [$destinationId, $clickId, $userId, $convId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : (int) $row['conv_id'];
    }

    /**
     * The customer's id and, when the destination sends user data and the
     * account has not stated ad_user_data denied, their hashed email and phone.
     *
     * @param array<string, mixed> $settings
     * @return array{0: int|null, 1: list<string>, 2: list<string>}
     */
    private function customer(DestinationType $adapter, array $settings, int $customerId, int $userId): array
    {
        if ($customerId <= 0) {
            return [null, [], []];
        }
        $stmt = $this->conn->prepareWrite('SELECT email, phone FROM `' . TableRegistry::CUSTOMERS . '` WHERE customer_id = ? AND user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null) {
            return [null, [], []];
        }
        // The id goes only where the hashes may.
        if (!self::sendsUserData($settings)) {
            return [null, [], []];
        }
        // Each platform's own normalisation (CLAUDE.md #30).
        $email = $adapter->hashEmail($row['email'] ?? null);
        $phone = $adapter->hashPhone($row['phone'] ?? null);

        return [$customerId, $email === null ? [] : [$email], $phone === null ? [] : [$phone]];
    }

    /**
     * Whether the destination sends what identifies the visitor (hashes, the
     * customer's id, the address). An allowlist: unstated or granted
     * ad_user_data sends, anything else (denied, a corrupt value) does not.
     *
     * @param array<string, mixed> $settings
     */
    private static function sendsUserData(array $settings): bool
    {
        return ($settings['send_user_data'] ?? false) === true && in_array($settings['consent']['ad_user_data'] ?? null, [null, 'granted'], true);
    }

    /**
     * Whether the click's visitor may be identified to a platform, as a Meta
     * Purchase pixel asks it (FacebookPixelAssistantScript::mayTrack()): the
     * campaign's identity capture is on (RequestSignals::campaignAllows()),
     * and a browser signal came with the click's latest visit. A visitor who
     * refused consent is not reached here at all (ConsentWithheld::refusalOf()). A browser signal (the visitor
     * cookie, the landing page id; 202_identity_observations) is recorded
     * only from a request that did not refuse consent, under a campaign that
     * allowed capture (ClickIdentity::fromRequest()), with the time of the
     * visit it came with. So the address, which is the latest visit's, goes
     * only when a signal came with that visit (latestVisitSignalled()): a
     * re-click that brought none takes the earlier visits' marks back
     * (IdentityGraph::withdrawBrowserSignals()). A link a conversion's
     * customer id makes later (trustedCustomer(), customerOnly()) is no such
     * mark. The latest visit is the account's own (#27). A click with no
     * such signal, or whose campaign is not the account's or is gone, is
     * not; nor is one whose campaign has turned capture off since.
     *
     * @param array<string, mixed> $conv
     */
    private static function visitorMayBeIdentified(array $conv): bool
    {
        return ($conv['campaign_found'] ?? null) !== null
            && RequestSignals::campaignAllows($conv['identity_signals'] ?? null);
    }

    /**
     * Whether a browser signal came with the click's latest visit (LatestVisit,
     * CLAUDE.md #26), read as the account's own: its time against the
     * observations' (visitorMayBeIdentified() says why). A latest visit of
     * another account under the id reads as none.
     */
    private function latestVisitSignalled(int $clickId, int $userId): bool
    {
        $stmt = $this->conn->prepareWrite('SELECT c.click_time FROM ' . LatestVisit::of('?') . ' AS c WHERE c.user_id = ?');
        $this->conn->bind($stmt, 'ii', [$clickId, $userId]);
        $latest = $this->conn->fetchOne($stmt)['click_time'] ?? null;
        if ($latest === null) {
            return false;
        }
        $stmt = $this->conn->prepareWrite('SELECT 1 AS signalled FROM 202_identity_observations WHERE click_id = ? AND signal_type IN (?, ?) AND observed_at >= ? LIMIT 1');
        $this->conn->bind($stmt, 'issi', [$clickId, SignalType::VISITOR_COOKIE->value, SignalType::LANDING_PAGE->value, (int) $latest]);

        return $this->conn->fetchOne($stmt) !== null;
    }

    /**
     * The click's stored address as the visitor's, or null: an address
     * stored masked (StoredVisitorIp::mask(), the privacy setting at the
     * click) names a /24 or /48, not the visitor (CLAUDE.md #30), and a
     * private, reserved, shared (carrier-grade NAT), benchmarking or
     * IETF-protocol one names no one a platform could match.
     */
    private static function visitorAddress(string $ip): ?string
    {
        if ($ip === '' || StoredVisitorIp::mask($ip) === $ip) {
            return null;
        }
        $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if (!is_string($public)) {
            return null;
        }
        $packed = (string) inet_pton($public);
        foreach (self::NOT_A_VISITOR as [$network, $bits]) {
            $base = (string) inet_pton($network);
            if (strlen($base) === strlen($packed) && self::inPrefix($packed, $base, $bits)) {
                return null;
            }
        }

        return $public;
    }

    private static function inPrefix(string $packed, string $base, int $bits): bool
    {
        $whole = intdiv($bits, 8);
        if (substr($packed, 0, $whole) !== substr($base, 0, $whole)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$whole]) & $mask) === (ord($base[$whole]) & $mask);
    }

    /**
     * A stored page address as the page, or null when it is not an http(s)
     * URL. Its query and fragment are cut off: they carry what the link put
     * there (subids, click ids, a landing page's ?email=), and the page is
     * sent whatever the user-data setting says. At most PAGE_URL_CHARS.
     */
    private static function pageUrl(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!is_array($parts) || ($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return null;
        }
        // Rebuilt from its scheme, host, port and path: no user:password@, and no ;session= path parameters.
        $path = (string) preg_replace('/;[^\/]*/', '', (string) ($parts['path'] ?? ''));
        $page = $scheme . '://' . $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '') . ($path === '' ? '/' : $path);

        return mb_strlen($page) <= self::PAGE_URL_CHARS ? $page : null;
    }

    /** @param array<string, mixed> $settings */
    private static function consentGranted(array $settings): bool
    {
        return ($settings['consent']['ad_user_data'] ?? null) === 'granted' && ($settings['consent']['ad_personalization'] ?? null) === 'granted';
    }

    /**
     * A destination ready to send with, null when it is gone, or why it
     * cannot be read (logged once per run, its rows left pending).
     *
     * @return array<string, mixed>|string|null
     */
    private function destination(int $userId, int $destinationId): array|string|null
    {
        try {
            $d = $this->store->forSending($userId, $destinationId);
            if ($d === null) {
                return null;
            }
            $d['adapter'] = $this->store->type($d['type']);
            $d['host'] = $d['adapter']->host($d['settings']);

            return $d;
        } catch (DestinationInputException $e) {
            return 'destination ' . $destinationId . ' has an unknown type: ' . $e->getMessage();
        } catch (QueryException | \mysqli_sql_exception $e) {
            // A database error is the run's, not the destination's: its rows keep their tries for the next run.
            throw $e;
        } catch (\RuntimeException | \JsonException $e) {
            return 'destination ' . $destinationId . ' cannot be read: ' . $e->getMessage();
        }
    }

    private function zone(int $userId): string
    {
        return $this->zones[$userId] ??= AccountZone::read($this->conn, $userId);
    }

    /** A row that waits: pending, its claim undone, due again at $until. */
    private function wait(int $deliveryId, int $attempts, SendResult $result, int $until): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . "` SET attempts = ?, next_attempt_at = ?, last_status_code = ?, last_error = ?, summary = COALESCE(?, summary) WHERE delivery_id = ? AND status = 'pending'");
        $this->conn->bind($stmt, 'iiissi', [$attempts, $until, $result->status, $result->reason === '' ? null : self::clip($result->reason, 255),
            $result->summary === [] ? null : self::summaryJson($result->summary), $deliveryId]);
        $this->conn->executeUpdate($stmt);
    }

    /** Every pending conversion of a destination that needs its operator waits until $until, so no run reads them before. */
    private function waitDestination(int $userId, int $destinationId, int $until): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . "` SET next_attempt_at = GREATEST(next_attempt_at, ?) WHERE destination_id = ? AND user_id = ? AND status = 'pending' AND kind = 'conversion'");
        $this->conn->bind($stmt, 'iii', [$until, $destinationId, $userId]);
        $this->conn->executeUpdate($stmt);
    }

    private function currency(int $userId): string
    {
        $stmt = $this->conn->prepareWrite('SELECT user_account_currency FROM 202_users_pref WHERE user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'i', [$userId]);

        return \Api\V3\Controllers\UsersController::normalizeCurrency($this->conn->fetchOne($stmt)['user_account_currency'] ?? null);
    }

    private function insert(int $userId, int $destinationId, ?int $convId, string $kind, string $status, int $now): int
    {
        // ON DUPLICATE KEY, not IGNORE: a replayed conversion queues once, and nothing is truncated in silence.
        $stmt = $this->conn->prepareWrite('INSERT INTO `' . TableRegistry::DESTINATION_DELIVERIES
            . '` (user_id, destination_id, conv_id, kind, status, attempts, next_attempt_at, created_at) VALUES (?, ?, ?, ?, ?, 0, ?, ?)
             ON DUPLICATE KEY UPDATE delivery_id = delivery_id');
        $this->conn->bind($stmt, 'iiissii', [$userId, $destinationId, $convId, $kind, $status, $now, $now]);

        return $this->conn->executeUpdate($stmt);
    }

    /**
     * Log a real test event (OpenAiAdsTestEvent): a test row whose summary
     * says it was real, so a later check can tell it from a validation test
     * sent in the same second.
     */
    public function recordRealTest(int $userId, int $destinationId, SendResult $result, int $now): int
    {
        return $this->insertTest($userId, $destinationId, $result, $now, ['real' => true] + $result->summary);
    }

    /**
     * The logged summary of the real test event this destination sent at
     * $sentAt under $eventId, or null when it sent none.
     *
     * @return array<string, mixed>|null
     */
    public function realTestSent(int $userId, int $destinationId, int $sentAt, string $eventId): ?array
    {
        // The primary, which the send was just written to: a replica behind it would say no event was sent.
        $stmt = $this->conn->prepareWrite('SELECT summary FROM `' . TableRegistry::DESTINATION_DELIVERIES
            . "` WHERE user_id = ? AND destination_id = ? AND kind = 'test' AND status = 'sent'
             AND created_at = ? AND sent_at = ?");
        $this->conn->bind($stmt, 'iiii', [$userId, $destinationId, $sentAt, $sentAt]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $summary = is_string($row['summary']) ? json_decode($row['summary'], true) : null;
            if (is_array($summary) && ($summary['real'] ?? null) === true && ($summary['id'] ?? null) === $eventId) {
                return $summary;
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $summary what the log keeps, when not the result's own */
    private function insertTest(
        int $userId,
        int $destinationId,
        SendResult $result,
        int $now,
        ?array $summary = null
    ): int {
        // A test the type checked and did not send (ConversionsApiDestination) is valid and withheld, never sent.
        $status = !$result->delivered ? 'failed' : (($result->summary['sent'] ?? true) === false ? 'withheld' : 'sent');
        $stmt = $this->conn->prepareWrite('INSERT INTO `' . TableRegistry::DESTINATION_DELIVERIES
            . '` (user_id, destination_id, conv_id, kind, status, attempts, next_attempt_at, last_status_code, last_error, summary, created_at, sent_at)
             VALUES (?, ?, NULL, ?, ?, 1, ?, ?, ?, ?, ?, ?)');
        $this->conn->bind($stmt, 'iissiissii', [$userId, $destinationId, self::KIND_TEST, $status, $now,
            $result->status, self::clip($result->reason, 255), self::summaryJson($summary ?? $result->summary), $now,
            $status === 'sent' ? $now : null]);

        return $this->conn->executeInsert($stmt);
    }

    /** @param array<string, mixed>|null $summary */
    private function finish(int $deliveryId, string $status, ?int $code, string $reason, ?array $summary, int $now): void
    {
        $stmt = $this->conn->prepareWrite('UPDATE `' . TableRegistry::DESTINATION_DELIVERIES
            . '` SET status = ?, last_status_code = ?, last_error = ?, summary = COALESCE(?, summary), sent_at = ? WHERE delivery_id = ?');
        $this->conn->bind($stmt, 'sissii', [$status, $code, $reason === '' ? null : self::clip($reason, 255),
            $summary === null || $summary === [] ? null : self::summaryJson($summary), $status === 'sent' ? $now : null, $deliveryId]);
        $this->conn->executeUpdate($stmt);
    }

    /** @param array<string, mixed> $summary */
    private static function summaryJson(array $summary): ?string
    {
        if ($summary === []) {
            return null;
        }
        $json = json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        // A summary too long for its column is dropped whole, never cut into invalid JSON.
        return strlen($json) <= 1000 ? $json : null;
    }

    private static function clip(string $text, int $chars): string
    {
        return mb_strimwidth($text, 0, $chars, '…', 'UTF-8');
    }
}
