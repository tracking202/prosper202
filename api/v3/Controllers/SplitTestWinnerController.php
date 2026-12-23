<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\NotFoundException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Api\V3\Support\QueryInt;
use Api\V3\Support\SplitTestWinner;
use Prosper202\Database\Connection;
use Prosper202\Setup\LandingPageSplitTest;

/**
 * Send everyone to a split test's winner: the winner's weight becomes 100
 * and every other version's 0. The versions stay, so setting the weights the
 * answer lists as `from` brings the split back; the results count from that
 * change on.
 *
 * The request says what its sender was shown: the winner, and the split's
 * `state` (both from the split test's send_to_winner). The result is worked
 * out again here, from the clicks as they are now, and the request is
 * refused (409) when it is no longer certain, names another winner, or the
 * split is not the one shown. The split is compared once more under its lock.
 * A split that already sends everyone to the winner named is answered as
 * done, whatever its `state` (`changed` false), so a request sent twice does
 * not read as one that failed.
 */
final class SplitTestWinnerController
{
    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId
    ) {
    }

    /**
     * @param array<string, mixed> $payload winner (the variant's name) and state
     * @param bool $figures whether the reader's role sees campaign figures
     * @return array{data: array<string, mixed>}
     */
    public function landingPage(int $landingPageId, array $payload, bool $dryRun, bool $figures): array
    {
        PayloadKeys::refuseUnknown($payload, ['winner', 'state'], 'a split test\'s winner');
        $winner = $payload['winner'] ?? null;
        if (!is_string($winner) || $winner === '') {
            throw new ValidationException('winner is required', [
                'winner' => 'The name of the variant that won, as send_to_winner of GET /landing-pages/{id}/split-test has it',
            ]);
        }
        $state = self::state($payload, '/landing-pages/{id}/split-test');
        $tests = new SplitTestsController($this->db, $this->userId);

        return self::send(
            $state,
            $dryRun,
            $figures,
            static fn (): array => $tests->landingPage($landingPageId, [])['data'],
            static fn (): bool => $tests->landingPageWinner($landingPageId)?->sentTo() === strtolower($winner),
            static fn (array $offer): bool => strcasecmp((string) $offer['winner'], $winner) === 0,
            function () use ($landingPageId, $winner, $state): void {
                $sent = (new LandingPageSplitTest(new Connection($this->db)))->sendAllTo(
                    $this->userId,
                    $landingPageId,
                    $winner,
                    SplitTestWinner::WINNER_WEIGHT,
                    static function (array $test, ?int $setAt) use ($landingPageId, $state): void {
                        SplitTestWinner::ofLandingPage($landingPageId, $test, $setAt)->refuseUnless($state);
                    }
                );
                if (!$sent) {
                    throw new NotFoundException('Landing page not found');
                }
            }
        );
    }

    /**
     * @param array<string, mixed> $payload winner (the destination's id), state, and time_from when the test was read from one
     * @param bool $figures whether the reader's role sees campaign figures
     * @return array{data: array<string, mixed>}
     */
    public function rotatorRule(int $rotatorId, int $ruleId, array $payload, bool $dryRun, bool $figures): array
    {
        PayloadKeys::refuseUnknown($payload, ['winner', 'state', 'time_from'], 'a split test\'s winner');
        $winner = QueryInt::required($payload, 'winner', 1, PHP_INT_MAX, 'the id of the destination that won, as send_to_winner.winner_id has it');
        $state = self::state($payload, '/rotators/{id}/rules/{ruleId}/split-test');
        $from = $payload['time_from'] ?? null;
        if ($from !== null && !is_string($from) && !is_int($from)) {
            throw new ValidationException('Invalid time_from', ['time_from' => 'The time_from the split test was read with, or left out']);
        }
        $tests = new SplitTestsController($this->db, $this->userId);

        return self::send(
            $state,
            $dryRun,
            $figures,
            static fn (): array => $tests->rotatorRule($rotatorId, $ruleId, $from === null ? [] : ['time_from' => (string) $from])['data'],
            static fn (): bool => $tests->rotatorRuleWinner($rotatorId, $ruleId)?->sentTo() === (string) $winner,
            static fn (array $offer): bool => $offer['winner_id'] === $winner,
            function () use ($rotatorId, $ruleId, $winner, $state): void {
                (new RotatorsController($this->db, $this->userId))->sendRuleTo(
                    $rotatorId,
                    $ruleId,
                    $winner,
                    static function (array $rule, ?int $setAt) use ($rotatorId, $state): void {
                        SplitTestWinner::ofRule($rotatorId, $rule, $setAt)->refuseUnless($state);
                    }
                );
            }
        );
    }

    /**
     * @param callable(): array<string, mixed> $read the split test, as it is now
     * @param callable(): bool $isSent whether every visitor goes to the winner named already
     * @param callable(array<string, mixed>): bool $isWinner whether an offer is of the winner named
     * @param callable(): void $write
     * @return array{data: array<string, mixed>}
     */
    private static function send(
        string $state,
        bool $dryRun,
        bool $figures,
        callable $read,
        callable $isSent,
        callable $isWinner,
        callable $write
    ): array {
        if ($isSent()) {
            return self::answerSent($read(), $dryRun);
        }
        $data = $read();
        self::confirm($data, $state, $isWinner($data['send_to_winner']), $figures);
        if (!$dryRun) {
            try {
                $write();
            } catch (ConflictException $e) {
                // The split changed after it was read: to what was asked for, when the request was sent twice.
                if ($isSent()) {
                    return self::answerSent($read(), false);
                }
                throw $e;
            }
        }

        return self::answer($data, $dryRun, $figures);
    }

    /** @param array<string, mixed> $payload */
    private static function state(array $payload, string $path): string
    {
        $state = $payload['state'] ?? null;
        if (!is_string($state) || preg_match('/^[0-9a-f]{64}$/D', $state) !== 1) {
            throw new ValidationException('state is required', [
                'state' => "The send_to_winner.state of GET $path: it says which split you decided on",
            ]);
        }

        return $state;
    }

    /**
     * Refuse unless the test, read again now, still says what was shown.
     *
     * @param array<string, mixed> $data
     * @param bool $figures whether the refusal may say what the versions earned
     */
    private static function confirm(array $data, string $state, bool $sameWinner, bool $figures): void
    {
        $masked = SplitTestWinner::masked($data['send_to_winner']);
        $now = $figures ? $data['send_to_winner'] : $masked;
        if (!hash_equals((string) $now['state'], $state)) {
            throw SplitTestWinner::changed();
        }
        if ($now['available'] !== true) {
            // A proposal's refusal is kept for its proposer, whose role may read less than the applier's.
            throw (new ConflictException('Nothing was changed. ' . $now['reason'], ['reason' => $now['reason_code']]))
                ->recordedAs('Nothing was changed. ' . $masked['reason']);
        }
        if (!$sameWinner) {
            throw new ConflictException('Nothing was changed. The version that wins is ' . $now['winner'] . ', not the one you named.',
                ['reason' => 'other_winner']);
        }
    }

    /**
     * @param array<string, mixed> $data the split test as read for the decision
     * @return array{data: array<string, mixed>}
     */
    private static function answer(array $data, bool $dryRun, bool $figures): array
    {
        $sent = $data['send_to_winner'];
        $seen = SplitTestsController::asSeenBy(['data' => $data], $figures)['data'];

        return ['data' => [
            'dry_run' => $dryRun,
            'changed' => true,
            'test' => $data['test'],
            'winner' => $sent['winner'],
        ] + array_intersect_key($sent, ['winner_id' => 1]) + [
            'weights' => $sent['weights'],
            'result' => $seen['analysis']['verdict']['summary'],
            'message' => 'Every visitor of ' . $data['test']['name'] . ($dryRun ? ' would go to ' : ' now goes to ') . $sent['winner']
                . '. The weights ' . ($dryRun ? 'are' : 'were') . ': ' . self::weights($sent['weights']) . '.'
                . ($dryRun ? '' : ' Set them again to go back. The results count from this change on, and again from the next.'),
        ]];
    }

    /**
     * The answer when every visitor goes to the winner already: nothing is
     * written, and the weights are listed as they are.
     *
     * @param array<string, mixed> $data the split test as it is now
     * @return array{data: array<string, mixed>}
     */
    private static function answerSent(array $data, bool $dryRun): array
    {
        if ($data['send_to_winner']['reason_code'] !== SplitTestWinner::ALREADY) {
            throw SplitTestWinner::changed();
        }
        $weights = array_map(static fn (array $w): array => $w + ['to' => $w['from']], $data['send_to_winner']['weights']);
        $winner = array_values(array_filter($weights, static fn (array $w): bool => $w['from'] > 0))[0];

        return ['data' => [
            'dry_run' => $dryRun,
            'changed' => false,
            'test' => $data['test'],
            'winner' => $winner['name'],
        ] + (isset($winner['id']) ? ['winner_id' => $winner['id']] : []) + [
            'weights' => $weights,
            'result' => null,
            'message' => 'Every visitor of ' . $data['test']['name'] . ' goes to ' . $winner['name']
                . ' already, so nothing needed changing. The weights are: ' . self::weights($weights) . '.',
        ]];
    }

    /** @param list<array<string, mixed>> $weights */
    private static function weights(array $weights): string
    {
        return implode(', ', array_map(static fn (array $w): string => $w['name'] . ' ' . $w['from'], $weights));
    }
}
