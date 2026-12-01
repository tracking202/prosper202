<?php

declare(strict_types=1);

namespace Tests\Api\V3;

use PHPUnit\Framework\TestCase;

/**
 * The v3 API reads a decimal number in a request with one reader,
 * DecimalText, as strict as the whole-number readers (documentation/
 * invariants/api.md, API-06). is_numeric() accepts " 1.5\n", "1e1", ".5" and
 * "10.", so a body read with it accepts texts a field read with DecimalText
 * refuses.
 *
 * Every call of is_numeric() under api/v3 is counted per file, and each file
 * that may call it is listed with what it reads: a value the database or
 * another server answered, never a request. The list only shrinks.
 */
final class RequestDecimalsHaveOneReaderTest extends TestCase
{
    /** file under api/v3 => [calls, what they read] */
    private const STORED_VALUES = [
        'Controller.php' => [1, 'numericDecimals(): a DECIMAL column as mysqli answers it'],
        'Controllers/ClicksController.php' => [3, "a click row's money columns"],
        'Controllers/ConversionsController.php' => [2, "a conversion row's payout and stated amount"],
        'Controllers/ReportsController.php' => [2, 'report metrics as the database answered them'],
        'Controllers/UsersController.php' => [1, "an exchange-rate service's answer"],
    ];

    public function testIsNumericReadsOnlyStoredValues(): void
    {
        $root = dirname(__DIR__, 3) . '/api/v3/';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $calls = self::isNumericCalls((string) file_get_contents($file->getPathname()));
            if ($calls > 0) {
                $found[substr($file->getPathname(), strlen($root))] = $calls;
            }
        }
        ksort($found);
        $expected = array_map(static fn (array $entry): int => $entry[0], self::STORED_VALUES);
        ksort($expected);
        self::assertSame(
            $expected,
            $found,
            'is_numeric() under api/v3 outside the listed reads of stored values: read a request\'s number'
                . ' with Api\V3\Support\DecimalText (or QueryInt, or the base controller\'s fields)'
        );
    }

    public function testTheScanSeesEveryCallForm(): void
    {
        self::assertSame(4, self::isNumericCalls('<?php is_numeric($a); \is_numeric($b); IS_NUMERIC($c); is_numeric ($d);'));
        self::assertSame(0, self::isNumericCalls('<?php $o->is_numeric($a); X::is_numeric($b); function is_numeric_ish() {} // is_numeric($c)'));
    }

    /** Calls of the global is_numeric() in $code, read from its tokens. */
    private static function isNumericCalls(string $code): int
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($code),
            static fn (\PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])
        ));
        $calls = 0;
        foreach ($tokens as $i => $token) {
            $name = $token->is(T_NAME_FULLY_QUALIFIED) ? ltrim($token->text, '\\') : ($token->is(T_STRING) ? $token->text : null);
            if ($name === null || strtolower($name) !== 'is_numeric') {
                continue;
            }
            $before = $tokens[$i - 1] ?? null;
            if ($before !== null && $before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW])) {
                continue;
            }
            if (($tokens[$i + 1] ?? null)?->text === '(') {
                $calls++;
            }
        }

        return $calls;
    }
}
