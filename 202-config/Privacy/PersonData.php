<?php

declare(strict_types=1);

namespace Prosper202\Privacy;

use Prosper202\Click\ClickDeletion;
use Prosper202\Click\ClickRetention;
use Prosper202\Click\LatestVisit;
use Prosper202\Click\MysqlClickRepository;
use Prosper202\Conversion\ContactHashes;
use Prosper202\Conversion\MysqlConversionRepository;
use Prosper202\Conversion\PostbackQueue\PostbackWorker;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\IpAddressSql;
use Prosper202\Delivery\Outbox;
use Prosper202\Http\StoredVisitorIp;
use Prosper202\Identity\CustomerId;
use Prosper202\Identity\IdentityGraph;
use Prosper202\Identity\IdentityKeys;
use Prosper202\Identity\IdentitySignal;
use Prosper202\Identity\SignalType;
use Prosper202\InboundLog\InboundReplay;
use Prosper202\Ltv\MysqlCustomerCrmRepository;
use Prosper202\Ltv\MysqlCustomerFieldRepository;
use Prosper202\Ltv\MysqlCustomerRepository;
use Prosper202\Ltv\MysqlWebhookRepository;
use Prosper202\Repository\Mysql\MysqlLocationRepository;

/**
 * What an account holds about one person, found from one thing that names
 * them, and its deletion (POST /api/v3/privacy/export and /delete).
 *
 * A person is what proof ties together, followed until nothing new is found:
 * the browser cookie a click carried, and the customer id the account's own
 * server vouched for (signed, or sent over the API: a `cust` observation).
 * A customer id a pixel was sent, or a landing page's id, is anyone's to
 * copy into a link, so what only those reach is counted in `left_out` and
 * taken when the operator asks for it ($linked).
 */
final class PersonData
{
    public const VISITOR_ID = 'visitor_id';
    public const CLICK_ID = 'click_id';
    public const EMAIL = 'email_sha256';
    public const REQUEST_ID = 'request_id';
    public const KINDS = [self::VISITOR_ID, self::CLICK_ID, self::EMAIL, self::REQUEST_ID];

    /** Clicks one request exports or deletes. */
    public const MAX_CLICKS = 2000;
    /** Times the links are followed; a person who needs more is not complete. */
    private const ROUNDS = 50;
    /** Ids a `left_out` row names; its count is of all. */
    private const NAMED = 100;
    public const NOTHING = ['clicks' => [], 'customers' => [], 'signals' => [], 'stripped' => []];

    /** An install whose stored body a worker still reads (IntegrityVerifier, PendingClickSettler). */
    private const BEING_CHECKED = "(integrity_state = 'pending' OR match_state IN ('pending_click', 'pending_integrity'))";

    private readonly IdentityKeys $keys;

    public function __construct(private readonly Connection $conn, private readonly int $max = self::MAX_CLICKS)
    {
        $this->keys = new IdentityKeys($conn);
    }

    /**
     * @param string $value 32 hex, a click id, 64 hex; for REQUEST_ID the
     *        hash a visitor's own request was filed under
     * @param array{clicks: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>} $known what an
     *        earlier deletion found (PrivacyRequests::kept())
     * @return array{clicks: list<int>, customers: list<int>, signals: list<string>, stripped: list<int>, complete: bool,
     *         all: list<int>, left_out: list<array{what: string, count: int, ids: list<int>, why: string}>} complete is
     *         false when the person has more clicks than one request takes: `clicks` are those it takes, `all` those seen
     */
    public function find(int $userId, string $kind, #[\SensitiveParameter] string $value, array $known = self::NOTHING, bool $linked = false): array
    {
        $signals = array_fill_keys($known['signals'], true);
        $customers = array_fill_keys($known['customers'], true);
        $stripped = $known['stripped'];
        $seeds = $known['clicks'];
        switch ($kind) {
            case self::CLICK_ID:
                $seeds[] = (int) $value;
                break;
            case self::EMAIL:
                $customers += $this->set(
                    "SELECT customer_id AS id FROM 202_customer_aliases WHERE user_id = ? AND alias_type = 'email_sha256' AND alias_hash = ?"
                    . ' UNION SELECT customer_id FROM 202_customers WHERE user_id = ? AND email_hash = ?',
                    $userId,
                    hash('sha256', $value, true),
                    $userId,
                    (string) hex2bin($value)
                );
                // A signed id links clicks before any customer record exists.
                $signals += $this->customerSignals($userId, 'email_sha256:' . $value);
                // The account's own server stated the hash with the sale.
                $seeds = [...$seeds, ...ContactHashes::clicksOf($this->conn, $userId, $value)];
                break;
            default:
                foreach ($kind === self::REQUEST_ID ? [$value] : $this->visitorHashes($userId, $value) as $hash) {
                    $signals['vid:' . $hash] = true;
                }
        }
        $clicks = array_diff_key($this->live($userId, $seeds), array_flip($stripped));

        $read = $named = $shared = $candidates = $aliases = [];
        $settled = false;
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $before = [count($clicks), count($customers), count($signals)];
            // Read every click before any goes: once it is deleted only its signals find the rest.
            $unread = array_keys(array_diff_key($clicks, $read));
            $read = $clicks;
            [$found, $common] = $this->signalsOf($userId, $unread);
            $signals += $found;
            $shared += array_diff_key($common, $signals);
            $candidates += $this->customersOf($userId, $unread);
            foreach (array_keys($candidates) as $id) {
                $aliases[$id] ??= $this->aliasSignals($userId, $id);
                if ($linked || array_intersect_key($aliases[$id], $signals) !== []) {
                    $customers[$id] = true;
                }
            }
            if ($customers !== []) {
                $in = implode(',', array_keys($customers));
                $customers += $this->set('SELECT merged_into_customer_id AS id FROM 202_customers WHERE user_id = ? AND merged_into_customer_id > 0'
                    . " AND customer_id IN ($in)", $userId);
                $customers += $this->set("SELECT customer_id AS id FROM 202_customers WHERE user_id = ? AND merged_into_customer_id IN ($in)", $userId);
            }
            foreach (array_keys(array_diff_key($customers, $named)) as $id) {
                $signals += $aliases[$id] ?? $this->aliasSignals($userId, $id);
                $named[$id] = true;
            }
            if (count($clicks) > $this->max) {
                break;
            }
            $clicks += $this->clicksOfSignals($userId, $signals, $linked, $stripped);
            if ($linked) {
                $clicks += $this->unprovedClicks($userId, $clicks, $customers, $signals, $stripped);
            }
            if ($before === [count($clicks), count($customers), count($signals)]) {
                $settled = true;
                break;
            }
        }
        ksort($clicks);
        ksort($customers);
        ksort($signals);

        $erasing = array_flip($known['customers']);
        $customers = $customers === [] ? [] : array_keys($this->set('SELECT customer_id AS id FROM 202_customers WHERE user_id = ? AND customer_id IN ('
            . implode(',', array_keys($customers)) . ") AND status <> 'anonymized'", $userId) + array_intersect_key($customers, $erasing));
        sort($customers);

        return [
            'clicks' => array_slice(array_keys($clicks), 0, $this->max),
            'customers' => $customers,
            'signals' => array_keys($signals),
            'stripped' => $stripped,
            'complete' => $settled && count($clicks) <= $this->max,
            'all' => array_keys($clicks),
            'left_out' => $linked ? [] : $this->leftOut($userId, $clicks, array_diff_key($candidates, $named), $named, $signals, $stripped, count($shared)),
        ];
    }

    /**
     * What unproved links reach, one step from the person.
     *
     * @param array<int, true> $clicks
     * @param array<int, true> $strangers customers a conversion of the person's names, unproved
     * @param array<int, true> $customers
     * @param array<string, true> $signals
     * @param list<int> $stripped
     * @return list<array{what: string, count: int, ids: list<int>, why: string}>
     */
    private function leftOut(int $userId, array $clicks, array $strangers, array $customers, array $signals, array $stripped, int $shared): array
    {
        $rows = [];
        $add = static function (string $what, array $ids, string $why) use (&$rows): void {
            if ($ids !== []) {
                sort($ids);
                $rows[] = ['what' => $what, 'count' => count($ids), 'ids' => array_slice($ids, 0, self::NAMED), 'why' => $why];
            }
        };
        $how = ' If they are the same person, send include_linked: true';
        if ($strangers !== []) {
            $strangers = $this->set("SELECT customer_id AS id FROM 202_customers WHERE user_id = ? AND status <> 'anonymized' AND customer_id IN ("
                . implode(',', array_keys($strangers)) . ')', $userId);
        }
        $add('customers', array_keys($strangers), 'a conversion of these clicks names them by an id that was not signed, which anyone can send a'
            . ' pixel.' . $how . ', or name the customer by email_sha256.');
        $add(
            'clicks',
            array_keys(array_diff_key($this->unprovedClicks($userId, $clicks, $customers, $signals, $stripped), $clicks)),
            'only an unsigned customer id or a landing page\'s id ties them to this person, or another browser\'s cookie came with them too.' . $how . '.'
        );
        if ($shared > 0) {
            $rows[] = ['what' => 'shared signals', 'count' => $shared, 'ids' => [],
                'why' => 'a cookie or customer id that joined more than ' . IdentityGraph::QUARANTINE_AFTER . ' visitors is many people\'s and was not followed.'];
        }

        return $rows;
    }

    /**
     * Record the postbacks waiting on these clicks: one can name a customer
     * nothing else does. True when there were any, so the person is read again.
     *
     * @param list<int> $clicks
     */
    public function recordWaiting(int $userId, array $clicks): bool
    {
        if ($clicks === []) {
            return false;
        }
        $waiting = $this->ids("SELECT DISTINCT click_id AS id FROM 202_postback_queue WHERE user_id = ? AND status = 'queued' AND click_id IN ("
            . implode(',', $clicks) . ')', $userId);
        foreach ($waiting as $clickId) {
            PostbackWorker::settleClick($this->conn, $clickId);
        }

        return $waiting !== [];
    }

    /** @return list<int> the account's clicks that carried this very cookie, and no other browser's */
    public function clicksOfBrowser(int $userId, #[\SensitiveParameter] string $visitorId): array
    {
        $signals = [];
        foreach ($this->visitorHashes($userId, $visitorId) as $hash) {
            $signals['vid:' . $hash] = true;
        }

        return array_keys($this->clicksOfSignals($userId, $signals, false, []));
    }

    /** How many of the account's clicks carried this cookie. */
    public function visitsOfBrowser(int $userId, #[\SensitiveParameter] string $visitorId): int
    {
        $signals = array_fill_keys(array_map(static fn (string $hash): string => 'vid:' . $hash, $this->visitorHashes($userId, $visitorId)), true);

        return $this->count('SELECT COUNT(DISTINCT o.click_id) AS n FROM 202_identity_observations AS o JOIN 202_clicks AS c ON c.click_id = o.click_id AND c.user_id = ?'
            . " WHERE o.signal_type = 'vid' AND o.signal_hash IN (" . $this->hashList('vid', $signals) . ') AND ' . LatestVisit::isLatest('c'), $userId);
    }

    /** @return list<string> the hashes this p202vid is stored under; none for an account that never made a key */
    public function visitorHashes(int $userId, #[\SensitiveParameter] string $visitorId): array
    {
        return array_values($this->keys->hashesIfAny($userId, new IdentitySignal(SignalType::VISITOR_COOKIE, $visitorId)));
    }

    /**
     * The proof these clicks carry: a customer's id, and the browser's cookie
     * where only one browser made the click. The second list is of signals
     * many people share.
     *
     * @param list<int> $clicks
     * @return array{array<string, true>, array<string, true>}
     */
    private function signalsOf(int $userId, array $clicks): array
    {
        if ($clicks === []) {
            return [[], []];
        }
        $stmt = $this->conn->prepareWrite('SELECT o.click_id, o.signal_type, o.signal_hash, s.quarantined_at FROM 202_identity_observations AS o'
            . ' LEFT JOIN 202_identity_signals AS s ON s.user_id = ? AND s.signal_type = o.signal_type AND s.signal_hash = o.signal_hash'
            . " WHERE o.signal_type IN ('vid', 'cust') AND o.click_id IN (" . implode(',', $clicks) . ')');
        $this->conn->bind($stmt, 'i', [$userId]);
        $rows = $this->conn->fetchAll($stmt);
        $browsers = array_count_values(array_map(
            static fn (array $row): int => (int) $row['click_id'],
            array_filter($rows, static fn (array $row): bool => $row['signal_type'] === 'vid')
        ));
        $found = $shared = [];
        foreach ($rows as $row) {
            $signal = $row['signal_type'] . ':' . $row['signal_hash'];
            if ($row['quarantined_at'] !== null) {
                $shared[$signal] = true;
            } elseif ($row['signal_type'] === 'cust' || $browsers[(int) $row['click_id']] === 1) {
                $found[$signal] = true;
            }
        }

        return [$found, $shared];
    }

    /**
     * @param list<int> $clicks
     * @return array<int, true> the customers these clicks' rows name, proved or not
     */
    private function customersOf(int $userId, array $clicks): array
    {
        if ($clicks === []) {
            return [];
        }
        $in = implode(',', $clicks);

        return $this->set("SELECT DISTINCT customer_id AS id FROM 202_conversion_logs WHERE user_id = ? AND customer_id > 0 AND click_id IN ($in)", $userId)
            + $this->set('SELECT DISTINCT ct.customer_id AS id FROM 202_clicks_tracking AS ct JOIN 202_clicks AS c ON c.click_id = ct.click_id'
                . " WHERE c.user_id = ? AND ct.customer_id > 0 AND ct.click_id IN ($in)", $userId)
            + $this->set("SELECT customer_id AS id FROM 202_customers WHERE user_id = ? AND first_click_id IN ($in)", $userId);
    }

    /** @return array<string, true> what a click carries when the account's server names this customer on it */
    private function aliasSignals(int $userId, int $customerId): array
    {
        $signals = [];
        $stmt = $this->conn->prepareWrite('SELECT alias_type, alias_value FROM 202_customer_aliases WHERE user_id = ? AND customer_id = ?'
            . " UNION SELECT 'email_sha256', LOWER(HEX(email_hash)) FROM 202_customers WHERE user_id = ? AND customer_id = ? AND email_hash IS NOT NULL");
        $this->conn->bind($stmt, 'iiii', [$userId, $customerId, $userId, $customerId]);
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $canonical = CustomerId::canonical((string) $row['alias_value'], (string) $row['alias_type']);
            if ($canonical !== null) {
                $signals += $this->customerSignals($userId, $canonical);
            }
        }

        return $signals;
    }

    /** @return array<string, true> */
    private function customerSignals(int $userId, string $canonical): array
    {
        return array_fill_keys(array_map(
            static fn (string $hash): string => 'cust:' . $hash,
            $this->keys->hashesIfAny($userId, new IdentitySignal(SignalType::CUSTOMER, $canonical))
        ), true);
    }

    /**
     * The account's clicks these signals were seen on: not one another
     * browser made too, unless $any.
     *
     * @param array<string, true> $signals
     * @param list<int> $stripped
     * @return array<int, true>
     */
    private function clicksOfSignals(int $userId, array $signals, bool $any, array $stripped): array
    {
        $found = [];
        $browsers = $this->hashList('vid', $signals);
        $own = $any ? '' : " AND ((SELECT COUNT(*) FROM 202_identity_observations AS b WHERE b.click_id = o.click_id AND b.signal_type = 'vid') < 2"
            . " OR NOT EXISTS (SELECT 1 FROM 202_identity_observations AS b WHERE b.click_id = o.click_id AND b.signal_type = 'vid'"
            . " AND b.signal_hash NOT IN ($browsers)))";
        foreach (['vid' => $browsers, 'cust' => $this->hashList('cust', $signals)] as $type => $in) {
            // The hash is keyed by the account; the join proves the click is still its.
            $found += $this->set('SELECT DISTINCT o.click_id AS id FROM 202_identity_observations AS o JOIN 202_clicks AS c'
                . " ON c.click_id = o.click_id AND c.user_id = ? WHERE o.signal_type = '$type' AND o.signal_hash IN ($in)" . $own . $this->except($stripped)
                . ' ORDER BY o.click_id' . $this->limit(), $userId);
        }

        return $found;
    }

    /**
     * The clicks only an unproved link gives these: a customer's conversions,
     * the graph's visitor (which a landing page's id joins too), and those of
     * the person's signals another browser made as well.
     *
     * @param array<int, true> $clicks
     * @param array<int, true> $customers
     * @param array<string, true> $signals
     * @param list<int> $stripped
     * @return array<int, true>
     */
    private function unprovedClicks(int $userId, array $clicks, array $customers, array $signals, array $stripped): array
    {
        $found = $this->clicksOfSignals($userId, $signals, true, $stripped);
        $not = $this->except($stripped);
        if ($customers !== []) {
            $in = implode(',', array_keys($customers));
            $found += $this->set('SELECT DISTINCT c.click_id AS id FROM 202_conversion_logs AS cl JOIN 202_clicks AS c ON c.click_id = cl.click_id AND c.user_id = cl.user_id'
                . " WHERE cl.user_id = ? AND cl.customer_id IN ($in)" . $not . $this->limit(), $userId);
            $found += $this->set('SELECT DISTINCT c.click_id AS id FROM 202_clicks AS c JOIN 202_clicks_tracking AS ct ON ct.click_id = c.click_id'
                . " WHERE c.user_id = ? AND ct.customer_id IN ($in)" . $not . $this->limit(), $userId);
            $found += $this->set('SELECT DISTINCT c.click_id AS id FROM 202_customers AS cu JOIN 202_clicks AS c ON c.click_id = cu.first_click_id AND c.user_id = cu.user_id'
                . " WHERE cu.user_id = ? AND cu.customer_id IN ($in)" . $not . $this->limit(), $userId);
        }
        $keys = $clicks === [] ? [] : $this->set('SELECT DISTINCT visitor_key AS id FROM 202_clicks_visitor WHERE user_id = ? AND click_id IN ('
            . implode(',', array_keys($clicks)) . ')', $userId);
        foreach (['vid', 'cust'] as $type) {
            $keys += $this->set("SELECT DISTINCT visitor_key AS id FROM 202_identity_signals WHERE user_id = ? AND signal_type = '$type' AND visitor_key > 0"
                . ' AND quarantined_at IS NULL AND signal_hash IN (' . $this->hashList($type, $signals) . ')', $userId);
        }
        foreach (array_keys($keys) as $key) {
            $keys += array_fill_keys((new IdentityGraph($this->conn))->keysOfPerson($userId, $key), true);
        }
        if ($keys !== []) {
            $found += $this->set('SELECT DISTINCT c.click_id AS id FROM 202_clicks_visitor AS cv JOIN 202_clicks AS c ON c.click_id = cv.click_id AND c.user_id = cv.user_id'
                . ' WHERE cv.user_id = ? AND cv.visitor_key IN (' . implode(',', array_keys($keys)) . ')' . $not . $this->limit(), $userId);
        }

        return $found;
    }

    /**
     * One kind's hashes as SQL literals; '' (which no hash is) when there is none.
     *
     * @param array<string, true> $signals
     */
    private function hashList(string $type, array $signals): string
    {
        $hashes = ["''"];
        foreach (array_keys($signals) as $signal) {
            if (preg_match('/^(vid|cust):([0-9a-f]{64})$/D', $signal, $parts) !== 1) {
                throw new \UnexpectedValueException('a stored privacy request names a signal that is not a hash');
            }
            if ($parts[1] === $type) {
                $hashes[] = "'" . $parts[2] . "'";
            }
        }

        return implode(',', $hashes);
    }

    /** @param list<int> $clicks */
    private function except(array $clicks): string
    {
        return $clicks === [] ? '' : ' AND c.click_id NOT IN (' . implode(',', $clicks) . ')';
    }

    /**
     * @param list<int> $clicks
     * @return array<int, true> those still stored, and the account's
     */
    private function live(int $userId, array $clicks): array
    {
        return $clicks === [] ? [] : $this->set('SELECT DISTINCT click_id AS id FROM 202_clicks WHERE user_id = ? AND click_id IN ('
            . implode(',', $clicks) . ')', $userId);
    }

    /**
     * The person's clicks an app install was matched to: ClickDeletion does
     * not delete these, so their links and address go and the click stays.
     *
     * @param list<int> $clicks
     * @return list<int>
     */
    public function clicksWithInstalls(int $userId, array $clicks): array
    {
        $named = [];
        foreach (array_chunk($clicks, ClickDeletion::MAX_CLICKS) as $part) {
            $named = [...$named, ...array_keys($this->deletion()->namedByInstalls($userId, $part))];
        }

        return array_map('intval', $named);
    }

    /**
     * @param array{clicks: list<int>, customers: list<int>, signals: list<string>, complete: bool} $person
     * @return array{delete: array<string, int>, kept: list<array{what: string, count: int, why: string}>}
     */
    public function preview(int $userId, array $person): array
    {
        $installs = $this->clicksWithInstalls($userId, $person['clicks']);
        $customers = $person['complete'] ? $person['customers'] : [];
        $totals = ['clicks' => count($person['clicks']) - count($installs), 'conversions' => 0, 'customers' => count($customers), 'identity_signals' => 0];
        $signals = array_fill_keys($person['signals'], true);
        $own = "(signal_type = 'vid' AND signal_hash IN (" . $this->hashList('vid', $signals) . "))"
            . " OR (signal_type = 'cust' AND signal_hash IN (" . $this->hashList('cust', $signals) . '))';
        if ($person['clicks'] !== []) {
            $in = implode(',', $person['clicks']);
            $totals['conversions'] = $this->count("SELECT COUNT(*) AS n FROM 202_conversion_logs WHERE user_id = ? AND deleted = 0 AND click_id IN ($in)", $userId);
            $own .= " OR (signal_type = 'lpid' AND signal_hash IN (SELECT signal_hash FROM 202_identity_observations WHERE signal_type = 'lpid' AND click_id IN ($in)))";
        }
        $totals['identity_signals'] = $this->count("SELECT COUNT(*) AS n FROM 202_identity_signals WHERE user_id = ? AND withdrawn_at IS NULL AND ($own)", $userId);

        return ['delete' => $totals, 'kept' => $this->kept($userId, $person['clicks'], $customers, $installs)];
    }

    /**
     * Deletes the person's clicks and, once all of them fit in $person, the
     * customers. The caller keeps $person first: with its clicks gone, only
     * its signals find what is left. $erased hears of each customer, in the
     * transaction that finishes them.
     *
     * @param array{clicks: list<int>, customers: list<int>, signals: list<string>, complete: bool} $person
     * @param \Closure(int): void $erased
     * @return array{delete: array<string, int>, kept: list<array{what: string, count: int, why: string}>, stripped: list<int>}
     */
    public function delete(int $userId, array $person, \Closure $erased): array
    {
        $answer = $this->preview($userId, $person);
        $installs = $this->clicksWithInstalls($userId, $person['clicks']);
        foreach (array_chunk(array_values(array_diff($person['clicks'], $installs)), ClickDeletion::MAX_CLICKS) as $part) {
            // Before the click: a click already gone is not found again.
            $this->blankConversions($userId, $part);
            $this->deletion()->delete($userId, $part);
        }
        foreach ($installs as $clickId) {
            $this->blankInstallClick($userId, $clickId);
        }
        $this->blankConversions($userId, $installs);
        if ($person['complete']) {
            foreach ($person['customers'] as $customerId) {
                $this->eraseCustomer($userId, $customerId, $erased);
            }
        }
        $this->conn->transaction(fn (): array => (new IdentityGraph($this->conn))->forgetClicks($userId, $installs));

        return $answer + ['stripped' => $installs];
    }

    /**
     * The person's own signals, once nothing they find is left.
     *
     * @param list<string> $signals
     */
    public function forgetSignals(int $userId, array $signals): void
    {
        $this->conn->transaction(fn () => (new IdentityGraph($this->conn))->forgetSignals(
            $userId,
            array_map(static fn (string $signal): array => explode(':', $signal, 2), $signals)
        ));
    }

    /** @param \Closure(int): void $erased */
    private function eraseCustomer(int $userId, int $customerId, \Closure $erased): void
    {
        $customers = new MysqlCustomerRepository($this->conn);
        $crm = new MysqlCustomerCrmRepository($this->conn, $customers, new MysqlCustomerFieldRepository($this->conn));
        $stmt = $this->conn->prepareWrite("SELECT 1 AS one FROM 202_customers WHERE user_id = ? AND customer_id = ? AND status <> 'anonymized'");
        $this->conn->bind($stmt, 'ii', [$userId, $customerId]);
        if ($this->conn->fetchOne($stmt) !== null) {
            $crm->erase($userId, $customerId);
        }
        // On its own after erase(), so a stop between the two is finished by sending the request again.
        $this->conn->transaction(function () use ($userId, $customerId, $erased): void {
            $this->deleteDeliveries($userId, 'customer_id', [$customerId]);
            // As DELETE /ltv/customers/{id} says it, so a CRM that copies the customer hears of it.
            (new MysqlWebhookRepository($this->conn))->enqueue($userId, 'customer.updated', ['customer_id' => $customerId, 'erased' => true]);
            $erased($customerId);
        });
    }

    /**
     * Webhook deliveries that name these records, sent or waiting. An event
     * of the EventBridge has its fields one level down.
     *
     * @param list<int> $ids
     */
    private function deleteDeliveries(int $userId, string $field, array $ids): void
    {
        $in = "('" . implode("','", array_map('intval', $ids)) . "')";
        $at = static fn (string $path): string => "IF(JSON_VALID(payload), JSON_UNQUOTE(JSON_EXTRACT(payload, '$" . $path . '.' . $field . "')), '') IN $in";
        $named = '(' . $at('.data') . ' OR ' . $at('.data.payload') . ')';
        // The queue of before 1.9.80 first: what the dispatcher moves from it meanwhile is then in the new one.
        foreach ([
            'SELECT delivery_id FROM 202_ltv_webhook_deliveries WHERE user_id = ? AND ' . $named
                => 'DELETE FROM 202_ltv_webhook_deliveries WHERE delivery_id = ? AND user_id = ?',
            "SELECT delivery_id FROM 202_outbox WHERE user_id = ? AND channel = 'webhook' AND " . $named
                => 'DELETE FROM 202_outbox WHERE delivery_id = ? AND user_id = ?',
        ] as $select => $delete) {
            $stmt = $this->conn->prepareWrite($select);
            $this->conn->bind($stmt, 'i', [$userId]);
            $deliveries = array_map('intval', array_column($this->conn->fetchAll($stmt), 'delivery_id'));
            (new Outbox($this->conn))->eachByKey($delete, $userId, $deliveries);
        }
    }

    /**
     * A conversion's row stays after its click is deleted, marked deleted:
     * the visitor's address and browser go, and what is kept of the requests that sent it.
     *
     * @param list<int> $clicks
     */
    private function blankConversions(int $userId, array $clicks): void
    {
        if ($clicks === []) {
            return;
        }
        $in = implode(',', $clicks);
        $this->conn->transaction(function () use ($userId, $clicks, $in): void {
            $this->deleteDeliveries($userId, 'click_id', $clicks);
            $markers = "'subid-upload', 'revenue-upload', '" . InboundReplay::USER_AGENT . "'";
            $stmt = $this->conn->prepareWrite("UPDATE 202_conversion_logs SET ip = '', user_agent = IF(user_agent IN ($markers), user_agent, '')"
                . " WHERE user_id = ? AND click_id IN ($in)");
            $this->conn->bind($stmt, 'i', [$userId]);
            $this->conn->executeUpdate($stmt);
            $stmt = $this->conn->prepareWrite('DELETE FROM 202_inbound_log WHERE user_id = ? AND click_id IN (' . $in . ')');
            $this->conn->bind($stmt, 'i', [$userId]);
            $this->conn->executeUpdate($stmt);
            $stmt = $this->conn->prepareWrite('DELETE FROM 202_postback_queue WHERE user_id = ? AND click_id IN (' . $in . ')');
            $this->conn->bind($stmt, 'i', [$userId]);
            $this->conn->executeUpdate($stmt);
        });
    }

    private function blankInstallClick(int $userId, int $clickId): void
    {
        $stmt = $this->conn->prepareWrite('SELECT DISTINCT ca.ip_id, ' . IpAddressSql::address('ip', 'ip6') . ' AS address'
            . ' FROM 202_clicks AS c JOIN 202_clicks_advance AS ca ON ca.click_id = c.click_id JOIN 202_ips AS ip ON ip.ip_id = ca.ip_id'
            . IpAddressSql::join('ip', 'ip6') . ' WHERE c.user_id = ? AND c.click_id = ?');
        $this->conn->bind($stmt, 'ii', [$userId, $clickId]);
        $changes = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $masked = StoredVisitorIp::mask((string) $row['address']);
            if ($masked !== (string) $row['address']) {
                $changes[(int) $row['ip_id']] = (new MysqlLocationRepository($this->conn))->findOrCreateIp($masked);
            }
        }
        $this->conn->transaction(function () use ($userId, $clickId, $changes): void {
            foreach ($changes as $from => $to) {
                (new MysqlClickRepository($this->conn))->shortenAddresses($userId, $from, $to, [$clickId]);
            }
            (new MysqlClickRepository($this->conn))->forgetVisitorDetails($userId, $clickId);
            // What the app sent is read until its checks are over, so an install still being checked keeps it.
            $stmt = $this->conn->prepareWrite("UPDATE 202_app_installs SET remote_ip = '', referrer_raw = NULL, utm_source = NULL, utm_medium = NULL,"
                . ' utm_campaign = NULL, utm_term = NULL, utm_content = NULL, gclid = NULL,'
                . " raw_payload = IF(" . self::BEING_CHECKED . ", raw_payload, '') WHERE user_id = ? AND click_id = ?");
            $this->conn->bind($stmt, 'ii', [$userId, $clickId]);
            $this->conn->executeUpdate($stmt);
        });
    }

    /**
     * @param list<int> $clicks
     * @param list<int> $customers
     * @param list<int> $installs
     * @return list<array{what: string, count: int, why: string}>
     */
    private function kept(int $userId, array $clicks, array $customers, array $installs): array
    {
        $kept = [];
        if ($clicks !== []) {
            $kept[] = ['what' => 'conversion amounts and transaction ids', 'count' => $this->count('SELECT COUNT(*) AS n FROM 202_conversion_logs'
                . ' WHERE user_id = ? AND click_id IN (' . implode(',', $clicks) . ')', $userId),
                'why' => 'your record against the network\'s; the address and browser go'];
        }
        if ($installs !== []) {
            $kept[] = ['what' => 'clicks with an app install', 'count' => count($installs),
                'why' => 'the install\'s goals count from them; their visitor link, ad click ids and referring page go and the address is shortened'];
            $kept[] = ['what' => 'app installs still being checked', 'count' => $this->count('SELECT COUNT(*) AS n FROM 202_app_installs WHERE user_id = ? AND '
                . self::BEING_CHECKED . ' AND click_id IN (' . implode(',', $installs) . ')', $userId),
                'why' => 'the check reads what the app sent; send the click\'s click_id here again once it is over and that goes too'];
        }
        if ($customers !== []) {
            $in = implode(',', $customers);
            $kept[] = ['what' => 'revenue events', 'count' => $this->count("SELECT COUNT(*) AS n FROM 202_revenue_events WHERE user_id = ? AND customer_id IN ($in)", $userId),
                'why' => 'the amounts stay in your totals, under a customer with no name, contact or alias'];
            $kept[] = ['what' => 'subscriptions', 'count' => $this->count("SELECT COUNT(*) AS n FROM 202_subscriptions WHERE user_id = ? AND customer_id IN ($in)", $userId),
                'why' => 'as the revenue events'];
        }

        return array_values(array_filter($kept, static fn (array $row): bool => $row['count'] > 0));
    }

    private function deletion(): ClickDeletion
    {
        return new ClickDeletion($this->conn, new MysqlConversionRepository($this->conn), new ClickRetention($this->conn));
    }

    private function limit(): string
    {
        // One more than is taken, so "there is more" is seen.
        return ' LIMIT ' . ($this->max + 1);
    }

    private function count(string $sql, int $userId): int
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, 'i', [$userId]);

        return (int) ($this->conn->fetchOne($stmt)['n'] ?? throw new \RuntimeException('a count returned no row'));
    }

    /** @return array<int, true> */
    private function set(string $sql, int|string ...$binds): array
    {
        return array_fill_keys($this->ids($sql, ...$binds), true);
    }

    /** @return list<int> */
    private function ids(string $sql, int|string ...$binds): array
    {
        $stmt = $this->conn->prepareWrite($sql);
        $this->conn->bind($stmt, implode('', array_map(static fn (int|string $v): string => is_int($v) ? 'i' : 's', $binds)), $binds);

        return array_map(static fn (array $row): int => (int) $row['id'], $this->conn->fetchAll($stmt));
    }
}
