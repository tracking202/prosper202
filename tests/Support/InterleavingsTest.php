<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

final class InterleavingsTest extends TestCase
{
    public function testEveryOrderOfTheActorsStepsIsRunOnce(): void
    {
        $seen = [];
        $count = Interleavings::explore(
            'two actors of three and two segments',
            static fn (): \ArrayObject => new \ArrayObject(),
            static fn (\ArrayObject $log): array => [
                'a' => static function () use ($log): void {
                    $log[] = 'a1';
                    Interleavings::step('second');
                    $log[] = 'a2';
                    Interleavings::step('third');
                    $log[] = 'a3';
                },
                'b' => static function () use ($log): void {
                    $log[] = 'b1';
                    Interleavings::step('second');
                    $log[] = 'b2';
                },
            ],
            static function (\ArrayObject $log) use (&$seen): void {
                $seen[] = implode(' ', $log->getArrayCopy());
            }
        );

        // The interleavings of 3 and 2 ordered steps: C(5, 2).
        self::assertSame(10, $count);
        self::assertCount(10, array_unique($seen));
        self::assertContains('b1 b2 a1 a2 a3', $seen);
        self::assertContains('a1 b1 a2 b2 a3', $seen);
    }

    public function testAnActorWhoseStepsDependOnTheOtherIsFollowedDownEachBranch(): void
    {
        $count = Interleavings::explore(
            'the second actor steps once more when it finds the flag set',
            static fn (): \ArrayObject => new \ArrayObject(['flag' => false, 'extra' => 0]),
            static fn (\ArrayObject $w): array => [
                'a' => static function () use ($w): void {
                    Interleavings::step('set');
                    $w['flag'] = true;
                },
                'b' => static function () use ($w): void {
                    Interleavings::step('read');
                    if ($w['flag']) {
                        Interleavings::step('more');
                        $w['extra']++;
                    }
                },
            ],
            static function (): void {
            }
        );

        // a=A1 A2; b=B1 B2 (B3 when B2 runs after A2). Orders of A1 A2 B1 B2: 6;
        // in the 3 with A2 before B2, b has one more segment, taken last: still 6.
        self::assertSame(6, $count);
    }

    public function testALostUpdateIsFoundAndItsScheduleNamed(): void
    {
        try {
            Interleavings::explore(
                'two increments add two',
                static fn (): \ArrayObject => new \ArrayObject(['n' => 0]),
                static function (\ArrayObject $w): array {
                    $add = static function () use ($w): void {
                        $read = $w['n'];
                        Interleavings::step('write');
                        $w['n'] = $read + 1;
                    };

                    return ['a' => $add, 'b' => $add];
                },
                static function (\ArrayObject $w): void {
                    self::assertSame(2, $w['n']);
                }
            );
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('two increments add two', $e->getMessage());
            self::assertMatchesRegularExpression('/schedule: (a:start b:start|b:start a:start) \\w:write \\w:write/', $e->getMessage());

            return;
        }
        self::fail('the lost update was not found');
    }

    public function testWhatAnActorThrowsIsItsOutcome(): void
    {
        $count = Interleavings::explore(
            'a refusal is an outcome',
            static fn (): null => null,
            static fn (): array => [
                'a' => static fn (): string => 'done',
                'b' => static fn () => throw new \DomainException('refused'),
            ],
            static function ($w, array $outcomes): void {
                self::assertSame('done', $outcomes['a']['returned']);
                self::assertInstanceOf(\DomainException::class, $outcomes['b']['threw']);
            }
        );
        self::assertSame(2, $count);
    }

    public function testOutsideAScheduleAStepIsNothing(): void
    {
        Interleavings::step('nothing waits');
        Interleavings::waitUntil('nothing waits', static fn (): bool => false);
        $this->addToAssertionCount(1);
    }

    public function testAnActorWaitingForALockIsNotScheduledUntilItIsFree(): void
    {
        $seen = [];
        $count = Interleavings::explore(
            'b takes the lock only once a has let it go',
            static fn (): \ArrayObject => new \ArrayObject(['held' => false, 'log' => []]),
            static function (\ArrayObject $w): array {
                $locked = static function (string $who) use ($w): void {
                    Interleavings::waitUntil('lock', static fn (): bool => !$w['held']);
                    self::assertFalse($w['held'], "$who was scheduled while the lock was held");
                    $w['held'] = true;
                    $w['log'] = [...$w['log'], $who . '+'];
                    Interleavings::step('unlock');
                    $w['held'] = false;
                    $w['log'] = [...$w['log'], $who . '-'];
                };

                return ['a' => static fn () => $locked('a'), 'b' => static fn () => $locked('b')];
            },
            static function (\ArrayObject $w) use (&$seen): void {
                $seen[] = implode(' ', $w['log']);
            }
        );

        // Each actor's start goes anywhere before its own section, and the
        // sections do not overlap: 2 section orders by 4 places for the
        // other's start = 8, of the 20 orders of two actors of three steps.
        self::assertSame(['a+ a- b+ b-', 'b+ b- a+ a-'], array_values(array_unique($seen)));
        self::assertSame(8, $count);
    }

    public function testActorsThatWaitForEachOtherAreADeadlock(): void
    {
        try {
            Interleavings::explore(
                'two actors that each wait for the other',
                static fn (): \ArrayObject => new \ArrayObject(['a' => false, 'b' => false]),
                static fn (\ArrayObject $w): array => [
                    'a' => static function () use ($w): void {
                        Interleavings::waitUntil('b done', static fn (): bool => $w['b']);
                        $w['a'] = true;
                    },
                    'b' => static function () use ($w): void {
                        Interleavings::waitUntil('a done', static fn (): bool => $w['a']);
                        $w['b'] = true;
                    },
                ],
                static function (): void {
                }
            );
        } catch (AssertionFailedError $e) {
            self::assertStringStartsWith('Deadlock: a, b each wait for another', $e->getMessage());

            return;
        }
        self::fail('the deadlock was not found');
    }
}
