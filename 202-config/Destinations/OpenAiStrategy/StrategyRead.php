<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;
use Prosper202\Destinations\OpenAiAdsDestination;

/**
 * Everything the optimization strategy reads for one ChatGPT Ads
 * destination, by part: what the rules would have done (`preview`), what a
 * goal event is worth and the target cost that follows (`target`), results
 * by ad group (`ad_groups`), the goal events Prosper202 sent beside the ones
 * OpenAI counted (`goal_counts`), and last touch beside multi-touch
 * (`attribution`). Nothing is sent or changed.
 *
 * With the strategy off, the preview and target are worked out for the
 * defaults switched on, so the answer shows what turning it on would do.
 */
final class StrategyRead
{
    public const array PARTS = ['preview', 'target', 'ad_groups', 'goal_counts', 'attribution'];
    public const int DEFAULT_DAYS = 30;
    public const int MAX_DAYS = 90;
    /** The most deliveries goal_counts reads. */
    public const int DELIVERY_CAP = 20000;

    private readonly DestinationQueue $queue;

    /** $queue: the send's own checks (its Europe test in particular); the production one when null. */
    public function __construct(private readonly Connection $conn, DestinationStore $store, ?DestinationQueue $queue = null)
    {
        $this->queue = $queue ?? new DestinationQueue($conn, $store);
    }

    /**
     * @param list<string> $parts some of PARTS
     * @param string|null $breakeven cost per goal event to judge ad groups by; null for the measured one
     * @return array<string, mixed>|null null when the account has no such destination
     */
    public function read(int $userId, int $destinationId, array $parts, ?string $breakeven, ?string $campaignRef, int $days, int $now): ?array
    {
        $destination = $this->queue->forStrategy($userId, $destinationId);
        if ($destination === null) {
            return null;
        }
        $stored = is_array($destination['settings']['optimize'] ?? null) ? $destination['settings']['optimize'] : null;
        $on = $stored !== null && ($stored['enabled'] ?? false) === true;
        $strategy = $on ? $stored : array_merge(StrategySettings::defaults(), $stored ?? [], ['enabled' => true]);
        $out = [
            'destination_id' => $destinationId,
            'strategy' => $stored ?? StrategySettings::defaults(),
            'on' => $on,
            'read_as' => $on ? 'stored' : 'switched_on',
        ];
        $settings = $destination['settings'];
        $custom = ($settings['event_type'] ?? null) === 'custom' || in_array('custom', $settings['event_types'] ?? [], true);
        if ($custom) {
            $out['read_as'] = 'unavailable';
            $out['strategy_unavailable'] = 'Choose a standard event for this destination before previewing a strategy or estimating targets. OpenAI cannot bid on custom events.';
        }
        $from = $now - $days * 86400;
        if (in_array('preview', $parts, true)) {
            $out['preview'] = $custom ? null : (new StrategyPreview($this->conn, $this->queue))->read($destination, $strategy, $now);
        }
        $targets = null;
        if ($custom && in_array('target', $parts, true)) {
            $out['target'] = [];
        }
        if (!$custom && (in_array('target', $parts, true) || (in_array('ad_groups', $parts, true) && $breakeven === null))) {
            $targets = (new GoalValue($this->conn, $this->queue))->read($destination, $strategy, $now);
            if (in_array('target', $parts, true)) {
                $out['target'] = array_map(static function (array $target): array {
                    if ($target['breakeven'] !== null) {
                        $target['breakeven'] = GoalValue::money($target['breakeven']);
                    }

                    return $target;
                }, $targets);
            }
        }
        if (in_array('ad_groups', $parts, true) || in_array('goal_counts', $parts, true)) {
            [$start, $end, $aligned] = $this->reportingWindow($userId, $now, $days);
            $judgeBy = $breakeven ?? self::breakeven($targets ?? [], $destination['settings']);
            $themes = (new AdGroupThemes($this->conn))->read($userId, $start, $end, $campaignRef, $judgeBy, $aligned);
            if (in_array('ad_groups', $parts, true)) {
                $themes['breakeven_source'] = $breakeven !== null ? 'given' : ($judgeBy !== null ? 'measured' : null);
                $out['ad_groups'] = $themes;
            }
            if (in_array('goal_counts', $parts, true)) {
                $out['goal_counts'] = $this->goalCounts(
                    $userId, $destinationId, $start, $end, $themes['totals']['goal_events'], $campaignRef !== null, $aligned,
                    $themes['other_currency_rows'] > 0
                );
            }
        }
        if (in_array('attribution', $parts, true)) {
            $out['attribution'] = (new SideBySide($this->conn))->read($userId, $from, $now);
        }

        return $out;
    }

    /**
     * OpenAI reports conversions by local calendar day. Match hourly spend
     * and delivery timestamps to those same completed days, including DST.
     *
     * @return array{int, int, bool} inclusive start, inclusive end, aligned
     */
    private function reportingWindow(int $userId, int $now, int $days): array
    {
        $from = $now - $days * 86400;
        $stmt = $this->conn->prepareRead(
            'SELECT DISTINCT timezone FROM 202_ad_platform_conversions
             WHERE user_id = ? AND platform = ? AND day BETWEEN ? AND ? LIMIT 2'
        );
        $this->conn->bind($stmt, 'isss', [
            $userId, AdGroupThemes::PLATFORM, gmdate('Y-m-d', $from - 86400), gmdate('Y-m-d', $now + 86400),
        ]);
        $zones = $this->conn->fetchAll($stmt);
        if (count($zones) !== 1 || $zones[0]['timezone'] === '') {
            return [$from, $now, false];
        }
        $zone = new \DateTimeZone((string) $zones[0]['timezone']);
        // A skipped midnight can normalize to 01:00. Resolve each date independently.
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($zone)->setTime(12, 0);

        // Parse the date itself so a repeated midnight starts at its first occurrence.
        $start = (new \DateTimeImmutable($today->modify("-$days days")->format('Y-m-d'), $zone))->getTimestamp();
        $end = (new \DateTimeImmutable($today->format('Y-m-d'), $zone))->getTimestamp();

        // The ledger has whole UTC hours. Either boundary can split an
        // hour, including across a half-hour daylight saving transition.
        return [$start, $end - 1, $start % 3600 === 0 && $end % 3600 === 0];
    }

    /**
     * The breakeven of the destination's main event type, when measured.
     *
     * @param list<array<string, mixed>> $targets
     * @param array<string, mixed> $settings
     */
    private static function breakeven(array $targets, array $settings): ?string
    {
        $main = is_string($settings['event_type'] ?? null) ? $settings['event_type'] : null;
        foreach ($targets as $t) {
            if ($t['event_type'] === $main && $t['source'] === 'measured' && $t['breakeven'] !== null && (float) $t['breakeven'] > 0) {
                // Keep the measured mean at calculation precision. The public
                // target is rounded separately for display.
                return (string) $t['breakeven'];
            }
        }

        return null;
    }

    /**
     * Goal events Prosper202 sent to this destination in the window beside
     * the goal conversions OpenAI reported. A campaign filter applies only
     * to OpenAI's count, so those two scopes cannot show a delivery gap.
     *
     * @return array<string, mixed>
     */
    private function goalCounts(int $userId, int $destinationId, int $from, int $to, ?int $openAi, bool $campaignFiltered, bool $aligned, bool $currencyExcluded): array
    {
        $stmt = $this->conn->prepareRead("SELECT d.summary, cl.click_time, COALESCE(cl.conv_time, d.created_at) AS event_time
            FROM 202_destination_deliveries d
            LEFT JOIN 202_conversion_logs cl ON cl.conv_id = d.conv_id AND cl.user_id = d.user_id
            WHERE d.user_id = ? AND d.destination_id = ? AND d.kind = ?
              AND d.status = 'sent' AND d.sent_at >= ? AND d.sent_at <= ? ORDER BY d.delivery_id DESC LIMIT " . (self::DELIVERY_CAP + 1));
        $this->conn->bind($stmt, 'iisii', [$userId, $destinationId, DestinationQueue::KIND_CONVERSION, $from, $to]);
        $rows = $this->conn->fetchAll($stmt);
        $capped = count($rows) > self::DELIVERY_CAP;
        $sent = 0;
        $goal = 0;
        $unread = 0;
        $delayed = false;
        foreach (array_slice($rows, 0, self::DELIVERY_CAP) as $r) {
            $sent++;
            try {
                $summary = json_decode((string) $r['summary'], true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $unread++;
                continue;
            }
            // Older summaries name the event but omit the strategy flag.
            $event = $summary['event'] ?? null;
            if (is_array($summary) && array_key_exists('goal', $summary)) {
                $isGoal = $summary['goal'];
            } elseif (is_string($event) && isset(OpenAiAdsDestination::EVENT_TYPES[$event])) {
                $isGoal = $event !== 'custom';
            } else {
                $isGoal = null;
            }
            if (!is_bool($isGoal)) {
                $unread++;
            } elseif ($isGoal) {
                $goal++;
                $clickTime = (int) ($r['click_time'] ?? 0);
                $delayed = $delayed || (int) $r['event_time'] < $from || ($clickTime > 0 && $clickTime < $from);
            }
        }
        $notes = [];
        if ($campaignFiltered) {
            $notes[] = 'OpenAI reports goal conversions for the selected campaign. Prosper202 counts sends for the whole destination, so these counts cannot be used to check for a delivery gap.';
        }
        if ($openAi === null) {
            $notes[] = AdGroupThemes::INCOMPLETE;
        }
        if ($currencyExcluded) {
            $openAi = null;
            $notes[] = 'The goal count is incomplete because the spend report excludes ads billed in another currency. Compare campaigns in the account currency.';
        }
        if (!$aligned) {
            $notes[] = AdGroupThemes::UNALIGNED;
        } elseif (!$campaignFiltered && $delayed) {
            $notes[] = 'The send count includes earlier sales or clicks outside the reporting period, so it cannot measure a delivery gap for these dates.';
        } elseif ($openAi !== null && !$campaignFiltered && $unread === 0 && !$capped) {
            if ($openAi > 0 || $goal > 0) {
                $notes[] = 'OpenAI counts a conversion on the day of the ad\'s click and within its own attribution window, so its count and Prosper202\'s rarely match exactly; a gap of more than about a quarter is worth a look.';
            }
            if ($goal > 0 && $openAi < $goal * 0.75) {
                $notes[] = 'OpenAI reports fewer goal conversions than Prosper202 sent. Check the destination\'s test event and that clicks carry the oppref OpenAI adds.';
            }
        }
        if ($capped) {
            $notes[] = 'Only the newest ' . self::DELIVERY_CAP . ' sends were read.';
        }
        if ($unread > 0) {
            $notes[] = $unread . ' sends have no reliable goal classification. They count as sent and are excluded from the goal count.';
        }

        return ['from' => $from, 'to' => $to, 'sent' => $sent, 'goal_sent' => $goal, 'openai_goal_conversions' => $openAi, 'capped' => $capped, 'notes' => $notes];
    }
}
