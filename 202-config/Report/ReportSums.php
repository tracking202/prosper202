<?php

declare(strict_types=1);

namespace Prosper202\Report;

use Prosper202\DataEngine\ClickCurrencies;

/**
 * The SQL a report names its sums by: the clicks, click-throughs, leads,
 * income and cost it computes its metrics from, and the other currencies'
 * columns beside them when the report's window has any.
 */
final class ReportSums
{
    /** @var \Closure(string): string */
    private readonly \Closure $sum;

    /** @var (\Closure(string): string)|null */
    private readonly ?\Closure $other;

    /**
     * @param callable(string): string $sum the sum of clicks, click_out, leads, income or cost
     * @param ?callable(string): string $other the sum of one of ClickCurrencies::columnNames(); over the joined table by default
     */
    public function __construct(callable $sum, private readonly ?ClickCurrencies $currencies, ?callable $other = null)
    {
        $this->sum = $sum(...);
        $this->other = $other === null ? null : $other(...);
    }

    public function __invoke(string $column): string
    {
        return ($this->sum)($column);
    }

    /** The other currencies' columns for the SELECT list, each led by a comma; '' when there are none. */
    public function otherColumns(string $prefix = ''): string
    {
        return $this->currencies?->columns($this->other, $prefix) ?? '';
    }

    /** True for a group that earned in another currency too; null when the window has none. */
    public function mixedSql(): ?string
    {
        return $this->currencies?->mixedSql($this->other);
    }

    /**
     * $sql, or NULL for a group that earned in another currency too: an
     * account's cost cannot be taken from another currency's income.
     */
    public function inOneCurrency(string $sql): string
    {
        $mixed = $this->mixedSql();

        return $mixed === null ? $sql : "CASE WHEN $mixed THEN NULL ELSE $sql END";
    }
}
