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
 * answer lists as `from` undoes it.
 *
 * The request says what its sender was shown: the winner, and the split's
 * `state` (both from the split test's send_to_winner). The result is worked
 * out again here, from the clicks as they are now, and the request is
 * refused (409) when it is no longer certain, names another winner, or the
 * split is not the one shown. The split is compared once more under its lock.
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
        $data = $tests->landingPage($landingPageId, [])['data'];
        self::confirm($data, $state, strcasecmp((string) $data['send_to_winner']['winner'], $winner) === 0);

        if (!$dryRun) {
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

        return self::answer($data, $dryRun, $figures);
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
        $data = $tests->rotatorRule($rotatorId, $ruleId, $from === null ? [] : ['time_from' => (string) $from])['data'];
        self::confirm($data, $state, $data['send_to_winner']['winner_id'] === $winner);

        if (!$dryRun) {
            (new RotatorsController($this->db, $this->userId))->sendRuleTo(
                $rotatorId,
                $ruleId,
                $winner,
                static function (array $rule) use ($rotatorId, $state): void {
                    SplitTestWinner::ofRule($rotatorId, $rule)->refuseUnless($state);
                }
            );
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
     */
    private static function confirm(array $data, string $state, bool $sameWinner): void
    {
        $now = $data['send_to_winner'];
        if (!hash_equals((string) $now['state'], $state)) {
            throw SplitTestWinner::changed();
        }
        if ($now['available'] !== true) {
            throw new ConflictException('Nothing was changed. ' . $now['reason'], ['reason' => 'not_certain']);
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
        $before = implode(', ', array_map(
            static fn (array $w): string => $w['name'] . ' ' . $w['from'],
            $sent['weights']
        ));
        $seen = SplitTestsController::asSeenBy(['data' => $data], $figures)['data'];

        return ['data' => [
            'dry_run' => $dryRun,
            'test' => $data['test'],
            'winner' => $sent['winner'],
        ] + array_intersect_key($sent, ['winner_id' => 1]) + [
            'weights' => $sent['weights'],
            'result' => $seen['analysis']['verdict']['summary'],
            'message' => ($dryRun ? 'Every visitor would go to ' : 'Every visitor now goes to ') . $sent['winner']
                . '. The weights ' . ($dryRun ? 'are' : 'were') . ': ' . $before . '. Set them again to go back.',
        ]];
    }
}
