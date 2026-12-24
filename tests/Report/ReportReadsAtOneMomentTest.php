<?php

declare(strict_types=1);

namespace Tests\Report;

use Api\V3\Controllers\ReportsController;
use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\AttributionReports;
use Tests\Support\SourceScan;

/**
 * Every public method of ReportsController that reads the database reads
 * through atOneMoment(), so a report's figures are of one snapshot
 * (AnswersAreOfOneMomentIntegrationTest runs them), or is listed here with
 * why it need not. Who names a report's currency beside its figures reads
 * both at one moment too.
 */
final class ReportReadsAtOneMomentTest extends TestCase
{
    private const array ONE_STATEMENT = [
        'accountCurrency' => 'one row',
        'payout' => 'one row',
        'firstOrderAmounts' => 'one statement, after the account\'s time zone',
    ];

    /** Public methods of AttributionReports with no snapshot of their own: breakdownAll()'s first rows, and what is kept from the last read. */
    private const array ATTRIBUTION_APART = ['breakdown', 'lastServedHours', 'spendLedger'];

    /** Files making a ReportsController that read the account's currency outside atOneMoment(), and why. */
    private const array CURRENCY_APART = [
        'api/v3/Controllers/AccountHealthController.php' => 'the currency a Google export without one is read in; sales in another are not used',
        'api/v3/Controllers/CohortCurvesController.php' => 'reads whole past months in parts, over temporary tables of its own',
        'api/v3/Controllers/PriceTestsController.php' => 'answer() is run in the snapshot (PriceTestResultsIntegrationTest)',
        'tracking202/overview/late-sales.php' => 'only when the report answered none',
    ];

    public function testEveryReportMethodReadsAtOneMoment(): void
    {
        $class = new \ReflectionClass(ReportsController::class);
        $lines = file((string) $class->getFileName());
        self::assertIsArray($lines);
        $held = 0;
        $apart = [];
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isConstructor()) {
                continue;
            }
            $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
            if (self::isHeld($source, $method->getName())) {
                $held++;
            } else {
                $apart[] = $method->getName();
            }
        }
        sort($apart);
        $listed = array_keys(self::ONE_STATEMENT);
        sort($listed);
        self::assertSame($listed, $apart, 'reads outside atOneMoment(): wrap it, or list why it is one statement');
        self::assertGreaterThan(18, $held);
    }

    /** The attribution reports the same: AttributionReports reads through its connection's atOneMoment(). */
    public function testEveryAttributionReportReadsAtOneMoment(): void
    {
        $class = new \ReflectionClass(AttributionReports::class);
        $lines = file((string) $class->getFileName());
        self::assertIsArray($lines);
        $apart = [];
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $source = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
            if (!$method->isStatic() && !$method->isConstructor() && !self::isHeld($source, $method->getName())) {
                $apart[] = $method->getName();
            }
        }
        sort($apart);
        self::assertSame(self::ATTRIBUTION_APART, $apart, 'reads outside atOneMoment(): wrap it, or list why it need not');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function bodies(): iterable
    {
        yield 'the wrapper' => ['return $this->atOneMoment(fn (): array => $this->xNow($a));', true];
        yield 'the wrapper, through the connection' => ['return $this->conn->atOneMoment(fn (): array => $this->xNow($a));', true];
        yield 'no wrapper' => ['return $this->xNow($a);', false];
        yield 'a read before it' => ['$b = $this->y(); return $this->atOneMoment(fn (): array => $this->xNow($b));', false];
        yield 'another read in the arguments' => ['return $this->atOneMoment(fn (): array => $this->yNow($a));', false];
        yield 'joined to another read' => ['return $this->atOneMoment(fn (): array => $this->xNow($a)) + $this->y();', false];
        yield 'named in a comment' => ['/* return $this->atOneMoment(fn (): array => $this->xNow($a)); */ return $this->xNow($a);', false];
    }

    /** @dataProvider bodies */
    public function testTheScanReadsEachBody(string $body, bool $held): void
    {
        self::assertSame($held, self::isHeld("public function x(array \$a): array\n    {\n        $body\n    }\n", 'x'));
    }

    public function testTheCurrencyNamedBesideAReportIsReadWithIt(): void
    {
        $apart = [];
        $inside = 0;
        foreach (SourceScan::phpFiles() as $file => $source) {
            if (preg_match('/new\s+[\w\\\\]*ReportsController\b/i', $source) !== 1) {
                continue;
            }
            [$in, $out] = self::currencyReads($source);
            $inside += $in;
            if ($out > 0) {
                $apart[] = $file;
            }
        }
        sort($apart);
        $listed = array_keys(self::CURRENCY_APART);
        sort($listed);
        self::assertSame($listed, $apart);
        self::assertGreaterThan(8, $inside);
    }

    /** Whether the method's whole body returns atOneMoment() of its own `…Now()`. */
    private static function isHeld(string $method, string $name): bool
    {
        $code = '';
        foreach (\PhpToken::tokenize('<?php ' . $method) as $token) {
            $code .= $token->isIgnorable() ? '' : $token->text;
        }
        $arguments = '[$\w,]*';

        return preg_match('/\{return\$this->(?:conn->)?atOneMoment\(fn\(\):\??\w+=>\$this->' . $name . "Now\\($arguments\\)\\);\\}\$/D", $code) === 1;
    }

    /** @return array{int, int} the calls of accountCurrency() within atOneMoment()'s parentheses, and those not */
    private static function currencyReads(string $source): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($source), static fn (\PhpToken $t): bool => !$t->isIgnorable()));
        $open = [];
        $in = $out = 0;
        foreach ($tokens as $i => $token) {
            if ($token->is(['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE])) {
                $open[] = $token->is('(') && $i > 1 && strcasecmp($tokens[$i - 1]->text, 'atOneMoment') === 0 && $tokens[$i - 2]->is(T_OBJECT_OPERATOR);
            } elseif ($token->is([')', ']', '}'])) {
                array_pop($open);
            } elseif (strcasecmp($token->text, 'accountCurrency') === 0 && $i > 0
                && $tokens[$i - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && ($tokens[$i + 1] ?? null)?->is('(')) {
                in_array(true, $open, true) ? $in++ : $out++;
            }
        }

        return [$in, $out];
    }
}
