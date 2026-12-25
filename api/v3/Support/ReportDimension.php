<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\DatabaseException;
use Prosper202\Conversion\Ledger\LedgerLevels;

/**
 * How one report dimension reads 202_dataengine `de`: its join, the
 * expression that is a group's id, its name and its GROUP BY list.
 * ReportsController::BREAKDOWNS holds the ones that are a column of the
 * click; the two kinds built here are not:
 *
 *  - CONVERSIONS split a click by its counted conversions, as Group
 *    Overview's Goal / source, Match method and Transaction ID levels do
 *    (LedgerLevels). They have no join of their own: every one a report asks
 *    for reads the one parts join, or two would multiply each other's rows.
 *  - var:<parameter> is a traffic source's custom variable, by the parameter
 *    its links carry, across the account's sources that have it.
 *
 * Their ids are text: what they group by is not a row of a lookup table.
 */
final class ReportDimension
{
    /** Dimension => LedgerLevels::keys() entry. */
    public const array CONVERSIONS = ['goal' => 'goal_source', 'match_method' => 'match_method', 'transaction' => 'transaction'];

    public const string VARIABLE_PREFIX = 'var:';

    /**
     * @param string $join over de, `ref` its table; its outermost join is the one INNER JOIN in it
     * @param array<string, string> $extra column => expression, each also grouped on
     * @param bool $visitorAuthored its names are cleaned on the way out (ResponseSanitizer)
     * @param bool $textId its ids are text, not a lookup table's row id
     */
    public function __construct(
        public readonly string $name,
        public readonly string $join,
        public readonly string $idSql,
        public readonly string $nameSql,
        public readonly string $groupSql,
        public readonly array $extra = [],
        public readonly bool $visitorAuthored = false,
        public readonly bool $textId = false,
    ) {
    }

    public static function conversions(string $name): self
    {
        $key = LedgerLevels::keys('de')[self::CONVERSIONS[$name]];

        return new self(
            $name,
            '',
            $key,
            $name === 'goal' ? 'MAX(' . LedgerLevels::PART . '.goal_name)' : 'NULL',
            $key,
            // A transaction id arrives on a public postback.
            visitorAuthored: $name === 'transaction',
            textId: true,
        );
    }

    /**
     * The clicks' values of the variables $variableIds: the account's own
     * variables with one parameter, removed ones included, since a click
     * keeps what it recorded.
     *
     * A click's variable set can hold two of them (one removed in Setup and
     * added again, both recorded by older versions), with the same value: the
     * subquery names one row, so a click is in one group and counted once. A
     * variable is the click's own source's, within the click's account, or
     * the one it was copied from when that source was split
     * (DataEngine::doVariableReport()). An empty value is no value. The
     * group is the value's bytes: one value has a lookup row per variable,
     * and the column's collation folds case.
     *
     * @param non-empty-list<int> $variableIds
     */
    public static function variable(string $name, array $variableIds): self
    {
        $ids = implode(', ', array_map(static fn (int $id): string => (string) $id, $variableIds));

        return new self(
            $name,
            'INNER JOIN 202_custom_variables ref ON ref.custom_variable_id = ('
                . 'SELECT MAX(cv.custom_variable_id) FROM 202_variable_sets2 vs'
                . ' JOIN 202_custom_variables cv ON cv.custom_variable_id = CAST(vs.variables AS UNSIGNED)'
                . ' JOIN 202_ppc_network_variables nv ON nv.ppc_network_id = de.ppc_network_id'
                . ' AND cv.ppc_variable_id IN (nv.ppc_variable_id, nv.copied_from_ppc_variable_id)'
                . ' JOIN 202_ppc_networks vn ON vn.ppc_network_id = nv.ppc_network_id AND vn.user_id = de.user_id'
                . ' WHERE vs.variable_set_id = CAST(de.variable_set_id AS UNSIGNED)'
                . " AND nv.ppc_variable_id IN ($ids) AND cv.variable <> '')",
            "CONCAT('value:', HEX(ref.variable))",
            'MAX(ref.variable)',
            "CONCAT('value:', HEX(ref.variable))",
            visitorAuthored: true,
            textId: true,
        );
    }

    /**
     * The GROUP BY list of a statement that selects the id as $id. A level
     * of conversions goes by that name: under ONLY_FULL_GROUP_BY, MariaDB
     * does not match its CASE to the copy in the list. A column of a joined
     * table goes before a selected name, so $id must be the name of none.
     */
    public function groupBy(string $id): string
    {
        return $this->splitsByConversion() ? $id : $this->groupSql;
    }

    public function splitsByConversion(): bool
    {
        return isset(self::CONVERSIONS[$this->name]);
    }

    /**
     * A group's id, name and extra fields as served, from its row's id and
     * name (and $extra) columns. The id is null for the clicks with no value.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public function present(mixed $id, mixed $name, array $extra = []): array
    {
        if ($this->splitsByConversion()) {
            return $this->presentConversions($id, $name);
        }
        if ($name !== null && $this->visitorAuthored) {
            $name = ResponseSanitizer::cleanRowFields(['name' => $name], ['name'])['name'];
        }
        $int = static fn (mixed $v): ?int => $v === null ? null : (int) $v;

        return ['id' => $this->textId ? $id : $int($id), 'name' => $name] + array_map($int, $extra);
    }

    /** @return array<string, mixed> */
    private function presentConversions(mixed $key, mixed $goalName): array
    {
        if (!is_string($key) || preg_match('/^(?:n|b|[gsmt]:.*)$/Ds', $key) !== 1) {
            throw new DatabaseException("A $this->name group's key is not one the ledger levels write");
        }
        $none = $key === 'n';
        $value = substr($key, 2);
        if ($this->name === 'goal') {
            $isGoal = str_starts_with($key, 'g:');

            return [
                'id' => $none ? null : ($isGoal ? 'goal:' : 'source:') . $value,
                'name' => $none ? null : LedgerLevels::goalSourceLabel($key, $goalName === null ? null : (string) $goalName),
                'goal_id' => $isGoal ? (int) $value : null,
                'source' => $none ? null : ($isGoal ? 'goal' : $value),
            ];
        }
        if ($this->name === 'match_method') {
            return ['id' => $none ? null : $value, 'name' => $none ? null : LedgerLevels::matchMethodLabel($key)];
        }

        return [
            'id' => $none ? null : ($key === 'b' ? 'no_transaction_id' : 'transaction:' . $value),
            'name' => $none ? null : ResponseSanitizer::cleanRowFields(['name' => LedgerLevels::transactionLabel($key)], ['name'])['name'],
        ];
    }
}
