<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\MinorUnits;
use Prosper202\Destinations\OpenAiAdsDestination;

/**
 * What the optimization strategy would have done with the destination's
 * sales of the last DAYS days: each of the newest CAP put through every
 * check a send makes and then the strategy's rules, judged with the refunds
 * recorded by the end of its wait (DestinationQueue::strategyLook()).
 * Nothing is sent.
 *
 * `goal` counts the sales that would go as the campaign's goal event,
 * `excluded` those that would not, by rule (a sale can fail several), and
 * `not_sent` those the destination would not send at all, strategy or not.
 * `goal_events` gives the goal events a week for each event type, beside
 * GOAL_FLOOR: Prosper202's rule of thumb for how few a week leave a
 * campaign bidding on that event too little to learn from (OpenAI publishes
 * no figure). `refund_timing` says how many of the refunded sales were
 * first refunded within the wait. A partial refund can still leave a goal.
 */
final class StrategyPreview
{
    public const int DAYS = 30;
    public const int CAP = 1000;
    /** Goal events a week below which a campaign bidding on them has little to learn from (Prosper202's rule of thumb). */
    public const int GOAL_FLOOR = 10;

    public function __construct(private readonly Connection $conn, private readonly DestinationQueue $queue)
    {
    }

    /**
     * @param array<string, mixed> $destination a ChatGPT Ads destination, as DestinationStore loads it for sending
     * @param array<string, mixed> $strategy StrategySettings' shape
     * @return array<string, mixed>
     */
    public function read(array $destination, array $strategy, int $now): array
    {
        if (!$destination['adapter'] instanceof OpenAiAdsDestination) {
            throw new \LogicException('a strategy preview is made only for a ChatGPT Ads destination');
        }
        $userId = (int) $destination['user_id'];
        $settings = $destination['settings'];
        $from = $now - self::DAYS * 86400;
        [$total, $rows] = $this->sales($userId, $settings, $from, $now);
        $hold = (int) $strategy['hold_days'];
        $out = [
            'days' => self::DAYS,
            'sales' => $total,
            'checked' => 0,
            'capped' => $total > self::CAP,
            'goal' => ['n' => 0, 'amount' => []],
            'excluded' => ['n' => 0, 'net' => [], 'reasons' => []],
            'not_sent' => ['n' => 0, 'reasons' => []],
            'customer_unknown' => 0,
            'in_wait' => 0,
            'goal_events' => [],
            'refund_timing' => ['refunded_sales' => 0, 'within_wait' => 0],
            'notes' => [],
        ];
        $reasons = [];
        $notSent = [];
        $byType = [];
        $paid = [];
        $looks = $this->queue->strategyLooks($destination, array_map(static fn (array $r): int => (int) $r['conv_id'], $rows), $strategy);
        foreach ($rows as $row) {
            $look = $looks[(int) $row['conv_id']];
            if ($look['kind'] === 'skip') {
                continue;
            }
            $out['checked']++;
            $currency = (string) $row['currency'];
            if ($look['kind'] === 'not_sent') {
                $out['not_sent']['n']++;
                $why = (string) $look['reason'];
                $notSent[$why] = ($notSent[$why] ?? 0) + 1;
                continue;
            }
            if ((int) $row['conv_time'] + $hold * 86400 > $now) {
                $out['in_wait']++;
            }
            if (Amount::toUnits((string) $row['click_payout']) > 0) {
                $paid[(int) $row['conv_id']] = (int) $row['conv_time'];
            }
            if ($look['kind'] === 'refunded') {
                $out['excluded']['n']++;
                $reasons['refunded']['n'] = ($reasons['refunded']['n'] ?? 0) + 1;
                continue;
            }
            $decision = $look['decision'];
            $type = OpenAiAdsDestination::eventType($settings, (int) $row['campaign_id']);
            $byType[$type] ??= 0;
            if ($decision->goal) {
                $out['goal']['n']++;
                $byType[$type]++;
                if ($decision->amount !== null) {
                    // Sum the per-event amounts the adapter would actually send.
                    $minor = MinorUnits::of($decision->amount, $currency);
                    $scale = 10 ** (Amount::SCALE - MinorUnits::exponent($currency));
                    self::add($out['goal']['amount'], $currency, $minor * $scale);
                }
                if ($decision->customerUnknown) {
                    $out['customer_unknown']++;
                }
                continue;
            }
            $out['excluded']['n']++;
            self::add($out['excluded']['net'], $currency, Amount::toUnits($decision->net));
            foreach ($decision->reasons as $code) {
                $reasons[$code]['n'] = ($reasons[$code]['n'] ?? 0) + 1;
                $reasons[$code]['net'] ??= [];
                self::add($reasons[$code]['net'], $currency, Amount::toUnits($decision->net));
            }
        }
        foreach (['goal' => 'amount', 'excluded' => 'net'] as $part => $key) {
            $out[$part][$key] = self::texts($out[$part][$key]);
        }
        foreach (Decision::REASONS as $code => $words) {
            if (isset($reasons[$code])) {
                $out['excluded']['reasons'][] = ['code' => $code, 'words' => $words, 'n' => $reasons[$code]['n'], 'net' => self::texts($reasons[$code]['net'] ?? [])];
            }
        }
        arsort($notSent);
        foreach (array_slice($notSent, 0, 5, true) as $why => $n) {
            $out['not_sent']['reasons'][] = ['reason' => (string) $why, 'n' => $n];
        }
        $weeks = self::DAYS / 7;
        $share = $out['checked'] > 0 && $out['capped'] ? $total / $out['checked'] : 1.0;
        foreach ($byType as $type => $n) {
            $perWeek = round($n * $share / $weeks, 1);
            $out['goal_events'][] = ['event_type' => $type, 'goal' => $n, 'per_week' => $perWeek, 'few' => $perWeek < self::GOAL_FLOOR];
        }
        $out['refund_timing'] = $this->refundTiming($userId, $paid, $hold);
        $out['notes'] = self::notes($out, $strategy);

        return $out;
    }

    /**
     * The sales in the window the destination takes (its campaigns, paid,
     * not replaced or a reversal), counted, and the newest CAP.
     *
     * @param array<string, mixed> $settings
     * @return array{0: int, 1: list<array<string, mixed>>}
     */
    private function sales(int $userId, array $settings, int $from, int $to): array
    {
        $campaigns = is_array($settings['campaign_ids'] ?? null) ? array_values(array_filter($settings['campaign_ids'], 'is_int')) : [];
        $where = ' FROM 202_conversion_logs cl WHERE cl.user_id = ? AND cl.conv_time >= ? AND cl.conv_time <= ? AND cl.deleted = 0'
            . ' AND cl.superseded_by IS NULL AND cl.reverses_conv_id IS NULL AND cl.payable = 1 AND cl.click_payout >= 0'
            . ($campaigns === [] ? '' : ' AND cl.campaign_id IN (' . implode(',', array_fill(0, count($campaigns), '?')) . ')');
        $types = 'iii' . str_repeat('i', count($campaigns));
        $params = [$userId, $from, $to, ...$campaigns];
        $stmt = $this->conn->prepareRead('SELECT COUNT(*) AS n' . $where);
        $this->conn->bind($stmt, $types, $params);
        $total = (int) ($this->conn->fetchOne($stmt)['n'] ?? 0);
        if ($total === 0) {
            return [0, []];
        }
        $stmt = $this->conn->prepareRead('SELECT cl.conv_id, cl.conv_time, cl.campaign_id, cl.click_payout, cl.currency' . $where
            . ' ORDER BY cl.conv_time DESC, cl.conv_id DESC LIMIT ' . self::CAP);
        $this->conn->bind($stmt, $types, $params);

        return [$total, $this->conn->fetchAll($stmt)];
    }

    /**
     * Of the paid sales ($paid: conv_id => conv_time), how many were
     * refunded or charged back at all, and how many of those first within
     * the wait.
     *
     * @param array<int, int> $paid
     * @return array{refunded_sales: int, within_wait: int}
     */
    private function refundTiming(int $userId, array $paid, int $hold): array
    {
        $out = ['refunded_sales' => 0, 'within_wait' => 0];
        foreach (array_chunk(array_keys($paid), 500) as $ids) {
            $stmt = $this->conn->prepareRead('SELECT reverses_conv_id, MIN(conv_time) AS first FROM 202_conversion_logs'
                . ' WHERE user_id = ? AND reverses_conv_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
                . ' AND deleted = 0 AND payable = 1 GROUP BY reverses_conv_id');
            $this->conn->bind($stmt, 'i' . str_repeat('i', count($ids)), [$userId, ...$ids]);
            foreach ($this->conn->fetchAll($stmt) as $r) {
                $out['refunded_sales']++;
                if ((int) $r['first'] <= $paid[(int) $r['reverses_conv_id']] + $hold * 86400) {
                    $out['within_wait']++;
                }
            }
        }

        return $out;
    }

    /**
     * Plain sentences on what the counts mean.
     *
     * @param array<string, mixed> $out
     * @param array<string, mixed> $strategy
     * @return list<string>
     */
    private static function notes(array $out, array $strategy): array
    {
        $notes = [];
        if ($out['checked'] === 0) {
            return ['No sales this destination takes in the last ' . self::DAYS . ' days, so there is nothing to preview yet.'];
        }
        if ($out['capped']) {
            $notes[] = 'Only the newest ' . self::CAP . ' of ' . $out['sales'] . ' sales were checked; the weekly goal counts are scaled up to all of them.';
        }
        foreach ($out['goal_events'] as $g) {
            if ($g['few']) {
                $notes[] = $g['event_type'] . ' would go as the goal about ' . $g['per_week'] . ' times a week in all, under ' . self::GOAL_FLOOR
                    . ', and fewer still for each ChatGPT campaign. With so few, OpenAI has little to learn from: consider an earlier step, such as a booking, as the goal.';
            }
        }
        if ($out['customer_unknown'] > 0 && ($strategy['new_customers_only'] ?? true) === true) {
            $notes[] = $out['customer_unknown'] . ' goal sales have no customer recorded, so the new-customers rule could not check them and they count as new.';
        }
        $t = $out['refund_timing'];
        if ($t['refunded_sales'] > 0) {
            $notes[] = 'The first refund or chargeback came during the ' . (int) $strategy['hold_days']
                . '-day wait for ' . $t['within_wait'] . ' of ' . $t['refunded_sales']
                . ' refunded sales. A partially refunded sale can still count as a goal. Recent sales may receive refunds later.';
        }
        if ($out['in_wait'] > 0) {
            $notes[] = $out['in_wait'] . ' of these sales are less than ' . (int) $strategy['hold_days'] . ' days old, so with the strategy on they would still be waiting; they are judged here as if the wait were over.';
        }

        return $notes;
    }

    /** @param array<string, int> $sums */
    private static function add(array &$sums, string $currency, int $units): void
    {
        $sums[$currency] = ($sums[$currency] ?? 0) + $units;
    }

    /**
     * @param array<string, int> $sums
     * @return array<string, string>
     */
    private static function texts(array $sums): array
    {
        ksort($sums);

        return array_map(static fn (int $u): string => Amount::fromUnits($u), $sums);
    }
}
