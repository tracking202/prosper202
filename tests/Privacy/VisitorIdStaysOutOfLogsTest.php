<?php

declare(strict_types=1);

namespace Tests\Privacy;

use PHPUnit\Framework\TestCase;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Conversion\PostbackQueue\Receipt;
use Tests\Support\SourceScan;

/**
 * The raw p202vid is read in few places, and none of them writes it out
 * (HES0). It goes to its keyed hash, back into its own cookie, and to the
 * visitor on the privacy page. tests/live/visitor-id-stays-out-of-logs.sh
 * looks for a known one after a run.
 *
 * Not seen: the value under another variable's name, or inside an array.
 */
final class VisitorIdStaysOutOfLogsTest extends TestCase
{
    /** Who reads the cookie, and why. */
    private const READERS = [
        '202-config/Edge/EdgeVisitReader.php' => 'the id an edge was sent, given to ClickIdentity in the cookie\'s place',
        '202-config/Identity/ClickIdentity.php' => 'the click\'s signal',
        '202-config/connect2.php' => 'whether its visitor withdrew',
        '202-config/static-endpoint-helpers.php' => 'which click a pixel that names none credits (LastClickOfVisitor hashes it)',
        'tracking202/static/privacy.php' => 'the visitor\'s own page',
    ];

    /** The names the raw value has where it is held; elsewhere they may mean another thing. */
    private const NAMES = ['$visitorId', '$vid', '$held', 'cookieValue', 'lostCookie'];
    private const HELD_IN = [
        '202-config/Edge/', '202-config/Identity/', '202-config/Privacy/', '202-config/connect2.php',
        '202-config/static-endpoint-helpers.php', '202-config/Click/LastClickOfVisitor.php', 'tracking202/static/', 'tracking202/redirect/',
    ];

    private const SINKS = [
        'error_log', 'prosper_log', 'trigger_error', 'syslog', 'file_put_contents', 'fwrite', 'fputs', 'fputcsv', 'header', 'print_r',
        'var_export', 'var_dump', 'http_build_query', 'p202logredirecthit', 'p202uncaughtlogline',
    ];

    public function testOnlyTheListedFilesReadTheCookie(): void
    {
        $readers = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            $source = self::withoutComments($source);
            if ($file === '202-config/Identity/RequestSignals.php') {
                continue;
            }
            // The cookie by its name, its constant or its reader; the enum of signal types shares the constant's name.
            if (preg_match('/\bvisitorCookie\s*\(|RequestSignals::VISITOR_COOKIE|\[\s*[\'"]p202vid[\'"]\s*\]/', $source) === 1) {
                $readers[] = $file;
            }
        }
        sort($readers);
        self::assertSame(array_keys(self::READERS), $readers);
    }

    public function testNoneOfThemWritesItOut(): void
    {
        $seen = 0;
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (!self::holds($file)) {
                continue;
            }
            $seen += preg_match_all('/\$(?:visitorId|vid|held)\b/', $source);
            self::assertSame([], self::leaks($source), "$file writes the raw visitor id");
        }
        self::assertGreaterThan(30, $seen, 'the scan saw where the id is held');
    }

    /** An uncaught exception's trace holds the arguments of the calls it came through. */
    public function testEveryParameterThatTakesItIsLeftOutOfTraces(): void
    {
        $marked = 0;
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (!self::holds($file)) {
                continue;
            }
            $source = self::withoutComments($source, true);
            $all = preg_match_all('/\??string \$(?:visitorId|vid|held)\b/', $source);
            $safe = preg_match_all('/#\[\\\\SensitiveParameter\] (?:public )?\??string \$(?:visitorId|vid|held)\b/', $source);
            self::assertSame($all, $safe, "$file takes the raw id as a parameter without #[\\SensitiveParameter]");
            $marked += $safe;
        }
        self::assertGreaterThan(10, $marked);
    }

    /** 202_postback_queue keeps a postback until it is recorded, and for a day after. */
    public function testAQueuedPostbackKeepsNoVisitorId(): void
    {
        $id = str_repeat('a', 32);
        $receipt = Receipt::of(
            ['click_id' => 7, 'user_id' => 1, 'conv_time' => 1700000000, 'once_per_click' => true],
            MatchMethod::CLICK_ID,
            '',
            false,
            '',
            '',
            [],
            [],
            ['subid' => '7', 'p202vid' => $id, 'p202lpid' => $id, 'cust' => 'c-1', 'p202_consent' => '1']
        );
        self::assertNotNull($receipt);
        self::assertStringNotContainsString($id, (string) $receipt->encode());
        self::assertSame(['cust' => 'c-1', 'p202_consent' => '1'], $receipt->identity);
    }

    /** @return iterable<string, array{int, string}> */
    public static function shapes(): iterable
    {
        yield 'logged' => [1, '<?php error_log("withdrew " . $visitorId);'];
        yield 'logged, interpolated' => [1, '<?php error_log("withdrew $visitorId");'];
        yield 'logged from the root' => [1, '<?php \error_log($held);'];
        yield 'logged from a property' => [1, '<?php error_log($this->lostCookie);'];
        yield 'in an exception' => [1, '<?php throw new \RuntimeException("no visitor " . $visitorId);'];
        yield 'written to a file' => [1, '<?php file_put_contents($f, implode(",", [$vid]));'];
        yield 'in a header' => [1, '<?php header("Location: /?v=" . $visitorId);'];
        yield 'hashed for a query' => [0, '<?php $h = $keys->hashes($userId, new IdentitySignal($type, $visitorId));'];
        yield 'beside a log line' => [0, '<?php if ($visitorId !== null) { error_log("gone"); }'];
        yield 'its length' => [0, '<?php $n = strlen($visitorId);'];
    }

    /** @dataProvider shapes */
    public function testTheScanSeesEachShape(int $leaks, string $source): void
    {
        self::assertCount($leaks, self::leaks($source));
    }

    private static function holds(string $file): bool
    {
        foreach (self::HELD_IN as $prefix) {
            if (str_starts_with($file, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> "line: name" of each raw id inside a sink's arguments */
    private static function leaks(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn (array|string $t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $leaks = [];
        foreach ($tokens as $i => $token) {
            if (
                !is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)
                || ($tokens[$i + 1] ?? null) !== '('
            ) {
                continue;
            }
            $name = strtolower(ltrim($token[1], '\\'));
            $built = is_array($tokens[$i - 1] ?? null) && $tokens[$i - 1][0] === T_NEW && str_ends_with($name, 'exception');
            if (!$built && !in_array($name, self::SINKS, true)) {
                continue;
            }
            $depth = 0;
            for ($j = $i + 1; isset($tokens[$j]); $j++) {
                if ($tokens[$j] === '(') {
                    $depth++;
                } elseif ($tokens[$j] === ')' && --$depth === 0) {
                    break;
                } elseif (
                    is_array($tokens[$j]) && in_array($tokens[$j][0], [T_VARIABLE, T_STRING], true)
                    && in_array($tokens[$j][1], self::NAMES, true)
                ) {
                    $leaks[] = $tokens[$j][2] . ': ' . $tokens[$j][1];
                }
            }
        }

        return $leaks;
    }

    private static function withoutComments(string $source, bool $spaced = false): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            $out .= is_array($token)
                ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : ($spaced && $token[0] === T_WHITESPACE ? ' ' : $token[1]))
                : $token;
        }

        return $out;
    }
}
