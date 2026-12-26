<?php

declare(strict_types=1);

namespace Prosper202\Brief;

use Api\V3\Auth;
use Api\V3\Controllers\ReportsController;
use Api\V3\Support\ServerStateStore;
use Api\V3\Support\StagedChangeReview;
use Prosper202\Attention\AttentionItem;
use Prosper202\Attention\AttentionList;
use Prosper202\Attention\AttentionSignals;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\Report\AccountZone;
use Prosper202\Report\ClientReport\ClientReportFormat;

/**
 * An account's last whole week in one read: what it spent and earned against
 * the week before, the campaigns that made and lost the most, what needs a
 * look, and the changes waiting for a person's yes. Its sentences come from
 * fixed rules over the account's own reports (ClientReport, AttentionList);
 * nothing is written by a model, and nothing is changed or proposed by it.
 *
 * A part that could not be read is named in `not_read` and said in the text.
 * The figures are the brief: without them read() throws.
 *
 * @phpstan-type Campaign array{aff_campaign_id: int, name: string, total_net: float, total_cost: float,
 *     total_income: float, total_leads: int, text: string}
 * @phpstan-type Change array{kind: string, text: string, page: string, change_id: ?string, expires_at?: int}
 * @phpstan-type Brief array{
 *     week: array{from: string, to: string, label: string},
 *     previous_week: ?string,
 *     recorded: bool,
 *     quiet: bool,
 *     headline: string,
 *     currency: string,
 *     timezone: string,
 *     sales_still_to_come: bool,
 *     figures: list<array<string, mixed>>,
 *     earned_most: list<Campaign>,
 *     lost_most: list<Campaign>,
 *     needs_a_look: list<array{title: string, text: string, page: ?string, page_label: ?string}>,
 *     more_to_look_at: int,
 *     changes: list<Change>,
 *     more_changes: int,
 *     next_steps: list<array{id: string, title: string, why: string}>,
 *     not_read: list<string>
 * }
 */
final class WeeklyBrief
{
    public const CAMPAIGNS = 3;
    public const LOOK = 5;
    public const CHANGES = 5;

    public const PROPOSED_PAGE = '202-account/proposed-changes.php';

    /** ClientReport's standing habits: true of every week, so they say nothing about this one. */
    private const HABITS = ['test_page', 'review_placements', 'review_date'];

    private const QUIET = 'Nothing was recorded last week or the week before.';

    /** The figures said, in this order; profit is worked out here. */
    private const FIGURES = ['cost', 'value', 'net', 'conv', 'roas', 'cpa'];

    private readonly Connection $conn;

    public function __construct(
        private readonly \mysqli $db,
        private readonly int $userId,
        private readonly Auth $auth,
    ) {
        $this->conn = new Connection($db);
    }

    /** Whether a role may read one: every line of it is campaign figures. */
    public static function mayRead(Auth $auth, \mysqli $db): bool
    {
        return $auth->hasPermission($db, 'access_to_campaign_data');
    }

    /** @return Brief */
    public function read(int $now): array
    {
        $timezone = AccountZone::read($this->conn, $this->userId);
        $week = BriefWeek::before($now, new \DateTimeZone($timezone));
        $window = ['time_from' => (string) $week->from, 'time_to' => (string) $week->to];
        $reports = new ReportsController($this->db, $this->userId);
        $answer = $reports->clientReport($window, $now);
        $report = $answer['data'];
        $quiet = !$report['recorded'] && !$report['compared'];
        $figures = $quiet ? [] : self::figures($report, $answer);
        $format = new ClientReportFormat((string) $answer['currency']);

        $look = array_map(static fn (string $line): array => [
            'title' => '', 'text' => $line, 'page' => null, 'page_label' => null,
        ], $report['worth_knowing']);
        $notRead = [];
        $look = [...$look, ...$this->attention($now, $notRead)];
        [$changes, $moreChanges] = $this->changes($now, $notRead);

        return [
            'week' => ['from' => $week->firstDay, 'to' => $week->lastDay, 'label' => (string) $report['period_label']],
            'previous_week' => $report['previous_label'],
            'recorded' => (bool) $report['recorded'],
            // Neither week holds anything: there is nothing to brief anyone on.
            'quiet' => $quiet,
            'headline' => $quiet ? self::QUIET : (string) $report['headline'],
            'currency' => (string) $answer['currency'],
            'timezone' => $timezone,
            'sales_still_to_come' => !$report['late_sales']['complete'],
            'figures' => $figures,
            'earned_most' => $this->campaigns($reports, $window, $format, true),
            'lost_most' => $this->campaigns($reports, $window, $format, false),
            'needs_a_look' => array_slice($look, 0, self::LOOK),
            'more_to_look_at' => max(0, count($look) - self::LOOK),
            'changes' => $changes,
            'more_changes' => $moreChanges,
            'next_steps' => array_values(array_filter(
                $report['next_steps'],
                static fn (array $step): bool => !in_array($step['id'], self::HABITS, true)
            )),
            'not_read' => $notRead,
        ];
    }

    /**
     * The report's figures the brief says, with the profit, which is left out
     * where part of the revenue is in another currency.
     *
     * @param array<string, mixed> $report
     * @param array<string, mixed> $answer
     * @return list<array<string, mixed>>
     */
    private static function figures(array $report, array $answer): array
    {
        $by = array_column($report['figures'], null, 'metric');
        $cost = $by['cost'];
        $value = $by['value'] ?? null;
        if (!ClickCurrencies::hasMoney($answer['other_currencies']) && !ClickCurrencies::hasMoney($answer['previous_other_currencies'])) {
            $format = new ClientReportFormat((string) $answer['currency']);
            $net = (float) ($value['recorded'] ?? 0) - (float) $cost['recorded'];
            $before = $cost['previous'] === null || ($value !== null && $value['previous'] === null)
                ? null
                : (float) ($value['previous'] ?? 0) - (float) $cost['previous'];
            [$text, $beforeText] = $before === null ? [$format->money($net), null] : $format->moneyPair($net, $before);
            $by['net'] = [
                'metric' => 'net',
                'label' => 'Profit',
                'value' => $net,
                'not_final' => $value['not_final'] ?? false,
                'recorded' => $net,
                'previous' => $before,
                'change_pct' => null,
                'change' => null,
                'could_be_chance' => false,
                'better' => null,
                'value_text' => $text . (($value['not_final'] ?? false) ? ' so far' : ''),
                'previous_text' => $beforeText,
            ];
        }

        return array_values(array_filter(
            array_map(static fn (string $key): ?array => $by[$key] ?? null, self::FIGURES),
            // A cost per conversion with no conversion in either week says nothing.
            static fn (?array $figure): bool => $figure !== null
                && ($figure['value'] !== null || $figure['previous'] !== null)
        ));
    }

    /**
     * The campaigns that made, or lost, the most in the window. One whose
     * revenue is partly in another currency has no profit to rank by.
     *
     * @param array<string, string> $window
     * @return list<Campaign>
     */
    private function campaigns(
        ReportsController $reports,
        array $window,
        ClientReportFormat $format,
        bool $earned
    ): array {
        $found = [];
        $limit = ReportsController::BREAKDOWN_MAX_LIMIT;
        for ($offset = 0; count($found) < self::CAMPAIGNS; $offset += $limit) {
            $answer = $reports->breakdown($window + [
                'breakdown' => 'campaign',
                'sort' => 'total_net',
                'sort_dir' => $earned ? 'DESC' : 'ASC',
                'limit' => (string) $limit,
                'offset' => (string) $offset,
            ]);
            foreach ($answer['data'] as $row) {
                if ($row['total_net'] === null) {
                    continue;
                }
                $net = (float) $row['total_net'];
                if (count($found) === self::CAMPAIGNS || ($earned ? $net <= 0 : $net >= 0)) {
                    return $found;
                }
                $found[] = self::campaign($row, $net, $format);
            }
            if (!$answer['truncated']) {
                break;
            }
        }

        return $found;
    }

    /**
     * @param array<string, mixed> $row
     * @return Campaign
     */
    private static function campaign(array $row, float $net, ClientReportFormat $format): array
    {
        $leads = (int) $row['total_leads'];
        $name = BriefText::name((string) $row['name']);

        return [
            'aff_campaign_id' => (int) $row['id'],
            'name' => $name,
            'total_net' => $net,
            'total_cost' => (float) $row['total_cost'],
            'total_income' => (float) $row['total_income'],
            'total_leads' => $leads,
            'text' => $name . ($net > 0 ? ' made ' : ' lost ') . $format->money(abs($net)) . ': '
                . $format->money((float) $row['total_cost']) . ' spent, ' . $format->money((float) $row['total_income'])
                . ' earned, ' . ($leads === 0 ? 'no conversions'
                    : ClientReportFormat::count($leads) . ($leads === 1 ? ' conversion' : ' conversions')),
        ];
    }

    /**
     * What Home says needs attention, without the losing campaigns, which
     * the brief lists over its own week.
     *
     * @param list<string> $notRead
     * @return list<array{title: string, text: string, page: ?string, page_label: ?string}>
     */
    private function attention(int $now, array &$notRead): array
    {
        $refused = AttentionList::refusedTo($this->auth, $this->db)
            + [AttentionSignals::LOSING_CAMPAIGNS => 'nothing: the brief lists them itself'];
        try {
            $list = (new AttentionList($this->db, $this->userId, $refused))->read($now, false);
        } catch (\Throwable $e) {
            $this->log('what needs attention', $e);
            $notRead[] = 'needs_a_look';

            return [];
        }
        if (!$list['complete']) {
            $notRead[] = 'needs_a_look';
        }

        return array_map(static fn (AttentionItem $item): array => [
            'title' => $item->title,
            'text' => $item->message . ($item->active ? '' : ' This has ended.'),
            'page' => $item->page,
            'page_label' => $item->pageLabel,
        ], $list['items']);
    }

    /**
     * Changes a person can approve: split tests with a winner, and what an
     * API key proposed. A proposal is told by what it does, never by its own
     * words, which whoever sent it wrote.
     *
     * @param list<string> $notRead
     * @return array{0: list<Change>, 1: int}
     */
    private function changes(int $now, array &$notRead): array
    {
        $changes = [];
        if ($this->auth->hasPermission($this->db, 'access_to_setup_section')) {
            try {
                $tests = (new SplitTestsWon($this->conn, $this->db, $this->userId))->read();
                $changes = $tests['won'];
                if ($tests['unread'] > 0) {
                    $notRead[] = 'split_tests';
                }
            } catch (\Throwable $e) {
                $this->log('the split tests', $e);
                $notRead[] = 'split_tests';
            }
        }
        if ($this->auth->hasScope('staged-changes:read')) {
            try {
                $changes = [...$changes, ...$this->proposals($now)];
            } catch (\Throwable $e) {
                $this->log('the proposed changes', $e);
                $notRead[] = 'proposals';
            }
        }

        return [array_slice($changes, 0, self::CHANGES), max(0, count($changes) - self::CHANGES)];
    }

    /**
     * The store is files of the web server's user, and one opened by another
     * is another store, empty. So it is opened only when a proposal is known
     * to be in it, and has to have that one.
     *
     * @return list<Change>
     */
    private function proposals(int $now): array
    {
        $known = (new BriefSchedule($this->conn))->proposed($this->userId, $now);
        if ($known === null) {
            return [];
        }
        $changes = [];
        $stored = ServerStateStore::forInstall($this->db)->listStagedChangesForUser($this->userId, true);
        if (!in_array($known, array_column($stored, 'change_id'), true)) {
            throw new \RuntimeException('change ' . $known . ' is not in this process\'s state directory: run the cron'
                . ' job as the web server\'s user, or set P202_SERVER_STATE_DIR for both');
        }
        foreach ($stored as $change) {
            if ((string) ($change['staged_by_key_ref'] ?? '') === '') {
                continue; // a person's own, from a page
            }
            $expires = (int) ($change['expires_at_epoch'] ?? 0);
            $area = Auth::scopeAreaForPath((string) ($change['path'] ?? ''));
            $waits = ($change['status'] ?? '') === 'staged' && $expires > $now;
            if (!$waits || $area === null || !$this->auth->hasScope($area . ':read')) {
                continue;
            }
            $changes[] = [
                'kind' => 'proposal',
                'text' => 'Proposed with one of your API keys: '
                    . self::proposed((string) ($change['method'] ?? ''), (string) $change['path']) . '.',
                'page' => self::PROPOSED_PAGE,
                'change_id' => (string) ($change['change_id'] ?? ''),
                'expires_at' => $expires,
            ];
        }

        return $changes;
    }

    /** "change campaign 4": the act, the kind of record, and its id when there is one. */
    private static function proposed(string $method, string $path): string
    {
        $words = StagedChangeReview::describe($method, $path);
        if ($words === null) {
            return 'a change';
        }
        $id = preg_match('#^.*/([0-9]+)(?:/|$)#D', (string) $words['read'], $m) === 1 ? ' ' . $m[1] : '';

        return lcfirst($words['action']) . ' ' . $words['noun'] . $id;
    }

    private function log(string $what, \Throwable $e): void
    {
        error_log('Weekly brief of account ' . $this->userId . ': ' . $what . ' could not be read: '
            . $e::class . ': ' . $e->getMessage());
    }
}
