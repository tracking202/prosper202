<?php

declare(strict_types=1);

namespace Tests\PaymentNotification;

use PHPUnit\Framework\TestCase;

/**
 * Each payment notification integration suite seeds its users, campaigns and
 * clicks in a block of ids no other one uses: 99BBnn, and 99BBnnnn for a
 * click. tests/run-integration-suites.sh gives each suite a database of its
 * own; two suites run in parallel on one database, or one that leaves its
 * rows behind, would otherwise read and remove each other's.
 *
 * Every six- and eight-digit number starting 99 in the file is read, in code,
 * strings and comments alike. An id of another shape is not seen.
 */
final class FixtureRangesTest extends TestCase
{
    public function testEachSuiteSeedsInABlockOfItsOwn(): void
    {
        $sources = [];
        foreach (glob(__DIR__ . '/*IntegrationTest.php') ?: [] as $path) {
            $sources[basename($path)] = (string) file_get_contents($path);
        }
        self::assertGreaterThanOrEqual(8, count($sources), 'the payment notification integration suites were read');
        self::assertSame([], self::problems($sources));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function plantedSuites(): iterable
    {
        $a = "<?php final class A { private const ACCOUNT = 990401; private const CLICK = 99040101; }";
        $b = "<?php final class B { private const ACCOUNT = 991401; private const CLICK = 99140101; }";
        yield 'two blocks of their own' => [['A.php' => $a, 'B.php' => $b], ''];
        yield 'two suites in one block' => [
            ['A.php' => $a, 'B.php' => '<?php final class B { private const ACCOUNT = 990402; }'],
            'block 9904 is seeded by A.php and B.php',
        ];
        yield 'a click in the other suite\'s block' => [
            ['A.php' => $a, 'B.php' => '<?php final class B { private const ACCOUNT = 991401;'
                . ' private const CLICK = 99040111; }'],
            'B.php seeds ids in more than one block: 9904, 9914',
        ];
        yield 'an id written with underscores' => [
            ['A.php' => $a, 'B.php' => '<?php final class B { private const ACCOUNT = 991401;'
                . ' private const X = 990_405; }'],
            'B.php seeds ids in more than one block: 9904, 9914',
        ];
        yield 'an id in a string' => [
            ['A.php' => $a, 'B.php' => "<?php final class B { private const ACCOUNT = 991401; }\n"
                . "\$q = 'WHERE user_id = 990409';"],
            'B.php seeds ids in more than one block: 9904, 9914',
        ];
        yield 'no ids' => [
            ['A.php' => $a, 'B.php' => '<?php final class B { private const ACCOUNT = 7; }'],
            'B.php seeds no id',
        ];
        yield 'a decimal is not an id' => [
            ['A.php' => $a, 'B.php' => '<?php final class B { private const ACCOUNT = 991401;'
                . ' private const P = 99.0405; }'],
            '',
        ];
    }

    /**
     * @dataProvider plantedSuites
     * @param array<string, string> $sources
     */
    public function testTheScanCatchesEachPlant(array $sources, string $problem): void
    {
        $problems = self::problems($sources);
        if ($problem === '') {
            self::assertSame([], $problems);
            return;
        }
        self::assertContains($problem, $problems);
    }

    /**
     * @param array<string, string> $sources file => source
     * @return list<string>
     */
    private static function problems(array $sources): array
    {
        $problems = [];
        $suites = [];
        foreach ($sources as $file => $source) {
            $digits = (string) preg_replace('/(?<=\d)_(?=\d)/', '', $source);
            preg_match_all('/(?<![\d.])99(\d\d)(?:\d\d|\d{4})(?![\d.])/', $digits, $ids);
            $blocks = array_values(array_unique(array_map(static fn (string $b): string => "99$b", $ids[1])));
            sort($blocks);
            if ($blocks === []) {
                $problems[] = "$file seeds no id";
            } elseif (count($blocks) > 1) {
                $problems[] = "$file seeds ids in more than one block: " . implode(', ', $blocks);
            } else {
                $suites[$blocks[0]][] = $file;
            }
        }
        foreach ($suites as $block => $files) {
            if (count($files) > 1) {
                sort($files);
                $problems[] = "block $block is seeded by " . implode(' and ', $files);
            }
        }

        return $problems;
    }
}
