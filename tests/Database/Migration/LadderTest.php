<?php

declare(strict_types=1);

namespace Tests\Database\Migration;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\Migration\FormerTables;
use Prosper202\Database\Migration\Ladder;
use Prosper202\Database\Migration\Recipe;
use Prosper202\Database\PrereleaseRepair;
use Prosper202\Database\Schema\SchemaDefinition;

/**
 * Ladder's recipes against the code they describe, UPGRADE::ladder(). That
 * they do what it does is for UpgradePlanIntegrationTest; here, that each step
 * is still the one described.
 */
final class LadderTest extends TestCase
{
    /**
     * Each shipped step's code, hashed without comments and spaces. A tagged
     * version's step is frozen (CLAUDE.md #33): an install may have taken it
     * as it was. Change one only for what it does to a database that has not,
     * and then its recipe with it.
     */
    private const SHIPPED = __DIR__ . '/fixtures/shipped-steps.json';

    private static ?string $code = null;

    /** The ladder's code without comments and spaces. */
    private static function code(): string
    {
        if (self::$code === null) {
            self::$code = '';
            foreach (
                token_get_all(
                    (string) file_get_contents(dirname(__DIR__, 3) . '/202-config/functions-upgrade.php')
                ) as $token
            ) {
                self::$code .= is_array($token)
                    ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true) ? '' : $token[1]) : $token;
            }
        }

        return self::$code;
    }

    /** The code of the step that ends at $to. */
    private static function step(string $to): string
    {
        $code = self::code();
        $takes = Ladder::STEPS[$to];
        $opening = 'if(' . implode(
            '||',
            array_map(static fn (string $v): string => "\$prosper202_version=='" . $v . "'", $takes)
        ) . '){';
        self::assertSame(1, substr_count($code, $opening), $to);
        $start = strpos($code, $opening) + strlen($opening);
        for ($depth = 1, $at = $start; $depth > 0; $at++) {
            self::assertLessThan(strlen($code), $at, $to);
            $depth += ['{' => 1, '}' => -1][$code[$at]] ?? 0;
        }

        return substr($code, $start, $at - $start - 1);
    }

    /** @return list<Recipe> */
    private static function newest(): array
    {
        return Ladder::recipes(PrereleaseRepair::VERSION);
    }

    public function testTheStepsAreTheLaddersInItsOrder(): void
    {
        $gate = "\\\$prosper202_version=='[^']+'";
        self::assertGreaterThan(
            100,
            preg_match_all('/if\((' . $gate . '(?:\|\|' . $gate . ')*)\)\{/', self::code(), $gates)
        );
        $takes = array_map(
            static fn (string $of): array => preg_match_all("/'([^']+)'/", $of, $m) > 0 ? $m[1] : [],
            $gates[1]
        );
        self::assertSame($takes, array_values(Ladder::STEPS));
        self::assertSame(
            count($takes, COUNT_RECURSIVE) - count($takes),
            substr_count(self::code(), '$prosper202_version=='),
            'the version is compared in a form this does not read'
        );
        foreach (array_keys(Ladder::STEPS) as $to) {
            preg_match_all("/\\\$prosper202_version='([^']+)'/", self::step((string) $to), $set);
            self::assertSame(
                [(string) $to],
                array_values(array_unique($set[1])),
                'the step that takes ' . implode(', ', Ladder::STEPS[$to])
            );
        }
        self::assertSame(
            [PrereleaseRepair::REPLAY_FROM],
            Ladder::STEPS[PrereleaseRepair::VERSION],
            'the newest step is the one taken again'
        );
    }

    public function testEveryVersionAStepTakesReachesThisOne(): void
    {
        foreach (array_merge(...array_values(Ladder::STEPS)) as $version) {
            $path = Ladder::path($version);
            self::assertSame(PrereleaseRepair::VERSION, $path[array_key_last($path)] ?? null, $version);
        }
        self::assertSame(
            ['1.9.30b', '1.9.31'],
            array_slice(Ladder::path('1.9.30'), 0, 2),
            'two steps take it, one after the other'
        );
        self::assertSame([], Ladder::path('1.9.80'));
        self::assertSame([], Ladder::path('1.9.999'));
    }

    public function testTheShippedStepsAreAsTheyShipped(): void
    {
        $recorded = json_decode((string) file_get_contents(self::SHIPPED), true, 4, JSON_THROW_ON_ERROR);
        $now = [];
        foreach (array_slice(array_keys(Ladder::STEPS), 0, -1) as $to) {
            $now[$to] = hash('sha256', self::step((string) $to));
        }
        self::assertSame($recorded, $now, 'a shipped step was changed: see SHIPPED');
    }

    public function testEveryIdIsItsOwnAndEveryStepFromTheOldestDescribedIsDescribed(): void
    {
        $ids = [];
        $described = false;
        foreach (Ladder::STEPS as $to => $takes) {
            $described = $described || $takes === [Ladder::DESCRIBED_FROM];
            foreach (Ladder::recipes((string) $to) as $recipe) {
                self::assertNotContains($recipe->id, $ids);
                $ids[] = $recipe->id;
                self::assertSame($to !== PrereleaseRepair::VERSION, $recipe->frozen);
                self::assertSame((string) $to, explode('/', $recipe->id)[0]);
                self::assertNotSame('', $recipe->revision);
                if ($recipe->frozen) {
                    self::assertSame($described, $recipe->changes !== null, $recipe->id);
                }
            }
        }
        self::assertTrue($described);
    }

    public function testEveryDataStepHasARecipeInItsForm(): void
    {
        $forms = [];
        foreach (self::newest() as $recipe) {
            if (str_contains($recipe->id, '/data/')) {
                $forms[substr($recipe->id, strlen(PrereleaseRepair::VERSION . '/data/'))] = (int) $recipe->revision;
            }
        }
        $steps = PrereleaseRepair::DATA_STEPS;
        ksort($steps);
        ksort($forms);
        self::assertSame($steps, $forms);
    }

    public function testTheTablesAreTheOnesTheNewestStepMakes(): void
    {
        $step = self::step(PrereleaseRepair::VERSION);
        $from = strpos($step, '_upgrade_measurement_tables([');
        self::assertNotFalse($from);
        self::assertSame(1, substr_count($step, '_upgrade_measurement_tables('));
        $list = substr($step, $from, strpos($step, ']', $from) - $from);
        self::assertGreaterThan(
            100,
            preg_match_all('/Tables\\\\(\w+Tables)::(\w+)\(\)/', $list, $calls, PREG_SET_ORDER)
        );
        $listed = [];
        foreach ($calls as [, $class, $method]) {
            $definition = ('Prosper202\\Database\\Tables\\' . $class)::{$method}();
            array_push(
                $listed,
                ...array_map(
                    static fn (SchemaDefinition $d): string => $d->tableName,
                    is_array($definition) ? array_values($definition) : [$definition]
                )
            );
        }
        $described = array_map(static fn (SchemaDefinition $d): string => $d->tableName, Ladder::newestStepTables());
        sort($listed);
        sort($described);
        self::assertSame(array_values(array_unique($listed)), $described);
    }

    public function testTheFormerTablesAreWhatTheirStepsMake(): void
    {
        $steps = ['dashboardContent' => '1.9.56', 'dashboardSync' => '1.9.56', 'messagingConversations' => '1.9.62',
            'messagingMessages' => '1.9.62', 'messagingEvents' => '1.9.62', 'messagingAttributes' => '1.9.62'];
        $made = array_filter(
            get_class_methods(FormerTables::class),
            static fn (string $m): bool => $m !== '__construct'
        );
        self::assertEqualsCanonicalizing(array_keys($steps), $made);
        $squeeze = static fn (string $sql): string => (string) preg_replace('/\s+/', ' ', trim($sql));
        foreach ($steps as $method => $to) {
            $definition = FormerTables::{$method}();
            self::assertStringContainsString(
                $squeeze($definition->createStatement),
                $squeeze(self::step($to)),
                $method
            );
        }
    }
}
