<?php

declare(strict_types=1);

namespace Prosper202\Destinations\OpenAiStrategy;

use Prosper202\Database\Connection;
use Prosper202\Destinations\DestinationQueue;
use Prosper202\Destinations\DestinationStore;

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
        $from = $now - $days * 86400;
        if (in_array('preview', $parts, true)) {
            $out['preview'] = (new StrategyPreview($this->conn, $this->queue))->read($destination, $strategy, $now);
        }
        $targets = null;
        if (in_array('target', $parts, true) || (in_array('ad_groups', $parts, true) && $breakeven === null)) {
            $targets = (new GoalValue($this->conn, $this->queue))->read($destination, $strategy, $now);
            if (in_array('target', $parts, true)) {
                $out['target'] = $targets;
            }
        }
        $themes = null;
        if (in_array('ad_groups', $parts, true) || in_array('goal_counts', $parts, true)) {
            $judgeBy = $breakeven ?? self::breakeven($targets ?? [], $destination['settings']);
            $themes = (new AdGroupThemes($this->conn))->read($userId, $from, $now, $campaignRef, $judgeBy);
            if (in_array('ad_groups', $parts, true)) {
                $themes['breakeven_source'] = $breakeven !== null ? 'given' : ($judgeBy !== null ? 'measured' : null);
                $out['ad_groups'] = $themes;
            }
        }
        if (in_array('goal_counts', $parts, true)) {
            $out['goal_counts'] = $this->goalCounts(
                $userId, $destinationId, $from, $now, (int) $themes['totals']['goal_events'], $campaignRef !== null
            );
        }
        if (in_array('attribution', $parts, true)) {
            $out['attribution'] = (new SideBySide($this->conn))->read($userId, $from, $now);
        }

        return $out;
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
                return $t['breakeven'];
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
    private function goalCounts(int $userId, int $destinationId, int $from, int $to, int $openAi, bool $campaignFiltered): array
    {
        $stmt = $this->conn->prepareRead("SELECT summary FROM 202_destination_deliveries WHERE user_id = ? AND destination_id = ? AND kind = ?"
            . " AND status = 'sent' AND sent_at >= ? AND sent_at <= ? ORDER BY delivery_id DESC LIMIT " . (self::DELIVERY_CAP + 1));
        $this->conn->bind($stmt, 'iisii', [$userId, $destinationId, DestinationQueue::KIND_CONVERSION, $from, $to]);
        $rows = $this->conn->fetchAll($stmt);
        $capped = count($rows) > self::DELIVERY_CAP;
        $sent = 0;
        $goal = 0;
        $unread = 0;
        foreach (array_slice($rows, 0, self::DELIVERY_CAP) as $r) {
            $sent++;
            try {
                $summary = json_decode((string) $r['summary'], true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $unread++;
                continue;
            }
            // Before the strategy, every sent event was the goal.
            if (!is_array($summary) || ($summary['goal'] ?? true) === true) {
                $goal++;
            }
        }
        $notes = [];
        if ($campaignFiltered) {
            $notes[] = 'OpenAI reports goal conversions for the selected campaign. Prosper202 counts sends for the whole destination, so these counts cannot be used to check for a delivery gap.';
        } else {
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
            $notes[] = $unread . ' sends have a summary that does not read and are counted as sent but not as goal events.';
        }

        return ['sent' => $sent, 'goal_sent' => $goal, 'openai_goal_conversions' => $openAi, 'capped' => $capped, 'notes' => $notes];
    }
}
