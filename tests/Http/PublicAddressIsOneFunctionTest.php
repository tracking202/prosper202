<?php

declare(strict_types=1);

namespace Tests\Http;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * "Is this address public" has one answer in served code, PublicAddress,
 * which names its ranges. filter_var()'s range flags answer it differently
 * on different PHP builds (their IPv6 list was rewritten in 8.3.16), so no
 * served file names them: as a constant (bare, fully qualified, imported
 * with `use const`) or in a string (constant('…')). Comments may mention
 * them. A flag spelled as its integer value is not seen.
 */
final class PublicAddressIsOneFunctionTest extends TestCase
{
    private const FLAGS = ['FILTER_FLAG_NO_PRIV_RANGE', 'FILTER_FLAG_NO_RES_RANGE', 'FILTER_FLAG_GLOBAL_RANGE'];

    /** @return list<string> "line: what" for each use of a range flag */
    private static function uses(string $source): array
    {
        $found = [];
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) {
                continue;
            }
            foreach (self::FLAGS as $flag) {
                if (stripos($token[1], $flag) !== false) {
                    $found[] = $token[2] . ': ' . token_name($token[0]) . ' ' . trim($token[1]);
                }
            }
        }

        return $found;
    }

    public function testNoServedFileNamesTheRangeFlags(): void
    {
        $found = [];
        foreach (SourceScan::phpFiles() as $file => $source) {
            foreach (self::uses($source) as $use) {
                $found[] = "$file:$use";
            }
        }

        self::assertSame([], $found, "Ask Prosper202\\Http\\PublicAddress instead:\n" . implode("\n", $found));
        self::assertArrayHasKey('202-config/Http/PublicAddress.php', SourceScan::phpFiles(), 'the scan reads the tree');
    }

    /** @return array<string, array{0: string}> */
    public static function planted(): array
    {
        return [
            'bare' => ['<?php $p = filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE);'],
            'fully qualified' => ['<?php $p = filter_var($a, FILTER_VALIDATE_IP, \FILTER_FLAG_NO_RES_RANGE);'],
            'the global flag' => ['<?php $p = filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);'],
            'imported' => ["<?php namespace A;\nuse const FILTER_FLAG_NO_RES_RANGE;\n\$p = 1;"],
            'by name' => ["<?php \$p = filter_var(\$a, FILTER_VALIDATE_IP, constant('FILTER_FLAG_NO_RES_RANGE'));"],
            'in an interpolated string' => ["<?php \$p = constant(\"FILTER_FLAG_NO_PRIV_RANGE{\$x}\");"],
            'in a heredoc' => ["<?php \$p = constant(<<<T\nFILTER_FLAG_NO_RES_RANGE\nT);"],
            'lower case' => ['<?php $p = filter_var($a, FILTER_VALIDATE_IP, \filter_flag_no_res_range);'],
        ];
    }

    /** @dataProvider planted */
    public function testTheScanSeesEachSpelling(string $source): void
    {
        self::assertNotSame([], self::uses($source));
    }

    public function testACommentIsNotAUse(): void
    {
        self::assertSame([], self::uses("<?php\n// FILTER_FLAG_NO_RES_RANGE changed in PHP 8.3.16\n/** FILTER_FLAG_NO_PRIV_RANGE */\n\$p = 1;"));
    }
}
