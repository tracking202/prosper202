<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\PrereleaseRepair;

/**
 * What a change to the unreleased version's schema owes PrereleaseRepair, so
 * that a database an earlier build stamped receives it: a table is part of the
 * revision by itself, and a data step is named in DATA_STEPS.
 * PrereleaseRepairIntegrationTest runs the repair.
 */
final class PrereleaseRepairTest extends TestCase
{
    private static function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    /** The code of the ladder's block gated on $version, without comments. */
    private static function step(string $version): string
    {
        return self::braced("if (\$prosper202_version == '" . $version . "') {");
    }

    private static function braced(string $opening): string
    {
        $code = '';
        foreach (token_get_all(self::source('202-config/functions-upgrade.php')) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
        }
        self::assertSame(1, substr_count($code, $opening), $opening);
        $from = strpos($code, $opening) + strlen($opening);
        for ($depth = 1, $at = $from; $depth > 0; $at++) {
            self::assertLessThan(strlen($code), $at);
            $depth += ['{' => 1, '}' => -1][$code[$at]] ?? 0;
        }

        return substr($code, $from, $at - $from - 1);
    }

    public function testTheCodesVersionIsTheFirstOneABuildCanHaveStamped(): void
    {
        self::assertSame(1, preg_match("/version_string = '([^']+)'/", self::source('202-config/version.php'), $m));
        $stamped = PrereleaseRepair::STAMPED;
        self::assertSame($m[1], $stamped[0], 'PrereleaseRepair::STAMPED begins with the version of the code');
        // Early builds wrote schema-<version>: a record of a released one must not be spelled so.
        self::assertSame('upgrade-' . $m[1], PrereleaseRepair::trigger());
        self::assertTrue(version_compare(PrereleaseRepair::REPLAY_FROM, $stamped[0], '<'));
        self::assertStringContainsString("version='" . $stamped[0] . "'", self::step(PrereleaseRepair::REPLAY_FROM));
    }

    public function testEveryDataStepOfTheUpgradeIsNamed(): void
    {
        $code = self::step(PrereleaseRepair::REPLAY_FROM);
        $after = self::braced('private static function underTheLock($time_from, string $lockName): bool' . "\n    {");
        self::assertStringContainsString('_upgrade_measurement_tables(', $code);
        self::assertGreaterThan(0, preg_match_all('/\b(_upgrade_\w+)\s*\(/', $code . $after, $called));
        self::assertGreaterThan(0, preg_match_all('/\b(\w+::repair)\s*\(/', $code . $after, $repairs));
        // These run a statement, read, record, or make tables, which the revision covers.
        $plumbing = ['_upgrade_query', '_upgrade_note', '_upgrade_measurement_tables', '_upgrade_record_step', '_upgrade_once',
            '_upgrade_conversion_ledger_probe', '_upgrade_postback_coverage_needs_repair'];
        $found = array_values(array_unique([...array_diff($called[1], $plumbing), ...$repairs[1]]));
        $named = array_keys(PrereleaseRepair::DATA_STEPS);
        sort($found);
        sort($named);
        self::assertSame($named, $found, 'PrereleaseRepair::DATA_STEPS names every step an upgrade takes besides making tables,'
            . ' so a database an earlier build stamped takes a new one too');

        preg_match_all('/\b(?:UPDATE|INSERT(?:\s+IGNORE)?\s+INTO|DELETE\s+FROM|REPLACE\s+INTO)\s+`?(\w+)/', $code, $written);
        self::assertSame(['202_version'], array_values(array_unique($written[1])),
            'a data change written out in the step has no name to register: put it in an _upgrade_*() function');
    }

    public function testTheRevisionCoversEveryTableClassAndEachStepsForm(): void
    {
        $repair = self::source('202-config/Database/PrereleaseRepair.php');
        $installer = self::source('202-config/Database/SchemaInstaller.php');
        $classes = glob(dirname(__DIR__, 2) . '/202-config/Database/Tables/*Tables.php') ?: [];
        self::assertGreaterThan(10, count($classes));
        foreach ($classes as $file) {
            $call = basename($file, '.php') . '::getDefinitions()';
            self::assertStringContainsString($call, $installer);
            self::assertStringContainsString('...' . $call, $repair);
        }
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', PrereleaseRepair::revision());
        self::assertNotSame(PrereleaseRepair::fingerprint(['step/1']), PrereleaseRepair::fingerprint(['step/2']));
        self::assertNotSame(PrereleaseRepair::fingerprint(['ab', 'c']), PrereleaseRepair::fingerprint(['a', 'bc']));
    }
}
