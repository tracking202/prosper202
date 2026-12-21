<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

use Prosper202\Attribution\CountedAmount;
use Prosper202\Bids\CampaignEconomics;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Destinations\OpenAiAdsDestination;
use Prosper202\Ltv\Payback\PaybackMargin;

/**
 * Puts one conversion through the optimization strategy's rules, reading the
 * ledger as it stands: the refunds and chargebacks recorded against it (its
 * reversals, CountedAmount's rule), the customer's earlier conversions, and
 * the margin that turns its value into profit.
 *
 * A customer is new when none of their earlier conversions (theirs, or of a
 * customer record merged into theirs) goes as the same event type through
 * this destination: a booking before a sale does not make the sale a
 * returning customer's when bookings and sales go as different events. A
 * conversion with no customer recorded counts as new, and says so.
 */
final class Qualifier
{
    /** @var array<int, ?float> the campaign's saved gross margin, by campaign */
    private array $campaignMargins = [];
    /** @var array<int, ?float> the account's Payback margin, by account */
    private array $accountMargins = [];
    /** @var array<int, string> the account's currency, by account (RowCurrency::UNKNOWN without one) */
    private array $accountCurrencies = [];
    /** @var array<int, array{asOf: ?int, counted: ?int}> prefetch()'s counted amounts, by conversion */
    private array $counted = [];
    /** @var array<int, list<int>> prefetch()'s customer and merged records, by customer */
    private array $groups = [];
    /** @var array<int, list<array{campaign: int, paid: bool, time: int, id: int, source: int, oppref: string}>> prefetch()'s first conversion per campaign, kind and traffic, by customer record */
    private array $firsts = [];
    /** @var string|null the traffic scope prefetch()'s first conversions were read for */
    private ?string $firstsScope = null;

    public function __construct(private readonly Connection $conn)
    {
    }

    /**
     * The decision for a conversion row (conv_id, campaign_id, conv_time,
     * click_payout, currency, payable, deleted, superseded_reason,
     * reverses_conv_id, customer_id) under strategy $strategy of a destination with $settings.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $strategy StrategySettings' shape
     * @param array<string, mixed> $conv
     * @param int|null $asOf judge refunds as known at this time (a preview judges each past sale at the end of
     *        its wait); null for every refund recorded now
     */
    public function decide(int $userId, array $settings, array $strategy, array $conv, bool $primary = false, ?int $asOf = null): Decision
    {
        $gross = Amount::toUnits((string) $conv['click_payout']);
        $id = (int) $conv['conv_id'];
        $counted = isset($this->counted[$id]) && $this->counted[$id]['asOf'] === $asOf
            ? $this->counted[$id]['counted']
            : CountedAmount::of($this->conn, $conv, $primary, $asOf);
        $net = $counted ?? 0;
        $campaignId = (int) $conv['campaign_id'];
        [$margin, $source] = $this->margin($userId, $campaignId, $strategy);
        $basis = (string) ($strategy['value'] ?? 'revenue');
        $customer = (int) ($conv['customer_id'] ?? 0);
        $unknown = $customer <= 0;
        $netText = Amount::fromUnits($net);
        if ($counted === null) {
            // Not a sale any more: refunded in full, or no longer payable. Nothing to report.
            return new Decision(false, false, $gross > 0 ? ['refunded'] : [], null, $netText, $unknown, $margin, $source, $basis);
        }
        $reasons = [];
        if ($gross > 0 && $net < $gross) {
            $share = ($gross - $net) * 100 / $gross;
            if ($share >= (int) $strategy['max_refund_pct']) {
                $reasons[] = 'refunded';
            }
        }
        if (($strategy['new_customers_only'] ?? true) === true && !$unknown && $this->returning($userId, $settings, $conv, $customer, $primary)) {
            $reasons[] = 'returning_customer';
        }
        // A decimal(11,5) sale times a margin of at most 100.00000%
        // fits in a signed 64-bit integer. Keep all twelve fractional places
        // until the adapter rounds once at the currency's minor unit.
        $profit = $margin === null ? null : $net * (int) round($margin * 100_000);
        // A free order is still judged against monetary minimums. Amountless
        // steps such as leads and bookings are judged by their own event history.
        $monetary = $gross > 0 || OpenAiAdsDestination::eventType($settings, $campaignId) === 'order_created';
        $thresholds = is_string($strategy['min_value'] ?? null) || is_string($strategy['min_profit'] ?? null);
        if ($monetary && $thresholds && !$this->inAccountCurrency($userId, $conv)) {
            // The minimums are in the account's currency; a sale recorded in another is not compared with them.
            $reasons[] = 'other_currency';
        } elseif ($monetary) {
            if (is_string($strategy['min_value'] ?? null) && $net < Amount::toUnits($strategy['min_value'])) {
                $reasons[] = 'below_min_value';
            }
            if (is_string($strategy['min_profit'] ?? null)) {
                if ($profit === null) {
                    $reasons[] = 'no_margin';
                } elseif (intdiv($profit, 10_000_000) < Amount::toUnits($strategy['min_profit'])) {
                    $reasons[] = 'below_min_profit';
                }
            }
        }
        $amount = match ($basis) {
            'profit' => $profit === null ? null : sprintf('%d.%012d', intdiv($profit, 1_000_000_000_000), $profit % 1_000_000_000_000),
            default => $netText,
        };
        $goal = $reasons === [];
        $send = $goal || ($strategy['others'] ?? 'custom') === 'custom';

        return new Decision($goal, $send, $reasons, $amount, $netText, $unknown, $margin, $source, $basis);
    }

    /**
     * Reads, in a few statements, what decide() reads for each of $convs: their
     * counted amounts (each as of $asOf[conv_id] when given) and their
     * customers' earlier conversions. For a batch of looks at a fixed moment;
     * a send decides with a fresh Qualifier.
     *
     * @param list<array<string, mixed>> $convs rows as for decide()
     * @param array<int, int> $asOf
     * @param array<string, mixed> $settings the destination's settings, as decide() will get them
     */
    public function prefetch(int $userId, array $convs, bool $primary = false, array $asOf = [], array $settings = []): void
    {
        $scope = self::scopeOf($settings);
        if ($this->firstsScope !== $scope) {
            $this->groups = [];
            $this->firsts = [];
            $this->firstsScope = $scope;
        }
        foreach (CountedAmount::ofMany($this->conn, $convs, $primary, $asOf) as $id => $amount) {
            $this->counted[$id] = ['asOf' => $asOf[$id] ?? null, 'counted' => $amount];
        }
        $read = fn (string $sql) => $primary ? $this->conn->prepareWrite($sql) : $this->conn->prepareRead($sql);
        $customers = [];
        foreach ($convs as $conv) {
            $c = (int) ($conv['customer_id'] ?? 0);
            if ($c > 0 && !isset($this->groups[$c])) {
                $customers[$c] = $c;
            }
        }
        $terminals = [];
        foreach (array_chunk(array_values($customers), 500) as $ids) {
            $stmt = $read('SELECT customer_id, COALESCE(merged_into_customer_id, customer_id) AS terminal FROM 202_customers WHERE user_id = ? AND customer_id IN ('
                . implode(',', array_fill(0, count($ids), '?')) . ')');
            $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$userId, ...$ids]);
            foreach ($this->conn->fetchAll($stmt) as $r) {
                $terminals[(int) $r['customer_id']] = (int) $r['terminal'];
            }
        }
        $members = [];
        $wanted = [];
        foreach ($customers as $c) {
            $terminals[$c] ??= $c;
            $wanted[$terminals[$c]] = $terminals[$c];
        }
        foreach (array_chunk(array_values($wanted), 500) as $ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $read('SELECT customer_id, merged_into_customer_id FROM 202_customers WHERE user_id = ? AND (customer_id IN (' . $in . ') OR merged_into_customer_id IN (' . $in . '))');
            $this->conn->bind($stmt, 'i' . str_repeat('i', 2 * count($ids)), [$userId, ...$ids, ...$ids]);
            foreach ($this->conn->fetchAll($stmt) as $r) {
                $id = (int) $r['customer_id'];
                foreach ([$id, (int) ($r['merged_into_customer_id'] ?? 0)] as $t) {
                    if (isset($wanted[$t])) {
                        $members[$t][] = $id;
                    }
                }
            }
        }
        $records = [];
        foreach ($customers as $c) {
            $t = $terminals[$c];
            $this->groups[$c] = array_values(array_unique([$c, $t, ...($members[$t] ?? [])]));
            foreach ($this->groups[$c] as $r) {
                if (!isset($this->firsts[$r])) {
                    $records[$r] = $r;
                }
            }
        }
        foreach (array_chunk(array_values($records), 500) as $ids) {
            foreach ($ids as $r) {
                $this->firsts[$r] = [];
            }
            // Every conversion of these records that returning() could count, with the
            // traffic facts its scope check reads; only the first of each campaign,
            // kind (paid or free) and traffic is kept: an earlier conversion of that
            // kind and traffic exists exactly when the first one comes before.
            $stmt = $read('SELECT cl.customer_id, cl.campaign_id, cl.click_payout > 0 AS paid, cl.conv_time AS t, cl.conv_id AS id' . self::trafficColumns($scope) . ' FROM 202_conversion_logs cl
                WHERE cl.user_id = ? AND cl.customer_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
                  AND cl.deleted = 0 AND cl.payable = 1 AND cl.click_payout >= 0
                  AND cl.superseded_by IS NULL AND cl.superseded_reason IS NULL AND cl.reverses_conv_id IS NULL');
            $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$userId, ...$ids]);
            $first = [];
            foreach ($this->conn->fetchAll($stmt) as $r) {
                $row = [
                    'campaign' => (int) $r['campaign_id'], 'paid' => (int) $r['paid'] === 1, 'time' => (int) $r['t'], 'id' => (int) $r['id'],
                    'source' => (int) ($r['traffic_source'] ?? 0), 'oppref' => trim((string) ($r['oppref'] ?? '')),
                ];
                // Only whether an oppref is there decides an oppref scope.
                $key = $r['customer_id'] . ':' . $row['campaign'] . ':' . ($row['paid'] ? 1 : 0) . ':' . $row['source'] . ':' . ($row['oppref'] !== '' ? 1 : 0);
                $held = $first[$key] ?? null;
                if ($held === null || $row['time'] < $held[1]['time'] || ($row['time'] === $held[1]['time'] && $row['id'] < $held[1]['id'])) {
                    $first[$key] = [(int) $r['customer_id'], $row];
                }
            }
            foreach ($first as [$record, $row]) {
                $this->firsts[$record][] = $row;
            }
        }
    }

    /**
     * The gross margin, in percent, that turns a sale of $campaignId into
     * profit, and where it came from: the strategy's own, else the campaign's
     * saved economics (Analyze › Target Bids), else the account's Payback
     * margin; [null, null] when none is set.
     *
     * @param array<string, mixed> $strategy
     * @return array{0: ?float, 1: ?string}
     */
    public function margin(int $userId, int $campaignId, array $strategy): array
    {
        $own = $strategy['margin_pct'] ?? null;
        if (is_int($own) || is_float($own)) {
            return [(float) $own, 'destination'];
        }
        if (!array_key_exists($campaignId, $this->campaignMargins)) {
            $saved = (new CampaignEconomics($this->conn))->load($userId, $campaignId);
            $this->campaignMargins[$campaignId] = $saved['gross_margin_pct'] ?? null;
        }
        if ($this->campaignMargins[$campaignId] !== null) {
            return [$this->campaignMargins[$campaignId], 'campaign'];
        }
        if (!array_key_exists($userId, $this->accountMargins)) {
            $this->accountMargins[$userId] = (new PaybackMargin($this->conn))->saved($userId);
        }

        return $this->accountMargins[$userId] !== null ? [$this->accountMargins[$userId], 'account'] : [null, null];
    }

    /**
     * Whether the row's recorded currency is the account's; false when either
     * is not known, so a minimum is never compared across currencies.
     *
     * @param array<string, mixed> $conv
     */
    private function inAccountCurrency(int $userId, array $conv): bool
    {
        if (!array_key_exists('currency', $conv)) {
            throw new \InvalidArgumentException('a conversion row judged against a minimum needs its currency');
        }
        $row = RowCurrency::read($conv['currency']);
        if (!array_key_exists($userId, $this->accountCurrencies)) {
            $this->accountCurrencies[$userId] = RowCurrency::ofAccount($this->conn, $userId);
        }
        $account = $this->accountCurrencies[$userId];

        return $row !== RowCurrency::UNKNOWN && $account !== RowCurrency::UNKNOWN && $row === $account;
    }

    /**
     * Whether the customer has an earlier conversion that this destination
     * sends as the same event type as this one.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $conv
     */
    private function returning(int $userId, array $settings, array $conv, int $customerId, bool $primary): bool
    {
        if (isset($this->groups[$customerId]) && self::scopeOf($settings) === $this->firstsScope) {
            return $this->returningPrefetched($settings, $conv, $this->groups[$customerId]);
        }
        $read = fn (string $sql) => $primary ? $this->conn->prepareWrite($sql) : $this->conn->prepareRead($sql);
        // A merged record's conversions keep its id; the merge leaves a pointer one step deep.
        $stmt = $read('SELECT COALESCE(merged_into_customer_id, customer_id) AS terminal FROM 202_customers WHERE customer_id = ? AND user_id = ? LIMIT 1');
        $this->conn->bind($stmt, 'ii', [$customerId, $userId]);
        $row = $this->conn->fetchOne($stmt);
        $terminal = $row === null ? $customerId : (int) $row['terminal'];
        $stmt = $read('SELECT customer_id FROM 202_customers WHERE user_id = ? AND (customer_id = ? OR merged_into_customer_id = ?)');
        $this->conn->bind($stmt, 'iii', [$userId, $terminal, $terminal]);
        $ids = array_values(array_unique([$customerId, $terminal, ...array_map(static fn (array $r): int => (int) $r['customer_id'], $this->conn->fetchAll($stmt))]));
        $type = OpenAiAdsDestination::eventType($settings, (int) $conv['campaign_id']);
        $campaigns = is_array($settings['campaign_ids'] ?? null) ? array_values(array_filter($settings['campaign_ids'], 'is_int')) : [];
        // A previous free order makes another free order a repeat. Only
        // the first paid order gets to disregard its free predecessors.
        $paidOrder = $type === 'order_created' && Amount::toUnits((string) $conv['click_payout']) > 0;
        // Preserve the same traffic facts as TrafficSourcePixels::clickTokens
        // until scope has been checked. A campaign can span several sources.
        // Use the first visit for the source and the maximum stored oppref
        // on a click, without issuing one additional query per prior order.
        $traffic = self::trafficColumns(self::scopeOf($settings));
        // Bound each query, never the history. A later merged record or
        // campaign may be the only one in this destination's scope.
        foreach (array_chunk($ids, 500) as $chunk) {
            $stmt = $read('SELECT DISTINCT cl.campaign_id' . $traffic . ' FROM 202_conversion_logs cl
                WHERE cl.user_id = ? AND cl.customer_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
                  AND cl.deleted = 0 AND cl.payable = 1 AND cl.click_payout ' . ($paidOrder ? '>' : '>=') . ' 0
                  AND cl.superseded_by IS NULL AND cl.superseded_reason IS NULL AND cl.reverses_conv_id IS NULL AND cl.conv_id <> ?
                  AND (cl.conv_time < ? OR (cl.conv_time = ? AND cl.conv_id < ?))');
            $convTime = (int) $conv['conv_time'];
            $convId = (int) $conv['conv_id'];
            $this->conn->bind($stmt, 'i' . str_repeat('i', count($chunk)) . 'iiii', [$userId, ...$chunk, $convId, $convTime, $convTime, $convId]);
            foreach ($this->conn->fetchAll($stmt) as $earlier) {
                $campaign = (int) $earlier['campaign_id'];
                if ($campaigns !== [] && !in_array($campaign, $campaigns, true)) {
                    continue;
                }
                if (OpenAiAdsDestination::scopeRefusal(
                    $settings,
                    (int) ($earlier['traffic_source'] ?? 0),
                    trim((string) ($earlier['oppref'] ?? ''))
                ) !== null) {
                    continue;
                }
                if (OpenAiAdsDestination::eventType($settings, $campaign) === $type) {
                    return true;
                }
            }
        }

        return false;
    }
    /**
     * returning() over prefetch()'s first conversions.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $conv
     * @param list<int> $ids the customer's records
     */
    private function returningPrefetched(array $settings, array $conv, array $ids): bool
    {
        $type = OpenAiAdsDestination::eventType($settings, (int) $conv['campaign_id']);
        $campaigns = is_array($settings['campaign_ids'] ?? null) ? array_values(array_filter($settings['campaign_ids'], 'is_int')) : [];
        $paidOrder = $type === 'order_created' && Amount::toUnits((string) $conv['click_payout']) > 0;
        $time = (int) $conv['conv_time'];
        $id = (int) $conv['conv_id'];
        foreach ($ids as $record) {
            foreach ($this->firsts[$record] ?? [] as $first) {
                if ($paidOrder && !$first['paid']) {
                    continue;
                }
                if ($first['time'] > $time || ($first['time'] === $time && $first['id'] >= $id)) {
                    continue;
                }
                if ($campaigns !== [] && !in_array($first['campaign'], $campaigns, true)) {
                    continue;
                }
                if (OpenAiAdsDestination::scopeRefusal($settings, $first['source'], $first['oppref']) !== null) {
                    continue;
                }
                if (OpenAiAdsDestination::eventType($settings, $first['campaign']) === $type) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string, mixed> $settings */
    private static function scopeOf(array $settings): string
    {
        $scope = $settings['scope'] ?? 'oppref';

        return is_string($scope) ? $scope : '?';
    }

    /**
     * The traffic facts a conversion's scope check reads, as columns of a
     * select over 202_conversion_logs cl. The same facts as
     * TrafficSourcePixels::clickTokens: the first visit's source, and the
     * largest stored oppref on the click.
     */
    private static function trafficColumns(string $scope): string
    {
        return match ($scope) {
            'source' => ', (SELECT pa.ppc_account_id FROM 202_clicks c
                LEFT JOIN 202_ppc_accounts pa ON pa.user_id = c.user_id AND pa.ppc_account_id = c.ppc_account_id
                WHERE c.click_id = cl.click_id AND c.user_id = cl.user_id
                ORDER BY c.click_time ASC LIMIT 1) AS traffic_source',
            'oppref' => ', (SELECT MAX(g.oppref) FROM 202_google g
                WHERE g.click_id = cl.click_id AND EXISTS (SELECT 1 FROM 202_clicks c
                    WHERE c.click_id = cl.click_id AND c.user_id = cl.user_id)) AS oppref',
            default => '',
        };
    }
}
