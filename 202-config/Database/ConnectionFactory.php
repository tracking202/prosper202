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
     * Put the connection $open answers in place of the primary $database
     * holds, closing the old one first so that one is held at a time. Null,
     * with nothing changed, for a config class whose slot is not the samples'
     * `_connection`. What $open throws is passed on, and the old connection
     * is then closed: the caller is out of a database, as if the first
     * connection had been refused.
     *
     * @template T of \mysqli
     * @param callable(): T $open
     * @return T|null
     */
    public static function replacePrimary(object $database, callable $open): ?\mysqli
    {
        if (!property_exists($database, '_connection')) {
            return null;
        }
        $property = new \ReflectionProperty($database, '_connection');
        $held = $property->isStatic() ? null : $property->getValue($database);
        if (!$held instanceof \mysqli || !method_exists($database, 'getConnection') || $database->getConnection() !== $held) {
            return null;
        }
        $charset = $held->character_set_name();
        $read = property_exists($database, '_connectionro') ? new \ReflectionProperty($database, '_connectionro') : null;
        $readsThroughIt = $read !== null && !$read->isStatic() && $read->getValue($database) === $held;
        $held->close();
        $opened = $open();
        if ($opened->character_set_name() !== $charset && !$opened->set_charset($charset)) {
            throw new \RuntimeException('The database connection could not be set to ' . $charset);
        }
        $property->setValue($database, $opened);
        if ($readsThroughIt) {
            $read->setValue($database, $opened);
        }

        return $opened;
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
