<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;

/**
 * A copy of a click's value or CPC holds every value 202_clicks does
 * (documentation/invariants/money.md, MONEY-20, MONEY-21, MONEY-32).
 *
 * 202_clicks_spy.click_payout and 202_dataengine.payout were decimal(8,2)
 * and 202_clicks_spy.click_cpc decimal(4,2), copies of decimal(11,5) and
 * decimal(7,5): a value from 999999.995 (a CPC from 99.995) rounded past the
 * copy, which a strict sql_mode refused (the conversion, or the rollup of
 * every click in its hour) and an empty one stored cut. A narrower copy is a
 * many-to-one map from its source, applied by the server on every write.
 *
 * The scan reads every table definition: every column named as one of
 * 202_clicks' money columns, and the report row's columns that copy them,
 * is a decimal with at least the source's whole digits and decimals.
 */
final class ClickMoneyCopiesHoldTheirSourceTest extends TestCase
{
    /** 202_dataengine's copies under other names: column => the 202_clicks column it copies (ClickRollupSql). */
    private const REPORT_COPIES = ['payout' => 'click_payout', 'income' => 'click_payout', 'cost' => 'click_cpc'];

    /** @return array<string, array<string, string>> table => column => its SQL */
    private static function columns(): array
    {
        $out = [];
        foreach (glob(dirname(__DIR__, 2) . '/202-config/Database/Tables/*Tables.php') ?: [] as $file) {
            $class = 'Prosper202\\Database\\Tables\\' . basename($file, '.php');
            foreach ($class::getDefinitions() as $definition) {
                foreach (preg_split('/\R/', $definition->createStatement) ?: [] as $line) {
                    if (preg_match('/^\s*(`([^`]+)`\s+.*?),?\s*$/', $line, $c) === 1) {
                        $out[$definition->tableName][$c[2]] = $c[1];
                    }
                }
            }
        }

        return $out;
    }

    /** @return array{int, int}|null whole digits and decimals of a decimal column, or null for any other type */
    private static function digits(string $columnSql): ?array
    {
        if (preg_match('/^`[^`]+`\s+decimal\s*\(\s*(\d+)\s*,\s*(\d+)\s*\)/i', $columnSql, $m) !== 1) {
            return null;
        }

        return [(int) $m[1] - (int) $m[2], (int) $m[2]];
    }

    /** @return array<string, string> table.column => what is wrong */
    private static function findings(array $columns): array
    {
        $findings = [];
        foreach ($columns as $table => $cols) {
            foreach ($cols as $name => $sql) {
                $source = $table === '202_dataengine' ? (self::REPORT_COPIES[$name] ?? null)
                    : (isset($columns['202_clicks'][$name]) && in_array($name, ['click_payout', 'click_cpc'], true) ? $name : null);
                if ($source === null || ($table === '202_clicks' && $name === $source)) {
                    continue;
                }
                $have = self::digits($sql);
                $need = self::digits($columns['202_clicks'][$source]);
                if ($need === null) {
                    $findings["202_clicks.$source"] = 'is not a decimal: ' . $columns['202_clicks'][$source];
                } elseif ($have === null || $have[0] < $need[0] || $have[1] < $need[1]) {
                    $findings["$table.$name"] = "copies 202_clicks.$source and does not hold it: $sql";
                }
            }
        }

        return $findings;
    }

    public function testEveryCopyHoldsWhatTheClickHolds(): void
    {
        $columns = self::columns();
        self::assertArrayHasKey('click_payout', $columns['202_clicks'] ?? []);
        self::assertArrayHasKey('click_cpc', $columns['202_clicks_spy'] ?? []);
        self::assertSame([], self::findings($columns));
    }

    /** The scan finds the copies as they were before 1.9.81. */
    public function testTheNarrowCopiesAreFound(): void
    {
        $columns = self::columns();
        $columns['202_clicks_spy']['click_payout'] = "`click_payout` decimal(8,2) NOT NULL DEFAULT '0.00000'";
        $columns['202_clicks_spy']['click_cpc'] = '`click_cpc` decimal(4,2) NOT NULL';
        $columns['202_dataengine']['payout'] = '`payout` decimal(8,2) NOT NULL';
        $columns['202_conversion_logs']['click_payout'] = '`click_payout` decimal(11,4) NOT NULL';
        $columns['202_trackers']['click_cpc'] = '`click_cpc` varchar(10) DEFAULT NULL';

        self::assertSame(
            ['202_clicks_spy.click_cpc', '202_clicks_spy.click_payout', '202_conversion_logs.click_payout',
                '202_dataengine.payout', '202_trackers.click_cpc'],
            array_keys(self::sorted(self::findings($columns)))
        );
    }

    /** @param array<string, string> $a */
    private static function sorted(array $a): array
    {
        ksort($a);

        return $a;
    }
}
