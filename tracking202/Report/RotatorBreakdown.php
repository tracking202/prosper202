<?php

declare(strict_types=1);

namespace Tracking202\Report;

use mysqli;
use Prosper202\Click\LatestVisit;
use Prosper202\Conversion\Ledger\RowCurrency;
use Prosper202\Database\Connection;
use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\DataEngine\ShowRows;
use Prosper202\DataEngine\UserPrefFilters;
use Prosper202\Rotator\RuleOrder;
use Prosper202\Spend\ClickRowCost;

/**
 * The figures of Overview › Rotator Breakdown: each of an account's
 * rotators, each of its rules, and its default, over a window.
 *
 * A click's rotator and rule are its 202_clicks_rotator row, which every
 * rotator entry point writes — rtr.php for a redirector tracker, offrtr.php
 * for a landing page's offer rotator — and which the dataengine copies, so
 * GET /rotators/{id}/stats (ReportsController::rotatorStats) reads the same
 * two columns. The page used to count from 202_clicks instead, which was
 * wrong two ways:
 *
 *  - a rule's row counted the clicks whose 202_clicks.rule_id was the rule's
 *    id, and rtr.php fills that column with the chosen REDIRECT's id: a rule
 *    with several redirects had its clicks spread over other rules' rows (or
 *    none), and a redirect id equal to another rule's id credited that rule;
 *  - a rotator's row counted 202_clicks.rotator_id, which offrtr.php did not
 *    write, so every click a landing page sent through its offer rotator was
 *    missing from the report.
 *
 * The money is the classic page's: income is the payout of the clicks that
 * converted, cost what GET /rotators/{id}/stats costs them: their CPC, or
 * what the spend ledger has billed for them (ClickRowCost). Payout is
 * income per lead, as the Analyze reports compute it; the classic page
 * selected one campaign's payout outside the GROUP BY, which is whichever
 * row the server read first.
 *
 * Every rule is listed, a rule with no clicks at zero; a rule since deleted
 * that still has clicks in the window is listed after them, flagged, so the
 * rules and the default add up to the rotator's totals, as the API's do.
 */
final class RotatorBreakdown
{
    private readonly Connection $conn;

    /** How rotators() last costed its clicks. */
    private ?ClickRowCost $cost = null;

    public function __construct(mysqli $db)
    {
        $this->conn = new Connection($db);
    }

    /**
     * Each figures array is {clicks: int, leads: int, income: float, cost: float, others: array<string, string|int>}:
     * `income` in the account's currency, `others` what was earned in other
     * currencies, by ClickCurrencies' columns.
     *
     * @param string $show the "show" preference (all, real, filtered, filtered_bot, leads)
     * @return list<array{
     *   id: int, name: string, totals: array{clicks: int, leads: int, income: float, cost: float, others: array<string, string|int>},
     *   rules: list<array{id: int, name: ?string, deleted: bool, figures: array{clicks: int, leads: int, income: float, cost: float, others: array<string, string|int>}}>,
     *   default: array{clicks: int, leads: int, income: float, cost: float, others: array<string, string|int>}
     * }>
     */
    public function rotators(int $userId, int $from, int $to, string $show): array
    {
        // Which other currencies the window holds and the sums they are kept apart in are read apart.
        return $this->conn->atOneMoment(fn (): array => $this->rotatorsNow($userId, $from, $to, $show));
    }

    /** @return list<array<string, mixed>> rotators()'s answer */
    private function rotatorsNow(int $userId, int $from, int $to, string $show): array
    {
        $this->cost = null;
        $stmt = $this->conn->prepareRead('SELECT id, name FROM 202_rotators WHERE user_id = ? ORDER BY id ASC');
        $this->conn->bind($stmt, 'i', [$userId]);
        $rotators = $this->conn->fetchAll($stmt);
        if ($rotators === []) {
            return [];
        }

        $ruleOrder = RuleOrder::orderBy('ru');
        $stmt = $this->conn->prepareRead(
            'SELECT ru.id, ru.rotator_id, ru.rule_name FROM 202_rotator_rules ru'
            . ' INNER JOIN 202_rotators ro ON ro.id = ru.rotator_id'
            . ' WHERE ro.user_id = ? ' . $ruleOrder
        );
        $this->conn->bind($stmt, 'i', [$userId]);
        $rulesByRotator = [];
        foreach ($this->conn->fetchAll($stmt) as $rule) {
            $rulesByRotator[(int) $rule['rotator_id']][(int) $rule['id']] = (string) $rule['rule_name'];
        }

        // A repeat visit's outcomes are where every report counts them.
        $shown = ShowRows::of($this->conn, $userId, [$show]);
        // Income in other currencies than the account's is apart (ClickCurrencies).
        $income = $shown->column('income', 'c.click_payout * c.click_lead', 'c');
        $leads = $shown->column('leads', 'c.click_lead', 'c');
        $currencies = ClickCurrencies::forReport($this->conn, $userId, RowCurrency::ofAccount($this->conn, $userId), $from, $to, 'c', $income, $leads, $shown);
        $income = $currencies?->incomeSql() ?? $income;

        $othersJoin = $currencies === null ? '' : $currencies->join;
        $cost = $this->cost = ClickRowCost::forWindow($this->conn, $userId, $from, $to);

        // One pass over the window: every click of the account that went
        // through one of its rotators, by the rotator and the rule it
        // matched (0: no rule matched, the rotator's default). A re-clicked
        // click counts once, at its latest visit, under the route it holds.
        $stmt = $this->conn->prepareRead(
            'SELECT counted.rotator_id, counted.rule_id, counted.clicks, counted.leads, counted.income, counted.cost'
            . implode('', array_map(static fn (string $c): string => ", counted.$c", $currencies?->columnNames() ?? []))
            . ' FROM (SELECT c.user_id, cr.rotator_id, cr.rule_id,'
            . ' SUM(' . $shown->column('clicks', '1', 'c') . ") AS clicks, SUM($leads) AS leads,"
            . " SUM($income) AS income, SUM(" . $cost->costSql($shown) . ') AS cost'
            . ($currencies?->columns() ?? '')
            . ' FROM 202_clicks AS c' . $cost->join() . ' ' . $shown->columnJoin('c')
            . ' INNER JOIN 202_clicks_rotator AS cr ON cr.click_id = c.click_id'
            . " $othersJoin"
            . ' WHERE c.user_id = ? AND c.click_time >= ? AND c.click_time <= ?'
            . ' AND ' . LatestVisit::isLatest('c')
            . ($shown->isPlain() ? UserPrefFilters::showFilter($show, 'c.')
                : ' AND ' . $shown->column('click_filtered', 'c.click_filtered', 'c') . ' = ' . ($show === 'filtered' ? '1' : '0'))
            . ' GROUP BY c.user_id, cr.rotator_id, cr.rule_id) AS counted'
            . ' INNER JOIN 202_rotators AS ro ON ro.id = counted.rotator_id AND ro.user_id = counted.user_id'
        );
        // Binds in the order the joins stand in the statement: the cost's, then the currencies'.
        $this->conn->bind(
            $stmt,
            $cost->types() . ($currencies->types ?? '') . 'iii',
            [...$cost->binds(), ...($currencies->binds ?? []), $userId, $from, $to]
        );
        $byRule = [];
        foreach ($this->conn->fetchAll($stmt) as $row) {
            $byRule[(int) $row['rotator_id']][(int) $row['rule_id']] = self::figures($row);
        }

        $out = [];
        foreach ($rotators as $rotator) {
            $id = (int) $rotator['id'];
            $groups = $byRule[$id] ?? [];
            $totals = self::zero();
            foreach ($groups as $figures) {
                $totals = self::add($totals, $figures);
            }

            $rules = [];
            foreach ($rulesByRotator[$id] ?? [] as $ruleId => $name) {
                $rules[] = ['id' => $ruleId, 'name' => $name, 'deleted' => false, 'figures' => $groups[$ruleId] ?? self::zero()];
                unset($groups[$ruleId]);
            }
            $default = $groups[0] ?? self::zero();
            unset($groups[0]);
            ksort($groups);
            foreach ($groups as $ruleId => $figures) {
                $rules[] = ['id' => $ruleId, 'name' => null, 'deleted' => true, 'figures' => $figures];
            }

            $out[] = ['id' => $id, 'name' => (string) $rotator['name'], 'totals' => $totals, 'rules' => $rules, 'default' => $default];
        }

        return $out;
    }

    /**
     * What the page says beside rotators()'s figures when the spend ledger
     * has a part in them (LedgerCost::meta()); null when it has none.
     *
     * @return array<string, mixed>|null
     */
    public function spendLedger(string $timezone): ?array
    {
        return $this->cost?->meta($timezone);
    }

    /** @return array{clicks: int, leads: int, income: float, cost: float, others: array<string, string|int>} */
    public static function zero(): array
    {
        return ['clicks' => 0, 'leads' => 0, 'income' => 0.0, 'cost' => 0.0, 'others' => []];
    }

    /**
     * @param array{clicks: int, leads: int, income: float, cost: float, others: array<string, string|int>} $a
     * @param array{clicks: int, leads: int, income: float, cost: float, others: array<string, string|int>} $b
     * @return array{clicks: int, leads: int, income: float, cost: float, others: array<string, string|int>}
     */
    public static function add(array $a, array $b): array
    {
        return [
            'clicks' => $a['clicks'] + $b['clicks'],
            'leads' => $a['leads'] + $b['leads'],
            'income' => $a['income'] + $b['income'],
            'cost' => $a['cost'] + $b['cost'],
            'others' => ClickCurrencies::add($a['others'], $b['others']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{clicks: int, leads: int, income: float, cost: float, others: array<string, string|int>}
     */
    private static function figures(array $row): array
    {
        return [
            'clicks' => (int) $row['clicks'],
            'leads' => (int) $row['leads'],
            'income' => (float) $row['income'],
            'cost' => (float) $row['cost'],
            'others' => ClickCurrencies::add([], $row),
        ];
    }
}
