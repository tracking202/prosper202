<?php

declare(strict_types=1);

namespace Prosper202\Database;

/**
 * Bridges the existing DB singleton to the new Connection class.
 *
 * This avoids changing the config/bootstrap layer while providing
 * a typed Connection instance to repositories and services.
 */
final class ConnectionFactory
{
    /** MySQL's "no connection to spare": max_connections, max_user_connections, a user's own limit. */
    private const FULL_ERRNOS = [1040, 1203, 1226];
    private const RELEASE_WAITS_US = [2_000, 8_000, 30_000, 60_000];

    private static ?Connection $instance = null;

    /**
     * Create (or return cached) Connection from the existing DB singleton.
     *
     * @throws \RuntimeException if no database connection is available
     */
    public static function create(): Connection
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $database = \DB::getInstance();

        $write = $database->getConnection();
        if (!$write instanceof \mysqli) {
            throw new \RuntimeException('Unable to obtain write database connection.');
        }

        $read = self::readConnectionOf($database);
        if (!$read instanceof \mysqli) {
            $read = null;
        }

        self::$instance = new Connection($write, $read);

        return self::$instance;
    }

    /**
     * The connection a 202-config.php DB object reads from: its
     * getConnectionro(), or its primary connection where the config defines
     * none. An installer-written config is kept across upgrades, so one
     * written before the replica method existed has getConnection() alone;
     * every read of the replica asks here rather than calling the method.
     */
    public static function readConnectionOf(object $database): mixed
    {
        return method_exists($database, 'getConnectionro')
            ? $database->getConnectionro()
            : $database->getConnection();
    }

    /**
     * For a caller that never reads through the read connection (the click
     * path): closes the one a retained 202-config.php opened in its
     * constructor beside the primary, and leaves the primary in its place, so
     * the request holds one connection against MySQL's max_connections rather
     * than two. The samples of 1.9.55 to 1.9.79 open both when built and keep
     * the second in `_connectionro`; a config that opens it on first use holds
     * none yet, and nothing is opened here. Answers whether one was closed;
     * false for a class it cannot read, never a throw, since every click
     * runs it.
     */
    public static function releaseReadConnection(object $database, \mysqli $primary): bool
    {
        try {
            if (!property_exists($database, '_connectionro')) {
                return false;
            }
            $property = new \ReflectionProperty($database, '_connectionro');
            if ($property->isStatic()) {
                return false;
            }
            $held = $property->getValue($database);
            if (!$held instanceof \mysqli || $held === $primary) {
                return false;
            }
            $property->setValue($database, $primary);
        } catch (\Throwable) {
            return false;
        }
        try {
            $held->close();
        } catch (\Throwable) {
            // A handle that cannot be closed is one the server has already
            // dropped; either way this request no longer holds it.
        }

        return true;
    }

    /**
     * How many connections this process has been given so far; one that was
     * refused is not counted. Returns 0 where client statistics are unavailable.
     */
    public static function opened(): int
    {
        if (!function_exists('mysqli_get_client_stats')) {
            return 0;
        }

        return (int) (mysqli_get_client_stats()['connect_success'] ?? 0);
    }

    /**
     * Opens a connection. MySQL gives a closed connection's place back a
     * moment after the close (about a millisecond), and until then refuses the
     * next one at its limit: when this request has $closedOne, such a refusal
     * is asked again, for a tenth of a second in all. Any other, and any to a
     * request that has no place coming back, is thrown at once.
     *
     * @param callable(): \mysqli $open
     * @param (callable(int): void)|null $wait takes microseconds
     * @throws \mysqli_sql_exception
     */
    public static function openOnceReleased(callable $open, bool $closedOne, ?callable $wait = null): \mysqli
    {
        // A host can disable usleep. Still try the primary once, without waiting or retrying.
        $wait ??= function_exists('usleep') ? usleep(...) : null;
        $waits = $closedOne ? self::RELEASE_WAITS_US : [];
        while (true) {
            try {
                $connection = $open();
                if ($connection->connect_errno === 0) {
                    return $connection;
                }
                throw new \mysqli_sql_exception((string) $connection->connect_error, $connection->connect_errno);
            } catch (\mysqli_sql_exception $refused) {
                if ($wait === null || $waits === [] || !in_array($refused->getCode(), self::FULL_ERRNOS, true)) {
                    throw $refused;
                }
                $wait(array_shift($waits));
            }
        }
    }

    /**
     * For the click path, when a retained 202-config.php's constructor threw
     * (it opens the read connection beside the primary, and under MySQL's
     * max_connections the second is the one refused): makes $primary, opened
     * by the caller, what DB::getInstance() answers from then on, for both
     * getConnection() and getConnectionro(), so nothing later on the request
     * builds the class again and opens two more. Only for a class whose
     * singleton is still unset and whose slots are the samples' (`_instance`,
     * `_connection`, `_connectionro`); false, with nothing changed, for any
     * other, and never a throw.
     */
    public static function adoptPrimary(string $class, \mysqli $primary): bool
    {
        $instance = null;
        $set = false;
        try {
            if (!class_exists($class, false)) {
                return false;
            }
            $reflection = new \ReflectionClass($class);
            if (
                !$reflection->hasProperty('_instance') || !$reflection->hasProperty('_connection')
                || !$reflection->hasMethod('getInstance') || !$reflection->hasMethod('getConnection')
            ) {
                return false;
            }
            $instance = $reflection->getProperty('_instance');
            $connection = $reflection->getProperty('_connection');
            $read = $reflection->hasProperty('_connectionro') ? $reflection->getProperty('_connectionro') : null;
            if (
                !$instance->isStatic() || $connection->isStatic() || ($read !== null && $read->isStatic())
                || $instance->getValue() !== null
            ) {
                return false;
            }
            $object = $reflection->newInstanceWithoutConstructor();
            $connection->setValue($object, $primary);
            $read?->setValue($object, $primary);
            $instance->setValue(null, $object);
            $set = true;
            $adopted = $class::getInstance();
            if (
                $adopted === $object && $adopted->getConnection() === $primary
                && ($read === null || self::readConnectionOf($adopted) === $primary)
            ) {
                return true;
            }
        } catch (\Throwable) {
            // Falls through to the undo below.
        }
        if ($set && $instance !== null) {
            try {
                $instance->setValue(null, null);
            } catch (\Throwable) {
            }
        }

        return false;
    }

    /**
     * Create a Connection from explicit mysqli instances (for testing or custom wiring).
     */
    public static function fromConnections(\mysqli $write, ?\mysqli $read = null): Connection
    {
        return new Connection($write, $read);
    }

    /**
     * Reset the cached instance. Used in tests.
     */
    public static function reset(): void
    {
        self::$instance = null;
    }
}
