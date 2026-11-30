<?php

declare(strict_types=1);

namespace Tests\Support;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

final class InterleavingsTest extends TestCase
{
    /** An actor of $segments segments that appends its name to the world's log in each. */
    private static function writer(string $name, int $segments): \Closure
    {
        return static function (\ArrayObject $world) use ($name, $segments): string {
            for ($i = 1; $i <= $segments; $i++) {
                $world[] = $name . $i;
                if ($i < $segments) {
                    Interleavings::step('s' . $i);
                }
            }

            return $name;
        };
    }

    /** @return array<string, array{0: int, 1: int, 2: int}> */
    public static function sizes(): array
    {
        return ['1+1' => [1, 1, 2], '2+2' => [2, 2, 6], '3+2' => [3, 2, 10], '3+3' => [3, 3, 20], '4+4' => [4, 4, 70]];
    }

    /** @dataProvider sizes */
    public function testEveryScheduleOfTwoActorsRunsOnce(int $a, int $b, int $expected): void
    {
        $seen = [];
        $out = Interleavings::explore(
            static fn (): \ArrayObject => new \ArrayObject(),
            ['a' => self::writer('a', $a), 'b' => self::writer('b', $b)],
            static function (\ArrayObject $world, array $answers, array $trace) use (&$seen, $a, $b): void {
                self::assertSame(['a' => 'a', 'b' => 'b'], $answers);
                self::assertCount($a + $b, $trace);
                $order = implode(' ', $world->getArrayCopy());
                self::assertArrayNotHasKey($order, $seen, 'no schedule runs twice');
                $seen[$order] = true;
            },
            4
        );

        self::assertSame(['schedules' => $expected, 'blocked' => 0, 'segments' => ['a' => $a, 'b' => $b]], $out);
        self::assertCount($expected, $seen, 'C(a+b, a) distinct orders');
    }

    public function testThreeActorsOfTwoSegments(): void
    {
        $out = Interleavings::explore(
            static fn (): \ArrayObject => new \ArrayObject(),
            ['a' => self::writer('a', 2), 'b' => self::writer('b', 2), 'c' => self::writer('c', 2)],
            static function (): void {
            }
        );

        self::assertSame(90, $out['schedules'], '6! / (2! 2! 2!)');
    }

    public function testAScheduleThatBreaksTheRuleIsNamed(): void
    {
        // Read, then write what was read plus one: an update is lost when both read first.
        $add = static function (\ArrayObject $world): void {
            $read = $world['n'];
            Interleavings::step('read');
            $world['n'] = $read + 1;
        };

        try {
            Interleavings::explore(
                static fn (): \ArrayObject => new \ArrayObject(['n' => 0]),
                ['a' => $add, 'b' => $add],
                static fn (\ArrayObject $world) => self::assertSame(2, $world['n'])
            );
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('Broken under the schedule [', $e->getMessage());
            self::assertMatchesRegularExpression('/\[(a:read b:read|b:read a:read) /', $e->getMessage(), 'both read before either wrote');

            return;
        }
        self::fail('the lost update was not found');
    }

    public function testAnActorThatThrowsAnswersWithWhatItThrew(): void
    {
        $out = Interleavings::explore(
            static fn (): \ArrayObject => new \ArrayObject(),
            ['a' => static fn () => throw new \DomainException('no'), 'b' => self::writer('b', 2)],
            static function (\ArrayObject $world, array $answers): void {
                self::assertInstanceOf(\DomainException::class, $answers['a']);
                self::assertSame('b', $answers['b']);
            }
        );

        self::assertSame(3, $out['schedules']);
    }

    public function testABlockedScheduleIsCountedAndNotChecked(): void
    {
        // b's second segment cannot run while a is between its two.
        $a = static function (\ArrayObject $world): void {
            $world['held'] = true;
            Interleavings::step('holding');
            $world['held'] = false;
        };
        $b = static function (\ArrayObject $world): void {
            Interleavings::step('before');
            if ($world['held']) {
                Interleavings::blocked();
            }
        };
        $checked = 0;
        $out = Interleavings::explore(
            static fn (): \ArrayObject => new \ArrayObject(['held' => false]),
            ['a' => $a, 'b' => $b],
            static function (\ArrayObject $world) use (&$checked): void {
                $checked++;
                self::assertFalse($world['held']);
            }
        );

        self::assertSame(6, $out['schedules'] + $out['blocked']);
        self::assertSame(2, $out['blocked'], 'a:holding … b:end with a still holding, entered from either first step');
        self::assertSame(4, $checked);
    }

    public function testAnActorCutFinerThanTheBoundFailsTheRun(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('more than 3 segments');
        Interleavings::explore(
            static fn (): \ArrayObject => new \ArrayObject(),
            ['a' => self::writer('a', 4), 'b' => self::writer('b', 1)],
            static function (): void {
            }
        );
    }

    public function testEverySegmentIsFollowedByTheStepCheck(): void
    {
        $steps = 0;
        Interleavings::explore(
            static fn (): \ArrayObject => new \ArrayObject(),
            ['a' => self::writer('a', 2), 'b' => self::writer('b', 2)],
            static function (): void {
            },
            3,
            static function (\ArrayObject $world, array $trace) use (&$steps): void {
                $steps++;
                self::assertCount(count($trace), $world);
            }
        );

        self::assertSame(6 * 4, $steps);
    }

    public function testASeamOutsideAnExplorationIsNothing(): void
    {
        Interleavings::step('nowhere');
        $fiber = new \Fiber(static function (): string {
            Interleavings::step('not explored');

            return 'ran through';
        });
        $fiber->start();

        self::assertTrue($fiber->isTerminated());
        self::assertSame('ran through', $fiber->getReturn());
    }

    public function testNothingExploredIsAFailure(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('No schedule ran to its end');
        Interleavings::explore(
            static fn (): \ArrayObject => new \ArrayObject(),
            ['a' => static fn () => Interleavings::blocked(), 'b' => static fn () => null],
            static function (): void {
            }
        );
    }
}
