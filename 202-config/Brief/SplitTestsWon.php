<?php

declare(strict_types=1);

namespace Prosper202\Brief;

use Api\V3\Controllers\SplitTestsController;
use Api\V3\Exception\NotFoundException;
use Prosper202\Database\Connection;

/**
 * The account's split tests whose visitors can all be sent to the winner now
 * (SplitTestWinner::offer()), each with the page whose button does it. That
 * page reads the test again and refuses one that changed, so a brief read
 * late sends nobody anywhere it should not.
 */
final class SplitTestsWon
{
    /** The most tests of each kind read, the last set first. */
    public const READ = 20;

    public function __construct(
        private readonly Connection $conn,
        private readonly \mysqli $db,
        private readonly int $userId,
    ) {
    }

    /**
     * @return array{won: list<array{kind: 'split_test', text: string, page: string, change_id: null}>, unread: int}
     *     unread: how many tests past READ were not looked at
     */
    public function read(): array
    {
        $tests = new SplitTestsController($this->db, $this->userId);
        $won = [];
        $unread = 0;
        foreach ([$this->pages(), $this->rules()] as $running) {
            $unread += max(0, count($running) - self::READ);
            foreach (array_slice($running, 0, self::READ) as $test) {
                try {
                    $answer = isset($test['rotator_id'])
                        ? $tests->rotatorRule($test['rotator_id'], $test['id'], [])
                        : $tests->landingPage($test['id'], []);
                } catch (NotFoundException) {
                    continue; // deleted since it was listed
                }
                $offer = $answer['data']['send_to_winner'] ?? null;
                if (!is_array($offer) || $offer['available'] !== true) {
                    continue;
                }
                $won[] = [
                    'kind' => 'split_test',
                    'text' => 'The split test on ' . $test['on'] . ' has a winner: send every visitor to "'
                        . BriefText::name((string) $offer['winner']) . '".',
                    'page' => $test['page'],
                    'change_id' => null,
                ];
            }
        }

        return ['won' => $won, 'unread' => $unread];
    }

    /** @return list<array{id: int, on: string, page: string}> */
    private function pages(): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT lp.landing_page_id, lp.landing_page_nickname FROM 202_landing_page_split_tests AS st'
            . ' JOIN 202_landing_pages AS lp ON lp.landing_page_id = st.landing_page_id AND lp.user_id = st.user_id'
            . ' WHERE st.user_id = ? AND st.split_status = 1 AND lp.landing_page_deleted = 0'
            . ' ORDER BY st.split_updated_at DESC, lp.landing_page_id DESC'
        );
        $this->conn->bind($stmt, 'i', [$this->userId]);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['landing_page_id'],
            'on' => 'landing page ' . BriefText::name((string) $row['landing_page_nickname']),
            'page' => 'tracking202/setup/landing_pages.php?edit_landing_page_id=' . (int) $row['landing_page_id'],
        ], $this->conn->fetchAll($stmt));
    }

    /** @return list<array{id: int, rotator_id: int, on: string, page: string}> */
    private function rules(): array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT ru.id, ru.rotator_id, ru.rule_name, ro.name FROM 202_rotators AS ro'
            . ' JOIN 202_rotator_rules AS ru ON ru.rotator_id = ro.id'
            // The redirect reads the weights, never the rule's splittest.
            . ' WHERE ro.user_id = ? AND ru.status = 1 AND (SELECT COUNT(*) FROM 202_rotator_rules_redirects AS rr'
            . ' WHERE rr.rule_id = ru.id AND rr.weight > 0) > 1'
            . ' ORDER BY ru.split_set_at DESC, ru.id DESC'
        );
        $this->conn->bind($stmt, 'i', [$this->userId]);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'rotator_id' => (int) $row['rotator_id'],
            'on' => 'rule ' . BriefText::name((string) $row['rule_name']) . ' of redirector '
                . BriefText::name((string) $row['name']),
            'page' => 'tracking202/setup/rotator.php?rotator_id=' . (int) $row['rotator_id']
                . '&split_rule=' . (int) $row['id'],
        ], $this->conn->fetchAll($stmt));
    }
}
