<?php

declare(strict_types=1);

namespace Tests\AdCopy;

use PHPUnit\Framework\TestCase;
use Prosper202\AdCopy\AdCopyCheck;

/**
 * Any copy under MAX_COPY_BYTES is answered within the 128M a production
 * request gets, whatever its shape: the readers hold at most the ads and
 * lines that will be checked and count the rest. Each shape runs in a child
 * PHP at memory_limit=128M, since running out of memory is a fatal error
 * no test in this process could see, and in the time its length allows.
 */
final class AdCopyMemoryBoundTest extends TestCase
{
    /**
     * Each shape cut at MAX_COPY_BYTES - 1, and what it is answered: ads and
     * lines checked, ads not checked, and entries in skipped.
     *
     * @return array<string, array{string, array{int, int, int, int}}>
     */
    public static function shapes(): array
    {
        return [
            // 249,995 rows, each an ad of one headline and (all but the last) one description.
            'table of small cells' => ['"Headline,Description\n" . str_repeat("a,b\n", 250000)', [300, 600, 249695, 0]],
            // One ad of 499,999 lines, past MAX_LINES_PER_AD.
            'one-character lines' => ['str_repeat("a\n", 500000)', [0, 0, 0, 1]],
            'labelled short lines' => ['str_repeat("H: a\n", 200000)', [0, 0, 0, 1]],
            'one-line ads' => ['str_repeat("---\nH: a\n", 120000)', [300, 300, 110811, 0]],
            'a JSON list cell' => [
                '"Headlines,Description\n\"[" . str_repeat("\"\"a\"\",", 165000) . "\"\"a\"\"]\",b\n"',
                [0, 0, 0, 1],
            ],
            'a header of 110,000 columns' => [
                'str_repeat("Headline,", 110000) . "\n" . str_repeat("a,", 110000) . "\n"',
                [0, 0, 0, 1],
            ],
            'a header of 124,000 URL columns' => [
                'str_repeat("url,", 124000) . "text\n" . str_repeat("x,", 124000) . "hi\n"',
                [1, 1, 0, 0],
            ],
            'rows with no ad text' => ['"Headline,Description,Campaign\n" . str_repeat(",,c\n", 250000)', [0, 0, 0, 1]],
        ];
    }

    /**
     * @dataProvider shapes
     * @param array{int, int, int, int} $answer
     */
    public function testTheLargestCopyOfThisShapeIsAnsweredWithin128M(string $build, array $answer): void
    {
        $r = self::checkInAChild('substr(' . $build . ', 0, ' . (AdCopyCheck::MAX_COPY_BYTES - 1) . ')');
        self::assertSame($answer, [$r['ads'], $r['lines'], $r['not_checked'], $r['skipped']]);
        self::assertLessThan(64 * 1024 * 1024, $r['peak'], 'peak ' . $r['peak'] . ' bytes');
    }

    /**
     * Cells of many quotes, each about 100 KB: the table reader reads a
     * cell once whatever it holds, so each is answered in well under the
     * bound (about 0.5 s here); read again at every quote, the first took
     * minutes. The child stops at 20 s of CPU, which fails the test.
     *
     * @return array<string, array{string}>
     */
    public static function quoteShapes(): array
    {
        return [
            'a cell of 50,000 quotes' => ['"Headline,Description\nx" . str_repeat("a\"", 50000)'],
            'a tab row of 50,000 quotes' => ['"Headline\tDescription\nx\t" . str_repeat("\"a", 50000)'],
            'a JSON list cell read under every delimiter' => [
                '"Headline,Description\nRSA,\"[" . str_repeat("\"\"abc\"\",", 12500) . "\"\"a\"\"]\"\n"',
            ],
        ];
    }

    /** @dataProvider quoteShapes */
    public function testACellOfManyQuotesIsReadInTimeLinearInItsLength(string $build): void
    {
        $r = self::checkInAChild($build);
        self::assertLessThan(3.0, $r['seconds'], sprintf('%.2f s', $r['seconds']));
    }

    /**
     * Checks the copy $build makes in a child PHP at memory_limit=128M.
     *
     * @return array{ads: int, lines: int, not_checked: int, skipped: int, peak: int, seconds: float}
     */
    private static function checkInAChild(string $build): array
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $code = 'require ' . var_export($autoload, true) . ';'
            . ' $copy = ' . $build . ';'
            . ' $t = hrtime(true);'
            . ' $r = \Prosper202\AdCopy\AdCopyCheck::checkCopy($copy, ["google"]);'
            . ' $seconds = (hrtime(true) - $t) / 1e9;'
            . ' echo json_encode(["ads" => $r["summary"]["ads"], "lines" => $r["summary"]["lines"],'
            . ' "not_checked" => $r["ads_not_checked"], "skipped" => count($r["skipped"]),'
            . ' "peak" => memory_get_peak_usage(), "seconds" => $seconds]);';
        $proc = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'max_execution_time=20', '-d', 'display_errors=stderr', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($proc);

        self::assertSame(0, $status, "exit $status: " . substr($out . $err, 0, 600));
        $r = json_decode($out, true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($r);

        return $r;
    }
}
