<?php

declare(strict_types=1);

namespace Tests\Report;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceScan;

/**
 * Whether revenue in another currency leaves a profit unknown is
 * ClickCurrencies::hasMoney()'s to say. `other_currencies` keeps a sale
 * refunded in full, at 0, so asking whether the list is empty called a known
 * profit unknown.
 *
 * Reads a test of the key where it stands: compared with [], under empty(),
 * !, !empty() or count(), or bare as a condition; and the same of
 * otherRevenue(), which is the list as text. A list copied to another
 * variable first is not seen.
 */
final class OtherCurrenciesAreAskedForMoneyTest extends TestCase
{
    /** @return list<int> the lines that ask whether the list is empty */
    private static function asksWhetherEmpty(string $source): array
    {
        // The code with no space in it, and the line each token starts at.
        $code = '';
        $lineAt = [];
        foreach (\PhpToken::tokenize($source) as $token) {
            if (!$token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_INLINE_HTML])) {
                $lineAt[strlen($code)] = $token->line;
                $code .= $token->text;
            }
        }
        $list = <<<'RE'
            \$\w+(?:->\w+)*(?:\[[^\[\]]*\])*\[['"](?:\w+_)?(?:other_currencies|otherCurrencies)['"]\]
            RE;
        // Its text, by a call whose arguments hold up to three more pairs of parentheses.
        $arguments = '[^()]*';
        for ($pairs = 0; $pairs < 3; $pairs++) {
            $arguments = "(?:[^()]++|\\($arguments\\))*";
        }
        $list = "(?:$list|[\\\\\\w$]+(?:::|->)otherRevenue\\($arguments\\))";
        $value = '\(*' . $list . '(?:\?\?(?:\[\]|null|array\(\))\)*)*\)*';
        $none = '(?:\[\]|array\(\)|0|null)';
        $shapes = [
            "/{$value}[!=]==?$none/",
            "/{$none}[!=]==?$value/",
            "/(?:empty|count|sizeof)\\($value/i",
            "/!{$value}[;,)?&|]/",
            "/(?:if|while)\\({$value}[{:]/",
            "/(?:&&|\\|\\|){$value}[;,)?&|]/",
            // In parentheses of its own, not a call's.
            '/(?<![\w\])])(?:' . $list . '|\(' . $list . '(?:\?\?(?:\[\]|null))?\))(?:&&|\|\||\?(?!\?|->))/',
        ];
        $lines = [];
        foreach ($shapes as $shape) {
            if (preg_match_all($shape, $code, $found, PREG_OFFSET_CAPTURE) === false) {
                throw new \RuntimeException('The scan failed: ' . preg_last_error_msg());
            }
            foreach ($found[0] as [, $at]) {
                // The match's own token, or the last one begun before it.
                while (!isset($lineAt[$at])) {
                    $at--;
                }
                $lines[] = $lineAt[$at];
            }
        }
        sort($lines);

        return array_values(array_unique($lines));
    }

    public function testNoReaderAsksWhetherTheListIsEmpty(): void
    {
        $found = [];
        $read = 0;
        foreach (SourceScan::phpFiles() as $path => $source) {
            $read += preg_match_all('/[\'"](?:\w+_)?(?:other_currencies|otherCurrencies)[\'"]/', $source);
            foreach (self::asksWhetherEmpty($source) as $line) {
                $found[] = "$path:$line";
            }
        }
        self::assertGreaterThan(20, $read, 'the scan reads the files that name the list');
        self::assertSame([], $found, 'Ask ClickCurrencies::hasMoney(): an entry at 0 is a sale refunded in full, and the profit beside it is known');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function spellings(): iterable
    {
        yield 'compared' => ["if (\$row['other_currencies'] !== []) {}", true];
        yield 'with a fallback' => ["\$a = (\$row['other_currencies'] ?? []) === [];", true];
        yield 'loosely' => ["\$a = \$row['other_currencies'] == [];", true];
        yield 'the other way round' => ["\$a = [] !== \$r['summary']['other_currencies'];", true];
        yield 'over two lines' => ["\$a = \$b\n && (\$s['other_currencies']\n ?? []) === [];", true];
        yield 'empty' => ["\$a = empty(\$o['previous_other_currencies']);", true];
        yield 'not empty' => ["\$a = !empty(\$this->o['other_currencies']);", true];
        yield 'counted' => ["\$a = count(\$row['other_currencies'] ?? []) > 0;", true];
        yield 'negated' => ["\$a = !\$row['otherCurrencies'];", true];
        yield 'bare' => ["if (\$row['other_currencies']) {}", true];
        yield 'chosen by' => ["\$a = \$row['other_currencies'] ? 1 : 2;", true];
        yield 'chosen by, with a fallback' => ["\$a = (\$row['other_currencies'] ?? []) ? 1 : 2;", true];
        yield 'asked for money, then chosen by' => ["\$a = (ClickCurrencies::hasMoney(\$row['other_currencies']) ? 'a' : 'b');", false];
        yield 'and' => ["\$a = \$b && \$row['other_currencies'];", true];
        yield 'asked for money' => ["\$a = \$b && !ClickCurrencies::hasMoney(\$row['other_currencies'] ?? []);", false];
        yield 'given on' => ["\$a = ['other_currencies' => \$row['other_currencies'] ?? []];", false];
        yield 'walked' => ["foreach (\$row['other_currencies'] ?? [] as \$o) {}", false];
        yield 'its text compared' => ["if (\$t !== null && \$C::otherRevenue(\$t['combined'] ?? \$t) !== []) {}", true];
        yield 'its text, of a call of a call' => ["\$a = [] === self::otherRevenue(array_merge(f(\$t), []));", true];
        yield 'its text counted' => ["\$a = count(\\Tracking202\\Analyze\\Page::otherRevenue(\$t));", true];
        yield 'its text chosen by' => ["\$a = self::otherRevenue(\$t) ? 1 : 2;", true];
        yield 'its text joined' => ["\$a = implode('; ', self::otherRevenue(\$group));", false];
        yield 'its text walked' => ["\$a = \$b && array_map(f(...), \$C::otherRevenue(\$g));", false];
        yield 'in a comment' => ["// \$row['other_currencies'] !== []", false];
    }

    /** @dataProvider spellings */
    public function testEverySpellingIsRead(string $code, bool $asks): void
    {
        self::assertSame($asks, self::asksWhetherEmpty("<?php\n$code") !== []);
    }
}
