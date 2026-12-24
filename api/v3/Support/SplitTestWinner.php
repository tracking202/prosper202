<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\DatabaseException;
use Prosper202\Rotator\RuleSplitTime;
use Prosper202\Stats\SplitTestAnalysis;
use Prosper202\Stats\SteadySplit;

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
 * more per visitor, or when what they earned cannot be compared. A rule whose
 * split was last set before that was recorded offers none until the reader
 * names the day to count from, and none while the visitors since then did not
 * arrive as the weights say (SteadySplit): its clicks may be of several
 * splits, and two of them put together can call a winner that no split had.
 *
 * `state` names what the person was shown: the split as stored, with its
 * weights, criteria and switches. The write carries it back and is refused
 * when the split is no longer that (CLAUDE.md #36).
 */
final class SplitTestWinner
{
    public const WINNER_WEIGHT = 100;
    /** Said of a rule with no split_set_at, wherever its results over all time are shown. */
    public const SPLIT_TIME_UNKNOWN = SplitTestAnalysis::SPLIT_TIME_UNKNOWN;
    /** The calls that name a version every visitor can be sent to. */
    private const CERTAIN = ['winner', 'control'];

    /** The refusal of a split that sends every visitor to one version. */
    public const ALREADY = 'already';
    /** The refusal that says what the versions earned, which a role without campaign figures reads as masked() has it. */
    private const EARNINGS = 'earnings';

    /** @param array<array-key, int> $weights by version key */
    private function __construct(
        private readonly string $state,
        private readonly array $weights,
        private readonly bool $on,
        private readonly ?int $setAt
    ) {
    }

    /**
     * @param array<string, mixed> $rule a rule of RotatorsController::get()'s answer
     * @param int|null $setAt RuleSplitTime::of()
     */
    public static function ofRule(int $rotatorId, array $rule, ?int $setAt): self
    {
        $weights = [];
        foreach ((array) $rule['redirects'] as $d) {
            $weights[(string) $d['id']] = RuleSplitTime::weight($d['weight']);
        }

        return new self(self::fingerprint(['rotator_rule', $rotatorId, $rule, $setAt]), $weights, (int) $rule['status'] === 1, $setAt);
    }

    /** @param array{status: int, overwrite_c4: int, variants: list<array{name: string, weight: int}>} $test LandingPageSplitTest::load()'s answer */
    public static function ofLandingPage(int $landingPageId, array $test, ?int $setAt): self
    {
        $weights = [];
        foreach ($test['variants'] as $v) {
            $weights[strtolower($v['name'])] = $v['weight'];
        }

        return new self(self::fingerprint(['landing_page', $landingPageId, $test, $setAt]), $weights, $test['status'] === 1, $setAt);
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
     * @param list<array<string, mixed>> $versions the versions as read, with their `key`, and `gone` for a destination
     * @param array<string, mixed> $params the request's own parameters
     * @param list<string> $mayNarrow the parameters that may be set all the same
     * @param (callable(): array<string, array<array-key, int>>)|null $byDay a rule's clicks (SplitTestVersions::byDay())
     * @return array{available: bool, winner: ?string, winner_id?: ?int, state: string, reason: ?string, reason_code: ?string, weights: list<array<string, mixed>>}
     */
    public function offer(array $data, array $versions, array $params, array $mayNarrow, ?callable $byDay = null): array
    {
        $winner = null;
        [$code, $refuse] = $this->refusal($data, $versions, $params, $mayNarrow, $byDay, $winner) ?? [null, null];
        $weights = [];
        foreach ($versions as $v) {
            $weights[] = array_intersect_key($v, ['id' => 1]) + ['name' => $v['name'], 'from' => $v['weight']]
                + ($refuse === null ? ['to' => $v['key'] === $winner['key'] ? self::WINNER_WEIGHT : 0] : []);
        }

        return ['available' => $refuse === null, 'winner' => $refuse === null ? $winner['name'] : null]
            + (isset($versions[0]['id']) ? ['winner_id' => $refuse === null ? $winner['id'] : null] : [])
            + ['state' => $this->state, 'reason' => $refuse, 'reason_code' => $code, 'weights' => $weights];
    }

    /**
     * The offer as a role without campaign figures reads it: one refused over
     * what the versions earned says that, and not which earned more.
     *
     * @param array<string, mixed> $offer
     * @return array<string, mixed>
     */
    public static function masked(array $offer): array
    {
        return ($offer['reason_code'] ?? null) !== self::EARNINGS ? $offer : array_replace($offer, ['reason' => 'What each'
            . ' version earned also decides this, and your role does not see that. Someone whose role does can send everyone to'
            . ' the winner, or you can set the weights yourself.']);
    }

    /** The key of the one version that every visitor goes to already, null when there is none. */
    public function sentTo(): ?string
    {
        $live = array_keys(array_filter($this->weights, static fn (int $weight): bool => $weight > 0));

        return $this->on && count($live) === 1 ? (string) $live[0] : null;
    }

    /**
     * Why the visitors cannot be sent to a winner, as a code and a sentence, null when they can.
     *
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $versions
     * @param array<string, mixed> $params
     * @param list<string> $mayNarrow
     * @param (callable(): array<string, array<array-key, int>>)|null $byDay
     * @param array<string, mixed>|null $winner the version that won, set when null is answered
     * @return array{0: string, 1: string}|null
     */
    private function refusal(array $data, array $versions, array $params, array $mayNarrow, ?callable $byDay, ?array &$winner): ?array
    {
        $narrowed = array_keys(array_diff_key(
            array_filter($params, static fn (mixed $v): bool => $v !== '' && $v !== null),
            array_flip($mayNarrow)
        ));
        if ($narrowed !== []) {
            return ['filtered', 'Read the test without ' . implode(', ', $narrowed) . ' to send everyone to its winner.'];
        }
        if (array_column($versions, 'weight', 'key') != $this->weights || $data['split_set_at'] !== $this->setAt) {
            return ['changed', 'The split was changed while it was read. Read it again.'];
        }
        if (!$this->on) {
            return ['switched_off', 'This split is switched off, so it sends no visitors.'];
        }
        $tested = array_filter($versions, static fn (array $v): bool => $v['weight'] > 0);
        if (count($tested) === 1) {
            return [self::ALREADY, 'Every visitor goes to ' . reset($tested)['name'] . ' already.'];
        }
        if ($data['analysis'] === null) {
            return ['not_comparable', implode(' ', $data['problems'])];
        }
        $verdict = $data['analysis']['verdict'];
        if (!in_array($verdict['kind'], self::CERTAIN, true)) {
            return ['not_certain', match ($verdict['kind']) {
                'srm' => 'The visitors did not split as the weights say, so no version can be called the winner.',
                'flat' => 'The versions convert alike, so there is no winner to send everyone to.',
                'beats_control' => 'It is not certain yet which version is best.',
                default => 'It is not certain yet that a version wins.',
            }];
        }
        foreach ($tested as $v) {
            if ($v['name'] === $verdict['best']) {
                $winner = $v;
            }
        }
        if ($winner === null) {
            throw new \LogicException('The split test called a version it was not given');
        }
        if (SplitTestVersions::undated($this->setAt !== null, $params)) {
            return ['split_time_unknown', self::SPLIT_TIME_UNKNOWN . ' Name the day to count from, the day after the last'
                . ' change, before everyone is sent to one version.'];
        }
        if (($winner['gone'] ?? null) !== null) {
            return ['destination_gone', $winner['name'] . ' wins, but ' . $winner['gone'] . '. Give it a destination first.'];
        }
        if ($this->setAt === null && $byDay !== null && ($why = self::unsteady($byDay(), $versions)) !== null) {
            return ['split_not_steady', $why];
        }
        $earnings = self::earnings($data, $winner['name']);

        return $earnings === null ? null : [self::EARNINGS, $winner['name'] . ' certainly converts best, but ' . $earnings
            . ' Choose between them yourself, by their weights.'];
    }

    /**
     * Why the visitors counted are not of the split as it is: on some day
     * they did not arrive as its weights say. null when they did.
     *
     * @param array<string, array<array-key, int>> $days
     * @param list<array<string, mixed>> $versions
     */
    private static function unsteady(array $days, array $versions): ?string
    {
        $sent = array_filter($versions, static fn (array $v): bool => $v['weight'] > 0 && $v['usable'] !== false);
        $since = SteadySplit::since($days, array_column($sent, 'weight', 'key'));
        if ($since === array_key_first($days)) {
            return null;
        }

        return 'The visitors counted did not all split as this rule\'s weights say now, so these results mix visitors that were split'
            . ' another way. ' . ($since === null
                ? 'There is no day yet from which they did: read the test again in a few days.'
                : "They have split as the weights say since $since: count from that day.");
    }

    /**
     * Why what the versions earned per visitor does not let $winner take
     * everyone: another is ahead, by profit where it is known, else by
     * revenue, or neither can be compared. null when no other is ahead.
     *
     * @param array<string, mixed> $data
     */
    private static function earnings(array $data, string $winner): ?string
    {
        $by = 'the better profit';
        $leader = $data['profit']['leader'];
        if ($data['profit']['note'] !== null) {
            $revenue = [];
            foreach ($data['versions'] as $v) {
                if ($v['tested']) {
                    if ($v['revenue'] === null || $v['visitors'] < 1) {
                        return 'neither profit nor revenue per visitor can be compared, so another may earn more. '
                            . ($data['revenue_note'] ?? $data['profit']['note']);
                    }
                    $revenue[$v['name']] = $v['revenue'] / $v['visitors'];
                }
            }
            $by = 'earned more revenue';
            [$leader] = SplitTestProfit::ahead($revenue);
        }

        return $leader === null || $leader === $winner ? null : $leader . ' has ' . $by . ' per visitor so far.';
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
