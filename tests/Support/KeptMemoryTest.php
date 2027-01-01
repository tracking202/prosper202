<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\TestCase;

final class KeptMemoryTest extends TestCase
{
    private const MB = 1048576;

    public function testARunNearItsLimitNamesTheClassesHoldingTheMemoryOnce(): void
    {
        $out = fopen('php://memory', 'w+');
        $kept = new KeptMemory(100 * self::MB, $out);
        $kept->after('Tests\LoadedFirst::testA', 20 * self::MB, 30 * self::MB);
        $kept->after('Tests\Holder::testA', 45 * self::MB, 55 * self::MB);
        $kept->after('Tests\Small::testA with data set "x::y"', 46 * self::MB, 56 * self::MB);
        $kept->after('Tests\Holder::testB', 64 * self::MB, 84 * self::MB);
        self::assertSame('', stream_get_contents($out, -1, 0), 'below 85%');

        $kept->after('Tests\Unlucky::testA', 66 * self::MB, 86 * self::MB);
        $kept->after('Tests\Later::testA', 89 * self::MB, 99 * self::MB);

        $said = (string) stream_get_contents($out, -1, 0);
        self::assertStringContainsString('holds 86 MB of its 100 MB memory limit', $said);
        self::assertSame(1, substr_count($said, 'memory limit'), 'said once');
        preg_match_all('/^ +([\d.]+) MB  (\S+)$/m', $said, $lines, PREG_SET_ORDER);
        self::assertSame(
            [['43.0', 'Tests\Holder'], ['20.0', 'Tests\LoadedFirst'], ['2.0', 'Tests\Unlucky'], ['1.0', 'Tests\Small']],
            array_map(static fn (array $l): array => [$l[1], $l[2]], $lines)
        );
    }

    public function testNoLimitIsNeverNear(): void
    {
        $out = fopen('php://memory', 'w+');
        (new KeptMemory(KeptMemory::bytes('-1'), $out))->after('Tests\Any::testA', 9000 * self::MB, 9000 * self::MB);
        self::assertSame('', stream_get_contents($out, -1, 0));
    }

    public function testALimitIsReadInBytes(): void
    {
        self::assertSame(
            [1073741824, 512 * self::MB, 2048, 77, 0],
            array_map(KeptMemory::bytes(...), ['1G', '512m', '2K', '77', '-1'])
        );
    }

    public function testARunThatDiesNamesTheTestAndTheError(): void
    {
        $dir = sys_get_temp_dir() . '/p202-dies-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        try {
            file_put_contents("$dir/DiesTest.php", '<?php final class DiesTest extends PHPUnit\Framework\TestCase {'
                . ' public function testFits(): void { self::assertTrue(true); }'
                . ' public function testTakesTooMuch(): void { self::assertNotSame("", str_repeat("x", 200 << 20)); } }');
            $root = dirname(__DIR__, 2);
            file_put_contents("$dir/phpunit.xml", '<phpunit><extensions><extension class="' . KeptMemory::class . '" file="'
                . $root . '/tests/Support/KeptMemory.php"/></extensions><php><ini name="memory_limit" value="100M"/></php></phpunit>');
            $process = proc_open(
                [PHP_BINARY, "$root/vendor/bin/phpunit", '-c', "$dir/phpunit.xml", '--do-not-cache-result', "$dir/DiesTest.php"],
                [1 => ['file', "$dir/out", 'w'], 2 => ['file', "$dir/err", 'w']],
                $pipes
            );
            self::assertIsResource($process);
            self::assertSame(255, proc_close($process), (string) file_get_contents("$dir/out"));
            self::assertMatchesRegularExpression(
                '/^The run died in DiesTest::testTakesTooMuch:\n  Allowed memory size of 104857600 bytes exhausted/m',
                (string) file_get_contents("$dir/err")
            );
        } finally {
            ScratchDir::remove($dir);
        }
    }

    public function testBothConfigurationsWatchTheRun(): void
    {
        foreach (['phpunit.xml', 'phpunit.ci.xml'] as $file) {
            $xml = simplexml_load_file(dirname(__DIR__, 2) . '/' . $file);
            self::assertNotFalse($xml, $file);
            self::assertCount(1, $xml->xpath('/phpunit/extensions/extension[@class="' . KeptMemory::class . '" and @file="tests/Support/KeptMemory.php"]'), $file);
        }
    }
}
