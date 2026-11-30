<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use PHPUnit\Framework\TestCase;
use Tests\Support\Property;

/**
 * The ladder walked from every version it or the release notes name
 * (documentation/invariants/schema.md, SCHEMA-11 to -13).
 *
 * The ladder is a chain of `if ($prosper202_version == 'A') { … 'B' }`
 * blocks run once, top to bottom. This reads the gates and the version each
 * block leaves behind out of the source, in order, and runs that chain with
 * PHP's own `==` from every starting version: each must climb to the code's
 * version in one pass, no block may hand over to an earlier one, and no two
 * versions may be one value to `==` ("1.10" == "1.1" is true: both are
 * numbers).
 *
 * A model of the control flow only: what a block does to the schema is
 * tests/live/upgrade-equals-install.sh's to say.
 */
final class UpgradeLadderWalkTest extends TestCase
{
    /** The one block that names its own result among its gates: it brings 1.9.29, 1.9.30 and 1.9.30a to 1.9.30b and is safe to run again. */
    private const RUNS_AGAIN_ON_ITS_OWN_RESULT = ['1.9.30b'];

    /** @return list<array{line: int, gates: list<string>, leaves: string}> */
    private static function rungs(): array
    {
        $lines = file(dirname(__DIR__, 2) . '/202-config/functions-upgrade.php');
        self::assertIsArray($lines);
        $inLadder = false;
        $rungs = [];
        $open = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/^    private static function ladder\(/', $line) === 1) {
                $inLadder = true;
                continue;
            }
            if (!$inLadder) {
                continue;
            }
            if (preg_match('/^    }\s*$/', $line) === 1) {
                break;
            }
            if (preg_match('/^        if \((.*\$prosper202_version.*)\) \{\s*$/', $line, $m) === 1) {
                self::assertNull($open, 'line ' . ($i + 1) . ': a gate inside a gate');
                $rest = preg_replace("/\\\$prosper202_version == '[^']+'/", '', $m[1], -1, $count);
                if (trim(str_replace('||', '', (string) $rest)) !== '') {
                    // Not a chain of equalities: only the downgrade guard, which is read apart.
                    self::assertStringContainsString("version_compare((string) \$prosper202_version, '", $m[1], 'line ' . ($i + 1));
                    $open = -1;
                    continue;
                }
                preg_match_all("/\\\$prosper202_version == '([^']+)'/", $m[1], $g);
                $open = count($rungs);
                $rungs[] = ['line' => $i + 1, 'gates' => $g[1], 'leaves' => []];
                continue;
            }
            if (preg_match('/^        }/', $line) === 1) {
                $open = null;
                continue;
            }
            if (preg_match("/^\s*\\\$prosper202_version = '([^']+)';/", $line, $m) === 1) {
                self::assertNotNull($open, 'line ' . ($i + 1) . ': the version is set outside any gate');
                if ($open >= 0) {
                    $rungs[$open]['leaves'][] = $m[1];
                }
            }
        }
        foreach ($rungs as $k => $rung) {
            self::assertCount(1, array_unique($rung['leaves']), 'the block at line ' . $rung['line'] . ' leaves one version behind');
            $rungs[$k]['leaves'] = $rung['leaves'][0];
        }

        return $rungs;
    }

    private static function codeVersion(): string
    {
        self::assertSame(1, preg_match("/version_string = '([^']+)'/", (string) file_get_contents(dirname(__DIR__, 2) . '/202-config/version.php'), $m));

        return $m[1];
    }

    /** @return list<string> */
    private static function knownVersions(): array
    {
        $versions = [];
        foreach (self::rungs() as $rung) {
            foreach ([...$rung['gates'], $rung['leaves']] as $version) {
                $versions[$version] = true;
            }
        }
        $notes = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/202-config/changelogs.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (array_keys($notes) as $released) {
            $versions[(string) $released] = true;
        }

        return array_map('strval', array_keys($versions));
    }

    /**
     * The blocks that run, in order, from a stored version, and where it ends.
     *
     * @param list<array{line: int, gates: list<string>, leaves: string}> $rungs
     * @return array{list<int>, string}
     */
    private static function walk(array $rungs, string $stored): array
    {
        $ran = [];
        foreach ($rungs as $k => $rung) {
            foreach ($rung['gates'] as $gate) {
                if ($stored == $gate) { // the ladder's own comparison
                    $ran[] = $k;
                    $stored = $rung['leaves'];
                    break;
                }
            }
        }

        return [$ran, $stored];
    }

    public function testNoTwoVersionsAreOneValueToTheLaddersComparison(): void
    {
        $versions = self::knownVersions();
        self::assertGreaterThan(130, count($versions));
        $pairs = (static function () use ($versions): \Generator {
            foreach ($versions as $a) {
                foreach ($versions as $b) {
                    yield [$a, $b];
                }
            }
        })();
        $checked = Property::exhaust(
            'two version strings are == only when they are the same string',
            $pairs,
            static function (array $pair): void {
                self::assertSame($pair[0] === $pair[1], $pair[0] == $pair[1]);
            }
        );
        self::assertSame(count($versions) ** 2, $checked);
    }

    public function testEveryBlockHandsOverToALaterOne(): void
    {
        $rungs = self::rungs();
        self::assertGreaterThan(120, count($rungs));
        $code = self::codeVersion();
        $again = [];
        foreach ($rungs as $k => $rung) {
            // The first block that admits what this one leaves behind.
            $next = null;
            foreach ($rungs as $j => $other) {
                if (in_array($rung['leaves'], $other['gates'], true)) {
                    $next = $j;
                    break;
                }
            }
            if ($next === $k) {
                $again[] = $rung['leaves'];
                continue;
            }
            if ($next === null) {
                self::assertSame($code, $rung['leaves'], 'the block at line ' . $rung['line'] . ' leaves a version no block takes up');
                continue;
            }
            self::assertGreaterThan($k, $next, 'the block at line ' . $rung['line'] . ' leaves ' . $rung['leaves']
                . ', which only an earlier block (line ' . $rungs[$next]['line'] . ') takes up: one pass would stop there');
        }
        self::assertSame(self::RUNS_AGAIN_ON_ITS_OWN_RESULT, $again);
    }

    public function testEveryKnownVersionClimbsToTheCodeVersionInOnePass(): void
    {
        $rungs = self::rungs();
        $code = self::codeVersion();
        $checked = Property::exhaust(
            'from any version the ladder or the release notes name, one pass ends at the code version, and the blocks it runs '
                . 'are the first one that admits it followed by exactly the blocks a walk from that block\'s result runs',
            self::knownVersions(),
            static function (string $stored) use ($rungs, $code): void {
                [$ran, $end] = self::walk($rungs, $stored);
                self::assertSame($code, $end, 'the ladder stops at ' . $end);
                if ($stored === $code) {
                    self::assertSame([], $ran, 'nothing runs for the code version');

                    return;
                }
                self::assertNotSame([], $ran);
                self::assertSame($ran, array_values(array_unique($ran)));
                [$rest] = self::walk($rungs, $rungs[$ran[0]]['leaves']);
                // A block that takes up its own result is not run a second time in the same pass.
                self::assertSame(array_slice($ran, 1), array_values(array_diff($rest, [$ran[0]])));
            }
        );
        self::assertGreaterThan(130, $checked);
    }
}
