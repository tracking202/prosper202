<?php

declare(strict_types=1);

namespace Prosper202\Goals;

/** Offline visits. Deliberately has no repository, click allocator or delivery transport. */
final class TrackingJourney
{
    public static function evaluate(array $goals, mixed $journeys): array
    {
        if (!is_array($journeys) || !array_is_list($journeys) || count($journeys) > 12) {
            throw new InvalidGoalDefinition(['journeys' => 'use a list of up to 12 test visits']);
        }
        $specs = $byId = $examples = $traces = $seen = [];
        $passed = true;
        foreach ($goals as $name => $goal) {
            $id = $goal['evaluation_id'];
            $byId[$id] = $goal;
            $def = $goal['definition'];
            $specs[] = new GoalSpec($id, [[
                'version' => $goal['version'], 'effective_at' => 0, 'definition' => $def->toArray(),
            ]]);
            $sample = ['name' => $def->triggerEvent, 'properties' => $goal['sample']];
            if ($goal['sample_revenue'] !== null) {
                $sample['revenue'] = $def->serverOnly
                    ? $goal['sample_revenue']
                    : self::browserRevenue($goal['sample_revenue']);
            } elseif ($def->serverOnly && $def->valueProp === GoalDefinition::REVENUE_PROP) {
                $sample['revenue'] = 1;
            }
            $example = GoalEvent::fromArray(
                $sample + ['event_id' => 'js-' . str_repeat('0', 32), 'occurred_at' => 1, 'received_at' => 1],
                $name
            );
            if (!$def->serverOnly) {
                self::checkBrowserSize($example);
            }
            if (!GoalEvaluator::triggers($def, $def->serverOnly ? $example->viaEventsApi() : $example)) {
                throw new InvalidGoalDefinition([$name => 'provide a sample matching the trigger conditions']);
            }
            GoalEvaluator::checkExample($def, $example, $goal['conversion']);
            $examples[$name] = $def->serverOnly
                ? ['after_commit' => 'POST /api/v3/events', 'body' => ['click_id' => 123,
                    'events' => [['event_id' => 'saved-' . $id . '-record-42'] + $sample]]]
                : ['browser' => 'if (consent && !admin && !preview) p202.track('
                    . json_encode($def->triggerEvent, JSON_THROW_ON_ERROR) . ', '
                    . json_encode((object) $goal['sample'], JSON_THROW_ON_ERROR | JSON_HEX_TAG)
                    . (isset($sample['revenue']) ? ', ' . json_encode(['revenue' => $sample['revenue']], JSON_THROW_ON_ERROR) : '')
                    . ');'];
        }
        foreach ($journeys as $journey) {
            if (!is_array($journey) || !is_string($journey['visit_id'] ?? null)
                || !preg_match('/^[a-zA-Z0-9_.-]{1,64}$/D', $journey['visit_id']) || isset($seen[$journey['visit_id']])
                || !is_array($journey['events'] ?? null) || !array_is_list($journey['events']) || count($journey['events']) > 100
                || !is_int($journey['click_at'] ?? 1) || (isset($journey['expect']) && !is_int($journey['expect']))
                || array_diff(array_keys($journey), ['visit_id', 'events', 'click_at', 'expect', 'consent', 'admin', 'preview'])) {
                throw new InvalidGoalDefinition(['journeys' => 'use distinct visit_id values and up to 100 events per visit']);
            }
            $seen[$journey['visit_id']] = true;
            $trace = self::trace($journey, $specs, $byId);
            $passed = $passed && $trace['passed'];
            $traces[] = $trace;
        }
        return ['passed' => $passed, 'test_visits' => $traces, 'integration' => $examples];
    }

    /** Landing pages send decimal text. Do not silently round an invalid amount into an accepted one. */
    private static function browserRevenue(mixed $value): int|float
    {
        if (is_int($value) || is_float($value)) {
            $text = rtrim(rtrim(sprintf('%.5F', $value), '0'), '.');
            $amount = WebEvents::parseRevenue($text);
            if ($amount !== null && (float) $amount === (float) $value) {
                return $amount;
            }
        }
        throw new InvalidGoalDefinition(['revenue' => 'use a browser amount with at most five decimal places']);
    }

    /** Match p202.track's encoded form with space for a ten-digit page ID and the visitor ID. */
    private static function checkBrowserSize(GoalEvent $event): void
    {
        $fields = [
            'lpip' => '4294967295', 'p202lpid' => str_repeat('0', 32),
            'event_id' => $event->eventId, 'name' => $event->name,
            'props' => json_encode((object) $event->properties,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS),
        ];
        if ($event->revenue !== null) {
            $fields['revenue'] = rtrim(rtrim(sprintf('%.5F', $event->revenue), '0'), '.');
        }
        // encodeURIComponent leaves these five characters literal.
        $body = strtr(http_build_query($fields, '', '&', PHP_QUERY_RFC3986), [
            '%21' => '!', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*',
        ]);
        if (strlen($body) > WebEvents::MAX_BROWSER_BODY) {
            throw new InvalidGoalDefinition(['properties' => 'reduce the encoded browser event to 16 KiB']);
        }
    }

    /** One receipt time per contiguous group of saved events. A new received_at starts another request. */
    private static function receiptTime(array $visit, int $start, int $nextTime): int
    {
        $at = $visit['events'][$start]['received_at'] ?? null;
        if (is_int($at)) {
            return $at;
        }
        for ($i = $start; $i < count($visit['events']); ++$i) {
            $row = $visit['events'][$i];
            if (!is_array($row) || ($row['source'] ?? null) !== 'server' || isset($row['received_at'])) {
                break;
            }
            if (($row['saved'] ?? false) === true && self::suppression($visit, $row) === null
                && is_int($row['occurred_at'] ?? null)) {
                $nextTime = max($nextTime, $row['occurred_at']);
            }
        }
        return $nextTime;
    }

    private static function trace(array $visit, array $specs, array $byId): array
    {
        $subject = new GoalSubject(GoalSubject::CLICK, 1, $visit['click_at'] ?? 1, null);
        $events = $log = $indices = [];
        $conflict = false;
        $nextTime = $visit['click_at'] ?? 1;
        $batchTime = null;
        $inServerBatch = false;
        $batchReceived = null;
        $batchEvents = [];
        foreach ($visit['events'] as $i => $raw) {
            if (!is_array($raw)) {
                throw new InvalidGoalDefinition(['events' => 'each test event must be an object']);
            }
            $id = $raw['event_id'] ?? null;
            $log[$i] = ['event_id' => $id, 'event' => $raw['name'] ?? null, 'outcomes' => []];
            $ignore = self::suppression($visit, $raw);
            if ($ignore !== null) {
                $log[$i] += ['status' => 'ignored', 'reason' => $ignore];
                continue;
            }
            $server = ($raw['source'] ?? 'browser') === 'server';
            $saved = $raw['saved'] ?? false;
            if ($server && $saved === true && array_key_exists('revenue_trusted', $raw)) {
                throw new InvalidGoalDefinition(['revenue_trusted' => 'the events API sets this field']);
            }
            if (!in_array($raw['source'] ?? 'browser', ['browser', 'server'], true)
                || ($server && $saved !== true) || (!$server && $saved !== false)
                || array_key_exists('revenue_trusted', $raw)) {
                $log[$i] += ['status' => 'rejected', 'reason' => 'require a committed server record'];
                continue;
            }
            if (array_key_exists('received_at', $raw) && !is_int($raw['received_at'])) {
                throw new InvalidGoalDefinition(['received_at' => 'omit the time or use Unix seconds']);
            }
            // A new received_at models a later API request. Within a request
            // compare literal fingerprints before consulting stored events.
            if (!$server || !$inServerBatch
                || (isset($raw['received_at']) && $raw['received_at'] !== $batchReceived)) {
                $batchEvents = [];
                $batchTime = $server ? self::receiptTime($visit, $i, $nextTime) : null;
                $batchReceived = $raw['received_at'] ?? null;
            }
            $inServerBatch = $server;
            unset($raw['source'], $raw['saved'], $raw['consent'], $raw['admin'], $raw['preview']);
            $clocked = !array_key_exists('occurred_at', $raw);
            if (!$clocked && !is_int($raw['occurred_at'])) {
                throw new InvalidGoalDefinition(['occurred_at' => 'omit the time or use Unix seconds']);
            }
            $raw['occurred_at'] ??= $batchTime ?? $raw['received_at'] ?? $nextTime;
            $raw['received_at'] = $batchTime ?? $raw['received_at'] ?? $raw['occurred_at'];
            $raw['revenue_trusted'] = $server;
            try {
                if (!$server && isset($raw['revenue'])) {
                    $raw['revenue'] = self::browserRevenue($raw['revenue']);
                }
                if (!$server && array_key_exists('transaction_id', $raw)) {
                    throw new InvalidGoalDefinition(['transaction_id' => 'only server events carry transaction IDs']);
                }
                $event = GoalEvent::fromArray($raw);
                if (!$server) {
                    self::checkBrowserSize($event);
                }
            } catch (InvalidGoalDefinition $e) {
                // Like EventsController, reject the entire submitted server batch.
                if ($server) {
                    throw $e;
                }
                $log[$i] += ['status' => 'rejected', 'reason' => $e->getMessage()];
                continue;
            }
            $nextTime = max($nextTime, $event->receivedAt + 1, $event->occurredAt + 1);
            if ($server) {
                $event = $event->viaEventsApi();
                if ($clocked) {
                    $event = $event->clockedByServer();
                }
            }
            if (isset($indices[$id])) {
                // Like GoalEngine::ingest, compare each ID to storage only
                // once per request. Further copies must match that request's
                // first literal fingerprint, even on a later retry.
                if (isset($batchEvents[$id])) {
                    $same = $batchEvents[$id] === $event->fingerprint();
                } else {
                    $first = $events[$indices[$id]];
                    $retry = $clocked ? $event->withOccurredAt($first->occurredAt) : $event;
                    $same = $first->fingerprint() === $retry->fingerprint();
                    $batchEvents[$id] = $event->fingerprint();
                }
                $conflict = $conflict || !$same;
                $log[$i] += $same ? ['status' => 'duplicate', 'reason' => 'same event already received']
                    : ['status' => 'rejected', 'reason' => 'event ID reused with different content'];
                continue;
            }
            $batchEvents[$id] = $event->fingerprint();
            $indices[$id] = $i;
            $events[$i] = $event;
            $reason = 'no step listens to this event';
            foreach ($byId as $candidate) {
                $def = $candidate['definition'];
                if ($def->triggerEvent === $event->name) {
                    if (GoalEvaluator::triggers($def, $event)) {
                        $reason = 'prerequisites, threshold, repeat limit or time window prevented a new outcome';
                        break;
                    }
                    $reason = $def->serverOnly && !$server ? 'requires an authenticated server event' : 'event properties did not match';
                }
            }
            $log[$i] += ['status' => 'ignored', 'reason' => $reason];
            if ($event->receivedAt > $event->occurredAt) {
                $log[$i]['delayed_seconds'] = $event->receivedAt - $event->occurredAt;
            }
        }
        // A changed retry would roll back the intake batch. No outcome
        // in that test visit can stand as evidence for approving the plan.
        if ($conflict) {
            foreach ($events as $i => $_) {
                $log[$i]['status'] = 'rejected';
                $log[$i]['reason'] = 'visit rejected because an event ID has conflicting content';
            }
            return [
                'visit_id' => $visit['visit_id'], 'test_only' => true, 'events' => $log, 'conversions' => 0,
                'passed' => false, 'disabled' => [],
            ];
        }
        $paid = 0;
        try {
            $result = GoalEvaluator::evaluateAll($specs, $subject, array_values($events), 250);
        } catch (EvaluationTooLarge $e) {
            throw new InvalidGoalDefinition(['journeys' => 'reduce the visit to 250 or fewer outcomes']);
        }
        foreach ($result->outcomes as $outcome) {
            $goal = $byId[$outcome->goalId];
            $i = $indices[$outcome->eventId];
            [$payable] = GoalEngine::payability($outcome, $goal['conversion'] ? ['payout' => null] : null, $events[$i]);
            $log[$i]['status'] = isset($log[$i]['delayed_seconds']) ? 'delayed' : 'reached';
            $log[$i]['reason'] = isset($log[$i]['delayed_seconds']) ? 'arrived late, evaluated in event time' : 'goal reached';
            $log[$i]['outcomes'][] = [
                'step' => $goal['name'], 'goal_id' => $goal['goal_id'], 'version' => $outcome->version,
                'n' => $outcome->n, 'conversion' => $payable ? 'test-' . $visit['visit_id'] . '-' . (++$paid) : null,
            ];
        }
        return [
            'visit_id' => $visit['visit_id'], 'test_only' => true, 'events' => $log, 'conversions' => $paid,
            'passed' => !$result->disabled && $paid === ($visit['expect'] ?? $paid), 'disabled' => $result->disabled,
        ];
    }

    private static function suppression(array $visit, array $event): ?string
    {
        foreach ([$visit, $event] as $flags) {
            foreach (['consent' => true, 'admin' => false, 'preview' => false] as $flag => $required) {
                if (array_key_exists($flag, $flags) && $flags[$flag] !== $required) {
                    return $flag === 'consent' ? 'opt-out' : $flag;
                }
            }
        }
        return null;
    }
}
