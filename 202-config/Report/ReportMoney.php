<?php

declare(strict_types=1);

namespace Prosper202\Report;

use Prosper202\DataEngine\ClickCurrencies;
use Prosper202\Spend\LedgerCost;

/**
 * What a REST report over 202_dataengine reads its money from beside the
 * clicks: the spend ledger's cost (LedgerCost) and the ledger's income by
 * currency (ClickCurrencies). Either may have no part in the report's
 * window; with neither, of() answers null and the report runs the statement
 * it always did.
 */
final class ReportMoney
{
    /** The joins, on the report's rows. */
    public readonly string $join;

    /** @var list<int|string> the joins', which come before the report's own */
    public readonly array $binds;

    public readonly string $types;

    private function __construct(
        private readonly ?LedgerCost $cost,
        public readonly ?ClickCurrencies $currencies,
        private readonly string $row,
    ) {
        $this->join = trim(($cost->join ?? '') . ' ' . ($currencies->join ?? ''));
        $this->binds = [...($cost->binds ?? []), ...($currencies->binds ?? [])];
        $this->types = ($cost->types ?? '') . ($currencies->types ?? '');
    }

    public static function of(?LedgerCost $cost, ?ClickCurrencies $currencies, string $row = 'de'): ?self
    {
        return $cost === null && $currencies === null ? null : new self($cost, $currencies, $row);
    }

    /** The same with no part in the income, for a read of the costs alone. */
    public function costOnly(): ?self
    {
        return self::of($this->cost, null, $this->row);
    }

    /** One report row's cost, for SUM(). */
    public function costSql(): string
    {
        return $this->cost?->costSql() ?? $this->row . '.cost';
    }

    /** One report row's income in the account's currency, for SUM(). */
    public function incomeSql(): string
    {
        return $this->currencies?->incomeSql() ?? $this->row . '.income';
    }

    /** 1 where costSql() reads a click's cost from the spend ledger, 0 where from its own CPC. */
    public function fromLedgerSql(): string
    {
        return $this->cost?->fromLedgerSql() ?? '0';
    }

    /**
     * What a report says of the spend ledger beside its figures (LedgerCost::meta()),
     * or null when the ledger had no part.
     *
     * @return array<string, mixed>|null
     */
    public function spendMeta(string $timezone): ?array
    {
        return $this->cost?->meta($timezone);
    }

    /** The five sums a report's metrics are made of, over its own rows. */
    public function sums(): ReportSums
    {
        $row = $this->row;
        $cost = $this->costSql();
        $income = $this->incomeSql();

        return new ReportSums(static fn (string $column): string => match ($column) {
            'cost' => "SUM($cost)",
            'income' => "SUM($income)",
            default => "SUM($row.$column)",
        }, $this->currencies);
    }
}
