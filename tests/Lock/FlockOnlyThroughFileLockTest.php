<?php

declare(strict_types=1);

namespace Tests\Lock;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * A lock file opened without 'e' is inherited by every process its holder
 * starts, which keeps the lock after the holder exits; one made under the
 * process's umask may be one another user cannot lock. FileLock does both,
 * so a flock() in the served tree is FileLock's, or listed here with why it
 * is not: file => [calls, why].
 */
final class FlockOnlyThroughFileLockTest extends TestCase
{
    /** @var array<string, array{int, string}> */
    private const LISTED = [
        '202-config/Lock/FileLock.php' => [4, 'the helper'],
        '202-config/Click/UnsavedClickRedirects.php' => [
            2,
            'the click path\'s outage count: tried for about 30 ms and dropped rather than keep a visitor waiting or'
                . ' throw, held for one file write, starting no process',
        ],
        '202-config/Destinations/Ga4RefundJournal.php' => [
            1,
            'the GA4 refund journal: a purchase\'s lock file also holds its receipt\'s digest, read and written through'
                . ' the locked handle, and a second worker waits its turn, which FileLock does not do; held for one'
                . ' change of the receipt, starting no process',
        ],
        'api/v3/Support/ServerStateStore.php' => [
            12,
            'the API state store, outside 202-config: each lock held for one change of its own files inside a'
                . ' request, under the directory TempDirPathsTest lists, starting no process',
        ],
    ];

    public function testEveryFlockIsFileLocksOrListed(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $path => $source) {
            $count = self::calls($source);
            if ($count > 0) {
                $found[$path] = $count;
            }
        }
        $expected = array_map(static fn (array $entry): int => $entry[0], self::LISTED);
        ksort($expected);
        ksort($found);

        self::assertSame($expected, $found, "Take a lock file with Prosper202\\Lock\\FileLock: it opens the file"
            . " close-on-exec and makes it 0644, so a process the holder starts does not keep the lock and another"
            . ' user can take it. A flock() that cannot is listed here with why.');
    }

    /** @return iterable<string, array{string, int}> */
    public static function shapes(): iterable
    {
        yield 'a call' => ['<?php flock($h, LOCK_EX | LOCK_NB);', 1];
        yield 'fully qualified, in a condition' => ['<?php if (\flock($h, LOCK_EX)) {}', 1];
        yield 'two' => ['<?php flock($h, LOCK_SH); flock($h, LOCK_UN);', 2];
        yield 'a method of that name is not it' => ['<?php $o->flock($h); X::flock($h);', 0];
        yield 'a function declared with the name is not a call' => ['<?php function flock() {}', 0];
        yield 'a comment or a string is not a call' => ["<?php // flock(\$h)\n\$s = 'flock(';", 0];
    }

    /** @dataProvider shapes */
    public function testTheShapesACallTakes(string $source, int $expected): void
    {
        self::assertSame($expected, self::calls($source));
    }

    private static function calls(string $source): int
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $notTheFunction = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW];
        $count = 0;
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || SourceScan::callableName($token[0], $token[1]) !== 'flock') {
                continue;
            }
            $before = $tokens[$i - 1] ?? null;
            $method = is_array($before) && in_array($before[0], $notTheFunction, true);
            if (($tokens[$i + 1] ?? null) === '(' && !$method) {
                $count++;
            }
        }

        return $count;
    }
}
