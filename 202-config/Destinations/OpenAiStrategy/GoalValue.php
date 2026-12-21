<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

use Prosper202\Attribution\CountedAmount;
use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\MinorUnits;
use Prosper202\Destinations\OpenAiAdsDestination;

/**
 * What one goal event is worth in profit, measured on the install's own
 * sales, and the target cost per conversion that follows: for each event
 * type the destination sends as a goal.
 *
 * A sale goal (most goal events carry money) is worth the profit of the
 * qualifying sale itself, over sales old enough that their wait is
 * over. A step goal (a booking, a lead: most carry no money) is worth the
 * profit of the customer's paid sales within FOLLOW days after it, over
 * steps old enough for those days to have passed; a step with no customer
 * recorded cannot be followed and is counted apart. Values are grouped by
 * customer for the 80% range (Ranges::mean()).
 *
 * The suggested target is the low end of that range less KEEP_PCT kept as
 * profit, so a target set from it pays for itself on most readings of the
 * data; breakeven is the average. Below MIN_EVENTS goal events no figure
 * is measured and the answer says how many more are needed. With no margin
 * known for a campaign involved there is no profit to measure, and the
 * answer says so rather than reading revenue as profit.
 */
final class GoalValue
{
    public const int DAYS = 90;
    public const int FOLLOW = 90;
    public const int CAP = 1000;
    public const int MIN_EVENTS = 30;
    public const float KEEP_PCT = 30.0;
    /** The most a target is moved in one change, in percent, and the days to wait between changes (Prosper202's rule of thumb). */
    public const int STEP_PCT = 20;
    public const int STEP_DAYS = 7;
    /** Amount's units in one currency unit. */
    private const int UNIT = 10 ** Amount::SCALE;

    private Qualifier $qualifier;

    public function __construct(private readonly Connection $conn, private readonly DestinationQueue $queue)
    {
        $this->qualifier = new Qualifier($conn);
    }

    /**
     * @param array<string, mixed> $destination a ChatGPT Ads destination, as DestinationStore loads it for sending
     * @param array<string, mixed> $strategy StrategySettings' shape
     * @return list<array<string, mixed>> one entry per event type
     */
    public function read(array $destination, array $strategy, int $now): array
    {
        if (!$destination['adapter'] instanceof OpenAiAdsDestination) {
            throw new \LogicException('a goal value is measured only for a ChatGPT Ads destination');
        }
        $userId = (int) $destination['user_id'];
        $settings = $destination['settings'];
        $currency = RowCurrency::knownOf($this->conn, $userId);
        $strategy['value'] = 'profit';
        $scope = is_array($settings['campaign_ids'] ?? null) ? array_values(array_filter($settings['campaign_ids'], 'is_int')) : [];
        $hold = (int) $strategy['hold_days'];
        $recent = $this->judged($destination, $strategy, $now - self::DAYS * 86400, $now - $hold * 86400);
        $mature = $this->judged($destination, $strategy, $now - (self::DAYS + self::FOLLOW) * 86400, $now - self::FOLLOW * 86400);
        $types = array_unique([...array_keys($recent), ...array_keys($mature)]);
        sort($types);
        $out = [];
        foreach ($types as $type) {
            $events = $recent[$type] ?? [];
            // Historical evidence can identify the event type, but cannot
            // substitute for recent sales when pricing a new target.
            $sample = $events !== [] ? $events : $mature[$type];
            $withMoney = count(array_filter($sample, static fn (array $e): bool => $e['gross'] > 0));
            $isSale = $type === 'order_created' || $withMoney * 2 >= count($sample);
            $seed = crc32($destination['destination_id'] . ':' . $type);
            $out[] = $isSale
                ? $this->sale($userId, $type, $events, $mature[$type] ?? [], $currency, $seed, $strategy, $scope)
                : $this->step($userId, $type, $mature[$type] ?? [], $currency, $seed, $strategy, $scope);
        }

        return $out;
    }

    /**
     * The goal events among the destination's sales between $from and $to
     * (newest CAP), by event type: conv_id, time, customer, gross, retained profit.
     *
     * @param array<string, mixed> $destination
     * @param array<string, mixed> $strategy
     * @return array<string, list<array{conv_id: int, time: int, customer: int, gross: int, currency: string, profit: ?float}>>
     */
    private function judged(array $destination, array $strategy, int $from, int $to): array
    {
        $userId = (int) $destination['user_id'];
        $settings = $destination['settings'];
        $campaigns = is_array($settings['campaign_ids'] ?? null) ? array_values(array_filter($settings['campaign_ids'], 'is_int')) : [];
        $stmt = $this->conn->prepareRead('SELECT cl.conv_id, cl.conv_time, cl.campaign_id, cl.click_payout, cl.currency,'
            . ' COALESCE(c.merged_into_customer_id, cl.customer_id) AS customer_id'
            . ', cl.payable, cl.deleted, cl.superseded_reason, cl.reverses_conv_id'
            . ' FROM 202_conversion_logs cl LEFT JOIN 202_customers c ON c.user_id = cl.user_id AND c.customer_id = cl.customer_id'
            . ' WHERE cl.user_id = ? AND cl.conv_time >= ? AND cl.conv_time <= ? AND cl.deleted = 0'
            . ' AND cl.superseded_by IS NULL AND cl.reverses_conv_id IS NULL AND cl.payable = 1 AND cl.click_payout >= 0'
            . ($campaigns === [] ? '' : ' AND cl.campaign_id IN (' . implode(',', array_fill(0, count($campaigns), '?')) . ')')
            . ' ORDER BY cl.conv_time DESC, cl.conv_id DESC LIMIT ' . self::CAP);
        $this->conn->bind($stmt, 'iii' . str_repeat('i', count($campaigns)), [$userId, $from, $to, ...$campaigns]);
        $out = [];
        $rows = $this->conn->fetchAll($stmt);
        $looks = $this->queue->strategyLooks($destination, array_map(static fn (array $r): int => (int) $r['conv_id'], $rows), $strategy);
        $goals = array_values(array_filter($rows, static function (array $row) use ($looks): bool {
            $look = $looks[(int) $row['conv_id']];
            return $look['kind'] === 'decided' && $look['decision']->goal;
        }));
        // The hold decides which goals were sent. Later reversals change
        // what those goals earned, including zero for a full refund.
        $counted = CountedAmount::ofMany($this->conn, $goals);
        foreach ($goals as $row) {
            $look = $looks[(int) $row['conv_id']];
            $type = OpenAiAdsDestination::eventType($settings, (int) $row['campaign_id']);
            $margin = $look['decision']->marginPct;
            $retained = $counted[(int) $row['conv_id']] ?? 0;
            $out[$type][] = [
                'conv_id' => (int) $row['conv_id'],
                'time' => (int) $row['conv_time'],
                'customer' => (int) ($row['customer_id'] ?? 0),
                'gross' => Amount::toUnits((string) $row['click_payout']),
                'currency' => (string) $row['currency'],
                'profit' => $margin === null ? null : $retained * $margin / 100 / self::UNIT,
            ];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $events goal sales whose wait is over
     * @param list<array<string, mixed>> $mature goal sales old enough to follow for FOLLOW days
     * @param array<string, mixed> $strategy
     * @param list<int> $scope
     * @return array<string, mixed>
     */
    private function sale(int $userId, string $type, array $events, array $mature, string $currency, int $seed, array $strategy, array $scope): array
    {
        $answer = self::blank($type, 'sale');
        [$groups, $answer['other_currency'], $noMargin] = $this->profits($events, $currency, static fn (array $e): array => []);
        $answer['events'] = array_sum(array_map('count', $groups));
        $answer['customers'] = count($groups);
        if ($noMargin > 0) {
            return self::noMargin($answer, $noMargin);
        }
        $answer = self::priced($answer, $groups, $seed, $currency);
        // Repeat purchases within FOLLOW days, for those old enough to have had them: shown, not used for the target.
        if (count($mature) >= self::MIN_EVENTS) {
            $credited = array_fill_keys(array_column($mature, 'conv_id'), true);
            $repeats = function (array $e) use ($userId, $currency, $strategy, $scope, &$credited): array {
                $extra = array_diff_key($this->later($userId, $e, $currency, $strategy, $scope), $credited);
                $credited += array_fill_keys(array_keys($extra), true);

                return array_values($extra);
            };
            [$withRepeats, , $missing] = $this->profits($mature, $currency, $repeats);
            if ($missing === 0 && array_sum(array_map('count', $withRepeats)) >= self::MIN_EVENTS) {
                $r = Ranges::mean($withRepeats, $seed + 1);
                $answer['with_repeats'] = ['days' => self::FOLLOW, 'events' => $r['events'], 'mean' => self::money($r['mean']), 'low' => self::money($r['low']), 'high' => self::money($r['high'])];
                $answer['notes'][] = 'Counting each customer\'s repeat purchases within ' . self::FOLLOW . ' days, a goal sale is worth about '
                    . self::money($r['mean']) . ' ' . $currency . ' in profit. '
                    . (($strategy['new_customers_only'] ?? true)
                        ? 'The target uses profit from the first qualifying sale for each known customer.'
                        : 'The target uses profit per goal sale, including qualifying repeat orders.');
            }
        }

        return self::finish($answer, $currency, $strategy);
    }

    /**
     * @param list<array<string, mixed>> $steps goal steps old enough to follow for FOLLOW days
     * @param array<string, mixed> $strategy
     * @param list<int> $scope
     * @return array<string, mixed>
     */
    private function step(int $userId, string $type, array $steps, string $currency, int $seed, array $strategy, array $scope): array
    {
        $answer = self::blank($type, 'step');
        $known = [];
        foreach ($steps as $s) {
            if ($s['customer'] > 0) {
                $known[] = $s;
            } else {
                $answer['steps_without_customer']++;
            }
        }
        $closed = 0;
        $groups = [];
        $noMargin = 0;
        // judged() orders by descending time and ID. Credit each later
        // purchase to the most recent eligible step for this goal type.
        $credited = [];
        foreach ($known as $s) {
            $value = 0.0;
            $sales = array_diff_key($this->later($userId, $s, $currency, $strategy, $scope), $credited);
            foreach ($sales as $saleId => $sale) {
                $credited[$saleId] = true;
                if ($sale === null) {
                    $noMargin++;
                    continue;
                }
                $value += $sale;
            }
            if ($sales !== []) {
                $closed++;
            }
            $groups[$s['customer']][] = $value;
        }
        $answer['notes'][] = 'Each later purchase counts once, toward the most recent eligible step of this type for the customer.';
        $answer['events'] = count($known);
        $answer['customers'] = count($groups);
        $answer['close_rate_pct'] = $known === [] ? null : round($closed * 100 / count($known), 1);
        if ($answer['steps_without_customer'] > 0) {
            $answer['notes'][] = $answer['steps_without_customer'] . ' of these steps have no customer recorded, so what they led to cannot be followed and they are left out.';
        }
        if ($noMargin > 0) {
            return self::noMargin($answer, $noMargin);
        }
        $answer = self::priced($answer, array_values($groups), $seed, $currency);

        return self::finish($answer, $currency, $strategy);
    }

    /**
     * Each event's profit in the account currency, grouped by customer (an
     * event with no customer is its own group), with $extra added to it
     * (later sales' profits; null for one with no margin). Events in another
     * currency are counted and left out.
     *
     * @param list<array<string, mixed>> $events
     * @param callable(array<string, mixed>): list<?float> $extra
     * @return array{0: list<list<float>>, 1: int, 2: int} groups, other-currency events, events with no margin
     */
    private function profits(array $events, string $currency, callable $extra): array
    {
        $groups = [];
        $other = 0;
        $noMargin = 0;
        foreach ($events as $e) {
            if ($e['currency'] !== $currency) {
                $other++;
                continue;
            }
            $amount = $e['profit'];
            if ($amount === null) {
                $noMargin++;
                continue;
            }
            // A margin product has twelve decimals. Let the final estimate
            // round to money after grouping, without a ledger-scale rounding.
            $value = $amount;
            foreach ($extra($e) as $later) {
                if ($later === null) {
                    $noMargin++;
                    continue 2;
                }
                $value += $later;
            }
            $groups[$e['customer'] > 0 ? 'c' . $e['customer'] : 'e' . $e['conv_id']][] = $value;
        }

        return [array_values($groups), $other, $noMargin];
    }

    /**
     * The profit of each paid sale the event's customer made in the account
     * currency within FOLLOW days after it (refunds recorded now taken off),
     * null for one whose campaign has no margin known. The destination's own
     * margin prices a sale of a campaign it sends ($scope, empty for all).
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed> $strategy
     * @param list<int> $scope
     * @return array<int, ?float> Profit by conversion ID.
     */
    private function later(int $userId, array $event, string $currency, array $strategy, array $scope): array
    {
        if ($event['customer'] <= 0) {
            return [];
        }
        $terminal = $event['customer'];
        $stmt = $this->conn->prepareRead('SELECT customer_id FROM 202_customers WHERE user_id = ? AND (customer_id = ? OR merged_into_customer_id = ?)');
        $this->conn->bind($stmt, 'iii', [$userId, $terminal, $terminal]);
        $ids = array_values(array_unique([$terminal, ...array_map(static fn (array $r): int => (int) $r['customer_id'], $this->conn->fetchAll($stmt))]));
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $after = 0;
            do {
                $stmt = $this->conn->prepareRead('SELECT cl.conv_id, cl.conv_time, cl.campaign_id, cl.click_payout, cl.payable, cl.deleted,'
                    . ' cl.superseded_reason, cl.reverses_conv_id, cl.customer_id, cl.currency FROM 202_conversion_logs cl'
                    . ' WHERE cl.user_id = ? AND cl.customer_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')'
                    . ' AND cl.deleted = 0 AND cl.superseded_by IS NULL AND cl.reverses_conv_id IS NULL AND cl.payable = 1 AND cl.click_payout > 0'
                    . ' AND cl.currency = ? AND cl.conv_time >= ? AND cl.conv_time <= ? AND cl.conv_id > ?'
                    . ' ORDER BY cl.conv_id LIMIT 1000');
                $this->conn->bind($stmt, 'i' . str_repeat('i', count($chunk)) . 'siii', [
                    $userId, ...$chunk, $currency, $event['time'], $event['time'] + self::FOLLOW * 86400, $after,
                ]);
                $page = $this->conn->fetchAll($stmt);
                foreach ($page as $sale) {
                    $after = (int) $sale['conv_id'];
                    if ((int) $sale['conv_time'] === $event['time'] && (int) $sale['conv_id'] <= $event['conv_id']) {
                        continue;
                    }
                    if ((string) $sale['currency'] !== $currency) {
                        continue;
                    }
                    $net = CountedAmount::of($this->conn, $sale);
                    if ($net === null) {
                        continue;
                    }
                    $campaignId = (int) $sale['campaign_id'];
                    [$margin] = $this->qualifier->margin($userId, $campaignId, $scope === [] || in_array($campaignId, $scope, true) ? $strategy : []);
                    $out[$after] = $margin === null ? null : $net * $margin / 100 / self::UNIT;
                }
            } while (count($page) === 1000);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function blank(string $type, string $kind): array
    {
        return [
            'event_type' => $type,
            'kind' => $kind,
            'days' => self::DAYS,
            'events' => 0,
            'customers' => 0,
            'other_currency' => 0,
            'steps_without_customer' => 0,
            'close_rate_pct' => null,
            'value' => null,
            'with_repeats' => null,
            'breakeven' => null,
            'suggested' => null,
            'source' => null,
            'needed' => null,
            'reason' => null,
            'notes' => [],
        ];
    }

    /**
     * @param array<string, mixed> $answer
     * @param list<list<float>> $groups
     * @return array<string, mixed>
     */
    private static function priced(array $answer, array $groups, int $seed, string $currency): array
    {
        $events = array_sum(array_map('count', $groups));
        if ($events < self::MIN_EVENTS) {
            $answer['needed'] = self::MIN_EVENTS - $events;

            return $answer;
        }
        $r = Ranges::mean($groups, $seed);
        $answer['value'] = ['mean' => self::money($r['mean']), 'low' => self::money($r['low']), 'high' => self::money($r['high'])];
        // StrategyRead compares ad groups before formatting the target.
        $answer['breakeven'] = max(0.0, $r['mean']);
        $answer['source'] = 'measured';
        if ($r['low'] > 0) {
            // A spending ceiling must round down. Remove floating-point noise
            // from the sampled mean at exact minor-unit boundaries first.
            $digits = MinorUnits::exponent($currency);
            $scale = 10 ** $digits;
            $units = floor(round($r['low'] * (100 - self::KEEP_PCT) * $scale / 100, 11));
            if ($units >= 1) {
                $answer['suggested'] = number_format($units / $scale, $digits, '.', '');
            } else {
                $answer['reason'] = 'Even the smallest positive ' . $currency . ' target would leave less than '
                    . (int) self::KEEP_PCT . '% of the low end of the profit range.';
            }
        } else {
            $answer['reason'] = 'The 80% range of profit per goal event reaches zero, so the data does not yet show this goal paying for itself at any cost.';
        }

        return $answer;
    }

    /**
     * @param array<string, mixed> $answer
     * @param array<string, mixed> $strategy
     * @return array<string, mixed>
     */
    private static function finish(array $answer, string $currency, array $strategy): array
    {
        if ($answer['other_currency'] > 0) {
            $answer['notes'][] = $answer['other_currency'] . ' goal events in a currency other than the account\'s (' . $currency . ') are left out.';
        }
        if ($answer['needed'] !== null) {
            $answer['reason'] = 'Only ' . $answer['events'] . ' goal events to measure from; ' . $answer['needed'] . ' more are needed before a target can be measured.';
        }
        if ($answer['suggested'] !== null) {
            $answer['notes'][] = 'Set the target at ' . $answer['suggested'] . ' ' . $currency . ' or lower: that keeps ' . (int) self::KEEP_PCT
                . '% of the low end of the profit range. Breakeven is about ' . self::money($answer['breakeven']) . ' ' . $currency . '.';
            $answer['notes'][] = 'Change a running target by at most ' . self::STEP_PCT . '% at a time and wait ' . self::STEP_DAYS . ' days between changes, so each one can be read.';
        }
        if ($answer['kind'] === 'sale' && is_string($strategy['min_value'] ?? null)) {
            $answer['notes'][] = 'Only sales that pass the minimum value are counted, as only they go as the goal.';
        }

        return $answer;
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function noMargin(array $answer, int $n): array
    {
        $answer['reason'] = $n . ' of the sales involved come from campaigns with no margin set, so their profit is not known. Set a margin on the destination,'
            . ' in the campaign\'s Target Bids figures, or as the account\'s Payback margin.';

        return $answer;
    }

    /** Display sub-unit estimates without losing the difference between fractional cents. */
    public static function money(float $v): string
    {
        if (abs($v) >= 1.0 || $v === 0.0) {
            return number_format($v, 2, '.', '');
        }
        $text = number_format($v, 12, '.', '');

        return substr($text, 0, -10) . rtrim(substr($text, -10), '0');
    }
}
