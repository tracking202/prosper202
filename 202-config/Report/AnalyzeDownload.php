<?php

declare(strict_types=1);

namespace Prosper202\Report;

use Prosper202\DataEngine\HtmlReportFormatter;

/**
 * The rows of the Analyze downloads (DisplayData::downloadReport() and
 * downloadVariables()): a first cell naming the row, its twelve figures and
 * the two money columns, every cell written by TsvCell.
 */
final class AnalyzeDownload
{
    /** The figures of a row, after its first cell, in column order. */
    public const METRICS = [
        'clicks', 'click_out', 'ctr', 'leads', 'su_ratio', 'payout', 'epc', 'cpc', 'income', 'cost', 'net', 'roi',
    ];

    /** The headers of METRICS and of the two money columns. */
    public const HEADERS = [
        'Clicks', 'Click Throughs', 'LP CTR', 'Leads', 'S/U', 'Payout', 'EPC', 'Avg CPC', 'Income', 'Cost', 'Net',
        'ROI', 'Currency', 'Other currencies in period',
    ];

    private function __construct()
    {
    }

    /** The header line, its first cell naming what the rows are. */
    public static function header(string $first): string
    {
        return TsvCell::row([$first, ...self::HEADERS]);
    }

    /**
     * A report row's lines: its figures, in the account's currency, and
     * under them one line for each other currency it earned in, with that
     * income alone, in the currency its Currency cell names.
     *
     * @param array<array-key, string|int|float|bool|null|array<mixed>> $figures the row's values by METRICS key, and
     *   HtmlReportFormatter's `other_currencies`
     * @param list<string> $money the account's currency and the period's other currencies
     */
    public static function row(string $first, array $figures, array $money): string
    {
        $cells = [$first];
        foreach (self::METRICS as $key) {
            $value = $figures[$key] ?? null;
            $cells[] = $value === HtmlReportFormatter::NOT_KNOWN ? null : $value;
        }
        $lines = TsvCell::row([...$cells, ...$money]);
        foreach ((array) ($figures['other_currencies'] ?? []) as $other) {
            $cells = [$first, ...array_fill(0, count(self::METRICS), null)];
            $cells[1 + (int) array_search('income', self::METRICS, true)] = self::amount($other);
            $lines .= TsvCell::row([...$cells, $other['currency'] ?? 'not recorded', $money[1] ?? '']);
        }

        return $lines;
    }

    /** @param array{currency: ?string, conversions: int, amount: string} $other */
    public static function amount(array $other): string
    {
        return $other['currency'] === null
            ? number_format((float) $other['amount'], 2)
            : (string) \dollar_format($other['amount'], $other['currency']);
    }
}
