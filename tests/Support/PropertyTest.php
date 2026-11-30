<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Random\Randomizer;

final class PropertyTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('P202_PROPERTY_SEED');
        putenv('P202_PROPERTY_RUNS');
    }

    public function testARuleThatHoldsRunsEveryCase(): void
    {
        $seen = 0;
        Property::forAll('counted', static fn (Randomizer $r): int => $r->getInt(0, 9), static function () use (&$seen): void {
            $seen++;
        }, 50);

        self::assertSame(50, $seen);
    }

    public function testABrokenRuleIsShrunkToItsSmallestInput(): void
    {
        $message = $this->failureOf(static function (): void {
            Property::forAll(
                'below 100',
                static fn (Randomizer $r): int => $r->getInt(0, 100000),
                static function (int $n): void {
                    self::assertLessThan(100, $n);
                },
                200,
                Shrink::int(...)
            );
        });

        self::assertStringContainsString('Property broken: below 100', $message);
        self::assertStringContainsString("input: 100\n", $message);
        self::assertMatchesRegularExpression('/replay: P202_PROPERTY_SEED=\d+ /', $message);
    }

    public function testThePrintedSeedReplaysTheFailingCaseFirst(): void
    {
        $failing = [];
        $rule = static function (array &$sink): callable {
            return static function (int $n) use (&$sink): void {
                if ($n % 7 === 3) {
                    $sink[] = $n;
                    throw new AssertionFailedError('seven');
                }
            };
        };
        $generate = static fn (Randomizer $r): int => $r->getInt(0, 1000000);

        $first = $this->failureOf(static function () use ($generate, $rule, &$failing): void {
            Property::forAll('not 3 mod 7', $generate, $rule($failing), 500);
        });
        self::assertSame(1, preg_match('/P202_PROPERTY_SEED=(\d+) /', $first, $m));

        putenv('P202_PROPERTY_SEED=' . $m[1]);
        $replayed = [];
        $second = $this->failureOf(static function () use ($generate, $rule, &$replayed): void {
            Property::forAll('not 3 mod 7', $generate, $rule($replayed), 500);
        });

        self::assertStringContainsString('(case 1 of 500)', $second);
        self::assertSame($failing[0], $replayed[0]);
    }

    public function testAFailingSequenceLosesTheOperationsThatDoNotMatter(): void
    {
        $message = $this->failureOf(static function (): void {
            Property::forAllSequences(
                'the counter never passes 2',
                static fn (): \ArrayObject => new \ArrayObject(['n' => 0]),
                static fn (Randomizer $r, int $i): string => $r->getInt(0, 1) === 0 ? 'inc' : 'noop',
                static function (\ArrayObject $s, string $op): void {
                    if ($op === 'inc') {
                        $s['n']++;
                    }
                    self::assertLessThanOrEqual(2, $s['n']);
                },
                300,
                20
            );
        });

        self::assertSame(3, substr_count($message, "'inc'"), $message);
        self::assertStringNotContainsString("'noop'", $message);
    }

    public function testExhaustAnswersHowManyItCheckedAndNamesTheCounterexample(): void
    {
        self::assertSame(256, Property::exhaust('a byte is a byte', range(0, 255), static function (int $b): void {
            self::assertSame($b, ord(chr($b)));
        }));

        $message = $this->failureOf(static function (): void {
            Property::exhaust('no byte is 65', range(0, 255), static function (int $b): void {
                self::assertNotSame(65, $b);
            });
        });
        self::assertStringContainsString('Counterexample (member 66 of the domain): no byte is 65', $message);
        self::assertStringContainsString('input: 65', $message);
    }

    public function testAnEmptyDomainProvesNothing(): void
    {
        $message = $this->failureOf(static function (): void {
            Property::exhaust('vacuous', [], static function (): void {
            });
        });

        self::assertStringContainsString('Nothing was checked', $message);
    }

    /** @dataProvider unusableSettings */
    public function testAnUnreadableSettingIsRefused(string $name, string $value, string $says): void
    {
        putenv("$name=$value");
        $message = $this->failureOf(static function (): void {
            Property::forAll('any', static fn (Randomizer $r): int => 1, static function (): void {
            }, 1);
        });

        self::assertStringContainsString($says, $message);
    }

    /** @return array<string, array{string, string, string}> */
    public static function unusableSettings(): array
    {
        return [
            'seed with letters' => ['P202_PROPERTY_SEED', '12abc', 'is not a seed'],
            'negative seed' => ['P202_PROPERTY_SEED', '-1', 'is not a seed'],
            'seed past 32 bits' => ['P202_PROPERTY_SEED', '9999999999', 'is not a seed'],
            'zero runs' => ['P202_PROPERTY_RUNS', '0', 'is not a multiplier'],
            'runs with letters' => ['P202_PROPERTY_RUNS', '2x', 'is not a multiplier'],
        ];
    }

    public function testTheRunMultiplierMultiplies(): void
    {
        putenv('P202_PROPERTY_RUNS=3');
        $seen = 0;
        Property::forAll('counted', static fn (Randomizer $r): int => 1, static function () use (&$seen): void {
            $seen++;
        }, 10);

        self::assertSame(30, $seen);
    }

    private function failureOf(callable $run): string
    {
        try {
            $run();
        } catch (AssertionFailedError $e) {
            return $e->getMessage();
        }
        self::fail('The property was expected to break.');
    }
}
