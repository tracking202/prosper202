<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Database\SchemaInstaller;

/**
 * GET /reports/waste reads up to WASTE_VETO_MAX_ROWS rows' conversions and
 * names past the rows it judges, and has to answer within the 128 MB a
 * production PHP request gets at that bound with every name at its
 * column's width. It buffered every converting row and kept every name,
 * and a c1 breakdown of 100,000 converting 350-character values ran out of
 * memory. Each answer is asked in a child PHP at memory_limit=128M, since
 * running out of memory is a fatal error no test can catch: c1 (no names
 * kept), keyword and utm_term cut at their costliest rows (exact keys kept),
 * and the same two with every converting click filtered, so nothing is cut
 * and every converting row is a veto read for its words.
 *
 * Skips unless a scratch database is configured (P202_TEST_DB_HOST,
 * P202_TEST_DB_PORT, P202_TEST_DB_USER, P202_TEST_DB_PASS, P202_TEST_DB_NAME);
 * it installs the schema there and writes user 6051's rows.
 *
 * @group integration
 */
final class WasteMemoryBoundIntegrationTest extends TestCase
{
    private const USER = 6051;

    /** Distinct values in the window: both reads' bound, so neither falls back. */
    private const ROWS = ReportsController::WASTE_VETO_MAX_ROWS;

    /** Peak bytes allowed in the child, under the 128M it runs at. */
    private const PEAK_CEILING = 40 * 1024 * 1024;

    private const LOSERS = [
        'wmb free boots one', 'wmb free boots two', 'wmb free boots three',
        'wmb cheap socks red', 'wmb cheap socks blue', 'wmb cheap socks green',
    ];

    /** The exact negatives: every loser but the first, whose twin converted. */
    private const EXACT = "[wmb free boots two]\n[wmb free boots three]\n"
        . "[wmb cheap socks red]\n[wmb cheap socks blue]\n[wmb cheap socks green]";

    private static ?\mysqli $db = null;

    public static function setUpBeforeClass(): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        if (!function_exists('_mysqli_query')) {
            eval('function _mysqli_query($dbOrSql, $sql = null) '
                . '{ return $sql === null ? null : $dbOrSql->query($sql); }');
        }
        mysqli_report(MYSQLI_REPORT_STRICT);
        try {
            $db = @mysqli_connect(
                $host,
                (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
                (string) (getenv('P202_TEST_DB_PASS') ?: ''),
                (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
                (int) (getenv('P202_TEST_DB_PORT') ?: 3306)
            );
        } catch (\Throwable) {
            return;
        }
        if (!$db) {
            return;
        }
        $db->query("SET SESSION sql_mode=''");
        (new SchemaInstaller($db))->install();
        self::$db = $db;
        self::cleanUp();
        self::seed();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$db !== null) {
            self::cleanUp();
            self::$db->close();
        }
        self::$db = null;
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            self::markTestSkipped('No test database configured (P202_TEST_DB_HOST).');
        }
    }

    private static function cleanUp(): void
    {
        self::q('DELETE FROM 202_dataengine WHERE user_id = ' . self::USER);
        self::q("DELETE FROM 202_tracking_c1 WHERE c1 LIKE 'wmb %'");
        self::q("DELETE FROM 202_keywords WHERE keyword LIKE 'wmb %'");
        self::q("DELETE FROM 202_utm_term WHERE utm_term LIKE 'wmb %'");
    }

    private static function q(string $sql): void
    {
        self::assertTrue(self::$db->query($sql), self::$db->error . ' in ' . $sql);
    }

    /** "wmb <n>" and distinct words after it, to $width characters: as many words, and pairs, as a name holds. */
    private static function nameOf(int $n, int $width): string
    {
        $name = "wmb $n";
        for ($i = 0; strlen($name) < $width; $i++) {
            $name .= ' ' . substr(md5("$n.$i"), 0, 6);
        }

        return substr($name, 0, $width);
    }

    /**
     * ROWS distinct c1, keyword and utm_term values, one click each, each at
     * its column's width: six losers (about $10,000 each, no sale), and the
     * rest converting at $1: an exact twin of the first loser and a
     * "wmb free gift" among them.
     */
    private static function seed(): void
    {
        $rows = [];
        foreach (self::LOSERS as $i => $loser) {
            $rows[] = [$loser, $loser, $loser, 10000.0 - 100 * $i, 0];
        }
        $rows[] = ['wmb twin c1', 'WMB Free  Boots One', 'WMB Free  Boots One', 0.01, 1];
        $rows[] = ['wmb gift c1', 'wmb free gift', 'wmb free gift', 0.01, 1];
        for ($n = count($rows); $n < self::ROWS; $n++) {
            $rows[] = [self::nameOf($n, 350), self::nameOf($n, 150), self::nameOf($n, 350), 1.0, 1];
        }

        $time = time() - 3600;
        $clickId = 7400000;
        foreach (array_chunk($rows, 1000) as $chunk) {
            $ids = [];
            foreach (['202_tracking_c1', '202_keywords', '202_utm_term'] as $i => $table) {
                $column = ['c1', 'keyword', 'utm_term'][$i];
                $values = array_map(
                    static fn (array $r): string => "('" . self::$db->real_escape_string($r[$i]) . "')",
                    $chunk
                );
                self::q("INSERT INTO $table ($column) VALUES " . implode(', ', $values));
                $first = (int) self::$db->insert_id;
                $ids[$column] = range($first, $first + count($chunk) - 1);
            }
            $values = [];
            foreach ($chunk as $k => [, , , $cost, $leads]) {
                $clickId++;
                $values[] = '(' . self::USER . ", $clickId, $time, {$ids['c1'][$k]}, {$ids['keyword'][$k]}, "
                    . "{$ids['utm_term'][$k]}, 1, $leads, 0, $cost, 0)";
            }
            self::q('INSERT INTO 202_dataengine'
                . ' (user_id, click_id, click_time, c1_id, keyword_id, utm_term_id,'
                . ' clicks, leads, income, cost, click_filtered)'
                . ' VALUES ' . implode(', ', $values));
        }
    }

    public function testEachBreakdownAnswersAtTheBoundWithinTheMemoryOfARequest(): void
    {
        $c1 = self::wasteInAChild('c1');
        self::assertTrue($c1['truncated']);
        $exclusions = array_column($c1['fixes']['google']['lists'], 'text', 'title')['Placement exclusion list'] ?? '';
        self::assertSame(self::lines(implode("\n", self::LOSERS)), self::lines($exclusions), 'no fallback: the losers are cut');
        self::assertNull($c1['fixes']['google']['note']);

        foreach (['keyword', 'utm_term'] as $breakdown) {
            $cut = self::wasteInAChild($breakdown);
            self::assertTrue($cut['truncated'], $breakdown);
            self::assertSame([], $cut['word_drains'], $breakdown);
            self::assertSame(
                self::lines(self::EXACT),
                self::lines(self::exactList($cut)),
                "$breakdown: the twin past the cut spares the first loser, and only it"
            );
        }

        // Only the losers' clicks are real: nothing is cut off, and every
        // converting row is read past the judged ones, for its words too.
        self::q('UPDATE 202_dataengine SET click_filtered = 1 WHERE leads > 0 AND user_id = ' . self::USER);
        try {
            foreach (['keyword', 'utm_term'] as $breakdown) {
                $whole = self::wasteInAChild($breakdown);
                self::assertFalse($whole['truncated'], $breakdown);
                self::assertSame(
                    ['cheap', 'socks'],
                    array_column($whole['word_drains'], 'phrase'),
                    "$breakdown: the twin's words are no phrase negative, and the rest of the losers' are"
                );
                self::assertSame(
                    self::lines(self::EXACT),
                    self::lines(self::exactList($whole)),
                    $breakdown
                );
            }
        } finally {
            self::q('UPDATE 202_dataengine SET click_filtered = 0 WHERE user_id = ' . self::USER);
        }
    }

    /** @param array<string, mixed> $answer */
    /**
     * A list's lines in sorted order: rows of like figures are judged by
     * different folds' priors, so the order they are listed in is not asked.
     *
     * @return ?list<string>
     */
    private static function lines(?string $text): ?array
    {
        if ($text === null) {
            return null;
        }
        $lines = explode("\n", $text);
        sort($lines);

        return $lines;
    }

    private static function exactList(array $answer): ?string
    {
        $lists = array_column($answer['fixes']['google']['lists'], 'text', 'title');

        return $lists['Negative keywords, exact match'] ?? null;
    }

    /**
     * GET /reports/waste for $breakdown in a child PHP at memory_limit=128M.
     *
     * @return array<string, mixed> the answer, and its child's peak memory under `peak`
     */
    private static function wasteInAChild(string $breakdown): array
    {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        $env = [];
        foreach (['HOST', 'PORT', 'USER', 'PASS', 'NAME'] as $k) {
            $env[$k] = (string) getenv("P202_TEST_DB_$k");
        }
        $code = 'require ' . var_export($autoload, true) . ';'
            . ' function _mysqli_query($dbOrSql, $sql = null) { return $sql === null ? null : $dbOrSql->query($sql); }'
            . ' mysqli_report(MYSQLI_REPORT_STRICT);'
            . ' $e = ' . var_export($env, true) . ';'
            . ' $db = mysqli_connect($e["HOST"], $e["USER"] ?: "root", $e["PASS"],'
            . ' $e["NAME"] ?: "prosper202", (int) ($e["PORT"] ?: 3306));'
            . ' $db->query("SET SESSION sql_mode=\'\'");'
            . ' $a = (new \Api\V3\Controllers\ReportsController($db, ' . self::USER . '))->waste('
            . '["period" => "last7", "target_cpa" => "20", "breakdown" => ' . var_export($breakdown, true) . ']);'
            . ' $a["peak"] = memory_get_peak_usage();'
            . ' echo json_encode($a, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);';
        $proc = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'display_errors=stderr', '-r', $code],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($proc);

        self::assertSame(0, $status, "$breakdown: exit $status: " . substr($err . $out, 0, 600));
        $answer = json_decode($out, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        fwrite(STDERR, sprintf("waste %s: peak %.1f MB\n", $breakdown, $answer['peak'] / 1048576));
        self::assertLessThan(self::PEAK_CEILING, $answer['peak'], "$breakdown: peak memory at the bound");

        return $answer;
    }
}
