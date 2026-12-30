<?php

declare(strict_types=1);

namespace Prosper202\Goals;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\AmountOutOfRange;
use Prosper202\Conversion\Ledger\PayoutMode;

/** Offline visits. Deliberately has no repository, click allocator or delivery transport. */
final class TrackingJourney
{
    public static function evaluate(
        array $goals,
        mixed $journeys,
        array $retained = [],
        bool $capture = true,
        PayoutMode $mode = PayoutMode::ACCUMULATE
    ): array {
        if (!is_array($journeys) || !array_is_list($journeys) || count($journeys) > 12) {
            throw new InvalidGoalDefinition(['journeys' => 'use a list of up to 12 test visits']);
        }
        $specs = $byId = $examples = $traces = $seen = [];
        $passed = true;
        $dependent = false;
        $hasBrowser = false;
        foreach ($goals as $name => $goal) {
            $id = $goal['evaluation_id'];
            $byId[$id] = $goal;
            $def = $goal['definition'];
            $dependent = $dependent || $def->after !== [];
            $hasBrowser = $hasBrowser || !$def->serverOnly;
            $specs[] = new GoalSpec($id, [[
                'version' => $goal['version'], 'effective_at' => 0, 'definition' => $def->toArray(),
            ]]);
            $viaServer = $def->serverOnly || !$capture;
            $sample = ['name' => $def->triggerEvent, 'properties' => $goal['sample']];
            if ($goal['sample_revenue'] !== null) {
                $sample['revenue'] = $viaServer
                    ? $goal['sample_revenue']
                    : self::browserRevenue($goal['sample_revenue']);
            } elseif ($viaServer && $def->valueProp === GoalDefinition::REVENUE_PROP) {
                $sample['revenue'] = 1;
            }
            $exampleInput = $sample + ['event_id' => 'js-' . str_repeat('0', 32), 'occurred_at' => 1, 'received_at' => 1];
            $example = GoalEvent::fromArray($exampleInput, $name);
            if (!$viaServer) {
                $properties = self::browserProperties($example);
                self::checkBrowserSize($example, $properties);
                $exampleInput['properties'] = json_decode($properties, true, 4, JSON_THROW_ON_ERROR);
                $example = GoalEvent::fromArray($exampleInput, $name);
            }
            if (!GoalEvaluator::triggers($def, $viaServer ? $example->viaEventsApi() : $example)) {
                throw new InvalidGoalDefinition([$name => 'provide a sample matching the trigger conditions']);
            }
            GoalEvaluator::checkExample($def, $example, $goal['conversion']);
            if ($goal['conversion']) {
                // One paid outcome is the whole click value, and a plan may omit journeys.
                try {
                    TrackingJourneyLedger::checkClickValue(GoalEvaluator::exampleValue($def, $example) ?? 0);
                } catch (AmountOutOfRange) {
                    throw new InvalidGoalDefinition([$name => 'use a payout of at most 999999.99 so one conversion fits the click payout']);
                }
            }
            $examples[$name] = $viaServer
                ? ['after_commit' => 'POST /api/v3/events', 'body' => ['click_id' => 123,
                    'events' => [['event_id' => 'saved-' . $id . '-record-42'] + $sample]]]
                : ['browser' => 'if (consent && !admin && !preview) p202.track('
                    . json_encode($def->triggerEvent, JSON_THROW_ON_ERROR) . ', '
                    . 'JSON.parse(' . json_encode($properties, JSON_THROW_ON_ERROR | JSON_HEX_TAG) . ')'
                    . (isset($sample['revenue']) ? ', ' . json_encode(['revenue' => $sample['revenue']], JSON_THROW_ON_ERROR) : '')
                    . ');'];
        }
        foreach ($retained as $id => $row) {
            $specs[] = new GoalSpec($id, $row['versions']);
            if ($row['versions'] === []) {
                continue;
            }
            $def = GoalDefinition::parse($row['versions'][0]['definition'], $id);
            $dependent = $dependent || $def->after !== [];
            $hasBrowser = $hasBrowser || !$def->serverOnly;
            $byId[$id] = [
                'name' => $def->name, 'goal_id' => $id, 'definition' => $def,
                'conversion' => $row['term'] !== null, 'term' => $row['term'],
            ];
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
            $trace = self::trace($journey, $specs, $byId, $capture, $mode);
            $passed = $passed && $trace['passed'];
            $traces[] = $trace;
        }
        return [
            'passed' => $passed, 'test_visits' => $traces, 'integration' => $examples,
            'browser_delivery' => [
                'identity_signals' => $capture,
                'requirements' => $capture
                    ? 'Use a tracked landing page and a consenting visitor linked to a recent campaign click. '
                        . 'Check the page and tracker setup before launch. This simulation cannot verify a live visitor.'
                    : 'Campaign identity capture is off. Browser events cannot reach this campaign. '
                        . 'Use saved server events with the authenticated Events API and a permitted click ID.',
            ],
            'timing_warning' => $capture && $hasBrowser && $dependent
                ? 'Browser prerequisite order is unverified for actions in the same second. The preview spaces untimed '
                    . 'browser actions apart. Live ties sort by event ID, which the browser generates randomly. '
                    . 'Test equal timestamps and reversed IDs, or send explicit ordered times from the server.'
                : null,
        ];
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

    /** JSON.stringify writes plain decimal notation for magnitudes from 1e-6 through values below 1e21. */
    private static function browserNumber(int|float $value): string
    {
        if ((float) $value === 0.0) {
            return '0';
        }
        $number = json_encode((float) $value, JSON_THROW_ON_ERROR);
        if (!str_contains($number, 'e')) {
            return $number;
        }
        [$base, $power] = explode('e', $number);
        $base = str_ends_with($base, '.0') ? substr($base, 0, -2) : $base;
        $exponent = (int) $power;
        if ($exponent < -6 || $exponent >= 21) {
            return $base . 'e' . $power;
        }
        $sign = $base[0] === '-' ? '-' : '';
        $digits = str_replace(['-', '.'], '', $base);
        $point = $exponent + 1;
        if ($point <= 0) {
            return $sign . '0.' . str_repeat('0', -$point) . $digits;
        }
        if ($point >= strlen($digits)) {
            return $sign . str_pad($digits, $point, '0');
        }

        return $sign . substr($digits, 0, $point) . '.' . substr($digits, $point);
    }

    /** Only scalar properties reach this point. Use the same bytes for sizing, snippets and retry comparisons. */
    private static function browserProperties(GoalEvent $event): string
    {
        $pairs = [];
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;
        foreach ($event->properties as $key => $value) {
            $pairs[] = json_encode($key, $flags) . ':' . (is_int($value) || is_float($value)
                ? self::browserNumber($value) : json_encode($value, $flags));
        }

        return '{' . implode(',', $pairs) . '}';
    }

    /** Match p202.track's encoded form with space for a ten-digit page ID and the visitor ID. */
    private static function checkBrowserSize(GoalEvent $event, string $properties): void
    {
        $fields = [
            'lpip' => '4294967295', 'p202lpid' => str_repeat('0', 32),
            'event_id' => $event->eventId, 'name' => $event->name,
            'props' => $properties,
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

    /**
     * Partition once for both receipt inference and retry comparison. Even
     * an ignored page action separates two requests. The end is exclusive.
     *
     * @return array{int, int}
     */
    private static function serverBatch(array $visit, int $start, int $nextTime): array
    {
        $at = $visit['events'][$start]['received_at'] ?? null;
        for ($i = $start; $i < count($visit['events']); ++$i) {
            $row = $visit['events'][$i];
            if (!is_array($row) || ($row['source'] ?? null) !== 'server' || ($row['saved'] ?? false) !== true
                || self::suppression($visit, $row) !== null
                || (isset($row['received_at']) && $row['received_at'] !== $at)) {
                break;
            }
            if (is_int($row['occurred_at'] ?? null)) {
                $nextTime = max($nextTime, $row['occurred_at']);
            }
        }
        return [$at ?? $nextTime, $i];
    }

    /**
     * Each request commits before the next. An out-of-order request replays
     * the history, replacing matching goal/version/n slots but keeping unmatched
     * earlier outcomes (GoalEngine::plan with retireUnmatched false). Evaluate a
     * prefix only at those replay boundaries, plus the final visit.
     */
    private static function replay(
        array $requests,
        array $specs,
        GoalSubject $subject,
        array $goals,
        TrackingJourneyLedger $ledger
    ): array {
        $history = [];
        $last = null;
        foreach ($requests as $batch) {
            usort($batch, [GoalEvent::class, 'compare']);
            $late = $last !== null && GoalEvent::compare($batch[0], $last) < 0;
            if ($late) {
                $prior = GoalEvaluator::evaluateAll($specs, $subject, array_values($history), 250);
                $ledger->reconcile($prior->outcomes, $goals, $history);
            }
            foreach ($batch as $event) {
                $history[$event->eventId] = $event;
            }
            if ($late) {
                // Retire any replaced rows before the next request's writes.
                $replayed = GoalEvaluator::evaluateAll($specs, $subject, array_values($history), 250);
                $ledger->reconcile($replayed->outcomes, $goals, $history);
            }
            $newest = $batch[count($batch) - 1];
            if ($last === null || GoalEvent::compare($newest, $last) > 0) {
                $last = $newest;
            }
        }
        $final = GoalEvaluator::evaluateAll($specs, $subject, array_values($history), 250);
        $ledger->reconcile($final->outcomes, $goals, $history);
        return $final->disabled;
    }

    private static function trace(array $visit, array $specs, array $byId, bool $capture, PayoutMode $mode): array
    {
        $subject = new GoalSubject(GoalSubject::CLICK, 1, $visit['click_at'] ?? 1, null);
        $events = $log = $indices = [];
        $conflict = false;
        $nextTime = $visit['click_at'] ?? 1;
        $batchTime = null;
        $batchEnd = 0;
        $batchEvents = $requests = [];
        $request = 0;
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
            if (!$server && !$capture) {
                $log[$i] += ['status' => 'ignored', 'reason' => 'campaign identity capture is off'];
                continue;
            }
            if (array_key_exists('received_at', $raw) && !is_int($raw['received_at'])) {
                throw new InvalidGoalDefinition(['received_at' => 'omit the time or use Unix seconds']);
            }
            if ($i >= $batchEnd) {
                ++$request;
                $batchEvents = [];
                [$batchTime, $batchEnd] = $server ? self::serverBatch($visit, $i, $nextTime) : [null, $i + 1];
            }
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
                    $properties = self::browserProperties($event);
                    self::checkBrowserSize($event, $properties);
                    $raw['properties'] = json_decode($properties, true, 4, JSON_THROW_ON_ERROR);
                    // The page beacon has no client timestamp field. Preserve
                    // simulated transit delay only for the trace. Like event.php,
                    // use receipt time for ordering and the stored time on retries.
                    $event = GoalEvent::fromArray($raw)->withOccurredAt($event->receivedAt)->clockedByServer();
                }
            } catch (InvalidGoalDefinition $e) {
                // Like EventsController, reject the entire submitted server batch.
                if ($server) {
                    throw $e;
                }
                $log[$i] += ['status' => 'rejected', 'reason' => $e->getMessage()];
                continue;
            }
            $log[$i]['occurred_at'] = $event->occurredAt;
            $log[$i]['received_at'] = $event->receivedAt;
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
                    $retry = $event->clockedByServer ? $event->withOccurredAt($first->occurredAt) : $event;
                    $same = $first->fingerprint() === $retry->fingerprint();
                    $batchEvents[$id] = $event->fingerprint();
                }
                $conflict = $conflict || !$same;
                $log[$i] += $same ? ['status' => 'duplicate', 'reason' => 'same event already received']
                    : ['status' => 'rejected', 'reason' => 'event ID reused with different content or source'];
                continue;
            }
            $batchEvents[$id] = $event->fingerprint();
            $indices[$id] = $i;
            $events[$i] = $event;
            $requests[$request][] = $event;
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
            if ($event->receivedAt > $raw['occurred_at']) {
                $log[$i]['delayed_seconds'] = $event->receivedAt - $raw['occurred_at'];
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
                'visit_id' => $visit['visit_id'], 'test_only' => true, 'events' => $log, 'conversions' => 0, 'counted_conversions' => 0,
                'click_payout' => null, 'passed' => false, 'disabled' => [],
            ];
        }
        $paid = 0;
        try {
            $ledger = new TrackingJourneyLedger($mode);
            $disabled = self::replay($requests, $specs, $subject, $byId, $ledger);
            $value = $ledger->value();
        } catch (AmountOutOfRange $e) {
            return [
                'visit_id' => $visit['visit_id'], 'test_only' => true, 'events' => $log, 'conversions' => 0,
                'counted_conversions' => 0, 'click_payout' => null, 'passed' => false, 'disabled' => [],
                'error' => $e->getMessage(),
            ];
        } catch (EvaluationTooLarge $e) {
            throw new InvalidGoalDefinition(['journeys' => 'reduce the visit to 250 or fewer outcomes']);
        }
        foreach ($ledger->outcomes() as [$outcome, $row]) {
            $goal = $byId[$outcome->goalId];
            $i = $indices[$outcome->eventId];
            $log[$i]['status'] = isset($log[$i]['delayed_seconds']) ? 'delayed' : 'reached';
            $log[$i]['reason'] = isset($log[$i]['delayed_seconds'])
                ? ($events[$i]->viaApi ? 'arrived late, evaluated in event time' : 'browser action evaluated at receipt')
                : 'goal reached';
            $log[$i]['outcomes'][] = [
                'step' => $goal['name'], 'goal_id' => $goal['goal_id'], 'version' => $outcome->version,
                'n' => $outcome->n, 'counted' => isset($value->counted[$row->convId]),
                'amount' => $row->payable ? Amount::fromUnits($row->amountUnits) : null,
                'conversion' => $row->payable ? 'test-' . $visit['visit_id'] . '-' . (++$paid) : null,
            ];
        }
        return [
            'visit_id' => $visit['visit_id'], 'test_only' => true, 'events' => $log, 'conversions' => $paid,
            'counted_conversions' => count($value->counted),
            'click_payout' => $value->valueUnits === null ? null : Amount::fromUnits($value->valueUnits),
            'passed' => !$disabled && $paid === ($visit['expect'] ?? $paid), 'disabled' => $disabled,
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
