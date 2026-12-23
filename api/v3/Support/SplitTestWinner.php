<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\DatabaseException;

/**
 * Whether a split test's visitors can all be sent to its winner, and which
 * weights that writes: the winner's 100, every other version's 0, nothing
 * removed.
 *
 * It can when the test's own call is certain (SplitTestAnalysis' `winner` or
 * `control`, a sequential test whose false call rate holds however often the
 * test is read), read with the settings everyone gets: 95% confidence, the
 * first version as the control, conversions, real clicks, no filter. A
 * reader who could choose those could choose the winner. The call is about
 * the conversion rate, so it is not offered when another version has earned
 * more per visitor.
 *
 * `state` names what the person was shown: the split as stored, with its
 * weights, criteria and switches. The write carries it back and is refused
 * when the split is no longer that (CLAUDE.md #36).
 */
final class SplitTestWinner
{
    public const WINNER_WEIGHT = 100;
    /** The calls that name a version every visitor can be sent to. */
    private const CERTAIN = ['winner', 'control'];

    /** @param array<array-key, int> $weights by version key */
    private function __construct(
        private readonly string $state,
        private readonly array $weights,
        private readonly bool $on
    ) {
    }

    /** @param array<string, mixed> $rule a rule of RotatorsController::get()'s answer */
    public static function ofRule(int $rotatorId, array $rule): self
    {
        $weights = [];
        foreach ((array) $rule['redirects'] as $d) {
            $weights[(string) $d['id']] = max(0, is_numeric($d['weight']) ? (int) $d['weight'] : 0);
        }

        return new self(self::fingerprint(['rotator_rule', $rotatorId, $rule]), $weights, (int) $rule['status'] === 1);
    }

    /** @param array{status: int, overwrite_c4: int, variants: list<array{name: string, weight: int}>} $test LandingPageSplitTest::load()'s answer */
    public static function ofLandingPage(int $landingPageId, array $test, ?int $setAt): self
    {
        $weights = [];
        foreach ($test['variants'] as $v) {
            $weights[strtolower($v['name'])] = $v['weight'];
        }

        return new self(self::fingerprint(['landing_page', $landingPageId, $test, $setAt]), $weights, $test['status'] === 1);
    }

    /** @param list<mixed> $parts */
    private static function fingerprint(array $parts): string
    {
        // Numbers as text: the drivers answer an id either way.
        array_walk_recursive($parts, static function (mixed &$v): void {
            $v = is_int($v) ? (string) $v : $v;
        });
        try {
            return hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\JsonException $e) {
            throw new DatabaseException('The split test could not be read: ' . $e->getMessage());
        }
    }

    /**
     * The answer's send_to_winner.
     *
     * @param array<string, mixed> $data the split test's answer (SplitTestsController), its figures not masked
     * @param list<array<string, mixed>> $versions the versions as read, with their `key`, and `usable` for a destination
     * @param array<string, mixed> $params the request's own parameters
     * @param list<string> $mayNarrow the parameters that may be set all the same
     * @return array{available: bool, winner: ?string, winner_id?: ?int, state: string, reason: ?string, weights: list<array<string, mixed>>}
     */
    public function offer(array $data, array $versions, array $params, array $mayNarrow): array
    {
        $winner = null;
        $refuse = $this->refusal($data, $versions, $params, $mayNarrow, $winner);
        $weights = [];
        foreach ($versions as $v) {
            $weights[] = array_intersect_key($v, ['id' => 1]) + ['name' => $v['name'], 'from' => $v['weight']]
                + ($refuse === null ? ['to' => $v['key'] === $winner['key'] ? self::WINNER_WEIGHT : 0] : []);
        }

        return ['available' => $refuse === null, 'winner' => $refuse === null ? $winner['name'] : null]
            + (isset($versions[0]['id']) ? ['winner_id' => $refuse === null ? $winner['id'] : null] : [])
            + ['state' => $this->state, 'reason' => $refuse, 'weights' => $weights];
    }

    /**
     * Why the visitors cannot be sent to a winner, null when they can.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $versions
     * @param array<string, mixed> $params
     * @param list<string> $mayNarrow
     * @param array<string, mixed>|null $winner the version that won, set when null is answered
     */
    private function refusal(array $data, array $versions, array $params, array $mayNarrow, ?array &$winner): ?string
    {
        $narrowed = array_keys(array_diff_key(
            array_filter($params, static fn (mixed $v): bool => $v !== '' && $v !== null),
            array_flip($mayNarrow)
        ));
        if ($narrowed !== []) {
            return 'Read the test without ' . implode(', ', $narrowed) . ' to send everyone to its winner.';
        }
        if (array_column($versions, 'weight', 'key') != $this->weights) {
            return 'The split was changed while it was read. Read it again.';
        }
        if (!$this->on) {
            return 'This split is switched off, so it sends no visitors.';
        }
        $tested = array_filter($versions, static fn (array $v): bool => $v['weight'] > 0);
        if (count($tested) === 1) {
            return 'Every visitor goes to ' . reset($tested)['name'] . ' already.';
        }
        if ($data['analysis'] === null) {
            return implode(' ', $data['problems']);
        }
        $verdict = $data['analysis']['verdict'];
        if (!in_array($verdict['kind'], self::CERTAIN, true)) {
            return match ($verdict['kind']) {
                'srm' => 'The visitors did not split as the weights say, so no version can be called the winner.',
                'flat' => 'The versions convert alike, so there is no winner to send everyone to.',
                'beats_control' => 'It is not certain yet which version is best.',
                default => 'It is not certain yet that a version wins.',
            };
        }
        foreach ($tested as $v) {
            if ($v['name'] === $verdict['best']) {
                $winner = $v;
            }
        }
        if ($winner === null) {
            throw new \LogicException('The split test called a version it was not given');
        }
        $ahead = self::earnsMost($data);
        if ($ahead !== null && $ahead[0] !== $winner['name']) {
            return $winner['name'] . ' certainly converts best, but ' . $ahead[0] . ' has ' . $ahead[1]
                . ' per visitor so far. Choose between them yourself, by their weights.';
        }
        if (($winner['usable'] ?? true) !== true) {
            return $winner['name'] . ' wins, but the campaign or landing page it sends to is gone. Give it a destination first.';
        }

        return null;
    }

    /**
     * The tested version that has earned the most per visitor and by what:
     * profit where it is known, else revenue where that is; null when no
     * version is ahead or neither is known.
     *
     * @param array<string, mixed> $data
     * @return array{0: string, 1: string}|null
     */
    private static function earnsMost(array $data): ?array
    {
        if ($data['profit']['note'] === null) {
            return $data['profit']['leader'] === null ? null : [$data['profit']['leader'], 'the better profit'];
        }
        $revenue = [];
        foreach ($data['versions'] as $v) {
            if ($v['tested']) {
                if ($v['revenue'] === null || $v['visitors'] < 1) {
                    return null;
                }
                $revenue[$v['name']] = $v['revenue'] / $v['visitors'];
            }
        }
        [$leader] = SplitTestProfit::ahead($revenue);

        return $leader === null ? null : [$leader, 'earned more revenue'];
    }

    /** Refuse a write shown another split than this one. */
    public function refuseUnless(string $shown): void
    {
        if (!hash_equals($this->state, $shown)) {
            throw self::changed();
        }
    }

    public static function changed(): ConflictException
    {
        return new ConflictException(
            'Nothing was changed. The split was edited after you read it: read it again and decide on what it says now.',
            ['reason' => 'split_changed']
        );
    }
}
