<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Real connections for a sequence or interleaving test, beside the suite's
 * own: one SteppedMysqli per actor, and a plain one that ends an actor's
 * connection when a test has it die.
 */
trait SteppedActors
{
    /** @var array<string, SteppedMysqli> */
    private static array $actors = [];
    private static ?\mysqli $killer = null;

    private static function openActors(string ...$names): void
    {
        $host = getenv('P202_TEST_DB_HOST');
        if ($host === false || $host === '') {
            return;
        }
        foreach ($names as $name) {
            self::$actors[$name] = self::newActor();
        }
        self::$killer = SteppedMysqli::open(...self::actorDsn());
    }

    /** @return array{string, string, string, string, int} */
    private static function actorDsn(): array
    {
        return [
            (string) getenv('P202_TEST_DB_HOST'),
            (string) (getenv('P202_TEST_DB_USER') ?: 'root'),
            (string) (getenv('P202_TEST_DB_PASS') ?: ''),
            (string) (getenv('P202_TEST_DB_NAME') ?: 'prosper202'),
            (int) (getenv('P202_TEST_DB_PORT') ?: 3306),
        ];
    }

    private static function newActor(): SteppedMysqli
    {
        return SteppedMysqli::open(...self::actorDsn());
    }

    private static function closeActors(): void
    {
        foreach (self::$actors as $db) {
            if (!$db->gone) {
                $db->close();
            }
        }
        self::$actors = [];
        self::$killer?->close();
        self::$killer = null;
    }

    private static function actor(string $name): SteppedMysqli
    {
        return self::$actors[$name] ?? throw new \LogicException('no actor ' . $name);
    }

    /** A new connection for each actor whose own was ended; the others keep theirs, with what they hold. */
    private static function reviveActors(): void
    {
        foreach (self::$actors as $name => $db) {
            if ($db->gone) {
                self::$actors[$name] = self::newActor();
            }
        }
    }

    /**
     * Every actor idle again: no failure pending, no transaction open, no
     * server lock held, and a new connection for one that was ended.
     */
    private static function restActors(): void
    {
        foreach (self::$actors as $name => $db) {
            if ($db->gone) {
                self::$actors[$name] = self::newActor();
                continue;
            }
            $db->failAt(0, '');
            $db->rollback();
            \Prosper202\Database\Connection::transactionsEnded($db);
            $db->raw('SELECT RELEASE_ALL_LOCKS()');
        }
    }
}
