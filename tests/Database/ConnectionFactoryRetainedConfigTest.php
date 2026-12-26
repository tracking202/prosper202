<?php

declare(strict_types=1);

namespace Tests\Database;

use PHPUnit\Framework\TestCase;
use Prosper202\Database\ConnectionFactory;

/**
 * What the click path asks of a 202-config.php DB class it did not write:
 * releaseReadConnection() and adoptPrimary() answer false for a class they
 * cannot read, and never throw (every click runs them).
 * RetainedConfigClickIntegrationTest runs both on a real server, and
 * openOnceReleased().
 */
final class ConnectionFactoryRetainedConfigTest extends TestCase
{
    private static function unconnected(): \mysqli
    {
        return (new \ReflectionClass(\mysqli::class))->newInstanceWithoutConstructor();
    }

    /**
     * @param list<int> $errnos what each try is refused with, 0 for accepted; the last one repeats
     * @return array{0: \mysqli|\Throwable, 1: list<int>, 2: int} the outcome, the waits and the tries
     */
    private static function opened(array $errnos, bool $closedOne = true): array
    {
        $tries = 0;
        $waits = [];
        try {
            $outcome = ConnectionFactory::openOnceReleased(
                static function () use ($errnos, &$tries): \mysqli {
                    $errno = $errnos[min($tries++, count($errnos) - 1)];

                    return $errno === 0 ? self::unconnected() : throw new \mysqli_sql_exception("refused $errno", $errno);
                },
                $closedOne,
                static function (int $microseconds) use (&$waits): void {
                    $waits[] = $microseconds;
                }
            );
        } catch (\Throwable $e) {
            $outcome = $e;
        }

        return [$outcome, $waits, $tries];
    }

    public function testAConnectionRefusedAtTheLimitIsAskedForAgain(): void
    {
        foreach ([1040, 1203, 1226] as $errno) {
            [$outcome, $waits] = self::opened([$errno, $errno, 0]);
            self::assertInstanceOf(\mysqli::class, $outcome, "errno $errno");
            self::assertSame([2_000, 8_000], $waits);
        }
        self::assertSame([], self::opened([0])[1], 'one accepted at once waits for nothing');
    }

    public function testALimitThatStaysIsGivenUpAfterATenthOfASecond(): void
    {
        [$outcome, $waits, $tries] = self::opened([1040]);
        self::assertInstanceOf(\mysqli_sql_exception::class, $outcome);
        self::assertSame('refused 1040', $outcome->getMessage());
        self::assertSame(100_000, array_sum($waits));
        self::assertSame(count($waits) + 1, $tries);
    }

    public function testARequestThatClosedNoneIsRefusedAtOnce(): void
    {
        foreach ([1040, 1203, 1226] as $errno) {
            [$outcome, $waits, $tries] = self::opened([$errno, 0], false);
            self::assertInstanceOf(\mysqli_sql_exception::class, $outcome, "errno $errno");
            self::assertSame([[], 1], [$waits, $tries]);
        }
        self::assertInstanceOf(\mysqli::class, self::opened([0], false)[0]);
    }

    public function testAnyOtherRefusalIsThrownAtOnce(): void
    {
        // An outage, a wrong password, and an outage met on the second try.
        foreach ([[2002], [1045], [1040, 2002]] as $errnos) {
            [$outcome, $waits, $tries] = self::opened($errnos);
            self::assertInstanceOf(\mysqli_sql_exception::class, $outcome);
            self::assertSame(end($errnos), $outcome->getCode());
            self::assertCount(count($errnos) - 1, $waits);
            self::assertSame(count($errnos), $tries);
        }
    }

    /** A class named for this test alone, from a body with `NAME` in place of its name. */
    private static function declare(string $body): string
    {
        $name = 'P202RetainedDb' . bin2hex(random_bytes(4));
        eval(str_replace('NAME', $name, $body));

        return $name;
    }

    public function testAnUninitializedTypedReadSlotIsNotReleasedAndDoesNotThrow(): void
    {
        $class = self::declare('final class NAME { private \mysqli $_connectionro; }');

        self::assertFalse(ConnectionFactory::releaseReadConnection(new $class(), self::unconnected()));
    }

    public function testTheSamplesShapeIsAdoptedForBothConnections(): void
    {
        $class = self::declare('class NAME {
            private $_connection, $_connectionro;
            private static $_instance;
            public static function getInstance() {
                if (!self::$_instance) { self::$_instance = new self(); }
                return self::$_instance;
            }
            private function __construct() { throw new \LogicException("the constructor must not run"); }
            public function getConnection() { return $this->_connection; }
            public function getConnectionro() { return $this->_connectionro; }
        }');
        $primary = self::unconnected();

        self::assertTrue(ConnectionFactory::adoptPrimary($class, $primary));
        self::assertSame($primary, $class::getInstance()->getConnection());
        self::assertSame($primary, $class::getInstance()->getConnectionro());
        self::assertFalse(
            ConnectionFactory::adoptPrimary($class, self::unconnected()),
            'a singleton already set is kept'
        );
        self::assertSame($primary, $class::getInstance()->getConnection());
    }

    public function testAClassOfAnotherShapeIsLeftAlone(): void
    {
        $noInstance = self::declare('class NAME { private $_connection;
            public static function getInstance() {} public function getConnection() {} }');
        $typedStatic = self::declare('class NAME { private $_connection; private static NAME $_instance;
            public static function getInstance() { return self::$_instance; }
            public function getConnection() { return $this->_connection; } }');

        self::assertFalse(ConnectionFactory::adoptPrimary($noInstance, self::unconnected()));
        self::assertFalse(
            ConnectionFactory::adoptPrimary($typedStatic, self::unconnected()),
            'an uninitialized typed static'
        );
        self::assertFalse(ConnectionFactory::adoptPrimary('P202NoSuchDbClass', self::unconnected()));
    }
}
