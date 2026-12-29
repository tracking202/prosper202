<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * The server's message for a refused statement repeats the value refused, so
 * the argument of a log call reads a handle's `->error` only through
 * p202FailedQueryMessage(). The statements listed send no value.
 *
 * Reads the log call's own argument: an error copied to a variable first, and
 * an exception's getMessage(), are not seen (Connection takes the values out
 * of the latter).
 */
final class LoggedServerErrorsKeepNoValueTest extends TestCase
{
    /** file => log calls of a statement that is fixed text; only shrinks */
    private const FIXED_STATEMENTS = [
        '202-config/Database/PartitionInstaller.php' => 1, // SET sql_mode
        '202-config/class-dataengine.php' => 2, // DROP TEMPORARY TABLE
        '202-lost-pass.php' => 1, // the install's own domain
        'api/v3/Apps/Apple/PostbackReceiver.php' => 1, // prepare(), placeholders only
    ];

    /** @return list<int> the lines of log calls whose argument has a bare ->error */
    private static function scan(string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => !$token->isIgnorable()
        ));
        $lines = [];
        $log = null; // the depth of the log call's own parenthesis
        $safe = null; // the same for p202FailedQueryMessage()'s
        $depth = 0;
        foreach ($tokens as $i => $token) {
            if ($token->text === '(') {
                $depth++;
                $called = $i > 0 ? strtolower(ltrim($tokens[$i - 1]->text, '\\')) : '';
                if ($log === null && in_array($called, ['error_log', 'prosper_log'], true)) {
                    $log = $depth;
                } elseif ($log !== null && $safe === null && $called === 'p202failedquerymessage') {
                    $safe = $depth;
                }
            } elseif ($token->text === ')') {
                $log = $log === $depth ? null : $log;
                $safe = $safe === $depth ? null : $safe;
                $depth--;
            } elseif (
                $log !== null && $safe === null
                && $token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                && ($tokens[$i + 1]->text ?? '') === 'error'
                && ($tokens[$i + 2]->text ?? '') !== '('
            ) {
                $lines[] = $token->line;
            }
        }

        return $lines;
    }

    public function testALogCallTakesTheValuesOutOfTheServersMessage(): void
    {
        $found = [];
        $where = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            $lines = self::scan($source);
            if ($lines !== []) {
                $found[$file] = count($lines);
                $where[] = $file . ':' . implode(',', $lines);
            }
        }
        ksort($found);

        self::assertSame(self::FIXED_STATEMENTS, $found, "Logged as the server said it:\n" . implode("\n", $where));
    }

    /** @dataProvider shapes */
    public function testTheScanSeesTheCall(string $code, int $bare): void
    {
        self::assertCount($bare, self::scan('<?php ' . $code));
    }

    /** @return array<string, array{string, int}> */
    public static function shapes(): array
    {
        return [
            'joined' => ["error_log('x: ' . \$db->error);", 1],
            'interpolated' => ['error_log("x: {$db->error}");', 1],
            'interpolated, no braces' => ['error_log("x: $db->error");', 1],
            'null-safe' => ["\\error_log('x: ' . \$this->db?->error);", 1],
            'in a call' => ["prosper_log('a', sprintf('%s', (\$stmt->error)));", 1],
            'beside a safe one' => ['error_log(p202FailedQueryMessage($db->errno, $db->error) . $db->error);', 1],
            'safe' => ["error_log('x: ' . \\p202FailedQueryMessage(\$db->errno, \$db->error));", 0],
            'not logged' => ['$said = $db->error; error_log("x");', 0],
            'a method' => ['error_log($this->error("x"));', 0],
        ];
    }
}
