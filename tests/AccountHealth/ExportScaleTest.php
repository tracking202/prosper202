<?php

declare(strict_types=1);

namespace Tests\AccountHealth;

use PHPUnit\Framework\TestCase;
use Prosper202\AccountHealth\ExportReader;

/**
 * An export at the row cap, of the costliest shape of each kind, is checked
 * inside a production request's memory and in seconds; one row more is
 * refused, never cut short. Each runs in a child PHP at 96 MB: a request
 * gets 128 MB by default, and the bootstrap and the request body take the
 * rest. The sandboxes' own PHP has no memory limit (CLAUDE.md), so the
 * limit is set on the child, and the answer is asserted, not just the
 * absence of a fatal.
 *
 * The shapes are the ones that cost most per row: a keyword with a
 * campaign of its own and no campaign report (its spend summed from the
 * keyword), a responsive ad with every headline, an ad group with a
 * campaign of its own, and negatives that are tried and do not block:
 * an exact negative of each keyword's text in other ad groups, a phrase
 * negative of every keyword's words out of order, and distinct phrase
 * negatives made only of words every keyword holds (of 8 or 9 words, and of
 * 40, more than the phrase automaton holds), and distinct broad negatives
 * of words most keywords hold (alpha, beta and gamma; 11 of 20 words against
 * keywords of 10). And one cell of quotes as
 * long as the byte cap allows, which once took minutes to split.
 */
final class ExportScaleTest extends TestCase
{
    private const string LIMIT = '96M';

    /**
     * The most a check may hold, well under LIMIT: a check near the limit
     * passes or fails by where its allocations fall, which an unrelated file
     * a few KB longer changes.
     */
    private const int HELD_BYTES = 80 * 1024 * 1024;

    private const float SECONDS = 15.0;

    /** @return array<string, mixed> */
    private static function probe(string $shape, int $rows): array
    {
        $cmd = [PHP_BINARY, '-d', 'memory_limit=' . self::LIMIT, '-d', 'max_execution_time=' . (int) (self::SECONDS * 4), __DIR__ . '/fixtures/scale-probe.php', dirname(__DIR__, 2) . '/vendor/autoload.php', $shape, (string) $rows];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, "the $shape export at $rows rows: exit $code\n$out\n$err");
        $answer = json_decode(trim($out), true);
        self::assertIsArray($answer, $out . $err);

        return $answer;
    }

    /** @return iterable<string, array{string}> */
    public static function shapes(): iterable
    {
        foreach (['keyword-per-campaign', 'ads', 'groups', 'terms', 'sculpt', 'phrasemiss', 'phrase-distinct', 'phrase-long', 'broad-shared', 'broad-subsets'] as $shape) {
            yield $shape => [$shape];
        }
    }

    /** @dataProvider shapes */
    public function testAnExportAtTheRowCapIsChecked(string $shape): void
    {
        $answer = self::probe($shape, ExportReader::MAX_ROWS);

        self::assertArrayNotHasKey('refused', $answer, (string) ($answer['refused'] ?? ''));
        self::assertSame(ExportReader::MAX_ROWS, $answer['rows']);
        self::assertGreaterThan(0, $answer['checked']);
        self::assertLessThan(self::HELD_BYTES, $answer['held'], "the $shape export held {$answer['held']} bytes");
        self::assertLessThan(self::SECONDS, $answer['seconds'], "the $shape export took {$answer['seconds']} s");
    }

    public function testACellOfQuotesAsLongAsTheByteCapIsRead(): void
    {
        $answer = self::probe('quote-cell', 1);

        self::assertArrayNotHasKey('refused', $answer, (string) ($answer['refused'] ?? ''));
        self::assertSame(1, $answer['rows']);
        self::assertGreaterThan(4_000_000, $answer['longest']);
        self::assertLessThan(self::SECONDS, $answer['seconds'], "the cell of quotes took {$answer['seconds']} s");
    }

    /**
     * A keyword of one word repeated to the byte cap, and a phrase negative
     * of that word as many times as the phrase automaton holds, ending in a
     * word that never follows: trying the negative at every word of the
     * keyword once took minutes.
     */
    public function testALongRunOfOneWordIsChecked(): void
    {
        $answer = self::probe('phrase-run', 3);

        self::assertArrayNotHasKey('refused', $answer, (string) ($answer['refused'] ?? ''));
        self::assertSame(3, $answer['rows']);
        self::assertGreaterThan(3_000_000, $answer['longest']);
        self::assertLessThan(self::SECONDS, $answer['seconds'], "the run took {$answer['seconds']} s");
    }

    public function testOneRowOverTheCapIsRefusedNamingTheCap(): void
    {
        $answer = self::probe('keyword-per-campaign', ExportReader::MAX_ROWS + 1);

        self::assertSame('The export has more than 25,000 rows, more than one check reads. Export fewer reports, or fewer campaigns at a time, and check the rest separately.', $answer['refused'] ?? null);
    }
}
