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
        $this->addToAssertionCount(1);
    }
}
